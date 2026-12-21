<?php
namespace Convivia;
defined('ABSPATH') || exit;

// Page caches must not serve a volunteer's private roster to another browser.
if (isset($_GET['convivia_checkin']) && !defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE',true);

function door_front_url(int $event): string { return add_query_arg('convivia_checkin',$event,home_url('/')); }
function door_front_active(): bool { return !empty($GLOBALS['convivia_door_portal']['event']); }
function door_front_event_id(): int { return (int)($GLOBALS['convivia_door_portal']['event']??0); }
function door_front_csrf(string $action): string {
    return hash_hmac('sha256','csrf:'.$action,(string)($GLOBALS['convivia_door_portal']['session']??''));
}
function door_portal_expiry(array $settings): int {
    if (!event_datetime($settings['end']??'') || in_array($settings['lifecycle']??'planning',['completed','archived'],true)) return 0;
    return \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$settings['end'],wp_timezone())->getTimestamp();
}
function door_portal_config(int $event): array {
    $config=get_post_meta($event,'_convivia_door_portal',true);
    return is_array($config)?$config:[];
}
function door_portal_code_hash(string $code,string $key): string { return hash_hmac('sha256',$code,$key); }
function door_portal_code_valid(string $code,array $config,int $now,string $key): bool {
    return preg_match('/^[A-F0-9]{24}$/D',$code) && !empty($config['generation']) && (int)($config['expires']??0)>$now
        && is_string($config['hash']??null) && hash_equals($config['hash'],door_portal_code_hash($code,$key));
}
function door_portal_session(int $event,array $config,int $now,string $key): string {
    $expires=min((int)$config['expires'],$now+12*3600);
    $payload=$event.'.'.$config['generation'].'.'.$expires.'.'.bin2hex(random_bytes(16));
    return $payload.'.'.hash_hmac('sha256',$payload,$key);
}
function door_portal_session_valid(string $session,int $event,array $config,int $now,string $key): bool {
    if (!preg_match('/^([1-9][0-9]*)\.([a-f0-9]{32})\.([0-9]{1,12})\.([a-f0-9]{32})\.([a-f0-9]{64})$/D',$session,$m)) return false;
    if ((int)$m[1]!==$event || empty($config['hash']) || !is_string($config['generation']??null) || !hash_equals($config['generation'],$m[2]) || (int)$m[3]<=$now || (int)$m[3]>(int)($config['expires']??0)) return false;
    return hash_equals(hash_hmac('sha256',implode('.',array_slice($m,1,4)),$key),$m[5]);
}
function door_portal_cookie_name(int $event): string { return 'convivia_door_'.$event; }
function door_portal_cookie(int $event,string $session,int $expires): bool {
    $path=wp_parse_url(home_url('/'),PHP_URL_PATH)?:'/';
    return setcookie(door_portal_cookie_name($event),$session,['expires'=>$expires,'path'=>$path,'secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
}
function door_portal_display_key(int $event): string { return 'cv_door_code_'.get_current_user_id().'_'.$event; }
function door_portal_action_allowed(string $action,string $operation,int $event,int $scope): bool {
    return $event>0 && $event===$scope && in_array($action,['convivia_door_action','convivia_individual_arrival'],true) && in_array($operation,['check','undo'],true);
}

function door_front_admin_panel(int $event): void {
    $settings=event_settings($event);$end=door_portal_expiry($settings);$config=door_portal_config($event);
    $enabled=$end>time() && (int)($config['expires']??0)>time() && !empty($config['hash']);
    $code=get_transient(door_portal_display_key($event));
    $show_code=$enabled && is_array($code) && ($code['generation']??'')===($config['generation']??'') && !empty($code['code']);
    echo '<details class="convivia-walkin cv-door-portal-admin"'.($show_code?' open':'').'><summary>Volunteer tablet access</summary><p>Give volunteers a private check-in page and an event-specific access code. No WordPress login or administrator privileges are granted. The code expires at the event end and can be revoked at any time.</p>';
    if ($end<=time()) {echo '<p>Set an event end time in the future to enable volunteer access.</p></details>';return;}
    if (!is_ssl() || wp_parse_url(home_url('/'),PHP_URL_SCHEME)!=='https') {echo '<p>Volunteer access requires HTTPS and a correctly configured secure site URL.</p></details>';return;}
    if ($enabled) {
        printf('<p><strong>Check-in page</strong><br><a href="%s" target="_blank" rel="noopener noreferrer">%s</a></p><p>Expires: %s</p>',esc_url(door_front_url($event)),esc_html(door_front_url($event)),esc_html(wp_date('M j, Y g:i a T',min($end,(int)$config['expires']))));
        if ($show_code) printf('<p><strong>Access code (copy now)</strong><br><code class="cv-door-code">%s</code><br>Displayed here for up to 10 minutes.</p>',esc_html($code['code']));
        else echo '<p>The existing code is hidden. Generate a new one if you need to share it again; this revokes existing sessions.</p>';
    }
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="convivia_door_portal_settings"><input type="hidden" name="event_id" value="'.esc_attr($event).'">';
    wp_nonce_field('convivia_door_portal_'.$event);
    printf('<button name="operation" value="generate" class="button button-primary">%s</button>',$enabled?'Generate new code (revokes old access)':'Generate access code');
    if ($enabled) echo ' <button name="operation" value="revoke" class="button">Revoke access</button>';
    echo '</form></details>';
}
add_action('admin_post_convivia_door_portal_settings',function(){
    if (!current_user_can('manage_options')) wp_die('Access denied.','',['response'=>403]);
    $event=absint(door_post('event_id'));check_admin_referer('convivia_door_portal_'.$event);
    if (!roster_event($event)) door_redirect($event,'error');
    $op=door_post('operation');
    if ($op==='revoke') {
        delete_post_meta($event,'_convivia_door_portal');delete_transient(door_portal_display_key($event));
        if (door_portal_config($event)) door_redirect($event,'error');
    } elseif ($op==='generate') {
        $end=door_portal_expiry(event_settings($event));
        if ($end<=time()||!is_ssl()||wp_parse_url(home_url('/'),PHP_URL_SCHEME)!=='https') door_redirect($event,'error');
        $code=strtoupper(bin2hex(random_bytes(12)));$generation=bin2hex(random_bytes(16));
        $config=['hash'=>door_portal_code_hash($code,wp_salt('auth')),'generation'=>$generation,'expires'=>$end];
        if (!update_post_meta($event,'_convivia_door_portal',$config)) door_redirect($event,'error');
        if (!set_transient(door_portal_display_key($event),['code'=>$code,'generation'=>$generation],600)) {delete_post_meta($event,'_convivia_door_portal');door_redirect($event,'error');}
    } else door_redirect($event,'error');
    wp_safe_redirect(door_url($event));exit;
});

function door_portal_headers(): void {
    nocache_headers();header('Cache-Control: private, no-store, max-age=0, must-revalidate');header('X-Robots-Tag: noindex, nofollow');header('Referrer-Policy: no-referrer');header('X-Frame-Options: DENY');header('X-Content-Type-Options: nosniff');
}
function door_portal_document(int $event,bool $authorized,string $message=''): void {
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Event check-in</title><link rel="stylesheet" href="'.esc_url(add_query_arg('ver',VERSION,plugins_url('event-day.css',__FILE__))).'"></head><body class="cv-door-front"><main class="convivia-door"><header class="cv-door-front-header"><div><h1>Event check-in</h1>';
    if ($authorized) echo '<p>'.esc_html(get_the_title($event)).'</p>';
    echo '</div>';
    if ($authorized) printf('<form method="post" action="%s"><input type="hidden" name="action" value="logout"><input type="hidden" name="cv_door_csrf" value="%s"><button class="button">Sign out</button></form>',esc_url(door_front_url($event)),esc_attr(door_front_csrf('logout')));
    echo '</header>';
    if ($message!=='') printf('<p class="cv-door-message" role="status">%s</p>',esc_html($message));
    if ($authorized) door_workspace($event);
    else printf('<section class="cv-door-login"><h2>Enter your access code</h2><p>Ask the event organizer for the code. No WordPress account is required.</p><form method="post" action="%s"><input type="hidden" name="action" value="login"><label for="cv-code">Access code</label><input required id="cv-code" name="code" type="password" autocomplete="off" autocapitalize="characters" maxlength="32"><button class="button button-primary">Open check-in</button></form></section>',esc_url(door_front_url($event)));
    echo '</main><script defer src="'.esc_url(add_query_arg('ver',VERSION,plugins_url('event-day.js',__FILE__))).'"></script></body></html>';
}

add_action('template_redirect',function(){
    if (!isset($_GET['convivia_checkin'])) return;
    door_portal_headers();
    $event=is_scalar($_GET['convivia_checkin'])?absint($_GET['convivia_checkin']):0;
    if (!$event || !is_ssl() || wp_parse_url(home_url('/'),PHP_URL_SCHEME)!=='https') {status_header(403);echo 'Secure event check-in is unavailable.';exit;}
    $config=door_portal_config($event);$end=roster_event($event)?door_portal_expiry(event_settings($event)):0;
    // Shortening the event or closing it invalidates existing sessions immediately.
    $config['expires']=min($end,(int)($config['expires']??0));$now=time();$key=wp_salt('auth');
    $cookie=$_COOKIE[door_portal_cookie_name($event)]??'';$session=is_string($cookie)?$cookie:'';
    $authorized=door_portal_session_valid($session,$event,$config,$now,$key);
    $post=($_SERVER['REQUEST_METHOD']??'GET')==='POST';$action=$post?door_post('action'):'';
    if ($post&&$action==='login') {
        $limit='cv_door_limit_'.substr(hash_hmac('sha256',$event.':'.($_SERVER['REMOTE_ADDR']??''),$key),0,32);
        $attempts=(int)get_transient($limit);
        $code=strtoupper(trim(door_post('code')));
        if ($attempts<8 && door_portal_code_valid($code,$config,$now,$key)) {
            $session=door_portal_session($event,$config,$now,$key);
            if (door_portal_cookie($event,$session,min((int)$config['expires'],$now+12*3600))) {
                delete_transient($limit);wp_safe_redirect(door_front_url($event));exit;
            }
        } elseif ($attempts<8) set_transient($limit,$attempts+1,600);
        status_header(403);door_portal_document($event,false,'Access code is incorrect, expired, or temporarily unavailable.');exit;
    }
    if (!$authorized) {
        if ($post && ($_SERVER['HTTP_X_CONVIVIA_AJAX']??'')==='1') wp_send_json(['ok'=>false,'message'=>'Your access has expired. Reopen the page and enter the code.'],403);
        door_portal_document($event,false,$post?'Access expired. Enter your code again.':'');exit;
    }
    $GLOBALS['convivia_door_portal']=['event'=>$event,'session'=>$session];
    if ($post) {
        if ($action==='logout') {door_verify_nonce('logout');door_portal_cookie($event,'',time()-3600);wp_safe_redirect(door_front_url($event));exit;}
        if (!door_portal_action_allowed($action,door_post('operation'),absint(door_post('event_id')),$event)) {status_header(403);echo 'Access denied.';exit;}
        do_action('admin_post_'.$action);exit;
    }
    $notice=is_string($_GET['door_notice']??null)?$_GET['door_notice']:'';
    door_portal_document($event,true,door_notice_text($notice));exit;
},0);
