<?php
define('ABSPATH',__DIR__);
define('Convivia\EVENT_TYPE','convivia_event');
function add_action(...$args){}
function add_filter(...$args){}
function __($s,$domain=''){return $s;}
function sanitize_text_field($s){return trim(strip_tags($s));}
function sanitize_textarea_field($s){return trim(strip_tags($s));}
function is_email($s){return filter_var($s,FILTER_VALIDATE_EMAIL);}
function esc_url_raw($s,$protocols=[]){return $s;}
function esc_html($s){return htmlspecialchars($s,ENT_QUOTES,'UTF-8');}
function wp_timezone(){return new DateTimeZone('America/New_York');}
require __DIR__.'/../events.php';
require __DIR__.'/../registrations.php';
require __DIR__.'/../attendees.php';
require __DIR__.'/../wizard.php';
use function Convivia\wizard_blueprint;
use function Convivia\wizard_submission_error;
use function Convivia\wizard_input;
use function Convivia\wizard_square_ready;
use function Convivia\party_source;
use function Convivia\event_defaults;
use function Convivia\sanitize_event_settings;
function check($condition,$label){if(!$condition){fwrite(STDERR,"FAIL: $label\n");exit(1);}}
$plan=wizard_blueprint('Masquerade','10.00',4,['cash','check','online']);
$fields=array_column($plan['form']['fields'],null,'id');
$map=$plan['mapping'];$slots=$plan['slots'];
check(!$plan['form']['is_active'] && count($slots)===4,'inactive draft and four attendee slots');
$qty=$fields[$map['quantity']];
check($qty['type']==='quantity' && $fields[$qty['productField']]['basePrice']==='$10.00' && count($qty['choices'])===4,'quantity is linked to the fixed-price product');
check(array_column($fields[$qty['productField']]['inputs'],'id')===array_map(fn($part)=>$qty['productField'].'.'.$part,[1,2,3]),'native single-product sub-inputs explicitly initialized');
check(count(array_unique(array_column($plan['form']['fields'],'id')))===count($fields),'field IDs unique');
$nameId=explode('.',$map['first_name'])[0];
check($map['last_name']===$nameId.'.6' && $map['first_name']===$nameId.'.3' && $fields[$nameId]['type']==='name','contact uses combined Name field');
check(array_column(array_filter($fields[$nameId]['inputs'],fn($i)=>!$i['isHidden']),'id')===[$nameId.'.3',$nameId.'.6'],'only first and last are visible');
check($plan['form']['title']==='Masquerade - Registration','clean title');
check($fields[explode('.',$slots[3]['first'])[0]]['conditionalLogic']['rules']===[['fieldId'=>(int)$map['quantity'],'operator'=>'is','value'=>'4']],'fourth attendee visible only for four guests');
foreach ($slots as $slot) check($fields[$slot['email']]['isRequired']===true,'every attendee email required');
$free=wizard_blueprint('Free dinner','0',2,['online']);
check(!$free['methods'] && !isset($free['mapping']['payment_method']),'free form has no payment fields');
$settings=array_replace(event_defaults(),['fee'=>'10.00','mapping'=>$map,'attendee_slots'=>$slots,'generated_form'=>true,'generated_require_email'=>true,'generated_methods'=>$plan['methods'],'form_id'=>1]);
$pricing=$plan['form'];$pricing['fields']=array_map(fn($field)=>(object)$field,$pricing['fields']);
$productIndex=array_search($qty['productField'],array_column($pricing['fields'],'id'),true);
check(Convivia\wizard_pricing_plan($settings,$pricing)===null,'new pricing requires no repair');
$oldProduct=clone $pricing['fields'][$productIndex];$oldProduct->basePrice='10.00';unset($oldProduct->inputs);$pricing['fields'][$productIndex]=$oldProduct;
$repaired=Convivia\wizard_pricing_plan($settings,$pricing);
check($repaired && $repaired['fields'][$productIndex]->basePrice==='$10.00' && count($repaired['fields'][$productIndex]->inputs)===3,'legacy pricing metadata repaired without changing price');
check(Convivia\wizard_pricing_plan($settings,$repaired)===null && !isset($oldProduct->inputs),'repair idempotent and original untouched');
foreach ($pricing['fields'] as $i=>$field) if ($i!==$productIndex) check($repaired['fields'][$i]===$field,'repair preserves every unrelated field');
check(Convivia\wizard_pricing_plan($settings,array_replace($pricing,['is_active'=>true]))===null,'active form cannot be repaired');
$oldProduct->basePrice='12.00';check(Convivia\wizard_pricing_plan($settings,$pricing)===null,'custom price is never overwritten');
$billing=array_values(array_filter($plan['form']['fields'],fn($f)=>$f['type']==='address'));
check(count($billing)===1 && Convivia\wizard_billing_ready($plan['form'],$map['payment_method']),'one required card-only billing address');
check(array_column($billing[0]['inputs'],'id')===array_map(fn($part)=>$billing[0]['id'].'.'.$part,range(1,6)),'address uses standard six input IDs');
check($billing[0]['id']===(int)$map['payment_method']+1,'billing address follows payment method');
foreach ([$free,wizard_blueprint('Offline','10.00',2,['cash','check'])] as $noCard)
    check(!in_array('address',array_column($noCard['form']['fields'],'type'),true),'no billing address for free or offline-only form');
$existing=$plan['form'];$existing['fields']=array_values(array_filter($existing['fields'],fn($f)=>$f['type']!=='address'));
$existing['fields'][]=['id'=>999,'type'=>'square','label'=>'Card'];
$added=Convivia\wizard_billing_plan($settings,$existing);
check($added && Convivia\wizard_billing_ready($added,$map['payment_method']),'existing Square draft gets billing address');
check(array_values(array_filter($added['fields'],fn($f)=>$f['type']!=='address'))===$existing['fields'],'draft preserves every original field and its order');
check(Convivia\wizard_billing_plan($settings,$added)===null && Convivia\wizard_billing_plan($settings,array_replace($existing,['is_active'=>true]))===null,'no duplicate address or active-form mutation');
$bad=$added;foreach ($bad['fields'] as &$f) if ($f['type']==='address') $f['conditionalLogic']['rules'][0]['value']='cash';unset($f);
check(!Convivia\wizard_billing_ready($bad,$map['payment_method']) && Convivia\wizard_billing_plan($settings,$bad)===null,'misconfigured existing address requires manual review');
$entry=[$map['quantity']=>'2',$map['payment_method']=>'cash'];
foreach ([0,1] as $i){$entry[$slots[$i]['first']]='First';$entry[$slots[$i]['last']]='Last';$entry[$slots[$i]['couple']]='A';$entry[$slots[$i]['email']]="guest$i@example.org";}
$entry[$slots[2]['first']]='Hidden guest';
check(wizard_submission_error($settings,$entry)==='' && count(party_source($entry,$settings)['rows'])===2,'only selected attendee slots imported');
$entry[$slots[1]['email']]='';
check(wizard_submission_error($settings,$entry)!=='','missing attendee email blocked');
check(Convivia\wizard_submission_errors($settings,$entry)===[$slots[1]['email']=>'Attendee 2: enter a valid email address.'],'missing email identifies actual attendee field');
check(wizard_submission_error(array_replace($settings,['generated_require_email'=>false]),$entry)==='','legacy form remains compatible');
$entry[$slots[1]['email']]='not-an-email';
check(isset(Convivia\wizard_submission_errors($settings,$entry)[$slots[1]['email']]),'invalid email points at attendee email');
$entry[$slots[1]['email']]='guest1@example.org';
$entry[$slots[1]['couple']]='My Partner';
$errors=Convivia\wizard_submission_errors($settings,$entry);
check(isset($errors[$slots[1]['couple']]) && strpos($errors[$slots[1]['couple']],'letters, numbers')!==false,'invalid couple code gets specific field message');
$entry[$slots[1]['couple']]='B';
check(wizard_submission_error($settings,$entry)!=='','unmatched couple blocked');
check(count(Convivia\wizard_submission_errors($settings,$entry))===2,'both unmatched couple fields identified');
$entry[$slots[1]['couple']]='A';$entry[$slots[1]['first']]='';
check(wizard_submission_error($settings,$entry)!=='','missing name blocked');
$errors=Convivia\wizard_submission_errors($settings,$entry);
check(isset($errors[$slots[1]['first']]) && strpos($errors[$slots[1]['first']],'Attendee 2')!==false,'missing name points to its attendee');
$entry[$slots[1]['first']]='First';$entry[$map['quantity']]='5';
check(wizard_submission_error($settings,$entry)!=='','quantity above limit blocked');
[$title,$draft,$max,$methods,$errors]=wizard_input(['title'=>'Dinner','start'=>'2027-02-05T18:00','fee'=>'10','capacity'=>'100','max_guests'=>'4','cash'=>'1']);
check(!$errors && $max===4 && $methods===['cash'],'valid wizard settings');
[$a,$b,$c,$d,$errors]=wizard_input(['title'=>'Dinner','start'=>'2027-02-05T18:00','fee'=>'10','max_guests'=>'11']);
check(in_array('max_guests',$errors,true) && in_array('payment',$errors,true),'invalid max and no payment blocked');
[$locked,$errors]=sanitize_event_settings(['fee'=>'25','form_id'=>'0'],$settings,[]);
check($locked['fee']==='10.00' && $locked['form_id']===1 && $locked['attendee_slots']===$slots,'generated form mapping and price protected');
$logic=['actionType'=>'show','logicType'=>'all','rules'=>[['fieldId'=>(int)$map['payment_method'],'operator'=>'is','value'=>'online']]];
$form=['fields'=>[(object)['type'=>'square','conditionalLogic'=>$logic]]];
$feed=['is_active'=>true,'meta'=>['paymentAmount'=>'form_total','feed_condition_conditional_logic'=>true,'feed_condition_conditional_logic_object'=>['conditionalLogic'=>$logic]]];
check(wizard_square_ready([$feed],$form,$map['payment_method']),'specific conditional Square feed accepted');
check(!wizard_square_ready([],$form,$map['payment_method']) && !wizard_square_ready([$feed,$feed],$form,$map['payment_method']),'missing or duplicate Square feeds blocked');
$feed['meta']['feed_condition_conditional_logic']=false;
check(!wizard_square_ready([$feed],$form,$map['payment_method']),'unconditional Square feed blocked');
// Simulate the older generated layout with separate text fields and optional emails.
$legacy=$settings; $legacy['generated_require_email']=false;
$old=$plan['form']; $old['id']=1; $old['title'].=' (utjo7R)';
$oldFields=[]; $lastIDs=[];
foreach ($old['fields'] as $field) {
    if ($field['type']==='name') {
        $base=$field['id']; $lastIDs[$base]=(string)($base+100);
        $field['type']='text'; unset($field['inputs'],$field['nameFormat']);
        $oldFields[]=(object)$field;
        $field['id']=$base+100; $oldFields[]=(object)$field;
    } else {
        if (in_array($field['id'],array_column($slots,'email'))) $field['isRequired']=false;
        $oldFields[]=(object)$field;
    }
}
$old['fields']=$oldFields;
$legacy['mapping']['first_name']=$nameId; $legacy['mapping']['last_name']=$lastIDs[$nameId];
foreach ($legacy['attendee_slots'] as &$slot) {
    $base=explode('.',$slot['first'])[0]; $slot['first']=$base; $slot['last']=$lastIDs[$base];
}
unset($slot);
$upgrade=Convivia\wizard_upgrade_plan($legacy,$old,'Masquerade');
check($upgrade && $upgrade['form']['id']===1 && $upgrade['form']['title']==='Masquerade - Registration','draft upgrade keeps ID and cleans title');
check($upgrade['settings']['mapping']===$map && $upgrade['settings']['attendee_slots']===$slots && $upgrade['settings']['generated_require_email'],'upgraded mappings match new names and email policy');
$upgradedFields=array_column(array_map(fn($f)=>(array)$f,$upgrade['form']['fields']),null,'id');
check($upgradedFields[$slots[0]['email']]['isRequired'] && $upgradedFields[$map['quantity']]===$fields[$map['quantity']],'upgrade requires email and keeps quantity configuration');
check(Convivia\wizard_upgrade_plan($legacy,array_replace($old,['is_active'=>true]),'Masquerade')===null,'active forms cannot be upgraded');
$policyInput=['advance_payment'=>'1','payment_deadline'=>'2027-02-03T17:00','payment_instructions'=>'Pay at parish office.','payment_reminder_days'=>'2'];
$policy=Convivia\wizard_policy_input(array_replace($settings,['start'=>'2027-02-05T18:00']),$policyInput,$plan['methods'],strtotime('2026-12-21'));
check($policy && Convivia\advance_policy($policy) && $policy['payment_reminder_days']===2,'advance policy accepts future deadline and instructions');
$draft=$plan['form'];$draft['fields']=array_map(fn($f)=>(object)$f,$draft['fields']);
$changed=Convivia\wizard_policy_plan($policy,$draft);
$payment=array_values(array_filter($changed['form']['fields'],fn($f)=>(string)$f->id===$map['payment_method']))[0];
check(array_column($payment->choices,'value')===['cash','check','online'] && $payment->choices[0]['text']==='Cash (pay in advance)' && strpos($changed['form']['description'],'Pay at parish office.')!==false,'advance policy changes payment wording, not stable choice values');
check(Convivia\wizard_policy_input($policy,array_replace($policyInput,['payment_deadline'=>'2027-02-06T17:00']),$plan['methods'],strtotime('2026-12-21'))===null,'deadline must precede event');
check(Convivia\wizard_policy_input($policy,array_replace($policyInput,['payment_instructions'=>'']),$plan['methods'],strtotime('2026-12-21'))===null,'offline instructions required');
check(Convivia\wizard_submission_error(array_replace($policy,['payment_deadline'=>'2000-01-01T12:00']),[])==='The advance payment and registration deadline has passed.','expired deadline blocks submission');
// A documented all-status feed request and a read-only verification when the API errors.
define('ARRAY_A','ARRAY_A');
class GFAPI {
    public static $feeds=[];
    public static function get_feeds($ids,$form,$addon,$active) {
        check($ids===null && (($form===16 && $addon===null && $active===null) || ($form===1 && $addon==='gravityformssquare' && $active===true)),'checks appropriate feed scope and status');
        return self::$feeds;
    }
}
// Match the actual PHP class exposed by the official Square add-on, not its JS name.
class GF_Square {}
class GFCommon { public static function get_currency(){return 'USD';} }
$squareDraft=$draft;
$squareDraft['fields'][]=(object)['type'=>'square','id'=>999,'conditionalLogic'=>$logic];
GFAPI::$feeds=[['is_active'=>true,'meta'=>['paymentAmount'=>'form_total','feed_condition_conditional_logic'=>true,'feed_condition_conditional_logic_object'=>['conditionalLogic'=>$logic]]]];
check(Convivia\wizard_payment_ready($settings,$squareDraft),'real GF_Square class permits correctly configured form');
check(Convivia\wizard_payment_errors($settings,$squareDraft)===[],'ready form has no setup errors');
GFAPI::$feeds[0]['meta']['paymentAmount']='wrong';
check(in_array('Set the Square feed Payment Amount to Form Total.',Convivia\wizard_payment_errors($settings,$squareDraft),true),'wrong payment amount gets actionable error');
GFAPI::$feeds[0]['meta']['paymentAmount']='form_total';
check(in_array('Add the Square card field in the Gravity Forms editor.',Convivia\wizard_payment_errors($settings,$draft),true),'missing card field identified');
GFAPI::$feeds=[];
check(!Convivia\wizard_payment_ready($settings,$squareDraft),'missing active feed still blocks opening');
class DraftFeedDB {
    public $prefix='wp_',$last_error='',$rows=[],$fail=false,$suppressed=false,$query='';
    public function suppress_errors($value) {$old=$this->suppressed;$this->suppressed=$value;return $old;}
    public function prepare($sql,$id) {return sprintf($sql,$id);}
    public function get_results($sql,$mode) {$this->query=$sql;$this->last_error=$this->fail?'database error':'';return $this->rows;}
}
$wpdb=new DraftFeedDB();
check(Convivia\wizard_draft_feeds(16)===[],'empty API result permits upgrade');
GFAPI::$feeds=[['id'=>4,'addon_slug'=>'gravityformssquare']];
check(strpos(Convivia\wizard_draft_feed_error(Convivia\wizard_draft_feeds(16)),'gravityformssquare')!==false,'real feed blocks upgrade and identifies add-on');
GFAPI::$feeds=new stdClass();
check(Convivia\wizard_draft_feeds(16)===[] && strpos($wpdb->query,'WHERE form_id=16')!==false && !$wpdb->suppressed,'ambiguous API result verified against exact form without leaving error suppression enabled');
$wpdb->rows=[['id'=>1,'addon_slug'=>'example-addon']];
check(Convivia\wizard_draft_feed_error(Convivia\wizard_draft_feeds(16))!=='' ,'saved feed found in fallback blocks upgrade');
$wpdb->fail=true;$wpdb->rows=[];
check(Convivia\wizard_draft_feeds(16)===null && Convivia\wizard_draft_feed_error(null)!=='','database failure blocks upgrade instead of assuming no feeds');
echo "Wizard configuration and validation tests passed.\n";
