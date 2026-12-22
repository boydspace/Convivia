<?php
namespace Convivia;
defined('ABSPATH') || exit;

function welcome_defaults(): array {
    return ['enabled_at'=>0,'subject'=>"You're in! Get ready for {event}",
        'body'=>"Hello {name},\n\nIt's official: your place at {event} is confirmed! We're so excited to have you join us.\n\nWhen: {date}\nWhere: {location}\n\nGet ready for a memorable time together. We'll be in touch with more details as the event approaches.\n\nSee you soon!"];
}
function welcome_config(int $event): array {
    $saved=get_post_meta($event,'_convivia_welcome_email',true);
    return array_replace(welcome_defaults(),is_array($saved)?$saved:[]);
}
function welcome_time($value): int {
    return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$value)?(int)strtotime($value.' UTC'):0;
}
/** A new registration or a payment verified after opt-in, never a retroactive blast of old paid entries. */
function welcome_eligible(array $entry,array $settings,?array $record,int $event,array $config): bool {
    $enabled=(int)($config['enabled_at']??0);
    if (!$enabled || !money_cents($settings['fee']??'') || in_array($settings['lifecycle']??'planning',['completed','archived'],true) || reservation_state($entry,$settings,$record,$event)!=='confirmed') return false;
    $paid=$record?welcome_time($record['recorded_at']??''):welcome_time($entry['payment_date']??'');
    return max(welcome_time($entry['date_created']??''),$paid)>$enabled;
}
function welcome_people(array $entry,array $settings,?array $saved): array {
    $party=party_display($entry,$settings,$saved);
    if (!in_array($party['state'],['saved','imported'],true)) return [];
    $valid=validate_party($party['rows'],(int)$party['quantity']);
    if (!$valid || $valid['missing'] || $valid['invalid_pairs']) return [];
    $people=[];
    foreach ($valid['rows'] as $index=>$person) {
        $email=$person['email'];
        if ($person['first']==='' || $person['last']==='' || !is_email($email) || preg_match('/[\r\n,;]/',$email)) continue;
        $people[$index+1]=['name'=>$person['first'],'full_name'=>party_name($person),'email'=>$email];
    }
    return $people;
}
function welcome_token(int $event,int $form,int $entry,int $slot): string {
    return substr(hash('sha256',"welcome:$event:$form:$entry:$slot"),0,36);
}
function welcome_marker(int $slot,array $person): string {
    return 'w:'.$slot.':'.substr(hash('sha256',$person['full_name']."\n".strtolower($person['email'])),0,12);
}
function welcome_message(array $person,array $settings,array $config,string $title): array {
    $date=event_datetime($settings['start']??'')?\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$settings['start'],wp_timezone())->format('F j, Y \a\t g:i a T'):'';
    $tags=['name'=>$person['name'],'event'=>$title,'date'=>$date,'location'=>$settings['location']??'','registration_url'=>$settings['registration_url']??''];
    return [mail_render($config['subject'],$tags),mail_render($config['body'],$tags)];
}
function welcome_row_person(array $row,array $entry,array $settings,?array $record,int $event,array $config,?array $saved): ?array {
    if (!welcome_eligible($entry,$settings,$record,$event,$config) || (int)$row['form_id']!==(int)$settings['form_id'] || (int)$row['entry_id']!==(int)($entry['id']??0)) return null;
    if (!preg_match('/^w:([1-9]\d{0,2}):[a-f0-9]{12}$/D',$row['email_field']??'',$match)) return null;
    $slot=(int)$match[1];$person=welcome_people($entry,$settings,$saved)[$slot]??null;
    if (!$person || welcome_marker($slot,$person)!==$row['email_field'] || strcasecmp($person['email'],$row['recipient'])!==0 || welcome_token($event,(int)$row['form_id'],(int)$row['entry_id'],$slot)!==($row['token']??'')) return null;
    return $person;
}
function welcome_still_eligible(array $row,array $settings,?array $record,array $entry): bool {
    $event=(int)$row['event_id'];$config=welcome_config($event);
    if (!ensure_party_table()) return false;
    $saved=party_saved_rows($event,(int)$settings['form_id']);
    return $saved!==null && welcome_row_person($row,$entry,$settings,$record,$event,$config,$saved[(int)$row['entry_id']]??null)!==null;
}

function welcome_panel(int $event): void {
    $settings=event_settings($event);
    if (!advance_policy($settings) || empty($settings['attendee_slots'])) return;
    $config=welcome_config($event);$enabled=!empty($config['enabled_at']);
    echo '<section class="cv-mail-card"><div class="cv-mail-card-head"><h2>Welcome email</h2>'.mail_badge($enabled).'</div><p><strong>When:</strong> Full payment received. <strong>To:</strong> Every individual attendee.</p><p>Get your guests excited about the event. Each person receives a personalized email, even when two guests share an address.</p><details class="cv-mail-editor"><summary>Edit welcome email</summary>';
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="convivia_welcome_settings"><input type="hidden" name="event_id" value="'.esc_attr($event).'">';
    wp_nonce_field('convivia_welcome_settings_'.$event);
    printf('<p><label><input type="checkbox" name="enabled" value="1" %s> Automatically welcome paid attendees</label></p>',checked($enabled,true,false));
    printf('<p><label>Subject<br><input class="large-text" name="subject" required maxlength="200" value="%s"></label></p>',esc_attr($config['subject']));
    printf('<p><label>Message<br><textarea class="large-text" name="body" rows="9" required maxlength="10000">%s</textarea></label></p>',esc_textarea($config['body']));
    echo '<p class="description">Personalize with {name}, {event}, {date}, {location}, {registration_url}. Applies to new registrations or payments after enabling, not already-paid registrations.</p><button class="button button-primary">Save welcome email</button></form></details>';
    [$subject,$body]=welcome_message(['name'=>'Alex'],$settings,$config,get_the_title($event));
    printf('<details class="cv-mail-editor"><summary>Preview saved welcome email</summary><p class="description">Example using the name Alex. No email is sent.</p><div class="cv-mail-example"><strong>%s</strong><pre>%s</pre></div></details></section>',esc_html($subject),esc_html($body));
}
add_action('admin_post_convivia_welcome_settings',function(){
    if (!current_user_can('manage_options')) wp_die('Access denied.','',['response'=>403]);
    $event=absint(mail_post_text('event_id'));check_admin_referer('convivia_welcome_settings_'.$event);
    if (!roster_event($event) || !advance_policy(event_settings($event))) mail_redirect($event,'error');
    $enabled=mail_post_text('enabled')==='1';$subject=trim(mail_post_text('subject'));$body=trim(mail_post_text('body'));
    if (!mail_subject_valid($subject) || $body==='' || strlen($body)>10000 || strpos($body,"\0")!==false) mail_redirect($event,'invalid');
    $old=welcome_config($event);
    if ($enabled && (!mail_context($event) || !ensure_party_table() || !ensure_mail_tables() || !ensure_mail_cron())) mail_redirect($event,'error');
    $next=['enabled_at'=>$enabled?((int)$old['enabled_at']?:time()):0,'subject'=>$subject,'body'=>$body];
    if ($next!==$old && !update_post_meta($event,'_convivia_welcome_email',wp_slash($next))) mail_redirect($event,'error');
    mail_redirect($event,'saved');
});

/** Each attendee gets their own unique campaign: repeated cron runs cannot create duplicate welcomes. */
add_action(MAIL_HOOK,function(){
    if (get_option('convivia_mail_schema')!==MAIL_SCHEMA || !class_exists('\GFAPI')) return;
    global $wpdb;[$campaigns,$deliveries]=mail_tables();
    foreach (roster_events() as $event) {
        $eventId=(int)$event->ID;$config=welcome_config($eventId);
        if (empty($config['enabled_at'])) continue;
        $context=mail_context($eventId);if (!$context || !ensure_party_table()) continue;
        [$settings,$cash]=$context;$form=(int)$settings['form_id'];$entries=mail_entries($form);$saved=party_saved_rows($eventId,$form);
        if ($entries===null || $saved===null || !ticket_event_open($settings,time())) continue;
        foreach ($entries as $entry) {
            $id=(int)$entry['id'];if (!welcome_eligible($entry,$settings,$cash[$id]??null,$eventId,$config)) continue;
            if (!ticket_people($entry,$settings,$saved[$id]??null)) continue;
            foreach (welcome_people($entry,$settings,$saved[$id]??null) as $slot=>$person) {
                $token=welcome_token($eventId,$form,$id,$slot);
                if ($wpdb->get_var($wpdb->prepare("SELECT id FROM $campaigns WHERE token=%s",$token))) continue;
                [$subject,$body]=welcome_message($person,$settings,$config,get_the_title($eventId));
                if (!mail_subject_valid($subject) || strlen($body)>20000) continue;
                $now=current_time('mysql',true);
                if ($wpdb->insert($campaigns,['token'=>$token,'event_id'=>$eventId,'form_id'=>$form,'email_field'=>welcome_marker($slot,$person),'audience'=>'attendee_welcome','subject'=>$subject,'created_by'=>0,'created_at'=>$now,'due_at'=>$now,'state'=>'building'])!==1) continue;
                $cid=(int)$wpdb->insert_id;
                $ok=$wpdb->insert($deliveries,['campaign_id'=>$cid,'entry_id'=>$id,'recipient'=>$person['email'],'subject'=>$subject,'body'=>$body,'state'=>'pending','updated_at'=>$now])===1;
                $wpdb->update($campaigns,['state'=>$ok?'queued':'cancelled'],['id'=>$cid,'state'=>'building']);
            }
        }
    }
},4);
