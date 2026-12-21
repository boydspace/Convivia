<?php
define('ABSPATH',__DIR__);
define('Convivia\EVENT_TYPE','convivia_event');
function add_action(...$args){}
function add_filter(...$args){}
function __($s,$domain=''){return $s;}
function sanitize_text_field($s){return trim(strip_tags($s));}
function sanitize_textarea_field($s){return trim(strip_tags($s));}
function is_email($s){return filter_var($s,FILTER_VALIDATE_EMAIL);}
require __DIR__.'/../events.php';
require __DIR__.'/../registrations.php';
require __DIR__.'/../attendees.php';
require __DIR__.'/../characters.php';
use function Convivia\character_people;
use function Convivia\character_edit;
use function Convivia\character_delete;
use function Convivia\character_assignment_status;
use function Convivia\character_pair_warning;
use function Convivia\character_mail_data;
use function Convivia\character_locked;
function check($condition,$label){if(!$condition){fwrite(STDERR,"FAIL: $label\n");exit(1);}}
function input($name,$attendee='',$partner=''){return ['name'=>$name,'description'=>'Overview','instructions'=>"Private role information\nKeep it secret.",'partner'=>$partner,'attendee'=>$attendee];}
$settings=['form_id'=>4,'mapping'=>['quantity'=>'7']];
$entries=[['id'=>12,'form_id'=>4,'status'=>'active','7'=>'2'],['id'=>13,'form_id'=>4,'status'=>'active','7'=>'1']];
$row1=['first'=>'John','last'=>'Example','email'=>'john@example.com','dietary'=>'','couple'=>'A'];
$row2=['first'=>'Mary','last'=>'Example','email'=>'mary@example.com','dietary'=>'','couple'=>'a'];
$saved=[12=>['revision'=>1,'roster'=>json_encode([$row1,$row2])]];
$people=character_people($entries,$settings,$saved);
check(count($people)===2 && $people['4:12:0']['partner']==='4:12:1','saved attendee slots and registered couple');
check(!isset($people['4:13:0']),'unsaved rosters not assignable');
$roles=character_edit([],'role-a',input('Host','4:12:0'),$people);
check(isset($roles['role-a']) && character_assignment_status($roles['role-a'],$people)==='assigned','assign named individual');
check(character_edit($roles,'role-b',input('Other','4:12:0'),$people)===null,'one role per attendee');
check(character_edit($roles,'role-b',input('host','4:12:1'),$people)===null,'case-insensitive name uniqueness');
$roles=character_edit($roles,'role-b',input('Guest','4:12:1','role-a'),$people);
check($roles['role-a']['partner']==='role-b' && $roles['role-b']['partner']==='role-a','symmetric paired roles');
check(character_pair_warning($roles['role-a'],$roles,$people)==='','couple pairing matches registration');
check(character_edit($roles,'role-c',input('Third','','role-a'),$people)===null,'cannot steal existing partner');
$roles=character_edit($roles,'role-c',input('Third'),$people);
check(character_delete($roles,'role-c')!==null && character_delete($roles,'role-a')===null,'only unused roles deletable');
$mail=character_mail_data($roles['role-a'],$people,'Parish Dinner');
check($mail['recipient']==='john@example.com' && strpos($mail['body'],'Private role information')!==false && strpos($mail['body'],'Mary')===false,'individual private email');
$changed=$saved;$changed[12]['revision']=2;$changed[12]['roster']=json_encode([$row2,$row1]);
$changed_people=character_people($entries,$settings,$changed);
check(character_assignment_status($roles['role-a'],$changed_people)==='review','reordered attendees require review');
check(character_mail_data($roles['role-a'],$changed_people,'Parish Dinner')===null,'stale assignment blocks secret delivery');
$kept=character_edit($roles,'role-a',input('Host','keep','role-b'),$changed_people);
check(character_assignment_status($kept['role-a'],$changed_people)==='review','keeping stale assignment never silently rebinds');
$people_without_email=$people;$people_without_email['4:12:0']['email']='';
check(character_mail_data($roles['role-a'],$people_without_email,'Parish Dinner')===null,'no recipient fallback');
$locked=$roles;$locked['role-a']['delivery']='accepted';
check(character_locked($locked['role-a']) && character_edit($locked,'role-a',input('New Host','4:12:0','role-b'),$people)===null,'accepted email locks character edits');
check(character_mail_data($locked['role-a'],$people,'Parish Dinner')===null,'no duplicate send after accepted');
check(character_edit($locked,'role-b',input('Guest','4:12:1',''),$people)===null,'cannot unlink a locked partner');
$locked['role-a']['delivery']='sending';
check(character_mail_data($locked['role-a'],$people,'Parish Dinner')===null,'reserved sending prevents duplicate attempt');
$locked['role-a']['delivery']='unknown';
check(character_mail_data($locked['role-a'],$people,'Parish Dinner')===null,'uncertain outcome blocks automatic retry');
$no_match=$entries;$no_match[0]['status']='trash';
check(!character_people($no_match,$settings,$saved),'trashed entry not assignable');
echo "Character assignment and delivery safeguards passed.\n";
