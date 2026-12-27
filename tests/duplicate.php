<?php
require __DIR__.'/dashboard.php';
require __DIR__.'/../welcome.php';
require __DIR__.'/../mail-workflow.php';
require __DIR__.'/../characters.php';
require __DIR__.'/../wizard.php';
const ARRAY_A='ARRAY_A';
function get_option($key){return '1';}
function wp_slash($value){return $value;}
function get_current_user_id(){return 1;}
function is_wp_error($value){return false;}
function metadata_exists($type,$id,$key){return isset($GLOBALS['meta'][$id][$key]);}
function get_post_meta($id,$key,$single){return $GLOBALS['meta'][$id][$key]??'';}
function add_post_meta($id,$key,$value,$unique){
    if ($key===($GLOBALS['fail']??'')) return false;
    $GLOBALS['meta'][$id][$key]=$value;return true;
}
function wp_insert_post($post,$errors){check($post['post_status']==='draft','draft only');return 2;}
function wp_delete_post($id,$force){unset($GLOBALS['meta'][$id]);}
$wpdb=new class {
    public $prefix='wp_',$last_error='',$roles;
    function prepare($sql,...$args){return $args;}
    function get_row($args,$type){return ['revision'=>1,'payload'=>json_encode(['a'=>['name'=>'Host','partner'=>'b','assignment'=>['entry'=>45],'delivery'=>'sent','attempts'=>3]])];}
    function query($args){$this->roles=json_decode($args[1],true);return 1;}
};
class GFAPI {
    static $forms=[];
    static function get_form($id){return self::$forms[$id]??false;}
    static function add_form($form){
        check(!isset($form['id']) && !$form['is_active'] && !$form['scheduleForm'],'new inactive definition only');
        self::$forms[9]=['id'=>9]+$form;return 9;
    }
    static function update_form_property($id,$key,$value){self::$forms[$id][$key]=$value;}
    static function delete_form($id){unset(self::$forms[$id]);}
}
GFAPI::$forms[5]=['id'=>5,'is_active'=>true,'scheduleForm'=>true,'fields'=>[(object)['formId'=>5,'id'=>3]]];
$meta=[1=>['_convivia_settings'=>['form_id'=>5,'mapping'=>['quantity'=>'3'],'generated_form'=>true,'fee'=>'14.00','registration_url'=>'https://example.org/old'],
    '_convivia_email_design'=>['mode'=>'custom','design'=>['banner'=>11]],'_convivia_ticket_design'=>['logo'=>8],
    '_convivia_mail_template_receipt_confirmed'=>['subject'=>'Thanks','enabled_at'=>5],
    '_convivia_welcome_email'=>['body'=>'Welcome'],'_convivia_lifecycle'=>'archived','_convivia_form_review'=>'old',
    '_convivia_door_portal'=>'secret','_convivia_character_event'=>'1']];
$original=serialize([$meta[1],GFAPI::$forms[5]]);
$run=fn()=>Convivia\duplicate_event_draft(1,'Gala','2030-04-01T18:00','2030-04-01T22:00','');
$fail='_convivia_settings';
try {$run();check(false,'must reject partial copy');} catch(RuntimeException $e){}
check(!isset($meta[2]) && !isset(GFAPI::$forms[9]),'rollback removes draft and form');
$fail='';
check($run()===2,'duplicate created');
$new=Convivia\event_settings(2);
check($new['form_id']===9 && $meta[2]['_convivia_generated_form']===9 && $new['mapping']['quantity']==='3' && !$new['registration_url'] && $new['lifecycle']==='planning','independent registration settings');
check(!isset($meta[2]['_convivia_door_portal']) && !isset($meta[2]['_convivia_form_review']),'no device credentials or prior approvals');
foreach (['_convivia_email_design','_convivia_ticket_design','_convivia_welcome_email','_convivia_character_event'] as $key)
    check($meta[2][$key]===$meta[1][$key],'copied '.$key);
check($meta[2]['_convivia_mail_template_receipt_confirmed']['enabled_at']>5,'fresh activation');
check($wpdb->roles['a']['name']==='Host' && !$wpdb->roles['a']['assignment'] && $wpdb->roles['a']['delivery']==='unsent','clean roles');
$meta[2]['_convivia_email_design']['design']['banner']=99;
check($original===serialize([$meta[1],GFAPI::$forms[5]]),'original stays intact');
unset($meta[2],GFAPI::$forms[9]);
$meta[1]['_convivia_settings']['advance_payment']=true;
$meta[1]['_convivia_settings']['generated_methods']=['cash'];
$meta[1]['_convivia_settings']['mapping']['payment_method']='4';
$meta[1]['_convivia_settings']['payment_base_description']='Welcome';
$meta[1]['_convivia_settings']['payment_reminder_days']=3;
GFAPI::$forms[5]['fields'][]=(object)['id'=>4,'type'=>'radio','enableChoiceValue'=>true,'choices'=>[['value'=>'cash']]];
try {$run();check(false,'missing new advance deadline');} catch(RuntimeException $e){}
check(!isset(GFAPI::$forms[9]),'validate before creating a form');
Convivia\duplicate_event_draft(1,'Dinner','2099-05-05T17:00','','2099-05-01T10:00');
check(str_contains(GFAPI::$forms[9]['description'],'May 1, 2099') && Convivia\event_settings(2)['payment_reminder_days']===3,'updated deadline and preserved reminders');
unset($meta[2],GFAPI::$forms[9]);
$meta[1]['_convivia_settings']=['location'=>'Hall'];
$run();
check(!isset(GFAPI::$forms[9]) && Convivia\event_settings(2)['location']==='Hall','unconnected event stays unconnected');
echo "Event duplication tests passed.\n";