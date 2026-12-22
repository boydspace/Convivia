<?php
namespace Convivia;
defined('ABSPATH') || exit;

if (isset($_GET['convivia_ticket']) && !defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE',true);

function ticket_enabled(int $event): bool {return get_post_meta($event,'_convivia_ticket_email',true)==='1';}
function ticket_event_open(array $settings,int $now): bool {
    $end=door_portal_expiry($settings);
    return $end>$now;
}
function ticket_eligible(array $entry,array $settings,?array $record,int $event,int $now): bool {
    if (!ticket_event_open($settings,$now) || ($entry['status']??'')!=='active' || (int)($entry['form_id']??0)!==(int)$settings['form_id'] || !guest_quantity($entry,$settings['mapping'])) return false;
    $fee=money_cents($settings['fee']??'');
    if ($fee===null) return false;
    return $fee===0 ? !$record && empty($entry['payment_status']) && empty($entry['transaction_id']) : reservation_state($entry,$settings,$record,$event)==='confirmed';
}
/** Named tickets use one slot per person. Ordinary unnamed registrations retain party check-in. */
function ticket_people(array $entry,array $settings,?array $saved): array {
    $quantity=guest_quantity($entry,$settings['mapping']);if (!$quantity) return [];
    $contact=mail_address($entry,$settings['mapping']);
    $party=party_display($entry,$settings,$saved);
    if (in_array($party['state'],['saved','imported'],true)) {
        $valid=validate_party($party['rows'],$quantity);
        if (!$valid || $valid['missing'] || $valid['invalid_pairs']) return [];
        $people=[];
        foreach ($valid['rows'] as $i=>$person) {
            if ($person['first']==='' || $person['last']==='') return [];
            $email=$person['email'];if (!is_email($email) || preg_match('/[\r\n,;]/',$email)) $email=$contact;
            $people[$i+1]=['name'=>party_name($person),'email'=>$email,'quantity'=>1,'party_quantity'=>$quantity];
        }
        return $people;
    }
    if ($saved || individual_names_expected($settings)) return [];
    $name=door_name($entry,$settings['mapping']);
    return $name!==''?[0=>['name'=>$name,'email'=>$contact,'quantity'=>$quantity,'party_quantity'=>$quantity]]:[];
}
function ticket_code(int $event,int $form,int $entry,int $slot,array $person,string $key): string {
    $payload="cv1.$event.$form.$entry.$slot";
    $identity=serialize([$person['name'],strtolower($person['email']),$person['quantity'],$person['party_quantity']]);
    return $payload.'.'.substr(hash_hmac('sha256',$payload.'|'.$identity,$key),0,32);
}
function ticket_parse(string $code): ?array {
    if (!preg_match('/^cv1\.([1-9][0-9]{0,11})\.([1-9][0-9]{0,11})\.([1-9][0-9]{0,11})\.(0|[1-9][0-9]{0,2})\.[a-f0-9]{32}$/D',$code,$m)) return null;
    return array_map('intval',array_slice($m,1,4));
}
function ticket_matches(string $code,int $event,int $form,int $entry,int $slot,array $person,string $key): bool {
    return hash_equals(ticket_code($event,$form,$entry,$slot,$person,$key),$code);
}
function ticket_url(string $code): string {return add_query_arg('convivia_ticket',$code,home_url('/'));}
function ticket_email_token(string $code): string {return substr(hash('sha256','ticket-email:'.$code),0,36);}
function ticket_people_current(int $event,array $entry,array $settings): ?array {
    if (!ensure_party_table()) return null;
    $saved=party_saved_rows($event,(int)$settings['form_id']);
    return $saved===null?null:ticket_people($entry,$settings,$saved[(int)$entry['id']]??null);
}
function ticket_email_row_valid(array $row,array $settings,?array $record,array $entry): bool {
    $event=(int)$row['event_id'];$form=(int)$row['form_id'];$id=(int)$row['entry_id'];
    if (!ticket_enabled($event) || $form!==(int)$settings['form_id'] || $id!==(int)($entry['id']??0) || !ticket_eligible($entry,$settings,$record,$event,time()) || !preg_match('/^t:(0|[1-9][0-9]{0,2})$/D',$row['email_field']??'',$m)) return false;
    $slot=(int)$m[1];$person=ticket_people_current($event,$entry,$settings)[$slot]??null;
    return $person && $person['email']!=='' && strcasecmp($person['email'],$row['recipient'])===0 && hash_equals(ticket_email_token(ticket_code($event,$form,$id,$slot,$person,wp_salt('auth'))),$row['token']??'');
}
function ticket_settings_panel(int $event): void {
    $enabled=ticket_enabled($event);
    echo '<section class="cv-mail-card"><div class="cv-mail-card-head"><h2>Admission tickets</h2>'.mail_badge($enabled).'</div><p>Send a private printable QR ticket to each eligible attendee after full payment (or free registration). Existing eligible registrations without a ticket email will be included when enabled. Named guests without an email use the registration contact; unnamed parties receive one party ticket.</p>';
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="convivia_ticket_settings"><input type="hidden" name="event_id" value="'.esc_attr($event).'">';
    wp_nonce_field('convivia_ticket_settings_'.$event);
    printf('<button name="enabled" value="%s" class="button %s">%s</button></form><p class="description">Opening a ticket from Event day does not send email. Disabling automatic tickets stops new messages and skips pending messages; issued tickets remain valid only while the registration and payment are eligible.</p></section>',$enabled?'0':'1',$enabled?'':'button-primary',$enabled?'Disable ticket emails':'Enable and send eligible tickets');
}
add_action('admin_post_convivia_ticket_settings',function(){
    if (!current_user_can('manage_options')) wp_die('Access denied.','',['response'=>403]);
    $event=absint(door_post('event_id'));check_admin_referer('convivia_ticket_settings_'.$event);
    if (!roster_event($event)) mail_redirect($event,'error');
    $enable=door_post('enabled')==='1';
    if ($enable && (!is_ssl() || wp_parse_url(home_url('/'),PHP_URL_SCHEME)!=='https' || !ticket_event_open(event_settings($event),time()) || !mail_context($event) || !ensure_party_table() || !ensure_mail_tables() || !ensure_mail_cron())) mail_redirect($event,'error');
    $value=$enable?'1':'0';update_post_meta($event,'_convivia_ticket_email',$value);
    mail_redirect($event,get_post_meta($event,'_convivia_ticket_email',true)===$value?'saved':'error');
});
add_action(MAIL_HOOK,function(){
    if (get_option('convivia_mail_schema')!==MAIL_SCHEMA || !class_exists('\\GFAPI') || wp_parse_url(home_url('/'),PHP_URL_SCHEME)!=='https') return;
    global $wpdb;[$campaigns,$deliveries]=mail_tables();
    foreach (roster_events() as $event) {
        $eid=(int)$event->ID;if (!ticket_enabled($eid)) continue;
        $context=mail_context($eid);if (!$context || !ensure_party_table()) continue;
        [$settings,$cash]=$context;$fid=(int)$settings['form_id'];$entries=mail_entries($fid);$saved=party_saved_rows($eid,$fid);
        if ($entries===null || $saved===null) continue;
        foreach ($entries as $entry) {
            $id=(int)$entry['id'];if (!ticket_eligible($entry,$settings,$cash[$id]??null,$eid,time())) continue;
            foreach (ticket_people($entry,$settings,$saved[$id]??null) as $slot=>$person) {
                if (!$person['email']) continue;
                $code=ticket_code($eid,$fid,$id,$slot,$person,wp_salt('auth'));$token=ticket_email_token($code);
                if ($wpdb->get_var($wpdb->prepare("SELECT id FROM $campaigns WHERE token=%s",$token))) continue;
                $title=get_the_title($event);$subject='Your admission ticket: '.$title;
                $body="Hello {$person['name']},\n\nYour admission ticket for $title is ready. Open this private link to show the QR code on your phone or print the ticket:\n\n".ticket_url($code)."\n\nAdmission: {$person['quantity']} guest(s). Please keep your ticket private and show it at check-in.\n";
                if (!mail_subject_valid($subject) || strlen($body)>20000) continue;
                $now=current_time('mysql',true);
                if ($wpdb->insert($campaigns,['token'=>$token,'event_id'=>$eid,'form_id'=>$fid,'email_field'=>'t:'.$slot,'audience'=>'admission_ticket','subject'=>$subject,'created_by'=>0,'created_at'=>$now,'due_at'=>$now,'state'=>'building'])!==1) continue;
                $cid=(int)$wpdb->insert_id;
                $ok=$wpdb->insert($deliveries,['campaign_id'=>$cid,'entry_id'=>$id,'recipient'=>$person['email'],'subject'=>$subject,'body'=>$body,'state'=>'pending','updated_at'=>$now])===1;
                $wpdb->update($campaigns,['state'=>$ok?'queued':'cancelled'],['id'=>$cid,'state'=>'building']);
            }
        }
    }
},5);

function ticket_document(?array $person=null,string $title='',array $settings=[],string $code=''): void {
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Admission ticket</title><link rel="stylesheet" href="'.esc_url(add_query_arg('ver',VERSION,plugins_url('event-day.css',__FILE__))).'"></head><body class="cv-door-front cv-ticket-page"><main class="cv-ticket-card">';
    if (!$person) echo '<h1>Ticket unavailable</h1><p>This ticket is invalid, expired or no longer eligible. Contact the event organizer.</p>';
    else {
        printf('<p class="cv-ticket-label">ADMISSION TICKET</p><h1>%s</h1><p>%s</p><h2>%s</h2><p>%d guest%s</p><div id="cv-ticket-qr" data-ticket-code="%s" aria-label="Admission QR code"></div><p>Show this QR code at check-in. Keep this ticket private.</p><button type="button" class="button button-primary cv-ticket-print">Print ticket</button><details><summary>Manual ticket code</summary><input readonly aria-label="Ticket code" value="%s"></details>',esc_html($title),esc_html(dashboard_event_date($settings['start']).' / '.$settings['location']),esc_html($person['name']),$person['quantity'],$person['quantity']===1?'':'s',esc_attr($code),esc_attr($code));
    }
    echo '</main><script defer src="'.esc_url(add_query_arg('ver',VERSION,plugins_url('door-qr.js',__FILE__))).'"></script><script defer src="'.esc_url(add_query_arg('ver',VERSION,plugins_url('ticket-view.js',__FILE__))).'"></script></body></html>';
}
add_action('template_redirect',function(){
    if (!isset($_GET['convivia_ticket'])) return;
    door_portal_headers();
    $code=is_string($_GET['convivia_ticket'])?$_GET['convivia_ticket']:'';$parts=ticket_parse($code);
    if (is_ssl() && $parts) {
        [$event,$form,$id,$slot]=$parts;$context=mail_context($event);
        if ($context && (int)$context[0]['form_id']===$form) {
            [$settings,$cash]=$context;$entry=\GFAPI::get_entry($id);
            if (is_array($entry) && (int)($entry['id']??0)===$id && ticket_eligible($entry,$settings,$cash[$id]??null,$event,time())) {
                $person=ticket_people_current($event,$entry,$settings)[$slot]??null;
                if ($person && ticket_matches($code,$event,$form,$id,$slot,$person,wp_salt('auth'))) {ticket_document($person,get_the_title($event),$settings,$code);exit;}
            }
        }
    }
    status_header(403);ticket_document();exit;
},0);

function ticket_scan_panel(int $event): void {
    echo '<section class="cv-ticket-scanner"><h3>Scan admission ticket</h3><div class="cv-ticket-scan-tools"><button type="button" class="button button-primary" id="cv-ticket-camera">Start camera</button><button type="button" class="button" id="cv-ticket-stop" hidden>Stop camera</button></div><video id="cv-ticket-video" autoplay muted playsinline hidden></video><p id="cv-ticket-camera-status" role="status">Use the camera or enter the ticket code with a scanner or keyboard.</p>';
    printf('<form method="post" action="%s" class="cv-door-action" id="cv-ticket-scan-form"><input type="hidden" name="action" value="convivia_ticket_scan"><input type="hidden" name="operation" value="check"><input type="hidden" name="event_id" value="%d">',esc_url(door_form_url()),$event);
    door_form_nonce('convivia_ticket_scan_'.$event);
    echo '<label for="cv-ticket-code" class="screen-reader-text">Ticket code</label><input id="cv-ticket-code" name="ticket_code" type="text" maxlength="110" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="Scan or enter ticket code" required><button class="button">Check in ticket</button></form></section>';
}
function ticket_admin_links(int $event,int $form,int $entry,array $people): void {
    if (!$people) return;
    echo '<details class="cv-ticket-admin-links"><summary>Admission tickets</summary><ul>';
    foreach ($people as $slot=>$person) printf('<li><a href="%s" target="_blank" rel="noopener noreferrer">View ticket: %s</a></li>',esc_url(ticket_url(ticket_code($event,$form,$entry,$slot,$person,wp_salt('auth')))),esc_html($person['name']));
    echo '</ul></details>';
}
add_action('admin_post_convivia_ticket_scan',function(){
    if (!door_access()) wp_die('Access denied.','',['response'=>403]);
    $event=absint(door_post('event_id'));if (!door_event($event) || door_post('operation')!=='check') wp_die('Access denied.','',['response'=>403]);
    door_verify_nonce('convivia_ticket_scan_'.$event);
    $code=trim(door_post('ticket_code'));$parts=ticket_parse($code);
    if (!$parts || $parts[0]!==$event) door_redirect($event,'ticket-invalid');
    [, $form,$id,$slot]=$parts;$context=door_context($event);
    if (!$context || (int)$context[0]['form_id']!==$form) door_redirect($event,'ticket-invalid');
    [$settings,,$cash]=$context;$entry=\GFAPI::get_entry($id);
    if (!is_array($entry) || (int)($entry['id']??0)!==$id || !ticket_eligible($entry,$settings,$cash[$id]??null,$event,time())) door_redirect($event,'ticket-invalid');
    $person=ticket_people_current($event,$entry,$settings)[$slot]??null;
    if (!$person || !ticket_matches($code,$event,$form,$id,$slot,$person,wp_salt('auth'))) door_redirect($event,'ticket-invalid');
    $rows=door_active_rows($form,$event);$directory=individual_directory($event,[$entry],$settings);$qty=guest_quantity($entry,$settings['mapping']);
    if ($rows===null || $directory===null || !$qty) door_redirect($event,'ticket-review',$id);
    $row=$rows[$id]??null;$people=$directory[$id]??[];
    if (in_array(door_check_state($entry,$settings,$row,$event),['changed','conflict'],true) || individual_roster_state($row,$people)!=='ready') door_redirect($event,'ticket-review',$id);
    if ($row && ($row['mode']??'party')==='party') door_redirect($event,'ticket-used',$id,$person['name']);
    $user=door_actor();$now=current_time('mysql',true);
    if ($slot===0) {
        if (!individual_party_allowed($settings,$people) || !door_can_check($entry,$settings,$row,$cash[$id]??null,$event)) door_redirect($event,'ticket-review',$id);
        global $wpdb;[$table]=door_tables();
        if ($wpdb->query($wpdb->prepare("INSERT IGNORE INTO $table (event_id,form_id,entry_id,active_entry,guests,checked_by,checked_at) VALUES (%d,%d,%d,%d,%d,%d,%s)",$event,$form,$id,$id,$qty,$user,$now))===1) door_redirect($event,'checked',$id,$person['name']);
    } else {
        if (!isset($people[$slot]) || $people[$slot]['name']!==$person['name']) door_redirect($event,'ticket-review',$id);
        if (isset(individual_payload($row)['active'][$slot])) door_redirect($event,'ticket-used',$id,$person['name']);
        $p=individual_change($row,$people,$slot,'check',$user,$now);
        if ($p && individual_write($event,$form,$id,$qty,$row,$p,$user,$now)) door_redirect($event,'individual-checked',$id,$person['name']);
    }
    door_redirect($event,'ticket-review',$id);
});
