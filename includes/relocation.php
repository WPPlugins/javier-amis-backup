<?php
if (!defined('ABSPATH')) exit;
/** Independently implemented, single-pass relocation of URLs and paths, with byte-safe serialization. */
final class JAMB_Relocation {
    static function tr($en,$es){return JAMB_Manual::tr($en,$es);}
    static function url($v){
        if(!is_string($v)||strlen($v)>4096||preg_match('~[\x00-\x20<>"\\\\]~',$v))throw new RuntimeException('Invalid site URL in relocation metadata.');
        $p=wp_parse_url($v);
        if(!is_array($p)||!in_array(strtolower($p['scheme']??''),['http','https'],true)||empty($p['host'])||isset($p['user'])||isset($p['pass'])||isset($p['query'])||isset($p['fragment'])||(isset($p['port'])&&($p['port']<1||$p['port']>65535)))throw new RuntimeException('Unsupported site URL.');
        return rtrim($v,'/');
    }
    static function path($p){
        if(!is_string($p)||strlen($p)>4096||preg_match('/[\x00-\x1f]/',$p))return '';
        $p=rtrim(str_replace('\\','/',$p),'/');
        if(strlen($p)<3||!preg_match('~^(?:[A-Za-z]:/|/).+~D',$p)||preg_match('~(?:^|/)\.{1,2}(?:/|$)~',$p))return '';
        return $p;
    }
    static function content_urls(){
        $u=wp_upload_dir(null,false);
        return ['content'=>content_url(),'plugins'=>plugins_url(),'uploads'=>is_array($u)?($u['baseurl']??''):''];
    }
    static function add(&$pairs,$from,$to){
        if($from===''||$to==='')return;
        if(!array_key_exists($from,$pairs))$pairs[$from]=$to;
    }
    static function url_pairs(&$pairs,$from,$to){
        $from=self::url($from);$to=self::url($to);
        $source=substr($from,strpos($from,'://')+3);$target=substr($to,strpos($to,'://')+3);
        // Keep the destination scheme. Protocol-relative inputs remain protocol-relative.
        foreach(['http://'.$source,'https://'.$source,'//'.$source] as $v){
            $dest=$from===$to?$v:(strpos($v,'//')===0?'//'.$target:$to);
            self::add($pairs,$v,$dest);
            self::add($pairs,str_replace('/','\\/',$v),str_replace('/','\\/',$dest));
            self::add($pairs,rawurlencode($v),rawurlencode($dest));
            self::add($pairs,urlencode($v),urlencode($dest));
            // Some stored strings use lower-case URL escape digits.
            $lo=static function($s){return preg_replace_callback('/%[0-9A-F]{2}/',static function($m){return strtolower($m[0]);},$s);};
            self::add($pairs,$lo(rawurlencode($v)),$lo(rawurlencode($dest)));
        }
    }
    static function path_pairs(&$pairs,$from,$to){
        $a=self::path($from);$b=self::path($to);
        if($a===''||$b==='')return;
        self::add($pairs,$a,$b);
        self::add($pairs,str_replace('/','\\/',$a),str_replace('/','\\/',$b));
        if(preg_match('~^[A-Za-z]:/~',$a)){
            $native=str_replace('/','\\',$a);$dest=preg_match('~^[A-Za-z]:/~',$b)?str_replace('/','\\',$b):$b;
            self::add($pairs,$native,$dest);
            self::add($pairs,str_replace('\\','\\\\',$native),str_replace('\\','\\\\',$dest));
        }
    }
    static function plan($m,$mapping){
        $oldHome=self::url($m['home']??null);$oldSite=self::url($m['siteurl']??null);
        $home=self::url(get_option('home'));$site=self::url(get_option('siteurl'));
        $urls=[];$paths=[];
        // Specific content URLs go first, then home/site; exact ties favor the public home URL.
        $oldUrls=is_array($m['content_urls']??null)?$m['content_urls']:[];
        $newUrls=self::content_urls();
        if(($oldUrls['content']??'')===''&&!empty($m['root'])&&(!isset($m['content_sources']['wp-content'])||self::path($m['content_sources']['wp-content'])===self::path($m['root'].'/wp-content')))$oldUrls['content']=$oldSite.'/wp-content';
        if(!empty($oldUrls['content'])){
            if(empty($oldUrls['plugins']))$oldUrls['plugins']=rtrim($oldUrls['content'],'/').'/plugins';
            if(empty($oldUrls['uploads']))$oldUrls['uploads']=rtrim($oldUrls['content'],'/').'/uploads';
        }
        foreach(['plugins','uploads','content'] as $label)if(!empty($oldUrls[$label])&&!empty($newUrls[$label]))self::url_pairs($urls,$oldUrls[$label],$newUrls[$label]);
        self::url_pairs($urls,$oldHome,$home);self::url_pairs($urls,$oldSite,$site);
        // Map explicitly-known core paths when a destination separates public URL and WordPress URL.
        foreach(['wp-admin','wp-includes'] as $name)self::url_pairs($urls,$oldSite.'/'.$name,$site.'/'.$name);
        foreach((array)($m['content_locations']??[]) as $item)if(is_array($item)&&is_string($item['archive']??null)&&isset($mapping[$item['archive']]))self::path_pairs($paths,$item['path']??null,$mapping[$item['archive']]);
        foreach((array)($m['content_sources']??[]) as $rel=>$source)if(isset($mapping[$rel]))self::path_pairs($paths,$source,$mapping[$rel]);
        if(isset($m['content_sources']['wp-content'])||!empty($m['root'])){
            $root=$m['content_sources']['wp-content']??(rtrim($m['root'],'/\\').'/wp-content');
            if(is_string($root))self::path_pairs($paths,$root,$mapping['wp-content']);
            if(is_string($root))foreach(['plugins','mu-plugins','themes','uploads'] as $part)if(isset($mapping['wp-content/'.$part]))self::path_pairs($paths,rtrim($root,'/\\').'/'.$part,$mapping['wp-content/'.$part]);
        }
        self::path_pairs($paths,$m['root']??null,realpath(ABSPATH)?:ABSPATH);
        // Preserve unchanged pairs while sorting, to prevent a broader mapping rewriting a more specific unchanged URL/path.
        $pairs=$urls+$paths;
        uksort($pairs,static function($a,$b){return strlen($b)<=>strlen($a);});
        $changed=false;foreach($pairs as $a=>$b)if($a!==$b){$changed=true;break;}
        return ['home'=>$home,'site'=>$site,'old_home'=>$oldHome,'old_site'=>$oldSite,'root'=>self::path(ABSPATH),'pairs'=>$changed?$pairs:[],'key'=>hash('sha256',serialize($pairs))];
    }
    static function plain($s,$map){
        if(!is_string($s)||empty($map['pairs']))return $s;
        $pairs=$map['pairs'];$key=$map['key']??hash('sha256',serialize($pairs));static $compiled=[];
        if(!isset($compiled[$key])){
            $parts=[];foreach($pairs as $a=>$b)$parts[]=preg_quote((string)$a,'~');
            // No partial hostname matches, no source path fragments inside unrelated names.
            // Encoded/JSON-escaped separators are recognized too. All replacements are single pass.
            $compiled[$key]='~(?<![A-Za-z0-9_:/\\\\.%-])(?:'.implode('|',$parts).')(?=$|[/?#\s"\x27<>()\[\]{}&,;=\\\\]|%(?:2[fF]|3[fF]|23|26|3[dD]))~';
        }
        $out=preg_replace_callback($compiled[$key],static function($m)use($pairs){return $pairs[$m[0]];},$s);
        if($out===null)throw new RuntimeException('Cannot rewrite URL or path.');
        return $out;
    }
    static function serialized($s){
        return preg_match('/^(?:[a]:[0-9]+:\{|[OC]:[0-9]+:"|[sES]:[0-9]+:"|[rRbi]:-?[0-9]+;|d:[^;]+;|N;)/D',$s)===1;
    }
    static function value($s,$map,$depth=0){
        if(!is_string($s)||empty($map['pairs']))return $s;
        if($depth>64)throw new RuntimeException('Nested serialized value too deep.');
        $plain=self::plain($s,$map);if($plain===$s)return $s;
        if(self::serialized($s)){
            $i=0;$v=self::token($s,$i,$map,$depth+1);
            if($i!==strlen($s))throw new RuntimeException('Unsupported serialized value during relocation.');
            return $v;
        }
        // Do not mutate opaque binary blobs by searching/replacing bytes.
        if(!preg_match('//u',$s))throw new RuntimeException('Binary data contains an old URL or path; cannot safely relocate it.');
        return $plain;
    }
    static function take($s,&$i,$p){
        if(!preg_match($p,$s,$m,0,$i))throw new RuntimeException('Invalid serialized data during relocation.');
        $i+=strlen($m[0]);return $m;
    }
    static function token($s,&$i,$map,$depth){
        if($depth>64)throw new RuntimeException('Nested serialized value too deep.');
        $t=$s[$i]??'';
        if($t==='s'){
            $m=self::take($s,$i,'/\Gs:([0-9]+):"/');$n=(int)$m[1];
            if($n>strlen($s)-$i)throw new RuntimeException('Invalid serialized string length.');
            $v=substr($s,$i,$n);$i+=$n;self::take($s,$i,'/\G";/');
            $v=self::value($v,$map,$depth+1);return 's:'.strlen($v).':"'.$v.'";';
        }
        if($t==='a'||$t==='O'){
            if($t==='a'){$m=self::take($s,$i,'/\Ga:([0-9]+):\{/');$n=(int)$m[1];$out=$m[0];}
            else{
                $m=self::take($s,$i,'/\GO:([0-9]+):"/');$len=(int)$m[1];if($len>strlen($s)-$i)throw new RuntimeException('Invalid serialized class name.');
                $class=substr($s,$i,$len);$i+=$len;$m2=self::take($s,$i,'/\G":([0-9]+):\{/');$n=(int)$m2[1];$out=$m[0].$class.$m2[0];
            }
            if($n>1000000||$n>strlen($s)-$i)throw new RuntimeException('Serialized container too large.');
            for($k=0;$k<$n;$k++){$out.=self::token($s,$i,$map,$depth+1);$out.=self::token($s,$i,$map,$depth+1);}
            self::take($s,$i,'/\G\}/');return $out.'}';
        }
        // Preserve unchanged enums and opaque custom tokens without instantiating classes.
        if($t==='E'||$t==='C'){
            $begin=$i;$m=self::take($s,$i,$t==='E'?'/\GE:([0-9]+):"/':'/\GC:([0-9]+):"/');
            $len=(int)$m[1];if($len>strlen($s)-$i)throw new RuntimeException('Invalid special serialized length.');$i+=$len;
            if($t==='C'){
                $n=self::take($s,$i,'/\G":([0-9]+):\{/');$len=(int)$n[1];
                if($len>strlen($s)-$i)throw new RuntimeException('Invalid custom serialized length.');$i+=$len;self::take($s,$i,'/\G\}/');
            }else self::take($s,$i,'/\G";/');
            $v=substr($s,$begin,$i-$begin);if(self::plain($v,$map)!==$v)throw new RuntimeException('Special serialized type cannot be safely relocated.');return $v;
        }
        if($t==='S')throw new RuntimeException('Special serialized type cannot be safely relocated.');
        $m=self::take($s,$i,'/\G(?:N;|[biRr]:-?[0-9]+;|d:[^;]+;)/');return $m[0];
    }
    static function values($src,$cols,$values,$s){
        $map=$s['relocation']??null;if(!$map)return $values;
        $from=$s['source_prefix'];
        // Explicit identity options: the installed destination (including constants) wins.
        if($src===$from.'options'){
            $name=array_search('option_name',$cols,true);$v=array_search('option_value',$cols,true);
            if($name!==false&&$v!==false&&in_array($values[$name],['home','siteurl'],true)){
                $values[$v]=$values[$name]==='home'?$map['home']:$map['site'];return $values;
            }
        }
        foreach($values as $i=>$v){
            // Preserve stable WordPress post GUIDs; they are identifiers, not navigation URLs.
            if($src===$from.'posts'&&$cols[$i]==='guid')continue;
            // Do not modify password hashes, user logins/emails or security tokens as plain text.
            if($src===$from.'users'&&in_array($cols[$i],['user_pass','user_login','user_email','user_activation_key','user_nicename'],true))continue;
            $values[$i]=self::value($v,$map);
        }
        return $values;
    }
}
