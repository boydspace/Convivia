<?php
namespace Convivia;
defined('ABSPATH') || exit;

/** One workflow, with a separate opt-in and saved template for each payment state. */
function workflow_mail_types(): array {
    return [
        'receipt_awaiting'=>['Payment required','Cash or check selected; payment not yet received','Registration contact','Payment required: {event}',"Hello {name},\n\nThank you for registering for {event}."],
        'receipt_review'=>['Registration received / payment review','Payment cannot be verified','Registration contact','Registration received: {event}',"Hello {name},\n\nThank you for registering for {event}."],
        'receipt_confirmed'=>['Payment confirmation','Full payment verified, online or recorded manually','Registration contact','Registration confirmed: {event}',"Hello {name},\n\nThank you for registering for {event}."],
        'attendee_welcome'=>['Welcome email + PDF ticket','Full payment verified','Every individual attendee',welcome_defaults()['subject'],welcome_defaults()['body']],
        'advance_unpaid'=>['Payment reminder','Before the payment deadline, if cash/check is still unpaid','Unpaid registration contact','Payment reminder for {event}',"Hello {name},\n\nOur records do not show a completed payment for {event}."]
    ];
}

function workflow_mail_config(int $event,string $kind,array $settings): array {
    $type=workflow_mail_types()[$kind];
    if ($kind==='attendee_welcome') return welcome_config($event);
    $default=['enabled_at'=>$kind==='advance_unpaid'?0:(int)($settings['receipt_enabled_at']??($event?get_post_meta($event,'_convivia_receipt_enabled_at',true):0)),
        'subject'=>$type[3],'body'=>$type[4]];
    if ($kind==='advance_unpaid') $default['days']=(int)($settings['payment_reminder_days']??0);
    $saved=$event?get_post_meta($event,'_convivia_mail_template_'.$kind,true):null;
    return array_replace($default,is_array($saved)?$saved:[]);
}

function workflow_receipt_enabled(array $settings,int $event,string $kind): int {
    return (int)workflow_mail_config($event,$kind,$settings)['enabled_at'];
}

function workflow_reminder_days(array $settings,int $event): int {
    return (int)workflow_mail_config($event,'advance_unpaid',$settings)['days'];
}

function workflow_mail_tags(array $settings,string $title,string $name): array {
    $date=event_datetime($settings['start']??'')?\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$settings['start'],wp_timezone())->format('F j, Y \a\t g:i a T'):'';
    return ['name'=>$name,'event'=>$title,'date'=>$date,'location'=>$settings['location']??'','registration_url'=>$settings['registration_url']??''];
}

/** Required financial facts are generated, not editable or dropped by a template. */
function workflow_payment_facts(string $kind,array $entry,array $settings): string {
    $qty=guest_quantity($entry,$settings['mapping']);$cents=expected_cash($entry,$settings);
    $amount=$cents!==null?'$'.number_format($cents/100,2,'.',','):'Requires review';
    $body='Registration #'.(int)$entry['id']."\nAttendees: ".($qty??'Requires review')."\nRegistration total: $amount\n";
    if ($kind==='receipt_confirmed') return $body."\nYour full payment has been received and your reservation is confirmed.\n\nWe look forward to seeing you!";
    if ($kind==='receipt_review') return $body."\nYour payment has not yet been verified. Your reservation is not confirmed. Contact the event organizer if you believe you have already paid. Do not submit another payment until your payment status has been checked.";
    $method=mapped_value($entry,$settings['mapping'],'payment_method')==='check'?'check':'cash';
    $deadline=reservation_deadline($settings);$when=$deadline?(new \DateTimeImmutable('@'.$deadline))->setTimezone(wp_timezone())->format('F j, Y \a\t g:i a T'):'the payment deadline';
    return $body."\nPayment method: $method\nAmount due: $amount\nPayment deadline: $when\n\nYour registration has been received, but your reservation is not confirmed until full payment is received. Unpaid reservations may be cancelled.\n\n".trim($settings['payment_instructions']??'')."\n\nIf you have already paid, please contact the event organizer before paying again.";
}

function workflow_payment_message(string $kind,array $entry,array $settings,string $title,int $event=0,?array $config=null): array {
    $config=$config??workflow_mail_config($event,$kind,$settings);
    $tags=workflow_mail_tags($settings,$title,mail_name($entry,$settings['mapping']));
    return [mail_render($config['subject'],$tags),mail_render($config['body'],$tags)."\n\n".workflow_payment_facts($kind,$entry,$settings)];
}

function workflow_mail_sample(string $kind,array $settings,string $title,array $config): array {
    if ($kind==='attendee_welcome') return welcome_message(['name'=>'Alex'],$settings,$config,$title);
    $sample=array_replace($settings,['mapping'=>['first_name'=>'sample_name','payment_method'=>'sample_method','quantity'=>'sample_quantity']]);
    return workflow_payment_message($kind,['id'=>123,'sample_name'=>'Alex','sample_method'=>'cash','sample_quantity'=>'1','currency'=>'USD'],$sample,$title,0,$config);
}

function workflow_mail_available(string $kind,array $settings): bool {
    return $kind==='attendee_welcome'?money_cents($settings['fee']??'')>0&&(!empty($settings['attendee_slots'])||!empty($settings['attendee_list_field'])):advance_policy($settings);
}

function workflow_mail_url(int $event,string $kind): string {
    return add_query_arg('mail_edit',$kind,mail_url($event,'automatic'));
}

function workflow_mail_screen(int $event): void {
    if (($_GET['ticket_manager']??'')==='1') {ticket_manager_screen($event);return;}
    $settings=event_settings($event);
    $types=workflow_mail_types();$edit=is_string($_GET['mail_edit']??null)?$_GET['mail_edit']:'';
    if (isset($types[$edit]) && workflow_mail_available($edit,$settings)) { workflow_mail_editor($event,$edit,$settings); return; }
    echo '<div class="cv-mail-card"><h2>Email workflow</h2><p>Choose an email to edit, preview, or send a test. Automatic messages are sent only when their listed conditions are met.</p><div class="cv-mail-workflow">';
    foreach ($types as $kind=>$type) {
        $config=workflow_mail_config($event,$kind,$settings);$available=workflow_mail_available($kind,$settings);
        $enabled=$kind==='advance_unpaid'?in_array((int)$config['days'],[1,2,3,7],true):!empty($config['enabled_at']);
        $status=$available?mail_badge($enabled):'<span class="cv-mail-status is-off">Unavailable</span>';
        printf('<div class="cv-mail-workflow-row"><div><h3>%s</h3><p>%s</p><p class="description">To: %s%s</p></div>%s%s</div>',esc_html($type[0]),esc_html($type[1]),esc_html($type[2]),$kind==='advance_unpaid'&&$enabled?' - '.esc_html((string)$config['days']).' day(s) before deadline':'',$status,$available?'<a class="button" href="'.esc_url(workflow_mail_url($event,$kind)).'">Edit email</a>':'');
    }
    printf('<div class="cv-mail-workflow-row"><div><h3>Character assignment</h3><p>When you review and approve a character email.</p><p class="description">To: Individual assigned attendee</p></div><span class="cv-mail-status is-off">Manual</span><a class="button" href="%s">Manage characters</a></div>',esc_url(character_url($event)));
    foreach (['reminder'=>['Event reminder','Remind guests before the event.'],'thanks'=>['Thank you','Thank guests after the event.']] as $preset=>$row) printf('<div class="cv-mail-workflow-row"><div><h3>%s</h3><p>%s</p><p class="description">To: Selected registration contacts</p></div><span class="cv-mail-status is-off">Manual / schedule</span><a class="button" href="%s">Compose</a></div>',esc_html($row[0]),esc_html($row[1]),esc_url(add_query_arg('template',$preset,mail_url($event,'compose'))));
    echo '</div></div>';
    ticket_settings_panel($event);
}

function workflow_mail_editor(int $event,string $kind,array $settings): void {
    $type=workflow_mail_types()[$kind];$config=workflow_mail_config($event,$kind,$settings);
    $reminder=$kind==='advance_unpaid';$enabled=$reminder?in_array((int)$config['days'],[1,2,3,7],true):!empty($config['enabled_at']);
    echo '<p><a href="'.esc_url(mail_url($event,'automatic')).'">&larr; Email workflow</a></p><div class="cv-mail-card"><div class="cv-mail-card-head"><h2>'.esc_html($type[0]).'</h2>'.mail_badge($enabled).'</div><p><strong>When:</strong> '.esc_html($type[1]).'<br><strong>To:</strong> '.esc_html($type[2]).'</p>';
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="convivia_workflow_mail"><input type="hidden" name="event_id" value="'.esc_attr($event).'"><input type="hidden" name="kind" value="'.esc_attr($kind).'">';
    wp_nonce_field('convivia_workflow_mail_'.$event.'_'.$kind);
    if ($reminder) {
        echo '<p><label><strong>Send automatically</strong><br><select name="days">';
        foreach ([0=>'Off',1=>'1 day before deadline',2=>'2 days before deadline',3=>'3 days before deadline',7=>'7 days before deadline'] as $days=>$label) printf('<option value="%d"%s>%s</option>',$days,selected((int)$config['days'],$days,false),esc_html($label));
        echo '</select></label></p><p class="description">One reminder per event and payment deadline. The deadline itself is managed in event settings.</p>';
    } else {
        echo '<p><label><input type="checkbox" name="enabled" value="1" '.checked($enabled,true,false).'> Send this email automatically</label></p>';
        if (!$enabled) echo '<p><label><input type="checkbox" name="confirmed" value="1"> I reviewed other registration notifications to avoid duplicates.</label></p>';
    }
    printf('<p><label><strong>Subject</strong><br><input name="subject" class="large-text" required maxlength="200" value="%s"></label></p>',esc_attr($config['subject']));
    printf('<p><label><strong>%s</strong><br><textarea name="body" class="large-text" rows="9" maxlength="10000" required>%s</textarea></label></p>',$kind==='attendee_welcome'?'Message':'Personal message',esc_textarea($config['body']));
    echo '<p class="description">Personalize with {name}, {event}, {date}, {location}, {registration_url}.</p>';
    if ($kind==='attendee_welcome') echo '<p>The individual admission ticket PDF is attached automatically. <a href="'.esc_url(ticket_manager_url($event)).'">Design tickets</a>.</p>';
    if ($kind!=='attendee_welcome') echo '<p>Convivia adds the registration number, amount, and required payment information automatically after your message.</p>';
    echo '<p><button class="button button-primary" name="operation" value="save">Save email</button></p></form></div>';
    [$subject,$body]=workflow_mail_sample($kind,$settings,get_the_title($event),$config);
    echo '<div class="cv-mail-card"><h2>Preview saved email</h2><p class="description">Example for one fictional attendee named Alex. Save changes to refresh this preview.</p>';
    printf('<div class="cv-mail-example"><strong>%s</strong><pre>%s</pre></div>',esc_html($subject),esc_html($body));
    $email=wp_get_current_user()->user_email;
    printf('<form method="post" action="%s"><input type="hidden" name="action" value="convivia_workflow_mail"><input type="hidden" name="event_id" value="%d"><input type="hidden" name="kind" value="%s">',esc_url(admin_url('admin-post.php')),$event,esc_attr($kind));
    wp_nonce_field('convivia_workflow_mail_'.$event.'_'.$kind);
    printf('<p>Send a test of the saved example only to your account: <strong>%s</strong>.</p><button class="button" name="operation" value="test">Send test email</button></form></div>',esc_html($email));
}

function workflow_mail_redirect(int $event,string $kind,string $notice): void {
    wp_safe_redirect(add_query_arg('mail_notice',$notice,workflow_mail_url($event,$kind)));exit;
}

add_action('admin_post_convivia_workflow_mail',function(){
    if (!current_user_can('manage_options')) wp_die('Access denied.','',['response'=>403]);
    $event=absint(mail_post_text('event_id'));$kind=mail_post_text('kind');
    if (!isset(workflow_mail_types()[$kind]) || !roster_event($event)) mail_redirect($event,'error');
    check_admin_referer('convivia_workflow_mail_'.$event.'_'.$kind);
    $settings=event_settings($event);if (!workflow_mail_available($kind,$settings)) workflow_mail_redirect($event,$kind,'error');
    $old=workflow_mail_config($event,$kind,$settings);
    if (mail_post_text('operation')==='test') {
        $address=wp_get_current_user()->user_email;$limit='convivia_test_mail_'.get_current_user_id();
        if (!is_email($address)||preg_match('/[\r\n,;]/',$address)||get_transient($limit)) workflow_mail_redirect($event,$kind,'test_wait');
        [$subject,$body]=workflow_mail_sample($kind,$settings,get_the_title($event),$old);
        if (!mail_subject_valid('[TEST] '.$subject)||strlen($body)>20000) workflow_mail_redirect($event,$kind,'invalid');
        if (!set_transient($limit,1,30)) workflow_mail_redirect($event,$kind,'error');
        $file='';try {if($kind==='attendee_welcome')$file=ticket_pdf_temp($event,['name'=>'Alex Example','quantity'=>1],$settings,'');$ok=wp_mail($address,'[TEST] '.$subject,"TEST EXAMPLE - no real registration or payment.\n\n".$body,['Content-Type: text/plain; charset=UTF-8'],$file?[$file]:[]);} catch (\Throwable $e) {$ok=false;} finally {if($file)ticket_pdf_cleanup($file);}
        workflow_mail_redirect($event,$kind,$ok?'test_sent':'test_failed');
    }
    if (mail_post_text('operation')!=='save') workflow_mail_redirect($event,$kind,'error');
    $subject=trim(mail_post_text('subject'));$body=trim(mail_post_text('body'));
    if (!mail_subject_valid($subject)||$body===''||strlen($body)>10000||strpos($body,"\0")!==false) workflow_mail_redirect($event,$kind,'invalid');
    $next=$old;$next['subject']=$subject;$next['body']=$body;
    if ($kind==='advance_unpaid') {
        $days=mail_post_text('days');if (!in_array($days,['0','1','2','3','7'],true)) workflow_mail_redirect($event,$kind,'invalid');
        $next['days']=(int)$days;$enabled=$next['days']>0;
        if ($enabled && !reservation_deadline($settings)) workflow_mail_redirect($event,$kind,'invalid');
    } else {
        $enabled=mail_post_text('enabled')==='1';
        if ($enabled && empty($old['enabled_at']) && mail_post_text('confirmed')!=='1') workflow_mail_redirect($event,$kind,'invalid');
        $next['enabled_at']=$enabled?((int)$old['enabled_at']?:time()):0;
    }
    if ($enabled && (!mail_context($event)||!ensure_mail_tables()||!ensure_mail_cron()||($kind==='attendee_welcome'&&!ensure_party_table()))) workflow_mail_redirect($event,$kind,'error');
    $key=$kind==='attendee_welcome'?'_convivia_welcome_email':'_convivia_mail_template_'.$kind;
    if ($next!==$old && !update_post_meta($event,$key,wp_slash($next))) workflow_mail_redirect($event,$kind,'error');
    workflow_mail_redirect($event,$kind,'saved');
});
