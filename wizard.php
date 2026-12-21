<?php
namespace Convivia;
defined('ABSPATH') || exit;

const WIZARD_MAX_GUESTS = 10;

/** Deterministic form and private roster mapping, without writing to WordPress. */
function wizard_blueprint(string $title, string $fee, int $max, array $methods): array {
    $paid = money_cents($fee) > 0;
    $fields=[]; $next=1;
    $add=static function(string $type,string $label,array $options=[]) use (&$fields,&$next): string {
        $id=$next++;
        $fields[]=array_replace(['id'=>$id,'type'=>$type,'label'=>$label,'isRequired'=>false],$options);
        return (string)$id;
    };
    $mapping=[
        'first_name'=>$add('text','Registration contact: first name',['isRequired'=>true,'maxLength'=>100]),
        'last_name'=>$add('text','Registration contact: last name',['isRequired'=>true,'maxLength'=>100]),
        'email'=>$add('email','Registration contact: email',['isRequired'=>true]),
        'phone'=>$add('phone','Phone',['phoneFormat'=>'international']),
    ];
    $choices=[];
    for ($i=1;$i<=$max;$i++) $choices[]=['text'=>(string)$i,'value'=>(string)$i];
    if ($paid) {
        $product=$add('product','Admission per person',['inputType'=>'singleproduct','basePrice'=>number_format(money_cents($fee)/100,2,'.',''),'disableQuantity'=>true]);
        $mapping['quantity']=$add('quantity','Number of attendees',['inputType'=>'select','productField'=>(int)$product,'choices'=>$choices,'enableChoiceValue'=>true,'isRequired'=>true]);
    } else {
        $mapping['quantity']=$add('select','Number of attendees',['choices'=>$choices,'enableChoiceValue'=>true,'isRequired'=>true]);
    }
    $slots=[];
    for ($i=1;$i<=$max;$i++) {
        $rules=[];
        for ($q=$i;$q<=$max;$q++) $rules[]=['fieldId'=>(int)$mapping['quantity'],'operator'=>'is','value'=>(string)$q];
        $logic=['actionType'=>'show','logicType'=>'any','rules'=>$rules];
        $add('section','Attendee '.$i,['conditionalLogic'=>$logic]);
        $slots[]=[
            'first'=>$add('text','First name',['isRequired'=>true,'maxLength'=>100,'conditionalLogic'=>$logic]),
            'last'=>$add('text','Last name',['isRequired'=>true,'maxLength'=>100,'conditionalLogic'=>$logic]),
            'email'=>$add('email','Attendee email',['conditionalLogic'=>$logic,'description'=>'For individual event information; optional if not available.']),
            'dietary'=>$add('textarea','Dietary restrictions',['maxLength'=>1000,'conditionalLogic'=>$logic]),
            'couple'=>$add('text','Couple code',['maxLength'=>20,'conditionalLogic'=>$logic,'description'=>'Optional. If registering as a couple, enter the same short code for exactly two attendees (for example A). Leave blank otherwise.']),
        ];
    }
    $add('section','Registration and payment');
    $mapping['notes']=$add('textarea','Additional registration notes');
    if ($paid) {
        $labels=['cash'=>'Cash at the event','check'=>'Check','online'=>'Credit or debit card (Square)'];
        $choices=[];
        foreach ($methods as $method) if (isset($labels[$method])) $choices[]=['text'=>$labels[$method],'value'=>$method];
        $mapping['payment_method']=$add('radio','Payment method',['choices'=>$choices,'enableChoiceValue'=>true,'isRequired'=>true]);
        $add('total','Registration total');
    }
    return [
        'form'=>['title'=>$title.' - Registration','description'=>'Enter the contact details and information for each person attending. Include yourself among the attendees if you are attending.','is_active'=>false,'fields'=>$fields,'button'=>['type'=>'text','text'=>'Register'],
            'confirmations'=>[['id'=>'convivia_confirmation','name'=>'Registration received','isDefault'=>true,'type'=>'message','message'=>'Thank you. Your registration has been submitted. Please follow the event payment instructions if paying by cash or check.']]],
        'mapping'=>$mapping,'slots'=>$slots,'methods'=>$paid?$methods:[],
    ];
}

function wizard_input(array $input): array {
    $value=static fn($key)=>is_string($input[$key]??null)?trim($input[$key]):'';
    $title=sanitize_text_field($value('title'));
    [$settings,$errors]=sanitize_event_settings($input,event_defaults(),null);
    if ($title==='' || strlen($title)>200) $errors[]='title';
    if ($settings['start']==='') $errors[]='start';
    if ($settings['fee']==='') $errors[]='fee';
    $max=$value('max_guests');
    if (!preg_match('/^(?:[1-9]|10)$/D',$max)) $errors[]='max_guests';
    if ($settings['capacity']!=='' && (int)$max>(int)$settings['capacity']) $errors[]='max_guests';
    $methods=[];
    foreach (['cash','check','online'] as $method) if (($input[$method]??'')==='1') $methods[]=$method;
    if (money_cents($settings['fee'])>0 && !$methods) $errors[]='payment';
    return [$title,$settings,(int)$max,$methods,array_unique($errors)];
}

function wizard_support(): bool {
    return class_exists('\GFAPI') && class_exists('\GF_Fields') && class_exists('\GFCommon')
        && method_exists('\GFAPI','add_form') && method_exists('\GFAPI','update_form_property');
}

function render_event_setup(): void {
    echo '<div class="wrap cv-dashboard"><p><a href="'.esc_url(dashboard_url()).'">Back to dashboard</a></p><div class="cv-header"><div><h1>Create an event</h1><p>Set up your event and generate a dedicated registration form.</p></div></div>';
    if (!wizard_support()) {
        echo '<div class="notice notice-warning inline"><p>Activate Gravity Forms to generate registration forms. You can still create an event manually.</p></div><p><a class="button" href="'.esc_url(admin_url('post-new.php?post_type='.EVENT_TYPE)).'">Create event manually</a></p></div>'; return;
    }
    echo '<form class="cv-panel cv-wizard" method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="convivia_create_event">';
    wp_nonce_field('convivia_create_event');
    echo '<h2>Event details</h2><div class="cv-wizard-grid">';
    $inputs=[
        'title'=>['Event name','text','','required maxlength="200"'],
        'location'=>['Location','text','',''],
        'start'=>['Starts','datetime-local','','required'],
        'end'=>['Ends','datetime-local','',''],
        'capacity'=>['Guest capacity (optional)','number','','min="1" max="9999999"'],
        'fee'=>['Price per person (USD)','number','0','required min="0" max="9999999.99" step="0.01"'],
        'max_guests'=>['Maximum attendees per registration','number','4','required min="1" max="10"'],
    ];
    foreach ($inputs as $key=>[$label,$type,$default,$attrs]) printf('<label>%s<input name="%s" type="%s" value="%s" %s></label>',esc_html($label),esc_attr($key),esc_attr($type),esc_attr($default),$attrs);
    echo '</div><p class="description">Dates use '.esc_html(wp_timezone_string()).'. Capacity is a planning target, not a hard admission limit.</p><h2>Payment options</h2><p>For paid events, allow the following methods. Free events have no payment fields.</p><fieldset>';
    foreach (['cash'=>'Cash at the event','check'=>'Check','online'=>'Online payment through Square (requires separate feed setup)'] as $key=>$label)
        printf('<label class="cv-wizard-check"><input type="checkbox" name="%s" value="1" %s> %s</label>',esc_attr($key),$key==='online'?'':'checked',esc_html($label));
    echo '</fieldset><h2>Event type</h2><p><label><input type="checkbox" name="character_event" value="1"> This event uses assigned characters (e.g. a murder mystery dinner)</label></p><h2>Attendee information</h2><p>The form collects individual names, optional emails, dietary restrictions and couple codes. The contact can register multiple people with one payment.</p><p>The new form starts inactive. Review its preview and payment settings before opening registration.</p><button class="button button-primary">Create event and registration form</button></form></div>';
}

add_action('admin_post_convivia_create_event',function(){
    if (!current_user_can('manage_options')) wp_die('Access denied.','',['response'=>403]);
    check_admin_referer('convivia_create_event');
    if (!wizard_support()) wp_die('Gravity Forms is not available.');
    [$title,$settings,$max,$methods,$errors]=wizard_input(wp_unslash($_POST));
    if ($errors) wp_die(esc_html('Please review these event settings: '.implode(', ',$errors)), '', ['back_link'=>true]);
    if (money_cents($settings['fee'])>0 && \GFCommon::get_currency()!=='USD') wp_die('Paid Convivia forms require Gravity Forms to use USD.','',['back_link'=>true]);
    $plan=wizard_blueprint($title,$settings['fee'],$max,$methods);
    $form=$plan['form']; $form['title'].=' ('.wp_generate_password(6,false,false).')';
    $form['fields']=array_map(static fn($field)=>\GF_Fields::create($field),$form['fields']);
    $fid=\GFAPI::add_form($form);
    if (is_wp_error($fid) || !(int)$fid) wp_die('Gravity Forms could not create the registration form.');
    $fid=(int)$fid;
    \GFAPI::update_form_property($fid,'is_active',false);
    $created=\GFAPI::get_form($fid);
    if (!is_array($created) || !empty($created['is_active'])) {
        \GFAPI::delete_form($fid);
        wp_die('Unable to secure the new form as inactive. No event was created.');
    }
    $id=wp_insert_post(wp_slash(['post_type'=>EVENT_TYPE,'post_status'=>'draft','post_title'=>$title,'post_author'=>get_current_user_id()]),true);
    if (is_wp_error($id) || !$id) {\GFAPI::delete_form($fid);wp_die('Unable to create the event.');}
    $settings['form_id']=$fid; $settings['mapping']=$plan['mapping']; $settings['attendee_slots']=$plan['slots'];
    $settings['generated_methods']=$plan['methods']; $settings['generated_form']=true;
    if (!update_post_meta($id,EVENT_META,wp_slash($settings)) || !add_post_meta($id,'_convivia_generated_form',$fid,true)) {
        \GFAPI::delete_form($fid); wp_delete_post($id,true); wp_die('Unable to save the form connection.');
    }
    if (door_post('character_event')==='1') update_post_meta($id,'_convivia_character_event','1');
    wp_safe_redirect(dashboard_url($id));exit;
});

/** Accept only a single active Square payment feed limited to the online choice. */
function wizard_square_ready(array $feeds,array $form,string $payment): bool {
    if (count($feeds)!==1) return false;
    $feed=reset($feeds); $meta=$feed['meta']??[];
    $exact=static function($logic) use ($payment): bool {
        $rules=$logic['rules']??[];
        return is_array($rules) && count($rules)===1 && (string)($rules[0]['fieldId']??'')===$payment
            && ($rules[0]['operator']??'')==='is' && ($rules[0]['value']??'')==='online';
    };
    if (empty($feed['is_active']) || empty($meta['feed_condition_conditional_logic']) || ($meta['paymentAmount']??'')!=='form_total'
        || !$exact($meta['feed_condition_conditional_logic_object']['conditionalLogic']??[])) return false;
    foreach ($form['fields']??[] as $field)
        if (in_array($field->type??'',['square','square_creditcard'],true) && ($field->conditionalLogic['actionType']??'')==='show' && $exact($field->conditionalLogic)) return true;
    return false;
}
function wizard_payment_ready(array $settings,array $form): bool {
    if (!roster_mapping_valid($settings,$form)) return false;
    $choices=gf_field_choices($form);
    foreach ($settings['attendee_slots']??[] as $slot) foreach (party_fields() as $key=>$label) if (!isset($choices[$slot[$key]??''])) return false;
    if (money_cents($settings['fee'])>0 && \GFCommon::get_currency()!=='USD') return false;
    if (!in_array('online',$settings['generated_methods']??[],true)) return true;
    if (!method_exists('\GFAPI','get_feeds') || !class_exists('\GFSquare')) return false;
    $feeds=\GFAPI::get_feeds(null,(int)$settings['form_id'],'gravityformssquare',true);
    return is_array($feeds) && wizard_square_ready($feeds,$form,$settings['mapping']['payment_method']??'');
}

/** Protect generated forms from altered quantities or invalid couple pairings before payment. */
function wizard_submission_error(array $settings,array $entry): string {
    $qty=guest_quantity($entry,$settings['mapping']);
    $slots=$settings['attendee_slots']??[];
    if (!$qty || $qty>count($slots)) return 'Select a valid number of attendees.';
    $party=party_source($entry,$settings);
    if ($party['state']!=='imported') return 'Review the details for each attendee.';
    foreach ($party['rows'] as $row) if ($row['first']==='' || $row['last']==='') return 'Enter a first and last name for each attendee.';
    $valid=validate_party($party['rows'],$qty);
    if (!$valid || $valid['invalid_pairs']) return 'Couple codes must match exactly two attendees in this registration.';
    $methods=$settings['generated_methods']??[];
    if ($methods && !in_array(mapped_value($entry,$settings['mapping'],'payment_method'),$methods,true)) return 'Select an available payment method.';
    return '';
}
add_filter('gform_validation',function($result){
    $form=$result['form']??[]; $fid=(int)($form['id']??0);
    if (!$fid) return $result;
    $events=get_posts(['post_type'=>EVENT_TYPE,'post_status'=>['draft','publish','private','pending','future','trash'],'numberposts'=>2,'fields'=>'ids','meta_key'=>'_convivia_generated_form','meta_value'=>$fid]);
    if (!$events) return $result;
    $settings=event_settings((int)$events[0]); $entry=[];
    $ids=array_values($settings['mapping']);
    foreach ($settings['attendee_slots'] as $slot) $ids=array_merge($ids,array_values($slot));
    foreach ($ids as $id) {
        $raw=rgpost('input_'.$id); $entry[$id]=is_scalar($raw)?(string)$raw:'';
    }
    $error=count($events)!==1 || !roster_event((int)$events[0]) || (int)$settings['form_id']!==$fid || !wizard_payment_ready($settings,$form)
        ? 'Registration payment setup requires review. Please contact the event organizer.' : wizard_submission_error($settings,$entry);
    if ($error!=='') {
        $result['is_valid']=false;
        foreach ($form['fields'] as $field) if ((string)$field->id===($settings['mapping']['quantity']??'')) {
            $field->failed_validation=true; $field->validation_message=$error; break;
        }
        $result['form']=$form;
    }
    return $result;
},1);

function wizard_event_panel(int $id,array $settings): void {
    if (empty($settings['generated_form'])) return;
    $fid=(int)$settings['form_id']; $form=wizard_support()?\GFAPI::get_form($fid):null;
    echo '<section id="cv-registration-form" class="cv-panel cv-workspace-extra"><h2>Registration form</h2>';
    if (!is_array($form) || !empty($form['is_trash'])) {echo '<p>Generated form unavailable. Restore it in Gravity Forms.</p></section>';return;}
    $active=!empty($form['is_active']); $online=in_array('online',$settings['generated_methods'],true);
    printf('<p><strong>%s</strong></p><p><a class="button" href="%s">Edit form / preview</a></p>',$active?'Active':'Inactive draft',esc_url(admin_url('admin.php?page=gf_edit_forms&id='.$fid)));
    if ($online) {
        echo '<p>Square setup: add the Square card field, display it only when Payment method is Credit or debit card (Square), then create one active Square feed charging the form total only for that same choice. Connect the parish Square account and test card, cash and check submissions before opening.</p>';
        printf('<p><a class="button" href="%s">Square feed settings</a> %s</p>',esc_url(admin_url('admin.php?page=gf_edit_forms&view=settings&subview=gravityformssquare&id='.$fid)),wizard_payment_ready($settings,$form)?'Feed structure matches. Test before opening.':'Square setup is not ready.');
    }
    printf('<p><label for="cv-embed">Embed on your event page (YOOtheme shortcode element)</label><br><input id="cv-embed" class="large-text" readonly value="%s" onclick="this.select()"></p>',esc_attr('[gravityform id="'.$fid.'" title="false" description="true" ajax="false"]'));
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="convivia_form_status"><input type="hidden" name="event_id" value="'.esc_attr($id).'"><input type="hidden" name="open" value="'.($active?'0':'1').'">';
    wp_nonce_field('convivia_form_status_'.$id);
    if (!$active) echo '<p><label><input type="checkbox" name="reviewed" value="1" required> I have reviewed the generated registration form and tested its payment options, if applicable.</label></p>';
    echo '<button class="button '.($active?'':'button-primary').'" '.(!$active&&(!wizard_payment_ready($settings,$form)||in_array(lifecycle_status($settings),['completed','archived'],true))?'disabled':'').'>'.($active?'Close registration form':'Open registration form').'</button></form><p class="description">This also updates the event status, except for completed or archived events. A public registration page must be created separately.</p></section>';
}
add_action('admin_post_convivia_form_status',function(){
    if (!current_user_can('manage_options')) wp_die('Access denied.','',['response'=>403]);
    $id=absint(door_post('event_id'));check_admin_referer('convivia_form_status_'.$id);
    if (!roster_event($id) || !wizard_support()) wp_die('Event or Gravity Forms unavailable.');
    $settings=event_settings($id);$fid=(int)$settings['form_id'];$form=\GFAPI::get_form($fid);
    if (empty($settings['generated_form']) || !is_array($form) || !empty($form['is_trash']) || shared_form($id,$fid)) wp_die('Generated form unavailable.');
    $open=door_post('open')==='1';
    if ($open && (in_array(lifecycle_status($settings),['completed','archived'],true) || door_post('reviewed')!=='1' || !wizard_payment_ready($settings,$form))) wp_die('Review the form and payment setup before opening.');
    $result=\GFAPI::update_form_property($fid,'is_active',$open);
    $form=\GFAPI::get_form($fid);
    if (is_wp_error($result) || !is_array($form) || (bool)$form['is_active']!==$open) wp_die('Form status could not be changed.');
    if (!in_array(lifecycle_status(event_settings($id)),['completed','archived'],true)) {
        $status=$open?'registration_open':'registration_closed';
        if (!update_post_meta($id,'_convivia_lifecycle',$status) && get_post_meta($id,'_convivia_lifecycle',true)!==$status) wp_die('Form availability changed, but the event status could not be updated. Review the workspace.');
    }
    wp_safe_redirect(dashboard_url($id));exit;
});
