<?php
if (!defined('ABSPATH')) exit;
/** Manual-only engine. Private progress is committed only after the data is flushed. */
final class JAMB_Fast_Backup {
    const VERSION = 2;
    const FILE_BATCH = 5000;
    const DB_MAX_ROWS = 1000;

    static function deadline() {
        $limit = (int) ini_get('max_execution_time');
        // Reserve time for ZIP directory and state publication on shared hosting.
        return microtime(true) + ($limit > 0 ? min(15.0, max(0.25, $limit * 0.5)) : 15.0);
    }

    static function write($h, $data) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Local bounded SQL stream; WP_Filesystem has no handle API.
        if (fwrite($h, $data) !== strlen($data)) throw new RuntimeException('Incomplete SQL write.');
    }

    static function db($s, $sql, $end) {
        global $wpdb;
        if (is_link($sql) || !is_file($sql)) throw new RuntimeException('Invalid partial SQL.');
        $size = JAMB_Archive_Checkpoint::size($sql);
        $committed = $s['sql_committed'] ?? null;
        if (!is_int($committed) || $committed < 1 || $size < $committed) throw new RuntimeException('Invalid SQL checkpoint.');
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Native local stream for append and truncate to a committed offset.
        $h = fopen($sql, 'r+b');
        if (!$h) throw new RuntimeException('Cannot open partial SQL.');
        try {
            if (($size > $committed && !ftruncate($h, $committed)) || fseek($h, $committed) !== 0) throw new RuntimeException('Cannot recover SQL checkpoint.');
            while (microtime(true) < $end && $s['table'] < count($s['tables'])) {
                $name = $s['tables'][$s['table']];
                $t = JAMB_Manual::qi($name);
                if ($s['offset'] === 0) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Export only; read fresh schema.
                    $r = $wpdb->get_row($wpdb->prepare('SHOW CREATE TABLE %i', $name), ARRAY_N);
                    if (!$r || $wpdb->last_error || stripos($r[1], 'CREATE TABLE') !== 0) throw new RuntimeException('Unsupported table schema: ' . esc_html($name));
                    self::write($h, "DROP TABLE IF EXISTS $t;\n" . $r[1] . ";\n");
                    $s['row_batch'] = 100;
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read primary-key metadata for a faster, deterministic export.
                    $indexes = $wpdb->get_results($wpdb->prepare('SHOW INDEX FROM %i WHERE Key_name = %s', $name, 'PRIMARY'), ARRAY_A);
                    if ($wpdb->last_error || !is_array($indexes)) throw new RuntimeException('Cannot read primary-key metadata.');
                    usort($indexes, static function($a,$b){return (int)$a['Seq_in_index'] <=> (int)$b['Seq_in_index'];});
                    $s['pk'] = [];
                    foreach ($indexes as $index) {
                        if (!is_string($index['Column_name'] ?? null) || $index['Column_name'] === '') throw new RuntimeException('Invalid primary-key metadata.');
                        $s['pk'][] = $index['Column_name'];
                    }
                    $s['last_key'] = null;
                    $s['keyset'] = false;
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Column metadata prevents incomplete SQL exports.
                    $columns = $wpdb->get_results($wpdb->prepare('SHOW FULL COLUMNS FROM %i', $name), ARRAY_A);
                    if ($wpdb->last_error || !$columns) throw new RuntimeException('Cannot read table column metadata.');
                    foreach ($columns as $col) {
                        if (preg_match('/\bINVISIBLE\b|(?:VIRTUAL|STORED|PERSISTENT) GENERATED/i',(string)($col['Extra']??''))) throw new RuntimeException('Unsupported invisible or generated columns: '.esc_html($name).'. Use a native database backup for this table.');
                        if (count($s['pk'])===1 && $col['Field']===$s['pk'][0] && preg_match('/^(?:tinyint|smallint|mediumint|int|bigint)(?:\b|\()/i',(string)$col['Type'])) $s['keyset']=true;
                    }
                }
                $batch = max(10, min(self::DB_MAX_ROWS, (int)($s['row_batch'] ?? 100)));
                // For common WordPress tables, use the primary index rather than growing OFFSET scans.
                if (!empty($s['keyset']) && $s['last_key'] !== null) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uncached rows for this administrator-requested backup.
                    $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE %i > %d ORDER BY %i ASC LIMIT %d', $name, $s['pk'][0], $s['last_key'], $s['pk'][0], $batch), ARRAY_A);
                } elseif (!empty($s['pk'])) {
                    $order = implode(',', array_fill(0, count($s['pk']), '%i'));
                    $params = array_merge([$name], $s['pk'], [$batch, (int)$s['offset']]);
                    if(count($params)!==substr_count($order,'%i')+3)throw new RuntimeException('Invalid backup query parameters.');
                    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic composite-key list: one table identifier, count(pk) column identifiers and two integers, passed as a supported array of replacement values.
                    $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY '.$order.' LIMIT %d OFFSET %d', $params), ARRAY_A);
                } else {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Tables without a primary key retain the legacy batched export.
                    $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i LIMIT %d OFFSET %d', $name, $batch, (int)$s['offset']), ARRAY_A);
                }
                if ($wpdb->last_error || !is_array($rows)) throw new RuntimeException('Database export query failed.');
                $buffer = ''; $bytes = 0; $count = count($rows); $prefix = null;
                foreach ($rows as $row) {
                    if ($prefix === null) $prefix = "INSERT INTO $t (" . implode(',',array_map(['JAMB_Manual','qi'], array_keys($row))) . ') VALUES (';
                    $vals = array_map(static function($v){return $v===null?'NULL':"X'".bin2hex((string)$v)."'";}, array_values($row));
                    $line = $prefix . implode(',', $vals) . ");\n";
                    $bytes += strlen($line);
                    if (strlen($buffer) + strlen($line) > 1048576 && $buffer !== '') {self::write($h,$buffer);$buffer='';}
                    if (strlen($line) >= 1048576) self::write($h,$line); else $buffer .= $line;
                    if (!empty($s['keyset'])) {
                        $v = $row[$s['pk'][0]] ?? null;
                        // PHP integers are exact for the common signed range; fall back to ordered OFFSET for other values.
                        $key = is_scalar($v) ? filter_var($v, FILTER_VALIDATE_INT) : false;
                        if ($key === false) {$s['keyset']=false;$s['last_key']=null;} else $s['last_key']=$key;
                    }
                }
                if ($buffer !== '') self::write($h,$buffer);
                $s['rows'] = ($s['rows'] ?? 0) + $count;
                if ($count < $batch) {
                    $s['table']++;$s['offset']=0;unset($s['pk'],$s['last_key'],$s['keyset']);
                } else {
                    $s['offset'] += $count;
                    // Target about 2MiB of SQL output per query, cap at 1000 rows and adapt down for large blobs.
                    $avg = max(1, (int)ceil($bytes/max(1,$count)));
                    $s['row_batch'] = max(10,min(self::DB_MAX_ROWS,intdiv(2097152,$avg),$batch*4));
                }
                unset($rows,$row,$buffer,$line,$vals);
            }
            if ($s['table'] >= count($s['tables'])) {
                self::write($h,"SET FOREIGN_KEY_CHECKS=1;\n");
                $s['phase']='files';
                $s['archive_committed']=0;
                $s['inline_hashes']=[];
            }
            $at=ftell($h);
            if (!is_int($at) || !fflush($h)) throw new RuntimeException('Cannot commit SQL checkpoint.');
            $s['sql_committed']=$at;
            JAMB_Manual::save($s);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close local SQL stream after committing data.
        } finally {fclose($h);}
        return JAMB_Manual::progress($s);
    }

    static function files($s,$sql,$part,$dir,$end) {
        global $wpdb;
        JAMB_Archive_Checkpoint::prepare($part,$s);
        $next=$s['queue']?end($s['queue']):null;
        $sqlPending=!$s['queue']&&empty($s['sql_archived']);
        $large=$next&&!is_link($next['src'])&&is_file($next['src'])&&filesize($next['src'])>JAMB_Stream_Digest::THRESHOLD;
        if (isset($s['entry_write'])||$large||$sqlPending) {
            if(!$sqlPending&&!$next)throw new RuntimeException('Invalid archive checkpoint.');
            $src=$sqlPending?$sql:$next['src'];$rel=$sqlPending?'database.sql':$next['rel'];
            $z=JAMB_Zip::make();$z->captureHashes();
            if(!$z->open($part,JAMB_Zip::CREATE,$s['archive_committed']))throw new RuntimeException('Cannot open ZIP64 partial.');
            $w=$s['entry_write']??null;
            if(!$z->writeStoredStep($src,$rel,$w,$end)){$s['entry_write']=$w;JAMB_Manual::save($s);return JAMB_Manual::progress($s);}
            if(!$z->close())throw new RuntimeException('Cannot close ZIP64 entry.');
            $s['archive_committed']=JAMB_Archive_Checkpoint::size($part);
            $s['inline_hashes']=array_replace($s['inline_hashes'],$z->writtenHashes());
            if($sqlPending)$s['sql_archived']=true;else{array_pop($s['queue']);$s['count']++;$s['bytes']+=$w['identity']['size'];}
            unset($s['entry_write']);
            JAMB_Manual::save($s);return JAMB_Manual::progress($s);
        }
        $z=JAMB_Zip::make();$z->captureHashes();
        if(!$z->open($part,JAMB_Zip::CREATE))throw new RuntimeException('Cannot open ZIP64 partial.');
        $i=0;
        while($s['queue']&&$i++<self::FILE_BATCH&&microtime(true)<$end-0.15) {
            $f=array_pop($s['queue']);$p=$f['src'];$rel=$f['rel'];
            if(is_link($p))continue;
            if(is_dir($p)){
                if(JAMB_Storage::excluded($p)||in_array(basename($p),['ai1wm-backups','javier-amis-backups','cache','upgrade','wflogs'],true)||realpath($p)===realpath($dir)||strpos(basename($p),'javier-amis-backups-')===0||strpos(basename($p),'jam-backup-')===0||(defined('JAM_BACKUP_DIR')&&realpath($p)===realpath(JAM_BACKUP_DIR)))continue;
                $items=scandir($p);if($items===false)throw new RuntimeException('Cannot read directory: '.esc_html($rel));
                foreach(array_reverse($items) as $n)if($n!=='.'&&$n!=='..')$s['queue'][]=['src'=>$p.'/'.$n,'rel'=>$rel.'/'.$n];
            }elseif(is_file($p)){
                $size=filesize($p);if($size===false)throw new RuntimeException('Cannot read file size.');
                if($size>JAMB_Stream_Digest::THRESHOLD){$s['queue'][]=$f;break;}
                if(!is_readable($p)||!$z->addFileNow($p,$rel))throw new RuntimeException('Cannot include: '.esc_html($rel));
                $s['count']++;$s['bytes']+=$size;
            }else throw new RuntimeException('Source no longer exists: '.esc_html($rel));
        }
        if(!$s['queue']&&!empty($s['sql_archived'])){
            $m=['format'=>'JAM','version'=>1,'backup_job'=>$s['id'],'scope'=>'full','scheduled'=>false,'live'=>false,'created'=>$s['started'],'home'=>get_option('home'),'siteurl'=>get_option('siteurl'),'prefix'=>$wpdb->prefix,'root'=>str_replace('\\','/',rtrim(ABSPATH,'/\\')),'wordpress'=>get_bloginfo('version'),'php'=>PHP_VERSION,'files'=>$s['count'],'tables'=>count($s['tables']),'content_sources'=>$s['content_sources'],'content_locations'=>$s['content_locations']??[],'content_urls'=>JAMB_Relocation::content_urls(),'db_consistency'=>'non-transactional-batched','excluded'=>['symlinks','cache','upgrade','wflogs','ai1wm-backups','javier-amis-backups','WordPress core','wp-config.php','JAM backup storage']];
            $json=wp_json_encode($m,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES);
            if(!is_string($json)||!$z->addFromString('manifest.json',$json))throw new RuntimeException('Cannot create manifest.');
            $s['phase']='hash';
        }
        if(!$z->close())throw new RuntimeException('Cannot close ZIP64.');
        // A batch that only enumerated directories may legitimately leave an empty file.
        $s['archive_committed']=JAMB_Archive_Checkpoint::size($part);
        $s['inline_hashes']=array_replace($s['inline_hashes'],$z->writtenHashes());
        if($s['phase']==='hash'){
            $s['finalize']=['phase'=>'seal','index'=>0,'hashes'=>$s['inline_hashes'],'source'=>JAMB_Finalize::fingerprint($part)];
            unset($s['inline_hashes']);
        }
        JAMB_Manual::save($s);return JAMB_Manual::progress($s);
    }

    static function finish($s,$part,$final,$sql,$end){
        if(is_file($final)&&!is_file($part))$v=JAMB_Finalize::recover_published($final,$s,$end);
        else $v=JAMB_Finalize::advance($part,$s,$end);
        if($v===null){JAMB_Manual::save($s);return JAMB_Manual::progress($s);}
        if(($v['manifest']['backup_job']??null)!==$s['id'])throw new RuntimeException('Archive does not belong to this operation.');
        JAMB_Manual::save($s);
        if(is_file($part)){
            if(file_exists($final)||is_link($final))throw new RuntimeException('Backup destination already exists.');
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic publication in the same private directory, after independent verification.
            if(!rename($part,$final))throw new RuntimeException('Cannot publish backup.');
        }
        JAMB_Manual::record($final);
        if(is_file($sql)&&!JAMB_Manual::remove_file($sql))throw new RuntimeException('Cannot clean temporary SQL.');
        if(!JAMB_Manual::remove_file(JAMB_Manual::statepath()))throw new RuntimeException('Cannot clear backup state.');
        return ['phase'=>'done','file'=>basename($final)];
    }
}
