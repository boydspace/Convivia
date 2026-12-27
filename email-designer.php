<?php
namespace Convivia\Design;

defined('ABSPATH') || exit;

const EMAIL_DESIGN='convivia_email_design';
const EMAIL_FONTS=['clean'=>'Arial, Helvetica, sans-serif','classic'=>'Georgia, serif','modern'=>'Verdana, sans-serif'];
const EMAIL_PRESETS=[
    'Parish classic'=>['header'=>'#203451','accent'=>'#433da1','canvas'=>'#edf0f7','ink'=>'#203451','font'=>'clean','align'=>'center','radius'=>10],
    'Celebration'=>['header'=>'#65263f','accent'=>'#88304e','canvas'=>'#f6f1e9','ink'=>'#392933','font'=>'classic','align'=>'left','radius'=>2],
    'Simple light'=>['header'=>'#ffffff','accent'=>'#294d92','canvas'=>'#f3f5fa','ink'=>'#202e46','font'=>'modern','align'=>'left','radius'=>6],
];
function email_defaults() {
    return EMAIL_PRESETS['Parish classic']+[
        'enabled'=>false,'title'=>'[parish]','subtitle'=>'[event]','logo'=>'none',
        'image'=>0,'banner'=>0,'size'=>16,'width'=>600,'padding'=>28,
        'footer'=>"Thank you for joining us.\n[parish]",'website'=>true,
    ];
}

function email_design(array $input) {
    $d=email_defaults();
    foreach ($d as $k=>$default) {
        if (!array_key_exists($k,$input)) continue;
        $v=$input[$k];
        require_valid(is_scalar($v),'Invalid design value.');
        if (is_bool($default)) $d[$k]=!empty($v);
        elseif (is_int($default)) $d[$k]=absint($v);
        elseif ($default[0]==='#') {
            require_valid(preg_match('/^#[0-9a-f]{6}$/iD',$v),'Choose a valid color.');
            $d[$k]=(string)$v;
        } else {
            $d[$k]=$k==='footer'?sanitize_textarea_field($v):sanitize_text_field($v);
            require_valid(strlen($d[$k])<=1200,'Shorten the header or footer text.');
        }
    }
    foreach (['font'=>array_keys(EMAIL_FONTS),'align'=>['left','center'],'logo'=>['parish','custom','none']] as $k=>$values)
        require_valid(in_array($d[$k],$values,true),'Choose a listed design option.');
    foreach (['size'=>[14,22],'width'=>[480,720],'padding'=>[12,44],'radius'=>[0,24]] as $k=>[$min,$max])
        require_valid($d[$k]>=$min && $d[$k]<=$max,'Choose a value within the displayed range.');
    return $d;
}

// Pick the higher contrast text color for a solid header or button.
function email_contrast($hex) {
    $l=0;
    foreach ([.2126,.7152,.0722] as $i=>$weight) {
        $v=hexdec(substr($hex,1+2*$i,2))/255;
        $l+=$weight*($v<=.04045?$v/12.92:(($v+.055)/1.055)**2.4);
    }
    return $l>.179?'#000000':'#ffffff';
}

function email_art($id,$size) {
    if (!$id || get_post_status($id)!=='publish' || !wp_attachment_is_image($id)) return '';
    return wp_get_attachment_image_url($id,$size)?:'';
}

function email_plain_markup($body,$d) {
    $lines=preg_split('/\R/u',$body)?:[$body];
    foreach ($lines as &$line) {
        $url=trim($line);
        $line=htmlspecialchars($line,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        if (!preg_match('~^https?://[^\s<>"\x27]+$~iD',$url)) continue;
        $href=esc_url($url,['http','https']);
        if (!$href) continue;
        if (wp_parse_url($url,PHP_URL_HOST)===wp_parse_url(home_url('/'),PHP_URL_HOST)) {
            $label='Open link';
            $line='<a href="'.$href.'" style="display:inline-block;background-color:'.$d['accent'].';color:'.email_contrast($d['accent']).';padding:12px 20px;border-radius:'.$d['radius'].'px;font-weight:bold;text-decoration:none">'.$label.'</a>';
        } else $line='<a style="color:inherit;text-decoration:underline" href="'.$href.'">'.$line.'</a>';
    }
    return implode("<br>\n",$lines);
}

function email_layout($d,$body,$event) {
    $tokens=['[event]'=>wp_specialchars_decode(get_the_title($event),ENT_QUOTES),'[parish]'=>get_bloginfo('name'),'[website]'=>home_url('/')];
    $title=strtr($d['title'],$tokens);
    $subtitle=strtr($d['subtitle'],$tokens);
    $footer=strtr($d['footer'],$tokens);
    $logo=match($d['logo']) {
        'parish'=>email_art((int)get_theme_mod('custom_logo'),'medium'),
        'custom'=>email_art($d['image'],'medium'),
        default=>'',
    };
    $banner=email_art($d['banner'],'large');
    $fg=email_contrast($d['header']);
    $font=EMAIL_FONTS[$d['font']];
    $table='role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%"';
    $head='';
    if ($logo) $head.='<img src="'.esc_url($logo).'" alt="" width="72" style="width:72px;max-width:100%;height:auto;border-radius:10px">';
    if ($title!=='') $head.='<div style="padding-top:8px;font-size:24px;line-height:1.3;font-weight:bold">'.esc_html($title).'</div>';
    if ($subtitle!=='') $head.='<div style="padding-top:5px;font-size:14px">'.esc_html($subtitle).'</div>';
    $out='<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head><body style="margin:0;padding:0">';
    $out.='<table '.$table.' bgcolor="'.$d['canvas'].'"><tr><td align="center" style="padding:20px 10px">';
    $out.='<table '.$table.' bgcolor="#ffffff" style="max-width:'.$d['width'].'px;font-family:'.$font.';border-radius:'.$d['radius'].'px;overflow:hidden">';
    if ($head!=='') $out.='<tr><td align="'.$d['align'].'" bgcolor="'.$d['header'].'" style="padding:22px;color:'.$fg.';overflow-wrap:anywhere">'.$head.'</td></tr>';
    if ($banner) $out.='<tr><td><img alt="" src="'.esc_url($banner).'" width="'.$d['width'].'" style="display:block;width:100%;height:auto"></td></tr>';
    $out.='<tr><td style="padding:'.$d['padding'].'px;color:'.$d['ink'].';font-size:'.$d['size'].'px;line-height:1.6;overflow-wrap:anywhere;word-break:break-word">'.email_plain_markup($body,$d).'</td></tr>';
    $bottom=nl2br(esc_html($footer));
    if ($d['website']) $bottom.='<div style="padding-top:8px"><a href="'.esc_url(home_url('/')).'" style="color:'.$d['ink'].'">Visit our parish website</a></div>';
    if ($bottom!=='') $out.='<tr><td align="'.$d['align'].'" style="padding:20px;border-top:1px solid #dfdfdf;font-size:14px;line-height:1.6;color:'.$d['ink'].'">'.$bottom.'</td></tr>';
    $out.='</table></td></tr></table></body></html>';
    $plain=$body;
    return [$out,trim("$title\n$subtitle\n\n$plain\n\n$footer".($d['website']?"\n".home_url('/'):""))];
}

// Keep the last custom layout when switching an event back to the shared design.
function saved(int $event): array {
    $value=$event ? get_post_meta($event,'_convivia_email_design',true) : get_option(EMAIL_DESIGN,[]);
    return is_array($value)?$value:[];
}

function effective(int $event): array {
    $local=saved($event);
    return match($local['mode']??'inherit') {
        'custom'=>$local['design']??[],
        'plain'=>[],
        default=>saved(0),
    };
}

function send(int $event,$to,$subject,$body,$headers,$attachments=[],$preview=null) {
    try {
        $settings=$preview??effective($event);
        if (!empty($settings['enabled'])) [$markup,$plain]=email_layout(email_design($settings),$body,$event);
    } catch (\Throwable $error) {
        if ($preview!==null) throw $error;
    }
    if (!isset($markup)) return wp_mail($to,$subject,$body,$headers,$attachments);
    $other=['Content-Type: text/html; charset=UTF-8'];
    $used=null;
    $alternative=static function($mailer) use ($markup,$plain,&$used) {
        if ($mailer->Body===$markup && $mailer->AltBody==='') {
            $mailer->AltBody=$plain;
            $used=$mailer;
        }
    };
    add_action('phpmailer_init',$alternative);
    try { return wp_mail($to,$subject,$markup,$other,$attachments); }
    finally {
        remove_action('phpmailer_init',$alternative);
        if ($used && $used->AltBody===$plain) $used->AltBody='';
    }
}

function require_valid($valid,$message) {
    if (!$valid) throw new \InvalidArgumentException($message);
}

function field($key) {
    return isset($_POST[$key]) && is_string($_POST[$key]) ? sanitize_text_field(wp_unslash($_POST[$key])) : '';
}

function hidden($key,$value) {
    echo '<input type="hidden" name="'.esc_attr($key).'" value="'.esc_attr($value).'">';
}

function input($label,$key,$value) {
    echo '<label>'.esc_html($label).'<input type="text" name="'.esc_attr($key).'" value="'.esc_attr($value).'"></label>';
}

function dropdown($key,$options,$value) {
    echo '<select name="'.esc_attr($key).'">';
    foreach ($options as $id=>$label)
        echo '<option value="'.esc_attr($id).'" '.selected($value,$id,false).'>'.esc_html($label).'</option>';
    echo '</select>';
}

function samples(): array {
    $types=[];
    foreach (\Convivia\workflow_mail_types() as $key=>$row) $types[$key]=$row[0];
    foreach (\Convivia\mail_presets() as $key=>$row) if ($key!=='custom') $types[$key]=$row[0].' (manual)';
    return $types;
}

function sample(int $event,string $key): array {
    $settings=\Convivia\event_settings($event);
    $title=get_the_title($event);
    if (isset(\Convivia\workflow_mail_types()[$key])) {
        $config=\Convivia\workflow_mail_config($event,$key,$settings);
        return \Convivia\workflow_mail_sample($key,$settings,$title,$config);
    }
    [, $subject,$body]=\Convivia\mail_presets()[$key];
    $tags=\Convivia\workflow_mail_tags($settings,$title,'Alex');
    return [\Convivia\mail_render($subject,$tags),\Convivia\mail_render($body,$tags)];
}

add_action('admin_enqueue_scripts',function(){
    if (!current_user_can('manage_options') || !in_array($_GET['page']??'',['convivia','convivia-communications'],true)
        || ($_GET['mail_tab']??'')!=='designer') return;
    wp_enqueue_media();
    wp_enqueue_style('convivia-designer',plugins_url('email-designer.css',__FILE__),['convivia-dashboard'],filemtime(__DIR__.'/email-designer.css'));
    wp_enqueue_script('convivia-designer',plugins_url('email-designer.js',__FILE__),[],filemtime(__DIR__.'/email-designer.js'),true);
});

// Copy only the active visual settings. Resolve [event] later for the destination.
function copy_design(int $source,int $destination): array {
    require_valid($source>0 && $source!==$destination && \Convivia\roster_event($source),'Choose another available event.');
    $saved=effective($source);
    require_valid(!empty($saved['enabled']),'That event now uses plain text. Select another event.');
    $design=email_design($saved);
    $thumbs=[];
    if ($design['logo']!=='custom') $design['image']=0;
    foreach (['image','banner'] as $key) {
        $id=$design[$key];
        if (!$id) continue;
        require_valid(current_user_can('read_post',$id) && email_art($id,'medium'),'A source image is unavailable. Update the original design first.');
        $thumbs[$key]=email_art($id,'thumbnail');
    }
    return ['design'=>$design,'thumbs'=>$thumbs];
}

function nonce_key($event,$scope) {
    return 'convivia_email_design_'.$event.'_'.$scope;
}

add_action('wp_ajax_convivia_email_design',function(){
    $event=absint(field('event'));
    $scope=field('scope');
    if (!current_user_can('manage_options') || !$event || !in_array($scope,['default','event'],true) || !check_ajax_referer(nonce_key($event,$scope),'nonce',false) || !\Convivia\roster_event($event))
        wp_send_json_error('Sign in as a WordPress administrator and reload the designer.',403);
    try {
        $op=field('mode');
        if ($op==='copy') {
            require_valid($scope==='event' && ctype_digit(field('source')),'Choose a source event.');
            wp_send_json_success(copy_design((int)field('source'),$event));
        }
        require_valid(in_array($op,['preview','save','test'],true),'Unknown action.');
        $input=wp_unslash($_POST['design']??null);
        require_valid(is_array($input) && !array_diff_key(email_defaults(),$input),'Incomplete design. Reload this page.');
        $d=email_design($input);
        $mode=field('style');
        $global=$scope==='default';
        require_valid($global || in_array($mode,['inherit','custom','plain'],true),'Choose an email style.');
        $target=$global?0:$event;
        $old=saved($target);
        $editing=$global || $mode==='custom';
        if (!$global) {
            $d['enabled']=true;
            if (!$editing) $d=$mode==='inherit'?saved(0):[];
        }
        if ($editing) foreach (['image','banner'] as $field) {
            if (!$d[$field]) continue;
            require_valid(current_user_can('read_post',$d[$field]) && email_art($d[$field],'medium'),'Choose a published Media Library image.');
        }
        if ($editing && ($op==='test' || ($op==='save' && $d['enabled']))) {
            require_valid($d['logo']!=='custom' || $d['image'],'Choose your custom logo.');
            require_valid($d['logo']!=='parish' || email_art((int)get_theme_mod('custom_logo'),'medium'),'Set a site logo in WordPress or choose another logo.');
        }
        if ($op==='save') {
            require_valid(field('revision')===md5(serialize($old)),'The design changed. Reload before saving.');
            $next=$global?$d:['mode'=>$mode,'design'=>$editing?$d:($old['design']??[])];
            if ($old!==$next) {
                require_valid($global?update_option(EMAIL_DESIGN,$next,false):update_post_meta($event,'_convivia_email_design',wp_slash($next)),'Could not save the design.');
            }
            wp_send_json_success(['revision'=>md5(serialize($next)),'message'=>$global?'Convivia default saved.':'Email settings saved for this event.']);
        }
        $key=field('sample');
        require_valid(isset(samples()[$key]),'Choose an email.');
        [$subject,$body]=sample($event,$key);
        if ($global) $d['enabled']=true; // Preview before enabling the default.
        if ($op==='test') {
            $to=wp_get_current_user()->user_email;
            $limit='convivia_test_mail_'.get_current_user_id();
            require_valid(is_email($to) && \Convivia\mail_subject_valid('[TEST] '.$subject) && strlen($body)<=20000,'Check your account email and message.');
            require_valid(!get_transient($limit) && set_transient($limit,1,30),'Wait 30 seconds between tests.');
            require_valid(send($event,$to,'[TEST] '.$subject,"Sample only. No registration, payment or ticket was issued.\n\n".$body,['Content-Type: text/plain; charset=UTF-8'],[],$d),'Test failed. Check your mail settings.');
            wp_send_json_success(['message'=>'WordPress accepted the test email for '.$to.'.']);
        }
        $markup=empty($d['enabled'])?'<pre style="white-space:pre-wrap;overflow-wrap:anywhere">'.esc_html($body).'</pre>':email_layout(email_design($d),$body,$event)[0];
        wp_send_json_success(['subject'=>$subject,'html'=>$markup]);
    } catch (\InvalidArgumentException $e) {
        wp_send_json_error($e->getMessage(),400);
    }
});

function screen(int $event) {
    if (!current_user_can('manage_options')) return;
    $global=($_GET['design_scope']??'')==='default';
    $scope=$global?'default':'event';
    $saved=saved($global?0:$event);
    $base=saved(0);
    $d=email_design($global?$base:(($saved['design']??[])?:$base));
    $samples=samples();
    $url=\Convivia\mail_url($event,'designer');
    $config=['url'=>admin_url('admin-ajax.php'),'nonce'=>wp_create_nonce(nonce_key($event,$scope)),
        'event'=>$event,'scope'=>$scope,
        'revision'=>md5(serialize($saved)),'presets'=>EMAIL_PRESETS,'defaults'=>email_defaults()];
    ?>
    <section class="cvd-design" data-convivia-design="<?php echo esc_attr(wp_json_encode($config)); ?>">
        <h2>Email Template Designer</h2>
        <p><strong><?php echo $global?'Convivia default':esc_html(get_the_title($event)); ?></strong> &nbsp; <a href="<?php echo esc_url($global?$url:add_query_arg('design_scope','default',$url)); ?>"><?php echo $global?'Back to event design':'Edit Convivia default'; ?></a></p>
        <p><?php echo $global?'Changes affect every event using the default. Previewing with '.esc_html(get_the_title($event)).'.':'Changes here affect only this event. Choose a custom design to edit its colors and images.'; ?></p>
        <form class="cvd-design-grid" method="post">
            <div class="cvd-design-tools">
                <?php if (!$global) { ?>
                <label>Email style<?php dropdown('style',['inherit'=>'Convivia default ('.(!empty($base['enabled'])?'styled':'plain text').')','custom'=>'Custom design for this event','plain'=>'Plain text'], $saved['mode']??'inherit'); ?></label>
                <?php } ?>
                <?php if (!$global) {
                    $sources=[''=>'Choose another event'];
                    foreach (\Convivia\roster_events() as $other) {
                        $id=(int)$other->ID;
                        if ($id===$event || empty(effective($id)['enabled'])) continue;
                        $date=substr(\Convivia\event_settings($id)['start']??'',0,10);
                        $sources[$id]=(get_the_title($id)?:'Untitled event').($date?' · '.$date:'').' (#'.$id.')';
                    } ?>
                    <div class="cvd-copy">
                        <?php if (count($sources)>1) { ?>
                            <label>Copy design from<?php dropdown('source',$sources,''); ?></label>
                            <button type="button" class="button" data-copy-design>Copy design</button>
                            <p>Preview another event’s design with this event’s wording. Save to make it your own.</p>
                        <?php } else { ?>
                            <p>You can copy a design here once another event uses styled emails.</p>
                        <?php } ?>
                    </div>
                <?php } ?>
                <div data-editor>
                <label <?php if (!$global) echo 'hidden'; ?>><input type="checkbox" name="enabled" <?php checked($d['enabled']); ?>> Enable the shared design</label>
                <p>Check for other email styling plugins to avoid duplicate layouts.</p>
                <h3>Starting designs</h3>
                <div class="cvd-presets">
                <?php foreach (EMAIL_PRESETS as $label=>$preset) {
                    echo '<button type="button" data-preset="'.esc_attr($label).'"><span style="background:'.$preset['header'].';border-bottom:5px solid '.$preset['accent'].'"></span>'.esc_html($label).'</button>';
                } ?>
                </div>
                <details open><summary>Header &amp; images</summary>
                    <?php input('Heading','title',$d['title']); input('Subtitle','subtitle',$d['subtitle']); ?>
                    <label>Logo<?php dropdown('logo',['parish'=>'WordPress site logo','custom'=>'Media Library','none'=>'No logo'],$d['logo']); ?></label>
                    <?php foreach (['image'=>'logo','banner'=>'banner'] as $field=>$label) {
                        echo '<div class="cvd-art" data-art="'.$field.'">';
                        hidden($field,$d[$field]);
                        $thumb=email_art($d[$field],'thumbnail');
                        echo '<img alt="" '.($thumb?'src="'.esc_url($thumb).'"':'hidden').'><button class="button" type="button" data-pick-art>Choose '.$label.'</button><button type="button" class="button" data-clear-art>Remove</button></div>';
                    } ?>
                    <label>Header &amp; footer alignment<?php dropdown('align',['center'=>'Center','left'=>'Left'],$d['align']); ?></label>
                </details>
                <details><summary>Colors &amp; typography</summary>
                    <?php foreach (['header'=>'Header','canvas'=>'Background','ink'=>'Body text','accent'=>'Link buttons'] as $k=>$label)
                        echo '<label class="cvd-swatch">'.esc_html($label).'<input type="color" name="'.$k.'" value="'.esc_attr($d[$k]).'"></label>'; ?>
                    <label>Font<?php dropdown('font',['clean'=>'Arial','classic'=>'Georgia','modern'=>'Verdana'],$d['font']); ?></label>
                    <p>Header and button text automatically switch between black and white for contrast.</p>
                </details>
                <details><summary>Size &amp; spacing</summary>
                    <?php foreach (['size'=>['Text',14,22],'width'=>['Email width',480,720],'padding'=>['Body padding',12,44],'radius'=>['Rounded corners',0,24]] as $k=>[$label,$min,$max])
                        echo '<label>'.$label.' <output>'.$d[$k].' px</output><input type="range" name="'.$k.'" min="'.$min.'" max="'.$max.'" value="'.$d[$k].'"></label>'; ?>
                </details>
                <details><summary>Footer</summary>
                    <label>Footer text<textarea name="footer" rows="4"><?php echo esc_textarea($d['footer']); ?></textarea></label>
                    <label><input type="checkbox" name="website" <?php checked($d['website']); ?>> Link to the parish website</label>
                </details>
                <p>Use [event], [parish] or [website] in the heading, subtitle or footer.</p>
                </div>
                <div class="line"><button class="button button-primary" type="submit">Save design</button>
                <button type="button" class="button" data-restore-design>Restore defaults</button></div>
            </div>
            <div class="cvd-design-preview">
                <label>Preview with sample information<?php dropdown('sample',$samples,'attendee_welcome'); ?></label>
                <div class="line"><button class="button" type="button" data-width="desktop" aria-pressed="true">Desktop</button>
                <button class="button" type="button" data-width="mobile" aria-pressed="false">Mobile</button>
                <button class="button" type="button" data-test-design>Send test to myself</button></div>
                <small>Tests use sample details without ticket attachments and go to <?php echo esc_html(wp_get_current_user()->user_email); ?>.</small>
                <div role="status" aria-live="polite"></div>
                <div class="cvd-subject"></div>
                <iframe sandbox title="Sample email preview" referrerpolicy="no-referrer"></iframe>
            </div>
        </form>
    </section>
    <?php
}
