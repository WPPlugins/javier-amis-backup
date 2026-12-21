<?php
if (!defined('ABSPATH')) exit;
/** Resolve each configured WordPress location instead of assuming wp-content/plugins/uploads. */
final class JAMB_Content_Layout {
    static function plan($id){
        global $wp_theme_directories;
        $content=realpath(WP_CONTENT_DIR);
        $root=realpath(ABSPATH);
        if(!$content||!$root||!is_dir($content)||JAMB_Storage::within($root,$content))throw new RuntimeException('Unsafe or unavailable WordPress content directory.');
        $uploads=wp_upload_dir(null,false);
        if(!is_array($uploads)||empty($uploads['basedir']))throw new RuntimeException('Cannot determine uploads directory.');
        $paths=['plugins'=>WP_PLUGIN_DIR,'uploads'=>$uploads['basedir']];
        if(defined('WPMU_PLUGIN_DIR'))$paths['must-use-plugins']=WPMU_PLUGIN_DIR;
        $themes=array_values(array_unique(array_filter(array_merge((array)$wp_theme_directories,[get_theme_root()]),'is_string')));
        foreach($themes as $i=>$theme)$paths['themes-'.($i+1)]=$theme;
        $namespace='.jamb-external-'.substr(hash('sha256',$id),0,20);
        if(file_exists($content.'/'.$namespace)||is_link($content.'/'.$namespace))throw new RuntimeException('Archive directory namespace collision.');
        $queue=[['src'=>$content,'rel'=>'wp-content']];$mapping=['wp-content'=>$content];
        // Canonical paths permit external configured directories and configured root aliases.
        // Individually linked children are never traversed, just as in the original plugin.
        uasort($paths,static function($a,$b){$ra=realpath($a);$rb=realpath($b);return strlen((string)$ra)<=>strlen((string)$rb);});
        foreach($paths as $label=>$path){
            if(!is_dir($path)){if(file_exists($path)||is_link($path))throw new RuntimeException('Unavailable configured directory: '.esc_html($label));continue;}
            $real=realpath($path);
            if(!$real||JAMB_Storage::within($root,$real)||JAMB_Storage::within($content,$real)&&JAMB_Storage::norm($real)!==JAMB_Storage::norm($content))throw new RuntimeException('Configured source is too broad: '.esc_html($label));
            if(JAMB_Storage::excluded($real))throw new RuntimeException('Configured source overlaps backup storage.');
            $reserved=[realpath(ABSPATH.'wp-admin'),realpath(ABSPATH.'wp-includes')];
            foreach($reserved as $r)if($r&&(JAMB_Storage::within($real,$r)||JAMB_Storage::within($r,$real)))throw new RuntimeException('Configured source overlaps WordPress core.');
            $covered=false;
            foreach($mapping as $archive=>$source){
                if(JAMB_Storage::within($real,$source)){
                    // A configured symlink inside an existing root may be skipped by the ordinary scan.
                    // Archive its resolved target only if it is outside all already queued roots.
                    $covered=true;break;
                }
            }
            if($covered)continue;
            // Do not duplicate overlapping external roots or silently traverse a wider ancestor.
            foreach($mapping as $source)if(JAMB_Storage::within($source,$real))throw new RuntimeException('Overlapping configured source directories: '.esc_html($label));
            $rel='wp-content/'.$namespace.'/'.$label;
            $mapping[$rel]=$real;$queue[]=['src'=>$real,'rel'=>$rel];
        }
        // Record logical locations as well as root mappings so a destination can have a different layout.
        $locations=[];
        foreach($paths as $label=>$path){
            $real=realpath($path);if(!$real||!is_dir($real))continue;
            $chosen=null;$base='';
            foreach($mapping as $archive=>$source)if(JAMB_Storage::within($real,$source)&&strlen($source)>strlen($base)){$chosen=$archive;$base=$source;}
            if($chosen===null)continue;
            $suffix=ltrim(substr(str_replace('\\','/',$real),strlen(str_replace('\\','/',$base))),'/');
            $locations[$label]=['archive'=>$chosen.($suffix!==''?'/'.$suffix:''),'path'=>$real];
        }
        return ['queue'=>$queue,'mapping'=>$mapping,'locations'=>$locations];
    }
}
