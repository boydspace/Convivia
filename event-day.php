<?php
namespace Convivia;
defined('ABSPATH') || exit;

const DOOR_SCHEMA = '2';
const DOOR_CAP = 'convivia_check_in';
const DOOR_ROLE = 'convivia_door';

function door_access(): bool {
    return door_front_active() || current_user_can('manage_options') || current_user_can(DOOR_CAP);
}
function door_event(int $id): ?\WP_Post {
    $event=roster_event($id);
    if (door_front_active()) return $id===door_front_event_id()?$event:null;
    return $event && (current_user_can('manage_options') || in_array($event->post_status,['publish','private'],true)) ? $event : null;
}
function door_admin_access(): bool { return !door_front_active() && current_user_can('manage_options'); }
function door_actor(): int { return door_front_active()?0:get_current_user_id(); }
function door_actor_label(int $id): string { return $id?'#'.$id:'Volunteer access'; }
function door_form_url(): string { return door_front_active()?door_front_url(door_front_event_id()):admin_url('admin-post.php'); }
function door_form_nonce(string $action): void {
    if (door_front_active()) printf('<input type="hidden" name="cv_door_csrf" value="%s">',esc_attr(door_front_csrf($action)));
    else wp_nonce_field($action);
}
function door_verify_nonce(string $action): void {
    if (!door_front_active()) {check_admin_referer($action);return;}
    if (!hash_equals(door_front_csrf($action),door_post('cv_door_csrf'))) wp_die('Invalid check-in session.','',['response'=>403]);
}
add_action('admin_init',function() {
    if (current_user_can('manage_options') && !get_role(DOOR_ROLE)) add_role(DOOR_ROLE,__('Convivia Door Volunteer','convivia'),['read'=>true,DOOR_CAP=>true]);
});
function door_tables(): array {
    global $wpdb;
    return [$wpdb->prefix.'convivia_checkins',$wpdb->prefix.'convivia_walkins'];
}
function ensure_door_tables(): bool {
    if (get_option('convivia_door_schema')===DOOR_SCHEMA) return true;
    global $wpdb;
    require_once ABSPATH.'wp-admin/includes/upgrade.php';
    [$checkins,$walkins]=door_tables(); $charset=$wpdb->get_charset_collate();
    dbDelta("CREATE TABLE $checkins (
        id bigint unsigned NOT NULL AUTO_INCREMENT,
        event_id bigint unsigned NOT NULL,
        form_id bigint unsigned NOT NULL,
        entry_id bigint unsigned NOT NULL,
        active_entry bigint unsigned DEFAULT NULL,
        guests bigint unsigned NOT NULL,
        mode varchar(20) NOT NULL DEFAULT 'party',
        expected_guests bigint unsigned DEFAULT NULL,
        individuals longtext DEFAULT NULL,
        revision bigint unsigned NOT NULL DEFAULT 1,
        checked_by bigint unsigned NOT NULL,
        checked_at datetime NOT NULL,
        undone_by bigint unsigned DEFAULT NULL,
        undone_at datetime DEFAULT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY active_entry (active_entry),
        KEY event_id (event_id)
    ) $charset;");
    dbDelta("CREATE TABLE $walkins (
        id bigint unsigned NOT NULL AUTO_INCREMENT,
        token char(36) NOT NULL,
        event_id bigint unsigned NOT NULL,
        form_id bigint unsigned NOT NULL,
        entry_id bigint unsigned DEFAULT NULL,
        created_by bigint unsigned NOT NULL,
        created_at datetime NOT NULL,
        state varchar(20) NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY token (token),
        KEY event_id (event_id)
    ) $charset;");
    foreach ([$checkins,$walkins] as $table)
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($table)))!==$table) return false;
    foreach ([[$checkins,'active_entry'],[$walkins,'token']] as [$table,$key]) {
        $index=$wpdb->get_row($wpdb->prepare("SHOW INDEX FROM $table WHERE Key_name=%s",$key),ARRAY_A);
        if (!is_array($index) || (int)($index['Non_unique']??1)!==0 || ($index['Column_name']??'')!==$key) return false;
    }
    $columns=$wpdb->get_col("SHOW COLUMNS FROM $checkins",0);
    if (!is_array($columns) || array_diff(['mode','expected_guests','individuals','revision'],$columns)) return false;
    update_option('convivia_door_schema',DOOR_SCHEMA,false); return true;
}

function door_context(int $event_id): ?array {
    if (!door_event($event_id) || !class_exists('\GFAPI') || !ensure_cash_table() || !ensure_door_tables()) return null;
    $settings=event_settings($event_id); $form_id=(int)$settings['form_id'];
    $form=$form_id?\GFAPI::get_form($form_id):null;
    if (!is_array($form) || !empty($form['is_trash']) || shared_form($event_id,$form_id) || !roster_mapping_valid($settings,$form)) return null;
    $cash=active_cash_rows($form_id);
    return $cash===null?null:[$settings,$form,$cash];
}
function door_active_rows(int $form_id,int $event_id): ?array {
    global $wpdb;
    [$table]=door_tables();
    $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE active_entry IS NOT NULL AND (form_id=%d OR event_id=%d)",$form_id,$event_id),ARRAY_A);
    if (!is_array($rows) || $wpdb->last_error) return null;
    $out=[];
    foreach ($rows as $row) $out[(int)$row['entry_id']]=$row;
    return $out;
}
function door_name(array $entry,array $mapping): string {
    return mapped_value($entry,$mapping,'full_name') ?: trim(mapped_value($entry,$mapping,'first_name').' '.mapped_value($entry,$mapping,'last_name'));
}
function door_payment(array $entry,?array $record,int $event_id): string {
    return $record && (int)$record['event_id']!==$event_id ? 'conflict' : entry_payment_state($entry,$record);
}
function door_check_state(array $entry,array $settings,?array $row,int $event_id): string {
    if (!$row) return 'waiting';
    if ((int)$row['event_id']!==$event_id || (int)$row['form_id']!==(int)$settings['form_id']) return 'conflict';
    $quantity=guest_quantity($entry,$settings['mapping']);
    if (($row['mode']??'party')==='individual') {
        if (!$quantity || $quantity!==(int)$row['expected_guests'] || !individual_payload($row) || (int)$row['guests']>$quantity || !(int)$row['guests']) return 'changed';
        return (int)$row['guests']===$quantity?'checked':'partial';
    }
    return $quantity===(int)$row['guests']?'checked':'changed';
}
function door_can_check(array $entry,array $settings,?array $row,?array $payment=null,int $event=0): bool {
    return !$row && ($entry['status']??'')==='active' && (int)($entry['form_id']??0)===(int)$settings['form_id']
        && guest_quantity($entry,$settings['mapping'])!==null
        && (!advance_policy($settings) || reservation_state($entry,$settings,$payment,$event)==='confirmed');
}
function door_summary(array $entries,array $settings,array $rows,array $cash,int $event_id): array {
    $totals=['registrations'=>0,'guests'=>0,'unknown'=>0,'checked_groups'=>0,'checked_guests'=>0,'unmatched'=>0,'changed'=>0,'review'=>0];
    $seen=[];
    foreach ($entries as $entry) {
        $id=(int)($entry['id']??0);
        if (!$id || isset($seen[$id]) || ($entry['status']??'')!=='active' || (int)($entry['form_id']??0)!==(int)$settings['form_id']) continue;
        $seen[$id]=true; $totals['registrations']++;
        $qty=guest_quantity($entry,$settings['mapping']);
        if ($qty===null) $totals['unknown']++; else $totals['guests']+=$qty;
        if (advance_policy($settings)?reservation_state($entry,$settings,$cash[$id]??null,$event_id)!=='confirmed':!in_array(door_payment($entry,$cash[$id]??null,$event_id),['online','cash'],true)) $totals['review']++;
        $state=door_check_state($entry,$settings,$rows[$id]??null,$event_id);
        if ($state==='changed') $totals['changed']++;
    }
    foreach ($rows as $row) {
        if ((int)$row['event_id']!==$event_id) continue;
        $totals['checked_groups']++; $totals['checked_guests']+=(int)$row['guests'];
        if (!isset($seen[(int)$row['entry_id']])) $totals['unmatched']++;
    }
    return $totals;
}

/** Walk-ins write only configured contact and quantity fields of compatible types. */
function walkin_mapping(array $settings,array $form): ?array {
    $mapping=$settings['mapping']; $types=[];
    foreach ($form['fields']??[] as $field) {
        if (!is_object($field)) continue;
        $types[(string)$field->id]=(string)$field->type;
        foreach ($field->inputs??[] as $input) if (is_array($input) && !empty($input['id'])) $types[(string)$input['id']]=(string)$field->type;
    }
    if (empty($mapping['full_name']) && (empty($mapping['first_name']) || empty($mapping['last_name']))) return null;
    $out=[]; $used=[];
    foreach (['full_name'=>['text'],'first_name'=>['text','name'],'last_name'=>['text','name'],
        'email'=>['email','text'],'quantity'=>!empty($settings['generated_form'])?['number','text','quantity','select']:['number','text','quantity']] as $key=>$allowed) {
        // With full-name mapping, still populate separately configured first and last name fields.
        $field=$mapping[$key]??'';
        if (!$field) continue;
        if (!isset($types[$field]) || !in_array($types[$field],$allowed,true) || isset($used[$field])) return null;
        $used[$field]=true; $out[$key]=$field;
    }
    return $out;
}
function walkin_entry(array $input,array $settings,array $mapping,string $currency): ?array {
    $first=trim((string)($input['first']??'')); $last=trim((string)($input['last']??''));
    $quantity=(string)($input['quantity']??''); $email=trim((string)($input['email']??''));
    if ($first==='' || strlen($first)>100 || strlen($last)>100 || !preg_match('/^[1-9]\d{0,3}$/D',$quantity)
        || (!isset($mapping['quantity']) && $quantity!=='1') || ($email!=='' && (!isset($mapping['email']) || !is_email($email) || strlen($email)>254 || preg_match('/[\r\n,;]/',$email)))) return null;
    if (!empty($settings['generated_form']) && ($quantity!=='1' || $last==='')) return null;
    $entry=['form_id'=>(int)$settings['form_id'],'status'=>'active','currency'=>$currency];
    $values=['first_name'=>sanitize_text_field($first),'last_name'=>sanitize_text_field($last),'full_name'=>sanitize_text_field(trim($first.' '.$last)),
        'email'=>$email,'quantity'=>$quantity];
    if ($values['first_name']==='') return null;
    foreach ($mapping as $key=>$field) $entry[$field]=$values[$key];
    if (!empty($settings['generated_form'])) {
        $slot=$settings['attendee_slots'][0]??[];
        if (empty($slot['first']) || empty($slot['last'])) return null;
        $entry[$slot['first']]=$values['first_name'];$entry[$slot['last']]=$values['last_name'];
        if (!empty($slot['email'])) $entry[$slot['email']]=$email;
    }
    return $entry;
}
function door_url(int $event_id=0): string {
    if (door_front_active()) return door_front_url(door_front_event_id());
    if ($event_id && door_admin_access()) return dashboard_view_url($event_id,'day');
    return add_query_arg(['page'=>'convivia-event-day','event_id'=>$event_id],admin_url('admin.php'));
}
function door_post(string $key): string {
    return is_string($_POST[$key]??null)?wp_unslash($_POST[$key]):'';
}
function door_redirect(int $event_id,string $notice,int $entry_id=0,string $detail=''): void {
    if (($_SERVER['HTTP_X_CONVIVIA_AJAX']??'')==='1' && door_access() && door_event($event_id)) {
        ob_start();door_workspace($event_id);$html=ob_get_clean();
        wp_send_json(['ok'=>!in_array($notice,['error','walkin-error','walkin-roster-review','ticket-invalid','ticket-used','ticket-review'],true),'message'=>door_notice_text($notice).($detail!==''?' ' . $detail:''),'html'=>$html,'entry_id'=>$entry_id,'welcome_name'=>in_array($notice,['checked','individual-checked'],true)?$detail:'']);
    }
    $url=add_query_arg('door_notice',$notice,door_url($event_id));
    if ($entry_id) $url.='#convivia-arrival-'.$entry_id;
    wp_safe_redirect($url); exit;
}
function door_notice_text(string $notice): string {
    return ['checked'=>'Party checked in.','undone'=>'Check-in reversed.','cash'=>'Offline payment recorded.','walkin'=>'Walk-in registered. Review payment and check in the party.',
        'error'=>'Action not completed. Refresh and verify the registration or ledger before trying again.','walkin-error'=>'The walk-in was not confirmed. Check the roster before trying again.','individual-checked'=>'Attendee checked in.','individual-undone'=>'Attendee check-in reversed.','walkin-roster-review'=>'Walk-in registered, but the individual roster needs review.','ticket-invalid'=>'Ticket invalid, expired, unpaid or for a different event.','ticket-used'=>'Ticket already checked in. No additional arrival recorded.','ticket-review'=>'Ticket needs attendance review. Refresh and verify the roster.'][$notice]??'';
}
add_action('admin_menu',function(){
    if (current_user_can('manage_options')) add_submenu_page('convivia',__('Event day','convivia'),__('Event day','convivia'),'manage_options','convivia-event-day',__NAMESPACE__.'\\door_screen');
    elseif (current_user_can(DOOR_CAP)) add_menu_page(__('Convivia Event Day','convivia'),__('Event day','convivia'),DOOR_CAP,'convivia-event-day',__NAMESPACE__.'\\door_screen',\Convivia\menu_icon(),27);
},30);

add_action('admin_enqueue_scripts',function($hook){
    if ((($_GET['page']??'')==='convivia-event-day' || (($_GET['page']??'')==='convivia' && ($_GET['event_view']??'')==='day')) && door_access()) {
        wp_enqueue_script('convivia-event-day',plugins_url('event-day.js',__FILE__),[],VERSION,true);
        if (door_admin_access()) wp_enqueue_script('convivia-door-qr',plugins_url('door-qr.js',__FILE__),[],VERSION,true);
        wp_enqueue_script('convivia-ticket-reader',plugins_url('ticket-qr-reader.js',__FILE__),[],VERSION,true);
        wp_enqueue_script('convivia-ticket-scan',plugins_url('ticket-scan.js',__FILE__),['convivia-event-day','convivia-ticket-reader'],VERSION,true);
        wp_enqueue_style('convivia-event-day',plugins_url('event-day.css',__FILE__),[],VERSION);
    }
});

function door_screen(): void {
    if (!door_access()) wp_die(esc_html__('Access denied.','convivia'));
    $event_id=isset($_GET['event_id']) && is_scalar($_GET['event_id'])?absint($_GET['event_id']):0;
    echo '<div class="wrap cv-dashboard cv-event-workspace convivia-door">';
    $inside=$event_id && door_event($event_id) && door_admin_access();
    if ($inside) dashboard_event_header($event_id,'day');
    else { echo '<h1>'.esc_html__('Event day','convivia').'</h1>';
    echo '<form method="get" action="'.esc_url(admin_url('admin.php')).'" class="convivia-door-picker"><input type="hidden" name="page" value="convivia-event-day"><label for="convivia-door-event" class="screen-reader-text">'.esc_html__('Event','convivia').'</label><select id="convivia-door-event" name="event_id"><option value="0">'.esc_html__('Choose an event','convivia').'</option>';
    foreach (roster_events() as $event) if (door_event($event->ID)) printf('<option value="%d"%s>%s</option>',$event->ID,selected($event_id,$event->ID,false),esc_html(get_the_title($event)));
    echo '</select> <button class="button">'.esc_html__('Open event','convivia').'</button></form>';
    if (!$event_id || !door_event($event_id)){echo '</div>';return;} }
    $notice=is_string($_GET['door_notice']??null)?$_GET['door_notice']:'';
    if (door_notice_text($notice)!=='' && in_array($notice,['error','walkin-error','ticket-invalid','ticket-used','ticket-review'],true)) admin_error_dialog(door_notice_text($notice));
    else if(door_notice_text($notice)!=='') printf('<div class="notice notice-success"><p>%s</p></div>',esc_html(door_notice_text($notice)));
    if (!$inside) echo '<h2>'.esc_html(get_the_title($event_id)).'</h2>';
    if (door_admin_access()) door_front_admin_panel($event_id);
    if (($_GET['print']??'')!=='1') ticket_scan_panel($event_id);
    door_workspace($event_id);echo '</div>';
}

function door_workspace(int $event_id): void {
    echo '<div id="convivia-door-workspace">';
    if (!door_access() || !door_event($event_id)) {echo '<p>Check-in unavailable.</p></div>';return;}
    $context=door_context($event_id);
    if (!$context) {
        echo '<p>'.esc_html__('This event needs an available, dedicated Gravity Forms registration form, valid field mappings, and available ledgers.','convivia').'</p>';
        if (door_admin_access() && ensure_door_tables()) render_door_history($event_id);
        echo '</div>';return;
    }
    [$settings,$form,$cash]=$context; $form_id=(int)$settings['form_id'];
    $entries=mail_entries($form_id); $rows=door_active_rows($form_id,$event_id);
    if ($entries===null || $rows===null) {
        echo '<p>'.esc_html__('Roster could not be verified or exceeds 1,000 entries. No roster actions are enabled.','convivia').'</p>';
        if (door_admin_access()) render_door_history($event_id);
        echo '</div>';return;
    }
    $directory=individual_directory($event_id,$entries,$settings);
    if ($directory===null) {echo '<p>Individual roster unavailable. Refresh before managing attendance.</p></div>';return;}
    if (isset($_GET['print']) && $_GET['print']==='1' && door_admin_access()) {
        individual_print($event_id,$entries,$settings,$rows,$cash,$directory);echo '</div>';return;
    }
    $ticket_saved=door_admin_access() && is_ssl()?party_saved_rows($event_id,$form_id):null;
    $totals=door_summary($entries,$settings,$rows,$cash,$event_id);
    $roster_review=0;
    foreach ($rows as $entry_id=>$row) if ((int)$row['event_id']===$event_id && individual_roster_state($row,$directory[$entry_id]??[])!=='ready') $roster_review++;
    if ($roster_review) printf('<div class="notice notice-warning"><p>%d individual check-in record(s) need review because saved attendee details changed.</p></div>',$roster_review);
    echo '<div class="convivia-door-stats">';
    foreach (['registrations'=>'Registrations','guests'=>'Known expected guests','checked_groups'=>'Registrations with arrivals','checked_guests'=>'Guests checked in','review'=>'Payment not confirmed'] as $key=>$label)
        printf('<div><span>%s</span><strong>%s</strong></div>',esc_html__($label,'convivia'),esc_html(number_format_i18n($totals[$key])));
    echo '</div>';
    if ($totals['unknown'] || $totals['changed'] || $totals['unmatched'])
        printf('<div class="notice notice-warning"><p>%s</p></div>',esc_html(sprintf(__('Review needed: %d invalid quantities, %d changed checked-in quantities, %d check-ins no longer in the active roster. Attendance includes all active check-in records.','convivia'),$totals['unknown'],$totals['changed'],$totals['unmatched'])));
    if (!door_front_active()) render_walkin($event_id,$settings,$form);
    if (door_admin_access()) {
        $url=wp_nonce_url(add_query_arg(['action'=>'convivia_door_export','event_id'=>$event_id],admin_url('admin-post.php')),'convivia_door_export_'.$event_id);
        printf('<p><a class="button" href="%s">%s</a> <a class="button" href="%s">%s</a> <a class="button" href="%s">%s</a></p>',esc_url($url),esc_html__('Export attendance CSV','convivia'),esc_url(roster_url($event_id)),esc_html__('Registration management','convivia'),esc_url(add_query_arg('print','1',door_url($event_id))),esc_html__('Printable attendee and character roster','convivia'));
        printf('<p><a class="button" href="%s">Send or resend tickets</a></p>',esc_url(ticket_manager_url($event_id)));
    }
    echo '<div class="convivia-door-tools"><label for="convivia-arrival-search">'.esc_html__('Find an attendee','convivia').'</label><input id="convivia-arrival-search" type="search" autocomplete="off" placeholder="'.esc_attr__('Name or entry number','convivia').'"><label for="convivia-arrival-filter" class="screen-reader-text">'.esc_html__('Filter arrivals','convivia').'</label><select id="convivia-arrival-filter"><option value="all">'.esc_html__('All registrations','convivia').'</option><option value="waiting">'.esc_html__('Not checked in','convivia').'</option><option value="checked">'.esc_html__('Checked in','convivia').'</option><option value="review">'.esc_html__('Review payment or attendance','convivia').'</option></select><a class="button cv-door-refresh" href="'.esc_url(door_url($event_id)).'">'.esc_html__('Refresh','convivia').'</a></div>';
    echo '<p id="convivia-arrival-count" aria-live="polite"></p><div class="convivia-arrival-list">';
    $payment_labels=['cash'=>'Offline paid','online'=>'Paid online','unpaid'=>'Payment not confirmed','refunded'=>'Refunded','review'=>'Review payment','conflict'=>'Payment conflict'];
    $check_labels=['waiting'=>'Not checked in','checked'=>'Checked in','partial'=>'Partially checked in','changed'=>'Guest count changed','conflict'=>'Check-in conflict'];
    foreach ($entries as $entry) {
        $id=(int)$entry['id']; $name=door_name($entry,$settings['mapping']); $qty=guest_quantity($entry,$settings['mapping']);
        $record=$cash[$id]??null; $check=$rows[$id]??null;
        $payment=door_payment($entry,$record,$event_id); $state=door_check_state($entry,$settings,$check,$event_id);
        $confirmed=!advance_policy($settings) || reservation_state($entry,$settings,$record,$event_id)==='confirmed';
        $people=$directory[$id]??[];
        $roster_problem=individual_roster_state($check,$people)!=='ready';
        $search=$name.' #'.$id;
        foreach ($people as $person) $search.=' '.$person['name'].' '.$person['character'];
        $review=$roster_problem || !$confirmed || !in_array($payment,['cash','online'],true) || in_array($state,['changed','conflict'],true) || $qty===null || (individual_names_expected($settings)&&count($people)!==$qty);
        printf('<article id="convivia-arrival-%d" class="convivia-arrival" data-search="%s" data-state="%s" data-review="%s"><div class="convivia-arrival-name"><h3>%s</h3><span>#%d  /  %s</span></div><div class="convivia-arrival-status"><span class="convivia-pill %s">%s</span><span class="convivia-pill %s">%s</span></div><div class="convivia-arrival-actions">',
            $id,esc_attr($search),esc_attr($state),$review?'1':'0',esc_html($name?:__('Unnamed registration','convivia')),$id,
            esc_html($qty===null?__('Invalid guest count','convivia'):sprintf(_n('%d guest','%d guests',$qty,'convivia'),$qty)),
            in_array($payment,['cash','online'],true)?'good':'warn',esc_html($payment==='cash'?sprintf(__('%s recorded','convivia'),offline_method_label($record)):__($payment_labels[$payment],'convivia')),
            $state==='checked'?'good':($state==='waiting'?'neutral':'warn'),esc_html__($check_labels[$state],'convivia'));
        if (!$confirmed) echo '<p class="convivia-pill warn">Advance payment not confirmed. Refer to the event organizer.</p>';
        if (individual_party_allowed($settings,$people) && door_can_check($entry,$settings,$check,$record,$event_id)) door_action($event_id,$id,0,'check',$qty,__('Check in party','convivia'),true);
        if ($check && ($check['mode']??'party')==='party' && (int)$check['event_id']===$event_id && (int)$check['form_id']===$form_id)
            door_action($event_id,$id,(int)$check['id'],'undo',0,__('Undo check-in','convivia'),false);
        if (!door_front_active() && !advance_policy($settings) && cash_allowed($entry,$settings,$record)) {
            $amount=expected_cash($entry,$settings);
            door_action($event_id,$id,0,'cash',$amount,sprintf(__('Record cash %s','convivia'),money_label($amount)),false);
            door_action($event_id,$id,0,'cash',$amount,sprintf(__('Record check %s','convivia'),money_label($amount)),false,'check');
        }
        echo '</div>'; individual_panel($event_id,$entry,$settings,$check,$people,$confirmed); if ($ticket_saved!==null && ticket_eligible($entry,$settings,$record,$event_id,time())) ticket_admin_links($event_id,$form_id,$id,ticket_people($entry,$settings,$ticket_saved[$id]??null)); echo '</article>';
    }
    if (!$entries) echo '<p>'.esc_html__('No registrations yet.','convivia').'</p>';
    echo '</div>';
    if (door_admin_access()) render_door_history($event_id);
    echo '</div>';
}
function door_action(int $event_id,int $entry_id,int $record_id,string $operation,int $amount,string $label,bool $primary,string $method='cash'): void {
    echo '<form method="post" action="'.esc_url(door_form_url()).'" class="cv-door-action">';
    foreach (['action'=>'convivia_door_action','event_id'=>$event_id,'entry_id'=>$entry_id,'record_id'=>$record_id,'operation'=>$operation,'amount'=>$amount] as $key=>$value)
        printf('<input type="hidden" name="%s" value="%s">',esc_attr($key),esc_attr($value));
    printf('<input type="hidden" name="method" value="%s">',esc_attr($method));
    if ($operation==='cash' && $method==='check') printf('<input type="text" name="reference" maxlength="30" placeholder="%s" aria-label="%s">',esc_attr__('Check number (optional)','convivia'),esc_attr__('Check number','convivia'));
    door_form_nonce("convivia_door_{$event_id}_{$entry_id}_{$record_id}_{$operation}");
    printf('<button class="button%s">%s</button></form>',$primary?' button-primary':'',esc_html($label));
}

function render_walkin(int $event_id,array $settings,array $form): void {
    if (advance_policy($settings)) {echo '<p>Walk-in registration is disabled for this advance-payment event.</p>';return;}
    $mapping=walkin_mapping($settings,$form);
    if ($mapping===null) {echo '<p>'.esc_html__('Walk-ins require compatible, distinct name and optional email/quantity field mappings.','convivia').'</p>';return;}
    $token=wp_generate_uuid4();
    echo '<details class="convivia-walkin"><summary>'.esc_html__('Add walk-in registration','convivia').'</summary>';
    echo '<p>'.esc_html__('Records a walk-in in Gravity Forms without running its payment or email workflows. Record cash or check separately, then check the attendee in. Generated forms use one registration per walk-in.','convivia').'</p>';
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="convivia_door_walkin"><input type="hidden" name="event_id" value="'.esc_attr($event_id).'"><input type="hidden" name="token" value="'.esc_attr($token).'">';
    wp_nonce_field('convivia_door_walkin_'.$event_id.'_'.$token);
    echo '<div class="convivia-walkin-grid">';
    printf('<label>%s<input name="first" required maxlength="100" autocomplete="off"></label><label>%s<input name="last" required maxlength="100" autocomplete="off"></label>',esc_html__('First name','convivia'),esc_html__('Last name','convivia'));
    if (isset($mapping['email'])) printf('<label>%s<input type="email" name="email" maxlength="254" autocomplete="off"></label>',esc_html__('Email (optional)','convivia'));
    if (isset($mapping['quantity']) && empty($settings['generated_form'])) printf('<label>%s<input name="quantity" type="number" required min="1" max="9999" value="1"></label>',esc_html__('Guests','convivia'));
    else echo '<input type="hidden" name="quantity" value="1">';
    echo '</div><p><button class="button button-primary">'.esc_html__('Register walk-in','convivia').'</button></p></form></details>';
}
add_action('admin_post_convivia_door_walkin',function(){
    if (!door_access()) wp_die(esc_html__('Access denied.','convivia'),'', ['response'=>403]);
    $event_id=absint(door_post('event_id')); $token=door_post('token');
    if (!mail_token($token)) door_redirect($event_id,'error');
    check_admin_referer('convivia_door_walkin_'.$event_id.'_'.$token);
    $context=door_context($event_id);
    if (!$context) door_redirect($event_id,'error');
    [$settings,$form]=$context;
    if (advance_policy($settings)) door_redirect($event_id,'error');
    $mapping=walkin_mapping($settings,$form);
    $currency=class_exists('\GFCommon') ? \GFCommon::get_currency() : '';
    $entry=$mapping && $currency ? walkin_entry(['first'=>door_post('first'),'last'=>door_post('last'),'email'=>door_post('email'),'quantity'=>door_post('quantity')],$settings,$mapping,$currency):null;
    if (!$entry || !ensure_party_table()) door_redirect($event_id,'error');
    global $wpdb; [, $table]=door_tables();
    $ok=$wpdb->insert($table,['token'=>$token,'event_id'=>$event_id,'form_id'=>(int)$settings['form_id'],'created_by'=>get_current_user_id(),'created_at'=>current_time('mysql',true),'state'=>'creating']);
    if ($ok!==1) door_redirect($event_id,'walkin-error');
    $request=(int)$wpdb->insert_id;
    $id=\GFAPI::add_entry($entry);
    if (!is_int($id) || !$id) {
        $wpdb->update($table,['state'=>'failed'],['id'=>$request]); door_redirect($event_id,'walkin-error');
    }
    $wpdb->update($table,['entry_id'=>$id,'state'=>'created'],['id'=>$request]);
    if (guest_quantity($entry,$settings['mapping'])===1 && trim(door_post('last'))!=='') {
        $person=blank_attendee();$person['first']=door_post('first');$person['last']=door_post('last');$person['email']=door_post('email');
        $valid=validate_party([$person],1);
        if (!$valid || !party_write($event_id,(int)$settings['form_id'],$id,0,$valid['rows'])) door_redirect($event_id,'walkin-roster-review',$id);
    }
    door_redirect($event_id,'walkin',$id);
});

add_action('admin_post_convivia_door_action',function(){
    if (!door_access()) wp_die(esc_html__('Access denied.','convivia'),'', ['response'=>403]);
    $event_id=absint(door_post('event_id')); $id=absint(door_post('entry_id')); $record_id=absint(door_post('record_id'));
    $amount=absint(door_post('amount')); $op=door_post('operation');
    if (!$id || !in_array($op,['check','undo','cash'],true)) door_redirect($event_id,'error');
    if (door_front_active() && ($event_id!==door_front_event_id() || !in_array($op,['check','undo'],true))) wp_die('Access denied.','',['response'=>403]);
    door_verify_nonce("convivia_door_{$event_id}_{$id}_{$record_id}_{$op}");
    $context=door_context($event_id);
    if (!$context) door_redirect($event_id,'error');
    [$settings,$form,$cash]=$context; $form_id=(int)$settings['form_id'];
    $entry=\GFAPI::get_entry($id);
    if (!is_array($entry) || (int)$entry['form_id']!==$form_id || ($entry['status']??'')!=='active') door_redirect($event_id,'error');
    $rows=door_active_rows($form_id,$event_id);
    if ($rows===null) door_redirect($event_id,'error');
    $row=$rows[$id]??null; $now=current_time('mysql',true); $user=door_actor();
    global $wpdb; [$table]=door_tables();
    if ($op==='check') {
        $directory=individual_directory($event_id,[$entry],$settings);
        if ($directory===null || !individual_party_allowed($settings,$directory[$id]??[])) door_redirect($event_id,'error',$id);
    }
    if ($op==='check' && !$record_id && door_can_check($entry,$settings,$row,$cash[$id]??null,$event_id) && $amount===guest_quantity($entry,$settings['mapping'])) {
        $ok=$wpdb->query($wpdb->prepare("INSERT IGNORE INTO $table (event_id,form_id,entry_id,active_entry,guests,checked_by,checked_at) VALUES (%d,%d,%d,%d,%d,%d,%s)",$event_id,$form_id,$id,$id,$amount,$user,$now));
        if ($ok===1) door_redirect($event_id,'checked',$id);
    } elseif ($op==='undo' && $record_id && $row && ($row['mode']??'party')==='party' && (int)$row['id']===$record_id) {
        $ok=$wpdb->query($wpdb->prepare("UPDATE $table SET active_entry=NULL,undone_by=%d,undone_at=%s WHERE id=%d AND event_id=%d AND form_id=%d AND entry_id=%d AND mode='party' AND active_entry IS NOT NULL",$user,$now,$record_id,$event_id,$form_id,$id));
        if ($ok===1) door_redirect($event_id,'undone',$id);
    } elseif ($op==='cash' && !advance_policy($settings) && !$record_id && cash_allowed($entry,$settings,$cash[$id]??null) && $amount===expected_cash($entry,$settings)) {
        $method=door_post('method')?:'cash'; $reference=door_post('reference');
        if (offline_insert($event_id,$form_id,$id,$amount,$method,$reference)) door_redirect($event_id,'cash',$id);
    }
    door_redirect($event_id,'error',$id);
});

function csv_safe($value): string {
    $value=(string)$value;
    return preg_match('/^[\s\x00-\x1f]*[=+\-@]|^[\t\r\n]/u',$value) ? "'".$value : $value;
}
function door_csv_row(array $entry,array $settings,?array $cash,?array $check,int $event_id): array {
    $mapping=$settings['mapping'];
    $state=door_check_state($entry,$settings,$check,$event_id);
    $payment=door_payment($entry,$cash,$event_id);
    if ($payment==='cash' && offline_method($cash)==='check') $payment='check';
    $cash_matches=$cash && (int)$cash['event_id']===$event_id;
    $check_matches=$check && (int)$check['event_id']===$event_id && (int)$check['form_id']===(int)$settings['form_id'];
    return array_map(__NAMESPACE__.'\\csv_safe',[(int)$entry['id'],door_name($entry,$mapping),mapped_value($entry,$mapping,'email'),mapped_value($entry,$mapping,'phone'),
        guest_quantity($entry,$mapping)??'',$payment,$entry['payment_status']??'',$entry['currency']??'',$entry['payment_amount']??'',
        $cash_matches?number_format((int)$cash['amount_cents']/100,2,'.',''):'',$state,$check_matches?(int)$check['guests']:'',$check_matches?$check['checked_at']:'']);
}
add_action('admin_post_convivia_door_export',function(){
    if (!current_user_can('manage_options')) wp_die(esc_html__('Access denied.','convivia'),'', ['response'=>403]);
    $event_id=isset($_GET['event_id']) && is_scalar($_GET['event_id'])?absint($_GET['event_id']):0;
    check_admin_referer('convivia_door_export_'.$event_id);
    $context=door_context($event_id);
    if (!$context) wp_die(esc_html__('Roster unavailable.','convivia'));
    [$settings,$form,$cash]=$context; $form_id=(int)$settings['form_id'];
    $entries=mail_entries($form_id); $rows=door_active_rows($form_id,$event_id);
    if ($entries===null || $rows===null) wp_die(esc_html__('Roster unavailable or incomplete.','convivia'));
    nocache_headers(); header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="convivia-event-'.$event_id.'-attendance.csv"');
    $stream=fopen('php://output','w');
    fwrite($stream,"\xEF\xBB\xBF");
    fputcsv($stream,['Entry ID','Name','Email','Phone','Registered guests','Payment classification','GF payment status','GF currency','GF payment amount','Recorded offline USD','Check-in state','Checked-in guests','Checked in UTC'],',','"','');
    $seen=[];
    foreach ($entries as $entry) {
        $id=(int)$entry['id']; $seen[$id]=true;
        fputcsv($stream,door_csv_row($entry,$settings,$cash[$id]??null,$rows[$id]??null,$event_id),',','"','');
    }
    foreach ($rows as $row) if ((int)$row['event_id']===$event_id && !isset($seen[(int)$row['entry_id']]))
        fputcsv($stream,[(int)$row['entry_id'],'','','','','','','','','','unmatched',(int)$row['guests'],$row['checked_at']],',','"','');
    fclose($stream); exit;
});


function render_door_history(int $event_id): void {
    global $wpdb;
    [$checkins,$walkins]=door_tables();
    $page=isset($_GET['check_page']) && is_scalar($_GET['check_page'])?max(1,min(100000,absint($_GET['check_page']))):1;
    $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $checkins WHERE event_id=%d ORDER BY id DESC LIMIT 50 OFFSET %d",$event_id,($page-1)*50),ARRAY_A);
    echo '<h2>'.esc_html__('Check-in history','convivia').'</h2>';
    if (!is_array($rows)) {echo '<p>'.esc_html__('History unavailable.','convivia').'</p>';return;}
    echo '<table class="widefat striped"><thead><tr>';
    foreach (['Form / entry','Guests','Check-in UTC / user ID','Undo UTC / user ID','Action'] as $label) echo '<th>'.esc_html__($label,'convivia').'</th>';
    echo '</tr></thead><tbody>';
    foreach ($rows as $row) {
        printf('<tr><td>%d / #%d</td><td>%d</td><td>%s / %s</td><td>%s</td><td>',(int)$row['form_id'],(int)$row['entry_id'],(int)$row['guests'],
            esc_html($row['checked_at']),esc_html(door_actor_label((int)$row['checked_by'])),esc_html($row['undone_at']?$row['undone_at'].' / '.door_actor_label((int)$row['undone_by']):''));
        if (($row['mode']??'party')==='individual') {
            $p=individual_payload($row);
            if ($p) {
                echo '<details><summary>Individual activity</summary><ul>';
                foreach ($p['history'] as $item) printf('<li>%s / %s / %s / %s</li>',esc_html($item['name']??''),esc_html($item['operation']??''),esc_html($item['at']??''),esc_html(door_actor_label((int)($item['by']??0))));
                echo '</ul></details>';
            }
        }
        if ($row['active_entry']!==null) {
            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" class="cv-door-action"><input type="hidden" name="action" value="convivia_door_undo_record">';
            printf('<input type="hidden" name="event_id" value="%d"><input type="hidden" name="record_id" value="%d">',$event_id,$row['id']);
            printf('<input type="hidden" name="revision" value="%d">',(int)$row['revision']);
            wp_nonce_field('convivia_door_undo_record_'.$event_id.'_'.$row['id']);
            echo '<button class="button">'.esc_html(($row['mode']??'party')==='individual'?'Reverse entire individual record':'Undo record').'</button></form>';
        }
        echo '</td></tr>';
    }
    if (!$rows) echo '<tr><td colspan="5">'.esc_html__('No history yet.','convivia').'</td></tr>';
    echo '</tbody></table><p>';
    if ($page>1) printf('<a class="button" href="%s">%s</a> ',esc_url(add_query_arg('check_page',$page-1,door_url($event_id))),esc_html__('Previous','convivia'));
    if (count($rows)===50) printf('<a class="button" href="%s">%s</a>',esc_url(add_query_arg('check_page',$page+1,door_url($event_id))),esc_html__('Next','convivia'));
    echo '</p>';
    $requests=$wpdb->get_results($wpdb->prepare("SELECT entry_id,created_by,created_at,state FROM $walkins WHERE event_id=%d ORDER BY id DESC LIMIT 25",$event_id),ARRAY_A);
    if ($requests) {
        echo '<details><summary>'.esc_html__('Recent walk-in requests (last 25)','convivia').'</summary><ul>';
        foreach ($requests as $request) printf('<li>%s / #%d / %s / %s</li>',esc_html($request['created_at']),(int)$request['created_by'],esc_html($request['entry_id']?'Entry #'.$request['entry_id']:__('Entry not confirmed','convivia')),esc_html($request['state']));
        echo '</ul></details>';
    }
}

add_action('admin_post_convivia_door_undo_record',function(){
    if (!current_user_can('manage_options')) wp_die(esc_html__('Access denied.','convivia'),'', ['response'=>403]);
    $event_id=absint(door_post('event_id')); $record_id=absint(door_post('record_id')); $revision=absint(door_post('revision'));
    check_admin_referer('convivia_door_undo_record_'.$event_id.'_'.$record_id);
    if (!door_event($event_id) || !ensure_door_tables()) door_redirect($event_id,'error');
    global $wpdb; [$table]=door_tables();
    $ok=$wpdb->query($wpdb->prepare("UPDATE $table SET active_entry=NULL,undone_by=%d,undone_at=%s,revision=revision+1 WHERE id=%d AND event_id=%d AND revision=%d AND active_entry IS NOT NULL",get_current_user_id(),current_time('mysql',true),$record_id,$event_id,$revision));
    door_redirect($event_id,$ok===1?'undone':'error');
});
