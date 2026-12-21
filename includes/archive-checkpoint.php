<?php
if(!defined('ABSPATH'))exit;
/** The ZIP writer appends a new directory without changing the previous committed prefix. */
final class JAMB_Archive_Checkpoint {
 static function size($p){clearstatcache(true,$p);if(is_link($p)||!is_file($p))throw new RuntimeException('Archivo parcial inseguro o ausente.');$n=filesize($p);if(!is_int($n)||$n<0)throw new RuntimeException('Tamaño de archivo parcial inválido.');return $n;}
 static function prepare($p,$s){
  clearstatcache(true,$p);
  if(is_link($p)||(file_exists($p)&&!is_file($p)))throw new RuntimeException('Archivo parcial inseguro.');
  // Old incomplete jobs do not have a durable archive/queue correspondence; refuse to guess.
  if(!array_key_exists('archive_committed',$s)&&is_file($p))throw new RuntimeException('Copia parcial antigua sin punto de control seguro. Cancela solamente esta operación y crea una copia nueva.');
  $expected=$s['archive_committed']??0;if(!is_int($expected)||$expected<0)throw new RuntimeException('Punto de control de archivo inválido.');
  if(!is_file($p)){if($expected!==0||isset($s['entry_write']))throw new RuntimeException('Falta el archivo parcial confirmado.');return false;}
  if(isset($s['entry_write'])){$w=$s['entry_write'];if(($w['base']??null)!==$expected||!is_int($w['offset']??null)||$w['offset']<0||!is_string($w['name']??null))throw new RuntimeException('Invalid ZIP64 writing checkpoint.');$expected+=50+strlen($w['name'])+$w['offset'];}
  $actual=self::size($p);if($actual<$expected)throw new RuntimeException('Archivo parcial truncado antes del punto de control.');
 // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Recovery truncates and flushes the existing local binary file at its durable checkpoint; a native handle is required.
  if($actual>$expected){$h=fopen($p,'r+b');if(!$h)throw new RuntimeException('No se puede recuperar archivo parcial.');try{if(!ftruncate($h,$expected)||!fflush($h))throw new RuntimeException('No se pudo recuperar el punto de control ZIP64.');}finally{fclose($h);}clearstatcache(true,$p);return true;}
  return false;
 }
}
