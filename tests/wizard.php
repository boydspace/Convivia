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
check($qty['type']==='quantity' && $fields[$qty['productField']]['basePrice']==='10.00' && count($qty['choices'])===4,'quantity is linked to the fixed-price product');
check(count(array_unique(array_column($plan['form']['fields'],'id')))===count($fields),'field IDs unique');
check($fields[$slots[3]['first']]['conditionalLogic']['rules']===[['fieldId'=>(int)$map['quantity'],'operator'=>'is','value'=>'4']],'fourth attendee visible only for four guests');
$free=wizard_blueprint('Free dinner','0',2,['online']);
check(!$free['methods'] && !isset($free['mapping']['payment_method']),'free form has no payment fields');
$settings=array_replace(event_defaults(),['fee'=>'10.00','mapping'=>$map,'attendee_slots'=>$slots,'generated_form'=>true,'generated_methods'=>$plan['methods'],'form_id'=>1]);
$entry=[$map['quantity']=>'2',$map['payment_method']=>'cash'];
foreach ([0,1] as $i){$entry[$slots[$i]['first']]='First';$entry[$slots[$i]['last']]='Last';$entry[$slots[$i]['couple']]='A';}
$entry[$slots[2]['first']]='Hidden guest';
check(wizard_submission_error($settings,$entry)==='' && count(party_source($entry,$settings)['rows'])===2,'only selected attendee slots imported');
$entry[$slots[1]['couple']]='B';
check(wizard_submission_error($settings,$entry)!=='','unmatched couple blocked');
$entry[$slots[1]['couple']]='A';$entry[$slots[1]['first']]='';
check(wizard_submission_error($settings,$entry)!=='','missing name blocked');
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
echo "Wizard configuration and validation tests passed.\n";
