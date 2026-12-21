<?php
if (!defined('ABSPATH')) exit;
/** Optional local upload for recovery on a fresh WordPress installation. */
final class JAMB_Local_Import {
    // All chunks go into a private, denied storage directory under the same backup lock.
    static function chunk(){
        JAMB_Manual::run(function(){JAMB_Restore::authorize();return JAMB_Manual::lock(function(){
            check_ajax_referer('jamb_manual','nonce');
            if(JAMB_Manual::state()||JAMB_Restore::state())throw new RuntimeException('An operation is already running.');
            if(!isset($_POST['id'],$_POST['offset'],$_POST['total'])||!is_string($_POST['id'])||!is_string($_POST['offset'])||!is_string($_POST['total']))throw new RuntimeException('Invalid upload request.');
            $id=sanitize_key(wp_unslash($_POST['id']));
            $offset=filter_var(wp_unslash($_POST['offset']),FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
            $total=filter_var(wp_unslash($_POST['total']),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if(!preg_match('/^[a-f0-9]{32}$/D',$id)||$offset===false||$total===false||$offset>=$total)throw new RuntimeException('Invalid upload offset.');
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- PHP upload temporary filename is verified by is_uploaded_file; no client-supplied path is accepted.
            $f=$_FILES['chunk']??null;
            $tmp=is_array($f)&&is_string($f['tmp_name']??null)?$f['tmp_name']:'';
            if(!$tmp||($f['error']??null)!==UPLOAD_ERR_OK||!is_uploaded_file($tmp))throw new RuntimeException('Upload chunk failed.');
            $length=filesize($tmp);
            if(!$length||$length>8388608||$length>$total-$offset)throw new RuntimeException('Invalid upload chunk size.');
            $d=JAMB_Manual::setup();$p=$d.'/upload-'.$id.'.jam.part';
            if(is_link($p)||(file_exists($p)&&!is_file($p)))throw new RuntimeException('Unsafe upload path.');
            clearstatcache(true,$p);$size=is_file($p)?filesize($p):0;
            if($size!==$offset)throw new RuntimeException('Upload interrupted. Select the file again.');
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Private local streaming and offset validation.
            $in=fopen($tmp,'rb');$out=fopen($p,$offset===0?'xb':'ab');
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the existing native handle promptly; no WP_Filesystem resource-close equivalent.
            if(!$in||!$out){if(is_resource($in))fclose($in);if(is_resource($out))fclose($out);throw new RuntimeException('Cannot write uploaded backup.');}
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the existing native handle promptly; no WP_Filesystem resource-close equivalent.
            try{if(stream_copy_to_stream($in,$out)!==$length||!fflush($out))throw new RuntimeException('Incomplete upload chunk.');}finally{fclose($in);fclose($out);}
            $next=$offset+$length;
            if($next===$total){
                // Validate container and manifest before listing; the normal restore path verifies every entry.
                $z=JAMB_Restore::zip($p);
                try{
                    $m=json_decode($z->getFromName('manifest.json',1048576)?:'',true);
                    $a=json_decode($z->getFromName('checksums.json',33554432)?:'',true);
                    if(!is_array($m)||($m['format']??null)!=='JAM'||($m['version']??null)!==1||!is_array($a)||!is_string($a['manifest.json']??null)||!hash_equals($a['manifest.json'],$z->digestEntry('manifest.json'))||!isset($a['database.sql']))throw new RuntimeException('Invalid JAM archive.');
                }finally{$z->close();}
                $filename='manual-'.bin2hex(random_bytes(12)).'.jam';$dest=$d.'/'.$filename;
                // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Publish a completed local upload atomically after initial format validation.
                if(file_exists($dest)||!rename($p,$dest))throw new RuntimeException('Cannot publish uploaded backup.');
                return ['offset'=>$next,'file'=>$filename];
            }
            return ['offset'=>$next];
        });});
    }
    static function cancel(){
        JAMB_Manual::run(function(){JAMB_Restore::authorize();return JAMB_Manual::lock(function(){
            check_ajax_referer('jamb_manual','nonce');
            $id=isset($_POST['id'])&&is_string($_POST['id'])?sanitize_key(wp_unslash($_POST['id'])):'';
            if(!preg_match('/^[a-f0-9]{32}$/D',$id))throw new RuntimeException('Invalid upload identifier.');
            $p=JAMB_Manual::setup().'/upload-'.$id.'.jam.part';
            if(is_file($p)&&!JAMB_Manual::remove_file($p))throw new RuntimeException('Cannot remove incomplete upload.');
            return true;
        });});
    }
}
