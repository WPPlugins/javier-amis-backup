<?php
if (!defined('ABSPATH')) exit;
/** Restore a local, verified JAM archive. No direct endpoint or maintenance mode. */
final class JAMB_Restore {
    static function authorize(){if(!current_user_can('install_plugins')||!current_user_can('update_plugins'))wp_send_json_error(self::tr('Restoration requires permission to install and update plugins.','La restauración requiere permiso para instalar y actualizar plugins.'),403);}
    static function tr($en,$es){return JAMB_Manual::tr($en,$es);}
    static function path(){return JAMB_Manual::setup().'/.restore.json';}
    static function state(){
        $p=self::path();
        if(is_link($p))throw new RuntimeException('Invalid restore state.');
        if(!is_file($p))return null;
        $s=json_decode(file_get_contents($p),true);
        if(!is_array($s)||!preg_match('/^[a-f0-9]{24}$/D',$s['id']??''))throw new RuntimeException('Invalid restore state.');
        return $s;
    }
    static function save($s){
        $p=self::path();$j=wp_json_encode($s);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic private state publication.
        if(!is_string($j)||is_link($p)||is_link($p.'.tmp')||file_put_contents($p.'.tmp',$j,LOCK_EX)!==strlen($j)||!rename($p.'.tmp',$p))throw new RuntimeException('Cannot save restore state.');
    }
    static function work($s){return JAMB_Manual::setup().'/restore-'.$s['id'];}
    static function staged($s,$i){return self::work($s).'/entry-'.$i.'.jam.part';}
    static function before($s,$i){return self::work($s).'/before-'.$i.'.jam.part';}
    static function prefix($p){
        if(!is_string($p)||!preg_match('/^[A-Za-z0-9_]{1,60}$/D',$p))throw new RuntimeException('Unsupported database prefix.');
        return $p;
    }
    static function table($n,$s){
        $from=$s['source_prefix'];$to=$s['target_prefix'];
        if(strpos($n,$from)!==0||strlen($n)<=strlen($from))throw new RuntimeException('SQL table outside archive prefix.');
        $name=$to.substr($n,strlen($from));
        if(!preg_match('/^[A-Za-z0-9_]{1,64}$/D',$name))throw new RuntimeException('Invalid target table.');
        return $name;
    }
    static function temp($s,$table,$old=false){
        return 'jamb_'.($old?'old_':'stage_').substr(hash('sha256',$s['id'].'|'.$table),0,40);
    }
    static function qi($n){return JAMB_Restore_SQL::qi($n);}
    private static function query($sql){
        global $wpdb;
        if(!is_string($sql)||(!preg_match('/^(?:CREATE TABLE|INSERT INTO) `jamb_stage_[a-f0-9]{40}`\s*\(/D',$sql)&&!preg_match('/^RENAME TABLE `[A-Za-z0-9_]{1,64}` TO `[A-Za-z0-9_]{1,64}`(?:, `[A-Za-z0-9_]{1,64}` TO `[A-Za-z0-9_]{1,64}`)*$/D',$sql)))throw new RuntimeException('Unexpected internal restoration SQL.');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Private sink restricted to staging CREATE/INSERT and atomic RENAME; schemas parsed before execution, identifiers quoted, row data converted to hexadecimal and options prepared. Escaping the whole SQL statement would corrupt it.
        $r=$wpdb->query($sql);
        if($r===false||$wpdb->last_error)throw new RuntimeException(esc_html(self::tr('Database restoration query failed.','Falló una consulta de restauración de la base de datos.')));
        return $r;
    }
    static function drop_temporary($table){
        global $wpdb;
        if(!is_string($table)||!preg_match('/^jamb_(?:stage|old)_[a-f0-9]{40}$/D',$table))throw new RuntimeException('Invalid temporary restoration table.');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Only job-scoped temporary tables; validated name passed as a prepared identifier.
        $result=$wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i',$table));
        if($result===false||$wpdb->last_error)throw new RuntimeException('Cannot remove temporary restoration table.');
    }
    static function tables(){
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh inventory including temporary restore tables.
        $r=$wpdb->get_col('SHOW TABLES');
        if(!is_array($r)||$wpdb->last_error)throw new RuntimeException('Cannot inspect database tables.');
        return $r;
    }
    static function sqlmode(){
        global $wpdb;
        // get_var() converts an empty SQL mode into null. Read the actual row instead.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Required fresh connection quoting rules.
        $r=$wpdb->get_row('SELECT @@SESSION.sql_mode AS jamb_mode',ARRAY_A);
        if(is_array($r)&&is_string($r['jamb_mode']??null)&&!$wpdb->last_error)return $r['jamb_mode'];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Equivalent fallback for MySQL/MariaDB.
        $r=$wpdb->get_row("SHOW SESSION VARIABLES LIKE 'sql_mode'",ARRAY_N);
        if(is_array($r)&&isset($r[1])&&is_string($r[1])&&!$wpdb->last_error&&strcasecmp((string)$r[0],'sql_mode')===0)return $r[1];
        throw new RuntimeException(esc_html(self::tr('Cannot read the database session SQL mode.','No se pudo leer el modo SQL de la sesión de la base de datos.')));
    }
    static function can_cancel($s){
        return is_array($s)&&(in_array($s['phase'],['verify','scan','db','db_working','cancelling'],true)||(($s['rollback_version']??null)===1&&in_array($s['phase'],['files','commit'],true)));
    }
    static function progress($s){return ['phase'=>$s['phase'],'file'=>$s['file'],'can_cancel'=>self::can_cancel($s),'index'=>$s['index']??0,'total'=>$s['total']??0,'rows'=>$s['rows']??0,'sql_pos'=>$s['sql_pos']??0,'sql_size'=>$s['sql_size']??0,'apply'=>$s['apply']??0,'reverted'=>$s['reverted']??0,'error'=>$s['error']??''];}
    static function status(){JAMB_Manual::run(function(){self::authorize();$s=self::state();return $s?self::progress($s):['phase'=>'idle','can_cancel'=>false];});}
    static function zip($p){
        $z=JAMB_Zip::make();if($z->open($p,JAMB_Zip::CHECKCONS)!==true)throw new RuntimeException('Invalid JAM archive.');return $z;
    }
    static function archive($s){
        $d=$s['legacy']?JAMB_Storage::legacy():JAMB_Manual::setup();$p=$d.'/'.$s['file'];
        if(!$d||!preg_match('/^manual-[a-f0-9]{24}\.jam$/D',$s['file'])||is_link($p)||!is_file($p)||JAMB_Manual::fingerprint($p)!==$s['fingerprint'])throw new RuntimeException('The selected archive changed or disappeared.');
        return $p;
    }
    static function mapping($m,$file){
        // Resolve current configured roots; never use archive-supplied absolute paths as destinations.
        // Imported archives retain their original job metadata (including Pro job IDs).
        // Only the validated local filename may seed the destination layout namespace.
        if(!is_string($file)||!preg_match('/^manual-[a-f0-9]{24}\.jam$/D',$file))throw new RuntimeException('Invalid local archive filename.');
        $id=substr($file,0,-4);
        $plan=JAMB_Content_Layout::plan($id);$now=$plan['mapping'];$locations=$plan['locations'];
        $old=$m['content_sources']??['wp-content'=>true];
        if(!is_array($old)||!isset($old['wp-content']))throw new RuntimeException('Invalid content mapping.');
        $dest=['wp-content'=>$now['wp-content']];$external=[];
        foreach($old as $rel=>$unused){
            if($rel==='wp-content')continue;
            if(!is_string($rel)||!preg_match('~^wp-content/\.jamb-external-[a-f0-9]{20}/(plugins|uploads|must-use-plugins|themes-[0-9]+)$~D',$rel,$match))throw new RuntimeException('Invalid configured archive root.');
            $label=$match[1];$dir=$now[$rel]??($locations[$label]['path']??null);
            if(!$dir)throw new RuntimeException('Archive uses an unavailable configured content root.');
            $dest[$rel]=$dir;$external[$label]=true;
        }
        // New manifests describe logical source locations; only the local plan supplies a destination.
        $recorded=$m['content_locations']??[];
        if(!is_array($recorded))throw new RuntimeException('Invalid logical content mapping.');
        foreach($recorded as $label=>$item){
            if(!is_string($label)||!preg_match('~^(?:plugins|uploads|must-use-plugins|themes-[0-9]+)$~D',$label)||!is_array($item)||!is_string($item['archive']??null))throw new RuntimeException('Invalid logical content location.');
            $rel=$item['archive'];
            if(!preg_match('~^wp-content(?:/[^/\\\\:\x00-\x1f]+)*$~D',$rel)||preg_match('~(?:^|/)\.{1,2}(?:/|$)~',$rel))throw new RuntimeException('Invalid archive location.');
            $covered=false;foreach($old as $root=>$unused)if($rel===$root||strpos($rel,$root.'/')===0){$covered=true;break;}
            if(!$covered)throw new RuntimeException('Unknown archive location.');
            if(!isset($locations[$label])){
                // A fresh site commonly has no mu-plugins folder yet. The ordinary content
                // mapping can create that standard path safely; custom missing roots cannot.
                if($label==='must-use-plugins'&&$rel==='wp-content/mu-plugins'&&defined('WPMU_PLUGIN_DIR')&&JAMB_Storage::norm(WPMU_PLUGIN_DIR)===JAMB_Storage::norm($now['wp-content'].'/mu-plugins'))continue;
                throw new RuntimeException('A configured destination content directory is unavailable.');
            }
            $dir=$locations[$label]['path'];
            if(isset($dest[$rel])&&JAMB_Storage::norm($dest[$rel])!==JAMB_Storage::norm($dir))throw new RuntimeException('Conflicting logical content destinations.');
            $dest[$rel]=$dir;
        }
        // Older JAM archives have root metadata only. Infer ordinary WordPress subdirectories.
        if(!$recorded){
            foreach(['plugins'=>'plugins','uploads'=>'uploads','must-use-plugins'=>'mu-plugins','themes-1'=>'themes'] as $label=>$sub){
                if(!isset($external[$label])&&isset($locations[$label]))$dest['wp-content/'.$sub]=$locations[$label]['path'];
            }
        }
        uksort($dest,static function($a,$b){return strlen($b)<=>strlen($a);});
        return $dest;
    }
    static function target($name,$s){
        $root=null;$tail='';
        foreach($s['mapping'] as $rel=>$dir)if(strpos($name,$rel.'/')===0){$root=$dir;$tail=substr($name,strlen($rel)+1);break;}
        if(!$root||$tail===''||strpos($tail,'.jamb-external-')===0||JAMB_Storage::norm(realpath($root))!==JAMB_Storage::norm($root)||is_link($root))throw new RuntimeException('Invalid content destination.');
        $p=$root;
        foreach(explode('/',$tail) as $part){
            if($part===''||$part==='.'||$part==='..'||preg_match('/[\\\\:\x00-\x1f<>|?*"]|[. ]$/D',$part)||preg_match('/^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\.|$)/i',$part))throw new RuntimeException('Unsafe file name in archive.');
            $p.='/'.$part;
            if(is_link($p))throw new RuntimeException('Symbolic link in restore destination.');
        }
        // Never overwrite our own code, backup storage, WordPress core or configuration.
        $self=realpath(dirname(__DIR__));
        if($self&&JAMB_Storage::within($p,$self))return null;
        $storage=realpath(JAMB_Storage::parent())?:JAMB_Storage::parent();
        if(JAMB_Storage::within($p,$storage)||JAMB_Storage::within($storage,$p))throw new RuntimeException('Archive overlaps protected backup storage.');
        foreach([realpath(ABSPATH.'wp-admin'),realpath(ABSPATH.'wp-includes'),ABSPATH.'wp-config.php'] as $reserved)if($reserved&&JAMB_Storage::within($p,$reserved))throw new RuntimeException('Archive overlaps WordPress core.');
        return $p;
    }
    static function start(){
        JAMB_Manual::run(function(){self::authorize();return JAMB_Manual::lock(function(){
            global $wpdb;
            if(JAMB_Manual::state()||self::state())throw new RuntimeException('Finish or cancel the pending operation first.');
            $p=JAMB_Manual::file();$z=self::zip($p);
            try{
                $m=json_decode($z->getFromName('manifest.json',1048576)?:'',true);
                $a=json_decode($z->getFromName('checksums.json',33554432)?:'',true);
                if(!is_array($m)||($m['format']??'')!=='JAM'||($m['version']??null)!==1||($m['scope']??'full')!=='full'||!is_array($a)||!isset($a['manifest.json'],$a['database.sql'])||count($a)!==$z->numFiles-1)throw new RuntimeException('A complete JAM backup is required.');
                if(!is_string($a['manifest.json'])||!hash_equals($a['manifest.json'],$z->digestEntry('manifest.json')))throw new RuntimeException('Invalid manifest integrity.');
                $source=self::prefix($m['prefix']??null);$target=self::prefix($wpdb->prefix);
                $mapping=self::mapping($m,basename($p));$relocation=JAMB_Relocation::plan($m,$mapping);
                $s=['id'=>bin2hex(random_bytes(12)),'file'=>basename($p),'legacy'=>JAMB_Storage::norm(dirname($p))!==JAMB_Storage::norm(JAMB_Manual::setup()),'fingerprint'=>JAMB_Manual::fingerprint($p),'phase'=>'verify','index'=>0,'total'=>$z->numFiles,'mapping'=>$mapping,'relocation'=>$relocation,'source_prefix'=>$source,'target_prefix'=>$target,'expected_tables'=>(int)($m['tables']??0),'sql_index'=>null,'sql_size'=>0,'sql_pos'=>0,'rows'=>0,'apply'=>0,'tables'=>[],'current'=>null,'schema'=>false,'seen'=>[]];
                $seen=[];$dest=[];$size=0;
                for($i=0;$i<$z->numFiles;$i++){
                    $n=$z->getNameIndex($i);$k=strtolower($n);$st=$z->statIndex($i);$ops=0;$attr=0;
                    if(!is_string($n)||isset($seen[$k])||preg_match('~[\\\\:\x00-\x1f]|(?:^|/)(?:\.{1,2}|)(?:/|$)~',$n)||(!in_array($n,['manifest.json','checksums.json','database.sql'],true)&&strpos($n,'wp-content/')!==0)||!$st||($z->getExternalAttributesIndex($i,$ops,$attr)&&(($attr>>16)&0170000)===0120000))throw new RuntimeException('Unsafe archive entry.');
                    $seen[$k]=true;
                    if($n!=='checksums.json'&&(!isset($a[$n])||!is_string($a[$n])||!preg_match('/^[a-f0-9]{64}$/D',$a[$n])))throw new RuntimeException('Invalid archive checksum.');
                    if($n==='database.sql'){$s['sql_index']=$i;$s['sql_size']=$st['size'];$size+=$st['size'];}
                    if(strpos($n,'wp-content/')===0){
                        $f=self::target($n,$s);
                        if($f!==null){$key=JAMB_Storage::norm($f);if(isset($dest[$key]))throw new RuntimeException('Duplicate restoration destination.');$dest[$key]=true;$size+=$st['size'];self::check_parent($f,JAMB_Manual::setup());if(file_exists($f)){if(!is_file($f)||!is_readable($f)||!JAMB_Storage::filesystem()->is_writable($f))throw new RuntimeException('An existing file cannot be safely replaced.');$size+=filesize($f);}}
                    }
                }
                if($s['sql_index']===null||$s['expected_tables']<1)throw new RuntimeException('Archive database is missing.');
                // A file must not also be the parent directory of another archived file.
                foreach($dest as $f=>$unused){$parent=dirname($f);while($parent!=='.'&&$parent!==dirname($parent)){if(isset($dest[$parent]))throw new RuntimeException('Conflicting file paths in archive.');$parent=dirname($parent);}}
                $free=disk_free_space(JAMB_Manual::setup());if($free!==false&&$free<$size)throw new RuntimeException('Not enough local storage to verify and prepare the backup.');
                JAMB_Storage::mkdir(self::work($s));self::save($s);return self::progress($s);
            }finally{$z->close();}
        });});
    }
    static function verify_step($s,$end){
        $z=self::zip(self::archive($s));
        try{
            $a=json_decode($z->getFromName('checksums.json',33554432)?:'',true);
            while($s['index']<$s['total']&&microtime(true)<$end){
                $i=$s['index'];$n=$z->getNameIndex($i);
                $out=null;$stage=null;
                if($n==='database.sql'||(strpos($n,'wp-content/')===0&&self::target($n,$s)!==null)){
                    $stage=self::staged($s,$i);
                    if(is_link($stage)||(file_exists($stage)&&!is_file($stage)))throw new RuntimeException('Unsafe restore staging path.');
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Stream ZIP64 data into private staging before live writes.
                    $out=fopen($stage,'wb');if(!$out)throw new RuntimeException('Cannot stage archive entry.');
                }
                try{if($n!=='checksums.json'&&(!isset($a[$n])||!hash_equals($a[$n],$z->digestEntry($n,$out))))throw new RuntimeException('Archive SHA-256 verification failed.');}
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the existing native handle promptly; no WP_Filesystem resource-close equivalent.
                finally{if(is_resource($out))fclose($out);}
                $s['index']++;
            }
            self::archive($s);
            if($s['index']===$s['total']){$s['phase']='scan';$s['sql_pos']=0;}
            self::save($s);return self::progress($s);
        }finally{$z->close();}
    }
    static function read_sql($s){
        $p=self::staged($s,$s['sql_index']);if(!is_file($p)||is_link($p))throw new RuntimeException('Staged SQL is missing.');
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Bounded restore parser, reading one statement at a time.
        $h=fopen($p,'rb');if(!$h)throw new RuntimeException('Cannot read staged SQL.');
        if(fseek($h,$s['sql_pos'])!==0){
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the opened native parser handle on a failed seek.
            fclose($h);throw new RuntimeException('Cannot seek staged SQL.');
        }
        return $h;
    }
    static function scan($s,$end){
        $mode=self::sqlmode();$h=self::read_sql($s);$done=false;
        try{
            while(microtime(true)<$end){
                $q=JAMB_Restore_SQL::statement($h,$mode);if($q===null){$done=true;break;}
                $t=$q['table'];if($q['type']==='set')continue;
                $target=self::table($t,$s);
                if($q['type']==='drop'){
                    if(($s['current']!==null&&!$s['schema'])||isset($s['tables'][$t])||in_array(strtolower($target),$s['seen'],true))throw new RuntimeException('Invalid or duplicate table sequence.');
                    $s['tables'][$t]=$target;$s['seen'][]=strtolower($target);$s['current']=$t;$s['schema']=false;
                }elseif($q['type']==='create'){
                    if($s['current']!==$t||$s['schema'])throw new RuntimeException('Unexpected CREATE in archive.');
                    $s['schema']=true;
                }elseif($s['current']!==$t||!$s['schema'])throw new RuntimeException('Unexpected INSERT in archive.');
            }
            $s['sql_pos']=ftell($h);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the existing native handle promptly; no WP_Filesystem resource-close equivalent.
        }finally{fclose($h);}
        if($done){
            global $wpdb;
            if(!$s['schema']||count($s['tables'])!==$s['expected_tables'])throw new RuntimeException('Incomplete table inventory.');
            foreach($wpdb->tables('all',true) as $core)if(!in_array($core,$s['tables'],true))throw new RuntimeException('Archive does not contain all WordPress tables.');
            $existing=self::tables();
            foreach($s['tables'] as $t){
                if(in_array(self::temp($s,$t),$existing,true)||in_array(self::temp($s,$t,true),$existing,true))throw new RuntimeException('Temporary table name already exists.');
                if(!in_array($t,$existing,true))continue;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic swap is unsafe for tables referenced by foreign keys or triggers.
                $refs=$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE (TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s AND REFERENCED_TABLE_NAME IS NOT NULL) OR (REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME=%s)',$t,$t));
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Trigger inventory for the target table.
                $triggers=$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE EVENT_OBJECT_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE=%s',$t));
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh prepared table metadata is required before an atomic restore; cached schema data is unsafe.
                $kind=$wpdb->get_var($wpdb->prepare('SELECT TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$t));
                if($wpdb->last_error||$refs===null||$triggers===null||$kind!=='BASE TABLE'||(int)$refs||(int)$triggers)throw new RuntimeException('Target table has foreign keys or triggers, or metadata cannot be read.');
            }
            $s['phase']='db';$s['sql_pos']=0;$s['current']=null;
        }
        self::save($s);return self::progress($s);
    }
    static function db($s,$end){
        global $wpdb;
        // Mark this batch before writing. An interrupted, uncertain INSERT is never replayed.
        $mode=self::sqlmode();$h=self::read_sql($s);$done=false;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the existing native handle promptly; no WP_Filesystem resource-close equivalent.
        $pending=$s;$pending['phase']='db_working';try{self::save($pending);}catch(Throwable $e){fclose($h);throw $e;}
        $batchPrefix=null;$tuples=[];$batchBytes=0;
        $flush=static function()use(&$batchPrefix,&$tuples,&$batchBytes){
            if($tuples)self::query($batchPrefix.implode(',',$tuples));
            $batchPrefix=null;$tuples=[];$batchBytes=0;
        };
        try{
            while(microtime(true)<$end){
                $q=JAMB_Restore_SQL::statement($h,$mode);if($q===null){$done=true;break;}
                if($q['type']==='set'||$q['type']==='drop'){$flush();continue;}
                $src=$q['table'];$target=$s['tables'][$src]??null;if(!$target)throw new RuntimeException('Unexpected table in staged SQL.');
                $stage=self::temp($s,$target);
                if($q['type']==='create'){
                    $flush();$header='CREATE TABLE '.self::qi($src);
                    self::query('CREATE TABLE '.self::qi($stage).substr($q['sql'],strlen($header)));
                    if(($q['engine']??null)!==null){
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify the server did not silently substitute an unavailable engine.
                        $actual=$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$stage));
                        if(!is_string($actual)||$wpdb->last_error||strcasecmp($actual,$q['engine'])!==0)throw new RuntimeException(esc_html(self::tr('The database could not preserve the storage engine of table ','La base de datos no pudo conservar el motor de la tabla ').$target.' ('.$q['engine'].').'));
                    }
                    continue;
                }
                [$cols,$vals]=JAMB_Restore_SQL::decodeInsert($q['sql'],$src);
                $from=$s['source_prefix'];$to=$s['target_prefix'];
                if($from!==$to){
                    $key=$src===$from.'options'?'option_name':($src===$from.'usermeta'?'meta_key':null);
                    $i=$key!==null?array_search($key,$cols,true):false;
                    if($i!==false&&is_string($vals[$i])&&($key==='option_name'?$vals[$i]===$from.'user_roles':strpos($vals[$i],$from)===0))$vals[$i]=$to.substr($vals[$i],strlen($from));
                }
                $vals=JAMB_Relocation::values($src,$cols,$vals,$s);
                // UNHEX returns the original binary string, not a numeric hexadecimal literal.
                $values=array_map(static function($v){return $v===null?'NULL':"UNHEX('".bin2hex($v)."')";},$vals);
                $prefix='INSERT INTO '.self::qi($stage).' ('.implode(',',array_map([__CLASS__,'qi'],$cols)).') VALUES ';
                $tuple='('.implode(',',$values).')';
                if($batchPrefix!==$prefix||$batchBytes+strlen($tuple)+strlen($prefix)>524288||count($tuples)>=250)$flush();
                $batchPrefix=$prefix;$tuples[]=$tuple;$batchBytes+=strlen($tuple)+1;
                if($batchBytes>=524288)$flush();
                $s['rows']++;
            }
            $flush();
            $s['sql_pos']=ftell($h);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the existing native handle promptly; no WP_Filesystem resource-close equivalent.
        }finally{fclose($h);}
        if($done){
            // Preserve the live storage identifier and uploads location across a database replacement.
            $options=self::temp($s,$wpdb->prefix.'options');
            $keep=['jamb_manual_storage_id'=>get_option('jamb_manual_storage_id'),'upload_path'=>get_option('upload_path',''),'upload_url_path'=>get_option('upload_url_path',''),'jamb_manual_verified'=>get_option('jamb_manual_verified',[])];
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Inspect the staged options table before publication.
            $staged=$wpdb->get_results($wpdb->prepare('SELECT option_name, option_value FROM %i WHERE option_name IN (%s,%s,%s)',$options,'active_plugins','home','siteurl'),OBJECT_K);
            if(!$staged||$wpdb->last_error||!isset($staged['home'],$staged['siteurl'])||$staged['home']->option_value!==($s['relocation']['home']??get_option('home'))||$staged['siteurl']->option_value!==($s['relocation']['site']??get_option('siteurl')))throw new RuntimeException('Staged website identity differs from the current site.');
            $raw=$staged['active_plugins']->option_value??'a:0:{}';
            $plugins=is_serialized($raw)?unserialize($raw,['allowed_classes'=>false]):false;
            if(!is_array($plugins))throw new RuntimeException('Invalid active plugins option.');
            foreach($plugins as $pluginName)if(!is_string($pluginName))throw new RuntimeException('Invalid plugin list.');
            $plugins=array_values(array_diff($plugins,['jam-backup/jam-backup.php']));
            $plugin=plugin_basename(dirname(__DIR__).'/javier-amis-backup.php');
            if(!in_array($plugin,$plugins,true))$plugins[]=$plugin;$keep['active_plugins']=$plugins;
            foreach($keep as $key=>$v){
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write only job-owned staged options using a prepared identifier and values.
                $result=$wpdb->query($wpdb->prepare('INSERT INTO %i (option_name,option_value,autoload) VALUES (%s,%s,%s) ON DUPLICATE KEY UPDATE option_value=VALUES(option_value)',$options,$key,maybe_serialize($v),'no'));
                if($result===false||$wpdb->last_error)throw new RuntimeException('Cannot preserve staged options.');
            }
            $s['phase']='files';$s['rollback_version']=1;
        }
        self::save($s);return self::progress($s);
    }
    static function check_parent($p,$work){
        $parent=dirname($p);$closest=$parent;
        while(!file_exists($closest)&&!is_link($closest)){$next=dirname($closest);if($next===$closest)throw new RuntimeException('Invalid destination directory.');$closest=$next;}
        if(is_link($closest)||!is_dir($closest)||!JAMB_Storage::filesystem()->is_writable($closest))throw new RuntimeException('Destination directory is not writable.');
        // Same filesystem publication (no non-atomic copy fallback to live web files).
        $a=stat($work);$b=stat($closest);
        if(!$a||!$b||$a['dev']!==$b['dev']||(PHP_OS_FAMILY==='Windows'&&strcasecmp(substr(realpath($work),0,2),substr(realpath($closest),0,2))!==0))throw new RuntimeException('Restore storage and destination must be on the same filesystem.');
        return $parent;
    }
    static function parent($p,$s){
        $parent=self::check_parent($p,self::work($s));
        if(!is_dir($parent)&&!wp_mkdir_p($parent))throw new RuntimeException('Cannot create destination directory.');
        if(!is_dir($parent)||is_link($parent))throw new RuntimeException('Invalid destination directory.');
    }
    static function files($s,$end){
        $z=self::zip(self::archive($s));
        try{
            $a=json_decode($z->getFromName('checksums.json',33554432)?:'',true);
            while($s['apply']<$s['total']&&microtime(true)<$end){
                $i=$s['apply'];$n=$z->getNameIndex($i);
                if(strpos($n,'wp-content/')===0&&($p=self::target($n,$s))!==null){
                    if(($s['rollback_version']??null)===1){
                        JAMB_Restore_Rollback::publish($s,$i,$n,$p,$a[$n]);
                        $s['apply']++;continue;
                    }
                    $stage=self::staged($s,$i);$old=self::before($s,$i);
                    self::parent($p,$s);self::target($n,$s);
                    if(is_link($p)||is_link($stage)||is_link($old)||(file_exists($p)&&!is_file($p)))throw new RuntimeException('Unsafe restore file destination.');
                    if(is_file($stage)){
                        // Save the previous version before replacing an active file. Private copies are kept until database publication.
                        if(is_file($p)&&!is_file($old)){
                            $tmp=$old.'.tmp';if(is_link($tmp)||(file_exists($tmp)&&!is_file($tmp)))throw new RuntimeException('Invalid rollback path.');
                            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- Preserve original file in denied local staging; no public temporary files.
                            if(!copy($p,$tmp))throw new RuntimeException('Cannot preserve the previous file.');clearstatcache(true,$tmp);clearstatcache(true,$p);if(filesize($tmp)!==filesize($p))throw new RuntimeException('Cannot preserve the previous file.');
                            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Publish rollback copy atomically.
                            if(!rename($tmp,$old))throw new RuntimeException('Cannot preserve the previous file.');
                        }
                        $mode=is_file($p)?fileperms($p)&0777:(defined('FS_CHMOD_FILE')?FS_CHMOD_FILE:0644);
                        if(!JAMB_Storage::filesystem()->chmod($stage,$mode))throw new RuntimeException('Cannot set restored file permissions.');
                        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomically replace one local file on the same filesystem.
                        if(!rename($stage,$p))throw new RuntimeException('Cannot publish restored file.');
                    }elseif(!is_file($p)||!hash_equals($a[$n],hash_file('sha256',$p)))throw new RuntimeException('Cannot resume previously published file.');
                }
                $s['apply']++;
            }
            if($s['apply']===$s['total'])$s['phase']='commit';
            self::save($s);return self::progress($s);
        }finally{$z->close();}
    }
    static function commit($s){
        $existing=self::tables();$pairs=[];$old=[];
        foreach($s['tables'] as $t){
            $stage=self::temp($s,$t);$prev=self::temp($s,$t,true);
            if(!in_array($stage,$existing,true))throw new RuntimeException('Staged database table missing; verify the restoration before retrying.');
            if(in_array($prev,$existing,true))throw new RuntimeException('Rollback database table already exists.');
            if(in_array($t,$existing,true)){$pairs[]=self::qi($t).' TO '.self::qi($prev);$old[]=$prev;}
            $pairs[]=self::qi($stage).' TO '.self::qi($t);
        }
        // Mark the point of no return. A single MySQL RENAME TABLE publishes all tables.
        $s['phase']='committing';$s['old_tables']=$old;self::save($s);
        self::query('RENAME TABLE '.implode(', ',$pairs));
        $s['phase']='published';self::save($s);
        return self::finish($s);
    }
    static function finish($s){
        // Handle a request interrupted immediately after the atomic rename.
        if($s['phase']==='committing'){
            $existing=self::tables();$remaining=0;$live=0;
            foreach($s['tables'] as $t){if(in_array(self::temp($s,$t),$existing,true))$remaining++;if(in_array($t,$existing,true))$live++;}
            if($remaining===count($s['tables'])){$s['phase']='commit';self::save($s);return self::progress($s);}
            if($remaining!==0||$live!==count($s['tables']))throw new RuntimeException('Database publication state is uncertain. Do not retry blindly.');
        }
        wp_cache_flush();
        // Keep the old database and files until publication succeeds, then remove only job-owned temporary data.
        foreach($s['old_tables']??[] as $t){if(!preg_match('/^jamb_old_[a-f0-9]{40}$/D',$t))throw new RuntimeException('Invalid temporary table name.');self::drop_temporary($t);}
        $dir=self::work($s);if(is_dir($dir)&&!is_link($dir)&&!JAMB_Storage::filesystem()->delete($dir,true,'d'))throw new RuntimeException('Restoration published; temporary files could not be removed.');
        if(!JAMB_Manual::remove_file(self::path()))throw new RuntimeException('Restoration published; cannot clear job state.');
        return ['phase'=>'done','file'=>$s['file']];
    }
    static function step(){
        JAMB_Manual::run(function(){self::authorize();return JAMB_Manual::lock(function(){
            $s=self::state();if(!$s)throw new RuntimeException('No restoration in progress.');
            global $wpdb;if($s['target_prefix']!==$wpdb->prefix)throw new RuntimeException('Target database prefix changed during restore.');
            if(isset($s['relocation'])&&in_array($s['phase'],['verify','scan','db','files','commit'],true)){
                $r=$s['relocation'];
                if(JAMB_Relocation::url(get_option('home'))!==$r['home']||JAMB_Relocation::url(get_option('siteurl'))!==$r['site']||JAMB_Relocation::path(ABSPATH)!==$r['root'])throw new RuntimeException(esc_html(self::tr('Destination changed during restoration. Cancel and restart.','El destino cambió durante la restauración. Cancela y vuelve a iniciar.')));
            }
            $end=JAMB_Fast_Backup::deadline();
            switch($s['phase']){
                case 'verify':return self::verify_step($s,$end);
                case 'scan':return self::scan($s,$end);
                case 'db':return self::db($s,$end);
                case 'db_working':throw new RuntimeException(esc_html(self::tr('The database preparation was interrupted. Cancel and restart; live tables have not been replaced.','Se interrumpió la preparación de la base de datos. Cancela y vuelve a iniciar; no se han reemplazado las tablas activas.')));
                case 'files':return self::files($s,$end);
                case 'commit':return self::commit($s);
                case 'cancelling':return JAMB_Restore_Rollback::advance($s,$end);
                case 'committing':case 'published':return self::finish($s);
            }
            throw new RuntimeException('Unknown restore phase.');
        });});
    }
    static function cancel(){
        JAMB_Manual::run(function(){self::authorize();return JAMB_Manual::lock(function(){
            $s=self::state();if(!$s)return ['phase'=>'cancelled','file'=>''];
            global $wpdb;if($s['target_prefix']!==$wpdb->prefix)throw new RuntimeException('Target database prefix changed during restore.');
            if(!self::can_cancel($s))throw new RuntimeException(esc_html(self::tr('The final database publication has begun, or this older operation lacks a rollback journal. Resume instead.','La publicación final de la base de datos ha comenzado o esta operación antigua no tiene registro para deshacer cambios. Reanuda la restauración.')));
            if($s['phase']!=='cancelling'){
                $s['cancel_from']=$s['phase'];$s['phase']='cancelling';$s['reverted']=0;$s['cancel_table']=0;self::save($s);
            }
            return JAMB_Restore_Rollback::advance($s,JAMB_Fast_Backup::deadline());
        });});
    }
}
