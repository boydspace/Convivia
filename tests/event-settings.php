<?php
define('ABSPATH', __DIR__);
function add_action(...$args) {}
function add_filter(...$args) {}
function __($text, $domain = '') { return $text; }
function wp_timezone() { return new DateTimeZone('America/New_York'); }
function sanitize_text_field($text) { return trim(strip_tags($text)); }
function esc_url_raw($url, $protocols = []) { return $url; }
define('Convivia\\EVENT_TYPE', 'convivia_event');
require __DIR__ . '/../events.php';
use function Convivia\event_defaults;
use function Convivia\event_datetime;
use function Convivia\gf_field_choices;
use function Convivia\sanitize_event_settings;

function check($condition, $label) {
    if (!$condition) { fwrite(STDERR, "FAIL: $label\n"); exit(1); }
}
$form = ['id'=>1, 'fields'=>[
    (object)['id'=>1, 'type'=>'name', 'label'=>'Name', 'inputs'=>[
        ['id'=>'1.3','label'=>'First'], ['id'=>'1.6','label'=>'Last'],
        ['id'=>'1.8','label'=>'Hidden','isHidden'=>true],
    ]],
    (object)['id'=>2,'type'=>'email','label'=>'Email'],
    (object)['id'=>3,'type'=>'creditcard','label'=>'Card'],
    (object)['id'=>4,'type'=>'number','label'=>'Guest count'],
]];
$forms = [1=>$form, 2=>['id'=>2,'fields'=>[]]];
$choices = gf_field_choices($form);
check(isset($choices['1.3'], $choices['1.6'], $choices[2], $choices[4]), 'scalar and compound entry inputs');
check(!isset($choices['1.8'], $choices[3]), 'hidden and card fields excluded');
check(event_datetime('2027-02-05T18:00'), 'valid local date');
check(!event_datetime('2027-02-30T18:00'), 'impossible date');
check(!event_datetime('2027-03-14T02:30'), 'DST gap');
$input = ['start'=>'2027-02-05T18:00','end'=>'2027-02-05T21:00','location'=>'Parish hall',
    'capacity'=>'100','fee'=>'10.00','registration_url'=>'https://example.com/register','form_id'=>'1'];
[$event,$errors] = sanitize_event_settings($input,event_defaults(),$forms);
check(!$errors && $event['form_id'] === 1 && $event['fee'] === '10.00' && $event['capacity'] === '100', 'save operational settings');
$input['mapping'] = ['first_name'=>'1.3','last_name'=>'1.6','email'=>'2','quantity'=>'4'];
[$event,$errors] = sanitize_event_settings($input,$event,$forms);
check(!$errors && $event['mapping'] === $input['mapping'], 'save mapping without losing decimal field IDs');
$bad = array_replace($input,['capacity'=>'-10','fee'=>'NaN','end'=>'2027-02-05T17:00','registration_url'=>'javascript:alert(1)','mapping'=>['email'=>'3']]);
[$result,$errors] = sanitize_event_settings($bad,$event,$forms);
check(count($errors) === 5 && $result === $event, 'reject invalid settings and retain prior values');
[$result,$errors] = sanitize_event_settings(array_replace($input,['form_id'=>'2']),$event,$forms);
check(!$errors && $result['form_id']===2 && $result['mapping']===[], 'clear mapping when switching forms');
[$result,$errors] = sanitize_event_settings(array_replace($input,['form_id'=>'0']),$event,null);
check(!$errors && $result['form_id']===1 && $result['mapping']===$event['mapping'], 'preserve mapping without Gravity Forms');
[$result,$errors] = sanitize_event_settings(array_replace($input,['form_id'=>'0']),$event,$forms);
check(!$errors && $result['form_id']===0 && $result['mapping']===[], 'unlink form');
echo "Event settings tests passed.\n";
