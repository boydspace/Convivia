<?php
define('ABSPATH',__DIR__);
define('Convivia\EVENT_TYPE','convivia_event');
function add_action(...$args){}
function add_filter(...$args){}
function register_deactivation_hook(...$args){}
function __($s,$d=''){return $s;}
function wp_timezone(){return new DateTimeZone('America/New_York');}
function wp_json_encode($value){return json_encode($value);}
function get_edit_post_link($id,$context=''){return 'edit/'.$id;}
function admin_url($path=''){return 'admin/'.$path;}
function add_query_arg($args,$url){return $url.'?'.http_build_query($args);}
require __DIR__.'/../events.php';
require __DIR__.'/../registrations.php';
require __DIR__.'/../communications.php';
require __DIR__.'/../dashboard.php';
require __DIR__.'/../characters.php';
require __DIR__.'/../workspace.php';
use function Convivia\workspace_plan;
use function Convivia\workspace_next;
use function Convivia\workspace_can_close;
use function Convivia\workspace_character_counts;
use function Convivia\workspace_form_hash;
function check($condition,$label){if(!$condition){fwrite(STDERR,"FAIL: $label\n");exit(1);}}
$s=array_replace(Convivia\event_defaults(),['start'=>'2027-02-05T18:00','end'=>'2027-02-05T21:00','location'=>'Parish hall','fee'=>'10.00','form_id'=>5,'registration_url'=>'https://example.com/event','lifecycle'=>'planning']);
$now='2027-01-01T12:00';
$f=['form'=>'inactive','configuration'=>'ready','metrics'=>['state'=>'ready','guests'=>0,'unknown_qty'=>0,'unpaid'=>0,'review'=>0],'mail'=>['pending'=>0],'named'=>0,'attendance'=>['arrived'=>0,'review'=>0],'characters_enabled'=>false,'characters'=>['roles'=>0,'assigned'=>0,'accepted'=>0,'review'=>0,'delivery_review'=>0]];
$p=workspace_plan($s,$f,$now);
check($p['details']['state']==='done' && $p['form']['state']==='done' && $p['open']['state']==='ready','setup readiness');
check($p['characters']['state']==='optional' && $p['assign']['state']==='optional' && $p['email']['state']==='optional','ordinary events skip character steps');
check(workspace_next($p,$s,$f,$now)==='open','next step opens registration');
$f['characters_enabled']=true;$p=workspace_plan($s,$f,$now);
check(workspace_next($p,$s,$f,$now)==='characters','character-based event prepares roles');
$f['characters']['roles']=5;$f['form']='active';$s['lifecycle']='registration_open';
$f['metrics']['guests']=4;$f['named']=2;$f['characters']['assigned']=2;$f['characters']['accepted']=1;
$p=workspace_plan($s,$f,$now);
check($p['attendees']['state']==='action' && $p['assign']['state']==='action' && $p['email']['state']==='action','partial preparation requires action');
$f['named']=4;$f['characters']['assigned']=4;$f['characters']['accepted']=4;$p=workspace_plan($s,$f,$now);
check($p['attendees']['state']==='done' && $p['assign']['state']==='done' && $p['email']['state']==='done','all named assigned and email accepted');
$f['characters']['review']=1;$p=workspace_plan($s,$f,$now);
check($p['assign']['state']==='action','stale assignment cannot count complete');
$past='2027-02-06T12:00';
check(!workspace_can_close($s,$f,$past),'active registration blocks completion');
check(workspace_next(workspace_plan($s,$f,$past),$s,$f,$past)==='open','overdue active form becomes priority');
$f['form']='inactive';$s['lifecycle']='registration_closed';
check(workspace_can_close($s,$f,$past),'after closed event and verified ledgers, explicit review allowed');
check(!workspace_can_close($s,$f,$now),'future event cannot close');
$f['mail']['pending']=1;check(!workspace_can_close($s,$f,$past),'pending mail blocks guided completion');$f['mail']['pending']=0;
$f['attendance']['review']=1;check(!workspace_can_close($s,$f,$past),'attendance discrepancy blocks guided completion');$f['attendance']['review']=0;
$f['metrics']['unknown_qty']=1;check(!workspace_can_close($s,$f,$past),'unknown registered quantity blocks closeout');$f['metrics']['unknown_qty']=0;
$f['metrics']['unpaid']=2;check(workspace_can_close($s,$f,$past),'outstanding payments require explicit review but not silent alteration');
$s['lifecycle']='completed';check(workspace_next(workspace_plan($s,$f,$past),$s,$f,$past)===null,'completed event is not urged to reopen');
$f['form']='active';check(workspace_next(workspace_plan($s,$f,$past),$s,$f,$past)==='open','completed but active form remains a warning');
$people=['a'=>['fingerprint'=>str_repeat('a',64)]];
$roles=[['name'=>'Test','assignment'=>['key'=>'a','fingerprint'=>str_repeat('a',64)],'delivery'=>'accepted','instructions'=>'private'],['name'=>'Other','assignment'=>['key'=>'a','fingerprint'=>str_repeat('b',64)],'delivery'=>'accepted']];
$c=workspace_character_counts($roles,$people);
check($c['assigned']===1 && $c['accepted']===1 && $c['review']===1 && !isset($c['instructions']),'stale email excluded and no private data in summary');
$form=['id'=>5,'is_active'=>true,'fields'=>[['id'=>1,'label'=>'Name']]];
$hash=workspace_form_hash($s,$form);$form['is_active']=false;
check($hash===workspace_form_hash($s,$form),'activation alone does not invalidate manual review');
$form['fields'][0]['label']='Changed';
check($hash!==workspace_form_hash($s,$form),'changed form invalidates manual review');
$s['registration_url']='';
$f['form']='active';
$p=workspace_plan($s,$f,$past);
check(str_ends_with(Convivia\workspace_stage_url(8,'open',$s,$f,$p['open']['action']),'#cv-registration-form'),'overdue active form routes to form controls even without page URL');
check(str_contains(Convivia\workspace_stage_url(8,'open',$s,$f,$p['open']['action']),'event_view=setup'),'registration action routes to dedicated setup view');
check(str_contains(Convivia\workspace_stage_url(8,'close',$s,$f,'Review final totals'),'event_view=closeout'),'final review routes to dedicated closeout view');
check(Convivia\dashboard_view(null)==='overview' && Convivia\dashboard_view(['setup'])==='overview' && Convivia\dashboard_view('unknown')==='overview','unrecognized view falls back to overview');
check(Convivia\dashboard_view('setup')==='setup' && Convivia\dashboard_view('closeout')==='closeout','valid workspace views');
check(Convivia\dashboard_section_view('cv-payment-policy')==='setup' && Convivia\dashboard_section_view('cv-closeout')==='closeout','error dialogs return to relevant workspace view');
foreach(['registrations','attendees','characters','communications','day','setup','closeout'] as $view) {
    check(Convivia\dashboard_view($view)===$view,'valid event tool '.$view);
    check(str_contains(Convivia\dashboard_view_url(8,$view),'event_id=8&event_view='.$view),'event-scoped route '.$view);
}
check(Convivia\dashboard_settings_section('tickets')==='tickets' && Convivia\dashboard_settings_section([])==='general','safe settings section routing');
check(str_contains(Convivia\dashboard_settings_url(8,'tickets'),'event_view=setup&settings_section=tickets'),'ticket design belongs in event settings');
check(Convivia\roster_url(8)===Convivia\dashboard_view_url(8,'registrations'),'registration navigation returns to same event');
check(str_starts_with(Convivia\character_url(8),Convivia\dashboard_view_url(8,'characters')),'character navigation returns to same event');
echo "Guided event workspace tests passed.\n";
