<?php
namespace Convivia;
defined('ABSPATH') || exit;

const WIZARD_MAX_GUESTS = 10;

function wizard_payment_labels(bool $advance): array {
    return ['cash'=>$advance?'Cash (pay in advance)':'Cash at the event','check'=>$advance?'Check (pay in advance)':'Check','online'=>'Credit or debit card (Square)'];
}

function wizard_policy_input(array $settings,array $input,array $methods,int $now): ?array {
    $advance=($input['advance_payment']??'')==='1' && money_cents($settings['fee']??'')>0;
    $settings['advance_payment']=$advance;
    $settings['payment_deadline']='';$settings['payment_instructions']='';$settings['payment_reminder_days']=0;
    if (!$advance) return $settings;
    $deadline=$input['payment_deadline']??'';
    if (!event_datetime($deadline) || !event_datetime($settings['start']) || $deadline>=$settings['start']) return null;
    $settings['payment_deadline']=$deadline;
    if (reservation_deadline($settings)<=$now) return null;
    $instructions=$input['payment_instructions']??'';
    if (!is_string($instructions) || strlen($instructions)>1000) return null;
    $instructions=sanitize_textarea_field($instructions);
    if (array_intersect($methods,['cash','check']) && trim($instructions)==='') return null;
    $days=$input['payment_reminder_days']??'0';
    if (!is_string($days) || !in_array($days,['0','1','2','3','7'],true)) return null;
    $settings['payment_instructions']=$instructions;$settings['payment_reminder_days']=(int)$days;
    return $settings;
}

function wizard_policy_text(array $settings): string {
    $date=reservation_deadline($settings);
    if (!$date) return 'Advance payment is required. Your reservation is not confirmed until full payment is received.';
    $when=(new \DateTimeImmutable('@'.$date))->setTimezone(wp_timezone())->format('F j, Y \a\t g:i a T');
    return 'Advance payment is required by '.$when.'. Your reservation is not confirmed until full payment is received. Unpaid reservations may be cancelled. '.trim($settings['payment_instructions']??'');
}

/** Change only labels and description; stable choice values preserve payment feeds and mappings. */
function wizard_policy_plan(array $settings,array $form): ?array {
    $id=$settings['mapping']['payment_method']??'';
    $labels=wizard_payment_labels(advance_policy($settings));$found=false;
    foreach ($form['fields']??[] as $i=>$field) {
        if ((string)($field->id??'')!==$id) continue;
        if (($field->type??'')!=='radio' || empty($field->enableChoiceValue) || !is_array($field->choices)) return null;
        $copy=clone $field;$choices=[];$values=[];
        foreach ($copy->choices as $choice) {
            $value=$choice['value']??'';
            if (!isset($labels[$value]) || isset($values[$value])) return null;
            $values[$value]=true;$choice['text']=$labels[$value];$choices[]=$choice;
        }
        if (array_diff(array_keys($values),$settings['generated_methods']) || array_diff($settings['generated_methods'],array_keys($values))) return null;
        $copy->choices=$choices;$form['fields'][$i]=$copy;$found=true;
    }
    if (!$found) return null;
    $base=$settings['payment_base_description']??($form['description']??'');
    $settings['payment_base_description']=$base;
    $form['description']=$base.(advance_policy($settings)?"\n\n".esc_html(wizard_policy_text($settings)):'');
    return ['form'=>$form,'settings'=>$settings];
}

function wizard_policy_controls(array $settings,int $event=0): void {
    echo '<p><label><input type="checkbox" name="advance_payment" value="1" '.checked(advance_policy($settings),true,false).'> Require full payment in advance</label></p>';
    printf('<p><label>Payment and registration deadline (%s)<br><input type="datetime-local" name="payment_deadline" value="%s"></label></p>',esc_html(wp_timezone_string()),esc_attr($settings['payment_deadline']??''));
    printf('<p><label>Cash/check payment instructions<br><textarea class="large-text" rows="2" name="payment_instructions" maxlength="1000">%s</textarea></label></p>',esc_textarea($settings['payment_instructions']??''));
    if ($event) {
        printf('<input type="hidden" name="payment_reminder_days" value="%d"><p>Manage automatic payment reminders in <a href="%s">the email workflow</a>.</p>',workflow_reminder_days($settings,$event),esc_url(workflow_mail_url($event,'advance_unpaid')));
    } else {
        echo '<p><label>Automatic unpaid offline reminder <select name="payment_reminder_days">';
        foreach ([0=>'None',1=>'1 day before deadline',2=>'2 days before deadline',3=>'3 days before deadline',7=>'7 days before deadline'] as $days=>$label)
            printf('<option value="%d"%s>%s</option>',$days,selected((int)($settings['payment_reminder_days']??0),$days,false),esc_html($label));
        echo '</select></label></p>';
    }
    echo '<p class="description">For advance-payment events, registration closes at the deadline. Unpaid seats remain provisional until recorded as paid or explicitly released by an administrator.</p>';
}

function wizard_name_options(int $id): array {
    $inputs=[];
    foreach ([2=>'Prefix',3=>'First',4=>'Middle',6=>'Last',8=>'Suffix'] as $part=>$label)
        $inputs[]=['id'=>$id.'.'.$part,'label'=>$label,'isHidden'=>!in_array($part,[3,6],true)];
    return ['nameFormat'=>'advanced','isRequired'=>true,'inputs'=>$inputs];
}

function wizard_product_options(int $id,int $cents): array {
    $inputs=[];
    foreach ([1=>'Product Name',2=>'Price',3=>'Quantity'] as $part=>$label)
        $inputs[]=['id'=>$id.'.'.$part,'label'=>$label,'name'=>''];
    return ['inputType'=>'singleproduct','basePrice'=>'$'.number_format($cents/100,2,'.',','),'disableQuantity'=>true,'inputs'=>$inputs];
}

/** Repair only the linked admission product, preserving its ID and all other fields. */
function wizard_pricing_plan(array $settings,array $form): ?array {
    $cents=money_cents($settings['fee']??'');
    if (empty($settings['generated_form']) || !$cents || !array_key_exists('is_active',$form) || !empty($form['is_active']) || !empty($form['is_trash'])) return null;
    $quantity=null;$products=[];
    foreach ($form['fields']??[] as $index=>$field) {
        if (!is_object($field)) return null;
        if ((string)$field->id===($settings['mapping']['quantity']??'') && ($field->type??'')==='quantity') $quantity=$field;
        if (($field->type??'')==='product') $products[$index]=$field;
    }
    if (!$quantity || ($quantity->inputType??'')!=='select' || !empty($quantity->conditionalLogic) || count($products)!==1) return null;
    $index=array_key_first($products);$product=$products[$index];
    if ((int)($quantity->productField??0)!==(int)$product->id || ($product->inputType??'')!=='singleproduct' || empty($product->disableQuantity) || !empty($product->conditionalLogic)) return null;
    $price=(string)($product->basePrice??'');
    if (money_cents(str_replace([',','$'],'',$price))!==$cents) return null;
    $options=wizard_product_options((int)$product->id,$cents);
    $inputs=$product->inputs??[];$found=[];
    foreach ($inputs as $input) {
        $id=(string)($input['id']??'');
        if (!in_array($id,array_column($options['inputs'],'id'),true) || isset($found[$id])) return null;
        $found[$id]=$input;
    }
    $fixed=[];
    foreach ($options['inputs'] as $input) $fixed[]=$found[$input['id']]??$input;
    if (count($found)===3 && $price===$options['basePrice']) return null;
    $copy=clone $product;$copy->inputs=$fixed;$copy->basePrice=$options['basePrice'];$form['fields'][$index]=$copy;
    return $form;
}

function wizard_billing_options(int $id,string $payment): array {
    $inputs=[];
    foreach ([1=>'Street Address',2=>'Address Line 2',3=>'City',4=>'State / Province',5=>'ZIP / Postal Code',6=>'Country'] as $part=>$label) {
        $input=['id'=>$id.'.'.$part,'label'=>$label,'isHidden'=>false];
        if ($part===6) $input['defaultValue']='US';
        $inputs[]=$input;
    }
    return ['addressType'=>'international','isRequired'=>true,'inputs'=>$inputs,
        'description'=>'Enter the billing address associated with your payment card.',
        'conditionalLogic'=>['actionType'=>'show','logicType'=>'all','rules'=>[['fieldId'=>(int)$payment,'operator'=>'is','value'=>'online']]]];
}

function wizard_billing_ready(array $form,string $payment): bool {
    if ($payment==='') return false;
    foreach ($form['fields']??[] as $raw) {
        $field=(array)$raw;
        if (($field['type']??'')!=='address' || empty($field['isRequired']) || !empty($field['hideCountry']) || !empty($field['hideState'])) continue;
        $logic=$field['conditionalLogic']??[];$rules=$logic['rules']??[];
        if (($logic['actionType']??'')!=='show' || count($rules)!==1 || (string)($rules[0]['fieldId']??'')!==$payment || ($rules[0]['operator']??'')!=='is' || ($rules[0]['value']??'')!=='online') continue;
        $visible=[];
        foreach ($field['inputs']??[] as $input) if (empty($input['isHidden'])) $visible[]=(string)$input['id'];
        $required=array_map(fn($part)=>$field['id'].'.'.$part,[1,3,4,5,6]);
        if (!array_diff($required,$visible)) return true;
    }
    return false;
}

/** Add only an address to an unused, inactive draft; never replace an existing field. */
function wizard_billing_plan(array $settings,array $form): ?array {
    if (empty($settings['generated_form']) || !money_cents($settings['fee']??'') || !in_array('online',$settings['generated_methods']??[],true)
        || !array_key_exists('is_active',$form) || !empty($form['is_active']) || !empty($form['is_trash'])) return null;
    $payment=$settings['mapping']['payment_method']??'';$position=null;$ids=[];
    foreach ($form['fields']??[] as $index=>$raw) {
        $field=(array)$raw;$id=(string)($field['id']??'');
        if (!ctype_digit($id) || (int)$id<1 || (int)$id>=PHP_INT_MAX || isset($ids[(int)$id]) || ($field['type']??'')==='address') return null;
        $ids[(int)$id]=true;
        if ($id===$payment && ($field['type']??'')==='radio' && !empty($field['enableChoiceValue']) && in_array('online',array_column($field['choices']??[],'value'),true)) $position=$index;
    }
    if ($position===null) return null;
    $id=max(array_keys($ids))+1;
    array_splice($form['fields'],$position+1,0,[['id'=>$id,'type'=>'address','label'=>'Billing Address']+wizard_billing_options($id,$payment)]);
    return $form;
}

/** Deterministic form and private roster mapping, without writing to WordPress. */
function wizard_blueprint(string $title, string $fee, int $max, array $methods): array {
    $paid = money_cents($fee) > 0;
    $fields=[]; $next=1;
    $add=static function(string $type,string $label,array $options=[]) use (&$fields,&$next): string {
        $id=$next++;
        $fields[]=array_replace(['id'=>$id,'type'=>$type,'label'=>$label,'isRequired'=>false],$options);
        return (string)$id;
    };
    $name=$add('name','Registration contact name',wizard_name_options($next));
    $mapping=[
        'first_name'=>$name.'.3',
        'last_name'=>$name.'.6',
        'email'=>$add('email','Registration contact: email',['isRequired'=>true]),
        'phone'=>$add('phone','Phone',['phoneFormat'=>'international']),
    ];
    $choices=[];
    for ($i=1;$i<=$max;$i++) $choices[]=['text'=>(string)$i,'value'=>(string)$i];
    if ($paid) {
        $product=$add('product','Admission per person',wizard_product_options($next,money_cents($fee)));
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
        $name=$add('name','Name',wizard_name_options($next)+['conditionalLogic'=>$logic]);
        $slots[]=[
            'first'=>$name.'.3',
            'last'=>$name.'.6',
            'email'=>$add('email','Attendee email',['isRequired'=>true,'conditionalLogic'=>$logic,'description'=>'For individual event information, including character assignments if applicable.']),
            'dietary'=>$add('textarea','Dietary restrictions',['maxLength'=>1000,'conditionalLogic'=>$logic]),
            'couple'=>$add('text','Couple code',['maxLength'=>20,'conditionalLogic'=>$logic,'description'=>'Optional. If registering as a couple, enter the same short code for exactly two attendees (for example A). Leave blank otherwise.']),
        ];
    }
    $add('section','Registration and payment');
    $mapping['notes']=$add('textarea','Additional registration notes');
    if ($paid) {
        $labels=wizard_payment_labels(false);
        $choices=[];
        foreach ($methods as $method) if (isset($labels[$method])) $choices[]=['text'=>$labels[$method],'value'=>$method];
        $mapping['payment_method']=$add('radio','Payment method',['choices'=>$choices,'enableChoiceValue'=>true,'isRequired'=>true]);
        if (in_array('online',$methods,true)) $add('address','Billing Address',wizard_billing_options($next,$mapping['payment_method']));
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
    $policy=wizard_policy_input($settings,$input,$methods,time());
    if ($policy===null) $errors[]='advance payment deadline or instructions'; else $settings=$policy;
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
    echo '</fieldset><h2>Payment policy</h2>';wizard_policy_controls(event_defaults());
    echo '<h2>Event type</h2><p><label><input type="checkbox" name="character_event" value="1"> This event uses assigned characters (e.g. a murder mystery dinner)</label></p><h2>Attendee information</h2><p>The form collects individual names, required email addresses, dietary restrictions and couple codes. The contact can register multiple people with one payment.</p><p>The new form starts inactive. Review its preview and payment settings before opening registration.</p><button class="button button-primary">Create event and registration form</button></form></div>';
}

add_action('admin_post_convivia_create_event',function(){
    if (!current_user_can('manage_options')) wp_die('Access denied.','',['response'=>403]);
    check_admin_referer('convivia_create_event');
    if (!wizard_support()) admin_action_error('Gravity Forms is not available.',0,true);
    [$title,$settings,$max,$methods,$errors]=wizard_input(wp_unslash($_POST));
    if ($errors) admin_action_error('Please review these event settings: '.implode(', ',$errors),0,true);
    if (money_cents($settings['fee'])>0 && \GFCommon::get_currency()!=='USD') admin_action_error('Paid Convivia forms require Gravity Forms to use USD.',0,true);
    $plan=wizard_blueprint($title,$settings['fee'],$max,$methods);
    $form=$plan['form'];
    $form['fields']=array_map(static fn($field)=>\GF_Fields::create($field),$form['fields']);
    $settings['mapping']=$plan['mapping'];$settings['generated_methods']=$plan['methods'];
    if (advance_policy($settings)) {
        $policy=wizard_policy_plan($settings,$form);
        if (!$policy || (!empty($settings['payment_reminder_days']) && (!ensure_mail_tables() || !ensure_mail_cron()))) admin_action_error('Unable to configure advance payment or its reminder.',0,true);
        $settings=$policy['settings'];$form=$policy['form'];
    }
    $fid=\GFAPI::add_form($form);
    if (is_wp_error($fid) || !(int)$fid) admin_action_error('Gravity Forms could not create the registration form.',0,true);
    $fid=(int)$fid;
    \GFAPI::update_form_property($fid,'is_active',false);
    $created=\GFAPI::get_form($fid);
    if (!is_array($created) || !empty($created['is_active'])) {
        \GFAPI::delete_form($fid);
        admin_action_error('Unable to secure the new form as inactive. No event was created.',0,true);
    }
    $id=wp_insert_post(wp_slash(['post_type'=>EVENT_TYPE,'post_status'=>'draft','post_title'=>$title,'post_author'=>get_current_user_id()]),true);
    if (is_wp_error($id) || !$id) {\GFAPI::delete_form($fid);admin_action_error('Unable to create the event.',0,true);}
    $settings['form_id']=$fid; $settings['mapping']=$plan['mapping']; $settings['attendee_slots']=$plan['slots'];
    $settings['generated_methods']=$plan['methods']; $settings['generated_form']=true; $settings['generated_require_email']=true;
    if (!update_post_meta($id,EVENT_META,wp_slash($settings)) || !add_post_meta($id,'_convivia_generated_form',$fid,true)) {
        \GFAPI::delete_form($fid); wp_delete_post($id,true); admin_action_error('Unable to save the form connection.',0,true);
    }
    if (door_post('character_event')==='1') update_post_meta($id,'_convivia_character_event','1');
    wp_safe_redirect(dashboard_url($id));exit;
});

/** Accept only a single active Square payment feed limited to the online choice. */
function wizard_square_ready(array $feeds,array $form,string $payment): bool {
    return !wizard_square_errors($feeds,$form,$payment);
}
function wizard_square_errors(array $feeds,array $form,string $payment): array {
    $errors=[];
    if (count($feeds)!==1) $errors[]='Exactly one active Square payment feed is required for this form.';
    $feed=reset($feeds); $meta=$feed['meta']??[];
    $exact=static function($logic) use ($payment): bool {
        $rules=$logic['rules']??[];
        return is_array($rules) && count($rules)===1 && (string)($rules[0]['fieldId']??'')===$payment
            && ($rules[0]['operator']??'')==='is' && ($rules[0]['value']??'')==='online';
    };
    if (count($feeds)===1) {
        if (empty($feed['is_active'])) $errors[]='Activate the Square payment feed.';
        if (($meta['paymentAmount']??'')!=='form_total') $errors[]='Set the Square feed Payment Amount to Form Total.';
        if (empty($meta['feed_condition_conditional_logic']) || !$exact($meta['feed_condition_conditional_logic_object']['conditionalLogic']??[])) $errors[]='Set the Square feed condition to Payment method is Credit or debit card (Square), with no additional rules.';
    }
    $card=false;$conditional=false;
    foreach ($form['fields']??[] as $field) {
        if (!in_array($field->type??'',['square','square_creditcard'],true)) continue;
        $card=true;
        if (($field->conditionalLogic['actionType']??'')==='show' && $exact($field->conditionalLogic)) $conditional=true;
    }
    if (!$card) $errors[]='Add the Square card field in the Gravity Forms editor.';
    elseif (!$conditional) $errors[]='Set the Square card field to show only when Payment method is Credit or debit card (Square).';
    return $errors;
}
function wizard_payment_ready(array $settings,array $form): bool {
    return !wizard_payment_errors($settings,$form);
}
function wizard_payment_errors(array $settings,array $form): array {
    $errors=[];
    if (wizard_pricing_plan($settings,$form)) $errors[]='Repair the admission pricing field before opening registration.';
    if (!roster_mapping_valid($settings,$form)) $errors[]='One or more registration field mappings are missing. Review the generated form fields.';
    if (advance_policy($settings)) {
        if (!reservation_deadline($settings) || !event_datetime($settings['start']) || $settings['payment_deadline']>=$settings['start']) $errors[]='Set a valid advance-payment deadline before the event.';
        $policy=wizard_policy_plan($settings,$form);
        if (!$policy) $errors[]='The payment method field no longer matches the configured payment policy.';
        else foreach ($form['fields'] as $i=>$field)
            if ((string)$field->id===($settings['mapping']['payment_method']??'') && $field->choices!==$policy['form']['fields'][$i]->choices) $errors[]='Save the payment policy again to synchronize the payment choice labels.';
    }
    $choices=gf_field_choices($form);
    foreach ($settings['attendee_slots']??[] as $slot) foreach (party_fields() as $key=>$label) if (!isset($choices[$slot[$key]??''])) $errors[]='One or more individual attendee fields are missing from the form.';
    if (money_cents($settings['fee'])>0 && \GFCommon::get_currency()!=='USD') $errors[]='Set the Gravity Forms currency to USD.';
    if (!in_array('online',$settings['generated_methods']??[],true)) return array_values(array_unique($errors));
    // Do not interrupt registrations on previously opened legacy forms after a plugin update.
    if (empty($form['is_active']) && !wizard_billing_ready($form,$settings['mapping']['payment_method']??'')) $errors[]='Add or review the required card-only billing address.';
    // The official Square add-on uses GF_Square (GFSquare is its JavaScript name).
    if (!method_exists('\GFAPI','get_feeds') || !class_exists('\GF_Square')) $errors[]='The Gravity Forms Square add-on or feed API is unavailable.';
    else {
        $feeds=\GFAPI::get_feeds(null,(int)$settings['form_id'],'gravityformssquare',true);
        if (!is_array($feeds)) $errors[]='Unable to retrieve an active Square feed. Verify that the feed is enabled in Gravity Forms.';
        else $errors=array_merge($errors,wizard_square_errors($feeds,$form,$settings['mapping']['payment_method']??''));
    }
    return array_values(array_unique($errors));
}

/** Protect generated forms from altered quantities or invalid couple pairings before payment. */
function wizard_submission_error(array $settings,array $entry): string {
    $errors=wizard_submission_errors($settings,$entry);
    return $errors?reset($errors):'';
}
function wizard_submission_errors(array $settings,array $entry): array {
    $quantityField=$settings['mapping']['quantity']??'';
    if (advance_policy($settings) && (!reservation_deadline($settings) || reservation_deadline($settings)<=time())) return [$quantityField=>'The advance payment and registration deadline has passed.'];
    $qty=guest_quantity($entry,$settings['mapping']);
    $slots=$settings['attendee_slots']??[];
    if (!$qty || $qty>count($slots) || $qty>PARTY_LIMIT) return [$quantityField=>'Select a valid number of attendees.'];
    $errors=[];$couples=[];
    foreach (array_slice($slots,0,$qty) as $i=>$slot) {
        $person=[];$label='Attendee '.($i+1).': ';
        foreach (party_fields() as $key=>$name) {
            $field=$slot[$key]??$quantityField;$value=mapped_value($entry,$slot,$key);
            $limit=$key==='dietary'?1000:($key==='email'?254:100);
            if (strlen($value)>$limit) {$errors[$field]=$label.$name.' is too long.';continue;}
            $person[$key]=$key==='dietary'?sanitize_textarea_field($value):sanitize_text_field($value);
        }
        foreach (['first'=>'first','last'=>'last'] as $key=>$name)
            if (($person[$key]??'')==='' && !isset($errors[$slot[$key]])) $errors[$slot[$key]]=$label.'enter a '.$name.' name.';
        $email=$person['email']??'';
        if (($email==='' && !empty($settings['generated_require_email'])) || ($email!=='' && (!is_email($email) || preg_match('/[\r\n,;]/',$email))))
            $errors[$slot['email']]=$label.'enter a valid email address.';
        $couple=$person['couple']??'';
        if ($couple!=='') {
            if (!preg_match('/^[A-Za-z0-9_-]{1,20}$/D',$couple)) $errors[$slot['couple']]=$label.'use a short couple code containing only letters, numbers, hyphens or underscores, or leave it blank.';
            else $couples[strtolower($couple)][]=['field'=>$slot['couple'],'label'=>$label];
        }
    }
    foreach ($couples as $pair) if (count($pair)!==2) foreach ($pair as $attendee)
        $errors[$attendee['field']]=$attendee['label'].'a couple code must match exactly two attendees. Enter the same code for your partner, or leave the field blank.';
    if ($errors) return $errors;
    $party=party_source($entry,$settings);
    if ($party['state']!=='imported') return [$quantityField=>'Attendee details could not be verified. Review the visible attendee sections or contact the organizer.'];
    $valid=validate_party($party['rows'],$qty);
    if (!$valid || $valid['invalid_pairs']) return [$quantityField=>'Couple codes must match exactly two attendees in this registration.'];
    $methods=$settings['generated_methods']??[];
    if ($methods && !in_array(mapped_value($entry,$settings['mapping'],'payment_method'),$methods,true)) return [$settings['mapping']['payment_method']??$quantityField=>'Select an available payment method.'];
    return [];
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
        $raw=rgpost('input_'.str_replace('.','_',(string)$id)); $entry[$id]=is_scalar($raw)?(string)$raw:'';
    }
    $errors=count($events)!==1 || !roster_event((int)$events[0]) || (int)$settings['form_id']!==$fid || !wizard_payment_ready($settings,$form)
        ? [$settings['mapping']['quantity']??''=>'Registration payment setup requires review. Please contact the event organizer.'] : wizard_submission_errors($settings,$entry);
    if ($errors) {
        $result['is_valid']=false;
        $byField=[];
        foreach ($errors as $id=>$message) $byField[explode('.',(string)$id)[0]][]=$message;
        foreach ($form['fields'] as $field) if (isset($byField[$field->id])) {
            $field->failed_validation=true; $field->validation_message=implode(' ',array_unique($byField[$field->id]));
        }
        $result['form']=$form;
    }
    return $result;
},1);

// Override the generic receipt for an advance-payment form. A paid label alone is not confirmation.
add_filter('gform_confirmation',function($confirmation,$form,$entry,$ajax){
    $fid=(int)($form['id']??0);
    if (!$fid) return $confirmation;
    $events=get_posts(['post_type'=>EVENT_TYPE,'post_status'=>['draft','publish','private','pending','future'],'numberposts'=>2,'fields'=>'ids','meta_key'=>'_convivia_generated_form','meta_value'=>$fid]);
    if (count($events)!==1) return $confirmation;
    $event=(int)$events[0];$settings=event_settings($event);
    if ((int)$settings['form_id']!==$fid || !advance_policy($settings)) return $confirmation;
    $state=reservation_state($entry,$settings,null,$event);
    if ($state==='confirmed') return '<p>Thank you! Your payment has been received and your reservation is confirmed.</p>';
    return '<p>Thank you. Your registration has been received.</p><p>'.esc_html(wizard_policy_text($settings)).'</p><p>If you paid online and are unsure of your payment status, contact the event organizer before paying again.</p>';
},10,4);

add_action('admin_post_convivia_payment_policy',function(){
    if (!current_user_can('manage_options')) wp_die('Access denied.','',['response'=>403]);
    $id=absint(door_post('event_id'));check_admin_referer('convivia_payment_policy_'.$id);
    $error=static function(string $message) use ($id) {admin_action_error($message,$id,false,'cv-payment-policy');};
    if (!roster_event($id) || !wizard_support()) $error('Event or Gravity Forms unavailable.');
    $settings=event_settings($id);$fid=(int)$settings['form_id'];
    $old=\GFAPI::get_form($fid);
    if (empty($settings['generated_form']) || !money_cents($settings['fee']) || (int)get_post_meta($id,'_convivia_generated_form',true)!==$fid
        || !is_array($old) || !empty($old['is_active']) || !empty($old['is_trash']) || shared_form($id,$fid)
        || in_array(lifecycle_status($settings),['completed','archived'],true)) $error('Close the dedicated registration form before changing its payment policy.');
    $next=wizard_policy_input($settings,wp_unslash($_POST),$settings['generated_methods'],time());
    if (!$next) $error('Enter a future deadline before the event and instructions for cash/check payments.');
    if (advance_policy($settings)!==advance_policy($next)) foreach (['active','spam','trash'] as $status) {
        $count=\GFAPI::count_entries($fid,['status'=>$status]);
        if ($count!==0 && $count!=='0') $error('The policy cannot be switched after registrations exist. Existing advance-payment deadlines can be adjusted while the form is closed.');
    }
    $plan=wizard_policy_plan($next,$old);
    if (!$plan) $error('Payment choices have been customized. Review the generated payment method field.');
    if (!empty($next['payment_reminder_days']) && (!ensure_mail_tables() || !ensure_mail_cron())) $error('The automatic reminder could not be scheduled. No policy changes made.');
    $next=$plan['settings'];unset($next['lifecycle']);
    $result=\GFAPI::update_form($plan['form']);
    $saved=\GFAPI::get_form($fid);$valid=is_array($saved) && empty($saved['is_active']) && roster_mapping_valid($next,$saved);
    if ($valid) foreach ($saved['fields'] as $i=>$field) if ((string)$field->id===($next['mapping']['payment_method']??'')) {
        foreach ($plan['form']['fields'] as $target) if ($target->id==$field->id && $field->choices!==$target->choices) $valid=false;
    }
    $current=get_post_meta($id,EVENT_META,true);
    if (is_wp_error($result) || !$result || !$valid || ($current!==$next && !update_post_meta($id,EVENT_META,wp_slash($next)))) {
        $rollback=\GFAPI::update_form($old);
        $error(is_wp_error($rollback)||!$rollback?'Payment policy could not be saved or restored. Keep registration closed and review the form.':'Payment policy could not be saved. The previous form was restored.');
    }
    wp_safe_redirect(dashboard_view_url($id,'setup','cv-payment-policy'));exit;
});

/** Upgrade only the original, unused generated draft; keep unrelated field IDs. */
function wizard_upgrade_plan(array $settings,array $form,string $title): ?array {
    if (empty($settings['generated_form']) || !empty($settings['generated_require_email'])
        || !array_key_exists('is_active',$form) || !empty($form['is_active']) || !empty($form['is_trash'])
        || empty($settings['attendee_slots'])) return null;
    $fields=[]; $replace=[]; $remove=[];
    foreach ($form['fields']??[] as $field) {
        if (!is_object($field) || empty($field->id) || isset($fields[$field->id])) return null;
        $fields[$field->id]=$field;
    }
    $combine=static function(array &$map,string $first,string $last,string $label) use ($fields,&$replace,&$remove): bool {
        $a=$map[$first]??''; $b=$map[$last]??'';
        if (($fields[$a]->type??'')!=='text' || ($fields[$b]->type??'')!=='text' || $a===$b
            || isset($replace[$a]) || isset($remove[$b]) || isset($replace[$b]) || isset($remove[$a]) || ($fields[$a]->conditionalLogic??null)!==($fields[$b]->conditionalLogic??null)) return false;
        $replace[$a]=['id'=>(int)$a,'type'=>'name','label'=>$label,'conditionalLogic'=>$fields[$a]->conditionalLogic??null]+wizard_name_options((int)$a);
        $remove[$b]=true;
        $map[$first]=$a.'.3'; $map[$last]=$a.'.6';
        return true;
    };
    if (!$combine($settings['mapping'],'first_name','last_name','Registration contact name')) return null;
    foreach ($settings['attendee_slots'] as &$slot) {
        if (!$combine($slot,'first','last','Name')) return null;
        $email=$slot['email']??'';
        if (($fields[$email]->type??'')!=='email') return null;
        $replace[$email]=clone $fields[$email];
        $replace[$email]->isRequired=true;
        $replace[$email]->description='For individual event information, including character assignments if applicable.';
    }
    unset($slot);
    // Reject conditional rules referring to either original name field.
    $changedNames=$remove;
    foreach ($replace as $key=>$field) if (is_array($field)) $changedNames[$key]=true;
    foreach ($fields as $field) foreach ($field->conditionalLogic['rules']??[] as $rule)
        if (isset($changedNames[$rule['fieldId']??''])) return null;
    // Custom notifications/confirmations can contain references to the old fields.
    $messages=json_encode([$form['notifications']??[], $form['confirmations']??[]]);
    foreach ($changedNames as $key=>$unused)
        if (preg_match('/[:"]'.preg_quote((string)$key,'/').'(?:[.}]|")/',(string)$messages)) return null;
    $form['fields']=[];
    foreach ($fields as $key=>$field) if (!isset($remove[$key])) $form['fields'][]=$replace[$key]??$field;
    $form['title']=$title.' - Registration';
    $settings['generated_require_email']=true;
    unset($settings['lifecycle']);
    return ['form'=>$form,'settings'=>$settings];
}

/** Use the supported API, then confirm an ambiguous response against GF's feed table. */
function wizard_draft_feeds(int $fid): ?array {
    if (!$fid) return null;
    $feeds=\GFAPI::get_feeds(null,$fid,null,null);
    if (is_array($feeds)) return $feeds;
    global $wpdb;
    // Some Gravity Forms versions return WP_Error when there are no matching feeds.
    // Do not assume that any API error means empty: independently check this form.
    $previous=$wpdb->suppress_errors(true);
    $rows=$wpdb->get_results($wpdb->prepare("SELECT id, addon_slug FROM {$wpdb->prefix}gf_addon_feed WHERE form_id=%d",$fid),ARRAY_A);
    $error=$wpdb->last_error;
    $wpdb->suppress_errors($previous);
    return is_array($rows) && !$error?$rows:null;
}

function wizard_draft_feed_error(?array $feeds): string {
    if ($feeds===null) return 'Convivia could not verify the form feeds. No changes made.';
    if (!$feeds) return '';
    $slugs=[];
    foreach ($feeds as $feed) if (is_array($feed) && is_string($feed['addon_slug']??null) && $feed['addon_slug']!=='') $slugs[]=$feed['addon_slug'];
    $labels=$slugs?' ('.implode(', ',array_unique($slugs)).')':'';
    return 'This draft has '.count($feeds).' configured add-on feed(s)'.$labels.'. Review them in Gravity Forms before upgrading. No changes made.';
}

add_action('admin_post_convivia_upgrade_draft',function(){
    if (!current_user_can('manage_options')) wp_die('Access denied.','',['response'=>403]);
    $id=absint(door_post('event_id')); check_admin_referer('convivia_upgrade_draft_'.$id);
    if (!roster_event($id) || !wizard_support() || door_post('confirmed')!=='1') admin_action_error('Confirm the draft upgrade first.',$id,false,'cv-registration-form');
    $settings=event_settings($id); $fid=(int)$settings['form_id'];
    if (!$fid || (int)get_post_meta($id,'_convivia_generated_form',true)!==$fid || shared_form($id,$fid)
        || !method_exists('\\GFAPI','update_form') || !method_exists('\\GFAPI','get_feeds') || !method_exists('\\GFAPI','count_entries')) admin_action_error('This draft cannot be upgraded safely.',$id,false,'cv-registration-form');
    $old=\GFAPI::get_form($fid);
    $plan=is_array($old)?wizard_upgrade_plan($settings,$old,get_the_title($id)):null;
    if (!$plan) admin_action_error('This form is active, already upgraded, or its fields have been customized. No changes made.',$id,false,'cv-registration-form');
    foreach (['active','spam','trash'] as $status) {
        $count=\GFAPI::count_entries($fid,['status'=>$status]);
        if ($count!==0 && $count!=='0') admin_action_error('The form must have no entries, including spam and trash. No changes made.',$id,false,'cv-registration-form');
    }
    $feedError=wizard_draft_feed_error(wizard_draft_feeds($fid));
    if ($feedError!=='') admin_action_error($feedError,$id,false,'cv-registration-form');
    $new=$plan['form'];
    $new['fields']=array_map(static fn($field)=>is_array($field)?\GF_Fields::create($field):$field,$new['fields']);
    $result=\GFAPI::update_form($new);
    $saved=\GFAPI::get_form($fid);
    $ok=!is_wp_error($result) && $result && is_array($saved) && empty($saved['is_active'])
        && ($saved['title']??'')===$new['title'] && roster_mapping_valid($plan['settings'],$saved);
    if ($ok) {
        $choices=gf_field_choices($saved); $required=[];
        foreach ($saved['fields'] as $field) if (($field->type??'')==='email' && !empty($field->isRequired)) $required[$field->id]=true;
        foreach ($plan['settings']['attendee_slots'] as $slot) {
            foreach ($slot as $field) if (!isset($choices[$field])) $ok=false;
            if (!isset($required[$slot['email']])) $ok=false;
        }
    }
    if (!$ok || !update_post_meta($id,EVENT_META,wp_slash($plan['settings']))) {
        $rollback=\GFAPI::update_form($old);
        admin_action_error(is_wp_error($rollback)||!$rollback?'Upgrade and rollback failed. Keep the form inactive and review its settings.':'Upgrade was not completed. The previous draft was restored.',$id,false,'cv-registration-form');
    }
    wp_safe_redirect(dashboard_view_url($id,'setup','cv-registration-form')); exit;
});

add_action('admin_post_convivia_add_billing_address',function(){
    if (!current_user_can('manage_options')) wp_die('Access denied.','',['response'=>403]);
    $id=absint(door_post('event_id'));check_admin_referer('convivia_add_billing_address_'.$id);
    $error=static function(string $message) use ($id) {admin_action_error($message,$id,false,'cv-registration-form');};
    if (!roster_event($id) || !wizard_support()) $error('Event or Gravity Forms unavailable.');
    $settings=event_settings($id);$fid=(int)$settings['form_id'];
    if (!$fid || (int)get_post_meta($id,'_convivia_generated_form',true)!==$fid || shared_form($id,$fid) || in_array(lifecycle_status($settings),['completed','archived'],true)) $error('This form cannot be updated safely.');
    $old=\GFAPI::get_form($fid);
    $new=is_array($old)?wizard_billing_plan($settings,$old):null;
    if (!$new || !roster_mapping_valid($settings,$old)) $error('Close the generated form and review any existing address fields. No changes made.');
    foreach (['active','spam','trash'] as $status) {
        $count=\GFAPI::count_entries($fid,['status'=>$status]);
        if ($count!==0 && $count!=='0') $error('This form already has entries. Add or review the billing address in Gravity Forms instead. No changes made.');
    }
    $new['fields']=array_map(static fn($field)=>is_array($field)?\GF_Fields::create($field):$field,$new['fields']);
    $result=\GFAPI::update_form($new);$saved=\GFAPI::get_form($fid);
    $ok=!is_wp_error($result) && $result && is_array($saved) && empty($saved['is_active']) && roster_mapping_valid($settings,$saved)
        && wizard_billing_ready($saved,$settings['mapping']['payment_method']);
    if ($ok) {
        $expected=array_map(fn($field)=>(string)$field->id,$new['fields']);
        $actual=array_map(fn($field)=>(string)$field->id,$saved['fields']);
        $ok=$expected===$actual;
    }
    if (!$ok) {
        $rollback=\GFAPI::update_form($old);
        $error(is_wp_error($rollback)||!$rollback?'Billing address could not be added or restored. Keep registration closed and review the form.':'Billing address could not be added. The previous draft was restored.');
    }
    wp_safe_redirect(dashboard_view_url($id,'setup','cv-registration-form'));exit;
});

add_action('admin_post_convivia_repair_pricing',function(){
    if (!current_user_can('manage_options')) wp_die('Access denied.','',['response'=>403]);
    $id=absint(door_post('event_id'));check_admin_referer('convivia_repair_pricing_'.$id);
    $error=static function(string $message) use ($id) {admin_action_error($message,$id,false,'cv-registration-form');};
    if (!roster_event($id) || !wizard_support()) $error('Event or Gravity Forms unavailable.');
    $settings=event_settings($id);$fid=(int)$settings['form_id'];
    if (!$fid || (int)get_post_meta($id,'_convivia_generated_form',true)!==$fid || shared_form($id,$fid) || in_array(lifecycle_status($settings),['completed','archived'],true)) $error('This form cannot be updated safely.');
    $old=\GFAPI::get_form($fid);$new=is_array($old)?wizard_pricing_plan($settings,$old):null;
    if (!$new || !roster_mapping_valid($settings,$old)) $error('Close registration and review the admission product. No changes made.');
    foreach (['active','spam','trash'] as $status) {
        $count=\GFAPI::count_entries($fid,['status'=>$status]);
        if ($count!==0 && $count!=='0') $error('Entries already exist. Review the pricing field manually before making changes. No changes made.');
    }
    $result=\GFAPI::update_form($new);$saved=\GFAPI::get_form($fid);
    $ok=!is_wp_error($result) && $result && is_array($saved) && empty($saved['is_active']) && roster_mapping_valid($settings,$saved) && !wizard_pricing_plan($settings,$saved);
    if ($ok) {
        $expected=array_map(fn($field)=>(string)$field->id,$new['fields']);
        $actual=array_map(fn($field)=>(string)$field->id,$saved['fields']);
        $ok=$expected===$actual;
        foreach ($new['fields'] as $i=>$target) if (($target->type??'')==='product') {
            $actualProduct=$saved['fields'][$i]??null;
            $ok=$ok && ($actualProduct->basePrice??'')===$target->basePrice && array_map('strval',array_column($actualProduct->inputs??[],'id'))===array_map('strval',array_column($target->inputs,'id'));
        }
    }
    if (!$ok) {
        $rollback=\GFAPI::update_form($old);
        $error(is_wp_error($rollback)||!$rollback?'Pricing repair could not be saved or restored. Keep registration closed and review the form.':'Pricing repair could not be saved. The prior form was restored.');
    }
    wp_safe_redirect(dashboard_view_url($id,'setup','cv-registration-form'));exit;
});

function wizard_event_panel(int $id,array $settings): void {
    if (empty($settings['generated_form'])) return;
    $fid=(int)$settings['form_id']; $form=wizard_support()?\GFAPI::get_form($fid):null;
    echo '<section id="cv-registration-form" class="cv-panel cv-workspace-extra"><h2>Registration form</h2>';
    if (!is_array($form) || !empty($form['is_trash'])) {echo '<p>Generated form unavailable. Restore it in Gravity Forms.</p></section>';return;}
    $active=!empty($form['is_active']); $online=in_array('online',$settings['generated_methods'],true);
    $errors=wizard_payment_errors($settings,$form);
    if (!$active && advance_policy($settings) && reservation_deadline($settings)<=time()) $errors[]='The advance-payment deadline has passed. Set a future deadline before opening registration.';
    printf('<p><strong>%s</strong></p><p><a class="button" href="%s">Edit form / preview</a></p>',$active?'Active':'Inactive draft',esc_url(admin_url('admin.php?page=gf_edit_forms&id='.$fid)));
    if (money_cents($settings['fee'])>0) {
        if (!$active && wizard_pricing_plan($settings,$form) && !in_array(lifecycle_status($settings),['completed','archived'],true)) {
            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="convivia_repair_pricing"><input type="hidden" name="event_id" value="'.esc_attr($id).'">';
            wp_nonce_field('convivia_repair_pricing_'.$id);
            echo '<p>Repair the native admission product inputs on this unused form. The admission price, quantity field, form ID and Square feed remain unchanged.</p><button class="button">Repair admission pricing</button></form>';
        }
        echo '<div id="cv-payment-policy"><h3>Payment policy</h3>';
        if (advance_policy($settings)) printf('<p><strong>Advance payment required.</strong> %s</p>',esc_html(wizard_policy_text($settings)));
        else echo '<p>Payment at the event is allowed.</p>';
        if (!$active && !in_array(lifecycle_status($settings),['completed','archived'],true)) {
            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="convivia_payment_policy"><input type="hidden" name="event_id" value="'.esc_attr($id).'">';
            wp_nonce_field('convivia_payment_policy_'.$id);wizard_policy_controls($settings,$id);
            echo '<button class="button">Save payment policy</button></form>';
        } else echo '<p>Close registration before editing the payment policy.</p>';
        echo '</div>';
        if (advance_policy($settings)) printf('<p><a class="button" href="%s">Configure registration emails and reminders</a></p>',esc_url(mail_url($id)));
    }
    if (!$active && empty($settings['generated_require_email'])) {
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="convivia_upgrade_draft"><input type="hidden" name="event_id" value="'.esc_attr($id).'">';
        wp_nonce_field('convivia_upgrade_draft_'.$id);
        echo '<p>Upgrade an unused draft to combined first/last name fields, required attendee emails and a clean form title. The form ID and payment field IDs stay the same. Only forms without entries or feeds can be upgraded.</p><p><label><input type="checkbox" name="confirmed" value="1" required> I have reviewed any custom fields and notifications.</label></p><button class="button">Upgrade draft form</button></form>';
    }
    if ($online) {
        if (wizard_billing_ready($form,$settings['mapping']['payment_method']??'')) echo '<p><strong>Billing address:</strong> Required for credit or debit card payments only.</p>';
        elseif (!$active && wizard_billing_plan($settings,$form) && !in_array(lifecycle_status($settings),['completed','archived'],true)) {
            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="convivia_add_billing_address"><input type="hidden" name="event_id" value="'.esc_attr($id).'">';
            wp_nonce_field('convivia_add_billing_address_'.$id);
            echo '<p>Add the required card-only billing address to this unused draft. Existing fields and payment feeds are retained.</p><button class="button">Add billing address</button></form>';
        } else echo '<p><strong>Billing address needs review.</strong> Close registration if active, then verify the Address field is required, includes street, city, state, postal code and country, and is shown only for card payments.</p>';
        echo '<p>Square setup: add the Square card field, display it only when Payment method is Credit or debit card (Square), then create one active Square feed charging the form total only for that same choice. Map the billing address in the Square feed where supported. Connect the parish Square account and test card, cash and check submissions before opening.</p>';
        printf('<p><a class="button" href="%s">Square feed settings</a> %s</p>',esc_url(admin_url('admin.php?page=gf_edit_forms&view=settings&subview=gravityformssquare&id='.$fid)),!$errors?'Feed structure matches. Test before opening.':'Setup needs review.');
    }
    if ($errors) {
        echo '<div class="notice notice-warning inline"><p><strong>Registration setup needs attention</strong></p><ul style="list-style:disc;padding-left:20px;">';
        foreach ($errors as $error) printf('<li>%s</li>',esc_html($error));
        echo '</ul></div>';
    }
    printf('<p><label for="cv-embed">Embed on your event page (YOOtheme shortcode element)</label><br><input id="cv-embed" class="large-text" readonly value="%s" onclick="this.select()"></p>',esc_attr('[gravityform id="'.$fid.'" title="false" description="true" ajax="false"]'));
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="convivia_form_status"><input type="hidden" name="event_id" value="'.esc_attr($id).'"><input type="hidden" name="open" value="'.($active?'0':'1').'">';
    wp_nonce_field('convivia_form_status_'.$id);
    if (!$active) echo '<p><label><input type="checkbox" name="reviewed" value="1" required> I have reviewed the generated registration form and tested its payment options, if applicable.</label></p>';
    echo '<button class="button '.($active?'':'button-primary').'" '.(!$active&&($errors||in_array(lifecycle_status($settings),['completed','archived'],true))?'disabled':'').'>'.($active?'Close registration form':'Open registration form').'</button></form><p class="description">This also updates the event status, except for completed or archived events. A public registration page must be created separately.</p></section>';
}
add_action('admin_post_convivia_form_status',function(){
    if (!current_user_can('manage_options')) wp_die('Access denied.','',['response'=>403]);
    $id=absint(door_post('event_id'));check_admin_referer('convivia_form_status_'.$id);
    if (!roster_event($id) || !wizard_support()) admin_action_error('Event or Gravity Forms unavailable.',$id,false,'cv-registration-form');
    $settings=event_settings($id);$fid=(int)$settings['form_id'];$form=\GFAPI::get_form($fid);
    if (empty($settings['generated_form']) || !is_array($form) || !empty($form['is_trash']) || shared_form($id,$fid)) admin_action_error('Generated form unavailable.',$id,false,'cv-registration-form');
    $open=door_post('open')==='1';
    if ($open && (in_array(lifecycle_status($settings),['completed','archived'],true) || door_post('reviewed')!=='1' || !wizard_payment_ready($settings,$form) || (advance_policy($settings) && reservation_deadline($settings)<=time()))) admin_action_error('Review the form and payment setup before opening, including the advance-payment deadline.',$id,false,'cv-registration-form');
    $result=\GFAPI::update_form_property($fid,'is_active',$open);
    $form=\GFAPI::get_form($fid);
    if (is_wp_error($result) || !is_array($form) || (bool)$form['is_active']!==$open) admin_action_error('Form status could not be changed.',$id,false,'cv-registration-form');
    if (!in_array(lifecycle_status(event_settings($id)),['completed','archived'],true)) {
        $status=$open?'registration_open':'registration_closed';
        if (!update_post_meta($id,'_convivia_lifecycle',$status) && get_post_meta($id,'_convivia_lifecycle',true)!==$status) admin_action_error('Form availability changed, but the event status could not be updated. Review the workspace.',$id,false,'cv-registration-form');
    }
    wp_safe_redirect(dashboard_view_url($id,'setup','cv-registration-form'));exit;
});
