<?php
namespace Convivia;
defined('ABSPATH') || exit;

/** Summaries never include character secrets, email addresses, or attendee names. */
function workspace_character_counts(array $roles,?array $people): array {
    $out=['roles'=>count($roles),'assigned'=>0,'accepted'=>0,'review'=>0,'delivery_review'=>0];
    foreach ($roles as $role) {
        $state=character_assignment_status($role,$people);
        if ($state==='assigned') {
            $out['assigned']++;
            if (($role['delivery']??'')==='accepted') $out['accepted']++;
        } elseif (in_array($state,['review','unavailable'],true)) $out['review']++;
        if (in_array($role['delivery']??'',['sending','failed','unknown'],true)) $out['delivery_review']++;
    }
    return $out;
}
function workspace_form_hash(array $settings,array $form): string {
    // Manual form review refers to this configuration, not its active/inactive status.
    unset($form['is_active']);
    $json=wp_json_encode([$settings['form_id'],$settings['fee'],$settings['mapping'],$form]);
    return is_string($json)?hash('sha256',$json):'';
}
function workspace_form(int $event,array $settings): array {
    $fid=(int)$settings['form_id'];
    $out=['form'=>'unconnected','configuration'=>'unavailable','manual_hash'=>''];
    if (!$fid) return $out;
    if (!class_exists('\GFAPI')) return array_replace($out,['form'=>'unavailable']);
    $form=\GFAPI::get_form($fid);
    if (!is_array($form) || !empty($form['is_trash']) || shared_form($event,$fid) || !roster_mapping_valid($settings,$form))
        return array_replace($out,['form'=>'invalid','configuration'=>'action']);
    if (!array_key_exists('is_active',$form)) return array_replace($out,['form'=>'unavailable']);
    $out['form']=!empty($form['is_active'])?'active':'inactive';
    $mapping=$settings['mapping'];
    if (empty($mapping['full_name']) && (empty($mapping['first_name']) || empty($mapping['last_name']))) {
        $out['configuration']='action';return $out;
    }
    if (!empty($settings['generated_form'])) {
        $out['configuration']=wizard_support() && wizard_payment_ready($settings,$form)?'ready':'action';
    } else {
        $out['manual_hash']=workspace_form_hash($settings,$form);
        $out['configuration']=$out['manual_hash'] && get_post_meta($event,'_convivia_form_review',true)===$out['manual_hash']?'reviewed':'review';
    }
    return $out;
}
function workspace_snapshot(int $event,array $settings,array $metrics,?array $mail): array {
    $facts=workspace_form($event,$settings);
    $facts['metrics']=$metrics; $facts['mail']=$mail;
    $facts['named']=null;$facts['attendance']=null;$facts['characters']=null;
    $facts['characters_enabled']=get_post_meta($event,'_convivia_character_event',true)==='1';
    $characters=character_state($event);
    if ($characters && $characters['roles']) $facts['characters_enabled']=true;
    $people=null;
    if ($metrics['state']==='ready') {
        $fid=(int)$settings['form_id'];$entries=mail_entries($fid);
        if ($entries!==null && ensure_party_table()) {
            $saved=party_saved_rows($event,$fid);
            if ($saved!==null) {
                $people=character_people($entries,$settings,$saved);
                $facts['named']=count($people);
                $by_entry=[];
                foreach ($people as $person) $by_entry[$person['entry']][$person['slot']]=$person;
                if (ensure_door_tables()) {
                    $rows=door_active_rows($fid,$event);
                    if ($rows!==null) {
                        $totals=door_summary($entries,$settings,$rows,[],$event);
                        $review=$totals['changed']+$totals['unmatched'];
                        foreach ($rows as $id=>$row) {
                            if ((int)$row['event_id']!==$event || (int)$row['form_id']!==$fid) {$review++;continue;}
                            if (individual_roster_state($row,$by_entry[$id]??[])!=='ready') $review++;
                        }
                        $facts['attendance']=['arrived'=>$totals['checked_guests'],'review'=>$review];
                    }
                }
            }
        }
    }
    if ($characters!==null) $facts['characters']=workspace_character_counts($characters['roles'],advance_policy($settings)?character_roster($event):$people);
    return $facts;
}
/** Only explicit administrative closeout can set the event status; outstanding money is disclosed, not altered. */
function workspace_can_close(array $settings,array $facts,string $now): bool {
    $end=$settings['end']?:$settings['start'];
    return !in_array(lifecycle_status($settings),['completed','archived'],true)
        && event_datetime($end) && $end<$now && $facts['form']==='inactive'
        && ($facts['metrics']['state']??'')==='ready' && empty($facts['metrics']['unknown_qty'])
        && is_array($facts['attendance']) && !$facts['attendance']['review']
        && is_array($facts['mail']) && !$facts['mail']['pending'];
}
function workspace_plan(array $settings,array $facts,string $now): array {
    $s=[];$add=static function(string $key,string $title,string $state,string $detail,string $action) use (&$s) {
        $s[$key]=['title'=>$title,'state'=>$state,'detail'=>$detail,'action'=>$action];
    };
    $life=lifecycle_status($settings);$end=$settings['end']?:$settings['start'];$past=event_datetime($end) && $end<$now;
    $finished=in_array($life,['completed','archived'],true);$m=$facts['metrics'];$known=($m['state']??'')==='ready';
    $details=event_datetime($settings['start']) && trim($settings['location'])!=='' && money_cents($settings['fee'])!==null;
    $add('details','Event details',$details?'done':'action',$details?'Date, location and admission price set.':'Set the date, location and per-person fee (zero for a free event).','Edit details');
    $config=$facts['configuration'];$valid=in_array($config,['ready','reviewed'],true);
    $add('form','Registration and payment setup',$valid?'done':($config==='review'?'review':($facts['form']==='unavailable'?'unavailable':'action')),
        $valid?($config==='reviewed'?'Manual form reviewed by an administrator.':'Generated form mappings and payment structure checked.'):($config==='review'?'Review and test the existing form and payment options.':($facts['form']==='unavailable'?'Gravity Forms or its status is unavailable.':'Connect a dedicated form and review its fields and payment options.')),'Manage registration form');
    $c=$facts['characters'];$characters=$facts['characters_enabled'];
    $add('characters','Prepare characters',!$characters?'optional':($c===null?'unavailable':($c['roles']?'done':'action')),
        !$characters?'Not a character-based event.':($c===null?'Character storage unavailable.':($c['roles']?$c['roles'].' character roles created.':'Create the character library before assignments.')),'Manage characters');
    $form=$facts['form'];$url=trim($settings['registration_url'])!=='';
    if ($form==='active' && ($past || in_array($life,['registration_closed','completed','archived'],true))) {
        $add('open','Registration availability','review','The registration form is still active. Close it if registration should be over.','Review form status');
    } elseif ($form==='active' && !$valid) {
        $add('open','Registration availability','review','The form is active, but setup needs review.','Review form status');
    } elseif ($form==='active' && $url) {
        $add('open','Open registration',$life==='registration_open'?'done':'review',$life==='registration_open'?'Form active; registration page URL saved.':'Form active, but the event status is not marked open.','Manage registration');
    } elseif ($form==='active') {
        $add('open','Open registration','action','The form is active. Save the URL of the public registration page.','Set registration URL');
    } elseif ($form==='inactive' && ($past || in_array($life,['registration_closed','completed','archived'],true))) {
        $add('open','Registration availability','done','Registration form is inactive.','Manage registration');
    } else {
        $add('open','Open registration',$valid && $form==='inactive'?'ready':($form==='unavailable'?'unavailable':'waiting'),
            $valid && $form==='inactive'?'Preview and test the form, publish the registration page, then activate the form.':'Complete registration setup first.','Manage registration');
    }
    $guests=$known?(int)$m['guests']:null;$named=$facts['named'];
    $unknown=$known?(int)$m['unknown_qty']:null;
    $add('attendees','Review individual attendees',!$known||$named===null?'unavailable':($unknown?'review':(!$guests?'waiting':($named===$guests?'done':'action'))),
        !$known||$named===null?'Individual attendance data unavailable.':($unknown?'Some registration quantities need review.':(!$guests?'No registrations yet.':$named.' of '.$guests.' named attendees saved.')),'Manage attendees');
    $assigned=$c['assigned']??0;$accepted=$c['accepted']??0;
    $target=advance_policy($settings)?(int)($m['confirmed_guests']??0):$guests;
    $add('assign','Assign characters',!$characters?'optional':(!$known||$c===null||$named===null?'unavailable':(!$target?'waiting':($assigned===$target && !$c['review'] && !$unknown?'done':'action'))),
        !$characters?'Not needed for this event.':(!$known||$c===null||$named===null?'Assignment data unavailable.':($assigned.' of '.$target.' '.(advance_policy($settings)?'confirmed ':'').'guests assigned'.($c['review']?' / '.$c['review'].' need review':'').'.')),'Assign characters');
    $add('email','Send character information',!$characters?'optional':(!$known||$c===null?'unavailable':(!$assigned?'waiting':($accepted===$target && !$c['review'] && !$c['delivery_review'] && !$unknown?'done':'action'))),
        !$characters?'Not needed for this event.':(!$known||$c===null?'Email status unavailable.':($accepted.' of '.$target.' '.(advance_policy($settings)?'confirmed ':'').'guest emails accepted by the mail system'.($c['delivery_review']?' / '.$c['delivery_review'].' attempts need review':'').'.')),'Review and send');
    $attendance=$facts['attendance'];
    $started=event_datetime($settings['start']) && $settings['start']<=$now;
    $add('day','Event day',$attendance===null?'unavailable':($attendance['review']?'review':($past||$finished?'done':($started?'ready':'waiting'))),
        $attendance===null?'Attendance ledger unavailable.':($attendance['arrived'].' guest arrivals recorded'.($attendance['review']?' / check-in records need review':'').'.'.(!$started&&!$finished?' Event day is upcoming.':'')),'Open event day');
    $mail=$facts['mail'];$can_close=workspace_can_close($settings,$facts,$now);
    if ($finished && $form!=='active') $state='done';
    elseif ($can_close) $state='ready';
    elseif ($past || $finished) $state='review';
    else $state='waiting';
    $close_detail=$finished?'Event status is '.$life.'. Live totals remain available.':($can_close?'Review final attendance and payment totals, then mark the event complete.':(!$past?'Available after the event ends.':($form!=='inactive'?'Close the registration form before completing the event.':($mail===null||$mail['pending']?'Review scheduled communications before completing the event.':'Review attendance and registration data before completing the event.'))));
    $add('close','Event closeout',$state,$close_detail,'Review final totals');
    // Do not recommend reopening a completed event. An unexpectedly active form is always prominent.
    return $s;
}
function workspace_next(array $plan,array $settings,array $facts,string $now): ?string {
    $end=$settings['end']?:$settings['start'];
    if ($facts['form']==='active' && ((event_datetime($end)&&$end<$now)||in_array(lifecycle_status($settings),['registration_closed','completed','archived'],true))) return 'open';
    if (in_array(lifecycle_status($settings),['completed','archived'],true)) return null;
    if (event_datetime($end) && $end<$now) return 'close';
    if (event_datetime($settings['start']) && $settings['start']<=$now && $plan['day']['state']==='ready') return 'day';
    foreach ($plan as $key=>$stage) if (in_array($stage['state'],['action','review','ready','unavailable'],true)) return $key;
    return null;
}
function workspace_stage_url(int $id,string $key,array $settings,array $facts,string $action): string {
    if ($key==='details' || ($key==='open' && $action==='Set registration URL')) return dashboard_settings_url($id,'details');
    if ($key==='open' && $action==='Manage registration' && $facts['form']==='active' && $settings['registration_url'] && in_array($facts['configuration'],['ready','reviewed'],true) && !in_array(lifecycle_status($settings),['registration_open','registration_closed','completed','archived'],true)) return dashboard_view_url($id,'setup','cv-event-status');
    if ($key==='form' || $key==='open') return dashboard_view_url($id,'setup','cv-registration-form');
    if (in_array($key,['characters','assign','email'],true)) return character_url($id);
    if ($key==='attendees') return party_url($id);
    if ($key==='day') return door_url($id);
    return dashboard_view_url($id,'closeout','cv-closeout');
}
function workspace_badge(string $state): string {
    return ['done'=>'Complete','action'=>'Action needed','review'=>'Review','ready'=>'Ready','waiting'=>'Waiting','optional'=>'Not needed','unavailable'=>'Unavailable'][$state]??'Review';
}
function workspace_panel(int $id,array $settings,array $facts,string $now): void {
    $plan=workspace_plan($settings,$facts,$now);$next=workspace_next($plan,$settings,$facts,$now);
    $required=array_filter($plan,static fn($stage)=>$stage['state']!=='optional');
    $complete=count(array_filter($required,static fn($stage)=>$stage['state']==='done'));
    echo '<section class="cv-workspace cv-compact-workspace">';
    if ($next!==null) {
        $step=$plan[$next];
        printf('<div class="cv-next-action"><div><span>Next step</span><h3>%s</h3><p>%s</p></div><a class="button button-primary" href="%s">%s</a></div>',
            esc_html($step['title']),esc_html($step['detail']),esc_url(workspace_stage_url($id,$next,$settings,$facts,$step['action'])),esc_html($step['action']));
    } else {
        $finished=in_array(lifecycle_status($settings),['completed','archived'],true);
        echo '<div class="cv-next-action"><div><h3>'.($finished?'Event closed out':'No immediate action needed').'</h3><p>'.($finished?'Final totals are available in Closeout.':'Check back as registrations arrive.').'</p></div></div>';
    }
    $attention=array_filter($required,static fn($stage)=>in_array($stage['state'],['action','review','unavailable'],true));
    printf('<details class="cv-checklist-disclosure"><summary><span>Event checklist <small>%d of %d complete%s</small></span><progress value="%d" max="%d" aria-label="Completed event tasks"></progress></summary><div class="cv-workflow-list">',$complete,count($required),$attention?' / '.count($attention).' need attention':'',$complete,max(1,count($required)));
    foreach ($required as $key=>$stage) {
        printf('<div class="cv-workflow-row%s"><span class="cv-step-icon dashicons %s" aria-hidden="true"></span><div class="cv-step-content"><strong>%s</strong><p>%s</p></div><span class="cv-step-badge cv-step-%s">%s</span><a href="%s">%s</a></div>',
            $next===$key?' cv-step-next':'',$stage['state']==='done'?'dashicons-yes-alt':($stage['state']==='optional'?'dashicons-minus':'dashicons-marker'),
            esc_html($stage['title']),esc_html($stage['detail']),esc_attr($stage['state']),esc_html(workspace_badge($stage['state'])),
            esc_url(workspace_stage_url($id,$key,$settings,$facts,$stage['action'])),esc_html($stage['action']));
    }
    echo '</div></details></section>';
}
function workspace_character_mode_panel(int $id,array $facts): void {
    echo '<section id="cv-event-type" class="cv-panel cv-workspace-extra"><h2>Event type</h2><form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="convivia_workspace_character_mode"><input type="hidden" name="event_id" value="'.esc_attr($id).'">';
    wp_nonce_field('convivia_workspace_character_mode_'.$id);
    printf('<label><input type="checkbox" name="characters" value="1" %s> This event uses assigned characters</label> <button class="button">Save event type</button>',checked($facts['characters_enabled'],true,false));
    if (!empty($facts['characters']['roles'])) echo '<p class="description">Existing character roles keep character tasks enabled.</p>';
    echo '</form></section>';
}
function workspace_manual_panel(int $id,array $settings,array $facts): void {
    echo '<section id="cv-registration-form" class="cv-panel cv-workspace-extra"><h2>Registration form</h2>';
    if (!$settings['form_id']) {printf('<p>Connect an existing Gravity Forms registration form or use the guided event creator for a new event. <a href="%s">Event settings</a></p></section>',esc_url(dashboard_settings_url($id,'details')));return;}
    printf('<p>Form #%d / %s</p><p><a class="button" href="%s">Open form editor</a> <a class="button" href="%s">Event settings</a></p>',(int)$settings['form_id'],esc_html($facts['form']),esc_url(admin_url('admin.php?page=gf_edit_forms&id='.(int)$settings['form_id'])),esc_url(dashboard_settings_url($id,'details')));
    if ($facts['manual_hash']!=='') {
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="convivia_workspace_review_form"><input type="hidden" name="event_id" value="'.esc_attr($id).'"><input type="hidden" name="review_hash" value="'.esc_attr($facts['manual_hash']).'">';
        wp_nonce_field('convivia_workspace_review_form_'.$id);
        echo '<p><label><input type="checkbox" name="reviewed" value="1" required> I reviewed this form and tested its registration and payment options.</label></p><button class="button">Record manual review</button></form>';
    }
    echo '<p class="description">Manage form availability in Gravity Forms. Convivia does not change a manually connected form.</p></section>';
}
function workspace_closeout_panel(int $id,array $settings,array $facts,string $now): void {
    $m=$facts['metrics'];$a=$facts['attendance'];$known=$m['state']==='ready';
    echo '<section id="cv-closeout" class="cv-panel cv-workspace-extra"><h2>Event summary &amp; closeout</h2><div class="cv-overview">';
    dashboard_stat('Registered guests',$known?(string)$m['guests']:'Unavailable',$known && $m['unknown_qty']?'Quantity review required':'');
    dashboard_stat('Recorded arrivals',$a!==null?(string)$a['arrived']:'Unavailable',$a && $a['review']?'Attendance review required':'');
    dashboard_stat('Confirmed payments',$known?money_label($m['online_cents']+$m['cash_cents']+$m['check_cents']):'Unavailable');
    dashboard_stat('Payment review',$known?(string)($m['unpaid']+$m['review']):'Unavailable',$known && money_cents($settings['fee'])===0?'Free-event entries may be unpaid':'Registrations without confirmed payment');
    echo '</div><p class="description">Live totals, not a financial reconciliation. Recorded arrivals include active ledger records requiring review. No-show and unpaid registrations are not automatically removed or changed.</p>';
    printf('<p><a class="button" href="%s">Attendance and export</a> <a class="button" href="%s">Review payments</a> <a class="button" href="%s">Communications</a></p>',esc_url(door_url($id)),esc_url(roster_url($id)),esc_url(mail_url($id)));
    if (workspace_can_close($settings,$facts,$now)) {
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="convivia_workspace_complete"><input type="hidden" name="event_id" value="'.esc_attr($id).'">';
        wp_nonce_field('convivia_workspace_complete_'.$id);
        echo '<p><label><input type="checkbox" name="reviewed" value="1" required> I reviewed attendance, payment exceptions and outstanding balances.</label></p><button class="button button-primary">Mark event complete</button></form>';
    } elseif (!in_array(lifecycle_status($settings),['completed','archived'],true)) echo '<p>Guided closeout is available after the event ends, the form is inactive, attendance is verified, and no email is queued.</p>';
    echo '</section>';
}
function workspace_admin(string $action): int {
    if (!current_user_can('manage_options')) wp_die('Access denied.','',['response'=>403]);
    $id=absint(door_post('event_id'));
    check_admin_referer('convivia_workspace_'.$action.'_'.$id);
    if (!roster_event($id)) admin_action_error('Event unavailable.',$id);
    return $id;
}
add_action('admin_post_convivia_workspace_character_mode',function(){
    $id=workspace_admin('character_mode');
    $mode=door_post('characters')==='1'?'1':'0';
    update_post_meta($id,'_convivia_character_event',$mode);
    wp_safe_redirect(dashboard_view_url($id,'setup','cv-event-type'));exit;
});
add_action('admin_post_convivia_workspace_review_form',function(){
    $id=workspace_admin('review_form');$settings=event_settings($id);$facts=workspace_form($id,$settings);
    if (!empty($settings['generated_form']) || !$facts['manual_hash'] || !hash_equals($facts['manual_hash'],door_post('review_hash')) || door_post('reviewed')!=='1') admin_action_error('Form changed or was not reviewed. Refresh the event workspace.',$id);
    update_post_meta($id,'_convivia_form_review',$facts['manual_hash']);
    wp_safe_redirect(dashboard_view_url($id,'setup','cv-registration-form'));exit;
});
add_action('admin_post_convivia_workspace_complete',function(){
    $id=workspace_admin('complete');$settings=event_settings($id);
    $facts=workspace_snapshot($id,$settings,dashboard_metrics($id,$settings),dashboard_mail($id));
    if (door_post('reviewed')!=='1' || !workspace_can_close($settings,$facts,wp_date('Y-m-d\TH:i'))) admin_action_error('The event is not ready to close. Refresh the workspace and review its status.',$id);
    $ok=update_post_meta($id,'_convivia_lifecycle','completed');
    if (!$ok && get_post_meta($id,'_convivia_lifecycle',true)!=='completed') admin_action_error('Event status was not saved.',$id);
    wp_safe_redirect(dashboard_view_url($id,'closeout','cv-closeout'));exit;
});
