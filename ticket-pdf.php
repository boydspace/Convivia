<?php
namespace Convivia;
defined('ABSPATH') || exit;

/*
 * Fixed version 5-L QR encoder adapted from Project Nayuki (MIT).
 * Copyright (c) Project Nayuki. https://www.nayuki.io/page/qr-code-generator-library
 * Permission is hereby granted, free of charge, to any person obtaining a copy of
 * this software and associated documentation files (the "Software"), to deal in
 * the Software without restriction, including without limitation the rights to
 * use, copy, modify, merge, publish, distribute, sublicense, and/or sell copies
 * of the Software, and to permit persons to whom the Software is furnished to
 * do so, subject to inclusion of this copyright and permission notice.
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO MERCHANTABILITY, FITNESS FOR A PARTICULAR
 * PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE AUTHORS OR COPYRIGHT HOLDERS
 * BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER LIABILITY ARISING FROM THE SOFTWARE
 * OR THE USE OR OTHER DEALINGS IN THE SOFTWARE.
 */
function ticket_qr_multiply(int $x,int $y): int {
    $z=0;for($i=7;$i>=0;$i--){$z=($z<<1)^(($z>>7)*0x11D);$z^=(($y>>$i)&1)*$x;}return $z;
}
function ticket_qr_matrix(string $code): array {
    if (strlen($code)>106) throw new \InvalidArgumentException('Ticket code too long.');
    $bits='0100'.str_pad(decbin(strlen($code)),8,'0',STR_PAD_LEFT);
    foreach(str_split($code) as $c)$bits.=str_pad(decbin(ord($c)),8,'0',STR_PAD_LEFT);
    $bits.='0000';$bits.=str_repeat('0',(8-strlen($bits)%8)%8);
    $data=array_map('bindec',str_split($bits,8));
    for($i=0;count($data)<108;$i++)$data[]=$i%2?0x11:0xEC;
    $div=array_fill(0,26,0);$div[25]=1;$root=1;
    for($i=0;$i<26;$i++){for($j=0;$j<26;$j++){$div[$j]=ticket_qr_multiply($div[$j],$root);if($j<25)$div[$j]^=$div[$j+1];}$root=ticket_qr_multiply($root,2);}
    $ecc=array_fill(0,26,0);
    foreach($data as $b){$factor=$b^array_shift($ecc);$ecc[]=0;foreach($div as $i=>$coef)$ecc[$i]^=ticket_qr_multiply($coef,$factor);}
    $data=array_merge($data,$ecc);$n=37;
    $m=$fixed=array_fill(0,$n,array_fill(0,$n,false));
    $set=function($x,$y,$v)use(&$m,&$fixed,$n){if($x>=0&&$y>=0&&$x<$n&&$y<$n){$m[$y][$x]=(bool)$v;$fixed[$y][$x]=true;}};
    for($i=0;$i<$n;$i++){$set(6,$i,$i%2===0);$set($i,6,$i%2===0);}
    foreach([[3,3],[$n-4,3],[3,$n-4]] as [$x,$y])for($dy=-4;$dy<=4;$dy++)for($dx=-4;$dx<=4;$dx++){$d=max(abs($dx),abs($dy));$set($x+$dx,$y+$dy,$d!==2&&$d!==4);}
    for($dy=-2;$dy<=2;$dy++)for($dx=-2;$dx<=2;$dx++)$set(30+$dx,30+$dy,max(abs($dx),abs($dy))!==1);
    // Error correction L, mask zero.
    $format=8;$rem=$format;for($i=0;$i<10;$i++)$rem=($rem<<1)^(($rem>>9)*0x537);
    $format=(($format<<10)|$rem)^0x5412;$bit=fn($i)=>($format>>$i)&1;
    for($i=0;$i<=5;$i++)$set(8,$i,$bit($i));
    $set(8,7,$bit(6));$set(8,8,$bit(7));$set(7,8,$bit(8));
    for($i=9;$i<15;$i++)$set(14-$i,8,$bit($i));
    for($i=0;$i<8;$i++)$set($n-1-$i,8,$bit($i));
    for($i=8;$i<15;$i++)$set(8,$n-15+$i,$bit($i));$set(8,$n-8,true);
    $i=0;for($right=$n-1;$right>=1;$right-=2){if($right===6)$right=5;for($v=0;$v<$n;$v++)for($j=0;$j<2;$j++){
        $x=$right-$j;$y=(($right+1)&2)===0?$n-1-$v:$v;
        if(!$fixed[$y][$x]){$b=$i<count($data)*8?(($data[$i>>3]>>(7-($i&7)))&1):0;$m[$y][$x]=(bool)($b^(($x+$y)%2===0?1:0));$i++;}
    }}
    return $m;
}
function ticket_design_defaults(): array {
    return ['heading'=>'{event}','eyebrow'=>'ADMISSION TICKET','details'=>"{date}\n{location}",'footer'=>'Show this ticket at check-in.','background'=>'#28143e','foreground'=>'#ffffff','accent'=>'#e6c775','font'=>'serif','layout'=>'right','orientation'=>'landscape','panel'=>'solid','logo'=>0,'art'=>0];
}
function ticket_design(int $event): array {
    $saved=get_post_meta($event,'_convivia_ticket_design',true);
    return array_replace(ticket_design_defaults(),is_array($saved)?$saved:[]);
}
function ticket_pdf_color(string $hex): string {
    if(!preg_match('/^#[a-f0-9]{6}$/iD',$hex))$hex='#000000';
    return implode(' ',array_map(fn($v)=>number_format(hexdec($v)/255,4,'.',''),str_split(substr($hex,1),2)));
}
function ticket_pdf_escape(string $value): string {
    $value=html_entity_decode(strip_tags($value),ENT_QUOTES|ENT_HTML5,'UTF-8');
    $value=preg_replace('/[\x00-\x1f\x7f]/',' ',$value);
    $ascii=function_exists('iconv')?@iconv('UTF-8','Windows-1252//TRANSLIT//IGNORE',$value):preg_replace('/[^\x20-\x7e]/','?',$value);
    if($ascii===false)$ascii=preg_replace('/[^\x20-\x7e]/','?',$value);
    return str_replace(['\\','(',')'],['\\\\','\\(','\\)'],$ascii);
}
function ticket_pdf_text(string $text,float $x,float $y,int $size,string $font,string $color,?int $maxWidth=null): string {
    $length=max(1,preg_match_all('/./us',$text));
    $width=$maxWidth??($x>=348||$x===20.0?170:300);
    $scale=min(100,(int)floor(100*$width/($length*$size*($maxWidth!==null?0.72:1))));
    return "$color rg BT /$font $size Tf $scale Tz 1 0 0 1 $x $y Tm (".ticket_pdf_escape($text).") Tj ET\n";
}
function ticket_pdf_lines(string $text,int $limit,int $max): array {
    $lines=[];foreach(explode("\n",$text) as $line){
        $line=trim($line);if($line==='')continue;
        // Wrap on Unicode characters rather than corrupting multibyte names.
        $words=preg_split('/\s+/u',$line,-1,PREG_SPLIT_NO_EMPTY);$current='';
        foreach($words?:[] as $word){
            $parts=preg_split('//u',$word,-1,PREG_SPLIT_NO_EMPTY)?:[];
            foreach(array_chunk($parts,$limit) as $part){
                $w=implode('',$part);$next=$current===''?$w:$current.' '.$w;
                if(preg_match_all('/./us',$next)>$limit && $current!==''){$lines[]=$current;$current=$w;}else $current=$next;
            }
        }if($current!=='')$lines[]=$current;
    }
    if(count($lines)>$max){$lines=array_slice($lines,0,$max);$lines[$max-1].='.';}return $lines;
}
/** Local Media Library images only. No remote fetching. Preserve transparency via a PDF soft mask. */
function ticket_pdf_image(int $id): ?array {
    if(!$id || !function_exists('imagecreatefromstring') || !wp_attachment_is_image($id))return null;
    $path=get_attached_file($id);$uploads=wp_get_upload_dir();$base=realpath($uploads['basedir']);$file=$path?realpath($path):false;
    if(!$base||!$file||strpos(str_replace('\\','/',$file),rtrim(str_replace('\\','/',$base),'/').'/')!==0||!is_file($file)||filesize($file)>12000000)return null;
    $size=@getimagesize($file);if(!$size||$size[0]<1||$size[1]<1||$size[0]*$size[1]>16000000||!in_array($size['mime'],['image/jpeg','image/png','image/webp'],true))return null;
    $source=@imagecreatefromstring(file_get_contents($file));if(!$source)return null;
    $scale=min(1,1400/max($size[0],$size[1]));$w=max(1,(int)($size[0]*$scale));$h=max(1,(int)($size[1]*$scale));
    $im=imagecreatetruecolor($w,$h);
    if(!$im){imagedestroy($source);return null;}
    imagealphablending($im,false);imagesavealpha($im,true);
    imagefill($im,0,0,imagecolorallocatealpha($im,0,0,0,127));
    imagecopyresampled($im,$source,0,0,0,0,$w,$h,$size[0],$size[1]);
    imagedestroy($source);
    // PDF soft mask: separate 8-bit opacity from RGB, including partially transparent edges.
    if($size['mime']!=='image/jpeg'){
        $rgb='';$alpha='';$transparent=false;
        for($y=0;$y<$h;$y++)for($x=0;$x<$w;$x++){
            $v=imagecolorat($im,$x,$y);$a=($v>>24)&127;
            $rgb.=chr(($v>>16)&255).chr(($v>>8)&255).chr($v&255);
            $alpha.=chr((int)round((127-$a)*255/127));
            if($a!==0)$transparent=true;
        }
        if($transparent){
            imagedestroy($im);
            $data=gzcompress($rgb,6);$mask=gzcompress($alpha,6);
            return $data!==false&&$mask!==false?['data'=>$data,'mask'=>$mask,'filter'=>'FlateDecode','w'=>$w,'h'=>$h]:null;
        }
    }
    ob_start();imagejpeg($im,null,88);$bytes=ob_get_clean();imagedestroy($im);
    return $bytes?['data'=>$bytes,'w'=>$w,'h'=>$h]:null;
}
function ticket_pdf_image_draw(array $img,string $name,float $x,float $y,float $w,float $h): string {
    $scale=min($w/$img['w'],$h/$img['h']);$iw=$img['w']*$scale;$ih=$img['h']*$scale;
    return sprintf("q %.3F 0 0 %.3F %.3F %.3F cm /%s Do Q\n",$iw,$ih,$x+($w-$iw)/2,$y+($h-$ih)/2,$name);
}
/** One self-contained vector PDF; the QR always retains its four-module white quiet zone. */
function ticket_pdf_bytes(array $person,array $settings,string $title,string $code,array $design,array $images=[]): string {
    $d=array_replace(ticket_design_defaults(),$design);$sample=$code==='';$matrix=ticket_qr_matrix($sample?'CONVIVIA SAMPLE - NOT VALID':$code);
    $tags=workflow_mail_tags($settings,$title,$person['name']);$tags['quantity']=(string)$person['quantity'];
    $render=fn($key)=>mail_render($d[$key],$tags);
    $bg=ticket_pdf_color($d['background']);$fg=ticket_pdf_color($d['foreground']);$accent=ticket_pdf_color($d['accent']);
    $font=$d['font']==='serif'?'F2':'F1';$left=$d['layout']==='left';$x=$left?220:24;$qx=$left?20:348;
        $portrait=$d['orientation']==='portrait';$pageW=$portrait?320:540;$pageH=$portrait?540:270;
    $stream="$bg rg 0 0 $pageW $pageH re f\n";
    if(isset($images['art'])){
        $img=$images['art'];$sc=max($pageW/$img['w'],$pageH/$img['h']);$w=$img['w']*$sc;$h=$img['h']*$sc;
        $stream.=sprintf("q 0 0 %d %d re W n %.3F 0 0 %.3F %.3F %.3F cm /Art Do Q\n",$pageW,$pageH,$w,$h,($pageW-$w)/2,($pageH-$h)/2);
    }
    if($portrait){
        $x=26;
        if($d['panel']==='solid')$stream.="$bg rg 15 234 290 292 re f\n";
        $stream.="$accent rg 15 234 3 292 re f\n";
        $top=504;
        if(isset($images['logo'])){$stream.=ticket_pdf_image_draw($images['logo'],'Logo',26,464,268,60);$top=448;}
        $stream.=ticket_pdf_text($render('eyebrow'),$x,$top,12,'F1',$accent,268);
        $y=$top-24;foreach(ticket_pdf_lines($render('heading'),23,2) as $line){$stream.=ticket_pdf_text($line,$x,$y,20,$font,$fg,268);$y-=23;}
        $y=$top-80;foreach(ticket_pdf_lines($person['name'],30,2) as $line){$stream.=ticket_pdf_text($line,$x,$y,17,'F1',$fg,268);$y-=18;}
        $y=$top-123;foreach(ticket_pdf_lines($render('details'),43,3) as $line){$stream.=ticket_pdf_text($line,$x,$y,11,'F1',$fg,268);$y-=13;}
        $y=$top-169;foreach(ticket_pdf_lines($render('footer'),47,3) as $line){$stream.=ticket_pdf_text($line,$x,$y,10,'F1',$accent,268);$y-=12;}
        $qx=60;$qrY=36;$scale=4.2;
        $stream.="1 1 1 rg $qx 10 200 226 re f\n";
        $stream.=ticket_pdf_text($sample?'SAMPLE - NOT VALID':($person['quantity'].' guest(s) - Admission'),$qx+6,19,10,'F1','0 0 0',190);
        $qrX=$qx+(200-45*$scale)/2+4*$scale;$qrY+=(200-45*$scale)/2+4*$scale;
        $stream.="0 0 0 rg\n";
    }else{
    // Main text is backed by the chosen color to retain readability with artwork.
    if($d['panel']==='solid')$stream.="$bg rg ".($x-10)." 12 320 246 re f\n";
    $stream.="$accent rg ".($x-10)." 12 3 246 re f\n";
    $stream.=ticket_pdf_text($render('eyebrow'),$x,235,12,'F1',$accent);
    $y=211;foreach(ticket_pdf_lines($render('heading'),23,2) as $line){$stream.=ticket_pdf_text($line,$x,$y,20,$font,$fg);$y-=23;}
    $y=155;foreach(ticket_pdf_lines($person['name'],26,2) as $line){$stream.=ticket_pdf_text($line,$x,$y,17,'F1',$fg);$y-=18;}
    $y=113;foreach(ticket_pdf_lines($render('details'),43,3) as $line){$stream.=ticket_pdf_text($line,$x,$y,11,'F1',$fg);$y-=13;}
    $y=65;foreach(ticket_pdf_lines($render('footer'),47,3) as $line){$stream.=ticket_pdf_text($line,$x,$y,10,'F1',$accent);$y-=12;}
    $stream.="1 1 1 rg $qx 36 180 22 re f\n";
    $stream.=ticket_pdf_text($sample?'SAMPLE - NOT VALID':($person['quantity'].' guest(s) - Admission'),$qx+5,44,10,'F1','0 0 0');
    if(isset($images['logo']))$stream.=ticket_pdf_image_draw($images['logo'],'Logo',$qx,224,168,40);
    $stream.="1 1 1 rg $qx 58 180 165 re f\n0 0 0 rg\n";
    $scale=3.5;$qrX=$qx+(180-45*$scale)/2+4*$scale;$qrY=58+(165-45*$scale)/2+4*$scale;
    }
    foreach($matrix as $r=>$row)foreach($row as $c=>$on)if($on)$stream.=sprintf("%.2F %.2F %.2F %.2F re f\n",$qrX+$c*$scale,$qrY+(36-$r)*$scale,$scale,$scale);
    $objects=[1=>'<< /Type /Catalog /Pages 2 0 R >>',2=>'<< /Type /Pages /Kids [3 0 R] /Count 1 >>',4=>"<< /Length ".strlen($stream)." >>\nstream\n".$stream."endstream",5=>'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',6=>'<< /Type /Font /Subtype /Type1 /BaseFont /Times-Bold /Encoding /WinAnsiEncoding >>'];
    $refs='';$i=7;
    foreach(['logo'=>'Logo','art'=>'Art'] as $key=>$name)if(isset($images[$key])){
        $img=$images[$key];$imageId=$i++;$refs.="/$name $imageId 0 R ";$maskRef='';
        if(isset($img['mask'])){
            $maskId=$i++;$maskRef=" /SMask $maskId 0 R";
            $objects[$maskId]='<< /Type /XObject /Subtype /Image /Width '.$img['w'].' /Height '.$img['h'].' /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode /Length '.strlen($img['mask'])." >>\nstream\n".$img['mask']."\nendstream";
        }
        $filter=($img['filter']??'')==='FlateDecode'?'FlateDecode':'DCTDecode';
        $objects[$imageId]='<< /Type /XObject /Subtype /Image /Width '.$img['w'].' /Height '.$img['h'].' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /'.$filter.$maskRef.' /Length '.strlen($img['data'])." >>\nstream\n".$img['data']."\nendstream";
    }
    $objects[3]='<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '.$pageW.' '.$pageH.'] /Resources << /Font << /F1 5 0 R /F2 6 0 R >> /XObject << '.$refs.'>> >> /Contents 4 0 R >>';
    ksort($objects);$pdf="%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";$offsets=[0];foreach($objects as $i=>$obj){$offsets[$i]=strlen($pdf);$pdf.="$i 0 obj\n$obj\nendobj\n";}
    $xref=strlen($pdf);$count=count($objects)+1;$pdf.="xref\n0 $count\n0000000000 65535 f \n";foreach(array_slice($offsets,1) as $offset)$pdf.=sprintf("%010d 00000 n \n",$offset);
    return $pdf."trailer\n<< /Size $count /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
}
function ticket_pdf_for(int $event,array $person,array $settings,string $code): string {
    $d=ticket_design($event);$images=[];
    foreach(['logo','art'] as $key)if($d[$key]){$image=ticket_pdf_image((int)$d[$key]);if(!$image)throw new \RuntimeException('Ticket artwork unavailable.');$images[$key]=$image;}
    return ticket_pdf_bytes($person,$settings,get_the_title($event),$code,$d,$images);
}
function ticket_pdf_temp(int $event,array $person,array $settings,string $code): string {
    $bytes=ticket_pdf_for($event,$person,$settings,$code);
    // Private system temp file, not WordPress uploads. A random directory gives a friendly attachment name.
    $dir=rtrim(sys_get_temp_dir(),DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'convivia-'.bin2hex(random_bytes(16));
    if(!mkdir($dir,0700))throw new \RuntimeException('Ticket temporary directory unavailable.');
    $path=$dir.DIRECTORY_SEPARATOR.'admission-ticket.pdf';
    if(file_put_contents($path,$bytes,LOCK_EX)!==strlen($bytes)){@unlink($path);@rmdir($dir);throw new \RuntimeException('Ticket write failed.');}
    @chmod($path,0600);return $path;
}
function ticket_pdf_cleanup(string $path): void {if($path!==''){@unlink($path);@rmdir(dirname($path));}}
function ticket_mail_attachment(array $row,array $entry,array $settings,?array $record): string {
    $event=(int)$row['event_id'];$id=(int)$row['entry_id'];$form=(int)$row['form_id'];
    if(!ticket_eligible($entry,$settings,$record,$event,time()))return '';
    if($row['audience']==='admission_resend') {
        $resolved=ticket_resend_person($row,$settings,$record,$entry);
        if(!$resolved)return '';
        $slot=$resolved['slot'];$person=$resolved['person'];
    } else {
        if(!welcome_still_eligible($row,$settings,$record,$entry)||!preg_match('/^w:([1-9]\d{0,2}):[a-f0-9]{12}$/D',$row['email_field'],$m))return '';
        $slot=(int)$m[1];$person=ticket_people_current($event,$entry,$settings)[$slot]??null;
        if(!$person||strcasecmp($person['email'],$row['recipient'])!==0||welcome_marker($slot,['full_name'=>$person['name'],'email'=>$person['email']])!==$row['email_field'])return '';
    }
    return ticket_pdf_temp($event,$person,$settings,ticket_code($event,$form,$id,$slot,$person,wp_salt('auth')));
}
