<?php
define('ABSPATH',__DIR__);
define('Convivia\EVENT_TYPE','convivia_event');
function add_action(...$args){}
function add_filter(...$args){}
function register_deactivation_hook(...$args){}
function __($s,$d=''){return $s;}
function is_email($s){return filter_var($s,FILTER_VALIDATE_EMAIL);}
function sanitize_text_field($s){return trim(strip_tags($s));}
function sanitize_textarea_field($s){return trim(strip_tags($s));}
require __DIR__.'/../events.php';
require __DIR__.'/../registrations.php';
require __DIR__.'/../communications.php';
require __DIR__.'/../attendees.php';
require __DIR__.'/../characters.php';
require __DIR__.'/../event-day.php';
require __DIR__.'/../individual-day.php';
require __DIR__.'/../door-portal.php';
require __DIR__.'/../tickets.php';
function wp_timezone(){return new DateTimeZone('America/New_York');}
use function Convivia\individual_change;
use function Convivia\individual_payload;
use function Convivia\individual_roster_state;
use function Convivia\door_check_state;
use function Convivia\door_summary;
use function Convivia\walkin_entry;
use function Convivia\walkin_mapping;
function check($condition,$label){if(!$condition){fwrite(STDERR,"FAIL: $label\n");exit(1);}}
$people=[1=>['name'=>'Guest One','fingerprint'=>str_repeat('a',64),'character'=>'Host'],2=>['name'=>'Guest Two','fingerprint'=>str_repeat('b',64),'character'=>'Partner']];
$now='2027-02-05 23:00:00';
$p=individual_change(null,$people,1,'check',7,$now);
check(count($p['active'])===1 && count($p['history'])===1,'first arrival');
$row=['mode'=>'individual','event_id'=>8,'form_id'=>5,'entry_id'=>10,'expected_guests'=>2,'guests'=>1,'individuals'=>json_encode($p)];
$settings=['form_id'=>5,'mapping'=>['quantity'=>'3']];
$entry=['id'=>10,'form_id'=>5,'status'=>'active','3'=>'2'];
check(door_check_state($entry,$settings,$row,8)==='partial','partial party status');
check(door_summary([$entry],$settings,[10=>$row],[],8)['checked_guests']===1,'only arrived attendee counted');
check(individual_change($row,$people,1,'check',7,$now)===null,'duplicate individual check blocked');
$p=individual_change($row,$people,2,'check',7,$now);$row['individuals']=json_encode($p);$row['guests']=2;
check(door_check_state($entry,$settings,$row,8)==='checked','all arrived');
$changed=$people;$changed[1]['fingerprint']=str_repeat('c',64);
check(individual_roster_state($row,$changed)==='review' && individual_change($row,$changed,2,'undo',7,$now)===null,'changed roster requires review');
check(door_check_state(array_replace($entry,[3=>'3']),$settings,$row,8)==='changed','changed quantity flagged');
check(door_check_state($entry,$settings,$row,9)==='conflict','cross event blocked');
$p=individual_change($row,$people,1,'undo',7,$now);$row['individuals']=json_encode($p);$row['guests']=1;
check(door_check_state($entry,$settings,$row,8)==='partial' && count($p['history'])===3,'undo leaves other arrival and records history');
$p=individual_change($row,$people,2,'undo',7,$now);
check(count($p['active'])===0 && count($p['history'])===4,'last undo retains history');
check(individual_change(['mode'=>'party'],$people,1,'check',7,$now)===null,'legacy party record blocks individual');
check(individual_payload(array_replace($row,['individuals'=>'bad']))===null,'corrupt payload refused');
$generated=['form_id'=>5,'generated_form'=>true,'mapping'=>['first_name'=>'1','last_name'=>'2','quantity'=>'3','email'=>'4'],'attendee_slots'=>[['first'=>'5','last'=>'6','email'=>'7']]];
$form=['fields'=>[(object)['id'=>1,'type'=>'text'],(object)['id'=>2,'type'=>'text'],(object)['id'=>3,'type'=>'select'],(object)['id'=>4,'type'=>'email']]];
$mapping=walkin_mapping($generated,$form);
check($mapping==$generated['mapping'],'free generated form quantity dropdown supported');
$input=['first'=>'Walk','last'=>'In','email'=>'walk@example.test','quantity'=>'1'];
$walk=walkin_entry($input,$generated,$mapping,'USD');
check($walk['5']==='Walk' && $walk['6']==='In' && $walk['7']==='walk@example.test','walk-in attendee mapping');
check(walkin_entry(array_replace($input,['quantity'=>'2']),$generated,$mapping,'USD')===null,'generated walk-in uses one named attendee');
$groupSettings=array_replace($generated,['attendee_slots'=>[['first'=>'5','last'=>'6','email'=>'7'],['first'=>'8','last'=>'9','email'=>'10']]]);
$group=array_replace($entry,['5'=>'Victor','6'=>'Sterling','7'=>'victor@example.test','8'=>'Eleanor','9'=>'Blackwood','10'=>'eleanor@example.test']);
$unsaved=Convivia\individual_directory_people([$group],$groupSettings,[]);
check(count($unsaved[10])===2 && $unsaved[10][1]['name']==='Victor Sterling' && $unsaved[10][2]['name']==='Eleanor Blackwood','submitted group names available before saving');
$party=Convivia\party_source($group,$groupSettings);
$saved=[10=>['revision'=>1,'roster'=>json_encode($party['rows'])]];
$persisted=Convivia\individual_directory_people([$group],$groupSettings,$saved);
check($persisted===$unsaved,'saving an unchanged submitted roster preserves attendance identity');
$edited=Convivia\individual_directory_people([array_replace($group,['8'=>'Other'])],$groupSettings,[]);
check($edited[10][2]['fingerprint']!==$unsaved[10][2]['fingerprint'],'changed submitted attendee changes identity');
check(Convivia\individual_directory_people([array_replace($group,['8'=>''])],$groupSettings,[])===[],'incomplete submitted names are not guessed');
check(!Convivia\individual_party_allowed($groupSettings,[])&&!Convivia\individual_party_allowed($groupSettings,$unsaved[10]),'named events never silently fall back to party check-in');
check(Convivia\individual_party_allowed($settings,[]),'legacy unmapped event retains party mode');
check(Convivia\individual_directory_people([array_replace($group,['8'=>'Changed'])],$groupSettings,$saved)===$persisted,'saved manual roster remains authoritative');
echo "Individual attendance tests passed.\n";

$ts=['form_id'=>5,'fee'=>'10.00','end'=>'2027-02-05T22:00','mapping'=>['quantity'=>'3','email'=>'4','first_name'=>'1','last_name'=>'2'],'attendee_slots'=>[['first'=>'5','last'=>'6','email'=>'7'],['first'=>'8','last'=>'9','email'=>'10']]];
$te=['id'=>10,'form_id'=>5,'status'=>'active','currency'=>'USD','payment_status'=>'paid','payment_amount'=>'20.00','3'=>'2','4'=>'contact@example.com','5'=>'Alex','6'=>'One','7'=>'alex@example.com','8'=>'Sam','9'=>'Two','10'=>'sam@example.com'];
$when=strtotime('2027-02-05 00:00:00 UTC');
check(Convivia\ticket_eligible($te,$ts,null,8,$when),'paid ticket eligible');
check(!Convivia\ticket_eligible(array_replace($te,['payment_amount'=>'10.00']),$ts,null,8,$when),'partial payment denied');
check(!Convivia\ticket_eligible(array_replace($te,['payment_status'=>'refunded']),$ts,null,8,$when),'refunded denied');
check(!Convivia\ticket_eligible($te,$ts,null,8,strtotime('2027-02-07 UTC')),'expired denied');
$tp=Convivia\ticket_people($te,$ts,null);
check(count($tp)===2 && $tp[1]['name']==='Alex One' && $tp[2]['email']==='sam@example.com','individual ticket slots');
$code=Convivia\ticket_code(8,5,10,1,$tp[1],'secret');
check(Convivia\ticket_parse($code)===[8,5,10,1],'ticket payload valid');
check(Convivia\ticket_matches($code,8,5,10,1,$tp[1],'secret'),'ticket signature valid');
check(!Convivia\ticket_matches($code,9,5,10,1,$tp[1],'secret'),'wrong event denied');
check(!Convivia\ticket_matches($code,8,5,10,2,$tp[2],'secret'),'wrong person denied');
check(!Convivia\ticket_matches($code,8,5,10,1,array_replace($tp[1],['email'=>'new@example.com']),'secret'),'changed email invalidates ticket');
check(Convivia\ticket_people(array_replace($te,['9'=>'']),$ts,null)===[],'incomplete names do not issue party ticket');
check(Convivia\door_portal_action_allowed('convivia_ticket_scan','check',8,8),'volunteer scan allowed');
check(!Convivia\door_portal_action_allowed('convivia_ticket_scan','undo',8,8),'scan cannot undo');
check(!Convivia\door_portal_action_allowed('convivia_ticket_scan','check',9,8),'scan cross event blocked');
echo "Ticket eligibility and signing tests passed.\n";