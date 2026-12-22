<?php
namespace Convivia;
defined('ABSPATH') || exit;

const CASH_SCHEMA = '2';
const ROSTER_PAGE_SIZE = 50;

function cash_table(): string {
    global $wpdb;
    return $wpdb->prefix . 'convivia_cash';
}

function ensure_cash_table(): bool {
    if (get_option('convivia_cash_schema') === CASH_SCHEMA) return true;
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $table = cash_table();
    $charset = $wpdb->get_charset_collate();
    dbDelta("CREATE TABLE $table (
        id bigint unsigned NOT NULL AUTO_INCREMENT,
        event_id bigint unsigned NOT NULL,
        form_id bigint unsigned NOT NULL,
        entry_id bigint unsigned NOT NULL,
        active_entry bigint unsigned DEFAULT NULL,
        amount_cents bigint unsigned NOT NULL,
        method varchar(10) NOT NULL DEFAULT 'cash',
        reference varchar(30) NOT NULL DEFAULT '',
        recorded_by bigint unsigned NOT NULL,
        recorded_at datetime NOT NULL,
        reversed_by bigint unsigned DEFAULT NULL,
        reversed_at datetime DEFAULT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY active_entry (active_entry),
        KEY event_id (event_id)
    ) $charset;");
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) return false;
    $index = $wpdb->get_row("SHOW INDEX FROM $table WHERE Key_name='active_entry'", ARRAY_A);
    if (!is_array($index) || (int) ($index['Non_unique'] ?? 1) !== 0 || ($index['Column_name'] ?? '') !== 'active_entry') return false;
    foreach (['method','reference'] as $column) {
        $found=$wpdb->get_row($wpdb->prepare("SHOW COLUMNS FROM $table LIKE %s",$column),ARRAY_A);
        if (!is_array($found) || ($found['Field']??'')!==$column) return false;
    }
    update_option('convivia_cash_schema', CASH_SCHEMA, false);
    return true;
}

/** The historic cash ledger now stores both offline payment methods. */
function offline_method(array $record): string {
    return ($record['method']??'cash')==='check'?'check':'cash';
}
function offline_method_label(array $record): string {
    return offline_method($record)==='check'?__('Check','convivia'):__('Cash','convivia');
}
function offline_reference(string $method,string $reference): ?string {
    $reference=trim($reference);
    if (!in_array($method,['cash','check'],true)) return null;
    if ($method==='cash') return '';
    return preg_match('/^[A-Za-z0-9-]{0,30}$/D',$reference)?$reference:null;
}
function offline_insert(int $event_id,int $form_id,int $entry_id,int $amount,string $method,string $reference): bool {
    if (offline_reference($method,$reference)===null) return false;
    return reservation_lock($entry_id,static function() use ($event_id,$form_id,$entry_id,$amount,$method,$reference){
        global $wpdb; $table=cash_table();
        $latest=class_exists('\\GFAPI')?\GFAPI::get_entry($entry_id):null;
        $settings=event_settings($event_id);
        if (!is_array($latest) || !cash_allowed($latest,$settings,null) || expected_cash($latest,$settings)!==$amount) return false;
        return $wpdb->query($wpdb->prepare("INSERT IGNORE INTO $table (event_id,form_id,entry_id,active_entry,amount_cents,method,reference,recorded_by,recorded_at) VALUES (%d,%d,%d,%d,%d,%s,%s,%d,%s)",
            $event_id,$form_id,$entry_id,$entry_id,$amount,$method,offline_reference($method,$reference),get_current_user_id(),current_time('mysql',true)))===1;
    });
}

/** Serialize Convivia's offline receipt and release actions for the same entry. */
function reservation_lock(int $entry,callable $action): bool {
    global $wpdb;
    $name='cv_reservation_'.substr(hash('sha256',$wpdb->prefix.':'.$entry),0,40);
    if ((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 3)',$name))!=='1') return false;
    try {return (bool)$action();}
    finally {$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$name));}
}

function money_cents($value): ?int {
    if (!is_string($value) && !is_int($value) && !is_float($value)) return null;
    $value = (string) $value;
    if (!preg_match('/^(\d{1,9})(?:\.(\d{1,2}))?$/D', $value, $matches)) return null;
    return (int) $matches[1] * 100 + (int) str_pad($matches[2] ?? '', 2, '0');
}

function money_label(int $cents, string $currency = 'USD'): string {
    return $currency . ' ' . number_format_i18n($cents / 100, 2);
}

function mapped_value(array $entry, array $mapping, string $key): string {
    $field = $mapping[$key] ?? '';
    $value = $entry[$field] ?? '';
    return $field !== '' && (is_string($value) || is_numeric($value)) ? trim((string) $value) : '';
}

function guest_quantity(array $entry, array $mapping): ?int {
    if (empty($mapping['quantity'])) return 1;
    $value = mapped_value($entry, $mapping, 'quantity');
    if (!preg_match('/^[1-9]\d{0,6}$/D', $value)) return null;
    return (int) $value;
}

function expected_cash(array $entry, array $settings): ?int {
    if (strtoupper((string) ($entry['currency'] ?? '')) !== 'USD') return null;
    $fee = money_cents($settings['fee'] ?? '');
    $qty = guest_quantity($entry, $settings['mapping']);
    if (!$fee || !$qty || $qty > intdiv(99999999999, $fee)) return null;
    return $fee * $qty;
}

function entry_payment_state(array $entry, ?array $cash): string {
    $status = strtolower(trim((string) ($entry['payment_status'] ?? '')));
    $safe = in_array($status, ['', 'failed', 'canceled', 'cancelled', 'voided'], true);
    if ($status === '' && !empty($entry['transaction_id'])) $safe = false;
    if ($cash) return $safe ? 'cash' : 'conflict';
    if ($status === 'paid' && (int) ($entry['transaction_type'] ?? 1) !== 2) return 'online';
    if ($safe) return 'unpaid';
    if ($status === 'refunded') return 'refunded';
    return 'review';
}

function advance_policy(array $settings): bool {
    return !empty($settings['advance_payment']) && money_cents($settings['fee']??'')>0;
}

function reservation_deadline(array $settings): ?int {
    $value=$settings['payment_deadline']??'';
    if (!event_datetime($value)) return null;
    return \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$value,wp_timezone())->getTimestamp();
}

/** Full expected USD payment, not merely a gateway's Paid label. */
function reservation_state(array $entry,array $settings,?array $record,int $event): string {
    if (($entry['status']??'')!=='active') return 'cancelled';
    if ((int)($entry['form_id']??0)!==(int)$settings['form_id']) return 'review';
    $expected=expected_cash($entry,$settings);
    if ($expected===null || ($record && ((int)($record['event_id']??0)!==$event || (int)($record['form_id']??0)!==(int)$settings['form_id']))) return 'review';
    $state=entry_payment_state($entry,$record);
    if ($state==='cash') return (int)$record['amount_cents']===$expected?'confirmed':'review';
    if ($state==='online') return money_cents($entry['payment_amount']??null)===$expected?'confirmed':'review';
    return $state==='unpaid'?'awaiting':'review';
}

function reservation_label(string $state): string {
    return ['confirmed'=>'Confirmed','awaiting'=>'Awaiting payment','review'=>'Payment requires review','cancelled'=>'Cancelled'][$state]??'Payment requires review';
}

/** Only plainly unpaid offline reservations may be released or reminded automatically. */
function reservation_unpaid_offline(array $entry,array $settings,?array $record,int $event): bool {
    return advance_policy($settings) && !$record && reservation_state($entry,$settings,null,$event)==='awaiting'
        && in_array(mapped_value($entry,$settings['mapping'],'payment_method'),['cash','check'],true)
        && (int)($entry['transaction_type']??1)!==2
        && trim((string)($entry['transaction_id']??''))==='' && empty($entry['payment_date'])
        && (($entry['payment_amount']??'')==='' || ($entry['payment_amount']??null)===null || money_cents($entry['payment_amount'])===0);
}

function cash_allowed(array $entry, array $settings, ?array $cash): bool {
    return ($entry['status'] ?? '') === 'active'
        && (int) ($entry['form_id'] ?? 0) === (int) $settings['form_id']
        && (int) ($entry['transaction_type'] ?? 1) !== 2
        && entry_payment_state($entry, $cash) === 'unpaid'
        && expected_cash($entry, $settings) !== null;
}

function roster_url(int $event_id = 0): string {
    return add_query_arg($event_id?['page'=>'convivia','event_id'=>$event_id,'event_view'=>'registrations']:['page'=>'convivia-registrations','event_id'=>0], admin_url('admin.php'));
}

function roster_events(): array {
    return get_posts(['post_type'=>EVENT_TYPE,'post_status'=>['publish','private','draft','pending','future'],
        'numberposts'=>-1,'orderby'=>'title','order'=>'ASC','suppress_filters'=>true]);
}

function roster_event(int $event_id): ?\WP_Post {
    $event = get_post($event_id);
    return $event && $event->post_type === EVENT_TYPE
        && in_array($event->post_status, ['publish','private','draft','pending','future'], true) ? $event : null;
}

function shared_form(int $event_id, int $form_id): bool {
    if (!$form_id) return false;
    foreach (roster_events() as $event) {
        if ($event->ID !== $event_id && (int) event_settings($event->ID)['form_id'] === $form_id) return true;
    }
    return false;
}

function roster_mapping_valid(array $settings, array $form): bool {
    $choices = gf_field_choices($form);
    foreach ($settings['mapping'] as $field) if (!isset($choices[$field])) return false;
    return true;
}

function active_cash_rows(int $form_id): ?array {
    global $wpdb;
    $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . cash_table() . ' WHERE form_id=%d AND active_entry IS NOT NULL', $form_id), ARRAY_A);
    if (!is_array($rows) || $wpdb->last_error) return null;
    $out = [];
    foreach ($rows as $row) $out[(int) $row['entry_id']] = $row;
    return $out;
}

/** Summaries scan distinct active entries, with a bounded limit and explicit incomplete state. */
function roster_summary(int $form_id, array $mapping, array $cash, int $event_id): ?array {
    $summary = ['entries'=>0,'guests'=>0,'unknown'=>0,'online'=>0,'cash'=>0,'unpaid'=>0,'review'=>0,'refunded'=>0,'conflict'=>0,'complete'=>true];
    $offset = 0;
    $seen = [];
    do {
        $total = 0;
        $entries = \GFAPI::get_entries($form_id, ['status'=>'active'], ['key'=>'id','direction'=>'ASC'],
            ['offset'=>$offset,'page_size'=>200], $total);
        if (!is_array($entries)) return null;
        foreach ($entries as $entry) {
            $id = (int) ($entry['id'] ?? 0);
            if (!$id || isset($seen[$id])) { $summary['complete'] = false; continue; }
            $seen[$id] = true;
            $summary['entries']++;
            $qty = guest_quantity($entry, $mapping);
            if ($qty === null) $summary['unknown']++;
            else $summary['guests'] += $qty;
            $record = $cash[$id] ?? null;
            $state = $record && (int)$record['event_id'] !== $event_id ? 'conflict' : entry_payment_state($entry, $record);
            $summary[$state]++;
        }
        $offset += count($entries);
        if (!$entries || count($entries) < 200 || $offset >= 10000) break;
    } while ($offset < $total);
    if ($summary['entries'] !== (int)$total) $summary['complete'] = false;
    return $summary;
}

add_action('admin_menu', function () {
    add_submenu_page('convivia', __('Registrations','convivia'), __('Registrations','convivia'),
        'manage_options','convivia-registrations',__NAMESPACE__ . '\\registration_screen');
}, 20);

add_action('add_meta_boxes_' . EVENT_TYPE, function () {
    add_meta_box('convivia-roster-link', __('Registrations','convivia'), static function ($post) {
        printf('<p><a class="button button-primary" href="%s">%s</a></p>',
            esc_url(roster_url($post->ID)), esc_html__('Manage registrations','convivia'));
    }, EVENT_TYPE, 'side');
});

function registration_screen(): void {
    if (!current_user_can('manage_options')) wp_die(esc_html__('Access denied.','convivia'));
    $event_id = isset($_GET['event_id']) && is_scalar($_GET['event_id']) ? absint($_GET['event_id']) : 0;
    if (isset($_GET['attendees']) && $_GET['attendees']==='1') { attendees_screen($event_id); return; }
    $event = $event_id ? roster_event($event_id) : null;
    echo '<div class="wrap cv-dashboard cv-event-workspace">';
    if ($event) dashboard_event_header($event_id,'registrations');
    else {
    echo '<h1>' . esc_html__('Registrations','convivia') . '</h1>';
    echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '"><input type="hidden" name="page" value="convivia-registrations"><label for="convivia-event-select" class="screen-reader-text">' . esc_html__('Event','convivia') . '</label><select name="event_id" id="convivia-event-select"><option value="0">' . esc_html__('Choose an event','convivia') . '</option>';
    foreach (roster_events() as $choice) printf('<option value="%d"%s>%s</option>', $choice->ID, selected($event_id,$choice->ID,false),esc_html(get_the_title($choice)));
    echo '</select> <button class="button">' . esc_html__('View registrations','convivia') . '</button></form>';
    }
    if (!$event) { echo '</div>'; return; }
    printf('<p><a class="button button-primary" href="%s">%s</a></p>',esc_url(party_url($event_id)),esc_html__('Individual attendees','convivia'));
    $settings = event_settings($event_id);
    $form_id = (int) $settings['form_id'];
    echo '<h2>Registrations</h2><p><a href="' . esc_url(dashboard_settings_url($event_id,'details')) . '">' . esc_html__('Edit event settings','convivia') . '</a></p>';
    $notices = ['recorded'=>'Offline payment recorded.','reversed'=>'Offline payment record reversed. No refund was issued.','released'=>'Unpaid reservation cancelled and moved to Gravity Forms Trash. No refund or permanent deletion was performed.',
        'error'=>'The record could not be changed. Refresh the roster and verify the payment details.'];
    $notice = is_string($_GET['cash_notice'] ?? null) ? $_GET['cash_notice'] : '';
    if (isset($notices[$notice]) && $notice==='error') admin_error_dialog(__($notices[$notice],'convivia'));
    else if (isset($notices[$notice])) printf('<div class="notice notice-%s"><p>%s</p></div>', $notice==='error'?'error':'success',esc_html__($notices[$notice],'convivia'));
    if (!ensure_cash_table()) {
        echo '<div class="notice notice-error"><p>' . esc_html__('Cash ledger is unavailable. No payment actions are enabled.','convivia') . '</p></div></div>'; return;
    }
    $form = $form_id && class_exists('\GFAPI') ? \GFAPI::get_form($form_id) : null;
    if (!is_array($form) || !empty($form['is_trash'])) {
        echo '<p>' . esc_html__('Connect an available Gravity Forms registration form in the event settings.','convivia') . '</p>';
    } elseif (shared_form($event_id,$form_id)) {
        echo '<div class="notice notice-warning"><p>' . esc_html__('This form is linked to more than one event. Assign a dedicated form to each event before viewing or reconciling registrations.','convivia') . '</p></div>';
    } elseif (!roster_mapping_valid($settings,$form)) {
        echo '<div class="notice notice-warning"><p>' . esc_html__('A mapped field no longer exists. Review the event field mapping before using the roster.','convivia') . '</p></div>';
    } else {
        $cash = active_cash_rows($form_id);
        if ($cash === null) echo '<p>' . esc_html__('Could not read the cash ledger. Please try again.','convivia') . '</p>';
        else render_roster($event_id,$settings,$cash);
    }
    render_cash_history($event_id);
    echo '</div>';
}

function render_roster(int $event_id, array $settings, array $cash): void {
    $form_id = (int) $settings['form_id'];
    $mapping = $settings['mapping'];
    $summary = roster_summary($form_id,$mapping,$cash,$event_id);
    $page = isset($_GET['roster_page']) && is_scalar($_GET['roster_page']) ? max(1,min(100000,absint($_GET['roster_page']))) : 1;
    $total = 0;
    $entries = \GFAPI::get_entries($form_id,['status'=>'active'],['key'=>'id','direction'=>'DESC'],
        ['offset'=>($page-1)*ROSTER_PAGE_SIZE,'page_size'=>ROSTER_PAGE_SIZE],$total);
    if (!is_array($entries)) { echo '<p>' . esc_html__('Could not load entries. Please try again.','convivia') . '</p>'; return; }
    $sourceTotal=$total;
    $filter=advance_policy($settings) && in_array($_GET['payment_view']??'',['confirmed','outstanding','review'],true)?$_GET['payment_view']:'';
    if (advance_policy($settings)) {
        echo '<p><strong>Advance payment required.</strong> '.esc_html(wizard_policy_text($settings)).'</p>';
        echo '<p>';
        foreach ([''=>'All registrations','confirmed'=>'Confirmed / paid','outstanding'=>'Awaiting payment','review'=>'Payment needs review'] as $view=>$label)
            printf('<a class="button%s" href="%s">%s</a> ', $filter===$view?' button-primary':'',esc_url($view===''?roster_url($event_id):add_query_arg('payment_view',$view,roster_url($event_id))),esc_html($label));
        printf('<a class="button" href="%s">Released / trashed entries</a></p><p><a class="button" href="%s">Registration emails and payment reminders</a></p>',esc_url(add_query_arg(['page'=>'gf_entries','id'=>$form_id,'filter'=>'trash'],admin_url('admin.php'))),esc_url(add_query_arg('template','payment',mail_url($event_id))));
        if ($filter) {
            $all=mail_entries($form_id);
            if ($all===null) {echo '<p>Outstanding payment list unavailable. Refresh and try again.</p>';return;}
            $wanted=['confirmed'=>'confirmed','outstanding'=>'awaiting','review'=>'review'][$filter];
            $outstanding=array_values(array_filter($all,static fn($entry)=>reservation_state($entry,$settings,$cash[$entry['id']]??null,$event_id)===$wanted));
            $outstanding=array_reverse($outstanding);$total=count($outstanding);
            $entries=array_slice($outstanding,($page-1)*ROSTER_PAGE_SIZE,ROSTER_PAGE_SIZE);
        }
    }
    echo '<div style="display:flex;flex-wrap:wrap;gap:12px;margin:16px 0">';
    $labels = ['entries'=>'Registrations','guests'=>'Known guests','online'=>'Online paid','cash'=>'Offline paid','unpaid'=>'No completed payment','review'=>'Needs review','refunded'=>'Refunded','conflict'=>'Payment conflict'];
    if ($summary) {
        foreach ($labels as $key=>$label) {
            printf('<div class="card" style="min-width:135px;margin:0;padding:12px"><strong>%s</strong><p style="font-size:24px;margin:8px 0">%s</p></div>',
                esc_html__($label,'convivia'),esc_html(number_format_i18n($summary[$key])));
        }
        if ($summary['complete'] && !$summary['unknown'] && $summary['entries']===(int)$sourceTotal && $settings['capacity']!=='') {
            $left=(int)$settings['capacity']-$summary['guests'];
            printf('<div class="card" style="min-width:135px;margin:0;padding:12px"><strong>%s</strong><p style="font-size:24px;margin:8px 0">%s</p></div>',
                esc_html($left<0?__('Over capacity','convivia'):__('Remaining capacity','convivia')),esc_html(number_format_i18n(abs($left))));
        }
    }
    echo '</div>';
    if (!$summary || !$summary['complete'] || $summary['entries']!==(int)$sourceTotal) echo '<p>' . esc_html__('Summary incomplete. Capacity is not calculated; refresh to retry.','convivia') . '</p>';
    if ($summary && $summary['unknown']) printf('<p>%s</p>',esc_html(sprintf(__('%d registrations have an invalid guest quantity. Capacity is not calculated.','convivia'),$summary['unknown'])));
    if (empty($mapping['quantity'])) echo '<p class="description">' . esc_html__('No quantity field mapped: each registration counts as one guest.','convivia') . '</p>';
    echo '<p class="description">' . esc_html__('Online payment status comes from Gravity Forms, not a direct Square lookup. Cash and check records are local to Convivia.','convivia') . '</p>';
    echo '<table class="widefat striped"><thead><tr>';
    foreach (['Registration','Contact','Guests','Payment','Action'] as $label) echo '<th scope="col">'.esc_html__($label,'convivia').'</th>';
    echo '</tr></thead><tbody>';
    foreach ($entries as $entry) {
        $id=(int)$entry['id'];
        $record=$cash[$id]??null;
        $conflict=$record && (int)$record['event_id']!==$event_id;
        $state=$conflict?'conflict':entry_payment_state($entry,$record);
        $reservation=advance_policy($settings)?reservation_state($entry,$settings,$record,$event_id):'';
        $name=mapped_value($entry,$mapping,'full_name') ?: trim(mapped_value($entry,$mapping,'first_name').' '.mapped_value($entry,$mapping,'last_name'));
        $email=mapped_value($entry,$mapping,'email'); $phone=mapped_value($entry,$mapping,'phone');
        $notes=mapped_value($entry,$mapping,'notes');
        $qty=guest_quantity($entry,$mapping);
        $labels=['cash'=>'Offline paid','conflict'=>'Review: conflicting payment','online'=>'Paid online','unpaid'=>'No completed payment','refunded'=>'Refunded','review'=>'Review payment status'];
        $status=(string)($entry['payment_status']??'');
        $payment=money_cents($entry['payment_amount']??null);
        $currency=(string)($entry['currency']??'');
        printf('<tr><td><strong>%s</strong><br><a href="%s">%s</a>%s</td><td>%s<br>%s</td><td>%s</td><td><strong>%s</strong><br>%s',
            esc_html($name?:__('Unnamed registration','convivia')),esc_url(add_query_arg(['page'=>'gf_entries','view'=>'entry','id'=>$form_id,'lid'=>$id],admin_url('admin.php'))),
            esc_html('#'.$id),$notes?'<br>'.esc_html($notes):'',esc_html($email),esc_html($phone),
            esc_html($qty===null?'?':(string)$qty),esc_html__($labels[$state],'convivia'),esc_html($status));
        if ($payment!==null && $currency!=='') echo '<br>'.esc_html(sprintf(__('GF amount: %s','convivia'),money_label($payment,$currency)));
        $intent=mapped_value($entry,$mapping,'payment_method');
        if ($intent!=='') printf('<br>%s',esc_html(sprintf(__('Preferred: %s','convivia'),$intent)));
        if ($record) echo '<br>'.esc_html(sprintf(__('%s: %s','convivia'),offline_method_label($record),money_label((int)$record['amount_cents'])));
        if ($reservation!=='') {
            echo '<br><strong class="cv-reservation cv-reservation-'.esc_attr($reservation).'">'.esc_html(reservation_label($reservation)).'</strong>';
            $expected=expected_cash($entry,$settings);
            if ($expected!==null) echo '<br>'.esc_html('Expected: '.money_label($expected));
            if ($expected!==null && $reservation==='awaiting' && reservation_unpaid_offline($entry,$settings,$record,$event_id)) echo '<br><strong>'.esc_html('Amount due: '.money_label($expected)).'</strong>';
            if ($reservation==='confirmed') echo '<br>'.esc_html('Amount due: USD 0.00');
        }
        echo '</td><td>';
        if (cash_allowed($entry,$settings,$record)) {
            $amount=expected_cash($entry,$settings);
            cash_action_form($event_id,$id,0,'record',$amount,sprintf(__('Record cash %s','convivia'),money_label($amount)));
            cash_action_form($event_id,$id,0,'record',$amount,sprintf(__('Record check %s','convivia'),money_label($amount)),'check');
        }
        printf('<p><a class="button" href="%s">%s</a></p>',esc_url(party_url($event_id,$id)),esc_html__('Manage attendees','convivia'));
        if (mail_address($entry,$mapping)!=='') printf('<p><a class="button" href="%s">%s</a></p>',esc_url(add_query_arg('entry_id',$id,mail_url($event_id))),esc_html__('Email contact','convivia'));
        printf('<p><a href="%s">Email activity</a></p>',esc_url(add_query_arg('mail_entry',$id,mail_url($event_id,'history'))));
        if (reservation_unpaid_offline($entry,$settings,$record,$event_id) && reservation_deadline($settings) && reservation_deadline($settings)<=time()) {
            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="convivia_release_reservation"><input type="hidden" name="event_id" value="'.esc_attr($event_id).'"><input type="hidden" name="entry_id" value="'.esc_attr($id).'">';
            wp_nonce_field('convivia_release_'.$event_id.'_'.$id);
            echo '<p><label><input type="checkbox" name="confirmed" value="1" required> I verified no payment arrived. Cancel this reservation (move to Trash).</label></p><button class="button">Release unpaid reservation</button><p class="description">Contact the registrant before releasing. No automatic cancellation email or refund is sent.</p></form>';
        }
        echo '</td></tr>';
    }
    if (!$entries) echo '<tr><td colspan="5">'.esc_html__('No registrations on this page.','convivia').'</td></tr>';
    echo '</tbody></table><p>';
    $pages=max(1,(int)ceil($total/ROSTER_PAGE_SIZE));
    $pageUrl=$filter?add_query_arg('payment_view',$filter,roster_url($event_id)):roster_url($event_id);
    if ($page>1) printf('<a class="button" href="%s">%s</a> ',esc_url(add_query_arg('roster_page',$page-1,$pageUrl)),esc_html__('Previous','convivia'));
    printf('%s ',esc_html(sprintf(__('Page %d of %d','convivia'),$page,$pages)));
    if ($page<$pages) printf('<a class="button" href="%s">%s</a>',esc_url(add_query_arg('roster_page',$page+1,$pageUrl)),esc_html__('Next','convivia'));
    echo '</p>';
}

function cash_action_form(int $event_id,int $entry_id,int $record_id,string $operation,int $amount,string $label,string $method='cash'): void {
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
    foreach (['action'=>'convivia_cash','event_id'=>$event_id,'entry_id'=>$entry_id,'record_id'=>$record_id,'operation'=>$operation,'amount'=>$amount] as $key=>$value)
        printf('<input type="hidden" name="%s" value="%s">',esc_attr($key),esc_attr($value));
    printf('<input type="hidden" name="method" value="%s">',esc_attr($method));
    if ($operation==='record' && $method==='check') printf('<input type="text" name="reference" maxlength="30" placeholder="%s" aria-label="%s">',esc_attr__('Check number (optional)','convivia'),esc_attr__('Check number','convivia'));
    wp_nonce_field("convivia_cash_{$event_id}_{$entry_id}_{$record_id}_{$operation}");
    printf('<button type="submit" class="button">%s</button></form>',esc_html($label));
}

function render_cash_history(int $event_id): void {
    global $wpdb;
    $page=isset($_GET['cash_page']) && is_scalar($_GET['cash_page']) ? max(1,min(100000,absint($_GET['cash_page']))) : 1;
    $rows=$wpdb->get_results($wpdb->prepare('SELECT * FROM '.cash_table().' WHERE event_id=%d ORDER BY id DESC LIMIT 50 OFFSET %d',$event_id,($page-1)*50),ARRAY_A);
    $total=$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.cash_table().' WHERE event_id=%d',$event_id));
    echo '<h2>'.esc_html__('Offline payment history','convivia').'</h2>';
    if (!is_array($rows) || $total===null) { echo '<p>'.esc_html__('Could not load cash history.','convivia').'</p>'; return; }
    echo '<p class="description">'.esc_html__('Reverse an incorrect record here. Reversal does not issue a refund or change Gravity Forms.','convivia').'</p>';
    echo '<table class="widefat striped"><thead><tr>';
    foreach (['Entry','Method','Amount','Recorded (UTC)','Recorded by','Reversal (UTC)','Action'] as $label) echo '<th scope="col">'.esc_html__($label,'convivia').'</th>';
    echo '</tr></thead><tbody>';
    foreach ($rows as $row) {
        printf('<tr><td>#%d</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>',(int)$row['entry_id'],esc_html(offline_method_label($row).(!empty($row['reference'])?' #'. $row['reference']:'')),esc_html(money_label((int)$row['amount_cents'])),esc_html($row['recorded_at']),
            esc_html('#'.$row['recorded_by']),esc_html($row['reversed_at'] ? $row['reversed_at'].' / #'.$row['reversed_by'] : ''));
        if ($row['active_entry']!==null) cash_action_form($event_id,(int)$row['entry_id'],(int)$row['id'],'reverse',0,__('Reverse record','convivia'));
        echo '</td></tr>';
    }
    if (!$rows) echo '<tr><td colspan="7">'.esc_html__('No offline payment records.','convivia').'</td></tr>';
    echo '</tbody></table><p>';
    if ($page>1) printf('<a class="button" href="%s">%s</a> ',esc_url(add_query_arg('cash_page',$page-1,roster_url($event_id))),esc_html__('Previous','convivia'));
    if ($page*50<(int)$total) printf('<a class="button" href="%s">%s</a>',esc_url(add_query_arg('cash_page',$page+1,roster_url($event_id))),esc_html__('Next','convivia'));
    echo '</p>';
}

add_action('admin_post_convivia_cash',function () {
    if (!current_user_can('manage_options')) wp_die(esc_html__('Access denied.','convivia'),'', ['response'=>403]);
    $number=static fn($key) => isset($_POST[$key]) && is_string($_POST[$key]) && ctype_digit($_POST[$key]) ? (int)$_POST[$key] : 0;
    $event_id=$number('event_id'); $entry_id=$number('entry_id'); $record_id=$number('record_id'); $amount=$number('amount');
    $operation=is_string($_POST['operation']??null)?$_POST['operation']:'';
    if (!in_array($operation,['record','reverse'],true) || !$event_id || !$entry_id) wp_die(esc_html__('Invalid request.','convivia'));
    check_admin_referer("convivia_cash_{$event_id}_{$entry_id}_{$record_id}_{$operation}");
    $result='error';
    if (roster_event($event_id) && ensure_cash_table()) {
        global $wpdb;
        $table=cash_table(); $now=current_time('mysql',true); $user=get_current_user_id();
        if ($operation==='reverse' && $record_id) {
            $changed=$wpdb->query($wpdb->prepare("UPDATE $table SET active_entry=NULL,reversed_by=%d,reversed_at=%s WHERE id=%d AND event_id=%d AND entry_id=%d AND active_entry IS NOT NULL",$user,$now,$record_id,$event_id,$entry_id));
            if ($changed===1) $result='reversed';
        } elseif ($operation==='record' && !$record_id && class_exists('\GFAPI')) {
            $settings=event_settings($event_id); $form_id=(int)$settings['form_id'];
            $entry=$form_id ? \GFAPI::get_entry($entry_id) : null;
            $form=$form_id ? \GFAPI::get_form($form_id) : null;
            if (is_array($entry) && is_array($form) && empty($form['is_trash']) && !shared_form($event_id,$form_id)
                && roster_mapping_valid($settings,$form) && cash_allowed($entry,$settings,null) && $amount===expected_cash($entry,$settings)) {
                // Unique active_entry constraint rejects repeat submissions and concurrent recording.
                $method=is_string($_POST['method']??null)?wp_unslash($_POST['method']):'cash';
                $reference=is_string($_POST['reference']??null)?wp_unslash($_POST['reference']):'';
                if (offline_insert($event_id,$form_id,$entry_id,$amount,$method,$reference)) $result='recorded';
            }
        }
    }
    wp_safe_redirect(add_query_arg('cash_notice',$result,roster_url($event_id))); exit;
});

add_action('admin_post_convivia_release_reservation',function(){
    if (!current_user_can('manage_options')) wp_die('Access denied.','',['response'=>403]);
    $event=absint(door_post('event_id'));$id=absint(door_post('entry_id'));
    check_admin_referer('convivia_release_'.$event.'_'.$id);
    $result=door_post('confirmed')==='1' && $id && roster_event($event) && reservation_lock($id,static function() use ($event,$id){
        $context=mail_context($event);
        if (!$context || !ensure_door_tables()) return false;
        [$settings,$cash]=$context;$fid=(int)$settings['form_id'];
        $entry=\GFAPI::get_entry($id);$deadline=reservation_deadline($settings);
        $attendance=door_active_rows($fid,$event);
        if (!is_array($entry) || !$deadline || $deadline>time() || $attendance===null || isset($attendance[$id])
            || !reservation_unpaid_offline($entry,$settings,$cash[$id]??null,$event)) return false;
        $updated=\GFAPI::update_entry_property($id,'status','trash');
        $saved=\GFAPI::get_entry($id);
        $released=!is_wp_error($updated) && $updated && is_array($saved) && ($saved['status']??'')==='trash';
        if ($released && method_exists('\\GFAPI','add_note')) {
            $user=wp_get_current_user();
            \GFAPI::add_note($id,$user->ID,$user->display_name,'Convivia: unpaid advance-payment reservation released after the deadline. No refund issued.');
        }
        return $released;
    });
    wp_safe_redirect(add_query_arg(['cash_notice'=>$result?'released':'error','payment_view'=>'outstanding'],roster_url($event)));exit;
});
