<?php
define('ABSPATH',__DIR__);
define('Convivia\\EVENT_TYPE','convivia_event');
function add_action(...$args){}
function add_filter(...$args){}
function __($s,$domain=''){return $s;}
function sanitize_text_field($s){return trim(strip_tags($s));}
function sanitize_textarea_field($s){return trim(strip_tags($s));}
function is_email($s){return filter_var($s,FILTER_VALIDATE_EMAIL);}
require __DIR__.'/../events.php';
require __DIR__.'/../registrations.php';
require __DIR__.'/../attendees.php';
use function Convivia\decode_party_list;
use function Convivia\validate_party;
use function Convivia\party_source;
use function Convivia\party_display;
use function Convivia\group_list_choices;
use function Convivia\offline_reference;
use function Convivia\offline_method;
function check($condition,$label){if(!$condition){fwrite(STDERR,"FAIL: $label\n");exit(1);}}
$index=[['Seq_in_index'=>'3','Column_name'=>'entry_id','Non_unique'=>'0'],['Seq_in_index'=>'1','Column_name'=>'event_id','Non_unique'=>'0'],['Seq_in_index'=>'2','Column_name'=>'form_id','Non_unique'=>'0']];
check(Convivia\party_index_valid($index),'unordered MySQL composite unique index accepted');
$bad=$index;$bad[0]['Non_unique']='1';check(!Convivia\party_index_valid($bad),'nonunique index rejected');
$bad=$index;$bad[0]['Seq_in_index']='1';check(!Convivia\party_index_valid($bad),'duplicate sequence rejected');
$bad=$index;$bad[0]['Column_name']='wrong';check(!Convivia\party_index_valid($bad),'incorrect index field rejected');
check(!Convivia\party_index_valid(null) && !Convivia\party_index_valid(array_slice($index,1)),'missing or partial index rejected');
$form=['fields'=>[(object)['id'=>9,'type'=>'list','enableColumns'=>true,'label'=>'Guests','choices'=>[['text'=>'First name'],['text'=>'Last name'],['text'=>'Email'],['text'=>'Couple code']]],(object)['id'=>10,'type'=>'list','enableColumns'=>true,'choices'=>[['text'=>'First name']]]]];
check(isset(group_list_choices($form)[9]) && !isset(group_list_choices($form)[10]),'only compatible list fields');
$rows=[['First name'=>'John','Last name'=>'Smith','Email'=>'john@example.com','Couple code'=>'A'],['First name'=>'Mary','Last name'=>'Smith','Email'=>'mary@example.com','Couple code'=>'a']];
$serialized=serialize($rows);
$parsed=decode_party_list($serialized);
check(count($parsed)===2 && $parsed[1]['first']==='Mary','import serialized GF list');
$valid=validate_party($parsed,2);
check($valid['partners']===[0=>1,1=>0] && !$valid['invalid_pairs'] && !$valid['missing'],'couple pairs case-insensitive within party');
check(decode_party_list(serialize((object)['bad'=>1]))===null,'objects refused');
check(decode_party_list('not a list')===null,'malformed field refused');
$settings=['form_id'=>5,'mapping'=>['quantity'=>'3','first_name'=>'1.3','email'=>'2'],'attendee_list_field'=>'9'];
$entry=['id'=>7,'form_id'=>5,'status'=>'active','3'=>'2','1.3'=>'Purchaser','2'=>'purchaser@example.com','9'=>$serialized];
$party=party_source($entry,$settings);
check($party['state']==='imported' && count($party['rows'])===2,'group source matches quantity');
check(party_source(array_replace($entry,[3=>'1']),$settings)['state']==='mismatch','too many attendees blocked');
$missing=party_source(array_replace($entry,[3=>'3']),$settings);
check($missing['state']==='incomplete' && count($missing['rows'])===3 && $missing['rows'][2]['first']==='','missing attendee slots');
$manual=party_source($entry,array_replace($settings,['attendee_list_field'=>'']));
check($manual['state']==='manual' && $manual['rows'][0]['first']==='','multi guest purchaser not assumed attendee');
$record=['roster'=>json_encode($parsed),'revision'=>3];
check(party_display($entry,$settings,$record)['state']==='saved','saved roster preferred');
check(party_display(array_replace($entry,[3=>'1']),$settings,$record)['state']==='changed','quantity changes never silently drop names');
$parsed[1]['couple']='B';
check(validate_party($parsed,2)['invalid_pairs']===2,'unmatched couple codes flagged');
$parsed[1]['email']='invalid';
check(validate_party($parsed,2)===null,'invalid attendee email rejected');
check(offline_method([])==='cash' && offline_method(['method'=>'check'])==='check','legacy cash and check classification');
check(offline_reference('check','123-4')==='123-4' && offline_reference('check','123 456')===null && offline_reference('cash','foo')==='' && offline_reference('card','')===null,'check reference and payment method validation');
echo "Attendee and offline payment tests passed.\n";
