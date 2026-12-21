<?php
define('ABSPATH',__DIR__);
define('Convivia\\EVENT_TYPE','convivia_event');
function add_action(...$args){}
function add_filter(...$args){}
function register_deactivation_hook(...$args){}
function __($s,$d=''){return $s;}
function is_email($s){return filter_var($s,FILTER_VALIDATE_EMAIL);}
function sanitize_text_field($s){return trim(strip_tags($s));}
function wp_timezone(){return new DateTimeZone('America/New_York');}
require __DIR__.'/../events.php';
require __DIR__.'/../registrations.php';
require __DIR__.'/../communications.php';
require __DIR__.'/../event-day.php';
require __DIR__.'/../door-portal.php';
use function Convivia\door_can_check;
use function Convivia\door_check_state;
use function Convivia\door_summary;
use function Convivia\walkin_mapping;
use function Convivia\walkin_entry;
use function Convivia\csv_safe;
use function Convivia\door_csv_row;
function check($condition,$label) {if(!$condition){fwrite(STDERR,"FAIL: $label\n");exit(1);}}
$settings=['form_id'=>5,'fee'=>'10','mapping'=>['first_name'=>'1.3','last_name'=>'1.6','email'=>'2','quantity'=>'3']];
$form=['fields'=>[(object)['type'=>'name','id'=>1,'inputs'=>[['id'=>'1.3'],['id'=>'1.6']]],(object)['type'=>'email','id'=>2],(object)['type'=>'number','id'=>3]]];
$mapping=walkin_mapping($settings,$form);
check($mapping===$settings['mapping'],'compatible compound walkin field mapping');
$bad=$settings; $bad['mapping']['email']='1.3';
check(walkin_mapping($bad,$form)===null,'reject incompatible or duplicate mapping');
$input=['first'=>'Sam','last'=>'Guest','email'=>'sam@example.com','quantity'=>'2'];
$entry=walkin_entry($input,$settings,$mapping,'USD');
check($entry['1.3']==='Sam' && $entry['1.6']==='Guest' && $entry[3]==='2' && $entry[2]==='sam@example.com' && $entry['status']==='active','walkin entry fields');
check(walkin_entry(array_replace($input,['email'=>'bad']),$settings,$mapping,'USD')===null,'invalid email blocked');
check(walkin_entry(array_replace($input,['quantity'=>'0']),$settings,$mapping,'USD')===null,'invalid quantity blocked');
$noqty=$mapping; unset($noqty['quantity']);
check(walkin_entry($input,$settings,$noqty,'USD')===null,'multi-guest walkin requires mapping');
$entry['id']=10;
$checkin=['id'=>1,'event_id'=>8,'form_id'=>5,'entry_id'=>10,'guests'=>2,'checked_at'=>'2027-02-05 18:00:00'];
check(door_can_check($entry,$settings,null),'new check-in permitted');
$advance=array_replace($settings,['advance_payment'=>true]);
check(!door_can_check($entry,$advance,null,null,8),'advance payment blocks unpaid check-in');
check(door_can_check($entry,$advance,null,['event_id'=>8,'form_id'=>5,'amount_cents'=>2000],8),'full offline receipt permits check-in');
check(!door_can_check(array_replace($entry,['payment_status'=>'Paid','payment_amount'=>'10.00']),$advance,null,null,8),'partial online payment blocks advance check-in');
check(!door_can_check($entry,$settings,$checkin),'duplicate check-in blocked');
check(!door_can_check(array_replace($entry,['status'=>'trash']),$settings,null),'inactive entry blocked');
check(door_check_state($entry,$settings,$checkin,8)==='checked','party checked in');
check(door_check_state(array_replace($entry,[3=>'4']),$settings,$checkin,8)==='changed','changed party size flagged');
check(door_check_state($entry,$settings,$checkin,9)==='conflict','cross-event check-in conflict');
$other=array_replace($entry,['id'=>11,'3'=>'bad','payment_status'=>'Paid']);
$orphan=array_replace($checkin,['id'=>2,'entry_id'=>12,'guests'=>1]);
$totals=door_summary([$entry,$other],$settings,[10=>$checkin,12=>$orphan],[],8);
check($totals['registrations']===2 && $totals['guests']===2 && $totals['unknown']===1 && $totals['checked_guests']===3 && $totals['unmatched']===1,'attendance counts retain unmatched records');
foreach (['=1+1','+2','-1','@SUM(1)','   =1',"\t1","\nhello"] as $formula) check(csv_safe($formula)==="'".$formula,'spreadsheet formula guarded');
check(csv_safe('Sam')==='Sam','ordinary CSV text unchanged');
$row=door_csv_row($entry,$settings,['event_id'=>8,'amount_cents'=>2000],$checkin,8);
check($row[1]==='Sam Guest' && $row[5]==='cash' && $row[9]==='20.00' && $row[10]==='checked' && $row[11]==='2','CSV values');
$now=1700000000;$key='test-only-operation-key';$code='ABCDEF0123456789ABCDEF01';
$config=['generation'=>str_repeat('a',32),'expires'=>$now+3600,'hash'=>Convivia\door_portal_code_hash($code,$key)];
check(Convivia\door_portal_code_valid($code,$config,$now,$key),'valid volunteer access code');
check(!Convivia\door_portal_code_valid(str_repeat('B',24),$config,$now,$key),'wrong code rejected');
check(!Convivia\door_portal_code_valid($code,$config,$now+3600,$key),'expired code rejected');
$session=Convivia\door_portal_session(8,$config,$now,$key);
check(Convivia\door_portal_session_valid($session,8,$config,$now,$key),'valid event session');
check(!Convivia\door_portal_session_valid($session,9,$config,$now,$key),'cross event session rejected');
check(!Convivia\door_portal_session_valid($session,8,[],$now,$key),'revoked session rejected');
check(!Convivia\door_portal_session_valid($session,8,array_replace($config,['generation'=>str_repeat('b',32)]),$now,$key),'rotated code revokes session');
check(!Convivia\door_portal_session_valid($session,8,array_replace($config,['expires'=>$now+100]),$now,$key),'shortened event invalidates session');
check(!Convivia\door_portal_session_valid($session,8,$config,$now+3600,$key),'expired session rejected');
check(!Convivia\door_portal_session_valid($session.'a',8,$config,$now,$key),'tampered session rejected');
check(!Convivia\door_portal_session_valid($session,8,$config,$now,'different-key'),'invalid signature rejected');
$long=array_replace($config,['expires'=>$now+86400]);$longsession=Convivia\door_portal_session(8,$long,$now,$key);
check(!Convivia\door_portal_session_valid($longsession,8,$long,$now+43200,$key),'session limited to twelve hours');
check(Convivia\door_portal_expiry(['end'=>'2027-02-05T22:00'])===(new DateTimeImmutable('2027-02-05T22:00',wp_timezone()))->getTimestamp(),'expiry uses event timezone');
check(Convivia\door_portal_expiry(['end'=>'2027-02-05T22:00','lifecycle'=>'completed'])===0,'completed event closes portal');
check(Convivia\door_portal_expiry(['end'=>'invalid'])===0,'invalid end closes portal');
check(Convivia\door_portal_action_allowed('convivia_individual_arrival','check',8,8),'named arrival allowed');
check(Convivia\door_portal_action_allowed('convivia_door_action','undo',8,8),'party undo allowed');
check(!Convivia\door_portal_action_allowed('convivia_door_action','cash',8,8),'payment mutation blocked');
check(!Convivia\door_portal_action_allowed('convivia_door_export','check',8,8),'other action blocked');
check(!Convivia\door_portal_action_allowed('convivia_door_action','check',9,8),'other event blocked');
$GLOBALS['convivia_door_portal']=['event'=>8,'session'=>$session];
check(Convivia\door_front_csrf('undo')!==Convivia\door_front_csrf('check'),'CSRF token action binding');
check(Convivia\door_front_event_id()===8 && Convivia\door_actor()===0,'volunteer actor scoped to event');
unset($GLOBALS['convivia_door_portal']);
echo "Event day and volunteer access tests passed.\n";
