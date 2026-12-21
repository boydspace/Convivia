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
$now=1700000000;$key='test-only-operation-key';$end=$now+3600;
[$pair,$display]=Convivia\door_pair_new($now,$end,$key);
check(preg_match('/^[0-9]{6}$/D',$display['pin'])===1,'six digit PIN including leading zeros');
check(Convivia\door_pair_valid($pair,$display['pin'],$now,$key),'valid PIN');
check(Convivia\door_pair_valid($pair,$display['token'],$now,$key),'valid QR token');
check(!Convivia\door_pair_valid($pair,'wrong',$now,$key),'wrong secret rejected');
check(!Convivia\door_pair_valid($pair,$display['pin'],$now+300,$key),'PIN expires after five minutes');
check(!Convivia\door_pair_valid(array_replace($pair,['attempts'=>5]),$display['token'],$now,$key),'locked pairing rejects both secrets');
check($pair['pin']!==$display['pin'] && $pair['token']!==$display['token'],'stored secrets hashed');
// In-memory model of the atomic database operations used by the portal.
function wp_json_encode($data){return json_encode($data);}
class DoorPairDB {
    public $options='wp_options';public $rows=[];
    function prepare($query,...$args){return [$query,$args];}
    function get_var($q){return $this->rows[$q[1][0]]??null;}
    function query($q){
        [$sql,$args]=$q;
        if (strpos($sql,'INSERT IGNORE')===0) {
            [$name,$new]=$args;if(isset($this->rows[$name]))return 0;$this->rows[$name]=$new;return 1;
        }
        [$new,$name,$old]=$args;if(($this->rows[$name]??null)!==$old)return 0;$this->rows[$name]=$new;return 1;
    }
}
$wpdb=new DoorPairDB();
check(Convivia\door_pair_write(8,null,['pair'=>$pair,'devices'=>[]]),'create event pairing state');
[$raw,$state]=Convivia\door_pair_state(8);
$session=Convivia\door_pair_claim(8,$display['pin'],'iPad',$now,$end,$key);
check(is_string($session),'PIN claims one device');
check(Convivia\door_pair_claim(8,$display['token'],'Other',$now,$end,$key)===null,'QR cannot reuse consumed PIN');
check(!Convivia\door_pair_write(8,$raw,['pair'=>$pair,'devices'=>[]]),'stale write cannot resurrect pairing after claim');
[$raw,$state]=Convivia\door_pair_state(8);
check(Convivia\door_device_valid($session,$state,$now,$end,$key),'paired device authorized');
check(!Convivia\door_device_valid($session,[], $now,$end,$key),'other event has no device authorization');
check(!Convivia\door_device_valid($session,$state,$now,$now,$key),'event expiry blocks device');
check(!Convivia\door_device_valid($session,$state,$now+3600,$end,$key),'expired device rejected');
check(!Convivia\door_device_valid($session.'a',$state,$now,$end,$key),'tampered session rejected');
[$state['pair'],$second]=Convivia\door_pair_new($now,$end,$key);
check(Convivia\door_pair_write(8,$raw,$state),'generate another pairing without revoking first device');
$second_session=Convivia\door_pair_claim(8,$second['token'],'Second tablet',$now,$end,$key);
check(is_string($second_session),'QR token claims second device');
[, $state]=Convivia\door_pair_state(8);
check(Convivia\door_device_valid($session,$state,$now,$end,$key)&&Convivia\door_device_valid($second_session,$state,$now,$end,$key),'both devices authorized');
check(Convivia\door_device_revoke(8,Convivia\door_device_id($session,$key)),'revoke first device');
[$raw,$state]=Convivia\door_pair_state(8);
check(!Convivia\door_device_valid($session,$state,$now,$end,$key)&&Convivia\door_device_valid($second_session,$state,$now,$end,$key),'individual revocation preserves other tablet');
[$state['pair'],$locked]=Convivia\door_pair_new($now,$end,$key);Convivia\door_pair_write(8,$raw,$state);
for($i=0;$i<5;$i++) check(Convivia\door_pair_claim(8,'not valid','Bad',$now,$end,$key)===null,'invalid claim');
check(Convivia\door_pair_claim(8,$locked['pin'],'Valid',$now,$end,$key)===null,'five attempts lock code across all clients');
[$raw,$state]=Convivia\door_pair_state(8);
check(Convivia\door_pair_write(8,$raw,['pair'=>null,'devices'=>[]]),'revoke all');
[, $state]=Convivia\door_pair_state(8);
check(!Convivia\door_device_valid($second_session,$state,$now,$end,$key),'revoke all invalidates remaining device');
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

