<?php
namespace Convivia;
defined('ABSPATH') || exit;

const CHARACTER_SCHEMA='1';
const CHARACTER_LIMIT=300;

function character_table(): string {
    global $wpdb; return $wpdb->prefix.'convivia_characters';
}
function ensure_character_table(): bool {
    if (get_option('convivia_character_schema')===CHARACTER_SCHEMA) return true;
    global $wpdb;
    require_once ABSPATH.'wp-admin/includes/upgrade.php';
    $table=character_table();$charset=$wpdb->get_charset_collate();
    dbDelta("CREATE TABLE $table (
        event_id bigint unsigned NOT NULL,
        revision bigint unsigned NOT NULL DEFAULT 1,
        payload longtext NOT NULL,
        PRIMARY KEY  (event_id)
    ) $charset;");
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($table)))!==$table) return false;
    $index=$wpdb->get_results("SHOW INDEX FROM $table WHERE Key_name='PRIMARY'",ARRAY_A);
    if (!is_array($index) || count($index)!==1 || $index[0]['Column_name']!=='event_id' || (int)$index[0]['Non_unique']!==0) return false;
    update_option('convivia_character_schema',CHARACTER_SCHEMA,false);return true;
}
function character_state(int $event): ?array {
    if (!ensure_character_table()) return null;
    global $wpdb;$table=character_table();
    $row=$wpdb->get_row($wpdb->prepare("SELECT revision,payload FROM $table WHERE event_id=%d",$event),ARRAY_A);
    if ($wpdb->last_error) return null;
    if (!$row) return ['revision'=>0,'roles'=>[]];
    $roles=json_decode($row['payload'],true);
    if (!is_array($roles) || count($roles)>CHARACTER_LIMIT) return null;
    return ['revision'=>(int)$row['revision'],'roles'=>$roles];
}
function character_write(int $event,int $revision,array $roles): bool {
    global $wpdb;$table=character_table();$json=wp_json_encode($roles);
    if (!is_string($json) || strlen($json)>5000000) return false;
    if (!$revision) return $wpdb->query($wpdb->prepare("INSERT IGNORE INTO $table (event_id,revision,payload) VALUES (%d,1,%s)",$event,$json))===1;
    return $wpdb->query($wpdb->prepare("UPDATE $table SET revision=revision+1,payload=%s WHERE event_id=%d AND revision=%d",$json,$event,$revision))===1;
}
function character_blank(): array {
    return ['name'=>'','description'=>'','instructions'=>'','partner'=>'','assignment'=>null,'delivery'=>'unsent','attempts'=>0,'last_at'=>0,'last_result'=>''];
}

/** The event, form, party revision and slot form a private identity binding.
 * A modified saved roster must be explicitly reviewed before another email.
 */
function character_people(array $entries,array $settings,array $saved): array {
    $people=[];$form_id=(int)$settings['form_id'];
    foreach ($entries as $entry) {
        $id=(int)($entry['id']??0);
        if (!$id || (int)($entry['form_id']??0)!==$form_id || ($entry['status']??'')!=='active' || !isset($saved[$id])) continue;
        $party=party_display($entry,$settings,$saved[$id]);
        if ($party['state']!=='saved' || !$party['revision']) continue;
        $valid=validate_party($party['rows'],$party['quantity']);
        if (!$valid) continue;
        foreach ($valid['rows'] as $slot=>$person) {
            if ($person['first']==='' || $person['last']==='') continue;
            $key=$form_id.':'.$id.':'.$slot;
            $partner=isset($valid['partners'][$slot])?$form_id.':'.$id.':'.$valid['partners'][$slot]:'';
            $people[$key]=['name'=>party_name($person),'email'=>$person['email'],'partner'=>$partner,
                'fingerprint'=>hash('sha256',serialize([$key,$party['revision'],$person])),'entry'=>$id,'slot'=>$slot+1];
        }
    }
    return $people;
}
function character_roster(int $event): ?array {
    $context=party_context($event);
    if (!$context) return null;
    [$settings]=$context;$fid=(int)$settings['form_id'];
    $saved=party_saved_rows($event,$fid);$entries=mail_entries($fid);
    if ($saved===null || $entries===null) return null;
    if (advance_policy($settings)) {
        if (!ensure_cash_table()) return null;
        $cash=active_cash_rows($fid);
        if ($cash===null) return null;
        $entries=array_values(array_filter($entries,static fn($entry)=>reservation_state($entry,$settings,$cash[$entry['id']]??null,$event)==='confirmed'));
    }
    return character_people($entries,$settings,$saved);
}
function character_assignment_status(array $role,?array $people): string {
    $binding=$role['assignment']??null;
    if (!$binding) return 'unassigned';
    if ($people===null) return 'unavailable';
    $person=$people[$binding['key']??'']??null;
    return $person && hash_equals($binding['fingerprint']??'',$person['fingerprint'])?'assigned':'review';
}
function character_pair_warning(array $role,array $roles,?array $people): string {
    if (empty($role['partner']) || empty($role['assignment'])) return '';
    $partner=$roles[$role['partner']]??null;
    if (!$partner || empty($partner['assignment'])) return 'Paired character is not assigned yet.';
    if (character_assignment_status($role,$people)!=='assigned' || character_assignment_status($partner,$people)!=='assigned') return 'Review both character assignments.';
    $key=$role['assignment']['key'];
    return ($people[$key]['partner']??'')===$partner['assignment']['key']?'':'These attendees are not a registered couple. Confirm the pairing manually.';
}
function character_locked(array $role): bool {
    return in_array($role['delivery']??'unsent',['sending','accepted','unknown'],true);
}

/** Edit one role, atomically enforce one attendee per role and symmetric partner links. */
function character_edit(array $roles,string $id,array $input,?array $people): ?array {
    $old=$roles[$id]??character_blank();
    if (character_locked($old) || (!isset($roles[$id]) && count($roles)>=CHARACTER_LIMIT)) return null;
    foreach (['name'=>150,'description'=>1000,'instructions'=>12000,'partner'=>64,'attendee'=>80] as $field=>$max) {
        if (!isset($input[$field]) || !is_string($input[$field]) || strlen($input[$field])>$max) return null;
    }
    $name=sanitize_text_field($input['name']);
    if ($name==='') return null;
    foreach ($roles as $other_id=>$role) if ($other_id!==$id && strcasecmp($role['name'],$name)===0) return null;
    $partner=$input['partner'];
    if ($partner!=='' && ($partner===$id || !isset($roles[$partner]) || (!empty($roles[$partner]['partner']) && $roles[$partner]['partner']!==$id))) return null;
    if ($old['partner']!==$partner) {
        if ($old['partner']!=='' && (!isset($roles[$old['partner']]) || character_locked($roles[$old['partner']]))) return null;
        if ($partner!=='' && character_locked($roles[$partner])) return null;
    }
    $key=$input['attendee'];$binding=$old['assignment'];
    if ($key==='') $binding=null;
    elseif ($key==='keep' && $binding) { /* Preserve an unavailable or stale binding without silently reconfirming it. */ }
    else {
        if (!isset($people[$key])) return null;
        foreach ($roles as $other_id=>$role) if ($other_id!==$id && ($role['assignment']['key']??'')===$key) return null;
        $person=$people[$key];
        $binding=['key'=>$key,'fingerprint'=>$person['fingerprint'],'name'=>$person['name']];
    }
    if ($old['partner']!=='' && $old['partner']!==$partner) $roles[$old['partner']]['partner']='';
    if ($partner!=='') $roles[$partner]['partner']=$id;
    $roles[$id]=array_replace($old,['name'=>$name,'description'=>sanitize_textarea_field($input['description']),
        'instructions'=>sanitize_textarea_field($input['instructions']),'partner'=>$partner,'assignment'=>$binding,'delivery'=>'unsent']);
    return $roles;
}
function character_delete(array $roles,string $id): ?array {
    $role=$roles[$id]??null;
    if (!$role || $role['assignment'] || character_locked($role) || !empty($role['attempts'])) return null;
    if ($role['partner']!=='') {
        if (!isset($roles[$role['partner']]) || character_locked($roles[$role['partner']])) return null;
        $roles[$role['partner']]['partner']='';
    }
    unset($roles[$id]);return $roles;
}
function character_mail_data(array $role,?array $people,string $event): ?array {
    if (character_assignment_status($role,$people)!=='assigned' || character_locked($role) || trim($role['instructions'])==='') return null;
    $person=$people[$role['assignment']['key']];
    if (!is_email($person['email']) || preg_match('/[\r\n,;]/',$person['email'])) return null;
    $subject=sanitize_text_field('Your character for '.$event);
    $body="Hello ".$person['name'].",\n\nYour character for ".$event." is ".$role['name'].".\n\n";
    if ($role['description']!=='') $body.=$role['description']."\n\n";
    $body.=$role['instructions']."\n\nPlease keep your character information private until the event.";
    return ['recipient'=>$person['email'],'subject'=>$subject,'body'=>$body];
}
function character_url(int $event,string $id=''): string {
    return add_query_arg(['page'=>'convivia-characters','event_id'=>$event,'role'=>$id],admin_url('admin.php'));
}
function character_post_fields(int $event,int $revision,string $id,string $action): void {
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
    foreach (['action'=>'convivia_character_'.$action,'event_id'=>$event,'revision'=>$revision,'role'=>$id] as $key=>$value)
        printf('<input type="hidden" name="%s" value="%s">',esc_attr($key),esc_attr($value));
    wp_nonce_field('convivia_character_'.$action.'_'.$event);
}
function character_redirect(int $event,string $id,string $notice): void {
    wp_safe_redirect(add_query_arg('character_notice',$notice,character_url($event,$id)));exit;
}
function character_status_label(string $state): string {
    return ['unassigned'=>'Unassigned','assigned'=>'Assigned','review'=>'Review attendee changes','unavailable'=>'Roster unavailable','unsent'=>'Not sent','sending'=>'Sending / review required','accepted'=>'Accepted by mail system','failed'=>'Mail failed','unknown'=>'Delivery uncertain'][$state]??'Review required';
}
add_action('admin_menu',function(){
    if (current_user_can('manage_options')) add_submenu_page('convivia','Characters','Characters','manage_options','convivia-characters',__NAMESPACE__.'\\character_menu');
},35);
function character_menu(): void {
    if (!current_user_can('manage_options')) wp_die('Access denied.','',['response'=>403]);
    $id=isset($_GET['event_id']) && is_scalar($_GET['event_id'])?absint($_GET['event_id']):0;
    if ($id) {character_screen($id);return;}
    echo '<div class="wrap cv-dashboard"><div class="cv-header"><div><h1>Characters</h1><p>Select an event to create and assign characters.</p></div></div><div class="cv-event-grid">';
    $events=roster_events();
    foreach ($events as $event) printf('<article class="cv-event-card"><h2>%s</h2><p><a class="button button-primary" href="%s">Manage characters</a></p></article>',esc_html(get_the_title($event)),esc_url(character_url((int)$event->ID)));
    if (!$events) echo '<div class="cv-empty"><p>Create an event before adding characters.</p></div>';
    echo '</div></div>';
}
function character_screen(int $event): void {
    if (!current_user_can('manage_options') || !roster_event($event)) wp_die('Access denied.','',['response'=>403]);
    $state=character_state($event);
    echo '<div class="wrap cv-dashboard"><p><a href="'.esc_url(dashboard_url($event)).'">Back to event</a></p><div class="cv-header"><div><h1>Characters</h1><p>'.esc_html(get_the_title($event)).'</p></div><a class="button button-primary" href="'.esc_url(character_url($event,'new')).'">Add character</a></div>';
    if (!$state) {echo '<div class="notice notice-error"><p>Character storage unavailable.</p></div></div>';return;}
    $roles=$state['roles'];$people=character_roster($event);
    $notice=is_string($_GET['character_notice']??null)?$_GET['character_notice']:'';
    $messages=['saved'=>'Character saved.','deleted'=>'Character removed.','accepted'=>'The mail system accepted the message. Delivery is not guaranteed.','failed'=>'Mail failed. Review the configuration before retrying.','unknown'=>'The result is uncertain. Review mail logs before unlocking.','unlocked'=>'Character unlocked for review. This does not recall a previously sent email.','error'=>'No change was made. Review the latest roster, character details and delivery state.'];
    if (isset($messages[$notice]) && in_array($notice,['error','unknown','failed'],true)) admin_error_dialog(__($messages[$notice],'convivia'));
    else if (isset($messages[$notice])) printf('<div class="notice notice-%s inline"><p>%s</p></div>',in_array($notice,['error','unknown','failed'],true)?'warning':'success',esc_html($messages[$notice]));
    if ($people===null) echo '<div class="notice notice-warning inline"><p>Attendees are unavailable. You can still create characters, but assignments and emails require a connected registration form.</p></div>';
    elseif (!$people) printf('<div class="notice notice-info inline"><p>No saved attendee names yet. <a href="%s">Review and save individual attendees</a> before assigning characters.</p></div>',esc_url(party_url($event)));
    $id=is_string($_GET['role']??null)?sanitize_text_field(wp_unslash($_GET['role'])):'';
    if ($id==='new' || isset($roles[$id])) {
        character_editor($event,$state,$people,$id);echo '</div>';return;
    }
    $assigned=0;$review=0;$sent=0;
    foreach ($roles as $role) { $s=character_assignment_status($role,$people);if ($s==='assigned') $assigned++;if (in_array($s,['review','unavailable'],true)) $review++;if ($role['delivery']==='accepted') $sent++; }
    echo '<div class="cv-overview">';
    foreach (['Characters'=>count($roles),'Assigned'=>$assigned,'Unassigned'=>count($roles)-$assigned-$review,'Need review'=>$review,'Emails accepted'=>$sent] as $label=>$count) dashboard_stat($label,(string)$count);
    echo '</div><p><a class="button" href="'.esc_url(party_url($event)).'">Manage attendees</a></p><table class="widefat striped"><thead><tr>';
    foreach (['Character','Paired character','Attendee','Assignment','Email','Action'] as $label) echo '<th scope="col">'.esc_html($label).'</th>';
    echo '</tr></thead><tbody>';
    foreach ($roles as $rid=>$role) {
        $warning=character_pair_warning($role,$roles,$people);
        printf('<tr><td><strong>%s</strong></td><td>%s</td><td>%s%s</td><td>%s</td><td>%s</td><td><a class="button" href="%s">Manage</a></td></tr>',esc_html($role['name']),
            esc_html($roles[$role['partner']]['name']??''),esc_html($role['assignment']['name']??''),$warning?'<br><small>'.esc_html($warning).'</small>':'',
            esc_html(character_status_label(character_assignment_status($role,$people))),esc_html(character_status_label($role['delivery'])),esc_url(character_url($event,$rid)));
    }
    if (!$roles) echo '<tr><td colspan="6">No characters yet. Add the roles from your event materials.</td></tr>';
    echo '</tbody></table></div>';
}
function character_editor(int $event,array $state,?array $people,string $id): void {
    $roles=$state['roles'];$role=$roles[$id]??character_blank();$revision=$state['revision'];
    $locked=character_locked($role);
    echo '<p><a href="'.esc_url(character_url($event)).'">All characters</a></p><section class="cv-panel cv-wizard"><h2>'.esc_html($id==='new'?'New character':$role['name']).'</h2>';
    if ($locked) echo '<p>This character is locked because an email has been accepted or its outcome requires review. Unlock only after checking the previous message.</p>';
    character_post_fields($event,$revision,$id,'save');
    printf('<fieldset %s><p><label>Character name<br><input class="regular-text" name="name" maxlength="150" required value="%s"></label></p>', $locked?'disabled':'',esc_attr($role['name']));
    foreach (['description'=>['Character overview',1000,3],'instructions'=>['Private character information',12000,9]] as $key=>[$label,$max,$rows])
        printf('<p><label>%s<br><textarea name="%s" class="large-text" rows="%d" maxlength="%d">%s</textarea></label></p>',esc_html($label),esc_attr($key),$rows,$max,esc_textarea($role[$key]));
    echo '<p class="description">Private information is included only in the individual character email. Enter only material you have permission to share.</p><p><label>Paired character<br><select name="partner"><option value="">None</option>';
    foreach ($roles as $rid=>$other) if ($rid!==$id && (!$other['partner'] || $other['partner']===$id))
        printf('<option value="%s"%s>%s</option>',esc_attr($rid),selected($role['partner'],$rid,false),esc_html($other['name']));
    echo '</select></label></p><p><label>Assign attendee<br><select name="attendee"><option value="">Unassigned</option>';
    $current=$role['assignment']['key']??'';
    if ($current && character_assignment_status($role,$people)!=='assigned')
        printf('<option value="keep" selected>%s (review required)</option>',esc_html($role['assignment']['name']));
    foreach ($people??[] as $key=>$person) {
        $taken=false;foreach ($roles as $rid=>$other) if ($rid!==$id && ($other['assignment']['key']??'')===$key) {$taken=true;break;}
        if ($taken) continue;
        $label=$person['name'].' (registration #'.$person['entry'].', attendee '.$person['slot'].')';
        if ($person['partner'] && isset($people[$person['partner']])) $label.=' / couple: '.$people[$person['partner']]['name'];
        printf('<option value="%s"%s>%s</option>',esc_attr($key),selected($current===$key && character_assignment_status($role,$people)==='assigned',true,false),esc_html($label));
    }
    echo '</select></label></p><p><button class="button button-primary">Save character</button></p></fieldset></form></section>';
    if ($id==='new') return;
    $warning=character_pair_warning($role,$roles,$people);
    if ($warning) printf('<div class="notice notice-warning inline"><p>%s</p></div>',esc_html($warning));
    $mail=character_mail_data($role,$people,get_the_title($event));
    echo '<section class="cv-panel cv-wizard"><h2>Character email</h2><p>'.esc_html(character_status_label($role['delivery'])).' / '.(int)$role['attempts'].' attempt(s)</p>';
    if ($mail) {
        printf('<p><strong>To:</strong> %s<br><strong>Subject:</strong> %s</p><pre class="cv-character-preview">%s</pre>',esc_html($mail['recipient']),esc_html($mail['subject']),esc_html($mail['body']));
        $shared=0;foreach ($people??[] as $person) if (strcasecmp($person['email'],$mail['recipient'])===0) $shared++;
        if ($shared>1) echo '<p class="cv-warning">Multiple attendees share this email address. Confirm that sending private role information here is appropriate.</p>';
        character_post_fields($event,$revision,$id,'send');
        echo '<p><label><input type="checkbox" name="confirmed" value="1" required> I reviewed this attendee, message and any couple pairing warnings.</label></p><button class="button button-primary">Send character email</button></form>';
    } elseif (!$locked) echo '<p>Save a current attendee assignment with their own valid email address, and enter private character information to enable sending.</p>';
    if ($locked && ($role['delivery']!=='sending' || time()-(int)$role['last_at']>=900)) {
        character_post_fields($event,$revision,$id,'unlock');
        echo '<p><label><input type="checkbox" name="confirmed" value="1" required> I reviewed the previous attempt and understand that unlocking does not recall email.</label></p><button class="button">Unlock for correction</button></form>';
    }
    echo '</section>';
    if (!$role['assignment'] && !$role['attempts'] && !$locked) {
        character_post_fields($event,$revision,$id,'delete');
        echo '<p><label><input type="checkbox" name="confirmed" value="1" required> Remove this unused character</label> <button class="button">Delete character</button></p></form>';
    }
}
function character_request(string $action): array {
    if (!current_user_can('manage_options')) wp_die('Access denied.','',['response'=>403]);
    $event=absint(door_post('event_id'));$id=door_post('role');$revision=absint(door_post('revision'));
    check_admin_referer('convivia_character_'.$action.'_'.$event);
    if (!roster_event($event)) wp_die('Event unavailable.');
    $state=character_state($event);
    if (!$state || $state['revision']!==$revision || ($id!=='new' && !isset($state['roles'][$id]))) character_redirect($event,'','error');
    return [$event,$id,$state];
}
add_action('admin_post_convivia_character_save',function(){
    [$event,$id,$state]=character_request('save');$roles=$state['roles'];
    if ($id==='new') $id=wp_generate_uuid4();
    $input=[];foreach (['name','description','instructions','partner','attendee'] as $key) $input[$key]=is_string($_POST[$key]??null)?wp_unslash($_POST[$key]):null;
    $new=character_edit($roles,$id,$input,character_roster($event));
    if ($new===null || !character_write($event,$state['revision'],$new)) character_redirect($event,'','error');
    character_redirect($event,$id,'saved');
});
add_action('admin_post_convivia_character_delete',function(){
    [$event,$id,$state]=character_request('delete');
    $new=character_delete($state['roles'],$id);
    if (door_post('confirmed')!=='1' || $new===null || !character_write($event,$state['revision'],$new)) character_redirect($event,'','error');
    character_redirect($event,'','deleted');
});
add_action('admin_post_convivia_character_unlock',function(){
    [$event,$id,$state]=character_request('unlock');$roles=$state['roles'];$role=$roles[$id]??null;
    if (!$role || !character_locked($role) || door_post('confirmed')!=='1' || ($role['delivery']==='sending' && time()-(int)$role['last_at']<900)) character_redirect($event,$id,'error');
    $roles[$id]['delivery']='unsent';
    if (!character_write($event,$state['revision'],$roles)) character_redirect($event,$id,'error');
    character_redirect($event,$id,'unlocked');
});
add_action('admin_post_convivia_character_send',function(){
    [$event,$id,$state]=character_request('send');$roles=$state['roles'];$role=$roles[$id]??null;
    if (!$role || door_post('confirmed')!=='1') character_redirect($event,$id,'error');
    $mail=character_mail_data($role,character_roster($event),get_the_title($event));
    if (!$mail) character_redirect($event,$id,'error');
    // Reserve the attempt before handing off to wp_mail. No automatic retries of ambiguous outcomes.
    $roles[$id]['delivery']='sending';$roles[$id]['last_at']=time();$roles[$id]['attempts']++;
    if (!character_write($event,$state['revision'],$roles)) character_redirect($event,$id,'error');
    $fresh=character_mail_data($role,character_roster($event),get_the_title($event));
    $result='failed';
    if ($fresh===$mail) {
        try {$result=wp_mail($mail['recipient'],$mail['subject'],$mail['body'],['Content-Type: text/plain; charset=UTF-8'])?'accepted':'failed';}
        catch (\Throwable $e) {$result='unknown';}
    }
    // Other characters may have been edited during mail delivery. Merge only this attempt.
    for ($i=0;$i<3;$i++) {
        $current=character_state($event);$record=$current['roles'][$id]??null;
        if (!$record || $record['delivery']!=='sending' || $record['last_at']!==$roles[$id]['last_at'] || $record['attempts']!==$roles[$id]['attempts']) break;
        $current['roles'][$id]['delivery']=$result;$current['roles'][$id]['last_result']=$result;
        if (character_write($event,$current['revision'],$current['roles'])) character_redirect($event,$id,$result);
    }
    character_redirect($event,$id,'unknown');
});
