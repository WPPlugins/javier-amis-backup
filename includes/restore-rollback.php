<?php
if (!defined('ABSPATH')) exit;
/** Private, per-file write-ahead journal. A live file is never changed without an undo record. */
final class JAMB_Restore_Rollback {
    static function path($s,$i){return JAMB_Restore::work($s).'/journal-'.$i.'.json';}
    static function hash($p){
        $v=hash_file('sha256',$p);
        if(!is_string($v))throw new RuntimeException('Cannot hash file during restoration.');
        return $v;
    }
    static function journal($s,$i){
        $p=self::path($s,$i);
        if(is_link($p)||(file_exists($p)&&!is_file($p)))throw new RuntimeException('Unsafe rollback journal.');
        if(!is_file($p))return null;
        $j=json_decode(file_get_contents($p),true);
        if(!is_array($j)||!is_string($j['name']??null)||!is_bool($j['existed']??null)||!is_int($j['dirs']??null)||$j['dirs']<0||$j['dirs']>1024||!is_string($j['new']??null)||!preg_match('/^[a-f0-9]{64}$/D',$j['new'])||($j['existed']&&(!is_string($j['old']??null)||!preg_match('/^[a-f0-9]{64}$/D',$j['old'])||!is_int($j['mode']??null)||!is_int($j['mtime']??null))))throw new RuntimeException('Invalid rollback journal.');
        return $j;
    }
    static function save($s,$i,$j){
        $p=self::path($s,$i);$t=$p.'.tmp';$json=wp_json_encode($j);
        if(!is_string($json)||is_link($p)||is_link($t)||file_exists($p)||file_put_contents($t,$json,LOCK_EX)!==strlen($json))throw new RuntimeException('Cannot prepare rollback journal.');
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic publication of the undo record before changing a live file.
        if(!rename($t,$p))throw new RuntimeException('Cannot publish rollback journal.');
    }
    static function publish($s,$i,$n,$p,$expected){
        $stage=JAMB_Restore::staged($s,$i);$old=JAMB_Restore::before($s,$i);
        JAMB_Restore::check_parent($p,JAMB_Restore::work($s));
        if(is_link($p)||is_link($stage)||is_link($old)||(file_exists($p)&&!is_file($p)))throw new RuntimeException('Unsafe restore file destination.');
        $j=self::journal($s,$i);
        if(!is_file($stage)){
            if(!is_file($p)||!hash_equals($expected,self::hash($p)))throw new RuntimeException('Cannot resume previously published file.');
            return;
        }
        if($j===null){
            $exists=is_file($p);$prior=$exists?self::hash($p):null;
            // Do not change identical files or create unnecessary rollback data.
            if($exists&&hash_equals($expected,$prior)){
                if(!JAMB_Manual::remove_file($stage))throw new RuntimeException('Cannot discard unchanged staged file.');
                return;
            }
            $dirs=0;$parent=dirname($p);
            while(!is_dir($parent)){if(file_exists($parent)||is_link($parent)||++$dirs>1024)throw new RuntimeException('Unsafe restore parent.');$parent=dirname($parent);}
            $mode=$exists?fileperms($p):null;$mtime=$exists?filemtime($p):null;
            if($exists&&($mode===false||$mtime===false))throw new RuntimeException('Cannot inspect original file.');
            if($exists){
                $tmp=$old.'.tmp';
                if(is_link($tmp)||(file_exists($tmp)&&!is_file($tmp)))throw new RuntimeException('Unsafe rollback path.');
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- Preserve the original in denied private storage.
                if(!copy($p,$tmp)||!hash_equals($prior,self::hash($tmp))||!hash_equals($prior,self::hash($p)))throw new RuntimeException('Original file changed while preparing rollback.');
                // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Private atomic publication of the original file.
                if(!rename($tmp,$old))throw new RuntimeException('Cannot preserve the original file.');
            }
            $j=['name'=>$n,'existed'=>$exists,'old'=>$prior,'new'=>$expected,'dirs'=>$dirs,'mode'=>$exists?($mode&0777):null,'mtime'=>$mtime];
            self::save($s,$i,$j);
        }elseif($j['name']!==$n||!hash_equals($j['new'],$expected))throw new RuntimeException('Rollback record differs from archive.');
        if($j['existed']&&(!is_file($old)||!hash_equals($j['old'],self::hash($old))))throw new RuntimeException('Original file is not recoverable.');
        // Detect intervening external writes instead of silently overwriting them.
        if(is_file($p)){
            $current=self::hash($p);
            if(!$j['existed']||!hash_equals($j['old'],$current))throw new RuntimeException('Destination changed during restoration.');
        }elseif($j['existed'])throw new RuntimeException('Original destination disappeared.');
        JAMB_Restore::parent($p,$s);
        if(JAMB_Restore::target($n,$s)!==$p)throw new RuntimeException('Restore path changed.');
        $mode=$j['existed']?$j['mode']:(defined('FS_CHMOD_FILE')?FS_CHMOD_FILE:0644);
        if(!JAMB_Storage::filesystem()->chmod($stage,$mode))throw new RuntimeException('Cannot set restored file permissions.');
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Replacement is on the same filesystem and journaled first.
        if(!rename($stage,$p))throw new RuntimeException('Cannot publish restored file.');
        if(function_exists('opcache_invalidate'))opcache_invalidate($p,true);
    }
    static function revert($s,$i){
        $j=self::journal($s,$i);if($j===null)return;
        $p=JAMB_Restore::target($j['name'],$s);$old=JAMB_Restore::before($s,$i);
        if($p===null||is_link($p)||is_link($old)||(file_exists($p)&&!is_file($p)))throw new RuntimeException('Unsafe rollback destination.');
        $stage=JAMB_Restore::staged($s,$i);
        if(is_link($stage)||(file_exists($stage)&&!is_file($stage)))throw new RuntimeException('Invalid staged file during rollback.');
        $published=!is_file($stage);$current=is_file($p)?self::hash($p):null;
        if(!$published){ /* The journal was written, but the atomic stage rename did not occur. */ }
        elseif($j['existed']){
            if($current===null||!hash_equals($j['old'],$current)){
                if($current!==null&&!hash_equals($j['new'],$current))throw new RuntimeException(esc_html(JAMB_Restore::tr('A file changed outside the restoration. Rollback paused to preserve it.','Un archivo cambió fuera de la restauración. Se ha pausado la cancelación para conservarlo.')));
                if(!is_file($old)||!hash_equals($j['old'],self::hash($old)))throw new RuntimeException('Original file missing or damaged; rollback paused.');
                JAMB_Restore::parent($p,$s);
                if(!JAMB_Storage::filesystem()->chmod($old,$j['mode'])||!JAMB_Storage::filesystem()->touch($old,$j['mtime']))throw new RuntimeException('Cannot preserve original file metadata.');
                // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomically put the original file back.
                if(!rename($old,$p))throw new RuntimeException('Cannot return original file.');
            }
            if(!is_file($p)||!hash_equals($j['old'],self::hash($p)))throw new RuntimeException('Reverted file validation failed.');
        }elseif($current!==null){
            if(!hash_equals($j['new'],$current))throw new RuntimeException(esc_html(JAMB_Restore::tr('A newly restored file has changed. Rollback paused to preserve it.','Un archivo nuevo ha cambiado. Se ha pausado la cancelación para conservarlo.')));
            if(!JAMB_Manual::remove_file($p))throw new RuntimeException('Cannot remove newly restored file.');
        }
        if(function_exists('opcache_invalidate')&&is_file($p))opcache_invalidate($p,true);
        // Only directories absent before publication, and only if empty. Reverse journal order handles shared parents.
        $dir=dirname($p);
        for($d=0;$d<$j['dirs'];$d++,$dir=dirname($dir)){
            if(is_link($dir)||(file_exists($dir)&&!is_dir($dir)))throw new RuntimeException('Rollback directory changed.');
            if(is_dir($dir)){
                $items=scandir($dir);if($items===false)throw new RuntimeException('Cannot inspect rollback directory.');
                if(count($items)===2&&!JAMB_Storage::filesystem()->rmdir($dir,false))throw new RuntimeException('Cannot remove empty restored directory.');
            }
        }
        if(!JAMB_Manual::remove_file(self::path($s,$i)))throw new RuntimeException('Cannot clear completed rollback journal.');
    }
    static function advance($s,$end){
        $dir=JAMB_Restore::work($s);
        if(is_link($dir)||(file_exists($dir)&&!is_dir($dir)))throw new RuntimeException('Invalid restoration staging directory.');
        // Filesystem changes have not occurred in the verification or temporary database phases.
        if(in_array($s['cancel_from'],['files','commit'],true)){
            $journals=glob($dir.'/journal-*.json');
            if($journals===false)throw new RuntimeException('Cannot inspect rollback journals.');
            $indices=[];
            foreach($journals as $f){if(!preg_match('/^journal-([0-9]+)\.json$/D',basename($f),$m))throw new RuntimeException('Invalid rollback journal name.');$indices[]=(int)$m[1];}
            rsort($indices,SORT_NUMERIC);
            foreach($indices as $i){
                if(microtime(true)>=$end){JAMB_Restore::save($s);return JAMB_Restore::progress($s);}
                self::revert($s,$i);$s['reverted']++;
            }
        }
        if(in_array($s['cancel_from'],['db','db_working','files','commit'],true)){
            $tables=array_values($s['tables']);
            while($s['cancel_table']<count($tables)){
                if(microtime(true)>=$end){JAMB_Restore::save($s);return JAMB_Restore::progress($s);}
                JAMB_Restore::drop_temporary(JAMB_Restore::temp($s,$tables[$s['cancel_table']]));
                $s['cancel_table']++;
            }
        }
        // Only clean the job's known private scratch files, in bounded slices. Never delete its .jam archive.
        if(is_dir($dir)){
            foreach(new FilesystemIterator($dir,FilesystemIterator::SKIP_DOTS) as $entry){
                if(microtime(true)>=$end){JAMB_Restore::save($s);return JAMB_Restore::progress($s);}
                $name=$entry->getFilename();
                if($entry->isLink()||!$entry->isFile()||!preg_match('/^(?:(?:entry|before)-[0-9]+\.jam\.part(?:\.tmp)?|journal-[0-9]+\.json\.tmp)$/D',$name))throw new RuntimeException('Unknown file in restoration staging; cleanup paused.');
                if(!JAMB_Manual::remove_file($entry->getPathname()))throw new RuntimeException('Cannot clean temporary restoration file.');
            }
            if(!JAMB_Storage::filesystem()->rmdir($dir,false))throw new RuntimeException('Cannot remove empty restore staging.');
        }
        wp_cache_flush();
        if(!JAMB_Manual::remove_file(JAMB_Restore::path()))throw new RuntimeException('Cannot clear restore state.');
        return ['phase'=>'cancelled','file'=>$s['file'],'reverted'=>$s['reverted']];
    }
}
