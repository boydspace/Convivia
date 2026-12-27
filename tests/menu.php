<?php
define('ABSPATH',__DIR__);
$actions=[]; $top=[]; $sub=[]; $icons=[]; $admin=true;
function add_action($hook,$callback,$priority=10,$args=1){global $actions;$actions[$hook][$priority][]=$callback;}
function add_filter(...$args){}
function register_deactivation_hook(...$args){}
function __($s,$domain=''){return $s;}
function current_user_can($cap){global $admin;return $admin || $cap==='convivia_check_in';}
function add_menu_page($title,$label,$cap,$slug,$callback,$icon='',$position=null){
    global $top,$icons;
    if(current_user_can($cap)){$top[$slug]=$label;$icons[$slug]=$icon;}
}
function add_submenu_page($parent,$title,$label,$cap,$slug,$callback='',$position=null){
    global $top,$sub;
    if(!current_user_can($cap))return;
    if(!isset($sub[$parent]) && $slug!==$parent && isset($top[$parent]))$sub[$parent]=[$parent];
    if($position===0){$sub[$parent]=$sub[$parent]??[];array_unshift($sub[$parent],$slug);}
    else $sub[$parent][]=$slug;
}
function run_menu(){global $actions,$top,$sub;$top=[];$sub=[];$hooks=$actions['admin_menu'];ksort($hooks);foreach($hooks as $callbacks)foreach($callbacks as $callback)$callback();}
function check($condition,$label){if(!$condition){fwrite(STDERR,"FAIL: $label\n");exit(1);}}
/* Mimic core's registered-before-plugin post type submenu at default priority 10. */
add_action('admin_menu',function(){add_submenu_page('convivia','Events','Events','manage_options','edit.php?post_type=convivia_event');});
require __DIR__.'/../convivia.php';
run_menu();
check(isset($top['convivia']),'administrator parent exists');
check(str_starts_with($icons['convivia'],'data:image/svg+xml;base64,') && str_contains(base64_decode(explode(',',$icons['convivia'])[1]),'stroke="white"'),'white Convivia menu icon');
$painted=preg_replace('/fill="(.+?)"/','fill="#fff"',base64_decode(explode(',',$icons['convivia'])[1]));
check(str_contains($painted,'<path fill-opacity="0" stroke="white"') && substr_count($painted,'<circle')===3,'WordPress recoloring preserves the open arch and three people');
check($sub['convivia']===['convivia','edit.php?post_type=convivia_event','convivia-registrations','convivia-communications','convivia-event-day','convivia-characters'],'dashboard first, then events, registrations, communications, event day');
$admin=false;run_menu();
check(!isset($top['convivia']) && isset($top['convivia-event-day']) && empty($sub['convivia']),'volunteer gets event day only');
echo "Menu ordering tests passed.\n";
