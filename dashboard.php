<?php
namespace Convivia;
defined('ABSPATH') || exit;

const DASHBOARD_PAGE_SIZE = 8;

function lifecycle_labels(): array {
    return ['planning'=>__('Planning','convivia'),'registration_open'=>__('Registration open','convivia'),
        'registration_closed'=>__('Registration closed','convivia'),'completed'=>__('Completed','convivia'),'archived'=>__('Archived','convivia')];
}

function lifecycle_status(array $settings): string {
    $status=$settings['lifecycle']??'planning';
    return is_string($status) && isset(lifecycle_labels()[$status]) ? $status : 'planning';
}

function event_bucket(array $settings,string $now): string {
    $status=lifecycle_status($settings);
    if ($status==='archived') return 'archived';
    if ($status==='completed') return 'past';
    $end=$settings['end']?:$settings['start'];
    return $end && event_datetime($end) && $end<$now ? 'past' : 'upcoming';
}

function event_sort_key(array $settings): string {
    return event_datetime($settings['start']??'')?$settings['start']:'9999-12-31T23:59';
}

function dashboard_url(int $id=0): string {
    return add_query_arg(['page'=>'convivia','event_id'=>$id],admin_url('admin.php'));
}
function dashboard_view($view): string {
    return is_string($view) && in_array($view,['overview','registrations','attendees','characters','communications','day','setup','closeout'],true)?$view:'overview';
}
function dashboard_view_url(int $id,string $view='overview',string $section=''): string {
    $view=dashboard_view($view);
    $url=$view==='overview'?dashboard_url($id):add_query_arg(['page'=>'convivia','event_id'=>$id,'event_view'=>$view],admin_url('admin.php'));
    return $url.($section!==''?'#'.$section:'');
}
function dashboard_section_view(string $section): string {
    if (in_array($section,['cv-registration-form','cv-payment-policy','cv-event-status','cv-event-type'],true)) return 'setup';
    return $section==='cv-closeout'?'closeout':'overview';
}

/** Return an authenticated administrator to their workspace with a one-time error dialog. */
function admin_action_error(string $message,int $id=0,bool $setup=false,string $section=''): void {
    $token=wp_generate_password(20,false,false);
    $key='cv_error_'.get_current_user_id().'_'.$token;
    if (!set_transient($key,$message,5*MINUTE_IN_SECONDS)) wp_die(esc_html($message),'',['back_link'=>true]);
    $url=dashboard_view_url($id && roster_event($id)?$id:0,dashboard_section_view($section));
    if ($setup) $url=add_query_arg('setup','1',$url);
    $url=add_query_arg('cv_error',$token,$url);
    if ($section!=='') $url.='#'.$section;
    wp_safe_redirect($url,303); exit;
}

/** Native modal with an inline notice fallback if scripts are unavailable. */
function admin_error_dialog(string $message): void {
    $id=wp_unique_id('cv-error-');
    printf('<div id="%1$s-fallback" class="notice notice-error inline cv-error-fallback"><p>%2$s</p></div><dialog id="%1$s" class="cv-error-dialog" aria-labelledby="%1$s-title" aria-describedby="%1$s-message"><h2 id="%1$s-title">Convivia</h2><p id="%1$s-message">%2$s</p><form method="dialog"><button class="button button-primary" autofocus>OK</button></form></dialog>',esc_attr($id),esc_html($message));
    printf('<script>(function(){var d=document.getElementById(%1$s),n=document.getElementById(%1$s+"-fallback");if(d&&typeof d.showModal==="function"){try{d.showModal();n.hidden=true;}catch(e){}}})();</script>',wp_json_encode($id));
}
add_action('admin_notices',function(){
    if (!current_user_can('manage_options') || ($_GET['page']??'')!=='convivia') return;
    $token=$_GET['cv_error']??'';
    if (!is_string($token) || !preg_match('/^[a-zA-Z0-9]{20}$/D',$token)) return;
    $key='cv_error_'.get_current_user_id().'_'.$token;
    $message=get_transient($key);
    if (!is_string($message) || $message==='') return;
    delete_transient($key);
    admin_error_dialog($message);
});

function dashboard_event_date(string $value): string {
    if (!event_datetime($value)) return __('Date not set','convivia');
    $date=\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$value,wp_timezone());
    return wp_date(get_option('date_format').' '.get_option('time_format'),$date->getTimestamp());
}

/** A copy intentionally contains only non-instance-specific event settings. */
function duplicate_settings(array $settings,int $newForm=0,string $start='',string $end='',string $deadline=''): array {
    $next=array_replace(event_defaults(),$settings,[
        'start'=>$start,'end'=>$end,'payment_deadline'=>$deadline,'registration_url'=>'',
        'form_id'=>$newForm,'lifecycle'=>'planning'
    ]);
    if (!empty($next['receipt_enabled_at'])) $next['receipt_enabled_at']=time();
    if (!$newForm) {
        foreach (['mapping','attendee_list_field','attendee_slots','generated_form','generated_methods'] as $key)
            $next[$key]=event_defaults()[$key];
        unset($next['generated_require_email']);
    }
    return $next;
}

function duplicate_event_metadata(int $id): array {
    // Explicit configuration only. Never transfer portal credentials, review approvals or delivery records.
    $keys=['_convivia_character_event','_convivia_email_design','_convivia_ticket_design',
        '_convivia_ticket_email','_convivia_receipt_enabled_at','_convivia_welcome_email'];
    foreach (workflow_mail_types() as $kind=>$type)
        if ($kind!=='attendee_welcome') $keys[]='_convivia_mail_template_'.$kind;
    $meta=[];
    foreach ($keys as $key) {
        if (!metadata_exists('post',$id,$key)) continue;
        $value=get_post_meta($id,$key,true);
        if ($key==='_convivia_receipt_enabled_at' && $value) $value=time();
        if (is_array($value) && !empty($value['enabled_at'])) $value['enabled_at']=time();
        $meta[$key]=$value;
    }
    return $meta;
}

function duplicate_roles(array $roles): array {
    foreach ($roles as $id=>$role)
        $roles[$id]=array_replace(character_blank(),array_intersect_key($role,array_flip(['name','description','instructions','partner'])));
    return $roles;
}

function duplicate_event_draft(int $id,string $title,string $start,string $end,string $deadline): int {
    $source=event_settings($id);
    if ($title==='' || ($start!=='' && !event_datetime($start)) ||
        ($end!=='' && (!event_datetime($end) || $start==='' || $end<$start)))
        throw new \RuntimeException('Enter a name and check the new start and end dates.');
    if (!advance_policy($source)) $deadline='';
    elseif (!event_datetime($deadline) || !$start || $deadline>=$start || reservation_deadline(['payment_deadline'=>$deadline])<=time())
        throw new \RuntimeException('Choose a future payment deadline before the new event starts.');

    $meta=duplicate_event_metadata($id);
    $state=character_state($id);
    if ($state===null) throw new \RuntimeException('Could not read the original character roles.');
    $roles=duplicate_roles($state['roles']);
    $old=(int)$source['form_id'];
    $fid=0;
    $copy=0;
    try {
        if ($old) {
            if (!class_exists('GFAPI') || !is_array($form=\GFAPI::get_form($old)) || !empty($form['is_trash']) || empty($form['fields']))
                throw new \RuntimeException('The original Gravity Forms registration form is unavailable. Restore it before duplicating.');
            // Copy the definition only. No entry, feed, submission or entry metadata APIs.
            unset($form['id'],$form['date_created'],$form['date_updated'],$form['entry_count'],$form['views'],$form['is_trash']);
            $form['title']=$title.' – Registration';
            $form['is_active']=false;
            $form['scheduleForm']=false;
            foreach ($form['fields'] as $i=>$field) {
                $form['fields'][$i]=clone $field;
                $form['fields'][$i]->formId=0;
            }
            if (!empty($source['generated_form']) && advance_policy($source)) {
                $plan=wizard_policy_plan(duplicate_settings($source,$old,$start,$end,$deadline),$form);
                if (!$plan) throw new \RuntimeException('Check the original payment fields before duplicating.');
                $form=$plan['form'];
            }
            $created=\GFAPI::add_form($form);
            if (is_wp_error($created) || (int)$created<=0 || (int)$created===$old)
                throw new \RuntimeException('Could not create a separate registration form. Try a unique event name.');
            $fid=(int)$created;
            \GFAPI::update_form_property($fid,'is_active',false);
            $fresh=\GFAPI::get_form($fid);
            if (!is_array($fresh) || (int)($fresh['id']??0)!==$fid || !isset($fresh['is_active']) || $fresh['is_active'])
                throw new \RuntimeException('Could not verify that the new registration form is inactive.');
            if (!empty($source['generated_form'])) $meta['_convivia_generated_form']=$fid;
        }
        $settings=duplicate_settings($source,$fid,$start,$end,$deadline);
        unset($settings['lifecycle']);
        $meta[EVENT_META]=$settings;
        $new=wp_insert_post(wp_slash(['post_type'=>EVENT_TYPE,'post_status'=>'draft','post_title'=>$title,
            'post_author'=>get_current_user_id()]),true);
        if (is_wp_error($new) || !$new) throw new \RuntimeException('Unable to create an event draft.');
        $copy=(int)$new;
        foreach ($meta as $key=>$value)
            if (!add_post_meta($copy,$key,wp_slash($value),true))
                throw new \RuntimeException('Could not save the copied event settings.');
        if ($roles && !character_write($copy,0,$roles)) throw new \RuntimeException('Could not save the new roles.');
        return $copy;
    } catch (\Throwable $error) {
        if ($copy) wp_delete_post($copy,true);
        if ($fid) \GFAPI::delete_form($fid);
        throw $error;
    }
}
/** Only complete, validated active-entry scans can yield dashboard financial figures. */
function event_metrics(array $entries,array $settings,array $cash,int $event_id): array {
    $metrics=['registrations'=>0,'guests'=>0,'unknown_qty'=>0,'paid'=>0,'unpaid'=>0,'review'=>0,
        'online_cents'=>0,'cash_cents'=>0,'check_cents'=>0,'financial_unknown'=>0,'confirmed_guests'=>0,'pending_guests'=>0];
    $seen=[];
    foreach ($entries as $entry) {
        $id=(int)($entry['id']??0);
        if (!$id || isset($seen[$id]) || ($entry['status']??'')!=='active' || (int)($entry['form_id']??0)!==(int)$settings['form_id']) continue;
        $seen[$id]=true; $metrics['registrations']++;
        $quantity=guest_quantity($entry,$settings['mapping']);
        if ($quantity===null) $metrics['unknown_qty']++; else $metrics['guests']+=$quantity;
        $record=$cash[$id]??null;
        $advance=advance_policy($settings);
        if ($advance) {
            $reservation=reservation_state($entry,$settings,$record,$event_id);
            $metrics[$reservation==='confirmed'?'paid':($reservation==='awaiting'?'unpaid':'review')]++;
            if ($quantity!==null) $metrics[$reservation==='confirmed'?'confirmed_guests':'pending_guests']+=$quantity;
        }
        $state=$record && ((int)$record['event_id']!==$event_id || (int)($record['form_id']??0)!==(int)$settings['form_id'])?'conflict':entry_payment_state($entry,$record);
        if ($state==='cash') {
            if (!$advance) $metrics['paid']++;
            $metrics[offline_method($record)==='check'?'check_cents':'cash_cents']+=(int)$record['amount_cents'];
        } elseif ($state==='online') {
            if (!$advance) $metrics['paid']++;
            $amount=money_cents($entry['payment_amount']??null);
            if ($amount!==null && strtoupper((string)($entry['currency']??''))==='USD') $metrics['online_cents']+=$amount;
            else $metrics['financial_unknown']++;
        } elseif ($state==='unpaid') {
            if (!$advance) $metrics['unpaid']++;
        } else {
            if (!$advance) $metrics['review']++;
            // Conflicts, refunds and ambiguous online states are not treated as confirmed revenue.
            $metrics['financial_unknown']++;
        }
    }
    // Local active cash records for missing/inactive registrations are excluded from totals.
    foreach ($cash as $id=>$record) if ((int)$record['event_id']===$event_id && !isset($seen[(int)$id])) $metrics['financial_unknown']++;
    return $metrics;
}

function dashboard_cash_rows(int $event_id,int $form_id): ?array {
    global $wpdb;
    $rows=$wpdb->get_results($wpdb->prepare('SELECT * FROM '.cash_table().' WHERE active_entry IS NOT NULL AND (event_id=%d OR form_id=%d)',$event_id,$form_id),ARRAY_A);
    if (!is_array($rows) || $wpdb->last_error) return null;
    $out=[];
    foreach ($rows as $row) $out[(int)$row['entry_id']]=$row;
    return $out;
}

function dashboard_metrics(int $event_id,array $settings): array {
    $form_id=(int)$settings['form_id'];
    if (!$form_id) return ['state'=>'unconnected'];
    if (!class_exists('\GFAPI')) return ['state'=>'unavailable'];
    $form=\GFAPI::get_form($form_id);
    if (!is_array($form) || !empty($form['is_trash']) || shared_form($event_id,$form_id) || !roster_mapping_valid($settings,$form))
        return ['state'=>'invalid'];
    if (!ensure_cash_table()) return ['state'=>'unavailable'];
    // Include historical cash from this event even if its form was changed.
    $cash=dashboard_cash_rows($event_id,$form_id); $entries=mail_entries($form_id);
    if ($cash===null || $entries===null) return ['state'=>'incomplete'];
    return ['state'=>'ready']+event_metrics($entries,$settings,$cash,$event_id);
}

function metrics_message(string $state): string {
    return ['unconnected'=>__('Connect a registration form to see registrations and payments.','convivia'),
        'unavailable'=>__('Registration or payment data is unavailable.','convivia'),
        'invalid'=>__('Review the dedicated form and field mappings.','convivia'),
        'incomplete'=>__('Registration data could not be verified or exceeds 1,000 entries.','convivia')][$state]??'';
}

function capacity_info(array $settings,array $metrics): ?array {
    if ($metrics['state']!=='ready' || $metrics['unknown_qty'] || $settings['capacity']==='') return null;
    $capacity=(int)$settings['capacity'];
    if ($capacity<=0) return null;
    return ['capacity'=>$capacity,'guests'=>$metrics['guests'],'remaining'=>$capacity-$metrics['guests'],
        'percent'=>min(100,(int)round($metrics['guests']/$capacity*100))];
}

/** Read-only queue summary; do not install or modify the communication tables on dashboard. */
function dashboard_mail(int $event_id): ?array {
    if (get_option('convivia_mail_schema')!==MAIL_SCHEMA) return ['pending'=>0,'next'=>null];
    global $wpdb;
    [$campaigns,$deliveries]=mail_tables();
    $row=$wpdb->get_row($wpdb->prepare("SELECT COUNT(d.id) AS pending,MIN(c.due_at) AS next_due FROM $campaigns c JOIN $deliveries d ON c.id=d.campaign_id WHERE c.event_id=%d AND c.state='queued' AND d.state='pending'",$event_id),ARRAY_A);
    if (!is_array($row) || $wpdb->last_error) return null;
    return ['pending'=>(int)$row['pending'],'next'=>$row['next_due']?:null];
}

function dashboard_stat(string $title,string $value,string $detail=''): void {
    printf('<div class="cv-stat"><span>%s</span><strong>%s</strong>%s</div>',esc_html($title),esc_html($value),$detail!==''?'<small>'.esc_html($detail).'</small>':'');
}

function dashboard_capacity(array $settings,array $metrics): void {
    $capacity=capacity_info($settings,$metrics);
    if (!$capacity) return;
    $label=sprintf(__('%1$s of %2$s guests','convivia'),number_format_i18n($capacity['guests']),number_format_i18n($capacity['capacity']));
    $remaining=$capacity['remaining']<0?sprintf(__('%s over capacity','convivia'),number_format_i18n(abs($capacity['remaining']))):sprintf(__('%s places remaining','convivia'),number_format_i18n($capacity['remaining']));
    printf('<div class="cv-capacity"><div><strong>%s</strong><span>%s</span></div><progress aria-label="%s" value="%d" max="100"></progress></div>',
        esc_html($label),esc_html($remaining),esc_attr__('Registration capacity','convivia'),$capacity['percent']);
}

function dashboard_event_links(int $id,string $view='overview'): void {
    echo '<nav class="cv-event-nav" aria-label="Event tools">';
    foreach (['Overview'=>'overview','Registrations'=>'registrations','Attendees'=>'attendees','Characters'=>'characters','Communications'=>'communications','Event day'=>'day','Settings'=>'setup','Closeout'=>'closeout'] as $label=>$key)
        {
        $url=dashboard_view_url($id,$key);
        printf('<a href="%s"%s>%s</a>',esc_url($url),$key===$view?' class="active" aria-current="page"':'',esc_html($label));
        }
    echo '</nav>';
}
/** All administrator event tools share the same header and event navigation. */
function dashboard_event_header(int $id,string $view): void {
    $settings=event_settings($id);
    echo '<div class="cv-event-shell-header"><p class="cv-back"><a href="'.esc_url(dashboard_url()).'">Back to dashboard</a></p><div class="cv-header"><div>';
    printf('<h1>%s</h1><p>%s%s</p>',esc_html(get_the_title($id)),esc_html(dashboard_event_date($settings['start'])),$settings['location']?' / '.esc_html($settings['location']):'');
    echo '</div>';dashboard_lifecycle_badge($settings);echo '</div>';
    dashboard_event_links($id,$view);echo '</div>';
}
function dashboard_settings_section($value): string {
    return is_string($value)&&in_array($value,['general','details','tickets'],true)?$value:'general';
}
function dashboard_settings_url(int $id,string $section='general'): string {
    return add_query_arg(['page'=>'convivia','event_id'=>$id,'event_view'=>'setup','settings_section'=>dashboard_settings_section($section)],admin_url('admin.php'));
}

function dashboard_lifecycle_badge(array $settings): void {
    $status=lifecycle_status($settings);
    printf('<span class="cv-badge cv-badge-%s">%s</span>',esc_attr($status),esc_html(lifecycle_labels()[$status]));
}

function dashboard_event_card($event,array $settings): void {
    $id=(int)$event->ID; $metrics=dashboard_metrics($id,$settings); $mail=dashboard_mail($id);
    echo '<article class="cv-event-card"><div class="cv-event-heading"><div>';
    printf('<h2><a href="%s">%s</a></h2><p>%s%s</p>',esc_url(dashboard_url($id)),esc_html(get_the_title($event)),
        esc_html(dashboard_event_date($settings['start'])),$settings['location']?' / '.esc_html($settings['location']):'');
    echo '</div>'; dashboard_lifecycle_badge($settings); echo '</div>';
    if ($metrics['state']==='ready') {
        echo '<div class="cv-card-metrics">';
        dashboard_stat(__('Registrations','convivia'),number_format_i18n($metrics['registrations']));
        dashboard_stat(__('Known guests','convivia'),number_format_i18n($metrics['guests']),$metrics['unknown_qty']?__('Some quantities need review','convivia'):'');
        dashboard_stat(__('Payment unconfirmed','convivia'),number_format_i18n($metrics['unpaid']));
        echo '</div>'; dashboard_capacity($settings,$metrics);
        printf('<p class="cv-revenue"><strong>%s</strong> %s%s</p>',esc_html__('Confirmed USD subtotal:','convivia'),
            esc_html(money_label($metrics['online_cents']+$metrics['cash_cents']+$metrics['check_cents'])),
            $metrics['financial_unknown']?' / '.esc_html(sprintf(__('%d excluded or needing review','convivia'),$metrics['financial_unknown'])):'');
    } else printf('<p class="cv-data-note">%s</p>',esc_html(metrics_message($metrics['state'])));
    if ($mail && $mail['pending']) printf('<p class="cv-queue-note"><span class="dashicons dashicons-clock"></span> %s</p>',esc_html(sprintf(_n('%d email queued','%d emails queued',$mail['pending'],'convivia'),$mail['pending'])));
    printf('<div class="cv-card-footer"><a class="button button-primary" href="%s">%s</a><a href="%s">%s</a></div>',
        esc_url(dashboard_url($id)),esc_html__('Manage event','convivia'),esc_url(dashboard_settings_url($id)),esc_html__('Edit settings','convivia'));
    echo '</article>';
}

function dashboard_home(): void {
    $events=roster_events(); $now=wp_date('Y-m-d\TH:i');
    $groups=['upcoming'=>[],'past'=>[],'archived'=>[]];
    foreach ($events as $event) {
        $settings=event_settings($event->ID);
        $groups[event_bucket($settings,$now)][]=[$event,$settings];
    }
    foreach ($groups as $bucket=>&$items) {
        usort($items,static function($a,$b) use($bucket) {
            $first=event_sort_key($a[1]); $second=event_sort_key($b[1]);
            if ($first===$second) return strcasecmp($a[0]->post_title,$b[0]->post_title);
            // Undated events always appear after dated events.
            if ($first==='9999-12-31T23:59') return 1;
            if ($second==='9999-12-31T23:59') return -1;
            return $bucket==='upcoming'?strcmp($first,$second):strcmp($second,$first);
        });
    }
    unset($items);
    $bucket=is_string($_GET['view']??null) && isset($groups[$_GET['view']])?$_GET['view']:'upcoming';
    $page=isset($_GET['event_page']) && is_scalar($_GET['event_page'])?max(1,absint($_GET['event_page'])):1;
    $max=max(1,(int)ceil(count($groups[$bucket])/DASHBOARD_PAGE_SIZE)); $page=min($page,$max);
    echo '<div class="wrap cv-dashboard"><div class="cv-header"><div><h1>'.esc_html__('Convivia','convivia').'</h1><p>'.esc_html__('Parish event management','convivia').'</p></div>';
    printf('<a class="button button-primary cv-create" href="%s">%s</a></div>',esc_url(add_query_arg(['page'=>'convivia','setup'=>'1'],admin_url('admin.php'))),esc_html__('Add event','convivia'));
    if (!class_exists('\GFAPI')) echo '<div class="notice notice-warning inline"><p>'.esc_html__('Gravity Forms is not active. Event settings remain available, but registration and payment data cannot be loaded.','convivia').'</p></div>';
    echo '<div class="cv-overview">';
    dashboard_stat(__('Upcoming and planning','convivia'),number_format_i18n(count($groups['upcoming'])));
    dashboard_stat(__('Past events','convivia'),number_format_i18n(count($groups['past'])));
    dashboard_stat(__('Archived','convivia'),number_format_i18n(count($groups['archived'])));
    echo '</div><nav class="cv-tabs" aria-label="'.esc_attr__('Event views','convivia').'">';
    foreach (['upcoming'=>'Upcoming & planning','past'=>'Past','archived'=>'Archived'] as $key=>$label) {
        printf('<a href="%s" %s>%s <span>%d</span></a>',esc_url(add_query_arg('view',$key,dashboard_url())), $key===$bucket?'aria-current="page" class="active"':'',esc_html__($label,'convivia'),count($groups[$key]));
    }
    echo '</nav><div class="cv-event-grid">';
    foreach (array_slice($groups[$bucket],($page-1)*DASHBOARD_PAGE_SIZE,DASHBOARD_PAGE_SIZE) as [$event,$settings]) dashboard_event_card($event,$settings);
    if (!$groups[$bucket]) echo '<div class="cv-empty"><h2>'.esc_html__('No events in this view','convivia').'</h2><p>'.esc_html__('Create an event or choose another view.','convivia').'</p></div>';
    echo '</div>';
    if ($max>1) {
        echo '<div class="cv-pagination">';
        if ($page>1) printf('<a class="button" href="%s">%s</a>',esc_url(add_query_arg(['view'=>$bucket,'event_page'=>$page-1],dashboard_url())),esc_html__('Previous','convivia'));
        printf('<span>%s</span>',esc_html(sprintf(__('Page %d of %d','convivia'),$page,$max)));
        if ($page<$max) printf('<a class="button" href="%s">%s</a>',esc_url(add_query_arg(['view'=>$bucket,'event_page'=>$page+1],dashboard_url())),esc_html__('Next','convivia'));
        echo '</div>';
    }
    echo '<p class="cv-version">'.esc_html(sprintf(__('Convivia %s','convivia'),VERSION)).'</p></div>';
}

function dashboard_event($event): void {
    $id=(int)$event->ID;
    $view=dashboard_view($_GET['event_view']??'overview');
    // Reuse the existing screens and their permission checks; all are event-scoped.
    if($view==='registrations'){registration_screen();return;}
    if($view==='attendees'){attendees_screen($id);return;}
    if($view==='characters'){character_screen($id);return;}
    if($view==='communications'){mail_screen();return;}
    if($view==='day'){door_screen();return;}
    $settings=event_settings($id);$metrics=dashboard_metrics($id,$settings);$mail=dashboard_mail($id);
    $facts=workspace_snapshot($id,$settings,$metrics,$mail);$now=wp_date('Y-m-d\TH:i');
    echo '<div class="wrap cv-dashboard cv-event-workspace">';
    dashboard_event_header($id,$view);
    if (isset($_GET['saved'])) echo '<div class="notice notice-success inline"><p>Event status updated.</p></div>';
    if ($view==='setup') {
        $section=dashboard_settings_section($_GET['settings_section']??'general');
        echo '<nav class="nav-tab-wrapper cv-settings-tabs" aria-label="Event settings">';
        foreach(['general'=>'Registration & event settings','details'=>'Edit event details','tickets'=>'Ticket design'] as $key=>$label)
            printf('<a class="nav-tab%s" %s href="%s">%s</a>',$section===$key?' nav-tab-active':'',$section===$key?'aria-current="page"':'',esc_url(dashboard_settings_url($id,$key)),esc_html($label));
        echo '</nav>';
        if($section==='tickets'){
            $notice=$_GET['ticket_notice']??'';
            if($notice==='saved')echo '<div class="notice notice-success inline"><p>Ticket design saved.</p></div>';
            elseif($notice==='error')admin_error_dialog('Ticket design could not be saved. Review text, colors and images.');
            ticket_design_panel($id);
        } elseif($section==='details'){
            if (isset($_GET['duplicated'])) echo '<div class="notice notice-success inline"><p>Planning draft created with no registrations. Review the dates, email wording and ticket artwork. Set a new registration URL and check form notifications and payment feeds before opening registration.</p></div>';
            dashboard_event_details_editor($event);
        } else dashboard_event_setup($id,$settings,$facts);
    } elseif ($view==='closeout') {
        workspace_closeout_panel($id,$settings,$facts,$now);
        dashboard_payment_details($metrics,true);
    } else {
        dashboard_event_overview($id,$settings,$facts,$now);
    }
    echo '</div>';
}
function dashboard_event_overview(int $id,array $settings,array $facts,string $now): void {
    $m=$facts['metrics'];$mail=$facts['mail'];$ready=$m['state']==='ready';$advance=advance_policy($settings);$free=money_cents($settings['fee'])===0;
    $value=static fn(string $key)=>$ready?number_format_i18n($m[$key]):'Unavailable';
    echo '<div class="cv-event-kpis" aria-label="Event totals">';
    dashboard_stat('Registered guests',$value('guests'),$ready?$value('registrations').' registrations'.($m['unknown_qty']?' / some quantities unknown':''):'');
    if ($advance) dashboard_stat('Confirmed seats',$value('confirmed_guests'),$ready?$value('pending_guests').' provisional seats':'');
    else dashboard_stat('Recorded arrivals',$facts['attendance']!==null?number_format_i18n($facts['attendance']['arrived']):'Unavailable',$facts['attendance'] && $facts['attendance']['review']?'Attendance needs review':'');
    dashboard_stat('Confirmed payments',$ready?money_label($m['online_cents']+$m['cash_cents']+$m['check_cents']):'Unavailable','Active registration records');
    if ($free) dashboard_stat('Payment exceptions',$value('review'),'Free event');
    else dashboard_stat('Payments not confirmed',$ready?number_format_i18n($m['unpaid']+$m['review']):'Unavailable',$ready?$value('unpaid').' unpaid / '.$value('review').' need review':'');
    echo '</div>';
    if (!$ready) printf('<p class="cv-warning">%s</p>',esc_html(metrics_message($m['state'])));
    elseif ($m['financial_unknown']) printf('<p class="cv-warning">%s <a href="%s">Review registrations</a></p>',esc_html(sprintf('%d payment records excluded or requiring review.',$m['financial_unknown'])),esc_url(roster_url($id)));
    workspace_panel($id,$settings,$facts,$now);
    echo '<div class="cv-overview-grid"><section class="cv-panel cv-information-card"><div class="cv-card-heading"><h2>Registration</h2>';
    printf('<span class="cv-step-badge %s">%s</span></div>',$facts['form']==='active'?'cv-step-done':'',esc_html(['active'=>'Form open','inactive'=>'Form closed','unconnected'=>'Not connected','invalid'=>'Needs review','unavailable'=>'Unavailable'][$facts['form']]??'Unavailable'));
    if ($ready) {
        dashboard_capacity($settings,$m);
        if ($m['unknown_qty']) echo '<p>Capacity is unavailable until invalid quantities are corrected.</p>';
        if ($advance && $m['pending_guests']) echo '<p>Provisional seats are not confirmed until full payment is recorded.</p>';
    }
    echo '<div class="cv-card-links">';
    printf('<a class="button" href="%s">Manage registrations</a>',esc_url(roster_url($id)));
    if ($advance && $ready && $m['unpaid']) printf('<a class="button" href="%s">Review unpaid</a>',esc_url(add_query_arg('payment_view','outstanding',roster_url($id))));
    if ($settings['registration_url']) printf('<a href="%s" target="_blank" rel="noopener noreferrer">Public registration page</a>',esc_url($settings['registration_url']));
    else echo '<span>No public registration URL saved.</span>';
    echo '</div></section><section class="cv-panel cv-information-card"><div class="cv-card-heading"><h2>Communications</h2></div>';
    if ($mail===null) echo '<p>Queue status unavailable.</p>';
    elseif (!$mail['pending']) echo '<p>No scheduled emails pending.</p>';
    else {
        printf('<p><strong>%s pending recipients</strong></p>',esc_html(number_format_i18n($mail['pending'])));
        if ($mail['next']) printf('<p>Next due: %s</p>',esc_html(get_date_from_gmt($mail['next'],get_option('date_format').' '.get_option('time_format'))));
    }
    printf('<div class="cv-card-links"><a class="button" href="%s">Manage communications</a></div></section></div>',esc_url(mail_url($id)));
    dashboard_payment_details($m,false);
}
function dashboard_payment_details(array $metrics,bool $open): void {
    $total=$metrics['state']==='ready'?money_label($metrics['online_cents']+$metrics['cash_cents']+$metrics['check_cents']):__('Unavailable','convivia');
    printf('<details class="cv-panel cv-payment-details"%s><summary>%s <strong class="cv-payment-total">%s: %s</strong></summary>',$open?' open':'',esc_html__('Payment breakdown','convivia'),esc_html__('Total confirmed','convivia'),esc_html($total));
    if ($metrics['state']==='ready') {
        echo '<div class="cv-payment-breakdown">';
        foreach (['Online'=>'online_cents','Cash'=>'cash_cents','Check'=>'check_cents'] as $label=>$key) dashboard_stat($label,money_label($metrics[$key]));
        echo '</div><p class="description">Active registrations only; excludes refunded, ambiguous, conflicting, non-USD and unmatched records. Not a bank reconciliation.</p>';
        if ($metrics['financial_unknown']) printf('<p class="cv-warning">%s</p>',esc_html(sprintf('%d payment records excluded or requiring review.',$metrics['financial_unknown'])));
    } else printf('<p>%s</p>',esc_html(metrics_message($metrics['state'])));
    echo '</details>';
}
function dashboard_event_setup(int $id,array $settings,array $facts): void {
    echo '<div class="cv-setup-layout">';
    if (empty($settings['generated_form'])) workspace_manual_panel($id,$settings,$facts);
    else wizard_event_panel($id,$settings);
    echo '<div class="cv-setup-sidebar">';
    echo '<section class="cv-panel"><h2>'.esc_html__('Event details','convivia').'</h2><dl class="cv-details">';
    foreach (['Starts'=>dashboard_event_date($settings['start']),'Ends'=>$settings['end']?dashboard_event_date($settings['end']):__('Not set','convivia'),
        'Location'=>$settings['location']?:__('Not set','convivia'),'Capacity'=>$settings['capacity']?:__('Not set','convivia'),
        'Fee per guest'=>$settings['fee']!=='' && money_cents($settings['fee'])!==null?money_label(money_cents($settings['fee'])):__('Not set','convivia'),
        'Registration form'=>$settings['form_id']?'#'.$settings['form_id']:__('Not connected','convivia')] as $label=>$value)
        printf('<dt>%s</dt><dd>%s</dd>',esc_html__($label,'convivia'),esc_html($value));
    echo '</dl>';
    if ($settings['registration_url']) printf('<p><a href="%s" target="_blank" rel="noopener noreferrer">%s</a></p>',esc_url($settings['registration_url']),esc_html__('Open public registration page','convivia'));
    printf('<p><a class="button" href="%s">Edit event details</a></p></section>',esc_url(dashboard_settings_url($id,'details')));
    printf('<section class="cv-panel"><h2>Admission tickets</h2><p>Customize the printable PDF attached to the welcome email.</p><a class="button" href="%s">Design tickets</a></section>',esc_url(dashboard_settings_url($id,'tickets')));
    workspace_character_mode_panel($id,$facts);
    echo '<section id="cv-event-status" class="cv-panel cv-management cv-workspace-extra"><h2>'.esc_html__('Event management','convivia').'</h2>';
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="convivia_lifecycle"><input type="hidden" name="event_id" value="'.esc_attr($id).'">';
    wp_nonce_field('convivia_lifecycle_'.$id);
    echo '<label for="cv-lifecycle">'.esc_html__('Status','convivia').'</label> <select id="cv-lifecycle" name="lifecycle">';
    foreach (lifecycle_labels() as $key=>$label) printf('<option value="%s"%s>%s</option>',esc_attr($key),selected(lifecycle_status($settings),$key,false),esc_html($label));
    echo '</select> <button class="button">'.esc_html__('Save status','convivia').'</button><p class="description">'.esc_html__('Changing this status manually does not open or close a form or stop queued email. Use the registration panel to change a generated form\'s availability.','convivia').'</p></form>';
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="convivia_duplicate"><input type="hidden" name="event_id" value="'.esc_attr($id).'">';
    wp_nonce_field('convivia_duplicate_'.$id);
    ?>
    <h3>Duplicate event</h3>
    <p>Start a planning draft with the same settings, email templates, ticket design and unassigned roles. Registrations, payments, check-ins, paired devices and mail history stay here.</p>
    <?php if ($settings['form_id']) { ?><p>A separate inactive registration form will be created. Review its dates, notifications, payment feeds and public link before opening registration.</p><?php } ?>
    <p><label>New event name<br><input class="widefat" type="text" name="copy_title" required value="<?php echo esc_attr(get_the_title($id).' (Copy)'); ?>"></label></p>
    <p>New dates (<?php echo esc_html(wp_timezone_string()); ?>)</p>
    <p><label>Start <input type="datetime-local" name="copy_start" <?php if (advance_policy($settings)) echo 'required'; ?>></label></p>
    <p><label>End <input type="datetime-local" name="copy_end"></label></p>
    <?php if (advance_policy($settings)) { ?><p><label>Payment deadline <input type="datetime-local" name="copy_deadline" required></label></p><?php } ?>
    <button class="button button-primary">Duplicate as new event</button></form></section>
    <?php
    echo '</div></div>';
} 

function dashboard(): void {
    if (!current_user_can('manage_options')) wp_die(esc_html__('Access denied.','convivia'),'', ['response'=>403]);
    if (isset($_GET['setup']) && $_GET['setup']==='1') {render_event_setup();return;}
    $id=isset($_GET['event_id']) && is_scalar($_GET['event_id'])?absint($_GET['event_id']):0;
    if (!$id) { dashboard_home();return; }
    $event=roster_event($id);
    if (!$event) wp_die(esc_html__('Event not found.','convivia'),'', ['response'=>404]);
    dashboard_event($event);
}

add_action('admin_enqueue_scripts',function(){
    if (isset($_GET['page']) && in_array($_GET['page'],['convivia','convivia-characters','convivia-communications','convivia-registrations','convivia-event-day'],true) && (current_user_can('manage_options') || current_user_can('convivia_check_in')))
        wp_enqueue_style('convivia-dashboard',plugins_url('dashboard.css',__FILE__),[],VERSION);
});

add_filter('post_row_actions',function($actions,$post){
    if ($post->post_type===EVENT_TYPE && current_user_can('manage_options'))
        $actions=['convivia_manage'=>'<a href="'.esc_url(dashboard_url($post->ID)).'">'.esc_html__('Manage event','convivia').'</a>']+$actions;
    return $actions;
},10,2);

add_action('add_meta_boxes_'.EVENT_TYPE,function(){
    add_meta_box('convivia-overview',__('Event overview','convivia'),static function($post){
        printf('<p><a class="button button-primary" href="%s">%s</a></p>',esc_url(dashboard_url($post->ID)),esc_html__('Manage event','convivia'));
    },EVENT_TYPE,'side','high');
});

add_action('admin_post_convivia_lifecycle',function(){
    if (!current_user_can('manage_options')) wp_die(esc_html__('Access denied.','convivia'),'', ['response'=>403]);
    $id=absint(door_post('event_id')); check_admin_referer('convivia_lifecycle_'.$id);
    $status=door_post('lifecycle');
    if (!roster_event($id) || !isset(lifecycle_labels()[$status])) admin_action_error(__('Invalid event or status.','convivia'),$id);
    // Separate metadata prevents a stale event editor overwriting lifecycle changes.
    $changed=update_post_meta($id,'_convivia_lifecycle',$status);
    if (!$changed && get_post_meta($id,'_convivia_lifecycle',true)!==$status) admin_action_error(__('Status could not be saved.','convivia'),$id);
    wp_safe_redirect(add_query_arg('saved','1',dashboard_view_url($id,'setup'))); exit;
});

add_action('admin_post_convivia_duplicate',function(){
    if (!current_user_can('manage_options')) wp_die(esc_html__('Access denied.','convivia'),'', ['response'=>403]);
    $id=absint(door_post('event_id')); check_admin_referer('convivia_duplicate_'.$id);
    $event=roster_event($id);
    if (!$event) admin_action_error(__('Event not found.','convivia'),$id);
    try {
        $copy=duplicate_event_draft($id,sanitize_text_field(door_post('copy_title')),door_post('copy_start'),door_post('copy_end'),door_post('copy_deadline'));
    } catch (\Throwable $e) {
        admin_action_error($e instanceof \RuntimeException?$e->getMessage():'Unable to duplicate this event. Check the registration form and try again.',$id,false,'cv-event-status');
        return;
    }
    wp_safe_redirect(add_query_arg('duplicated','1',dashboard_settings_url($copy,'details')),303); exit;
});

