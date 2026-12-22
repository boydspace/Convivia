<?php
define('ABSPATH',__DIR__);
define('Convivia\\EVENT_TYPE','convivia_event');
function add_action(...$args){}
function add_filter(...$args){}
function register_deactivation_hook(...$args){}
function __($s,$domain=''){return $s;}
function wp_timezone(){return new DateTimeZone('America/New_York');}
function wp_unique_id($prefix){return $prefix.'1';}
function esc_html($s){return htmlspecialchars($s,ENT_QUOTES,'UTF-8');}
function esc_html__($s,$domain=''){return esc_html($s);}
function esc_attr($s){return esc_html($s);}
function wp_json_encode($s){return json_encode($s);}
function number_format_i18n($n,$decimals=0){return number_format($n,$decimals,'.',',');}
require __DIR__.'/../events.php';
require __DIR__.'/../registrations.php';
require __DIR__.'/../communications.php';
require __DIR__.'/../dashboard.php';
use function Convivia\event_defaults;
use function Convivia\event_bucket;
use function Convivia\event_sort_key;
use function Convivia\lifecycle_status;
use function Convivia\duplicate_settings;
use function Convivia\event_metrics;
use function Convivia\capacity_info;
function check($condition,$label){if(!$condition){fwrite(STDERR,"FAIL: $label\n");exit(1);}}
$settings=array_replace(event_defaults(),['start'=>'2027-02-05T18:00','end'=>'2027-02-05T21:00','location'=>'Parish hall','capacity'=>'100','fee'=>'10.00','registration_url'=>'https://example.com/register','form_id'=>5,'mapping'=>['quantity'=>'3'],'lifecycle'=>'registration_open']);
check(event_bucket($settings,'2027-02-05T19:00')==='upcoming','ongoing event remains current');
check(event_bucket($settings,'2027-02-05T22:00')==='past','past event');
check(event_bucket(array_replace($settings,['lifecycle'=>'completed']),'2026-12-21T10:00')==='past','completed status overrides date');
check(event_bucket(array_replace($settings,['lifecycle'=>'archived']),'2026-12-21T10:00')==='archived','archive status overrides date');
check(lifecycle_status(['lifecycle'=>'invalid'])==='planning' && event_sort_key(event_defaults())==='9999-12-31T23:59','legacy status and undated sort');
$copy=duplicate_settings($settings);
check($copy['location']==='Parish hall' && $copy['capacity']==='100' && $copy['fee']==='10.00','copy reusable details');
check($copy['lifecycle']==='planning' && !$copy['form_id'] && !$copy['mapping'] && !$copy['registration_url'] && !$copy['start'] && !$copy['end'],'duplicate never copies registration or dates');
$entry=['id'=>1,'form_id'=>5,'status'=>'active','currency'=>'USD','payment_status'=>'Paid','payment_amount'=>'20.00','3'=>'2'];
$cashEntry=array_replace($entry,['id'=>2,'payment_status'=>'','payment_amount'=>null,'3'=>'3']);
$unpaid=array_replace($cashEntry,['id'=>3,'3'=>'1']);
$conflict=array_replace($entry,['id'=>4,'3'=>'1','payment_amount'=>'10']);
$foreign=array_replace($entry,['id'=>5,'currency'=>'CAD','3'=>'1']);
$refunded=array_replace($entry,['id'=>6,'payment_status'=>'Refunded','3'=>'bad']);
$trash=array_replace($entry,['id'=>7,'status'=>'trash']);
$cash=[2=>['entry_id'=>2,'event_id'=>8,'form_id'=>5,'amount_cents'=>3000],4=>['entry_id'=>4,'event_id'=>8,'form_id'=>5,'amount_cents'=>1000],99=>['entry_id'=>99,'event_id'=>8,'form_id'=>4,'amount_cents'=>1000]];
$m=['state'=>'ready']+event_metrics([$entry,$cashEntry,$unpaid,$conflict,$foreign,$refunded,$trash],$settings,$cash,8);
check($m['registrations']===6 && $m['guests']===8 && $m['unknown_qty']===1,'active entries and known guests');
check($m['paid']===3 && $m['unpaid']===1 && $m['review']===2,'payment buckets');
$advance=array_replace($settings,['advance_payment'=>true]);
$seats=event_metrics([$entry,$cashEntry,$unpaid],$advance,$cash,8);
check($seats['confirmed_guests']===5 && $seats['pending_guests']===1 && $seats['paid']===2,'separate confirmed and provisional seats');
check($m['online_cents']===2000 && $m['cash_cents']===3000 && $m['financial_unknown']===4,'exclude conflicting, foreign, refunded and unmatched cash');
check(capacity_info($settings,$m)===null,'invalid quantity suppresses availability');
$m['unknown_qty']=0;
check(capacity_info($settings,$m)['remaining']===92,'capacity math');
$m['guests']=103;
check(capacity_info($settings,$m)['remaining']===-3 && capacity_info($settings,$m)['percent']===100,'overcapacity visible');
check(capacity_info($settings,['state'=>'incomplete'])===null,'unavailable data never looks like zero');
ob_start(); Convivia\admin_error_dialog('Verify <script> & retry.'); $dialog=ob_get_clean();
check(strpos($dialog,'<dialog')!==false && strpos($dialog,'method="dialog"')!==false && strpos($dialog,'showModal()')!==false,'errors use dismissible native dialog');
check(strpos($dialog,'Verify &lt;script&gt; &amp; retry.')!==false && strpos($dialog,'cv-error-fallback')!==false,'message escaped and inline fallback present');
ob_start(); Convivia\dashboard_payment_details(['state'=>'ready','online_cents'=>2000,'cash_cents'=>1500,'check_cents'=>500,'financial_unknown'=>0],false); $payment=ob_get_clean();
check(str_contains($payment,'Total confirmed: USD 40.00') && str_contains($payment,'USD 20.00') && str_contains($payment,'USD 15.00') && str_contains($payment,'USD 5.00'),'payment breakdown displays subtotal in collapsed header and the individual payment methods');
ob_start(); Convivia\dashboard_payment_details(['state'=>'unavailable'],true); $payment=ob_get_clean();
check(str_contains($payment,'Total confirmed: Unavailable') && !str_contains($payment,'USD 0.00'),'unavailable payment data never implies zero total');
echo "Dashboard tests passed.\n";
