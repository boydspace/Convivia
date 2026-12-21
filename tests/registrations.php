<?php
define('ABSPATH', __DIR__);
function add_action(...$args) {}
function add_filter(...$args) {}
function __($s, $domain='') { return $s; }
class GFAPI {
    public static array $entries=[];
    public static bool $fail=false;
    public static function get_entries($form,$criteria,$sorting,$paging,&$total) {
        if (self::$fail) return new stdClass();
        $data=array_values(array_filter(self::$entries,fn($entry)=>$entry['status']==='active' && $entry['form_id']===$form));
        $total=count($data);
        return array_slice($data,$paging['offset'],$paging['page_size']);
    }
}
define('Convivia\\EVENT_TYPE','convivia_event');
require __DIR__.'/../events.php';
require __DIR__.'/../registrations.php';
use function Convivia\money_cents;
use function Convivia\guest_quantity;
use function Convivia\expected_cash;
use function Convivia\entry_payment_state;
use function Convivia\cash_allowed;
use function Convivia\roster_summary;
use function Convivia\roster_mapping_valid;
function check($condition,$label) {
    if (!$condition) { fwrite(STDERR,"FAIL: $label\n"); exit(1); }
}
$entry=['id'=>1,'form_id'=>5,'status'=>'active','currency'=>'USD','payment_status'=>null,'2'=>'3'];
$settings=['form_id'=>5,'fee'=>'10.00','mapping'=>['quantity'=>'2']];
$advance=array_replace($settings,['advance_payment'=>true,'mapping'=>['quantity'=>'2','payment_method'=>'7']]);
$offline=$entry+['7'=>'cash'];
check(Convivia\reservation_state($offline,$advance,null,9)==='awaiting' && Convivia\reservation_unpaid_offline($offline,$advance,null,9),'offline reservation remains provisional');
$paid=array_replace($offline,['payment_status'=>'Paid','payment_amount'=>'30.00']);
check(Convivia\reservation_state($paid,$advance,null,9)==='confirmed','full online payment confirms seats');
check(Convivia\reservation_state(array_replace($paid,['payment_amount'=>'10.00']),$advance,null,9)==='review','partial online payment does not confirm');
$receipt=['event_id'=>9,'form_id'=>5,'amount_cents'=>3000];
check(Convivia\reservation_state($offline,$advance,$receipt,9)==='confirmed' && !Convivia\reservation_unpaid_offline($offline,$advance,$receipt,9),'full cash receipt prevents release');
check(!Convivia\reservation_unpaid_offline(array_replace($offline,['transaction_id'=>'txn']),$advance,null,9),'transaction reference prevents release');
check(money_cents('10.01')===1001 && money_cents('10.1')===1010 && money_cents('0')===0,'exact currency conversion');
check(money_cents('1.001')===null && money_cents('-10')===null && money_cents('1e2')===null,'invalid currency inputs');
check(guest_quantity($entry,[])===1 && guest_quantity($entry,$settings['mapping'])===3,'default and mapped quantity');
check(guest_quantity(array_replace($entry,['2'=>'2.5']),$settings['mapping'])===null,'invalid quantity');
check(expected_cash($entry,$settings)===3000 && cash_allowed($entry,$settings,null),'cash amount and eligibility');
check(!cash_allowed(array_replace($entry,['form_id'=>6]),$settings,null),'wrong form rejected');
check(!cash_allowed(array_replace($entry,['status'=>'spam']),$settings,null),'spam rejected');
check(!cash_allowed(array_replace($entry,['currency'=>'CAD']),$settings,null),'non USD rejected');
check(!cash_allowed(array_replace($entry,['transaction_type'=>2]),$settings,null),'subscription rejected');
check(!cash_allowed($entry,array_replace($settings,['fee'=>'0']),null),'free event cash rejected');
check(!cash_allowed($entry,$settings,['amount_cents'=>3000]),'duplicate cash disallowed');
check(!cash_allowed(array_replace($entry,['transaction_id'=>'abc']),$settings,null),'unclassified transaction requires review');
foreach (['Paid','Pending','Processing','Authorized','Refunded','Active','Approved','Custom'] as $status)
    check(!cash_allowed(array_replace($entry,['payment_status'=>$status]),$settings,null),'block '.$status);
check(entry_payment_state(array_replace($entry,['payment_status'=>'Paid']),null)==='online','online paid');
check(entry_payment_state(array_replace($entry,['payment_status'=>'Paid']),['amount_cents'=>3000])==='conflict','late online settlement conflict');
check(entry_payment_state($entry,['amount_cents'=>3000])==='cash','cash recorded');
check(entry_payment_state(array_replace($entry,['payment_status'=>'Refunded']),null)==='refunded','refunded');
check(roster_mapping_valid($settings,['fields'=>[(object)['id'=>2,'type'=>'number','label'=>'Guests']]]),'valid field mapping');
check(!roster_mapping_valid($settings,['fields'=>[]]),'deleted field blocked');
for ($i=1;$i<=205;$i++) GFAPI::$entries[]=array_replace($entry,['id'=>$i]);
GFAPI::$entries[3]['2']='invalid';
GFAPI::$entries[4]['payment_status']='Paid';
GFAPI::$entries[5]['status']='trash';
$summary=roster_summary(5,$settings['mapping'],[1=>['event_id'=>9,'amount_cents'=>3000],2=>['event_id'=>10,'amount_cents'=>3000]],9);
check($summary['complete'] && $summary['entries']===204 && $summary['guests']===609 && $summary['unknown']===1,'paginated active summary');
check($summary['cash']===1 && $summary['conflict']===1 && $summary['online']===1 && $summary['unpaid']===201,'payment categories');
GFAPI::$fail=true;
check(roster_summary(5,[],[],9)===null,'failed API summary');
echo "Registration and payment tests passed.\n";
