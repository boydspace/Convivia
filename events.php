<?php
namespace Convivia;
defined('ABSPATH') || exit;

const EVENT_META = '_convivia_settings';

function event_defaults(): array {
    return ['start' => '', 'end' => '', 'location' => '', 'capacity' => '',
        'fee' => '', 'registration_url' => '', 'form_id' => 0, 'mapping' => [], 'attendee_list_field' => '', 'attendee_slots' => [], 'generated_form' => false, 'generated_methods' => [],
        'advance_payment'=>false,'payment_deadline'=>'','payment_instructions'=>'','payment_reminder_days'=>0];
}

function event_settings(int $id): array {
    $saved = get_post_meta($id, EVENT_META, true);
    $settings = array_replace(event_defaults(), is_array($saved) ? $saved : []);
    $settings['lifecycle'] = get_post_meta($id, '_convivia_lifecycle', true) ?: 'planning';
    return $settings;
}

function mapping_labels(): array {
    return [
        'first_name' => __('First name', 'convivia'),
        'last_name' => __('Last name', 'convivia'),
        'full_name' => __('Full name (if collected in one field)', 'convivia'),
        'email' => __('Email', 'convivia'),
        'phone' => __('Phone', 'convivia'),
        'quantity' => __('Number of guests', 'convivia'),
        'notes' => __('Registration notes', 'convivia'),
        'payment_method' => __('Preferred payment method', 'convivia'),
    ];
}

function event_datetime($value): bool {
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D', $value)) return false;
    $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, wp_timezone());
    return $date && $date->format('Y-m-d\TH:i') === $value;
}

function gf_field_choices(array $form): array {
    $choices = [];
    foreach ($form['fields'] ?? [] as $field) {
        if (!is_object($field)) continue;
        // Never offer card data, passwords, upload URLs or non-entry fields.
        if (!in_array($field->type ?? '', ['text', 'name', 'email', 'phone', 'number',
            'textarea', 'select', 'radio', 'quantity'], true)) continue;
        $label = (string) (($field->adminLabel ?? '') ?: $field->label ?? '');
        if (!$label) $label = __('Field', 'convivia');
        $inputs = $field->inputs ?? [];
        if (is_array($inputs) && $inputs) {
            foreach ($inputs as $input) {
                if (!is_array($input) || !empty($input['isHidden'])) continue;
                $id = (string) ($input['id'] ?? '');
                if (preg_match('/^\d+\.\d+$/D', $id))
                    $choices[$id] = $label . ' / ' . ($input['label'] ?? '') . ' (#' . $id . ')';
            }
        } else {
            $id = (string) ($field->id ?? '');
            if (preg_match('/^[1-9]\d*$/D', $id)) $choices[$id] = $label . ' (#' . $id . ')';
        }
    }
    return $choices;
}

/** Only multi-column List fields with recognizable participant headers are eligible. */
function group_list_choices(array $form): array {
    $out = [];
    foreach ($form['fields'] ?? [] as $field) {
        if (!is_object($field) || ($field->type ?? '') !== 'list' || empty($field->enableColumns)) continue;
        $labels = [];
        foreach ($field->choices ?? [] as $choice) {
            if (is_array($choice) && is_string($choice['text'] ?? null)) $labels[] = strtolower(trim($choice['text']));
        }
        if (!in_array('first name', $labels, true) || !in_array('last name', $labels, true) || count($labels) !== count(array_unique($labels))) continue;
        $id=(string)($field->id??'');
        if (preg_match('/^[1-9]\d*$/D',$id)) $out[$id]=(string)($field->label??'Attendees').' (#'.$id.')';
    }
    return $out;
}

/** Validate without modifying the Gravity Forms definition or submissions. */
function sanitize_event_settings(array $input, array $old, ?array $forms): array {
    $out = $old;
    $errors = [];
    $value = static fn($key) => is_string($input[$key] ?? null) ? trim($input[$key]) : '';
    $start = $value('start'); $end = $value('end');
    if (($start !== '' && !event_datetime($start)) || ($end !== '' && !event_datetime($end))
        || ($end !== '' && ($start === '' || $end < $start))) {
        $errors[] = 'dates';
    } else { $out['start'] = $start; $out['end'] = $end; }
    $out['location'] = sanitize_text_field($value('location'));
    $capacity = $value('capacity');
    if ($capacity === '' || preg_match('/^[1-9]\d{0,6}$/D', $capacity)) $out['capacity'] = $capacity;
    else $errors[] = 'capacity';
    $fee = $value('fee');
    if ($fee === '' || preg_match('/^\d{1,7}(\.\d{1,2})?$/D', $fee)) $out['fee'] = $fee;
    else $errors[] = 'fee';
    $url = $value('registration_url');
    if ($url === '' || (filter_var($url, FILTER_VALIDATE_URL) && in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http','https'], true)))
        $out['registration_url'] = esc_url_raw($url, ['http', 'https']);
    else $errors[] = 'url';

    // Generated forms own their price and mappings; keep the manual editor from drifting.
    if (!empty($old['generated_form'])) {
        $out['fee']=$old['fee'];
        return [$out,array_unique($errors)];
    }
    // If GF is unavailable, retain the stored mapping, even when other settings change.
    if ($forms !== null && array_key_exists('form_id', $input)) {
        $form_id = $value('form_id');
        if ($form_id === '0') {
            $out['form_id'] = 0; $out['mapping'] = []; $out['attendee_list_field'] = '';
        } elseif (!preg_match('/^[1-9]\d*$/D', $form_id) || !isset($forms[(int) $form_id])) {
            $errors[] = 'form';
        } elseif ((int) $form_id !== (int) $old['form_id']) {
            $out['form_id'] = (int) $form_id; $out['mapping'] = []; $out['attendee_list_field'] = '';
        } else {
            $choices = gf_field_choices($forms[(int) $form_id]);
            $submitted = $input['mapping'] ?? [];
            $mapping = [];
            if (!is_array($submitted)) $errors[] = 'mapping';
            else {
                foreach (mapping_labels() as $key => $label) {
                    $selected = $submitted[$key] ?? '';
                    if ($selected === '') continue;
                    if (!is_string($selected) || !isset($choices[$selected])) { $errors[] = 'mapping'; continue; }
                    $mapping[$key] = $selected;
                }
                if (!in_array('mapping', $errors, true)) $out['mapping'] = $mapping;
            }
            if (array_key_exists('attendee_list_field', $input)) {
                $list=$value('attendee_list_field');
                if ($list==='' || (isset(group_list_choices($forms[(int)$form_id])[$list]) && !empty($out['mapping']['quantity'])))
                    $out['attendee_list_field']=$list;
                else $errors[]='attendee_list';
            }
            if ($out['attendee_list_field']!=='' && empty($out['mapping']['quantity'])) {
                $out['mapping']=$old['mapping'];
                $errors[]='attendee_list';
            }
        }
    }
    return [$out, array_unique($errors)];
}

/** Null means integration unavailable; [] means available, no forms. */
function available_forms(): ?array {
    if (!class_exists('\GFAPI')) return null;
    $forms = \GFAPI::get_forms(null, false);
    if (!is_array($forms)) return null;
    $result = [];
    foreach ($forms as $form) {
        if (is_array($form) && !empty($form['id'])) $result[(int) $form['id']] = $form;
    }
    return $result;
}

add_action('add_meta_boxes_' . EVENT_TYPE, function () {
    add_meta_box('convivia-details', __('Event details', 'convivia'), __NAMESPACE__ . '\\event_details_box', EVENT_TYPE, 'normal', 'high');
    add_meta_box('convivia-registration', __('Registration form', 'convivia'), __NAMESPACE__ . '\\event_registration_box', EVENT_TYPE, 'normal', 'high');
});

function event_details_box($post): void {
    $settings = event_settings($post->ID);
    wp_nonce_field('convivia_save_event', 'convivia_event_nonce');
    $fields = [
        'start' => [__('Starts', 'convivia'), 'datetime-local', ''],
        'end' => [__('Ends', 'convivia'), 'datetime-local', ''],
        'location' => [__('Location', 'convivia'), 'text', ''],
        'capacity' => [__('Guest capacity (optional)', 'convivia'), 'number', ' min="1" max="9999999" step="1"'],
        'fee' => [__('Fee per guest (USD, informational)', 'convivia'), 'number', ' min="0" max="9999999.99" step="0.01"'],
        'registration_url' => [__('Public registration page URL', 'convivia'), 'url', ''],
    ];
    echo '<table class="form-table" role="presentation">';
    foreach ($fields as $key => [$label, $type, $attrs]) {
        printf('<tr><th scope="row"><label for="convivia-%1$s">%2$s</label></th><td><input class="regular-text" id="convivia-%1$s" name="convivia_event[%1$s]" type="%3$s" value="%4$s"%5$s></td></tr>',
            esc_attr($key), esc_html($label), esc_attr($type), esc_attr($settings[$key]), $attrs . ($key==='fee' && !empty($settings['generated_form']) ? ' readonly' : ''));
    }
    echo '</table><p class="description">' . esc_html(sprintf(__('Times use the WordPress timezone (%s). Capacity and fee are reference values only; they do not change form limits or payments.', 'convivia'), wp_timezone_string())) . '</p>';
}

function event_registration_box($post): void {
    $settings = event_settings($post->ID);
    if (!empty($settings['generated_form'])) {
        printf('<p>Generated registration form #%d. Pricing and individual attendee mappings were set by the setup wizard.</p><p><a class="button" href="%s">Manage registration form</a></p>',(int)$settings['form_id'],esc_url(dashboard_view_url((int)$post->ID,'setup','cv-registration-form')));
        return;
    }
    $forms = available_forms();
    if ($forms === null) {
        echo '<p>' . esc_html__('Gravity Forms is unavailable. Existing form settings are retained.', 'convivia') . '</p>';
        return;
    }
    $id = (int) $settings['form_id'];
    echo '<p><label for="convivia-form">' . esc_html__('Gravity Forms registration form', 'convivia') . '</label></p>';
    echo '<select id="convivia-form" name="convivia_event[form_id]"><option value="0">' . esc_html__('No form selected', 'convivia') . '</option>';
    if ($id && !isset($forms[$id])) printf('<option value="%d" selected>%s</option>', $id, esc_html(sprintf(__('Unavailable form #%d', 'convivia'), $id)));
    foreach ($forms as $form_id => $form) {
        printf('<option value="%d"%s>%s</option>', $form_id, selected($id, $form_id, false),
            esc_html(($form['title'] ?? '') . ' (#' . $form_id . ')'));
    }
    echo '</select><p class="description">' . esc_html__('Use a dedicated form for each event. Save after selecting a different form, then map its fields below.', 'convivia') . '</p>';
    if (!$id || !isset($forms[$id])) return;
    $choices = gf_field_choices($forms[$id]);
    echo '<table class="form-table" role="presentation">';
    foreach (mapping_labels() as $key => $label) {
        $selected = $settings['mapping'][$key] ?? '';
        printf('<tr><th scope="row"><label for="convivia-map-%1$s">%2$s</label></th><td><select id="convivia-map-%1$s" name="convivia_event[mapping][%1$s]"><option value="">%3$s</option>',
            esc_attr($key), esc_html($label), esc_html__('Not mapped', 'convivia'));
        if ($selected !== '' && !isset($choices[$selected])) printf('<option value="%s" selected>%s</option>', esc_attr($selected), esc_html__('Previously mapped field is no longer available', 'convivia'));
        foreach ($choices as $field_id => $field_label) printf('<option value="%s"%s>%s</option>', esc_attr($field_id), selected($selected, $field_id, false), esc_html($field_label));
        echo '</select></td></tr>';
    }
    echo '</table>';
    $lists=group_list_choices($forms[$id]); $list=$settings['attendee_list_field'];
    echo '<h3>'.esc_html__('Individual attendees','convivia').'</h3><p><label for="convivia-attendee-list">'.esc_html__('Gravity Forms attendee list','convivia').'</label></p>';
    echo '<select id="convivia-attendee-list" name="convivia_event[attendee_list_field]"><option value="">'.esc_html__('Manual attendee entry','convivia').'</option>';
    if ($list!=='' && !isset($lists[$list])) printf('<option value="%s" selected>%s</option>',esc_attr($list),esc_html__('Previously selected list is unavailable','convivia'));
    foreach ($lists as $field_id=>$label) printf('<option value="%s"%s>%s</option>',esc_attr($field_id),selected($list,$field_id,false),esc_html($label));
    echo '</select><p class="description">'.esc_html__('Use a multi-column Gravity Forms List field with First name, Last name, Email, Dietary restrictions, and Couple code as column labels (only the first two are required). Map Number of guests too. Each list row represents one attendee, including the purchaser if attending. Convivia checks that the row count matches the registration quantity.','convivia').'</p>';
    echo '<p class="description">'.esc_html__('These connections populate the private registration roster. Convivia does not change the form, send email, or process a payment.','convivia').'</p>';
}

/** The event workspace uses the same field validation as the native post editor. */
function dashboard_event_details_editor($event): void {
    $id=(int)$event->ID;$notice=$_GET['details_notice']??'';
    if($notice==='saved')echo '<div class="notice notice-success inline"><p>Event details saved.</p></div>';
    elseif($notice==='error')admin_error_dialog('Event details could not be saved. Review the dates, title, price, capacity, URL and form mapping.');
    echo '<section class="cv-panel cv-workspace-extra"><h2>Event details</h2><form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="convivia_event_details"><input type="hidden" name="event_id" value="'.esc_attr($id).'">';
    wp_nonce_field('convivia_event_details_'.$id);
    printf('<p><label><strong>Event name</strong><br><input class="large-text" required name="event_title" value="%s"></label></p>',esc_attr(get_the_title($event)));
    event_details_box($event);
    echo '<h2>Registration form connection</h2>';event_registration_box($event);
    echo '<p><button class="button button-primary">Save event details</button></p></form></section>';
}
add_action('admin_post_convivia_event_details',function(){
    if(!current_user_can('manage_options'))wp_die('Access denied.','',['response'=>403]);
    $id=absint(door_post('event_id'));check_admin_referer('convivia_event_details_'.$id);
    $event=roster_event($id);if(!$event)wp_die('Event unavailable.','',['response'=>404]);
    $url=dashboard_settings_url($id,'details');
    $name=sanitize_text_field(door_post('event_title'));
    $input=$_POST['convivia_event']??null;
    if(!$name||!is_array($input)){wp_safe_redirect(add_query_arg('details_notice','error',$url));exit;}
    [$settings,$errors]=sanitize_event_settings(wp_unslash($input),event_settings($id),available_forms());
    if($errors){wp_safe_redirect(add_query_arg('details_notice','error',$url));exit;}
    unset($settings['lifecycle']);
    // Avoid invoking the native metabox save callback a second time.
    unset($_POST['convivia_event_nonce']);
    $ok=true;
    if($name!==$event->post_title){$result=wp_update_post(wp_slash(['ID'=>$id,'post_title'=>$name]),true);$ok=is_int($result)&&$result>0;}
    if($ok&&get_post_meta($id,EVENT_META,true)!==$settings)$ok=(bool)update_post_meta($id,EVENT_META,wp_slash($settings));
    wp_safe_redirect(add_query_arg('details_notice',$ok?'saved':'error',$url));exit;
});

add_action('save_post_' . EVENT_TYPE, function ($post_id) {
    if (wp_is_post_autosave($post_id) || wp_is_post_revision($post_id) || !current_user_can('manage_options')
        || !is_string($_POST['convivia_event_nonce'] ?? null) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['convivia_event_nonce'])), 'convivia_save_event')
        || !is_array($_POST['convivia_event'] ?? null)) return;
    [$settings, $errors] = sanitize_event_settings(wp_unslash($_POST['convivia_event']), event_settings($post_id), available_forms());
    unset($settings['lifecycle']);
    update_post_meta($post_id, EVENT_META, wp_slash($settings));
    if ($errors) add_filter('redirect_post_location', static fn($url) => add_query_arg('convivia_invalid', implode(',', $errors), $url));
});

add_action('admin_notices', function () {
    $screen = get_current_screen();
    if (!$screen || $screen->post_type !== EVENT_TYPE || !isset($_GET['convivia_invalid'])) return;
    echo '<div class="notice notice-warning"><p>' . esc_html__('Some event settings were invalid or unavailable and were not changed. Review the dates, capacity, fee, URL and registration mapping.', 'convivia') . '</p></div>';
});
