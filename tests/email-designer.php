<?php
define('ABSPATH', __DIR__);
function add_action(...$args) {}
function get_option($key,$default) { return $GLOBALS['shared']??$default; }
function get_post_meta($event,$key,$single) { return $GLOBALS['local'][$event]??''; }
function get_the_title($id) { return 'Dinner '.$id; }
function wp_specialchars_decode($s,$flags) { return htmlspecialchars_decode($s,$flags); }
function get_bloginfo($key) { return 'Parish'; }
function home_url($path) { return 'https://example.org/'; }
function sanitize_text_field($s) { return $s; }
function sanitize_textarea_field($s) { return $s; }
function esc_html($s) { return htmlspecialchars($s); }
function esc_url($s) { return esc_html($s); }
function absint($value) { return abs((int)$value); }
function wp_mail(...$args) { $GLOBALS['sent'][]=$args;return true; }
function remove_action(...$args) {}
require __DIR__.'/../email-designer.php';
use Convivia\Design as Designer;

function send_sample($id) {
    Designer\send($id,'sample@example.org','Subject','Guest <A>',['Content-Type: text/plain'],['sample.pdf']);
    return end($GLOBALS['sent']);
}
function verify_design($ok) { if (!$ok) throw new Exception('Email designer check failed'); }
verify_design(send_sample(1)[2]==='Guest <A>');
$shared=['enabled'=>true,'title'=>'Shared [event]'];
$local[1]=['mode'=>'custom','design'=>['enabled'=>true,'title'=>'Gala [event]']];
$local[2]=['mode'=>'plain'];
$first=send_sample(1);
verify_design(str_contains($first[2],'Gala Dinner 1') && str_contains($first[2],'Guest &lt;A&gt;'));
verify_design($first[4]===['sample.pdf']);
verify_design(send_sample(2)[2]==='Guest <A>');
verify_design(str_contains(send_sample(3)[2],'Shared Dinner 3'));
$local[1]['mode']='inherit';
verify_design(str_contains(send_sample(1)[2],'Shared Dinner 1'));
verify_design(count($sent)===5);
echo "Event email design tests passed.\n";
