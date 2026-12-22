<?php
namespace Convivia;
defined('ABSPATH') || exit;

function ticket_manager_url(int $event): string {return mail_url($event,'tickets');}
function ticket_design_url(int $event): string {return add_query_arg(['page'=>'convivia','event_id'=>$event,'event_view'=>'setup','settings_section'=>'tickets'],admin_url('admin.php'));}
function ticket_design_panel(int $event): void {
    $d=ticket_design($event);
    echo '<section class="cv-mail-card"><h2>Ticket designer</h2><p>Customize the PDF attached to the welcome email. Save, then open a sample PDF to check the design. Artwork is optional; the attendee name and QR code are always included.</p>';
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="convivia_ticket_design"><input type="hidden" name="event_id" value="'.esc_attr($event).'">';wp_nonce_field('convivia_ticket_design_'.$event);
    foreach(['eyebrow'=>'Small heading','heading'=>'Event title','details'=>'Event details','footer'=>'Instructions / custom text'] as $key=>$label)printf('<p><label><strong>%s</strong><br><textarea name="%s" rows="%d" maxlength="300" class="large-text">%s</textarea></label></p>',esc_html($label),esc_attr($key),in_array($key,['details','footer'],true)?3:1,esc_textarea($d[$key]));
    echo '<p>Available placeholders: {event}, {name}, {date}, {location}, {quantity}.</p>';
    foreach(['background'=>'Ticket background','foreground'=>'Text color','accent'=>'Accent color'] as $key=>$label)printf('<p><label>%s <input type="color" name="%s" value="%s"></label></p>',esc_html($label),esc_attr($key),esc_attr($d[$key]));
    printf('<p><label>Title font <select name="font"><option value="serif"%s>Classic serif</option><option value="sans"%s>Modern sans-serif</option></select></label> <label>QR position <select name="layout"><option value="right"%s>Right</option><option value="left"%s>Left</option></select></label></p>',selected($d['font'],'serif',false),selected($d['font'],'sans',false),selected($d['layout'],'right',false),selected($d['layout'],'left',false));
    printf('<p><label>Ticket orientation <select name="orientation"><option value="landscape"%s>Landscape (wide)</option><option value="portrait"%s>Portrait (phone-friendly)</option></select></label> <span class="description">QR position applies only to landscape tickets.</span></p>',selected($d['orientation'],'landscape',false),selected($d['orientation'],'portrait',false));
    foreach(['logo'=>'Logo','art'=>'Background artwork'] as $key=>$label){
        $id=(int)$d[$key];$url=$id?wp_get_attachment_image_url($id,'thumbnail'):'';
        printf('<div class="cv-ticket-image"><p><strong>%s</strong></p><input type="hidden" name="%s" value="%d"><img alt="" src="%s" style="max-width:180px;max-height:90px" %s><p><button type="button" class="button cv-ticket-pick">Choose image</button> <button type="button" class="button cv-ticket-remove">Remove image</button></p></div>',esc_html($label),esc_attr($key),$id,esc_url($url?:''),$url?'':'hidden');
    }
    printf('<p><label>Text backing <select name="panel"><option value="solid"%s>Solid background for readability</option><option value="clear"%s>Show artwork behind text</option></select></label></p>',selected($d['panel'],'solid',false),selected($d['panel'],'clear',false));
    echo '<p class="description">Use JPEG, PNG or WebP from the Media Library. Background artwork covers the ticket; transparent PNG and WebP images retain their transparency. The QR is always black on white for readability. Preview the saved PDF to verify contrast and text fit.</p><button class="button button-primary">Save ticket design</button></form>';
    $preview=wp_nonce_url(add_query_arg(['action'=>'convivia_ticket_preview','event_id'=>$event],admin_url('admin-post.php')),'convivia_ticket_preview_'.$event);
    printf('<p><a class="button" href="%s" target="_blank" rel="noopener">Preview saved PDF (sample only)</a></p></section>',esc_url($preview));
}
add_action('admin_enqueue_scripts',function(){
    if (!current_user_can('manage_options')) return;
    $page=$_GET['page']??'';
    $view=$_GET['event_view']??'';
    $design=$page==='convivia'&&$view==='setup'&&($_GET['settings_section']??'')==='tickets';
    $delivery=($page==='convivia-communications'||($page==='convivia'&&$view==='communications'))&&mail_tab($_GET)==='tickets';
    if($design||$delivery){
        if($design)wp_enqueue_media();wp_enqueue_script('convivia-ticket-admin',plugins_url('ticket-admin.js',__FILE__),['jquery'],VERSION,true);
    }
});
add_action('admin_post_convivia_ticket_design',function(){
    if(!current_user_can('manage_options'))wp_die('Access denied.','',['response'=>403]);
    $event=absint(mail_post_text('event_id'));check_admin_referer('convivia_ticket_design_'.$event);
    if(!roster_event($event))wp_die('Event unavailable.');
    $d=ticket_design_defaults();$ok=true;
    foreach(['eyebrow','heading','details','footer'] as $key){$d[$key]=sanitize_textarea_field(mail_post_text($key));if(strlen($d[$key])>300)$ok=false;}
    if($d['heading']==='')$ok=false;
    foreach(['background','foreground','accent'] as $key){$d[$key]=mail_post_text($key);if(!preg_match('/^#[a-f0-9]{6}$/iD',$d[$key]))$ok=false;}
    foreach(['font'=>['serif','sans'],'layout'=>['left','right'],'panel'=>['solid','clear'],'orientation'=>['landscape','portrait']] as $key=>$allowed){$d[$key]=mail_post_text($key);if(!in_array($d[$key],$allowed,true))$ok=false;}
    foreach(['logo','art'] as $key){$d[$key]=absint(mail_post_text($key));if($d[$key]&&!ticket_pdf_image($d[$key]))$ok=false;}
    if($ok&&$d!==ticket_design($event))$ok=(bool)update_post_meta($event,'_convivia_ticket_design',wp_slash($d));
    wp_safe_redirect(add_query_arg('ticket_notice',$ok?'saved':'error',ticket_design_url($event)));exit;
});
function ticket_pdf_response(string $bytes): void {
    door_portal_headers();header('Content-Type: application/pdf');header('Content-Disposition: inline; filename="admission-ticket.pdf"');header('Content-Length: '.strlen($bytes));echo $bytes;exit;
}
add_action('admin_post_convivia_ticket_preview',function(){
    if(!current_user_can('manage_options'))wp_die('Access denied.','',['response'=>403]);
    $event=absint($_GET['event_id']??0);check_admin_referer('convivia_ticket_preview_'.$event);
    if(!roster_event($event))wp_die('Event unavailable.');
    try{ticket_pdf_response(ticket_pdf_for($event,['name'=>'Alex Example','quantity'=>1],event_settings($event),''));}catch(\Throwable $e){wp_die('Unable to generate ticket. Please review the ticket artwork.');}
});
function ticket_resend_marker(int $slot,array $person): string {
    return 'r:'.$slot.':'.substr(hash('sha256',serialize([$person['name'],strtolower($person['email']),$person['quantity'],$person['party_quantity']])),0,12);
}
function ticket_resend_person(array $row,array $settings,?array $record,array $entry): ?array {
    $event=(int)$row['event_id'];$form=(int)$row['form_id'];$id=(int)$row['entry_id'];
    if($form!==(int)$settings['form_id']||$id!==(int)($entry['id']??0)||!ticket_eligible($entry,$settings,$record,$event,time())||!preg_match('/^r:(0|[1-9][0-9]{0,2}):[a-f0-9]{12}$/D',$row['email_field']??'',$m))return null;
    $slot=(int)$m[1];$person=ticket_people_current($event,$entry,$settings)[$slot]??null;
    return $person&&$person['email']!==''&&strcasecmp($person['email'],$row['recipient'])===0&&ticket_resend_marker($slot,$person)===$row['email_field']?['slot'=>$slot,'person'=>$person]:null;
}
function ticket_manager_screen(int $event): void {
    echo '<p><a href="'.esc_url(ticket_design_url($event)).'">Edit ticket design in Settings</a> &middot; <a href="'.esc_url(mail_url($event,'history')).'">View email activity</a></p>';
    echo '<section class="cv-mail-card"><h2>Send or resend tickets</h2><p>Choose individual guests, a registration party, or all eligible guests. Each receives their own PDF attachment. Unpaid, expired and incomplete registrations are excluded.</p>';
    $context=mail_context($event);if(!$context||!ensure_party_table()){echo '<p>Registration data unavailable.</p></section>';return;}
    [$settings,$cash]=$context;$form=(int)$settings['form_id'];$entries=mail_entries($form);$saved=party_saved_rows($event,$form);
    if($entries===null||$saved===null){echo '<p>Roster unavailable.</p></section>';return;}
    echo '<form method="post" id="cv-ticket-resend" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="convivia_ticket_resend"><input type="hidden" name="event_id" value="'.esc_attr($event).'"><input type="hidden" name="batch" value="'.esc_attr(bin2hex(random_bytes(16))).'">';wp_nonce_field('convivia_ticket_resend_'.$event);
    echo '<p><label><input type="checkbox" id="cv-ticket-select-all"> Select everyone</label> <strong id="cv-ticket-selection" aria-live="polite"></strong></p>';
    $count=0;foreach($entries as $entry){$id=(int)$entry['id'];if(!ticket_eligible($entry,$settings,$cash[$id]??null,$event,time()))continue;
        $people=array_filter(ticket_people($entry,$settings,$saved[$id]??null),fn($p)=>$p['email']!=='');if(!$people)continue;
        printf('<fieldset class="cv-ticket-party"><legend><strong>%s (#%d)</strong></legend><label><input type="checkbox" class="cv-ticket-select-party"> Select whole party</label>',esc_html(door_name($entry,$settings['mapping'])),$id);
        foreach($people as $slot=>$person){$count++;$code=ticket_code($event,$form,$id,$slot,$person,wp_salt('auth'));printf('<p><label><input type="checkbox" class="cv-ticket-recipient" name="tickets[]" value="%s"> %s <span class="description">(%s)</span></label></p>',esc_attr($code),esc_html($person['name']),esc_html($person['email']));}
        echo '</fieldset>';
    }
    if(!$count)echo '<p>No eligible recipients.</p>';else echo '<p><label><input type="checkbox" required name="confirmed" value="1"> I confirm sending a new ticket email to the selected recipients.</label></p><button class="button button-primary">Queue selected tickets</button>';
    echo '</form></section>';
}
add_action('admin_post_convivia_ticket_resend',function(){
    if(!current_user_can('manage_options'))wp_die('Access denied.','',['response'=>403]);
    $event=absint(mail_post_text('event_id'));check_admin_referer('convivia_ticket_resend_'.$event);
    $codes=$_POST['tickets']??[];$batch=mail_post_text('batch');$context=mail_context($event);
    if(mail_post_text('confirmed')!=='1'||!preg_match('/^[a-f0-9]{32}$/D',$batch)||!is_array($codes)||!count($codes)||count($codes)>MAIL_MAX_RECIPIENTS||!$context||!ensure_party_table()||!ensure_mail_tables()||!ensure_mail_cron())mail_redirect($event,'invalid');
    [$settings,$cash]=$context;$form=(int)$settings['form_id'];$saved=party_saved_rows($event,$form);$entries=mail_entries($form);
    if($saved===null||$entries===null)mail_redirect($event,'error');
    $byId=[];foreach($entries as $entry)$byId[(int)$entry['id']]=$entry;
    $selected=[];foreach($codes as $code){
        if(!is_string($code))mail_redirect($event,'invalid');$parts=ticket_parse($code);
        if(!$parts||$parts[0]!==$event||$parts[1]!==$form)mail_redirect($event,'invalid');
        [,,$id,$slot]=$parts;$entry=$byId[$id]??null;
        if(!$entry||!ticket_eligible($entry,$settings,$cash[$id]??null,$event,time()))mail_redirect($event,'invalid');
        $person=ticket_people($entry,$settings,$saved[$id]??null)[$slot]??null;
        if(!$person||!$person['email']||!ticket_matches($code,$event,$form,$id,$slot,$person,wp_salt('auth')))mail_redirect($event,'invalid');
        $selected[$code]=[$id,$slot,$person];
    }
    global $wpdb;[$campaigns,$deliveries]=mail_tables();$now=current_time('mysql',true);$title=get_the_title($event);$subject='Your admission ticket: '.$title;
    if(!mail_subject_valid($subject))mail_redirect($event,'invalid');
    $ok=true;foreach($selected as $code=>[$id,$slot,$person]){
        $token=substr(hash('sha256','resend:'.$batch.':'.$code),0,36);
        if($wpdb->get_var($wpdb->prepare("SELECT id FROM $campaigns WHERE token=%s",$token)))continue;
        if($wpdb->insert($campaigns,['token'=>$token,'event_id'=>$event,'form_id'=>$form,'email_field'=>ticket_resend_marker($slot,$person),'audience'=>'admission_resend','subject'=>$subject,'created_by'=>get_current_user_id(),'created_at'=>$now,'due_at'=>$now,'state'=>'building'])!==1){$ok=false;continue;}
        $cid=(int)$wpdb->insert_id;$body="Hello {$person['name']},\n\nAttached is your admission ticket for $title. Please show the QR code at check-in.\n\nWe look forward to seeing you!";
        $inserted=$wpdb->insert($deliveries,['campaign_id'=>$cid,'entry_id'=>$id,'recipient'=>$person['email'],'subject'=>$subject,'body'=>$body,'state'=>'pending','updated_at'=>$now])===1;
        if($wpdb->update($campaigns,['state'=>$inserted?'queued':'cancelled'],['id'=>$cid,'state'=>'building'])!==1||!$inserted)$ok=false;
    }
    mail_redirect($event,$ok?'queued':'error');
});
