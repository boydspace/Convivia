<?php
namespace Convivia;
defined('ABSPATH') || exit;

const PARTY_SCHEMA='1';
const PARTY_LIMIT=100;

function party_table(): string {
    global $wpdb; return $wpdb->prefix.'convivia_parties';
}
/** SHOW INDEX does not accept ORDER BY; normalize its composite-key rows in PHP. */
function party_index_valid($index): bool {
    if (!is_array($index) || count($index)!==3) return false;
    $parts=[];
    foreach ($index as $part) {
        $seq=(int)($part['Seq_in_index']??0);
        if ($seq<1 || $seq>3 || isset($parts[$seq]) || (int)($part['Non_unique']??1)!==0) return false;
        $parts[$seq]=$part['Column_name']??'';
    }
    ksort($parts);
    return $parts===[1=>'event_id',2=>'form_id',3=>'entry_id'];
}
function ensure_party_table(): bool {
    if (get_option('convivia_party_schema')===PARTY_SCHEMA) return true;
    global $wpdb;
    require_once ABSPATH.'wp-admin/includes/upgrade.php';
    $table=party_table(); $charset=$wpdb->get_charset_collate();
    dbDelta("CREATE TABLE $table (
        id bigint unsigned NOT NULL AUTO_INCREMENT,
        event_id bigint unsigned NOT NULL,
        form_id bigint unsigned NOT NULL,
        entry_id bigint unsigned NOT NULL,
        roster longtext NOT NULL,
        revision bigint unsigned NOT NULL DEFAULT 1,
        updated_by bigint unsigned NOT NULL,
        updated_at datetime NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY registration (event_id,form_id,entry_id),
        KEY event_id (event_id)
    ) $charset;");
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($table)))!==$table) return false;
    $index=$wpdb->get_results("SHOW INDEX FROM $table WHERE Key_name='registration'",ARRAY_A);
    if ($wpdb->last_error || !party_index_valid($index)) return false;
    update_option('convivia_party_schema',PARTY_SCHEMA,false); return true;
}
function party_fields(): array {
    return ['first'=>'First name','last'=>'Last name','email'=>'Email','dietary'=>'Dietary restrictions','couple'=>'Couple code'];
}
function blank_attendee(): array {
    return ['first'=>'','last'=>'','email'=>'','dietary'=>'','couple'=>''];
}
function party_list_columns(array $rows): ?array {
    $out=[];
    foreach ($rows as $row) {
        if (!is_array($row)) return null;
        $columns=[];
        foreach ($row as $label=>$value) {
            if (!is_string($label) || !is_string($value)) return null;
            $key=strtolower(trim($label));
            if (isset($columns[$key])) return null;
            $columns[$key]=$value;
        }
        if (!array_key_exists('first name',$columns) || !array_key_exists('last name',$columns)) return null;
        $guest=blank_attendee();
        foreach (party_fields() as $key=>$label) $guest[$key]=trim($columns[strtolower($label)]??'');
        $out[]=$guest;
    }
    return $out;
}
function decode_party_list($value): ?array {
    if ($value==='' || $value===null) return [];
    if (!is_string($value) || strlen($value)>262144) return null;
    // Gravity Forms List values are serialized arrays; never instantiate PHP objects.
    $rows=@unserialize($value,['allowed_classes'=>false,'max_depth'=>4]);
    if (!is_array($rows) || count($rows)>PARTY_LIMIT) return null;
    return party_list_columns($rows);
}
function party_name(array $person): string {
    return trim($person['first'].' '.$person['last']);
}

/** Clean exact slots and report incomplete names or invalid couple pairs. */
function validate_party(array $rows,int $quantity): ?array {
    if ($quantity<1 || $quantity>PARTY_LIMIT || count($rows)!==$quantity || array_keys($rows)!==range(0,$quantity-1)) return null;
    $clean=[]; $couples=[]; $missing=0;
    foreach ($rows as $i=>$row) {
        if (!is_array($row)) return null;
        $person=blank_attendee();
        foreach (party_fields() as $key=>$label) {
            $value=$row[$key]??'';
            if (!is_string($value) || strlen($value)>($key==='dietary'?1000:($key==='email'?254:100))) return null;
            $person[$key]=$key==='dietary'?sanitize_textarea_field(trim($value)):sanitize_text_field(trim($value));
        }
        if ($person['email']!=='' && (!is_email($person['email']) || preg_match('/[\r\n,;]/',$person['email']))) return null;
        if ($person['couple']!=='' && !preg_match('/^[A-Za-z0-9_-]{1,20}$/D',$person['couple'])) return null;
        if (party_name($person)==='') $missing++;
        if ($person['couple']!=='') $couples[strtolower($person['couple'])][]=$i;
        $clean[]=$person;
    }
    $partners=[]; $invalid_pairs=0;
    foreach ($couples as $slots) {
        if (count($slots)!==2 || party_name($clean[$slots[0]])==='' || party_name($clean[$slots[1]])==='') {$invalid_pairs++;continue;}
        [$a,$b]=$slots; $partners[$a]=$b; $partners[$b]=$a;
    }
    return ['rows'=>$clean,'partners'=>$partners,'missing'=>$missing,'invalid_pairs'=>$invalid_pairs];
}
function party_source(array $entry,array $settings): array {
    $qty=guest_quantity($entry,$settings['mapping']);
    if ($qty===null || $qty>PARTY_LIMIT) return ['state'=>'quantity','rows'=>[],'quantity'=>$qty];
    $field=$settings['attendee_list_field']??'';
    $slots=$settings['attendee_slots']??[];
    if ($slots) {
        if (count($slots)<$qty) return ['state'=>'mismatch','rows'=>[],'quantity'=>$qty];
        $rows=[]; $state='imported';
        foreach (array_slice($slots,0,$qty) as $slot) {
            $person=blank_attendee();
            foreach (party_fields() as $key=>$label) $person[$key]=mapped_value($entry,$slot,$key);
            if ($person['first']==='' || $person['last']==='') $state='incomplete';
            $rows[]=$person;
        }
    } elseif ($field!=='') {
        $rows=decode_party_list($entry[$field]??'');
        if ($rows===null || count($rows)>$qty) return ['state'=>'mismatch','rows'=>[],'quantity'=>$qty];
        $state=count($rows)===$qty?'imported':'incomplete';
    } else {
        // If there is no attendee list, only assume that the purchaser is an attendee for a single guest.
        $rows=[]; $state='manual';
        if ($qty===1) {
            $person=blank_attendee();
            $person['first']=mapped_value($entry,$settings['mapping'],'first_name') ?: mapped_value($entry,$settings['mapping'],'full_name');
            $person['last']=mapped_value($entry,$settings['mapping'],'first_name')!==''?mapped_value($entry,$settings['mapping'],'last_name'):'';
            $person['email']=mapped_value($entry,$settings['mapping'],'email');
            $rows[]=$person;
        }
    }
    while (count($rows)<$qty) $rows[]=blank_attendee();
    $valid=validate_party($rows,$qty);
    if (!$valid) return ['state'=>'invalid','rows'=>$rows,'quantity'=>$qty];
    return ['state'=>$state,'rows'=>$valid['rows'],'quantity'=>$qty];
}
function party_saved_rows(int $event_id,int $form_id): ?array {
    global $wpdb;
    $rows=$wpdb->get_results($wpdb->prepare('SELECT * FROM '.party_table().' WHERE event_id=%d AND form_id=%d',$event_id,$form_id),ARRAY_A);
    if (!is_array($rows) || $wpdb->last_error) return null;
    $out=[]; foreach ($rows as $row) $out[(int)$row['entry_id']]=$row;
    return $out;
}
function party_display(array $entry,array $settings,?array $record): array {
    if (!$record) return party_source($entry,$settings)+['revision'=>0];
    $qty=guest_quantity($entry,$settings['mapping']);
    $rows=json_decode($record['roster'],true);
    if (!is_array($rows) || !$qty || count($rows)!==$qty || $qty>PARTY_LIMIT)
        return ['state'=>'changed','rows'=>is_array($rows)?$rows:[],'quantity'=>$qty,'revision'=>(int)$record['revision']];
    if (!validate_party($rows,$qty)) return ['state'=>'invalid_saved','rows'=>[],'quantity'=>$qty,'revision'=>(int)$record['revision']];
    return ['state'=>'saved','rows'=>$rows,'quantity'=>$qty,'revision'=>(int)$record['revision']];
}
function party_context(int $event_id,?string &$error=null): ?array {
    $error=null;
    if (!roster_event($event_id)) {$error='Select an available Convivia event.';return null;}
    if (!class_exists('\GFAPI')) {$error='Gravity Forms is unavailable.';return null;}
    if (!ensure_party_table()) {$error='Convivia could not initialize its attendee database table. No registration details have been changed. Check the WordPress database or contact support.';return null;}
    $settings=event_settings($event_id); $form_id=(int)$settings['form_id'];
    $form=$form_id?\GFAPI::get_form($form_id):null;
    if (!is_array($form) || !empty($form['is_trash'])) {$error='The event registration form is unavailable or in the trash.';return null;}
    if (shared_form($event_id,$form_id)) {$error='The registration form is linked to another event. Use a dedicated form.';return null;}
    if (!roster_mapping_valid($settings,$form)) {$error='The registration contact or quantity field mapping needs review.';return null;}
    $list=$settings['attendee_list_field']??'';
    if ($list!=='' && !isset(group_list_choices($form)[$list])) {$error='The mapped attendee list field is missing or incompatible.';return null;}
    $choices=gf_field_choices($form);
    foreach ($settings['attendee_slots']??[] as $index=>$slot) {
        foreach (party_fields() as $key=>$label) if (!isset($choices[$slot[$key]??''])) {$error='Attendee '.($index+1).' field mapping needs review: '.$label.'.';return null;}
    }
    return [$settings,$form];
}
function party_url(int $event_id,int $entry_id=0): string {
    return add_query_arg(['attendees'=>'1','entry_id'=>$entry_id],roster_url($event_id));
}
function party_notice(string $state): string {
    return ['quantity'=>'Guest quantity is unavailable or exceeds 100.','mismatch'=>'The attendee list cannot be read or contains more names than the registered guest quantity. Correct the Gravity Forms entry first.',
        'incomplete'=>'Some guest details are missing from the registration. Complete the individual slots below.',
        'manual'=>'No attendee list is mapped. Enter the individual guests manually.',
        'invalid'=>'Some imported details are invalid. Correct them before saving.',
        'changed'=>'The registered guest count differs from the saved attendee roster. Correct the registration quantity before proceeding; saved names are retained.',
        'invalid_saved'=>'Saved roster cannot be read. Review the registration before making changes.'][$state]??'';
}
function attendees_screen(int $event_id): void {
    if (!current_user_can('manage_options')) wp_die(esc_html__('Access denied.','convivia'));
    echo '<div class="wrap"><h1>'.esc_html__('Attendees','convivia').'</h1><p><a href="'.esc_url(roster_url($event_id)).'">'.esc_html__('Back to registrations','convivia').'</a> / <a href="'.esc_url(dashboard_url($event_id)).'">'.esc_html__('Event overview','convivia').'</a></p>';
    $context=party_context($event_id,$error);
    if (!$context) {echo '<div class="notice notice-warning inline"><p>'.esc_html($error??'Attendee records unavailable.').'</p></div></div>';return;}
    [$settings]=$context; $form_id=(int)$settings['form_id'];
    $entry_id=isset($_GET['entry_id']) && is_scalar($_GET['entry_id'])?absint($_GET['entry_id']):0;
    $saved=party_saved_rows($event_id,$form_id);
    if ($saved===null) {echo '<p>'.esc_html__('Attendee records unavailable.','convivia').'</p></div>';return;}
    $notice=is_string($_GET['party_notice']??null)?$_GET['party_notice']:'';
    $notices=['saved'=>'Attendee details saved.','error'=>'The roster was not saved. Verify names, email addresses, couple codes, quantity and the latest revision.','imported'=>'Available complete attendee lists were saved. Existing manual rosters were retained.'];
    if (isset($notices[$notice]) && $notice==='error') admin_error_dialog(__($notices[$notice],'convivia'));
    else if(isset($notices[$notice])) printf('<div class="notice notice-%s"><p>%s</p></div>',$notice==='error'?'warning':'success',esc_html__($notices[$notice],'convivia'));
    if ($entry_id) {
        $entry=\GFAPI::get_entry($entry_id);
        if (!is_array($entry) || (int)($entry['form_id']??0)!==$form_id || ($entry['status']??'')!=='active') {echo '<p>'.esc_html__('Registration unavailable.','convivia').'</p></div>';return;}
        render_party_editor($event_id,$entry,$settings,$saved[$entry_id]??null);
        echo '</div>';return;
    }
    $entries=mail_entries($form_id);
    if ($entries===null) {echo '<p>'.esc_html__('Roster unavailable or exceeds 1,000 registrations.','convivia').'</p></div>';return;}
    echo '<h2>'.esc_html(get_the_title($event_id)).'</h2><p>'.esc_html__('Each registration has a single payment. Individual attendee slots are managed here; no payment is changed.','convivia').'</p>';
    if ($settings['attendee_list_field']!=='' || !empty($settings['attendee_slots'])) {
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="convivia_party_import"><input type="hidden" name="event_id" value="'.esc_attr($event_id).'">';
        wp_nonce_field('convivia_party_import_'.$event_id);
        echo '<button class="button">'.esc_html__('Save all complete form attendee details','convivia').'</button><p class="description">'.esc_html__('Only complete, valid, previously unsaved groups are imported. Manual edits are never overwritten.','convivia').'</p></form>';
    }
    echo '<table class="widefat striped"><thead><tr>';
    foreach (['Registration contact','Attendee','Email','Couple partner','Dietary restrictions','Roster status','Action'] as $label) echo '<th scope="col">'.esc_html__($label,'convivia').'</th>';
    echo '</tr></thead><tbody>';
    foreach ($entries as $entry) {
        $id=(int)$entry['id']; $party=party_display($entry,$settings,$saved[$id]??null); $rows=$party['rows'];
        $valid=$rows && $party['quantity']?validate_party($rows,$party['quantity']):null;
        if (!$rows) $rows=[blank_attendee()];
        foreach ($rows as $slot=>$person) {
            if (!is_array($person)) $person=blank_attendee();
            $person=array_replace(blank_attendee(),$person);
            $partner=$valid['partners'][$slot]??null;
            $status=$party['state']==='saved'?__('Saved roster','convivia'):($party['state']==='imported'?__('From registration','convivia'):__('Needs review','convivia'));
            if ($valid && ($valid['missing'] || $valid['invalid_pairs'])) $status=__('Needs review','convivia');
            printf('<tr><td>%s<br>#%d</td><td>%s <small>(%d)</small></td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td><a class="button" href="%s">%s</a></td></tr>',
                esc_html(door_name($entry,$settings['mapping'])),$id,esc_html(party_name($person)?:__('Unnamed attendee','convivia')),$slot+1,
                esc_html($person['email']),esc_html($partner!==null?party_name($valid['rows'][$partner]):($person['couple']!==''?__('Unmatched code','convivia'):'')),
                esc_html($person['dietary']),esc_html($status),esc_url(party_url($event_id,$id)),esc_html__('Edit party','convivia'));
        }
    }
    if (!$entries) echo '<tr><td colspan="7">'.esc_html__('No registrations yet.','convivia').'</td></tr>';
    echo '</tbody></table></div>';
}

function render_party_editor(int $event_id,array $entry,array $settings,?array $record): void {
    $id=(int)$entry['id']; $party=party_display($entry,$settings,$record);
    echo '<h2>'.esc_html(sprintf(__('Registration #%d: %s','convivia'),$id,door_name($entry,$settings['mapping']))).'</h2>';
    printf('<p><a href="%s">%s</a></p>',esc_url(party_url($event_id)),esc_html__('All attendees','convivia'));
    printf('<p>%s</p>',esc_html(sprintf(__('Registered guest quantity: %s. Payment belongs to this registration.','convivia'),$party['quantity']??__('Unknown','convivia'))));
    $message=party_notice($party['state']);
    if ($message) printf('<div class="notice notice-warning inline"><p>%s</p></div>',esc_html__($message,'convivia'));
    if (in_array($party['state'],['quantity','mismatch','changed','invalid_saved'],true)) return;
    echo '<p>'.esc_html__('Enter each attendee separately. To mark a couple, use the same short code (for example A) for exactly two people in this registration. Leave the code blank for other attendees.','convivia').'</p>';
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
    foreach (['action'=>'convivia_party_save','event_id'=>$event_id,'entry_id'=>$id,'revision'=>$party['revision']] as $key=>$value)
        printf('<input type="hidden" name="%s" value="%s">',esc_attr($key),esc_attr($value));
    wp_nonce_field('convivia_party_save_'.$event_id.'_'.$id);
    echo '<table class="widefat striped"><thead><tr><th>#</th>';
    foreach (party_fields() as $key=>$label) echo '<th scope="col">'.esc_html__($label,'convivia').'</th>';
    echo '</tr></thead><tbody>';
    foreach ($party['rows'] as $slot=>$person) {
        printf('<tr><th scope="row">%d</th>',$slot+1);
        foreach (party_fields() as $key=>$label) {
            $value=$person[$key]??''; $name='party['.$slot.']['.$key.']';
            printf('<td><input style="width:100%%" name="%s" aria-label="%s" type="%s" maxlength="%d" value="%s"></td>',esc_attr($name),esc_attr($label.' '.($slot+1)),
                $key==='email'?'email':'text',$key==='dietary'?1000:($key==='email'?254:($key==='couple'?20:100)),esc_attr($value));
        }
        echo '</tr>';
    }
    echo '</tbody></table><p><button class="button button-primary">'.esc_html__('Save attendees','convivia').'</button></p></form>';
}
function party_write(int $event_id,int $form_id,int $entry_id,int $revision,array $rows): bool {
    global $wpdb; $table=party_table(); $json=wp_json_encode($rows);
    if (!is_string($json)) return false;
    $now=current_time('mysql',true); $user=get_current_user_id();
    if (!$revision) return $wpdb->query($wpdb->prepare("INSERT IGNORE INTO $table (event_id,form_id,entry_id,roster,revision,updated_by,updated_at) VALUES (%d,%d,%d,%s,1,%d,%s)",$event_id,$form_id,$entry_id,$json,$user,$now))===1;
    return $wpdb->query($wpdb->prepare("UPDATE $table SET roster=%s,revision=revision+1,updated_by=%d,updated_at=%s WHERE event_id=%d AND form_id=%d AND entry_id=%d AND revision=%d",$json,$user,$now,$event_id,$form_id,$entry_id,$revision))===1;
}
function party_redirect(int $event_id,int $entry_id,string $notice): void {
    wp_safe_redirect(add_query_arg('party_notice',$notice,party_url($event_id,$entry_id))); exit;
}
add_action('admin_post_convivia_party_save',function(){
    if (!current_user_can('manage_options')) wp_die(esc_html__('Access denied.','convivia'),'', ['response'=>403]);
    $event_id=absint(door_post('event_id')); $id=absint(door_post('entry_id')); $revision=absint(door_post('revision'));
    check_admin_referer('convivia_party_save_'.$event_id.'_'.$id);
    $context=party_context($event_id);
    if (!$context || !is_array($_POST['party']??null)) party_redirect($event_id,$id,'error');
    [$settings]=$context; $form_id=(int)$settings['form_id']; $entry=\GFAPI::get_entry($id);
    if (!is_array($entry) || (int)($entry['form_id']??0)!==$form_id || ($entry['status']??'')!=='active') party_redirect($event_id,$id,'error');
    $saved=party_saved_rows($event_id,$form_id);
    if ($saved===null) party_redirect($event_id,$id,'error');
    $party=party_display($entry,$settings,$saved[$id]??null);
    if ($party['revision']!==$revision || in_array($party['state'],['quantity','mismatch','changed','invalid_saved'],true))
        party_redirect($event_id,$id,'error');
    $valid=validate_party(wp_unslash($_POST['party']),$party['quantity']);
    if (!$valid || $valid['invalid_pairs'] || !party_write($event_id,$form_id,$id,$revision,$valid['rows'])) party_redirect($event_id,$id,'error');
    party_redirect($event_id,$id,'saved');
});
add_action('admin_post_convivia_party_import',function(){
    if (!current_user_can('manage_options')) wp_die(esc_html__('Access denied.','convivia'),'', ['response'=>403]);
    $event_id=absint(door_post('event_id')); check_admin_referer('convivia_party_import_'.$event_id);
    $context=party_context($event_id);
    if (!$context) party_redirect($event_id,0,'error');
    [$settings]=$context; $form_id=(int)$settings['form_id'];
    if ($settings['attendee_list_field']==='' && empty($settings['attendee_slots'])) party_redirect($event_id,0,'error');
    $entries=mail_entries($form_id); $saved=party_saved_rows($event_id,$form_id);
    if ($entries===null || $saved===null) party_redirect($event_id,0,'error');
    foreach ($entries as $entry) {
        $id=(int)$entry['id'];
        if (isset($saved[$id])) continue;
        $party=party_source($entry,$settings);
        if ($party['state']!=='imported') continue;
        $valid=validate_party($party['rows'],$party['quantity']);
        if (!$valid || $valid['missing'] || $valid['invalid_pairs']) continue;
        if (!party_write($event_id,$form_id,$id,0,$valid['rows'])) party_redirect($event_id,0,'error');
    }
    party_redirect($event_id,0,'imported');
});
