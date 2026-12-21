<?php
if (!defined('ABSPATH')) exit;
/** New archives live in a verified, denied directory inside the configured uploads root. */
final class JAMB_Storage {
    private static $selected=null;
    static function norm($p){$p=wp_normalize_path((string)$p);$p=$p==='/'?'/':rtrim($p,'/');return PHP_OS_FAMILY==='Windows'?strtolower($p):$p;}
    static function within($a,$b){$a=self::norm($a);$b=self::norm($b);return $a!==''&&$b!==''&&($a===$b||($b==='/'?strpos($a,'/')===0:strpos($a,$b.'/')===0));}
    static function filesystem(){
        require_once ABSPATH.'wp-admin/includes/class-wp-filesystem-base.php';
        require_once ABSPATH.'wp-admin/includes/class-wp-filesystem-direct.php';
        static $fs=null;
        if($fs===null)$fs=new WP_Filesystem_Direct(null);
        return $fs;
    }
    static function legacy(){
        // Recognize completed backups of the previous release, without creating or migrating anything there.
        $path=defined('JAMB_MANUAL_DIR')?(string)JAMB_MANUAL_DIR:dirname(rtrim(ABSPATH,'/\\')).'/jam-backup-'.substr(hash('sha256',ABSPATH),0,16);
        if($path===''||is_link($path)||!is_dir($path))return null;
        $real=realpath($path);$roots=[realpath(ABSPATH),realpath(WP_CONTENT_DIR)];
        $doc=isset($_SERVER['DOCUMENT_ROOT'])&&is_string($_SERVER['DOCUMENT_ROOT'])?realpath(sanitize_text_field(wp_unslash($_SERVER['DOCUMENT_ROOT']))):false;
        if(!$real||!$doc||!$roots[0]||!$roots[1])return null;
        $roots[]=$doc;
        foreach($roots as $root)if(self::within($real,$root)||self::within($root,$real))return null;
        $pro=defined('JAM_BACKUP_DIR')?realpath(JAM_BACKUP_DIR):realpath(dirname(rtrim(ABSPATH,'/\\')).'/javier-amis-backups-'.substr(hash('sha256',ABSPATH),0,12));
        if($pro&&(self::within($pro,$real)||self::within($real,$pro)))return null;
        return $real;
    }
    static function uploads(){
        $u=wp_upload_dir(null,false);
        if(!is_array($u)||!empty($u['error'])||empty($u['basedir'])||empty($u['baseurl']))throw new RuntimeException('WordPress uploads directory is unavailable.');
        return $u;
    }
    static function parent(){
        $u=self::uploads();return rtrim($u['basedir'],'/\\').'/javier-amis-backup';
    }
    static function location(){
        $parent=self::parent();$id=get_option('jamb_manual_storage_id','');
        if($id===''){
            add_option('jamb_manual_storage_id',bin2hex(random_bytes(32)),'',false);
            $id=get_option('jamb_manual_storage_id','');
        }
        if(!is_string($id)||!preg_match('/^[a-f0-9]{64}$/D',$id))throw new RuntimeException('Invalid private storage identifier.');
        return $parent.'/'.$id;
    }
    static function mkdir($p){
        if(is_link($p)||(!is_dir($p)&&file_exists($p)))throw new RuntimeException('Unsafe storage directory.');
        if(!is_dir($p)&&!wp_mkdir_p($p))throw new RuntimeException('Cannot create protected backup storage.');
        if(is_link($p)||!is_dir($p))throw new RuntimeException('Unsafe storage directory.');
    }
    static function marker($id){return 'JAMB-denied-'.substr(hash('sha256',$id),0,24);}
    static function protect($d,$marker){
        $fs=self::filesystem();
        $deny="<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n".'ErrorDocument 403 "'.$marker.'"'."\n";
        $rules=['.htaccess'=>$deny,'index.html'=>'','web.config'=>'<configuration><system.webServer><security><authorization><clear /><add accessType="Deny" users="*" /></authorization></security></system.webServer></configuration>'];
        foreach($rules as $name=>$value){
            $p=$d.'/'.$name;
            if(is_link($p)||(file_exists($p)&&!is_file($p)))throw new RuntimeException('Unsafe storage protection file.');
            if(!is_file($p)&&!$fs->put_contents($p,$value,0644))throw new RuntimeException('Cannot create storage protection.');
            if(is_link($p)||$fs->get_contents($p)!==$value)throw new RuntimeException('Existing storage protection differs; no backup data will be written.');
        }
    }
    static function origin($url){
        $p=wp_parse_url($url);
        if(!is_array($p)||!in_array(strtolower($p['scheme']??''),['http','https'],true)||empty($p['host'])||isset($p['user'])||isset($p['pass'])||isset($p['query'])||isset($p['fragment']))return '';
        $scheme=strtolower($p['scheme']);return $scheme.'://'.strtolower($p['host']).':'.($p['port']??($scheme==='https'?443:80));
    }
    static function probe($d,$u,$marker){
        $id=basename($d);$base=trailingslashit($u['baseurl']).'javier-amis-backup/'.$id.'/';$origin=self::origin($base);
        if($origin===''||!in_array($origin,[self::origin(site_url()),self::origin(home_url())],true))throw new RuntimeException('Cannot verify private uploads storage with a same-origin HTTP check.');
        $key='jamb_deny_'.substr(hash('sha256',$d.'|'.$base.'|'.$marker),0,30);
        if(get_transient($key)==='verified')return;
        $fs=self::filesystem();$needsControl=false;
        // Non-sensitive random probes only. Never request an actual backup over HTTP.
        foreach(['jam','sql.part','jam.part','json','tmp','lock'] as $ext){
            $token=bin2hex(random_bytes(16));$name='jamb-probe-'.$token.'.'.$ext;$p=$d.'/'.$name;
            if(file_exists($p)||is_link($p))throw new RuntimeException('Unsafe storage probe.');
            try{
                if(!$fs->put_contents($p,$token,0600))throw new RuntimeException('Cannot test storage protection.');
                $r=wp_remote_get($base.$name,['timeout'=>4,'redirection'=>0,'sslverify'=>true,'headers'=>['Cache-Control'=>'no-cache, no-store'],'limit_response_size'=>4096]);
                if(is_wp_error($r)||(int)wp_remote_retrieve_response_code($r)!==403||strpos((string)wp_remote_retrieve_body($r),$token)!==false)throw new RuntimeException('The server did not prove that backup files are protected from HTTP access. Ask your host to enable directory access denial; no new backup will be written.');
                if(strpos((string)wp_remote_retrieve_body($r),$marker)===false)$needsControl=true;
            }finally{if(is_file($p)&&!is_link($p))$fs->delete($p,false,'f');}
        }
        if($needsControl){
            $token=bin2hex(random_bytes(16));$name='jamb-control-'.$token.'.txt';$control=rtrim($u['basedir'],'/\\').'/'.$name;
            if(file_exists($control)||is_link($control))throw new RuntimeException('Unsafe storage control probe.');
            try{
                if(!$fs->put_contents($control,$token,0644))throw new RuntimeException('Cannot create non-sensitive control probe.');
                $r=wp_remote_get(trailingslashit($u['baseurl']).$name,['timeout'=>4,'redirection'=>0,'sslverify'=>true,'headers'=>['Cache-Control'=>'no-cache, no-store'],'limit_response_size'=>4096]);
                if(is_wp_error($r)||(int)wp_remote_retrieve_response_code($r)!==200||trim((string)wp_remote_retrieve_body($r))!==$token)throw new RuntimeException('Cannot distinguish directory denial from a site-wide HTTP block; no backup will be written.');
            }finally{if(is_file($control)&&!is_link($control))$fs->delete($control,false,'f');}
        }
        set_transient($key,'verified',180);
    }
    static function setup(){
        if(self::$selected!==null)return self::$selected;
        $u=self::uploads();$d=self::location();$parent=dirname($d);
        self::mkdir($u['basedir']);
        $base=realpath($u['basedir']);if(!$base)throw new RuntimeException('Cannot resolve uploads path.');
        foreach([realpath(ABSPATH.'wp-admin'),realpath(ABSPATH.'wp-includes'),realpath(WP_PLUGIN_DIR),realpath(get_theme_root())] as $reserved)if($reserved&&self::within($base,$reserved))throw new RuntimeException('Uploads must not be stored in a core, plugin or theme directory.');
        self::mkdir($parent);self::mkdir($d);
        $real=realpath($d);$realparent=realpath($parent);
        if(!$real||!$realparent||self::norm($realparent)!==self::norm($base.'/javier-amis-backup')||self::norm($real)!==self::norm($realparent.'/'.basename($d)))throw new RuntimeException('Invalid protected uploads directory.');
        foreach([realpath(ABSPATH.'wp-admin'),realpath(ABSPATH.'wp-includes'),realpath(WP_PLUGIN_DIR)] as $root)if($root&&self::within($real,$root))throw new RuntimeException('Invalid uploads storage location.');
        if(PHP_OS_FAMILY!=='Windows') {
            $mode=fileperms($real);
            if($mode===false||(($mode&0777)!==0700&&!self::filesystem()->chmod($real,0700)))throw new RuntimeException('Cannot make backup storage private.');
            clearstatcache(true,$real);$mode=fileperms($real);
            if($mode===false||($mode&0777)!==0700)throw new RuntimeException('Cannot verify private storage permissions.');
        }
        $marker=self::marker(basename($d));
        self::protect($parent,'JAMB-private-storage');self::protect($d,$marker);
        if(!self::filesystem()->is_writable($real))throw new RuntimeException('Protected backup storage is not writable.');
        self::probe($real,$u,$marker);
        $legacy=self::legacy();
        if($legacy)foreach(['.job.json','.job-manual.json','.restore-active'] as $name)if(file_exists($legacy.'/'.$name)||is_link($legacy.'/'.$name))throw new RuntimeException('Finish or cancel the pending operation using the previous version before creating a new backup.');
        return self::$selected=$real;
    }
    static function excluded($path){
        static $root=null,$legacy=null,$initialized=false;
        if(!$initialized){$root=realpath(self::parent());$legacy=self::legacy();$initialized=true;}
        $path=realpath($path);
        if($root&&$path&&self::within($path,$root))return true;
        return $legacy&&$path&&self::within($path,$legacy);
    }
    static function files($d){
        if(!$d)return [];
        return array_values(array_filter(glob($d.'/manual-*.jam')?:[],static function($p){return is_file($p)&&!is_link($p)&&preg_match('/^manual-[a-f0-9]{24}\\.jam$/D',basename($p));}));
    }
}
