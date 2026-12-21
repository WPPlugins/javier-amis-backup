<?php
if(!defined('ABSPATH'))exit;
require_once __DIR__.'/stream-inflate.php';
/** Portable SHA-256 and CRC state for bounded STORE/DEFLATE entry reads. */
final class JAMB_Stream_Digest {
 const THRESHOLD=4194304;
 const K=[0x428a2f98,0x71374491,0xb5c0fbcf,0xe9b5dba5,0x3956c25b,0x59f111f1,0x923f82a4,0xab1c5ed5,0xd807aa98,0x12835b01,0x243185be,0x550c7dc3,0x72be5d74,0x80deb1fe,0x9bdc06a7,0xc19bf174,0xe49b69c1,0xefbe4786,0x0fc19dc6,0x240ca1cc,0x2de92c6f,0x4a7484aa,0x5cb0a9dc,0x76f988da,0x983e5152,0xa831c66d,0xb00327c8,0xbf597fc7,0xc6e00bf3,0xd5a79147,0x06ca6351,0x14292967,0x27b70a85,0x2e1b2138,0x4d2c6dfc,0x53380d13,0x650a7354,0x766a0abb,0x81c2c92e,0x92722c85,0xa2bfe8a1,0xa81a664b,0xc24b8b70,0xc76c51a3,0xd192e819,0xd6990624,0xf40e3585,0x106aa070,0x19a4c116,0x1e376c08,0x2748774c,0x34b0bcb5,0x391c0cb3,0x4ed8aa4a,0x5b9cca4f,0x682e6ff3,0x748f82ee,0x78a5636f,0x84c87814,0x8cc70208,0x90befffa,0xa4506ceb,0xbef9a3f7,0xc67178f2];
 static function initial(){return [0x6a09e667,0xbb67ae85,0x3c6ef372,0xa54ff53a,0x510e527f,0x9b05688c,0x1f83d9ab,0x5be0cd19];}
 static function r($x,$n){return (($x>>$n)|($x<<(32-$n)))&0xffffffff;}
 static function blocks(&$h,$buf){$mask=0xffffffff;$len=strlen($buf);if($len%64)throw new RuntimeException('Bloque SHA-256 inválido.');for($p=0;$p<$len;$p+=64){$w=array_values(unpack('N16',substr($buf,$p,64)));for($i=16;$i<64;$i++){$x=$w[$i-15];$y=$w[$i-2];$w[$i]=($w[$i-16]+(self::r($x,7)^self::r($x,18)^($x>>3))+$w[$i-7]+(self::r($y,17)^self::r($y,19)^($y>>10)))&$mask;}[$a,$b,$c,$d,$e,$f,$g,$v]=$h;for($i=0;$i<64;$i++){$t1=($v+(self::r($e,6)^self::r($e,11)^self::r($e,25))+(($e&$f)^((~$e)&$g))+self::K[$i]+$w[$i])&$mask;$t2=((self::r($a,2)^self::r($a,13)^self::r($a,22))+(($a&$b)^($a&$c)^($b&$c)))&$mask;$v=$g;$g=$f;$f=$e;$e=($d+$t1)&$mask;$d=$c;$c=$b;$b=$a;$a=($t1+$t2)&$mask;}foreach([$a,$b,$c,$d,$e,$f,$g,$v] as $i=>$x)$h[$i]=($h[$i]+$x)&$mask;}}
 static function crc($c,$buf){static $table=null;if($table===null){$table=[];for($i=0;$i<256;$i++){$v=$i;for($j=0;$j<8;$j++)$v=($v>>1)^(($v&1)?0xedb88320:0);$table[$i]=$v;}}for($i=0,$n=strlen($buf);$i<$n;$i++)$c=($c>>8)^$table[($c^ord($buf[$i]))&255];return $c;}
 static function nativeAvailable(){static $ok=null;if($ok!==null)return $ok;try{foreach(['sha256','crc32b'] as $alg){$h=hash_init($alg);hash_update($h,'JAM');$v=unserialize(serialize($h),['allowed_classes'=>['HashContext']]);if(!($v instanceof HashContext)||hash_final($v)!==hash($alg,'JAM'))return $ok=false;}return $ok=true;}catch(Throwable $e){return $ok=false;}}
 static function nativeStored($path,$n,$meta,&$state,$end){
  $size=$meta['size'];$offset=0;$sha=hash_init('sha256');$crc=hash_init('crc32b');
  if($state){if(($state['name']??null)!==$n||($state['size']??null)!==$size||!is_int($state['offset']??null)||$state['offset']<0||$state['offset']>$size)throw new RuntimeException('Punto de control de hash inválido.');if(($state['php']??null)===PHP_VERSION_ID){$a=base64_decode($state['sha_native']??'',true);$b=base64_decode($state['crc_native']??'',true);if($a===false||$b===false||strlen($a)>4096||strlen($b)>4096)throw new RuntimeException('Punto de control de hash inválido.');$sha=unserialize($a,['allowed_classes'=>['HashContext']]);$crc=unserialize($b,['allowed_classes'=>['HashContext']]);if(!($sha instanceof HashContext)||!($crc instanceof HashContext))throw new RuntimeException('Punto de control de hash inválido.');$offset=$state['offset'];}}
  // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Native bounded binary stream required for checkpointed ZIP64 reads.
  $h=fopen($path,'rb');if(!$h)throw new RuntimeException('No se puede leer entrada.');try{if(fseek($h,$meta['start']+$offset)!==0)throw new RuntimeException('Posición de entrada inválida.');while($offset<$size&&microtime(true)<$end){
   // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Native bounded binary stream required for checkpointed ZIP64 reads.
   $buf=fread($h,min(1048576,$size-$offset));if($buf===false||$buf==='')throw new RuntimeException('ZIP truncado.');hash_update($sha,$buf);hash_update($crc,$buf);$offset+=strlen($buf);}
   if($offset===$size){if(hash_final($crc)!==sprintf('%08x',$meta['crc']))throw new RuntimeException('CRC o tamaño incorrecto.');$state=null;return hash_final($sha);}
   $state=['native'=>true,'name'=>$n,'size'=>$size,'offset'=>$offset,'php'=>PHP_VERSION_ID,'sha_native'=>base64_encode(serialize($sha)),'crc_native'=>base64_encode(serialize($crc))];return null;
  // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Native bounded binary stream required for checkpointed ZIP64 reads.
  }finally{fclose($h);}
 }
 static function step($path,$n,$size,&$state,$end,$openedZip=null){
  if(PHP_INT_SIZE<8||$size>intdiv(PHP_INT_MAX,8))throw new JAMB_Export_Permanent_Error('La verificación de entradas grandes requiere PHP de 64 bits.');
  // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception propagation, not HTML output; shared recovery code also runs without WordPress; escape at the HTML sink and serialize JSON messages as text.
  $zip=$openedZip??new JAMB_Stream_Zip();try{if($openedZip===null&&!$zip->open($path,JAMB_Zip::CHECKCONS))throw new RuntimeException('ZIP inválido.');$meta=$zip->entryRange($n);}catch(Throwable $e){throw new JAMB_Export_Permanent_Error('No se puede guardar el progreso de la entrada grande en este archivo.',0,$e);}finally{if($openedZip===null)$zip->close();}
  if($meta['size']!==$size)throw new RuntimeException('Tamaño de entrada inválido.');
  // Native hash contexts are optional and checkpointed only in private job state.
  // Retain the portable algorithm for old checkpoints and unsupported PHP builds.
  if($meta['method']===0&&(!$state||isset($state['native']))&&self::nativeAvailable())return self::nativeStored($path,$n,$meta,$state,$end);
  if(isset($state['native']))$state=null; // PHP changed: restart this entry safely.
  if(!$state)$state=['name'=>$n,'offset'=>0,'sha'=>self::initial(),'crc'=>0xffffffff,'tail'=>'','method'=>$meta['method']];
  if($state['name']!==$n||$state['offset']<0||$state['offset']>$size||count($state['sha'])!==8||($state['method']??0)!==$meta['method'])throw new RuntimeException('Punto de control de hash inválido.');
  $tail=base64_decode($state['tail']??'',true);if($tail===false||strlen($tail)!==$state['offset']%64)throw new RuntimeException('Punto de control de hash inválido.');
  // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Native bounded binary streams require resource handles, seeks and incremental writes; WP_Filesystem has no streaming resource API.
  $h=fopen($path,'rb');if(!$h)throw new RuntimeException('No se puede leer entrada.');
  try{
   $inflate=$meta['method']===8?new JAMB_Stream_Inflate($h,$meta['start'],$meta['compressed'],$state['inflate']??null):null;
   if(!$inflate&&fseek($h,$meta['start']+$state['offset'])!==0)throw new RuntimeException('Posición de entrada inválida.');
   // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Native bounded binary streams require resource handles, seeks and incremental writes; WP_Filesystem has no streaming resource API.
   while(microtime(true)<$end){$left=$size-$state['offset'];if($inflate){$buf=$inflate->read($end,$left);$state['inflate']=$inflate->state();$done=$inflate->done();}else{$take=min(65536,$left);$buf='';while(strlen($buf)<$take){$v=fread($h,$take-strlen($buf));if($v===false||$v==='')throw new RuntimeException('ZIP truncado.');$buf.=$v;}$done=$take===$left;}
    $state['crc']=self::crc($state['crc'],$buf);$state['offset']+=strlen($buf);$block=$tail.$buf;$whole=strlen($block)-strlen($block)%64;if($whole)self::blocks($state['sha'],substr($block,0,$whole));$tail=substr($block,$whole);$state['tail']=base64_encode($tail);
    if($done){if($state['offset']!==$size||($state['crc']^0xffffffff)!==$meta['crc'])throw new RuntimeException('CRC o tamaño incorrecto: '.$n);$bits=$size*8;$tail.="\x80".str_repeat("\0",(56-(strlen($tail)+1)%64+64)%64).pack('NN',intdiv($bits,4294967296),$bits&0xffffffff);self::blocks($state['sha'],$tail);$digest=bin2hex(pack('N*',...$state['sha']));$state=null;return $digest;}
   }return null;
  // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Native bounded binary streams require resource handles, seeks and incremental writes; WP_Filesystem has no streaming resource API.
  }finally{fclose($h);}
 }
}
