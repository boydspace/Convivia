<?php
namespace Convivia;
defined('ABSPATH') || exit;

/** Individual arrivals share the existing unique active_entry slot with party check-ins. */
function individual_payload(?array $row): ?array {
    if (!$row) return ['active'=>[],'history'=>[]];
    if (($row['mode']??'party')!=='individual') return null;
    $p=json_decode($row['individuals']??'',true);
    if (!is_array($p) || !is_array($p['active']??null) || !is_array($p['history']??null)
        || count($p['active'])>PARTY_LIMIT || count($p['history'])>1000
        || count($p['active'])!==(int)$row['guests']) return null;
    foreach ($p['active'] as $slot=>$person) {
        if (!preg_match('/^[1-9]\d*$/D',(string)$slot) || !is_array($person) || !is_string($person['name']??null)
            || !is_string($person['fingerprint']??null) || !preg_match('/^[a-f0-9]{64}$/D',$person['fingerprint'])) return null;
    }
    return $p;
}
function individual_roster_state(?array $row,array $people): string {
    if (!$row || ($row['mode']??'party')!=='individual') return 'ready';
    $p=individual_payload($row);
    if (!$p) return 'review';
    foreach ($p['active'] as $slot=>$person) {
        if (!isset($people[$slot]) || !hash_equals($person['fingerprint'],$people[$slot]['fingerprint'])) return 'review';
    }
    return 'ready';
}
function individual_change(?array $row,array $people,int $slot,string $operation,int $user,string $now): ?array {
    $p=individual_payload($row);
    if (!$p || individual_roster_state($row,$people)!=='ready' || !isset($people[$slot]) || count($p['history'])>=1000) return null;
    $person=$people[$slot];
    if ($operation==='check') {
        if (isset($p['active'][$slot])) return null;
        $p['active'][$slot]=['name'=>$person['name'],'fingerprint'=>$person['fingerprint'],'at'=>$now,'by'=>$user];
    } elseif ($operation==='undo') {
        if (!isset($p['active'][$slot])) return null;
        unset($p['active'][$slot]);
    } else return null;
    $p['history'][]=['slot'=>$slot,'name'=>$person['name'],'operation'=>$operation,'at'=>$now,'by'=>$user];
    return $p;
}
/** Reuse the same unique key and one revision-checked UPDATE for group/individual exclusivity. */
function individual_write(int $event,int $form,int $entry,int $quantity,?array $row,array $p,int $user,string $now): bool {
    global $wpdb;[$table]=door_tables();
    $json=wp_json_encode($p);$guests=count($p['active']);
    if (!is_string($json) || $guests>$quantity || $quantity<1) return false;
    if (!$row) {
        if (!$guests) return false;
        return $wpdb->query($wpdb->prepare("INSERT IGNORE INTO $table (event_id,form_id,entry_id,active_entry,guests,checked_by,checked_at,mode,expected_guests,individuals,revision) VALUES (%d,%d,%d,%d,%d,%d,%s,'individual',%d,%s,1)",
            $event,$form,$entry,$entry,$guests,$user,$now,$quantity,$json))===1;
    }
    if (($row['mode']??'party')!=='individual' || (int)$row['expected_guests']!==$quantity) return false;
    $where=$wpdb->prepare(" WHERE id=%d AND event_id=%d AND form_id=%d AND active_entry=%d AND mode='individual' AND revision=%d",
        (int)$row['id'],$event,$form,$entry,(int)$row['revision']);
    if ($guests) return $wpdb->query($wpdb->prepare("UPDATE $table SET guests=%d,individuals=%s,revision=revision+1",$guests,$json).$where)===1;
    return $wpdb->query($wpdb->prepare("UPDATE $table SET guests=0,individuals=%s,revision=revision+1,active_entry=NULL,undone_by=%d,undone_at=%s",$json,$user,$now).$where)===1;
}

/** Check-in can use complete submitted names before an administrator saves the roster. */
function individual_directory_people(array $entries,array $settings,array $saved,array $roles=[]): array {
    $people=character_people($entries,$settings,$saved);
    $names=[];
    // Never render the role's private description, instructions or recipient on the door screen.
    foreach ($roles as $role) {
        if (character_assignment_status($role,$people)==='assigned') $names[$role['assignment']['key']]=$role['name'];
    }
    // A first persisted roster uses revision 1. Using the same identity for an unchanged
    // submitted roster preserves arrivals when an administrator later saves those details.
    // Never substitute imported data over a saved (possibly stale or edited) roster.
    $imported=[];
    foreach ($entries as $entry) {
        $id=(int)($entry['id']??0);
        if (!$id || isset($saved[$id])) continue;
        $party=party_source($entry,$settings);
        if ($party['state']!=='imported') continue;
        $valid=validate_party($party['rows'],$party['quantity']);
        if (!$valid || $valid['missing'] || $valid['invalid_pairs']) continue;
        foreach ($valid['rows'] as $person) if ($person['first']===''||$person['last']==='') continue 2;
        $json=json_encode($valid['rows']);
        if (is_string($json)) $imported[$id]=['roster'=>$json,'revision'=>1];
    }
    $people+=character_people($entries,$settings,$imported);
    $by_entry=[];
    foreach ($people as $key=>$person) {
        $by_entry[$person['entry']][$person['slot']]=['name'=>$person['name'],'fingerprint'=>$person['fingerprint'],'character'=>$names[$key]??''];
    }
    return $by_entry;
}

function individual_directory(int $event,array $entries,array $settings): ?array {
    if (!ensure_party_table()) return null;
    $saved=party_saved_rows($event,(int)$settings['form_id']);
    if ($saved===null) return null;
    $characters=character_state($event);
    return individual_directory_people($entries,$settings,$saved,$characters['roles']??[]);
}

function individual_names_expected(array $settings): bool {
    return !empty($settings['attendee_slots'])||!empty($settings['attendee_list_field']);
}

function individual_party_allowed(array $settings,array $people): bool {
    return !$people&&!individual_names_expected($settings);
}

function individual_action(int $event,int $entry,int $slot,array $person,?array $row,string $operation): void {
    echo '<form method="post" action="'.esc_url(door_form_url()).'" class="cv-door-action">';
    foreach (['action'=>'convivia_individual_arrival','event_id'=>$event,'entry_id'=>$entry,'slot'=>$slot,'fingerprint'=>$person['fingerprint'],
        'record_id'=>(int)($row['id']??0),'revision'=>(int)($row['revision']??0),'operation'=>$operation] as $key=>$value)
        printf('<input type="hidden" name="%s" value="%s">',esc_attr($key),esc_attr($value));
    door_form_nonce('convivia_individual_'.$event.'_'.$entry);
    printf('<button class="button %s">%s</button></form>',$operation==='check'?'button-primary':'',$operation==='check'?'Check in':'Undo');
}
function individual_panel(int $event,array $entry,array $settings,?array $row,array $people,bool $confirmed=true): void {
    $id=(int)$entry['id'];$qty=guest_quantity($entry,$settings['mapping']);
    if (!$qty) return;
    if ($row && ($row['mode']??'party')==='party') {
        echo '<div class="cv-individual-list"><p>Existing party check-in retained. Undo the party record to switch to individual check-in.</p></div>';return;
    }
    $state=door_check_state($entry,$settings,$row,$event);
    if (in_array($state,['changed','conflict'],true) || individual_roster_state($row,$people)!=='ready') {
        echo '<div class="cv-individual-list"><p class="convivia-pill warn">Attendance requires review: the saved roster or quantity changed. An administrator can reverse the whole record in check-in history before checking current attendees in.</p></div>';return;
    }
    if (!$people) {
        if (individual_names_expected($settings)) {
            echo '<div class="cv-individual-list"><p class="convivia-pill warn">Attendee names need review before check-in.</p>';
            if (door_admin_access()) printf('<p><a class="button" href="%s">Review attendee details</a></p>',esc_url(party_url($event,$id)));
            else echo '<p>Ask the event organizer to review this registration.</p>';
            echo '</div>';
        }
        return;
    }
    $active=individual_payload($row)['active'];
    echo '<div class="cv-individual-list"><h4>Individual attendees</h4>';
    foreach ($people as $slot=>$person) {
        $checked=isset($active[$slot]);
        printf('<div class="cv-individual-row"><div><strong>%s</strong>%s</div><span class="convivia-pill %s">%s</span>',esc_html($person['name']),
            $person['character']!==''?'<small>Character: '.esc_html($person['character']).'</small>':'',$checked?'good':'neutral',$checked?'Arrived':'Waiting');
        if ($confirmed || $checked) individual_action($event,$id,(int)$slot,$person,$row,$checked?'undo':'check');
        echo '</div>';
    }
    if (count($people)<$qty) printf('<p class="description">%d attendee(s) still need names before individual check-in.</p>',$qty-count($people));
    echo '</div>';
}

add_action('admin_post_convivia_individual_arrival',function(){
    if (!door_access()) wp_die('Access denied.','',['response'=>403]);
    $event=absint(door_post('event_id'));$id=absint(door_post('entry_id'));$slot=absint(door_post('slot'));
    $record_id=absint(door_post('record_id'));$revision=absint(door_post('revision'));$operation=door_post('operation');
    if (door_front_active() && $event!==door_front_event_id()) wp_die('Access denied.','',['response'=>403]);
    door_verify_nonce('convivia_individual_'.$event.'_'.$id);
    $context=door_context($event);
    if (!$context) door_redirect($event,'error');
    [$settings,,$cash]=$context;$form=(int)$settings['form_id'];$entry=\GFAPI::get_entry($id);
    if (!is_array($entry) || (int)($entry['form_id']??0)!==$form || ($entry['status']??'')!=='active') door_redirect($event,'error');
    if ($operation==='check' && advance_policy($settings) && reservation_state($entry,$settings,$cash[$id]??null,$event)!=='confirmed') door_redirect($event,'error',$id);
    $qty=guest_quantity($entry,$settings['mapping']);
    $rows=door_active_rows($form,$event);$directory=individual_directory($event,[$entry],$settings);
    if (!$qty || $rows===null || $directory===null) door_redirect($event,'error',$id);
    $row=$rows[$id]??null;$people=$directory[$id]??[];
    if ((int)($row['id']??0)!==$record_id || (int)($row['revision']??0)!==$revision || !isset($people[$slot])
        || !hash_equals($people[$slot]['fingerprint'],door_post('fingerprint'))
        || in_array(door_check_state($entry,$settings,$row,$event),['changed','conflict'],true)) door_redirect($event,'error',$id);
    $user=door_actor();$now=current_time('mysql',true);
    $p=individual_change($row,$people,$slot,$operation,$user,$now);
    if (!$p || !individual_write($event,$form,$id,$qty,$row,$p,$user,$now)) door_redirect($event,'error',$id);
    door_redirect($event,$operation==='check'?'individual-checked':'individual-undone',$id);
});

/** Printable roster excludes contact information and role secrets. */
function individual_print(int $event,array $entries,array $settings,array $rows,array $cash,array $directory): void {
    echo '<div class="cv-print-roster"><p class="cv-no-print"><a class="button" href="'.esc_url(door_url($event)).'">Back to event day</a> <button class="button button-primary" id="cv-print-roster">Print roster</button></p>';
    echo '<h2>'.esc_html(get_the_title($event)).' | Attendance roster</h2><p>Prepared '.esc_html(current_time('mysql')).'. Payment status belongs to the registration, not the individual.</p>';
    echo '<table class="widefat striped"><thead><tr><th>Registration</th><th>Attendee</th><th>Character</th><th>Payment</th><th>Arrival</th></tr></thead><tbody>';
    foreach ($entries as $entry) {
        $id=(int)$entry['id'];$qty=guest_quantity($entry,$settings['mapping']);$row=$rows[$id]??null;
        $state=door_check_state($entry,$settings,$row,$event);$people=$directory[$id]??[];
        $payment=door_payment($entry,$cash[$id]??null,$event);
        if ($payment==='cash') $payment=offline_method_label($cash[$id]);
        elseif ($payment==='online') $payment='Paid online';
        else $payment='Review / '.ucfirst($payment);
        $p=individual_payload($row);
        if (!$qty || !$people) {
            printf('<tr><td>#%d</td><td>%s (%s)</td><td></td><td>%s</td><td>%s</td></tr>',$id,esc_html(door_name($entry,$settings['mapping'])),esc_html($qty?$qty.' guests / names not saved':'Quantity unknown'),esc_html($payment),esc_html($state));continue;
        }
        $review=individual_roster_state($row,$people)!=='ready'||in_array($state,['changed','conflict'],true);
        foreach ($people as $slot=>$person) {
            $arrival=$review?'Review':($row && ($row['mode']??'party')==='party'?'Party check-in':(isset($p['active'][$slot])?'Arrived':'Waiting'));
            printf('<tr><td>#%d</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',$id,esc_html($person['name']),esc_html($person['character']),esc_html($payment),esc_html($arrival));
        }
        if (count($people)<$qty) printf('<tr><td>#%d</td><td>%d unnamed attendee(s)</td><td></td><td>%s</td><td>Review</td></tr>',$id,$qty-count($people),esc_html($payment));
    }
    echo '</tbody></table></div>';
}
