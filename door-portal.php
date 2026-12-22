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
/** Event state uses a compare-and-swap on a single non-autoloaded option.
 * This makes pairing consumption, attempt limits and device revocation atomic
 * even when two tablets submit simultaneously. Read directly to avoid stale caches.
 */
function door_pair_state(int $event): array {
    global $wpdb;
    $name='cv_door_devices_'.$event;
    $raw=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",$name));
    $state=is_string($raw)?json_decode($raw,true):null;
    return [$raw,is_array($state)?$state:['pair'=>null,'devices'=>[]]];
}
function door_pair_write(int $event,?string $old,array $state): bool {
    global $wpdb;
    $name='cv_door_devices_'.$event;$new=wp_json_encode($state);
    if (!is_string($new)) return false;
    if ($old===$new) return door_pair_state($event)[0]===$old;
    if ($old===null) return $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'no')",$name,$new))===1;
    return $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s AND BINARY option_value=%s",$new,$name,$old))===1;
}
function door_pair_hash(string $secret,string $key): string {return hash_hmac('sha256',$secret,$key);}
function door_pair_new(int $now,int $end,string $key): array {
    $pin=sprintf('%06d',random_int(0,999999));$token=bin2hex(random_bytes(16));
    $pair=['id'=>bin2hex(random_bytes(12)),'expires'=>min($end,$now+300),'attempts'=>0,'pin'=>door_pair_hash('pin:'.$pin,$key),'token'=>door_pair_hash('qr:'.$token,$key)];
    return [$pair,['id'=>$pair['id'],'pin'=>$pin,'token'=>$token,'expires'=>$pair['expires']]];
}
function door_pair_valid(?array $pair,string $secret,int $now,string $key): bool {
    if (!$pair || (int)($pair['expires']??0)<=$now || (int)($pair['attempts']??5)>=5) return false;
    if (preg_match('/^[0-9]{6}$/D',$secret)) return hash_equals($pair['pin'],door_pair_hash('pin:'.$secret,$key));
    if (preg_match('/^[a-f0-9]{32}$/D',$secret)) return hash_equals($pair['token'],door_pair_hash('qr:'.$secret,$key));
    return false;
}
function door_pair_prune(array $state,int $now,int $end): array {
    $state['devices']=array_filter($state['devices']??[],static function($device) use ($now,$end){return min((int)($device['expires']??0),$end)>$now;});
    if (!empty($state['pair']) && (int)$state['pair']['expires']<=$now) $state['pair']=null;
    return $state;
}
function door_device_id(string $session,string $key): string {return door_pair_hash('device:'.$session,$key);}
function door_device_valid(string $session,array $state,int $now,int $end,string $key): bool {
    if (!preg_match('/^[a-f0-9]{64}$/D',$session)) return false;
    $device=$state['devices'][door_device_id($session,$key)]??null;
    return is_array($device) && min((int)$device['expires'],$end)>$now;
}
function door_pair_claim(int $event,string $secret,string $label,int $now,int $end,string $key): ?string {
    if ($end<=$now) return null;
    for ($i=0;$i<5;$i++) {
        [$raw,$state]=door_pair_state($event);$state=door_pair_prune($state,$now,$end);
        $pair=$state['pair']??null;
        if (!$pair || (int)$pair['attempts']>=5) return null;
        if (!door_pair_valid($pair,$secret,$now,$key)) {
            $state['pair']['attempts']++;
            if (door_pair_write($event,$raw,$state)) return null;
            continue;
        }
        if (count($state['devices'])>=24) return null;
        $session=bin2hex(random_bytes(32));$id=door_device_id($session,$key);
        $state['devices'][$id]=['label'=>$label,'paired'=>$now,'expires'=>min($end,$now+12*3600)];
        $state['pair']=null; // both PIN and QR link are single-use.
        if (door_pair_write($event,$raw,$state)) return $session;
    }
    return null;
}
function door_device_revoke(int $event,string $id): bool {
    for ($i=0;$i<5;$i++) {
        [$raw,$state]=door_pair_state($event);
        if (!isset($state['devices'][$id])) return true;
        unset($state['devices'][$id]);
        if (door_pair_write($event,$raw,$state)) return true;
    }
    return false;
}
function door_portal_cookie_name(int $event): string { return 'convivia_door_'.$event; }
function door_portal_cookie(int $event,string $session,int $expires): bool {
    $path=wp_parse_url(home_url('/'),PHP_URL_PATH)?:'/';
    return setcookie(door_portal_cookie_name($event),$session,['expires'=>$expires,'path'=>$path,'secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
}
function door_portal_display_key(int $event): string { return 'cv_door_code_'.get_current_user_id().'_'.$event; }
function door_portal_action_allowed(string $action,string $operation,int $event,int $scope): bool {
    return $event>0 && $event===$scope && ((in_array($action,['convivia_door_action','convivia_individual_arrival'],true) && in_array($operation,['check','undo'],true)) || ($action==='convivia_ticket_scan' && $operation==='check'));
}

function door_front_admin_panel(int $event): void {
    $end=door_portal_expiry(event_settings($event));$now=time();[, $state]=door_pair_state($event);$state=door_pair_prune($state,$now,$end);
    $code=get_transient(door_portal_display_key($event));$pair=$state['pair']??null;
    $show=$end>$now && $pair && is_array($code) && ($code['id']??'')===$pair['id'] && $pair['attempts']<5;
    echo '<details class="convivia-walkin cv-door-portal-admin"'.($show?' open':'').'><summary>Volunteer tablet access</summary>';
    if ($end<=$now) {echo '<p>Set an event end time in the future to enable volunteer access.</p></details>';return;}
    if (!is_ssl() || wp_parse_url(home_url('/'),PHP_URL_SCHEME)!=='https') {echo '<p>Volunteer access requires HTTPS and a correctly configured secure site URL.</p></details>';return;}
    echo '<p>Pair one tablet at a time. Each QR code and six-digit PIN is valid for five minutes or until used. Existing devices stay paired when you generate a new code.</p>';
    printf('<p><strong>Manual check-in page</strong><br><a href="%s" target="_blank" rel="noopener noreferrer">%s</a></p>',esc_url(door_front_url($event)),esc_html(door_front_url($event)));
    if ($show) {
        $url=door_front_url($event).'#pair='.$code['token'];
        printf('<div class="cv-pair-card"><div id="cv-pair-qr" data-pair-url="%s" aria-label="Scan to pair this device"></div><div><h3>Scan with the tablet camera</h3><p>Or open the manual page and enter this PIN:</p><strong class="cv-pair-pin">%s</strong><p>Expires %s. Single use.</p></div></div>',esc_attr($url),esc_html(substr($code['pin'],0,3).' '.substr($code['pin'],3)),esc_html(wp_date('g:i a T',$pair['expires'])));
    } elseif ($pair && $pair['attempts']<5) echo '<p>A pairing code is pending. Generate a new one if needed.</p>';
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="convivia_door_portal_settings"><input type="hidden" name="event_id" value="'.esc_attr($event).'">';
    wp_nonce_field('convivia_door_portal_'.$event);
    echo '<button name="operation" value="generate" class="button button-primary">Generate pairing code</button> ';
    if ($pair || $state['devices']) echo '<button name="operation" value="revoke" class="button" data-confirm="Revoke all paired devices and pending codes?">Revoke all access</button>';
    echo '</form><h3>Paired devices</h3><p>These browsers have valid sessions, not necessarily an active connection. <a href="'.esc_url(door_url($event)).'">Refresh device list</a>.</p>';
    if (!$state['devices']) echo '<p>No devices paired.</p>';
    foreach ($state['devices'] as $id=>$device) {
        printf('<div class="cv-pair-device"><div><strong>%s</strong><br><small>Paired %s &middot; expires %s</small></div><form method="post" action="%s"><input type="hidden" name="action" value="convivia_door_portal_settings"><input type="hidden" name="event_id" value="%d"><input type="hidden" name="device" value="%s">',esc_html($device['label']),esc_html(wp_date('M j, g:i a',$device['paired'])),esc_html(wp_date('M j, g:i a',min($end,$device['expires']))),esc_url(admin_url('admin-post.php')),$event,esc_attr($id));
        wp_nonce_field('convivia_door_portal_'.$event);
        echo '<button name="operation" value="revoke_device" class="button">Revoke device</button></form></div>';
    }
    echo '</details>';
}
add_action('admin_post_convivia_door_portal_settings',function(){
    if (!current_user_can('manage_options')) wp_die('Access denied.','',['response'=>403]);
    $event=absint(door_post('event_id'));check_admin_referer('convivia_door_portal_'.$event);
    if (!roster_event($event)) door_redirect($event,'error');
    $op=door_post('operation');$end=door_portal_expiry(event_settings($event));$now=time();$ok=false;
    if ($op==='revoke_device') {
        $id=door_post('device');$ok=preg_match('/^[a-f0-9]{64}$/D',$id)&&door_device_revoke($event,$id);
    } elseif ($op==='revoke' || ($op==='generate' && $end>$now && is_ssl() && wp_parse_url(home_url('/'),PHP_URL_SCHEME)==='https')) {
        for ($i=0;$i<5;$i++) {
            [$raw,$state]=door_pair_state($event);$state=door_pair_prune($state,$now,$end);
            if ($op==='revoke') $state=['pair'=>null,'devices'=>[]];
            else {
                if (count($state['devices'])>=24) break;
                [$state['pair'],$display]=door_pair_new($now,$end,wp_salt('auth'));
            }
            if (door_pair_write($event,$raw,$state)) {$ok=true;break;}
        }
        delete_transient(door_portal_display_key($event));
        if ($ok && $op==='generate') set_transient(door_portal_display_key($event),$display,max(1,$display['expires']-$now));
        // Old 0.16 codes are no longer accepted and old sessions cannot pair.
        delete_post_meta($event,'_convivia_door_portal');
    }
    if (!$ok) door_redirect($event,'error');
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
    if ($authorized) {ticket_scan_panel($event);door_workspace($event);}
    else printf('<section class="cv-door-login"><h2 id="cv-pair-heading">Pair this device</h2><p id="cv-pair-instructions">Enter the six-digit PIN shown by the event organizer. No WordPress login is required.</p><form method="post" action="%s" id="cv-pair-form"><input type="hidden" name="action" value="login"><input type="hidden" name="qr_token" id="cv-qr-token"><div id="cv-pin-field"><label for="cv-code">Pairing PIN</label><input required id="cv-code" name="code" type="text" inputmode="numeric" pattern="[0-9]{6}" autocomplete="one-time-code" maxlength="6" placeholder="000000"></div><label for="cv-device-label">Device name (optional)</label><input id="cv-device-label" name="device_label" maxlength="50" placeholder="Registration table iPad"><button class="button button-primary">Pair and open check-in</button></form></section>',esc_url(door_front_url($event)));
    echo '</main><script defer src="'.esc_url(add_query_arg('ver',VERSION,plugins_url('event-day.js',__FILE__))).'"></script>'; if ($authorized) foreach (['ticket-qr-reader.js','ticket-scan.js'] as $asset) echo '<script defer src="'.esc_url(add_query_arg('ver',VERSION,plugins_url($asset,__FILE__))).'"></script>'; echo '</body></html>';
}

add_action('template_redirect',function(){
    if (!isset($_GET['convivia_checkin'])) return;
    door_portal_headers();
    $event=is_scalar($_GET['convivia_checkin'])?absint($_GET['convivia_checkin']):0;
    if (!$event || !is_ssl() || wp_parse_url(home_url('/'),PHP_URL_SCHEME)!=='https') {status_header(403);echo 'Secure event check-in is unavailable.';exit;}
    $end=roster_event($event)?door_portal_expiry(event_settings($event)):0;
    [, $state]=door_pair_state($event);$now=time();$key=wp_salt('auth');
    $cookie=$_COOKIE[door_portal_cookie_name($event)]??'';$session=is_string($cookie)?$cookie:'';
    $authorized=door_device_valid($session,$state,$now,$end,$key);
    $post=($_SERVER['REQUEST_METHOD']??'GET')==='POST';$action=$post?door_post('action'):'';
    if ($post&&$action==='login') {
        if ($authorized) {wp_safe_redirect(door_front_url($event));exit;}
        // Prevent cross-site requests from pairing a browser or exhausting its code.
        $origin=$_SERVER['HTTP_ORIGIN']??'';$home=wp_parse_url(home_url('/'));
        $expected=$home['scheme'].'://'.$home['host'].(isset($home['port'])?':'.$home['port']:'');
        if (($origin!=='' && $origin!==$expected) || ($_SERVER['HTTP_SEC_FETCH_SITE']??'')==='cross-site') {status_header(403);exit;}
        $secret=trim(door_post('qr_token'))?:trim(door_post('code'));
        $label=sanitize_text_field(door_post('device_label'));
        $label=wp_html_excerpt($label,50,'')?:'Volunteer device';
        $session=door_pair_claim($event,$secret,$label,$now,$end,$key);
        if ($session!==null) {
            if (door_portal_cookie($event,$session,min($end,$now+12*3600))) {wp_safe_redirect(door_front_url($event));exit;}
            door_device_revoke($event,door_device_id($session,$key));
        }
        status_header(403);door_portal_document($event,false,'The pairing code is incorrect, expired, already used, or locked. Ask the organizer for a new code.');exit;
    }
    if (!$authorized) {
        if ($post && ($_SERVER['HTTP_X_CONVIVIA_AJAX']??'')==='1') wp_send_json(['ok'=>false,'message'=>'Your access has expired. Reopen the page and enter the code.'],403);
        door_portal_document($event,false,$post?'Access expired. Enter your code again.':'');exit;
    }
    $GLOBALS['convivia_door_portal']=['event'=>$event,'session'=>$session];
    if ($post) {
        if ($action==='logout') {door_verify_nonce('logout');if (!door_device_revoke($event,door_device_id($session,$key))) {status_header(503);echo 'Sign out could not be completed. Please try again.';exit;}door_portal_cookie($event,'',time()-3600);wp_safe_redirect(door_front_url($event));exit;}
        if (!door_portal_action_allowed($action,door_post('operation'),absint(door_post('event_id')),$event)) {status_header(403);echo 'Access denied.';exit;}
        do_action('admin_post_'.$action);exit;
    }
    $notice=is_string($_GET['door_notice']??null)?$_GET['door_notice']:'';
    door_portal_document($event,true,door_notice_text($notice));exit;
},0);

