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
function sanitize_textarea_field($s){return trim(strip_tags($s));}
function wp_attachment_is_image($id){return $id===123;}
function get_attached_file($id){return $GLOBALS['ticket_test_image']??'';}
function wp_get_upload_dir(){return ['basedir'=>sys_get_temp_dir()];}
function get_post_meta($id,$key,$single){return $GLOBALS['mail_test_meta'][$key]??'';}
function get_the_title($id){return 'Example Dinner';}
function esc_html($s){return htmlspecialchars((string)$s,ENT_QUOTES);}
function esc_attr($s){return esc_html($s);}
function esc_url($s){return esc_html($s);}
function esc_textarea($s){return esc_html($s);}
function admin_url($s){return '/wp-admin/'.$s;}
function wp_nonce_field(...$args){}
function checked($a,$b,$echo=true){return $a===$b?'checked="checked"':'';}
function selected($a,$b,$echo=true){return $a==$b?'selected="selected"':'';}
function add_query_arg($key,$value=null,$url=''){if(is_array($key))return (string)$value.'?'.http_build_query($key);return $url.(strpos($url,'?')===false?'?':'&').http_build_query([$key=>$value]);}
function wp_get_current_user(){return (object)['user_email'=>'admin@example.com'];}
class GFAPI {
    public static array $entries=[];
    public static function get_entries($form,$criteria,$sort,$paging,&$total){
        $total=count(self::$entries);return array_slice(self::$entries,$paging['offset'],$paging['page_size']);
    }
}
require __DIR__.'/../events.php';
require __DIR__.'/../registrations.php';
require __DIR__.'/../communications.php';
require __DIR__.'/../attendees.php';
require __DIR__.'/../welcome.php';
require __DIR__.'/../mail-workflow.php';
require __DIR__.'/../characters.php';
require __DIR__.'/../tickets.php';
require __DIR__.'/../ticket-pdf.php';
require __DIR__.'/../ticket-admin.php';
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
$opted=array_replace($policy,['receipt_enabled_at'=>time()-60,'payment_instructions'=>'Pay at the parish office.']);
$newEntry=array_replace($offline,['date_created'=>gmdate('Y-m-d H:i:s',time()-10)]);
check(Convivia\receipt_kind($newEntry,$opted,null,9)==='receipt_awaiting','new cash registration gets provisional receipt');
check(Convivia\receipt_kind($newEntry,$policy,null,9)===null && Convivia\receipt_kind(array_replace($newEntry,['date_created'=>gmdate('Y-m-d H:i:s',time()-120)]),$opted,null,9)===null,'disabled receipts and older entries never auto-mail');
check(Convivia\receipt_kind(array_replace($newEntry,['date_created'=>'']),$opted,null,9)===null,'missing entry creation date fails closed');
$gateway=array_replace($newEntry,['7'=>'online','payment_status'=>'Paid','payment_amount'=>'10.00','transaction_id'=>'test']);
check(Convivia\receipt_kind($gateway,$opted,null,9)==='receipt_confirmed','full online payment confirmed');
check(Convivia\receipt_kind(array_replace($gateway,['payment_amount'=>'5.00']),$opted,null,9)==='receipt_review','partial or ambiguous online payment never confirmed');
$offlineRecord=['form_id'=>5,'event_id'=>9,'amount_cents'=>1000];
check(Convivia\receipt_kind($newEntry,$opted,$offlineRecord,9)==='receipt_confirmed','recorded offline payment moves to confirmed');
check(Convivia\receipt_kind(array_replace($newEntry,['status'=>'trash']),$opted,null,9)===null,'trashed entry no email');
[$subject,$body]=Convivia\receipt_message('receipt_awaiting',$newEntry,$opted,'Dinner');
check(strpos($body,'Amount due: $10.00')!==false && strpos($body,'not confirmed')!==false && strpos($body,'Pay at the parish office.')!==false,'provisional receipt includes amount, reservation status and instructions');
[$subject,$body]=Convivia\receipt_message('receipt_confirmed',$gateway,$opted,'Dinner');
check(strpos($body,'full payment has been received')!==false,'paid confirmation text');
$receiptRow=array_replace($record,['audience'=>'receipt_awaiting','token'=>Convivia\receipt_token(9,5,1,'receipt_awaiting')]);
check(mail_still_eligible($receiptRow,[$opted,[]],$newEntry),'current provisional receipt eligible');
check(!mail_still_eligible($receiptRow,[$opted,[1=>$offlineRecord]],$newEntry),'payment after queue suppresses obsolete provisional receipt');
check(!mail_still_eligible($receiptRow,[$policy,[]],$newEntry),'disabled automation suppresses pending receipt');
$welcome=array_replace(Convivia\welcome_defaults(),['enabled_at'=>time()-60]);
$groupSettings=array_replace($opted,['mapping'=>$opted['mapping']+['quantity'=>'8'],'attendee_slots'=>[
    ['first'=>'9.3','last'=>'9.6','email'=>'10','dietary'=>'11','couple'=>'12'],
    ['first'=>'13.3','last'=>'13.6','email'=>'14','dietary'=>'15','couple'=>'16'],
]]);
$group=array_replace($gateway,['8'=>'2','payment_amount'=>'20.00','9.3'=>'Victor','9.6'=>'Sterling','10'=>'same@example.org','13.3'=>'Eleanor','13.6'=>'Blackwood','14'=>'same@example.org']);
check(Convivia\welcome_eligible($group,$groupSettings,null,9,$welcome),'full online party eligible');
$people=Convivia\welcome_people($group,$groupSettings,null);
check(count($people)===2 && $people[1]['name']==='Victor' && $people[2]['name']==='Eleanor','two attendees get individual messages even sharing an address');
check(Convivia\welcome_token(9,5,1,1)!==Convivia\welcome_token(9,5,1,2),'separate durable token per slot');
$welcomeRow=['event_id'=>9,'form_id'=>5,'entry_id'=>1,'email_field'=>Convivia\welcome_marker(2,$people[2]),'recipient'=>$people[2]['email'],'token'=>Convivia\welcome_token(9,5,1,2)];
check(Convivia\welcome_row_person($welcomeRow,$group,$groupSettings,null,9,$welcome,null)===$people[2],'queued recipient validated against attendee');
check(Convivia\welcome_row_person($welcomeRow,array_replace($group,['14'=>'new@example.org']),$groupSettings,null,9,$welcome,null)===null,'changed attendee address suppresses queued email');
$unpaidGroup=array_replace($group,['7'=>'cash','payment_status'=>'','payment_amount'=>'','transaction_id'=>'']);
check(!Convivia\welcome_eligible($unpaidGroup,$groupSettings,null,9,$welcome),'unpaid group receives no welcome');
check(Convivia\welcome_eligible($unpaidGroup,$groupSettings,['event_id'=>9,'form_id'=>5,'amount_cents'=>2000,'recorded_at'=>gmdate('Y-m-d H:i:s',time()-10)],9,$welcome),'full recorded cash/check payment enables welcome');
check(!Convivia\welcome_eligible($group,$groupSettings,null,9,Convivia\welcome_defaults()),'disabled welcome sends nothing');
check(!Convivia\welcome_eligible(array_replace($group,['date_created'=>gmdate('Y-m-d H:i:s',time()-120)]),$groupSettings,null,9,$welcome),'older paid registration is not emailed retroactively');
check(!Convivia\welcome_eligible(array_replace($group,['payment_status'=>'Refunded']),$groupSettings,null,9,$welcome),'refund suppresses welcome');
[$subject,$body]=Convivia\welcome_message($people[2],$groupSettings,$welcome,'Masquerade');
check(strpos($subject,'Masquerade')!==false && strpos($body,'Hello Eleanor')!==false,'individual welcome personalized');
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
check(Convivia\mail_tab([])==='automatic','automatic email overview is the landing page');
check(Convivia\mail_tab(['template'=>'payment'])==='compose' && Convivia\mail_tab(['entry_id'=>1])==='compose','existing roster shortcuts still open composer');
check(Convivia\mail_tab(['preview'=>'token'])==='compose','preview lands on composer');
check(Convivia\mail_tab(['mail_notice'=>'queued'])==='history' && Convivia\mail_tab(['mail_page'=>2])==='history','queue and next page lead to history');
check(Convivia\mail_tab(['mail_tab'=>'history'])==='history' && Convivia\mail_tab(['mail_tab'=>['invalid']])==='automatic','validated tab routing');
check(Convivia\mail_state_label('accepted')==='Accepted by mail system','history does not promise inbox delivery');
check(strpos(Convivia\mail_audience_label('attendee_welcome'),'individual attendee')!==false,'history explains recipient type');
$GLOBALS['mail_test_meta']=['_convivia_settings'=>$groupSettings,'_convivia_receipt_enabled_at'=>time()-60,'_convivia_welcome_email'=>$welcome];
ob_start(); Convivia\receipt_panel(9); Convivia\welcome_panel(9); $automatic=ob_get_clean();
check(strpos($automatic,'Registration and payment emails')!==false && strpos($automatic,'Welcome email')!==false,'automatic panels render');
check(strpos($automatic,'Preview the three standard emails')!==false && strpos($automatic,'Payment required: Example Dinner')!==false && strpos($automatic,'Preview saved welcome email')!==false,'actual templates preview without dispatch');
check(strpos($automatic,'Compose email')===false,'automatic panels do not render composer');
check(Convivia\workflow_receipt_enabled($opted,9,'receipt_awaiting')===$opted['receipt_enabled_at'],'legacy opt-in carried forward');
$GLOBALS['mail_test_meta']['_convivia_mail_template_receipt_awaiting']=['enabled_at'=>0,'subject'=>'Pay for {event}','body'=>'Hello {name}, please pay soon.'];
check(Convivia\receipt_kind($newEntry,$opted,null,9)===null,'individual payment-required toggle suppresses its own email');
check(Convivia\receipt_kind($gateway,$opted,null,9)==='receipt_confirmed','disabling one type does not disable another');
[$customSubject,$customBody]=Convivia\workflow_payment_message('receipt_awaiting',$newEntry,$opted,'Dinner',9);
check($customSubject==='Pay for Dinner' && strpos($customBody,'Hello Sam, please pay soon.')!==false && strpos($customBody,'Amount due: $10.00')!==false && strpos($customBody,'not confirmed')!==false,'customized text retains mandatory payment facts');
$GLOBALS['mail_test_meta']['_convivia_mail_template_advance_unpaid']=['days'=>0];
check(!Convivia\advance_reminder_due($policy,time(),9),'workflow reminder off overrides legacy schedule');
check(Convivia\workflow_mail_config(9,'attendee_welcome',$groupSettings)===$welcome,'existing welcome template and opt-in retained');
[$sampleSubject,$sampleBody]=Convivia\workflow_mail_sample('receipt_confirmed',$opted,'Dinner',Convivia\workflow_mail_config(9,'receipt_confirmed',$opted));
check(strpos($sampleBody,'Hello Alex')!==false && strpos($sampleBody,'Registration #123')!==false,'test sample uses fictional person and registration');
$_GET=[];ob_start();Convivia\workflow_mail_screen(9);$workflow=ob_get_clean();
check(strpos($workflow,'Email workflow')!==false && strpos($workflow,'Character assignment')!==false && substr_count($workflow,'Edit email')===5,'workflow lists each automatic email and manual role workflow');
$_GET=['mail_edit'=>'receipt_awaiting'];ob_start();Convivia\workflow_mail_screen(9);$editor=ob_get_clean();
check(strpos($editor,'Preview saved email')!==false && strpos($editor,'Pay for Dinner')===false && strpos($editor,'Pay for Example Dinner')!==false && strpos($editor,'admin@example.com')!==false,'editor displays rendered saved email and self-test destination');
check(strpos($editor,'Amount due: $10.00')!==false,'editor previews mandatory payment facts');
$pdfSettings=array_replace($groupSettings,['start'=>'2027-02-05T18:00','location'=>'Gallagher Hall']);
$pdfPerson=['name'=>'Victor Sterling','quantity'=>1];
$qrCode='cv1.9.5.10.1.0123456789abcdef0123456789abcdef';
$pdf=Convivia\ticket_pdf_bytes($pdfPerson,$pdfSettings,'Murder Behind the Gilded Mask',$qrCode,Convivia\ticket_design_defaults());
check(str_starts_with($pdf,'%PDF-1.4')&&str_contains($pdf,'Victor Sterling')&&str_contains($pdf,'/MediaBox [0 0 540 270]'),'individual PDF ticket includes attendee');
check(preg_match('/startxref\n(\d+)\n%%EOF/',$pdf,$xref)&&substr($pdf,(int)$xref[1],4)==='xref','PDF xref valid');
$sample=Convivia\ticket_pdf_bytes($pdfPerson,$pdfSettings,'Example','',Convivia\ticket_design_defaults());
check(str_contains($sample,'SAMPLE - NOT VALID'),'sample visibly marked invalid');
$tmp=Convivia\ticket_pdf_temp(9,$pdfPerson,$pdfSettings,'');
check(is_file($tmp)&&str_starts_with(file_get_contents($tmp),'%PDF-1.4'),'mail attachment is a real temporary PDF');
Convivia\ticket_pdf_cleanup($tmp);
check(!file_exists($tmp)&&!is_dir(dirname($tmp)),'temporary PDF cleaned after mail');
check(count(Convivia\ticket_qr_matrix($qrCode))===37,'server QR matrix generated');
check(Convivia\ticket_resend_marker(1,['name'=>'Victor','email'=>'v@example.com','quantity'=>1,'party_quantity'=>2])!==Convivia\ticket_resend_marker(2,['name'=>'Victor','email'=>'v@example.com','quantity'=>1,'party_quantity'=>2]),'resend identity scoped by slot');
check(!Convivia\mail_still_eligible(['audience'=>'admission_ticket','entry_id'=>1],[$settings,$ledger],$entry),'retired automatic ticket emails skipped');
if(getenv('CONVIVIA_TEST_PDF')){file_put_contents(getenv('CONVIVIA_TEST_PDF'),$pdf);file_put_contents(getenv('CONVIVIA_TEST_PDF').'.json',json_encode(Convivia\ticket_qr_matrix($qrCode)));}
check(Convivia\mail_tab(['mail_tab'=>'tickets','mail_notice'=>'queued'])==='tickets','resend status remains in ticket delivery');
check(Convivia\mail_tab(['mail_tab'=>'automatic','ticket_manager'=>'1'])==='tickets','legacy ticket links remain usable');
check(str_contains(Convivia\ticket_manager_url(9),'event_view=communications&mail_tab=tickets'),'resend in event communications');
check(str_contains(Convivia\ticket_design_url(9),'event_view=setup&settings_section=tickets'),'design in event settings');
check(str_contains($workflow,'settings_section=tickets') && str_contains($workflow,'mail_tab=tickets'),'workflow links to separated ticket tools');
$portraitDesign=array_replace(Convivia\ticket_design_defaults(),['orientation'=>'portrait','panel'=>'clear']);
$portrait=Convivia\ticket_pdf_bytes($pdfPerson,$pdfSettings,'Murder Behind the Gilded Mask',$qrCode,$portraitDesign);
check(str_contains($portrait,'/MediaBox [0 0 320 540]')&&str_contains($portrait,'Victor Sterling'),'portrait ticket has phone-friendly dimensions and attendee name');
check(str_contains($portrait,'0 0 0 rg')&&str_contains($portrait,'1 1 1 rg 60 10 200 226 re f'),'portrait retains white QR quiet zone');
$alphaImage=['data'=>gzcompress(chr(255).chr(0).chr(0).chr(0).chr(255).chr(0)),'mask'=>gzcompress(chr(0).chr(255)),'filter'=>'FlateDecode','w'=>2,'h'=>1];
$alphaPdf=Convivia\ticket_pdf_bytes($pdfPerson,$pdfSettings,'Example','',$portraitDesign,['logo'=>$alphaImage,'art'=>$alphaImage]);
check(substr_count($alphaPdf,'/SMask ')===2&&substr_count($alphaPdf,'/DeviceGray')===2,'both artwork and logo preserve PDF alpha');
check(preg_match('/startxref\n(\d+)\n%%EOF/',$alphaPdf,$xref)&&substr($alphaPdf,(int)$xref[1],4)==='xref','soft mask PDF xref valid');
if(function_exists('imagecreatetruecolor')){
    $path=tempnam(sys_get_temp_dir(),'cv-alpha-');$GLOBALS['ticket_test_image']=$path;
    $im=imagecreatetruecolor(3,1);imagealphablending($im,false);imagesavealpha($im,true);
    imagesetpixel($im,0,0,imagecolorallocatealpha($im,255,0,0,127));
    imagesetpixel($im,1,0,imagecolorallocatealpha($im,255,0,0,64));
    imagesetpixel($im,2,0,imagecolorallocatealpha($im,255,0,0,0));
    imagepng($im,$path);imagedestroy($im);
    try{$img=Convivia\ticket_pdf_image(123);check($img&&isset($img['mask']),'transparent PNG produces soft mask');
        $a=array_values(unpack('C*',gzuncompress($img['mask'])));check($a[0]===0&&abs($a[1]-126)<=1&&$a[2]===255,'opacity levels preserved');
    }finally{unlink($path);}
}
if(getenv('CONVIVIA_TEST_PDF'))file_put_contents(getenv('CONVIVIA_TEST_PDF').'.portrait.pdf',$portrait);
echo "Communication logic tests passed.\n";
