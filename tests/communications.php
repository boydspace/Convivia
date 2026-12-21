<?php
define('ABSPATH',__DIR__);
define('DAY_IN_SECONDS',86400);
define('MINUTE_IN_SECONDS',60);
define('Convivia\\EVENT_TYPE','convivia_event');
function add_action(...$args){}
function add_filter(...$args){}
function register_deactivation_hook(...$args){}
function __($s,$d=''){return $s;}
function wp_timezone(){return new DateTimeZone('America/New_York');}
function is_email($s){return filter_var($s,FILTER_VALIDATE_EMAIL);}
function sanitize_text_field($s){return trim(strip_tags($s));}
class GFAPI {
    public static array $entries=[];
    public static function get_entries($form,$criteria,$sort,$paging,&$total){
        $total=count(self::$entries);return array_slice(self::$entries,$paging['offset'],$paging['page_size']);
    }
}
require __DIR__.'/../events.php';
require __DIR__.'/../registrations.php';
require __DIR__.'/../communications.php';
use function Convivia\mail_collect;
use function Convivia\mail_render;
use function Convivia\mail_due;
use function Convivia\mail_subject_valid;
use function Convivia\mail_still_eligible;
use function Convivia\mail_entries;
function check($condition,$label){if(!$condition){fwrite(STDERR,"FAIL: $label\n");exit(1);}}
$settings=['form_id'=>5,'mapping'=>['email'=>'2','first_name'=>'1.3']];
$entry=['id'=>1,'form_id'=>5,'status'=>'active','payment_status'=>'','2'=>'sam@example.com','1.3'=>'Sam'];
$future=(new DateTimeImmutable('now',wp_timezone()))->modify('+1 hour')->format('Y-m-d\TH:i');
$policy=array_replace($settings,['advance_payment'=>true,'fee'=>'10.00','payment_deadline'=>$future,'payment_reminder_days'=>2,'mapping'=>$settings['mapping']+['payment_method'=>'7']]);
$offline=array_replace($entry,['currency'=>'USD','7'=>'cash']);
check(Convivia\advance_reminder_due($policy,time()),'reminder becomes due inside configured window');
check(!Convivia\advance_reminder_due($policy,time()-5*86400),'reminder not due before window');
check(!Convivia\advance_reminder_due($policy,time()+7200),'reminder stops at deadline');
$record=['entry_id'=>1,'form_id'=>5,'event_id'=>9,'email_field'=>'2','recipient'=>'sam@example.com','audience'=>'advance_unpaid','token'=>Convivia\advance_reminder_token(9,$policy)];
check(Convivia\mail_still_eligible($record,[$policy,[]],$offline),'unpaid offline reminder eligible at send time');
check(!Convivia\mail_still_eligible($record,[$policy,[1=>['form_id'=>5,'event_id'=>9,'amount_cents'=>1000]]],$offline),'payment received after queue suppresses reminder');
check(!Convivia\mail_still_eligible(array_replace($record,['token'=>'old']),[$policy,[]],$offline),'old deadline campaign is not sent');
$paid=array_replace($entry,['id'=>2,'payment_status'=>'Paid','2'=>'paid@example.com']);
$duplicate=array_replace($entry,['id'=>3,'2'=>'SAM@example.com','1.3'=>'Alex']);
$trash=array_replace($entry,['id'=>4,'status'=>'trash','2'=>'trash@example.com']);
$bad=array_replace($entry,['id'=>5,'2'=>'bad']);
$pending=array_replace($entry,['id'=>6,'payment_status'=>'Pending','2'=>'pending@example.com']);
$cash=array_replace($entry,['id'=>7,'2'=>'cash@example.com']);
$other=array_replace($entry,['id'=>8,'form_id'=>6,'2'=>'other@example.com']);
$entries=[$entry,$paid,$duplicate,$trash,$bad,$pending,$cash,$other];
$ledger=[7=>['event_id'=>9]];
[$rows,$invalid,$duplicates]=mail_collect($entries,$settings,$ledger,9,'all',0);
check(count($rows)===4 && $invalid===1 && $duplicates===1 && $rows[0]['name']==='there','active valid dedicated deduplicated recipients');
[$rows]=mail_collect($entries,$settings,$ledger,9,'paid',0);
check(count($rows)===2 && $rows[0]['entry_id']===2 && $rows[1]['entry_id']===7,'online and cash paid filter');
[$rows]=mail_collect($entries,$settings,$ledger,9,'unpaid',0);
check(count($rows)===1 && $rows[0]['entry_id']===1,'no completed payment filter excludes pending');
[$rows]=mail_collect($entries,$settings,$ledger,9,'individual',6);
check(count($rows)===1 && $rows[0]['entry_id']===6,'individual recipient');
[$rows]=mail_collect($entries,$settings,$ledger,9,'review',0);
check(count($rows)===1 && $rows[0]['entry_id']===6,'review recipient');
check(mail_render('Hello {name} at {event}', ['name'=>'{event}','event'=>'Dinner','date'=>'','location'=>'','registration_url'=>''])==='Hello {event} at Dinner','nonrecursive personalization');
check(!mail_subject_valid("Subject\r\nBcc: x@example.com") && mail_subject_valid('Dinner reminder'),'subject injection rejected');
$now=(new DateTimeImmutable('2027-02-01T12:00:00-05:00'))->getTimestamp();
check(mail_due('',$now)===$now && mail_due('2027-02-05T18:00',$now)===(new DateTimeImmutable('2027-02-05T18:00:00-05:00'))->getTimestamp(),'local scheduling and immediate');
check(mail_due('2027-01-01T12:00',$now)===null && mail_due('2027-03-14T02:30',$now)===null,'reject past and DST gap');
$row=['entry_id'=>1,'form_id'=>5,'email_field'=>'2','recipient'=>'sam@example.com','audience'=>'unpaid','event_id'=>9];
check(mail_still_eligible($row,[$settings,$ledger],$entry),'current eligible recipient');
check(!mail_still_eligible($row,[$settings,$ledger],array_replace($entry,['payment_status'=>'Paid'])),'skip newly paid reminder');
check(!mail_still_eligible($row,[$settings,$ledger],array_replace($entry,['2'=>'changed@example.com'])),'skip changed address');
check(!mail_still_eligible($row,null,$entry),'skip unavailable context');
for($i=1;$i<=250;$i++) GFAPI::$entries[]=array_replace($entry,['id'=>$i]);
check(count(mail_entries(5))===250,'complete roster scan');
GFAPI::$entries=array_fill(0,1001,$entry);
check(mail_entries(5)===null,'oversize roster fails closed');
echo "Communication logic tests passed.\n";
