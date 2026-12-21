<?php
if(!defined('ABSPATH'))exit;
/** Checkpointed sealing. Called exclusively while the global operation lock is held. */
final class JAMB_Finalize {
 // A time-limited batch amortizes ZIP directory parsing and job-state writes.
 const MAX_ENTRIES_PER_BATCH=10000;
 static function fingerprint($p){clearstatcache(true,$p);$v=stat($p);if(!$v||is_link($p)||!is_file($p))throw new RuntimeException('Invalid archive.');return array_intersect_key($v,array_flip(['dev','ino','size','mtime','ctime']));}
 static function advance($path,&$s,$end){
  if(is_link($path)||!is_file($path))throw new RuntimeException('ZIP inválido.');
  $f=$s['finalize']??['phase'=>'hash','index'=>0,'hashes'=>[]];
  if($f['phase']==='hash'){
   $identity=self::fingerprint($path);
   if(isset($f['source'])&&$f['source']!==$identity)throw new RuntimeException('El archivo cambió durante la comprobación.');
   if(!isset($f['source'])&&$f['index']>0)$f=['phase'=>'hash','index'=>0,'hashes'=>[]];
   $f['source']=$identity;
  }
  // If the process died while appending checksums, discard only the uncommitted tail.
  // The already calculated entry hashes are checked again before publication.
  if($f['phase']==='seal'&&isset($s['archive_committed'])){
   if(($f['source']['size']??null)!==$s['archive_committed'])throw new RuntimeException('Punto de control de archivo inválido.');
   JAMB_Archive_Checkpoint::prepare($path,$s);
   // A previous truncation can have changed timestamps even if no tail remains.
   // The stored digests are authoritative here: every entry is checked in the verify phase.
   $f['source']=self::fingerprint($path);$s['finalize']=$f;
  }
  $z=JAMB_Zip::make();
  if($z->open($path,JAMB_Zip::CHECKCONS)!==true)throw new RuntimeException('ZIP inválido.');
  try{
   $f['total']=$z->numFiles;
   if($f['phase']==='hash'){
    $i=0;while($f['index']<$z->numFiles&&$i++<self::MAX_ENTRIES_PER_BATCH&&microtime(true)<$end){$n=$z->getNameIndex($f['index']);if($n!=='checksums.json'){$digest=self::bounded($path,$z,$n,$z->statIndex($f['index']),$f,$end);if($digest===null)break;$f['hashes'][$n]=$digest;}$f['index']++;}
    if($f['index']<$z->numFiles){$s['finalize']=$f;return null;}
    $f['phase']='seal';$s['finalize']=$f;return null;
   }
   if($f['phase']==='seal'){
    // A previous request may have sealed the ZIP before persisting its state.
    $existing=$z->getNameIndex($z->numFiles-1);
    $json=wp_json_encode($f['hashes']);
    if(!is_string($json)||strlen($json)>33554432)throw new RuntimeException('Error de integridad.');
    if($existing==='checksums.json'&&$z->getFromName('checksums.json',33554432)===$json){
     $s['finalize']=['phase'=>'verify','index'=>0,'seen'=>[],'bytes'=>0,'fingerprint'=>self::fingerprint($path)];return null;
    }
    if(isset($f['source'])&&$f['source']!==self::fingerprint($path))throw new RuntimeException('El archivo cambió durante la comprobación.');
    $z->close();$z=null;$z=JAMB_Zip::make();if($z->open($path,JAMB_Zip::CREATE)!==true)throw new RuntimeException('ZIP inválido.');
    $json=wp_json_encode($f['hashes']);if(!is_string($json)||strlen($json)>33554432||!$z->addFromString('checksums.json',$json)||!$z->close())throw new RuntimeException('Error de integridad.');$z=null;
    $s['finalize']=['phase'=>'verify','index'=>0,'seen'=>[],'bytes'=>0,'fingerprint'=>self::fingerprint($path)];return null;
   }
   if(($f['fingerprint']??null)!==self::fingerprint($path))throw new RuntimeException('El archivo cambió durante la comprobación.');
   $m=json_decode($z->getFromName('manifest.json',1048576)?:'',true);$a=json_decode($z->getFromName('checksums.json',33554432)?:'',true);
   if(!is_array($m)||($m['format']??'')!=='JAM'||($m['version']??0)!==1||!is_array($a)||!isset($a['manifest.json'],$a['database.sql'])||count($a)!==$z->numFiles-1)throw new RuntimeException('Formato JAM no válido.');
   if(($m['scope']??'full')!=='full')throw new RuntimeException('Alcance JAM desconocido.');
   $i=0;while($f['index']<$z->numFiles&&$i++<self::MAX_ENTRIES_PER_BATCH&&microtime(true)<$end){
    $n=$z->getNameIndex($f['index']);$key=strtolower($n);$st=$z->statIndex($f['index']);$ops=0;$attr=0;
    if(isset($f['seen'][$key])||preg_match('~[\\\\:\x00-\x1f]|(?:^|/)(?:\.{1,2}|)(?:/|$)~',$n)||(!in_array($n,['manifest.json','checksums.json','database.sql'],true)&&strpos($n,'wp-content/')!==0))throw new RuntimeException('Ruta ZIP insegura: '.$n);
    if($z->getExternalAttributesIndex($f['index'],$ops,$attr)&&(($attr>>16)&0170000)===0120000)throw new RuntimeException('Enlace simbólico no permitido.');
    if($n!=='checksums.json'){$digest=self::bounded($path,$z,$n,$st,$f,$end);if($digest===null)break;if(!isset($a[$n])||!is_string($a[$n])||!hash_equals($a[$n],$digest))throw new RuntimeException('Integridad incorrecta: '.$n);}
    $f['seen'][$key]=1;$f['bytes']+=$st['size'];$f['index']++;
   }
   $s['finalize']=$f;if($f['index']<$z->numFiles)return null;
   if($f['fingerprint']!==self::fingerprint($path))throw new RuntimeException('El archivo cambió durante la comprobación.');
   return ['manifest'=>$m,'bytes'=>$f['bytes'],'entries'=>$z->numFiles];
  }finally{if($z!==null)$z->close();}
 }
 // Recovery of an already renamed archive: never seal or rename it again.
 static function recover_published($path,&$s,$end){
  if(is_link($path)||!is_file($path))throw new RuntimeException('ZIP inválido.');
  if(empty($s['finalize']['published_recovery'])){
   $s['finalize']=['phase'=>'verify','index'=>0,'seen'=>[],'bytes'=>0,'fingerprint'=>self::fingerprint($path),'published_recovery'=>true];
   return null;
  }
  $v=self::advance($path,$s,$end);
  if($v!==null){
   $m=$v['manifest'];
   if(($m['backup_job']??null)!==$s['id'])throw new RuntimeException('Identidad de copia publicada inválida.');
  }
  return $v;
 }
 static function bounded($path,$z,$n,$st,&$f,$end){if($st['size']<=JAMB_Stream_Digest::THRESHOLD)return self::digest($z,$n,$st);$state=$f['entry']??null;$digest=JAMB_Stream_Digest::step($path,$n,$st['size'],$state,$end,$z);if($state!==null)$f['entry']=$state;else unset($f['entry']);return $digest;}
 static function digest($z,$n,$st){return $z->digestEntry($n);}
}
