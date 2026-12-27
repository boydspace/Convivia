<?php
namespace Convivia;
defined('ABSPATH') || exit;

const MAIL_SCHEMA = '1';
const MAIL_HOOK = 'convivia_process_mail';
const MAIL_MAX_ENTRIES = 1000;
const MAIL_MAX_RECIPIENTS = 500;

function mail_tables(): array {
    global $wpdb;
    return [$wpdb->prefix.'convivia_mail_campaigns', $wpdb->prefix.'convivia_mail_deliveries'];
}

function ensure_mail_tables(): bool {
    if (get_option('convivia_mail_schema') === MAIL_SCHEMA) return true;
    global $wpdb;
    require_once ABSPATH.'wp-admin/includes/upgrade.php';
    [$campaigns,$deliveries] = mail_tables();
    $charset=$wpdb->get_charset_collate();
    dbDelta("CREATE TABLE $campaigns (
        id bigint unsigned NOT NULL AUTO_INCREMENT,
        token char(36) NOT NULL,
        event_id bigint unsigned NOT NULL,
        form_id bigint unsigned NOT NULL,
        email_field varchar(20) NOT NULL,
        audience varchar(20) NOT NULL,
        subject varchar(200) NOT NULL,
        created_by bigint unsigned NOT NULL,
        created_at datetime NOT NULL,
        due_at datetime NOT NULL,
        state varchar(20) NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY token (token),
        KEY event_id (event_id),
        KEY due_at (due_at)
    ) $charset;");
    dbDelta("CREATE TABLE $deliveries (
        id bigint unsigned NOT NULL AUTO_INCREMENT,
        campaign_id bigint unsigned NOT NULL,
        entry_id bigint unsigned NOT NULL,
        recipient varchar(254) NOT NULL,
        subject varchar(255) NOT NULL,
        body longtext NOT NULL,
        state varchar(20) NOT NULL,
        updated_at datetime NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY campaign_entry (campaign_id,entry_id),
        KEY state (state)
    ) $charset;");
    foreach ([$campaigns,$deliveries] as $table)
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($table)))!==$table) return false;
    $index=$wpdb->get_row("SHOW INDEX FROM $campaigns WHERE Key_name='token'",ARRAY_A);
    if (!is_array($index) || (int)($index['Non_unique']??1)!==0 || ($index['Column_name']??'')!=='token') return false;
    update_option('convivia_mail_schema',MAIL_SCHEMA,false);
    return true;
}

function mail_presets(): array {
    return [
        'custom'=>['Custom email','',''],
        'details'=>['Event information','Information about {event}',"Hello {name},\n\nThank you for registering for {event}.\n\nWhen: {date}\nWhere: {location}\n\nWe look forward to seeing you!"],
        'reminder'=>['Event reminder','A reminder about {event}',"Hello {name},\n\nWe look forward to welcoming you to {event}.\n\nWhen: {date}\nWhere: {location}\n\nSee you soon!"],
        'payment'=>['Payment reminder','Registration payment for {event}',"Hello {name},\n\nOur registration records do not show a completed payment for {event}. If you have already paid, please contact the parish office so we can verify our records.\n\nThank you!"],
        'thanks'=>['Thank you','Thank you for joining us at {event}',"Hello {name},\n\nThank you for being part of {event}. We are grateful you joined us!"],
    ];
}

function mail_audiences(): array {
    return ['all'=>'All active registrations','paid'=>'Paid (online, cash or check)','unpaid'=>'No completed payment','offline_unpaid'=>'Awaiting cash or check (advance payment)','review'=>'Payment needs review','individual'=>'One registration'];
}

function mail_matches(string $audience,array $entry,?array $cash,int $event_id,int $individual=0): bool {
    if (($entry['status']??'')!=='active') return false;
    if ($audience==='individual') return (int)($entry['id']??0)===$individual;
    if ($audience==='all') return true;
    $state=$cash && (int)$cash['event_id']!==$event_id?'conflict':entry_payment_state($entry,$cash);
    if ($audience==='paid') return in_array($state,['online','cash'],true);
    if ($audience==='unpaid') return $state==='unpaid';
    if ($audience==='review') return in_array($state,['review','conflict','refunded'],true);
    return false;
}

function mail_reservation_matches(string $audience,array $entry,array $settings,?array $cash,int $event,int $individual): bool {
    if (in_array($audience,['advance_unpaid','offline_unpaid'],true)) return reservation_unpaid_offline($entry,$settings,$cash,$event);
    if (advance_policy($settings) && in_array($audience,['paid','unpaid','review'],true)) {
        $state=reservation_state($entry,$settings,$cash,$event);
        return $state===['paid'=>'confirmed','unpaid'=>'awaiting','review'=>'review'][$audience];
    }
    return mail_matches($audience,$entry,$cash,$event,$individual);
}

function mail_address(array $entry,array $mapping): string {
    $email=mapped_value($entry,$mapping,'email');
    return strlen($email)<=254 && is_email($email) && !preg_match('/[\r\n,;]/',$email) ? $email : '';
}

function mail_name(array $entry,array $mapping): string {
    $name=mapped_value($entry,$mapping,'first_name') ?: mapped_value($entry,$mapping,'full_name');
    return $name!=='' ? sanitize_text_field($name) : __('there','convivia');
}

function mail_render(string $text,array $values): string {
    return strtr($text,[
        '{name}'=>(string)$values['name'],'{event}'=>(string)$values['event'],
        '{date}'=>(string)$values['date'],'{location}'=>(string)$values['location'],
        '{registration_url}'=>(string)$values['registration_url'],
    ]);
}

function mail_subject_valid(string $subject): bool {
    return trim($subject)!=='' && strlen($subject)<=200 && !preg_match('/[\x00-\x1f\x7f]/',$subject);
}

function mail_due(string $value,int $now): ?int {
    if ($value==='') return $now;
    if (!event_datetime($value)) return null;
    $date=\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$value,wp_timezone());
    $timestamp=$date->getTimestamp();
    return $timestamp>$now && $timestamp<=$now+366*DAY_IN_SECONDS ? $timestamp : null;
}

function mail_collect(array $entries,array $settings,array $cash,int $event_id,string $audience,int $individual): array {
    $recipients=[]; $invalid=0; $duplicates=0;
    foreach ($entries as $entry) {
        $id=(int)($entry['id']??0);
        $eligible=mail_reservation_matches($audience,$entry,$settings,$cash[$id]??null,$event_id,$individual);
        if (!$id || (int)($entry['form_id']??0)!==(int)$settings['form_id'] || !$eligible) continue;
        $email=mail_address($entry,$settings['mapping']);
        if ($email==='') { $invalid++; continue; }
        $key=in_array($audience,['advance_unpaid','offline_unpaid'],true)?'entry:'.$id:strtolower($email); $name=mail_name($entry,$settings['mapping']);
        if (isset($recipients[$key])) {
            $duplicates++;
            if ($recipients[$key]['name']!==$name) $recipients[$key]['name']=__('there','convivia');
            continue;
        }
        $recipients[$key]=['entry_id'=>$id,'email'=>$email,'name'=>$name];
    }
    return [array_values($recipients),$invalid,$duplicates];
}

/** Returns null if the roster cannot be verified. No partial bulk send. */
function mail_context(int $event_id): ?array {
    if (!roster_event($event_id) || !class_exists('\GFAPI') || !ensure_cash_table()) return null;
    $settings=event_settings($event_id); $form_id=(int)$settings['form_id'];
    $form=$form_id ? \GFAPI::get_form($form_id) : null;
    if (!is_array($form) || !empty($form['is_trash']) || shared_form($event_id,$form_id)
        || empty($settings['mapping']['email']) || !roster_mapping_valid($settings,$form)) return null;
    $settings['receipt_enabled_at']=(int)get_post_meta($event_id,'_convivia_receipt_enabled_at',true);
    $cash=active_cash_rows($form_id);
    return $cash===null ? null : [$settings,$cash];
}

function mail_entries(int $form_id): ?array {
    $entries=[]; $offset=0;
    do {
        $total=0;
        $batch=\GFAPI::get_entries($form_id,['status'=>'active'],['key'=>'id','direction'=>'ASC'],['offset'=>$offset,'page_size'=>100],$total);
        if (!is_array($batch) || $total>MAIL_MAX_ENTRIES) return null;
        foreach ($batch as $entry) {
            $id=(int)($entry['id']??0);
            if (!$id || isset($entries[$id])) return null;
            $entries[$id]=$entry;
        }
        $offset+=count($batch);
        if (!$batch || $offset>=MAIL_MAX_ENTRIES) break;
    } while ($offset<$total);
    return count($entries)===(int)$total ? array_values($entries) : null;
}

function mail_url(int $event_id=0,string $tab=''): string {
    $args=$event_id?['page'=>'convivia','event_id'=>$event_id,'event_view'=>'communications']:['page'=>'convivia-communications','event_id'=>0];
    if ($tab!=='') $args['mail_tab']=$tab;
    return add_query_arg($args,admin_url('admin.php'));
}

function mail_tab(array $query): string {
    $tab=$query['mail_tab']??'';
    if (($query['ticket_manager']??'')==='1' && in_array($tab,['','automatic'],true)) return 'tickets';
    if (in_array($tab,['automatic','compose','history','tickets','designer'],true)) return $tab;
    if (isset($query['preview']) || isset($query['template']) || !empty($query['entry_id'])) return 'compose';
    if (isset($query['mail_page']) || in_array($query['mail_notice']??'', ['queued','cancelled'],true)) return 'history';
    return 'automatic';
}

function mail_state_label(string $state): string {
    return ['pending'=>'Waiting to send','sending'=>'Sending','accepted'=>'Accepted by mail system','failed'=>'Failed','unknown'=>'Delivery uncertain','skipped'=>'No longer eligible','cancelled'=>'Cancelled','expired'=>'Expired','building'=>'Incomplete preparation'][$state]??'Unknown status';
}

function mail_audience_label(string $audience): string {
    return ['receipt_confirmed'=>'Payment confirmed - registration contact','receipt_awaiting'=>'Cash/check instructions - registration contact','receipt_review'=>'Payment review - registration contact','attendee_welcome'=>'Welcome - individual attendee','admission_ticket'=>'Retired ticket link','admission_resend'=>'Admission ticket resend','advance_unpaid'=>'Automatic payment reminder - registration contact'][$audience]??(mail_audiences()[$audience]??'Other email');
}

function mail_local_date(string $value): string {
    $stamp=strtotime($value.' UTC');
    return $stamp===false?'Unknown date':wp_date('M j, Y g:i a T',$stamp);
}

function mail_badge(bool $enabled): string {
    return '<span class="cv-mail-status '.($enabled?'is-on':'is-off').'">'.($enabled?'On':'Off').'</span>';
}

function mail_post_text(string $key): string {
    return is_string($_POST[$key]??null) ? wp_unslash($_POST[$key]) : '';
}

function mail_preview_key(string $token): string {
    return 'convivia_preview_'.get_current_user_id().'_'.$token;
}

function mail_token(string $value): bool {
    return (bool)preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D',$value);
}

add_action('admin_menu',function () {
    add_submenu_page('convivia',__('Communications','convivia'),__('Communications','convivia'),'manage_options','convivia-communications',__NAMESPACE__.'\\mail_screen');
},25);

function mail_screen(): void {
    if (!current_user_can('manage_options')) wp_die(esc_html__('Access denied.','convivia'));
    $event_id=isset($_GET['event_id']) && is_scalar($_GET['event_id']) ? absint($_GET['event_id']) : 0;
    $events=roster_events();
    if (!$event_id && count($events)===1) $event_id=(int)$events[0]->ID;
    $tab=mail_tab($_GET);
    echo '<div class="wrap cv-dashboard cv-event-workspace cv-mail">';
    if ($event_id && roster_event($event_id)) dashboard_event_header($event_id,'communications');
    else { echo '<h1>'.esc_html__('Communications','convivia').'</h1>';
    echo '<form method="get" action="'.esc_url(admin_url('admin.php')).'"><input type="hidden" name="page" value="convivia-communications"><label for="convivia-mail-event" class="screen-reader-text">'.esc_html__('Event','convivia').'</label><select id="convivia-mail-event" name="event_id"><option value="0">'.esc_html__('Choose an event','convivia').'</option>';
    foreach ($events as $event) printf('<option value="%d"%s>%s</option>',$event->ID,selected($event_id,$event->ID,false),esc_html(get_the_title($event)));
    echo '</select> <button class="button">'.esc_html__('Choose','convivia').'</button></form>';
    echo '</div>'; return; }
    $notices=['invalid'=>'Unable to prepare this email. Verify the event, mapped email field, audience, subject, body, and schedule. Bulk previews are limited to 1,000 entries and 500 recipients.',
        'queued'=>'Message queued. It will be processed by WordPress scheduled tasks.','cancelled'=>'Pending messages were cancelled. Messages already processing cannot be recalled.',
        'error'=>'The request could not be completed. No automatic retry has been requested.','expired'=>'Preview expired. Prepare a new preview.','saved'=>'Email settings saved.','test_sent'=>'Test email accepted by the mail system. Check your inbox.','test_failed'=>'The test email could not be sent. Check your mail configuration.','test_wait'=>'Wait 30 seconds between tests and verify your account email address.'];
    $notice=is_string($_GET['mail_notice']??null)?$_GET['mail_notice']:'';
    if (isset($notices[$notice]) && in_array($notice,['invalid','error','expired'],true)) admin_error_dialog(__($notices[$notice],'convivia'));
    else if (isset($notices[$notice])) printf('<div class="notice notice-%s"><p>%s</p></div>',in_array($notice,['queued','cancelled','saved','test_sent'],true)?'success':'warning',esc_html__($notices[$notice],'convivia'));
    echo '<nav class="nav-tab-wrapper" aria-label="Email sections">';
    foreach (['automatic'=>'Email workflow','compose'=>'Send a message','designer'=>'Email Template Designer','history'=>'Email activity','tickets'=>'Tickets'] as $id=>$label) printf('<a class="nav-tab%s" %s href="%s">%s</a>',$tab===$id?' nav-tab-active':'',$tab===$id?'aria-current="page"':'',esc_url(mail_url($event_id,$id)),esc_html($label));
    echo '</nav><div class="cv-mail-content">';
    if ($tab==='designer') { Design\screen($event_id); echo '</div></div>'; return; }
    if (!ensure_mail_tables()) { echo '<p>'.esc_html__('Email ledger unavailable. Sending is disabled.','convivia').'</p></div></div>'; return; }
    $token=is_string($_GET['preview']??null)?$_GET['preview']:'';
    $preview=mail_token($token)?get_transient(mail_preview_key($token)):false;
    if ($tab==='history') render_mail_history($event_id);
    elseif ($tab==='tickets') ticket_manager_screen($event_id);
    elseif (mail_context($event_id)===null) echo '<p>'.esc_html__('Configure a dedicated Gravity Forms form and a valid email field before composing messages.','convivia').'</p>';
    elseif ($tab==='compose') {
        if (is_array($preview) && $preview['event_id']===$event_id) render_mail_preview($token,$preview);
        else render_mail_composer($event_id);
    } else workflow_mail_screen($event_id);
    echo '</div></div>';
}

function render_mail_composer(int $event_id): void {
    $presets=mail_presets();
    $key=is_string($_GET['template']??null)?$_GET['template']:'custom';
    if (!isset($presets[$key])) $key='custom';
    [$label,$subject,$body]=$presets[$key];
    $individual=isset($_GET['entry_id']) && is_scalar($_GET['entry_id']) ? absint($_GET['entry_id']) : 0;
    $settings=event_settings($event_id);
    $audience=$individual?'individual':($key==='payment'?(advance_policy($settings)?'offline_unpaid':'unpaid'):'all');
    if ($key==='payment' && advance_policy($settings)) $body="Hello {name},\n\nOur records show that a registration for {event} is awaiting cash or check payment.\n\n".wizard_policy_text($settings)."\n\nIf you have already paid, please contact the event organizer so we can verify our records. Do not pay twice. Thank you!";
    echo '<div class="cv-mail-card"><h2>Send a one-time email</h2><p>Choose a message, select the registration contacts who should receive it, then review before sending.</p><p class="cv-mail-presets">';
    foreach ($presets as $id=>$preset) printf('<a class="button%s" href="%s">%s</a> ', $id===$key?' button-primary':'',esc_url(add_query_arg(['template'=>$id,'entry_id'=>$individual],mail_url($event_id))),esc_html__($preset[0],'convivia'));
    echo '</p><form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="convivia_mail_preview"><input type="hidden" name="event_id" value="'.esc_attr($event_id).'">';
    wp_nonce_field('convivia_mail_preview_'.$event_id);
    echo '<table class="form-table" role="presentation"><tr><th><label for="convivia-mail-audience">'.esc_html__('Recipients','convivia').'</label></th><td><select id="convivia-mail-audience" name="audience">';
    foreach (mail_audiences() as $value=>$label) printf('<option value="%s"%s>%s</option>',esc_attr($value),selected($audience,$value,false),esc_html__($label,'convivia'));
    echo '</select><p class="description">'.esc_html__('Only active registrations for this event can receive email. Most audiences combine duplicate addresses; cash/check reminders are per registration.','convivia').'</p></td></tr>';
    $entries=mail_entries((int)$settings['form_id']);
    echo '<tr><th><label for="convivia-mail-entry">Registration contact</label></th><td>';
    if ($entries!==null) {
        echo '<select id="convivia-mail-entry" name="entry_id"><option value="">Choose a person</option>';
        foreach ($entries as $entry) {
            $email=mail_address($entry,$settings['mapping']);$id=(int)$entry['id'];
            if (!$email) continue;
            printf('<option value="%d"%s>%s</option>',$id,selected($individual,$id,false),esc_html(mail_name($entry,$settings['mapping']).' - '.$email.' (#'.$id.')'));
        }
        echo '</select>';
    } else printf('<input type="number" min="1" id="convivia-mail-entry" name="entry_id" value="%s"><p>Contact list unavailable. Enter a registration number from the <a href="%s">registration roster</a>.</p>',esc_attr($individual?:''),esc_url(roster_url($event_id)));
    echo '</td></tr>';
    printf('<tr><th><label for="convivia-mail-subject">%s</label></th><td><input required maxlength="200" class="large-text" id="convivia-mail-subject" name="subject" value="%s"></td></tr>',esc_html__('Subject','convivia'),esc_attr($subject));
    printf('<tr><th><label for="convivia-mail-body">%s</label></th><td><textarea required maxlength="10000" rows="12" class="large-text" id="convivia-mail-body" name="body">%s</textarea><p class="description">%s</p></td></tr>',esc_html__('Message','convivia'),esc_textarea($body),esc_html__('Plain text. Tags: {name}, {event}, {date}, {location}, {registration_url}.','convivia'));
    printf('<tr><th><label for="convivia-mail-due">%s</label></th><td><input type="datetime-local" id="convivia-mail-due" name="due"><p class="description">%s</p></td></tr>',esc_html__('Schedule (optional)','convivia'),esc_html(sprintf(__('Leave blank to queue for the next processing run. Times use %s.','convivia'),wp_timezone_string())));
    echo '</table><p><button class="button button-primary">'.esc_html__('Review email and recipients','convivia').'</button></p></form></div>';
    echo '<script>document.addEventListener("DOMContentLoaded",function(){const a=document.getElementById("convivia-mail-audience"),e=document.getElementById("convivia-mail-entry");if(!a||!e)return;function sync(){e.closest("tr").hidden=a.value!=="individual";e.disabled=a.value!=="individual";e.required=a.value==="individual";}a.addEventListener("change",sync);sync();});</script>';
}

function render_mail_preview(string $token,array $preview): void {
    $rows=$preview['rows']; $first=$rows[0];
    echo '<div class="card" style="max-width:850px"><h3>'.esc_html__('Review before sending','convivia').'</h3>';
    printf('<p><strong>%s</strong> %s</p>',esc_html(sprintf(_n('%d recipient','%d recipients',count($rows),'convivia'),count($rows))),esc_html(sprintf(__('(%d invalid addresses skipped; %d duplicates combined).','convivia'),$preview['invalid'],$preview['duplicates'])));
    echo '<p>'.esc_html($preview['scheduled'] ? sprintf(__('Scheduled for %s.','convivia'),wp_date('M j, Y g:i a T',$preview['due'])) : __('Queued for the next processing run after confirmation.','convivia')).'</p>';
    printf('<p><strong>%s</strong> %s</p><pre style="white-space:pre-wrap;background:#f6f7f7;padding:12px">%s</pre>',esc_html__('Example subject:','convivia'),esc_html($first['subject']),esc_html($first['body']));
    echo '<details><summary>'.esc_html__('View recipient addresses','convivia').'</summary><ul>';
    foreach ($rows as $row) printf('<li>%s (#%d)</li>',esc_html($row['email']),$row['entry_id']);
    echo '</ul></details><p class="description">'.esc_html__('Recipients are rechecked before sending. Registrations that are no longer eligible will be skipped.','convivia').'</p>';
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="convivia_mail_queue"><input type="hidden" name="token" value="'.esc_attr($token).'"><input type="hidden" name="event_id" value="'.esc_attr($preview['event_id']).'">';
    wp_nonce_field('convivia_mail_queue_'.$token);
    printf('<button class="button button-primary">%s</button> <a class="button" href="%s">%s</a></form></div>',esc_html($preview['scheduled']?'Schedule email':'Send email'),esc_url(mail_url($preview['event_id'],'compose')),esc_html__('Cancel','convivia'));
}

function mail_redirect(int $event_id,string $notice): void {
    $action=mail_post_text('action');
    $tab=$action==='convivia_ticket_resend'?'tickets':(in_array($notice,['queued','cancelled'],true)||$action==='convivia_mail_cancel'?'history':(in_array($action,['convivia_mail_preview','convivia_mail_queue'],true)?'compose':'automatic'));
    wp_safe_redirect(add_query_arg('mail_notice',$notice,mail_url($event_id,$tab))); exit;
}

add_action('admin_post_convivia_mail_preview',function () {
    if (!current_user_can('manage_options')) wp_die(esc_html__('Access denied.','convivia'),'', ['response'=>403]);
    $event_id=absint(mail_post_text('event_id'));
    check_admin_referer('convivia_mail_preview_'.$event_id);
    $audience=mail_post_text('audience'); $individual=absint(mail_post_text('entry_id'));
    $subject=trim(mail_post_text('subject')); $body=trim(mail_post_text('body'));
    $when=mail_post_text('due'); $due=mail_due($when,time());
    $context=mail_context($event_id);
    if (!$context || !ensure_mail_tables() || !isset(mail_audiences()[$audience]) || !mail_subject_valid($subject)
        || $body==='' || strlen($body)>10000 || strpos($body,"\0")!==false || $due===null || ($audience==='individual' && !$individual)) mail_redirect($event_id,'invalid');
    [$settings,$cash]=$context; $form_id=(int)$settings['form_id'];
    $entries=$audience==='individual' ? [\GFAPI::get_entry($individual)] : mail_entries($form_id);
    if (!is_array($entries) || ($audience==='individual' && !is_array($entries[0]))) mail_redirect($event_id,'invalid');
    [$rows,$invalid,$duplicates]=mail_collect($entries,$settings,$cash,$event_id,$audience,$individual);
    if (!$rows || count($rows)>MAIL_MAX_RECIPIENTS) mail_redirect($event_id,'invalid');
    $date=$settings['start'] && event_datetime($settings['start']) ? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$settings['start'],wp_timezone())->format('M j, Y g:i a T') : '';
    $values=['event'=>get_the_title($event_id),'date'=>$date,'location'=>$settings['location'],'registration_url'=>$settings['registration_url']];
    foreach ($rows as &$row) {
        $tags=$values+['name'=>$row['name']];
        $row['subject']=mail_render($subject,$tags); $row['body']=mail_render($body,$tags);
        if (!mail_subject_valid($row['subject']) || strlen($row['body'])>20000) mail_redirect($event_id,'invalid');
    }
    unset($row);
    $token=wp_generate_uuid4();
    $preview=['event_id'=>$event_id,'form_id'=>$form_id,'email_field'=>$settings['mapping']['email'],'audience'=>$audience,'subject'=>$subject,'rows'=>$rows,
        'due'=>$due,'scheduled'=>$when!=='','invalid'=>$invalid,'duplicates'=>$duplicates];
    if (!set_transient(mail_preview_key($token),$preview,15*MINUTE_IN_SECONDS)) mail_redirect($event_id,'error');
    wp_safe_redirect(add_query_arg('preview',$token,mail_url($event_id))); exit;
});

add_filter('cron_schedules',function($schedules) {
    $schedules['convivia_minute']=['interval'=>60,'display'=>__('Every minute (Convivia)','convivia')]; return $schedules;
});
function ensure_mail_cron(): bool {
    if (wp_next_scheduled(MAIL_HOOK)) return true;
    return wp_schedule_event(time()+60,'convivia_minute',MAIL_HOOK)===true;
}
add_action('init',function() {
    if (get_option('convivia_mail_schema')===MAIL_SCHEMA && !wp_next_scheduled(MAIL_HOOK)) ensure_mail_cron();
});
register_deactivation_hook(__DIR__.'/convivia.php',static function(){ wp_clear_scheduled_hook(MAIL_HOOK); });

add_action('admin_post_convivia_mail_queue',function () {
    if (!current_user_can('manage_options')) wp_die(esc_html__('Access denied.','convivia'),'', ['response'=>403]);
    $token=mail_post_text('token'); $event_id=absint(mail_post_text('event_id'));
    if (!mail_token($token)) mail_redirect($event_id,'invalid');
    check_admin_referer('convivia_mail_queue_'.$token);
    $preview=get_transient(mail_preview_key($token));
    if (!is_array($preview) || $preview['event_id']!==$event_id || ($preview['scheduled'] && $preview['due']<=time())) mail_redirect($event_id,'expired');
    $context=mail_context($event_id);
    if (!$context || (int)$context[0]['form_id']!==$preview['form_id'] || $context[0]['mapping']['email']!==$preview['email_field']
        || !ensure_mail_tables() || !ensure_mail_cron()) mail_redirect($event_id,'error');
    global $wpdb;
    [$campaigns,$deliveries]=mail_tables(); $now=current_time('mysql',true);
    // Unique token prevents two simultaneous confirmations of the same preview.
    $ok=$wpdb->insert($campaigns,['token'=>$token,'event_id'=>$event_id,'form_id'=>$preview['form_id'],'email_field'=>$preview['email_field'],
        'audience'=>$preview['audience'],'subject'=>$preview['subject'],'created_by'=>get_current_user_id(),'created_at'=>$now,
        'due_at'=>gmdate('Y-m-d H:i:s',$preview['scheduled']?$preview['due']:time()),'state'=>'building']);
    if ($ok!==1) mail_redirect($event_id,'error');
    $id=(int)$wpdb->insert_id;
    foreach ($preview['rows'] as $row) {
        $ok=$wpdb->insert($deliveries,['campaign_id'=>$id,'entry_id'=>$row['entry_id'],'recipient'=>$row['email'],'subject'=>$row['subject'],
            'body'=>$row['body'],'state'=>'pending','updated_at'=>$now]);
        if ($ok!==1) {
            $wpdb->update($campaigns,['state'=>'cancelled'],['id'=>$id]);
            $wpdb->update($deliveries,['state'=>'cancelled','body'=>'','updated_at'=>$now],['campaign_id'=>$id,'state'=>'pending']);
            mail_redirect($event_id,'error');
        }
    }
    $changed=$wpdb->update($campaigns,['state'=>'queued'],['id'=>$id,'state'=>'building']);
    delete_transient(mail_preview_key($token));
    mail_redirect($event_id,$changed===1?'queued':'error');
});

function mail_still_eligible(array $row,?array $context,$entry): bool {
    if (!$context || !is_array($entry)) return false;
    [$settings,$cash]=$context;
    $id=(int)$row['entry_id'];
    if ($row['audience']==='admission_resend') return ticket_resend_person($row,$settings,$cash[$id]??null,$entry)!==null;
    if ($row['audience']==='admission_ticket') return false;
    if ($row['audience']==='attendee_welcome') return welcome_still_eligible($row,$settings,$cash[$id]??null,$entry);
    $eligible=in_array($row['audience'],['receipt_confirmed','receipt_awaiting','receipt_review'],true)
        ? receipt_kind($entry,$settings,$cash[$id]??null,(int)$row['event_id'])===$row['audience'] && ($row['token']??'')===receipt_token((int)$row['event_id'],(int)$row['form_id'],$id,$row['audience'])
        : ($row['audience']==='advance_unpaid'
        ? (advance_reminder_due($settings,time(),(int)$row['event_id']) && ($row['token']??'')===advance_reminder_token((int)$row['event_id'],$settings) && reservation_unpaid_offline($entry,$settings,$cash[$id]??null,(int)$row['event_id']))
        : mail_reservation_matches($row['audience'],$entry,$settings,$cash[$id]??null,(int)$row['event_id'],$id));
    return (int)$settings['form_id']===(int)$row['form_id'] && $settings['mapping']['email']===$row['email_field']
        && (int)($entry['id']??0)===$id && (int)($entry['form_id']??0)===(int)$row['form_id']
        && strtolower(mail_address($entry,$settings['mapping']))===strtolower($row['recipient'])
        && $eligible;
}

/** Automatic registration messages are opt-in and never backfill older registrations. */
function receipt_kind(array $entry,array $settings,?array $record,int $event): ?string {
    $date=(string)($entry['date_created']??'');
    $created=preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$date)?strtotime($date.' UTC'):false;
    if (!$created || !advance_policy($settings) || ($entry['status']??'')!=='active'
        || (int)($entry['form_id']??0)!==(int)$settings['form_id'] || in_array($settings['lifecycle']??'planning',['completed','archived'],true)) return null;
    $kind=reservation_state($entry,$settings,$record,$event)==='confirmed'?'receipt_confirmed':(reservation_unpaid_offline($entry,$settings,$record,$event)?'receipt_awaiting':'receipt_review');
    $enabled=workflow_receipt_enabled($settings,$event,$kind);
    return $enabled && $created>$enabled?$kind:null;
}
function receipt_token(int $event,int $form,int $entry,string $kind): string {
    return substr(hash('sha256',"receipt:$event:$form:$entry:$kind"),0,36);
}
function receipt_message(string $kind,array $entry,array $settings,string $title): array {
    $name=mail_name($entry,$settings['mapping']);$id=(int)$entry['id'];$qty=guest_quantity($entry,$settings['mapping']);
    $amount=expected_cash($entry,$settings);$cost=$amount!==null?sprintf('$%s',number_format($amount/100,2,'.',',')):'Requires review';
    $body="Hello $name,\n\nThank you for registering for $title.\n\nRegistration #$id\nAttendees: ".($qty??'Requires review')."\nRegistration total: $cost\n";
    if ($kind==='receipt_confirmed') return ['Registration confirmed: '.$title,$body."\nYour full payment has been received and your reservation is confirmed.\n\nWe look forward to seeing you!\n"];
    if ($kind==='receipt_awaiting') {
        $method=mapped_value($entry,$settings['mapping'],'payment_method')==='check'?'check':'cash';
        $deadline=reservation_deadline($settings);$when=$deadline?(new \DateTimeImmutable('@'.$deadline))->setTimezone(wp_timezone())->format('F j, Y \a\t g:i a T'):'the payment deadline';
        return ['Payment required: '.$title,$body."\nPayment method: $method\nAmount due: $cost\nPayment deadline: $when\n\nYour registration has been received, but your reservation is not confirmed until full payment is received. Unpaid reservations may be cancelled.\n\n".trim($settings['payment_instructions']??'')."\n\nIf you have already paid, please contact the event organizer before paying again.\n"];
    }
    return ['Registration received: '.$title,$body."\nYour payment has not yet been verified. Your reservation is not confirmed. Please contact the event organizer if you believe you have already paid. Do not submit another payment until your payment status has been checked.\n"];
}

function receipt_panel(int $event): void {
    $settings=event_settings($event);
    if (!advance_policy($settings)) return;
    $enabled=(int)get_post_meta($event,'_convivia_receipt_enabled_at',true);
    echo '<section class="cv-mail-card"><div class="cv-mail-card-head"><h2>Registration and payment emails</h2>'.mail_badge((bool)$enabled).'</div><p>To the person who made the registration.</p><table class="widefat striped cv-mail-triggers"><thead><tr><th>When this happens</th><th>Email sent</th></tr></thead><tbody><tr><td>Full payment received (online, cash or check)</td><td>Registration confirmed and payment amount</td></tr><tr><td>Cash or check selected, still unpaid</td><td>Payment instructions, amount owed and deadline</td></tr><tr><td>Payment cannot be verified</td><td>Registration received; do not pay again until reviewed</td></tr></tbody></table><p class="description">These standard messages are automatic for registrations created after enabling. Payment instructions come from the event payment policy.</p>';
    $exampleSettings=array_replace($settings,['mapping'=>['first_name'=>'sample_name','payment_method'=>'sample_method','quantity'=>'sample_quantity']]);
    $example=['id'=>123,'sample_name'=>'Alex','sample_method'=>'cash','sample_quantity'=>'1','currency'=>'USD'];
    echo '<details class="cv-mail-editor"><summary>Preview the three standard emails</summary><p class="description">Illustrative registration for one guest; no email is sent.</p>';
    foreach (['receipt_confirmed','receipt_awaiting','receipt_review'] as $kind) {
        [$subject,$body]=receipt_message($kind,$example,$exampleSettings,get_the_title($event));
        printf('<div class="cv-mail-example"><strong>%s</strong><pre>%s</pre></div>',esc_html($subject),esc_html($body));
    }
    echo '</details>';
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="convivia_receipt_settings"><input type="hidden" name="event_id" value="'.esc_attr($event).'"><input type="hidden" name="enabled" value="'.($enabled?'0':'1').'">';
    wp_nonce_field('convivia_receipt_settings_'.$event);
    if (!$enabled) echo '<p><label><input type="checkbox" name="confirmed" value="1" required> I reviewed existing notifications and want to enable these automatic emails for new registrations.</label></p>';
    echo '<button class="button'.($enabled?'':' button-primary').'">'.($enabled?'Turn off registration emails':'Turn on registration emails').'</button></form></section>';
}

function mail_reminder_panel(int $event): void {
    $settings=event_settings($event);$days=(int)($settings['payment_reminder_days']??0);$enabled=in_array($days,[1,2,3,7],true);
    echo '<section class="cv-mail-card"><div class="cv-mail-card-head"><h2>Unpaid registration reminder</h2>'.mail_badge($enabled).'</div><p>To registration contacts still waiting to pay by cash or check. Paid registrations are excluded.</p>';
    echo $enabled?'<p><strong>One reminder '.esc_html((string)$days).' '.($days===1?'day':'days').' before the payment deadline.</strong></p>':'<p>No automatic reminder is configured.</p>';
    printf('<p><a class="button" href="%s">Manage payment deadline and reminder</a></p>',esc_url(dashboard_view_url($event,'setup','cv-payment-policy')));
    printf('<p><a href="%s">Send a payment reminder manually</a></p></section>',esc_url(add_query_arg('template','payment',mail_url($event,'compose'))));
}
add_action('admin_post_convivia_receipt_settings',function(){
    if (!current_user_can('manage_options')) wp_die('Access denied.','',['response'=>403]);
    $event=absint(mail_post_text('event_id'));check_admin_referer('convivia_receipt_settings_'.$event);
    $enabled=mail_post_text('enabled')==='1';
    if (!roster_event($event)) mail_redirect($event,'error');
    if ($enabled) {
        if (mail_post_text('confirmed')!=='1' || !advance_policy(event_settings($event)) || !mail_context($event) || !ensure_mail_tables() || !ensure_mail_cron()) mail_redirect($event,'error');
        if (!(int)get_post_meta($event,'_convivia_receipt_enabled_at',true) && !update_post_meta($event,'_convivia_receipt_enabled_at',time())) mail_redirect($event,'error');
    } else delete_post_meta($event,'_convivia_receipt_enabled_at');
    mail_redirect($event,'saved');
});

/** Reconcile new entries via the existing durable mail queue, even if a payment hook is delayed. */
add_action(MAIL_HOOK,function(){
    if (get_option('convivia_mail_schema')!==MAIL_SCHEMA || !class_exists('\GFAPI')) return;
    global $wpdb;[$campaigns,$deliveries]=mail_tables();
    foreach (roster_events() as $event) {
        $id=(int)$event->ID;
        $base=event_settings($id);
        if (!workflow_receipt_enabled($base,$id,'receipt_confirmed')&&!workflow_receipt_enabled($base,$id,'receipt_awaiting')&&!workflow_receipt_enabled($base,$id,'receipt_review')) continue;
        $context=mail_context($id);if (!$context) continue;
        [$settings,$cash]=$context;$fid=(int)$settings['form_id'];$entries=mail_entries($fid);
        if ($entries===null) continue;
        foreach ($entries as $entry) {
            $eid=(int)$entry['id'];$kind=receipt_kind($entry,$settings,$cash[$eid]??null,$id);
            if (!$kind) continue;
            $token=receipt_token($id,$fid,$eid,$kind);
            if ($wpdb->get_var($wpdb->prepare("SELECT id FROM $campaigns WHERE token=%s",$token))) continue;
            if ($kind!=='receipt_confirmed' && $wpdb->get_var($wpdb->prepare("SELECT id FROM $campaigns WHERE token=%s",receipt_token($id,$fid,$eid,'receipt_confirmed')))) continue;
            $email=mail_address($entry,$settings['mapping']);if (!$email) continue;
            [$subject,$body]=workflow_payment_message($kind,$entry,$settings,get_the_title($id),$id);if (!mail_subject_valid($subject)||strlen($body)>20000) continue;
            $now=current_time('mysql',true);
            if ($wpdb->insert($campaigns,['token'=>$token,'event_id'=>$id,'form_id'=>$fid,'email_field'=>$settings['mapping']['email'],'audience'=>$kind,'subject'=>$subject,'created_by'=>0,'created_at'=>$now,'due_at'=>$now,'state'=>'building'])!==1) continue;
            $cid=(int)$wpdb->insert_id;
            $ok=$wpdb->insert($deliveries,['campaign_id'=>$cid,'entry_id'=>$eid,'recipient'=>$email,'subject'=>$subject,'body'=>$body,'state'=>'pending','updated_at'=>$now])===1;
            $wpdb->update($campaigns,['state'=>$ok?'queued':'cancelled'],['id'=>$cid,'state'=>'building']);
        }
    }
},4);

function advance_reminder_due(array $settings,int $now,int $event=0): bool {
    $deadline=reservation_deadline($settings);$days=workflow_reminder_days($settings,$event);
    return advance_policy($settings) && in_array($days,[1,2,3,7],true) && $deadline && $now<$deadline
        && $now>=$deadline-$days*86400 && !in_array($settings['lifecycle']??'planning',['completed','archived'],true);
}
function advance_reminder_token(int $id,array $settings): string {
    return substr(hash('sha256','advance-reminder:'.$id.':'.$settings['payment_deadline']),0,36);
}

/** One durable campaign per event/deadline, with eligibility rechecked at dispatch. */
add_action(MAIL_HOOK,function(){
    if (get_option('convivia_mail_schema')!==MAIL_SCHEMA || !class_exists('\\GFAPI')) return;
    global $wpdb;[$campaigns,$deliveries]=mail_tables();
    foreach (roster_events() as $event) {
        $id=(int)$event->ID;$settings=event_settings($id);
        if (!advance_reminder_due($settings,time(),$id)) continue;
        $token=advance_reminder_token($id,$settings);
        if ($wpdb->get_var($wpdb->prepare("SELECT id FROM $campaigns WHERE token=%s",$token))) continue;
        $context=mail_context($id);
        if (!$context) continue;
        [$settings,$cash]=$context;
        $entries=mail_entries((int)$settings['form_id']);
        if ($entries===null) continue;
        [$rows]=mail_collect($entries,$settings,$cash,$id,'advance_unpaid',0);
        if (!$rows || count($rows)>MAIL_MAX_RECIPIENTS) continue;
        $subject='Payment reminder for '.get_the_title($id);
        if (!mail_subject_valid($subject)) continue;
        $now=current_time('mysql',true);
        $ok=$wpdb->insert($campaigns,['token'=>$token,'event_id'=>$id,'form_id'=>(int)$settings['form_id'],'email_field'=>$settings['mapping']['email'],
            'audience'=>'advance_unpaid','subject'=>$subject,'created_by'=>0,'created_at'=>$now,'due_at'=>$now,'state'=>'building']);
        if ($ok!==1) continue;
        $campaign=(int)$wpdb->insert_id;$complete=true;
        foreach ($rows as $row) {
            $entry=null;foreach ($entries as $candidate) if ((int)$candidate['id']===$row['entry_id']) {$entry=$candidate;break;}
            if (!$entry) {$complete=false;break;}
            [$personalSubject,$body]=workflow_payment_message('advance_unpaid',$entry,$settings,get_the_title($id),$id);
            if (!mail_subject_valid($personalSubject)||strlen($body)>20000||$wpdb->insert($deliveries,['campaign_id'=>$campaign,'entry_id'=>$row['entry_id'],'recipient'=>$row['email'],'subject'=>$personalSubject,'body'=>$body,'state'=>'pending','updated_at'=>$now])!==1) {$complete=false;break;}
        }
        $wpdb->update($campaigns,['state'=>$complete?'queued':'cancelled'],['id'=>$campaign,'state'=>'building']);
        if (!$complete) $wpdb->update($deliveries,['state'=>'cancelled','body'=>'','updated_at'=>$now],['campaign_id'=>$campaign,'state'=>'pending']);
    }
},5);

add_action(MAIL_HOOK,function () {
    if (get_option('convivia_mail_schema')!==MAIL_SCHEMA) return;
    global $wpdb;
    [$campaigns,$deliveries]=mail_tables(); $now=current_time('mysql',true); $cutoff=gmdate('Y-m-d H:i:s',time()-DAY_IN_SECONDS);
    // Unconfirmed, interrupted builds are never eligible to send; discard their message bodies.
    $wpdb->query($wpdb->prepare("UPDATE $campaigns SET state='cancelled' WHERE state='building' AND created_at<%s",gmdate('Y-m-d H:i:s',time()-30*MINUTE_IN_SECONDS)));
    $wpdb->query($wpdb->prepare("UPDATE $deliveries d JOIN $campaigns c ON c.id=d.campaign_id SET d.state='cancelled',d.body='',d.updated_at=%s WHERE d.state='pending' AND c.state='cancelled'",$now));
    // A stale or interrupted send has an unknown result; never resend automatically.
    $wpdb->query($wpdb->prepare("UPDATE $deliveries SET state='unknown',body='',updated_at=%s WHERE state='sending' AND updated_at<%s",$now,gmdate('Y-m-d H:i:s',time()-30*MINUTE_IN_SECONDS)));
    $wpdb->query($wpdb->prepare("UPDATE $deliveries d JOIN $campaigns c ON c.id=d.campaign_id SET d.state='expired',d.body='',d.updated_at=%s WHERE d.state='pending' AND c.state='queued' AND c.due_at<%s",$now,$cutoff));
    $rows=$wpdb->get_results($wpdb->prepare("SELECT d.*,c.event_id,c.form_id,c.email_field,c.audience,c.token FROM $deliveries d JOIN $campaigns c ON c.id=d.campaign_id WHERE d.state='pending' AND c.state='queued' AND c.due_at<=%s AND c.due_at>=%s ORDER BY c.due_at,d.id LIMIT 10",$now,$cutoff),ARRAY_A);
    if (!is_array($rows)) return;
    foreach ($rows as $row) {
        // Claim atomically and refuse to claim new mail for a cancelled campaign.
        $claimed=$wpdb->query($wpdb->prepare("UPDATE $deliveries d JOIN $campaigns c ON c.id=d.campaign_id SET d.state='sending',d.updated_at=%s WHERE d.id=%d AND d.state='pending' AND c.state='queued'",current_time('mysql',true),(int)$row['id']));
        if ($claimed!==1) continue;
        $entry=class_exists('\GFAPI')?\GFAPI::get_entry((int)$row['entry_id']):null;
        $context=mail_context((int)$row['event_id']);
        if (!mail_still_eligible($row,$context,$entry)) $state='skipped';
        else {
            if (in_array($row['audience'],['receipt_confirmed','receipt_awaiting','receipt_review'],true)) [$row['subject'],$row['body']]=workflow_payment_message($row['audience'],$entry,$context[0],get_the_title((int)$row['event_id']),(int)$row['event_id']);
            $file='';$state='failed';$sending=false;
            try {
                if (in_array($row['audience'],['attendee_welcome','admission_resend'],true)) {
                    $event=(int)$row['event_id'];$settings=$context[0];$record=$context[1][(int)$row['entry_id']]??null;
                    $file=ticket_mail_attachment($row,$entry,$settings,$record);
                    if (!$file) throw new \RuntimeException('Ticket is no longer eligible.');
                    if ($row['audience']==='attendee_welcome') $row['body'].="\n\nYour admission ticket is attached as a PDF. Please show its QR code at check-in.";
                }
                if(mail_subject_valid($row['subject'])&&strlen($row['body'])<=20000){$sending=true;$state=Design\send((int)$row['event_id'],$row['recipient'],$row['subject'],$row['body'],['Content-Type: text/plain; charset=UTF-8'],$file?[$file]:[])?'accepted':'failed';}
            }
            catch (\Throwable $e) { $state=$sending?'unknown':'failed'; } finally {if($file)ticket_pdf_cleanup($file);}
        }
        $wpdb->update($deliveries,['state'=>$state,'body'=>'','updated_at'=>current_time('mysql',true)],['id'=>$row['id'],'state'=>'sending']);
    }
});

add_action('admin_post_convivia_mail_cancel',function () {
    if (!current_user_can('manage_options')) wp_die(esc_html__('Access denied.','convivia'),'', ['response'=>403]);
    $event_id=absint(mail_post_text('event_id')); $id=absint(mail_post_text('campaign_id'));
    check_admin_referer('convivia_mail_cancel_'.$event_id.'_'.$id);
    if (!roster_event($event_id) || !ensure_mail_tables()) mail_redirect($event_id,'error');
    global $wpdb;
    [$campaigns,$deliveries]=mail_tables();
    $changed=$wpdb->update($campaigns,['state'=>'cancelled'],['id'=>$id,'event_id'=>$event_id,'state'=>'queued']);
    if ($changed!==1) mail_redirect($event_id,'error');
    $wpdb->update($deliveries,['state'=>'cancelled','body'=>'','updated_at'=>current_time('mysql',true)],['campaign_id'=>$id,'state'=>'pending']);
    mail_redirect($event_id,'cancelled');
});

function render_mail_history(int $event_id): void {
    global $wpdb;
    [$campaigns,$deliveries]=mail_tables();
    $page=isset($_GET['mail_page']) && is_scalar($_GET['mail_page'])?max(1,min(100000,absint($_GET['mail_page']))):1;
    $entry=isset($_GET['mail_entry'])&&is_scalar($_GET['mail_entry'])?absint($_GET['mail_entry']):0;
    $url=mail_url($event_id,'history');
    if ($entry) {
        $url=add_query_arg('mail_entry',$entry,$url);
        $rows=$wpdb->get_results($wpdb->prepare("SELECT c.* FROM $campaigns c WHERE c.event_id=%d AND EXISTS (SELECT 1 FROM $deliveries d WHERE d.campaign_id=c.id AND d.entry_id=%d) ORDER BY c.id DESC LIMIT 20 OFFSET %d",$event_id,$entry,($page-1)*20),ARRAY_A);
        printf('<p><strong>Registration #%d</strong> - <a href="%s">All email activity</a> - <a href="%s">Back to registrations</a></p>',$entry,esc_url(mail_url($event_id,'history')),esc_url(roster_url($event_id)));
    } else $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $campaigns WHERE event_id=%d ORDER BY id DESC LIMIT 20 OFFSET %d",$event_id,($page-1)*20),ARRAY_A);
    echo '<h2>'.esc_html__('Email history','convivia').'</h2><p class="description">'.esc_html__('Accepted by mail system means WordPress accepted the message for delivery; it does not prove it reached the inbox. Failed or uncertain messages are not automatically resent.','convivia').'</p>';
    if (!is_array($rows)) { echo '<p>'.esc_html__('History unavailable.','convivia').'</p>'; return; }
    if (!$rows) echo '<p>'.esc_html__('No email campaigns yet.','convivia').'</p>';
    foreach ($rows as $row) {
        $stats=$wpdb->get_results($entry?$wpdb->prepare("SELECT state,COUNT(*) AS total FROM $deliveries WHERE campaign_id=%d AND entry_id=%d GROUP BY state",$row['id'],$entry):$wpdb->prepare("SELECT state,COUNT(*) AS total FROM $deliveries WHERE campaign_id=%d GROUP BY state",$row['id']),ARRAY_A);
        $labels=[]; $pending=0;
        foreach ($stats??[] as $stat) { $labels[]=mail_state_label($stat['state']).': '.$stat['total']; if ($stat['state']==='pending') $pending=(int)$stat['total']; }
        printf('<div class="cv-mail-card"><h3>%s</h3><p class="description">%s - %s</p><p><strong>%s</strong></p>',esc_html($row['subject']),esc_html(mail_audience_label($row['audience'])),esc_html(mail_local_date($row['due_at'])),esc_html($labels?implode(' | ',$labels):'No recipient records'));
        if ($row['state']==='cancelled' || $row['state']==='building') echo '<p>'.esc_html(mail_state_label($row['state'])).'</p>';
        if (!$entry && $row['state']==='queued' && $pending) {
            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="convivia_mail_cancel"><input type="hidden" name="event_id" value="'.esc_attr($event_id).'"><input type="hidden" name="campaign_id" value="'.esc_attr($row['id']).'">';
            wp_nonce_field('convivia_mail_cancel_'.$event_id.'_'.$row['id']);
            echo '<button class="button">'.esc_html__('Cancel pending email','convivia').'</button></form>';
        }
        $logs=$wpdb->get_results($entry?$wpdb->prepare("SELECT recipient,entry_id,state,updated_at FROM $deliveries WHERE campaign_id=%d AND entry_id=%d ORDER BY id LIMIT 500",$row['id'],$entry):$wpdb->prepare("SELECT recipient,entry_id,state,updated_at FROM $deliveries WHERE campaign_id=%d ORDER BY id LIMIT 500",$row['id']),ARRAY_A);
        echo '<details'.($entry?' open':'').'><summary>'.esc_html__('Recipient history','convivia').'</summary><ul>';
        foreach ($logs??[] as $log) printf('<li>%s (Registration #%d): %s - %s</li>',esc_html($log['recipient']),$log['entry_id'],esc_html(mail_state_label($log['state'])),esc_html(mail_local_date($log['updated_at'])));
        echo '</ul></details></div>';
    }
    echo '<p>';
    if ($page>1) printf('<a class="button" href="%s">%s</a> ',esc_url(add_query_arg('mail_page',$page-1,$url)),esc_html__('Previous','convivia'));
    if (count($rows)===20) printf('<a class="button" href="%s">%s</a>',esc_url(add_query_arg('mail_page',$page+1,$url)),esc_html__('Next','convivia'));
    echo '</p>';
}
