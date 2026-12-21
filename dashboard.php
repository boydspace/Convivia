<?php
namespace Convivia;
defined('ABSPATH') || exit;

const DASHBOARD_PAGE_SIZE = 8;

function lifecycle_labels(): array {
    return ['planning'=>__('Planning','convivia'),'registration_open'=>__('Registration open','convivia'),
        'registration_closed'=>__('Registration closed','convivia'),'completed'=>__('Completed','convivia'),'archived'=>__('Archived','convivia')];
}

function lifecycle_status(array $settings): string {
    $status=$settings['lifecycle']??'planning';
    return is_string($status) && isset(lifecycle_labels()[$status]) ? $status : 'planning';
}

function event_bucket(array $settings,string $now): string {
    $status=lifecycle_status($settings);
    if ($status==='archived') return 'archived';
    if ($status==='completed') return 'past';
    $end=$settings['end']?:$settings['start'];
    return $end && event_datetime($end) && $end<$now ? 'past' : 'upcoming';
}

function event_sort_key(array $settings): string {
    return event_datetime($settings['start']??'')?$settings['start']:'9999-12-31T23:59';
}

function dashboard_url(int $id=0): string {
    return add_query_arg(['page'=>'convivia','event_id'=>$id],admin_url('admin.php'));
}

/** Return an authenticated administrator to their workspace with a one-time error dialog. */
function admin_action_error(string $message,int $id=0,bool $setup=false,string $section=''): void {
    $token=wp_generate_password(20,false,false);
    $key='cv_error_'.get_current_user_id().'_'.$token;
    if (!set_transient($key,$message,5*MINUTE_IN_SECONDS)) wp_die(esc_html($message),'',['back_link'=>true]);
    $url=dashboard_url($id && roster_event($id)?$id:0);
    if ($setup) $url=add_query_arg('setup','1',$url);
    $url=add_query_arg('cv_error',$token,$url);
    if ($section!=='') $url.='#'.$section;
    wp_safe_redirect($url,303); exit;
}

/** Native modal with an inline notice fallback if scripts are unavailable. */
function admin_error_dialog(string $message): void {
    $id=wp_unique_id('cv-error-');
    printf('<div id="%1$s-fallback" class="notice notice-error inline cv-error-fallback"><p>%2$s</p></div><dialog id="%1$s" class="cv-error-dialog" aria-labelledby="%1$s-title" aria-describedby="%1$s-message"><h2 id="%1$s-title">Convivia</h2><p id="%1$s-message">%2$s</p><form method="dialog"><button class="button button-primary" autofocus>OK</button></form></dialog>',esc_attr($id),esc_html($message));
    printf('<script>(function(){var d=document.getElementById(%1$s),n=document.getElementById(%1$s+"-fallback");if(d&&typeof d.showModal==="function"){try{d.showModal();n.hidden=true;}catch(e){}}})();</script>',wp_json_encode($id));
}
add_action('admin_notices',function(){
    if (!current_user_can('manage_options') || ($_GET['page']??'')!=='convivia') return;
    $token=$_GET['cv_error']??'';
    if (!is_string($token) || !preg_match('/^[a-zA-Z0-9]{20}$/D',$token)) return;
    $key='cv_error_'.get_current_user_id().'_'.$token;
    $message=get_transient($key);
    if (!is_string($message) || $message==='') return;
    delete_transient($key);
    admin_error_dialog($message);
});

function dashboard_event_date(string $value): string {
    if (!event_datetime($value)) return __('Date not set','convivia');
    $date=\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$value,wp_timezone());
    return wp_date(get_option('date_format').' '.get_option('time_format'),$date->getTimestamp());
}

/** A copy intentionally contains only non-instance-specific event settings. */
function duplicate_settings(array $settings): array {
    return array_replace(event_defaults(),['location'=>$settings['location'],'capacity'=>$settings['capacity'],
        'fee'=>$settings['fee'],'lifecycle'=>'planning']);
}

/** Only complete, validated active-entry scans can yield dashboard financial figures. */
function event_metrics(array $entries,array $settings,array $cash,int $event_id): array {
    $metrics=['registrations'=>0,'guests'=>0,'unknown_qty'=>0,'paid'=>0,'unpaid'=>0,'review'=>0,
        'online_cents'=>0,'cash_cents'=>0,'check_cents'=>0,'financial_unknown'=>0,'confirmed_guests'=>0,'pending_guests'=>0];
    $seen=[];
    foreach ($entries as $entry) {
        $id=(int)($entry['id']??0);
        if (!$id || isset($seen[$id]) || ($entry['status']??'')!=='active' || (int)($entry['form_id']??0)!==(int)$settings['form_id']) continue;
        $seen[$id]=true; $metrics['registrations']++;
        $quantity=guest_quantity($entry,$settings['mapping']);
        if ($quantity===null) $metrics['unknown_qty']++; else $metrics['guests']+=$quantity;
        $record=$cash[$id]??null;
        $advance=advance_policy($settings);
        if ($advance) {
            $reservation=reservation_state($entry,$settings,$record,$event_id);
            $metrics[$reservation==='confirmed'?'paid':($reservation==='awaiting'?'unpaid':'review')]++;
            if ($quantity!==null) $metrics[$reservation==='confirmed'?'confirmed_guests':'pending_guests']+=$quantity;
        }
        $state=$record && ((int)$record['event_id']!==$event_id || (int)($record['form_id']??0)!==(int)$settings['form_id'])?'conflict':entry_payment_state($entry,$record);
        if ($state==='cash') {
            if (!$advance) $metrics['paid']++;
            $metrics[offline_method($record)==='check'?'check_cents':'cash_cents']+=(int)$record['amount_cents'];
        } elseif ($state==='online') {
            if (!$advance) $metrics['paid']++;
            $amount=money_cents($entry['payment_amount']??null);
            if ($amount!==null && strtoupper((string)($entry['currency']??''))==='USD') $metrics['online_cents']+=$amount;
            else $metrics['financial_unknown']++;
        } elseif ($state==='unpaid') {
            if (!$advance) $metrics['unpaid']++;
        } else {
            if (!$advance) $metrics['review']++;
            // Conflicts, refunds and ambiguous online states are not treated as confirmed revenue.
            $metrics['financial_unknown']++;
        }
    }
    // Local active cash records for missing/inactive registrations are excluded from totals.
    foreach ($cash as $id=>$record) if ((int)$record['event_id']===$event_id && !isset($seen[(int)$id])) $metrics['financial_unknown']++;
    return $metrics;
}

function dashboard_cash_rows(int $event_id,int $form_id): ?array {
    global $wpdb;
    $rows=$wpdb->get_results($wpdb->prepare('SELECT * FROM '.cash_table().' WHERE active_entry IS NOT NULL AND (event_id=%d OR form_id=%d)',$event_id,$form_id),ARRAY_A);
    if (!is_array($rows) || $wpdb->last_error) return null;
    $out=[];
    foreach ($rows as $row) $out[(int)$row['entry_id']]=$row;
    return $out;
}

function dashboard_metrics(int $event_id,array $settings): array {
    $form_id=(int)$settings['form_id'];
    if (!$form_id) return ['state'=>'unconnected'];
    if (!class_exists('\GFAPI')) return ['state'=>'unavailable'];
    $form=\GFAPI::get_form($form_id);
    if (!is_array($form) || !empty($form['is_trash']) || shared_form($event_id,$form_id) || !roster_mapping_valid($settings,$form))
        return ['state'=>'invalid'];
    if (!ensure_cash_table()) return ['state'=>'unavailable'];
    // Include historical cash from this event even if its form was changed.
    $cash=dashboard_cash_rows($event_id,$form_id); $entries=mail_entries($form_id);
    if ($cash===null || $entries===null) return ['state'=>'incomplete'];
    return ['state'=>'ready']+event_metrics($entries,$settings,$cash,$event_id);
}

function metrics_message(string $state): string {
    return ['unconnected'=>__('Connect a registration form to see registrations and payments.','convivia'),
        'unavailable'=>__('Registration or payment data is unavailable.','convivia'),
        'invalid'=>__('Review the dedicated form and field mappings.','convivia'),
        'incomplete'=>__('Registration data could not be verified or exceeds 1,000 entries.','convivia')][$state]??'';
}

function capacity_info(array $settings,array $metrics): ?array {
    if ($metrics['state']!=='ready' || $metrics['unknown_qty'] || $settings['capacity']==='') return null;
    $capacity=(int)$settings['capacity'];
    if ($capacity<=0) return null;
    return ['capacity'=>$capacity,'guests'=>$metrics['guests'],'remaining'=>$capacity-$metrics['guests'],
        'percent'=>min(100,(int)round($metrics['guests']/$capacity*100))];
}

/** Read-only queue summary; do not install or modify the communication tables on dashboard. */
function dashboard_mail(int $event_id): ?array {
    if (get_option('convivia_mail_schema')!==MAIL_SCHEMA) return ['pending'=>0,'next'=>null];
    global $wpdb;
    [$campaigns,$deliveries]=mail_tables();
    $row=$wpdb->get_row($wpdb->prepare("SELECT COUNT(d.id) AS pending,MIN(c.due_at) AS next_due FROM $campaigns c JOIN $deliveries d ON c.id=d.campaign_id WHERE c.event_id=%d AND c.state='queued' AND d.state='pending'",$event_id),ARRAY_A);
    if (!is_array($row) || $wpdb->last_error) return null;
    return ['pending'=>(int)$row['pending'],'next'=>$row['next_due']?:null];
}

function dashboard_stat(string $title,string $value,string $detail=''): void {
    printf('<div class="cv-stat"><span>%s</span><strong>%s</strong>%s</div>',esc_html($title),esc_html($value),$detail!==''?'<small>'.esc_html($detail).'</small>':'');
}

function dashboard_capacity(array $settings,array $metrics): void {
    $capacity=capacity_info($settings,$metrics);
    if (!$capacity) return;
    $label=sprintf(__('%1$s of %2$s guests','convivia'),number_format_i18n($capacity['guests']),number_format_i18n($capacity['capacity']));
    $remaining=$capacity['remaining']<0?sprintf(__('%s over capacity','convivia'),number_format_i18n(abs($capacity['remaining']))):sprintf(__('%s places remaining','convivia'),number_format_i18n($capacity['remaining']));
    printf('<div class="cv-capacity"><div><strong>%s</strong><span>%s</span></div><progress aria-label="%s" value="%d" max="100"></progress></div>',
        esc_html($label),esc_html($remaining),esc_attr__('Registration capacity','convivia'),$capacity['percent']);
}

function dashboard_event_links(int $id): void {
    echo '<nav class="cv-event-nav" aria-label="Event tools">';
    foreach (['Registrations'=>roster_url($id),'Attendees'=>party_url($id),'Characters'=>character_url($id),'Communications'=>mail_url($id),'Event day'=>door_url($id),'Settings'=>get_edit_post_link($id)] as $label=>$url)
        printf('<a href="%s">%s</a>',esc_url($url),esc_html($label));
    echo '</nav>';
}

function dashboard_lifecycle_badge(array $settings): void {
    $status=lifecycle_status($settings);
    printf('<span class="cv-badge cv-badge-%s">%s</span>',esc_attr($status),esc_html(lifecycle_labels()[$status]));
}

function dashboard_event_card($event,array $settings): void {
    $id=(int)$event->ID; $metrics=dashboard_metrics($id,$settings); $mail=dashboard_mail($id);
    echo '<article class="cv-event-card"><div class="cv-event-heading"><div>';
    printf('<h2><a href="%s">%s</a></h2><p>%s%s</p>',esc_url(dashboard_url($id)),esc_html(get_the_title($event)),
        esc_html(dashboard_event_date($settings['start'])),$settings['location']?' / '.esc_html($settings['location']):'');
    echo '</div>'; dashboard_lifecycle_badge($settings); echo '</div>';
    if ($metrics['state']==='ready') {
        echo '<div class="cv-card-metrics">';
        dashboard_stat(__('Registrations','convivia'),number_format_i18n($metrics['registrations']));
        dashboard_stat(__('Known guests','convivia'),number_format_i18n($metrics['guests']),$metrics['unknown_qty']?__('Some quantities need review','convivia'):'');
        dashboard_stat(__('Payment unconfirmed','convivia'),number_format_i18n($metrics['unpaid']));
        echo '</div>'; dashboard_capacity($settings,$metrics);
        printf('<p class="cv-revenue"><strong>%s</strong> %s%s</p>',esc_html__('Confirmed USD subtotal:','convivia'),
            esc_html(money_label($metrics['online_cents']+$metrics['cash_cents']+$metrics['check_cents'])),
            $metrics['financial_unknown']?' / '.esc_html(sprintf(__('%d excluded or needing review','convivia'),$metrics['financial_unknown'])):'');
    } else printf('<p class="cv-data-note">%s</p>',esc_html(metrics_message($metrics['state'])));
    if ($mail && $mail['pending']) printf('<p class="cv-queue-note"><span class="dashicons dashicons-clock"></span> %s</p>',esc_html(sprintf(_n('%d email queued','%d emails queued',$mail['pending'],'convivia'),$mail['pending'])));
    printf('<div class="cv-card-footer"><a class="button button-primary" href="%s">%s</a><a href="%s">%s</a></div>',
        esc_url(dashboard_url($id)),esc_html__('Manage event','convivia'),esc_url(get_edit_post_link($id)),esc_html__('Edit settings','convivia'));
    echo '</article>';
}

function dashboard_home(): void {
    $events=roster_events(); $now=wp_date('Y-m-d\TH:i');
    $groups=['upcoming'=>[],'past'=>[],'archived'=>[]];
    foreach ($events as $event) {
        $settings=event_settings($event->ID);
        $groups[event_bucket($settings,$now)][]=[$event,$settings];
    }
    foreach ($groups as $bucket=>&$items) {
        usort($items,static function($a,$b) use($bucket) {
            $first=event_sort_key($a[1]); $second=event_sort_key($b[1]);
            if ($first===$second) return strcasecmp($a[0]->post_title,$b[0]->post_title);
            // Undated events always appear after dated events.
            if ($first==='9999-12-31T23:59') return 1;
            if ($second==='9999-12-31T23:59') return -1;
            return $bucket==='upcoming'?strcmp($first,$second):strcmp($second,$first);
        });
    }
    unset($items);
    $bucket=is_string($_GET['view']??null) && isset($groups[$_GET['view']])?$_GET['view']:'upcoming';
    $page=isset($_GET['event_page']) && is_scalar($_GET['event_page'])?max(1,absint($_GET['event_page'])):1;
    $max=max(1,(int)ceil(count($groups[$bucket])/DASHBOARD_PAGE_SIZE)); $page=min($page,$max);
    echo '<div class="wrap cv-dashboard"><div class="cv-header"><div><h1>'.esc_html__('Convivia','convivia').'</h1><p>'.esc_html__('Parish event management','convivia').'</p></div>';
    printf('<a class="button button-primary cv-create" href="%s">%s</a></div>',esc_url(add_query_arg(['page'=>'convivia','setup'=>'1'],admin_url('admin.php'))),esc_html__('Add event','convivia'));
    if (!class_exists('\GFAPI')) echo '<div class="notice notice-warning inline"><p>'.esc_html__('Gravity Forms is not active. Event settings remain available, but registration and payment data cannot be loaded.','convivia').'</p></div>';
    echo '<div class="cv-overview">';
    dashboard_stat(__('Upcoming and planning','convivia'),number_format_i18n(count($groups['upcoming'])));
    dashboard_stat(__('Past events','convivia'),number_format_i18n(count($groups['past'])));
    dashboard_stat(__('Archived','convivia'),number_format_i18n(count($groups['archived'])));
    echo '</div><nav class="cv-tabs" aria-label="'.esc_attr__('Event views','convivia').'">';
    foreach (['upcoming'=>'Upcoming & planning','past'=>'Past','archived'=>'Archived'] as $key=>$label) {
        printf('<a href="%s" %s>%s <span>%d</span></a>',esc_url(add_query_arg('view',$key,dashboard_url())), $key===$bucket?'aria-current="page" class="active"':'',esc_html__($label,'convivia'),count($groups[$key]));
    }
    echo '</nav><div class="cv-event-grid">';
    foreach (array_slice($groups[$bucket],($page-1)*DASHBOARD_PAGE_SIZE,DASHBOARD_PAGE_SIZE) as [$event,$settings]) dashboard_event_card($event,$settings);
    if (!$groups[$bucket]) echo '<div class="cv-empty"><h2>'.esc_html__('No events in this view','convivia').'</h2><p>'.esc_html__('Create an event or choose another view.','convivia').'</p></div>';
    echo '</div>';
    if ($max>1) {
        echo '<div class="cv-pagination">';
        if ($page>1) printf('<a class="button" href="%s">%s</a>',esc_url(add_query_arg(['view'=>$bucket,'event_page'=>$page-1],dashboard_url())),esc_html__('Previous','convivia'));
        printf('<span>%s</span>',esc_html(sprintf(__('Page %d of %d','convivia'),$page,$max)));
        if ($page<$max) printf('<a class="button" href="%s">%s</a>',esc_url(add_query_arg(['view'=>$bucket,'event_page'=>$page+1],dashboard_url())),esc_html__('Next','convivia'));
        echo '</div>';
    }
    echo '<p class="cv-version">'.esc_html(sprintf(__('Convivia %s','convivia'),VERSION)).'</p></div>';
}

function dashboard_event($event): void {
    $id=(int)$event->ID; $settings=event_settings($id); $metrics=dashboard_metrics($id,$settings); $mail=dashboard_mail($id);
    echo '<div class="wrap cv-dashboard"><p><a href="'.esc_url(dashboard_url()).'">'.esc_html__('Back to dashboard','convivia').'</a></p><div class="cv-header"><div>';
    printf('<h1>%s</h1><p>%s%s</p>',esc_html(get_the_title($event)),esc_html(dashboard_event_date($settings['start'])), $settings['location']?' / '.esc_html($settings['location']):'');
    echo '</div>'; dashboard_lifecycle_badge($settings); echo '</div>';
    if (isset($_GET['saved'])) echo '<div class="notice notice-success inline"><p>'.esc_html__('Event status updated.','convivia').'</p></div>';
    dashboard_event_links($id);
    $facts=workspace_panel($id,$settings,$metrics,$mail);
    wizard_event_panel($id,$settings);
    echo '<div class="cv-detail-grid"><section class="cv-panel"><h2>'.esc_html__('Registration overview','convivia').'</h2>';
    if ($metrics['state']==='ready') {
        echo '<div class="cv-overview">';
        dashboard_stat(__('Registrations','convivia'),number_format_i18n($metrics['registrations']));
        dashboard_stat(__('Known guests','convivia'),number_format_i18n($metrics['guests']),$metrics['unknown_qty']?__('Some quantities unknown','convivia'):'');
        if (advance_policy($settings)) {
            dashboard_stat('Confirmed seats',number_format_i18n($metrics['confirmed_guests']));
            dashboard_stat('Provisional seats',number_format_i18n($metrics['pending_guests']));
        }
        dashboard_stat(__('Paid registrations','convivia'),number_format_i18n($metrics['paid']));
        dashboard_stat(__('Payment unconfirmed','convivia'),number_format_i18n($metrics['unpaid']));
        dashboard_stat(__('Needs payment review','convivia'),number_format_i18n($metrics['review']));
        echo '</div>'; dashboard_capacity($settings,$metrics);
        if (advance_policy($settings)) printf('<p>Provisional seats are not confirmed until full payment is recorded. <a href="%s">Review outstanding payments</a>.</p>',esc_url(add_query_arg('payment_view','outstanding',roster_url($id))));
        if ($metrics['unknown_qty']) echo '<p>'.esc_html__('Capacity is unavailable until invalid quantities are corrected.','convivia').'</p>';
    } else printf('<p>%s</p>',esc_html(metrics_message($metrics['state'])));
    echo '</section><section class="cv-panel"><h2>'.esc_html__('Payment overview','convivia').'</h2>';
    if ($metrics['state']==='ready') {
        echo '<div class="cv-overview">';
        dashboard_stat(__('Confirmed online USD','convivia'),money_label($metrics['online_cents']));
        dashboard_stat(__('Recorded cash USD','convivia'),money_label($metrics['cash_cents']));
        dashboard_stat(__('Recorded checks USD','convivia'),money_label($metrics['check_cents']));
        dashboard_stat(__('Confirmed subtotal','convivia'),money_label($metrics['online_cents']+$metrics['cash_cents']+$metrics['check_cents']));
        echo '</div><p class="description">'.esc_html__('Active registrations only; excludes refunded, ambiguous, conflicting, non-USD and unmatched records. Not a bank reconciliation.','convivia').'</p>';
        if ($metrics['financial_unknown']) printf('<p class="cv-warning">%s</p>',esc_html(sprintf(__('%d payment records excluded or requiring review.','convivia'),$metrics['financial_unknown'])));
    } else printf('<p>%s</p>',esc_html(metrics_message($metrics['state'])));
    echo '</section><section class="cv-panel"><h2>'.esc_html__('Scheduled communications','convivia').'</h2>';
    if ($mail===null) echo '<p>'.esc_html__('Queue status unavailable.','convivia').'</p>';
    elseif (!$mail['pending']) echo '<p>'.esc_html__('No pending emails.','convivia').'</p>';
    else {
        dashboard_stat(__('Pending recipients','convivia'),number_format_i18n($mail['pending']));
        printf('<p>%s</p>',esc_html(sprintf(__('Next due: %s','convivia'),get_date_from_gmt($mail['next'],get_option('date_format').' '.get_option('time_format')))));
    }
    printf('<a href="%s">%s</a></section>',esc_url(mail_url($id)),esc_html__('Manage communications','convivia'));
    echo '<section class="cv-panel"><h2>'.esc_html__('Event details','convivia').'</h2><dl class="cv-details">';
    foreach (['Starts'=>dashboard_event_date($settings['start']),'Ends'=>$settings['end']?dashboard_event_date($settings['end']):__('Not set','convivia'),
        'Location'=>$settings['location']?:__('Not set','convivia'),'Capacity'=>$settings['capacity']?:__('Not set','convivia'),
        'Fee per guest'=>$settings['fee']!=='' && money_cents($settings['fee'])!==null?money_label(money_cents($settings['fee'])):__('Not set','convivia'),
        'Registration form'=>$settings['form_id']?'#'.$settings['form_id']:__('Not connected','convivia')] as $label=>$value)
        printf('<dt>%s</dt><dd>%s</dd>',esc_html__($label,'convivia'),esc_html($value));
    echo '</dl>';
    if ($settings['registration_url']) printf('<p><a href="%s" target="_blank" rel="noopener noreferrer">%s</a></p>',esc_url($settings['registration_url']),esc_html__('Open public registration page','convivia'));
    echo '</section></div>';
    workspace_closeout_panel($id,$settings,$facts,wp_date('Y-m-d\TH:i'));
    echo '<section id="cv-event-status" class="cv-panel cv-management cv-workspace-extra"><h2>'.esc_html__('Event management','convivia').'</h2>';
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="convivia_lifecycle"><input type="hidden" name="event_id" value="'.esc_attr($id).'">';
    wp_nonce_field('convivia_lifecycle_'.$id);
    echo '<label for="cv-lifecycle">'.esc_html__('Status','convivia').'</label> <select id="cv-lifecycle" name="lifecycle">';
    foreach (lifecycle_labels() as $key=>$label) printf('<option value="%s"%s>%s</option>',esc_attr($key),selected(lifecycle_status($settings),$key,false),esc_html($label));
    echo '</select> <button class="button">'.esc_html__('Save status','convivia').'</button><p class="description">'.esc_html__('Changing this status manually does not open or close a form or stop queued email. Use the registration panel to change a generated form\'s availability.','convivia').'</p></form>';
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="convivia_duplicate"><input type="hidden" name="event_id" value="'.esc_attr($id).'">';
    wp_nonce_field('convivia_duplicate_'.$id);
    echo '<button class="button">'.esc_html__('Duplicate as new event','convivia').'</button><p class="description">'.esc_html__('Copies location, capacity and fee into a new planning draft. Dates, registration form, URL, payments, attendees and communications are not copied.','convivia').'</p></form></section></div>';
}

function dashboard(): void {
    if (!current_user_can('manage_options')) wp_die(esc_html__('Access denied.','convivia'),'', ['response'=>403]);
    if (isset($_GET['setup']) && $_GET['setup']==='1') {render_event_setup();return;}
    $id=isset($_GET['event_id']) && is_scalar($_GET['event_id'])?absint($_GET['event_id']):0;
    if (!$id) { dashboard_home();return; }
    $event=roster_event($id);
    if (!$event) wp_die(esc_html__('Event not found.','convivia'),'', ['response'=>404]);
    dashboard_event($event);
}

add_action('admin_enqueue_scripts',function(){
    if (isset($_GET['page']) && in_array($_GET['page'],['convivia','convivia-characters','convivia-communications','convivia-registrations','convivia-event-day'],true) && (current_user_can('manage_options') || current_user_can('convivia_check_in')))
        wp_enqueue_style('convivia-dashboard',plugins_url('dashboard.css',__FILE__),[],VERSION);
});

add_filter('post_row_actions',function($actions,$post){
    if ($post->post_type===EVENT_TYPE && current_user_can('manage_options'))
        $actions=['convivia_manage'=>'<a href="'.esc_url(dashboard_url($post->ID)).'">'.esc_html__('Manage event','convivia').'</a>']+$actions;
    return $actions;
},10,2);

add_action('add_meta_boxes_'.EVENT_TYPE,function(){
    add_meta_box('convivia-overview',__('Event overview','convivia'),static function($post){
        printf('<p><a class="button button-primary" href="%s">%s</a></p>',esc_url(dashboard_url($post->ID)),esc_html__('Manage event','convivia'));
    },EVENT_TYPE,'side','high');
});

add_action('admin_post_convivia_lifecycle',function(){
    if (!current_user_can('manage_options')) wp_die(esc_html__('Access denied.','convivia'),'', ['response'=>403]);
    $id=absint(door_post('event_id')); check_admin_referer('convivia_lifecycle_'.$id);
    $status=door_post('lifecycle');
    if (!roster_event($id) || !isset(lifecycle_labels()[$status])) admin_action_error(__('Invalid event or status.','convivia'),$id);
    // Separate metadata prevents a stale event editor overwriting lifecycle changes.
    $changed=update_post_meta($id,'_convivia_lifecycle',$status);
    if (!$changed && get_post_meta($id,'_convivia_lifecycle',true)!==$status) admin_action_error(__('Status could not be saved.','convivia'),$id);
    wp_safe_redirect(add_query_arg('saved','1',dashboard_url($id))); exit;
});

add_action('admin_post_convivia_duplicate',function(){
    if (!current_user_can('manage_options')) wp_die(esc_html__('Access denied.','convivia'),'', ['response'=>403]);
    $id=absint(door_post('event_id')); check_admin_referer('convivia_duplicate_'.$id);
    $event=roster_event($id);
    if (!$event) admin_action_error(__('Event not found.','convivia'),$id);
    $copy=wp_insert_post(wp_slash(['post_type'=>EVENT_TYPE,'post_status'=>'draft',
        'post_title'=>sprintf(__('%s (Copy)','convivia'),$event->post_title),'post_author'=>get_current_user_id()]),true);
    if (is_wp_error($copy) || !$copy) admin_action_error(__('Unable to duplicate the event.','convivia'),$id);
    $settings=duplicate_settings(event_settings($id)); unset($settings['lifecycle']);
    if (!update_post_meta($copy,EVENT_META,wp_slash($settings))) admin_action_error(__('Draft was created, but settings could not be copied. Check the Events list before retrying.','convivia'),$id);
    wp_safe_redirect(get_edit_post_link($copy,'raw')); exit;
});
