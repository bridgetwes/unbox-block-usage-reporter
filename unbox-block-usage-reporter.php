<?php
/**
 * Plugin Name: Unbox Block Usage Reporter
 * Description: Find block usage across WordPress content, templates, navigation, widgets, and synced patterns, with CSV export.
 * Version: 1.0.4
 * Author: Unbox Interactive
 * Author URI: https://unboxinteractive.com/
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 */
namespace Unbox\BlockUsage;
if (!defined('ABSPATH')) exit;

final class Reporter {
    const SLUG = 'unbox-block-usage-reporter';
    const CAP = 'manage_options';
    const WIDGET_TYPE = 'unbox_widget_block';
    const MAX_BLOCK_NAME = 200;
    const MAX_CONTENT = 2000000;
    const DISPLAY_LIMIT = 100;
    const BACKTRACK_LIMIT = '100000';
    public static function init() {
        add_action('admin_menu', [self::class, 'menu']);
        add_filter('plugin_action_links_' . plugin_basename(__FILE__), [self::class, 'action_links']);
        add_action('admin_post_unbox_block_usage_csv', [self::class, 'download']);
    }
    public static function action_links($links) {
        if (current_user_can(self::CAP)) {
            array_unshift($links, '<a href="' . esc_url(admin_url('tools.php?page=' . self::SLUG)) . '">Block Usage Report</a>');
        }
        return $links;
    }
    public static function menu() {
        add_management_page('Unbox Block Usage Reporter', 'Block Usage Reporter', self::CAP, self::SLUG, [self::class, 'page']);
    }
    private static function types() {
        $types = get_post_types(['show_ui'=>true], 'objects');
        foreach (['wp_template','wp_template_part','wp_block','wp_navigation'] as $name) {
            $obj = get_post_type_object($name); if ($obj) $types[$name] = $obj;
        }
        foreach (['attachment','revision','nav_menu_item','wp_global_styles','custom_css','customize_changeset'] as $name) unset($types[$name]);
        $types[self::WIDGET_TYPE] = (object) ['label'=>'Block widgets'];
        return $types;
    }
    private static function statuses() {
        $statuses = get_post_stati([], 'objects');
        foreach ($statuses as $key=>$obj) if ($obj->internal || in_array($key,['trash','auto-draft','inherit'],true)) unset($statuses[$key]);
        return $statuses;
    }
    private static function settings($input) {
        $types = self::types(); $statuses = self::statuses();
        return [
            'patterns'=>isset($input['patterns']) && is_string($input['patterns']) ? substr($input['patterns'],0,20000) : '',
            'types'=>array_values(array_intersect(array_keys($types), array_filter((array)($input['types']??[]),'is_string'))),
            'statuses'=>array_values(array_intersect(array_keys($statuses), array_filter((array)($input['statuses']??[]),'is_string'))),
        ];
    }
    private static function stored_block_name($name) {
        return strpos($name, 'core/') === 0 ? substr($name, 5) : $name;
    }
    /** @return string|null Serialized prefix safe to search for, or null when the glob can match a core block. */
    private static function glob_needle($line) {
        $prefix = substr($line, 0, strcspn($line, '*?'));
        if ($prefix === '' || strpos('core/', $prefix) === 0 || strpos($prefix, 'core/') === 0) return null;
        return 'wp:'.$prefix;
    }
    private static function match_pattern($pattern, $subject) {
        $limit = ini_get('pcre.backtrack_limit');
        if (!is_string($limit) || $limit === '') $limit = '1000000';
        ini_set('pcre.backtrack_limit', self::BACKTRACK_LIMIT);
        try {
            return @preg_match($pattern, $subject);
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }
    }
    private static function compile($raw) {
        $rules=[]; $exact=[]; $needles=[]; $filterable=true; $count=0;
        foreach (preg_split('/\R/', $raw) as $line) {
            $line=trim($line); if ($line==='') continue;
            if (strlen($line)>500 || $count>=200) throw new \RuntimeException('Use at most 200 patterns, each no longer than 500 characters.');
            $count++;
            if ($line[0]==='/') {
                // The second probe fails to match, so nested quantifiers hit the backtrack limit instead of succeeding.
                if (self::match_pattern($line,'core/paragraph')===false || self::match_pattern($line,str_repeat('a',40).'!')===false) throw new \RuntimeException('Invalid or too expensive regular expression: '.$line);
                $rules[]=$line; $filterable=false;
            } elseif (strpos($line,'*')!==false || strpos($line,'?')!==false) {
                $rules[]='~^'.str_replace(['\\*','\\?'],['.*','.'],preg_quote($line,'~')).'$~D';
                $needle=self::glob_needle($line);
                if ($needle===null) $filterable=false; else $needles[]=$needle;
            } else {
                if (!preg_match('~^[a-z0-9_-]+/[a-z0-9_-]+$~D',$line)) throw new \RuntimeException('Invalid block name: '.$line.' (use namespace/block-name).');
                $exact[$line]=true; $needles[]='wp:'.self::stored_block_name($line).' ';
            }
        }
        if (!$count) throw new \RuntimeException('Enter at least one block name or pattern.');
        return [$rules,$exact,$filterable ? array_values(array_unique($needles)) : null];
    }
    private static function usable_block_name($name) {
        return is_string($name) && strlen($name)<=self::MAX_BLOCK_NAME && preg_match('/^[a-z][a-z0-9_-]*\/[a-z][a-z0-9_-]*$/D',$name)===1;
    }
    private static function matches($name,$rules,$exact) {
        if (isset($exact[$name])) return true;
        foreach ($rules as $rule) {
            $result=self::match_pattern($rule,$name);
            if ($result===false) {
                $stopped=in_array(preg_last_error(),[PREG_BACKTRACK_LIMIT_ERROR,PREG_RECURSION_LIMIT_ERROR],true);
                throw new \RuntimeException(($stopped ? 'A regular expression was too expensive and was stopped: ' : 'A regular expression failed during matching: ').$rule);
            }
            if ($result===1) return true;
        }
        return false;
    }
    private static function walk($blocks,&$counts) {
        $stack=[$blocks];
        while ($stack) {
            foreach (array_pop($stack) as $block) {
                if (!is_array($block)) continue;
                if (!empty($block['blockName']) && is_string($block['blockName'])) { $name=$block['blockName']; $counts[$name]=($counts[$name]??0)+1; }
                if (!empty($block['innerBlocks']) && is_array($block['innerBlocks'])) $stack[]=$block['innerBlocks'];
            }
        }
    }
    private static function readable_content($content,$needles,&$skipped) {
        if (!is_string($content) || $content==='') return null;
        if (strlen($content)>self::MAX_CONTENT) { $skipped++; return null; }
        if (strpos($content,'wp:')===false) return null;
        if (!is_array($needles) || !$needles) return $content;
        foreach ($needles as $needle) if (strpos($content,$needle)!==false) return $content;
        return null;
    }
    private static function scan($s) {
        global $wpdb;
        $post_types=array_values(array_diff($s['types'],[self::WIDGET_TYPE]));
        $scan_widgets=in_array(self::WIDGET_TYPE,$s['types'],true);
        if (!$post_types && !$scan_widgets) throw new \RuntimeException('Select at least one content type.');
        if ($post_types && !$s['statuses']) throw new \RuntimeException('Select at least one post status.');
        [$rules,$exact,$needles]=self::compile($s['patterns']);
        $groups=[]; $scanned=0; $skipped=0; $seen_templates=[]; $cache=[];
        foreach ($exact as $name=>$unused) $groups[$name]=['total'=>0,'items'=>[]];
        $consume=function($content,$item) use (&$groups,&$scanned,&$skipped,&$cache,$rules,$exact,$needles) {
            $scanned++;
            $content=self::readable_content($content,$needles,$skipped);
            if ($content===null) return;
            $counts=[]; self::walk(parse_blocks($content),$counts);
            foreach ($counts as $name=>$count) {
                if (!self::usable_block_name($name)) continue;
                if (!array_key_exists($name,$cache)) $cache[$name]=self::matches($name,$rules,$exact);
                if (!$cache[$name]) continue;
                if (!isset($groups[$name])) $groups[$name]=['total'=>0,'items'=>[]];
                $groups[$name]['total']+=$count; $groups[$name]['items'][]=$item+['count'=>$count];
            }
        };
        $stylesheet=get_stylesheet(); $block_theme=wp_is_block_theme(); $can_edit_theme=current_user_can('edit_theme_options');
        if ($post_types) {
            $types_sql=implode(',',array_fill(0,count($post_types),'%s')); $statuses_sql=implode(',',array_fill(0,count($s['statuses']),'%s'));
            $like=' AND post_content LIKE %s'; $like_args=['%'.$wpdb->esc_like('wp:').'%'];
            if (is_array($needles) && $needles) {
                $parts=[];
                foreach ($needles as $needle) { $parts[]='post_content LIKE %s'; $like_args[]='%'.$wpdb->esc_like($needle).'%'; }
                $like.=' AND ('.implode(' OR ',$parts).')';
            }
            $last=0;
            do {
                $sql="SELECT ID, post_type, post_status, post_title, post_name, post_content FROM {$wpdb->posts} WHERE ID > %d AND post_type IN ($types_sql) AND post_status IN ($statuses_sql)$like ORDER BY ID ASC LIMIT 200";
                $rows=$wpdb->get_results($wpdb->prepare($sql,array_merge([$last],$post_types,$s['statuses'],$like_args)));
                if ($wpdb->last_error || !is_array($rows)) throw new \RuntimeException('Database scan failed.');
                if ($rows) _prime_post_caches(array_map('intval',wp_list_pluck($rows,'ID')),true,false);
                foreach ($rows as $p) {
                    $last=(int)$p->ID;
                    if (!current_user_can('edit_post',$last) && !current_user_can('read_post',$last)) continue;
                    if (in_array($p->post_type,['wp_template','wp_template_part'],true)) {
                        $terms=wp_get_object_terms($last,'wp_theme',['fields'=>'names']);
                        // Ignore saved templates belonging to inactive themes.
                        if (is_wp_error($terms) || !in_array($stylesheet, $terms, true)) continue;
                        $seen_templates[$p->post_type.'|'.$stylesheet.'//'.$p->post_name]=true;
                    }
                    $obj=get_post_type_object($p->post_type);
                    $special=in_array($p->post_type,['wp_template','wp_template_part','wp_block'],true);
                    $is_template=in_array($p->post_type,['wp_template','wp_template_part'],true);
                    $consume($p->post_content,[
                        'title'=>$p->post_title ?: '(Untitled #'.$last.')', 'type'=>($obj && !empty($obj->labels->singular_name)) ? $obj->labels->singular_name : $p->post_type,
                        'status'=>$p->post_status,'id'=>(string)$last,
                        'view'=>!$special && $p->post_status==='publish' && $obj && is_post_type_viewable($obj) ? (get_permalink($last)?:'') : '',
                        'edit'=>$is_template && $block_theme && $can_edit_theme && $p->post_status==='publish' ? self::template_edit($p->post_type,$stylesheet.'//'.$p->post_name) : (get_edit_post_link($last,'raw')?:''),
                        'source'=>$is_template ? 'Database · '.$stylesheet.'//'.$p->post_name.' (#'.$last.')' : 'Database #'.$last,
                    ]);
                }
            } while (count($rows)===200);
        }
        // Include active-theme file templates that have no selected database counterpart.
        if (in_array('publish',$s['statuses'],true)) foreach (['wp_template','wp_template_part'] as $type) {
            if (!in_array($type,$s['types'],true)) continue;
            foreach (get_block_templates([], $type) as $template) {
                if (!empty($template->wp_id) || isset($seen_templates[$type.'|'.$template->id])) continue;
                // Read the original file, not filtered template content (which can contain injected blocks).
                $file = _get_block_template_file($type, $template->slug);
                if (!$file || empty($file['path']) || !is_readable($file['path'])) continue;
                $raw = file_get_contents($file['path']);
                if ($raw === false) continue;
                $consume($raw,[ 'source'=>'Theme file · '.$template->id, 'title'=>$template->title?:$template->slug,'type'=>$type==='wp_template'?'Theme template':'Theme template part','status'=>'publish','id'=>$template->id,'view'=>'','edit'=>$can_edit_theme && $block_theme ? self::template_edit($type,$template->id) : '' ]);
            }
        }
        if ($scan_widgets) self::scan_widgets($consume,$can_edit_theme);
        ksort($groups,SORT_NATURAL|SORT_FLAG_CASE);
        return ['groups'=>$groups,'scanned'=>$scanned,'skipped'=>$skipped];
    }
    private static function scan_widgets($consume,$can_edit_theme) {
        if (!$can_edit_theme) return;
        $widgets=get_option('widget_block');
        if (!is_array($widgets)) return;
        global $wp_registered_sidebars;
        $active=[];
        $sidebars=wp_get_sidebars_widgets();
        if (is_array($sidebars)) foreach ($sidebars as $sidebar_id=>$ids) {
            if (!is_string($sidebar_id) || $sidebar_id==='wp_inactive_widgets' || !is_array($ids)) continue;
            foreach ($ids as $widget_id) if (is_string($widget_id) && strpos($widget_id,'block-')===0) $active[$widget_id]=$sidebar_id;
        }
        $edit=admin_url('widgets.php');
        foreach ($widgets as $number=>$widget) {
            if (!is_numeric($number) || !is_array($widget) || empty($widget['content']) || !is_string($widget['content'])) continue;
            $widget_id='block-'.$number; $sidebar=$active[$widget_id]??'';
            $sidebar_name=($sidebar && isset($wp_registered_sidebars[$sidebar]['name'])) ? $wp_registered_sidebars[$sidebar]['name'] : $sidebar;
            $consume($widget['content'],[
                'title'=>$sidebar_name ? 'Widget in '.$sidebar_name : 'Inactive widget',
                'type'=>'Block widget','status'=>$sidebar ? 'active' : 'inactive','id'=>(string)$number,
                'view'=>'','edit'=>$edit,'source'=>'Widget '.$widget_id,
            ]);
        }
    }
    private static function template_edit($type,$id) {
        return add_query_arg(['postType'=>$type,'postId'=>$id,'canvas'=>'edit'],admin_url('site-editor.php'));
    }
    private static function title($name) {
        $block=\WP_Block_Type_Registry::get_instance()->get_registered($name);
        return $block ? ($block->title?:$name) : $name.' (unregistered)';
    }
    private static function key() { return 'unbox_bur_'.get_current_user_id(); }
    public static function page() {
        if (!current_user_can(self::CAP)) wp_die('Access denied.');
        $types=self::types(); $statuses=self::statuses();
        $s=self::settings(get_user_meta(get_current_user_id(),self::SLUG,true) ?: ['patterns'=>'acf/*','types'=>array_keys($types),'statuses'=>['publish']]);
        $report=null; $error='';
        if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['unbox_run'])) {
            check_admin_referer('unbox_bur_run'); $s=self::settings(wp_unslash($_POST));
            update_user_meta(get_current_user_id(),self::SLUG,$s);
            try { $report=self::scan($s); } catch (\RuntimeException $e) { $error=$e->getMessage(); }
        }
        echo '<div class="wrap"><h1>Unbox Block Usage Reporter</h1><p>Search stored block content. Shared templates and patterns are counted at their source, not expanded into every page that references them. Only active-theme templates are included; theme files are scanned without render-time block injection. Navigation Menus and Block widgets are separate content types. Widget rows are active or inactive, independent of the post status filter.</p>';
        if ($error) echo '<div class="notice notice-error"><p>'.esc_html($error).'</p></div>';
        echo '<form method="post">'; wp_nonce_field('unbox_bur_run');
        echo '<h2><label for="unbox-patterns">Block names or patterns</label></h2><textarea id="unbox-patterns" name="patterns" rows="7" class="large-text code" maxlength="20000">'.esc_textarea($s['patterns']).'</textarea><p class="description">One per line. Examples: <code>acf/person-image-copy</code>, <code>acf/*</code>, <code>*</code>, <code>/^acf\\/(hero|banner).*$/</code>. Wildcards * and ? are supported.</p>';
        foreach (['types'=>['Content types',$types],'statuses'=>['Post statuses',$statuses]] as $key=>$section) {
            echo '<fieldset class="unbox-bur-select-group" style="margin:16px 0"><legend><strong>'.esc_html($section[0]).'</strong></legend><label style="display:block;margin-top:8px"><input type="checkbox" class="unbox-bur-select-all" aria-label="Select all '.esc_attr(strtolower($section[0])).'"> Select all</label><div style="display:flex;flex-wrap:wrap;gap:10px 22px;margin-top:8px">';
            foreach ($section[1] as $name=>$obj) echo '<label><input type="checkbox" name="'.esc_attr($key).'[]" value="'.esc_attr($name).'" '.checked(in_array($name,$s[$key],true),true,false).'> '.esc_html($obj->label).'</label>';
            echo '</div></fieldset>';
        }
        submit_button('Generate Report','primary','unbox_run'); echo '</form>';
        echo <<<'HTML'
<script>
(function () {
    document.querySelectorAll('.unbox-bur-select-group').forEach(function (group) {
        const master = group.querySelector('.unbox-bur-select-all');
        const items = Array.from(group.querySelectorAll('input[type="checkbox"][name]'));
        function sync() {
            const count = items.filter(function (item) { return item.checked; }).length;
            master.checked = items.length > 0 && count === items.length;
            master.indeterminate = count > 0 && count < items.length;
            master.disabled = items.length === 0;
        }
        master.addEventListener('change', function () {
            items.forEach(function (item) { item.checked = master.checked; });
            sync();
        });
        items.forEach(function (item) { item.addEventListener('change', sync); });
        sync();
    });
})();
</script>
HTML;

        if ($report!==null) {
            $total=array_sum(array_column($report['groups'],'total'));
            echo '<hr><h2>Report</h2><p>'.esc_html(sprintf('%s content records scanned · %s block names · %s total instances',number_format_i18n($report['scanned']),number_format_i18n(count($report['groups'])),number_format_i18n($total))).'</p>';
            if (!empty($report['skipped'])) echo '<div class="notice notice-warning"><p>'.esc_html(sprintf('%s records were skipped because their content exceeds %s. Those records are omitted from this report and from the CSV.',number_format_i18n($report['skipped']),size_format(self::MAX_CONTENT))).'</p></div>';
            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="unbox_block_usage_csv">'; wp_nonce_field('unbox_bur_csv');
            echo '<input type="hidden" name="patterns" value="'.esc_attr($s['patterns']).'">';
            foreach (['types','statuses'] as $key) foreach ($s[$key] as $value) echo '<input type="hidden" name="'.esc_attr($key).'[]" value="'.esc_attr($value).'">';
            submit_button('Download CSV','secondary','submit',false); echo '<p class="description">Export reruns the same search against current content. One row per content record.</p></form>';
            if (!$report['groups']) echo '<p>No matching blocks found.</p>';
            foreach ($report['groups'] as $name=>$group) {
                $records=count($group['items']);
                echo '<h3>'.esc_html(self::title($name)).' — '.esc_html(number_format_i18n($group['total'])).' instances</h3><p><code>'.esc_html($name).'</code> · '.esc_html(number_format_i18n($records)).' content records</p>';
                if (!$records) continue;
                if ($records>self::DISPLAY_LIMIT) echo '<p class="description">'.esc_html(sprintf('Showing the first %s of %s content records. Download the CSV for the full list.',number_format_i18n(self::DISPLAY_LIMIT),number_format_i18n($records))).'</p>';
                echo '<table class="widefat striped"><thead><tr><th scope="col">Content</th><th scope="col">Type</th><th scope="col">Status</th><th scope="col">Instances</th><th scope="col">Links</th></tr></thead><tbody>';
                foreach (array_slice($group['items'],0,self::DISPLAY_LIMIT) as $item) {
                    echo '<tr><td>'.esc_html($item['title']).'<br><small>'.esc_html($item['source']).'</small></td><td>'.esc_html($item['type']).'</td><td>'.esc_html($item['status']).'</td><td>'.esc_html($item['count']).'</td><td>';
                    if ($item['view']) echo '<a href="'.esc_url($item['view']).'" target="_blank" rel="noopener noreferrer">View</a> ';
                    if ($item['edit']) echo '<a href="'.esc_url($item['edit']).'" target="_blank" rel="noopener noreferrer">Edit</a>';
                    if (!$item['view'] && !$item['edit']) echo '—'; echo '</td></tr>';
                }
                echo '</tbody></table>';
            }
        }
        echo '</div>';
    }
    private static function csv($fp,$row) {
        // Prevent spreadsheet formula execution from user-controlled titles or URLs.
        $row=array_map(function($v){ $v=(string)$v; return preg_match('/^[\s\x00-\x1f]*[=+\-@]|^[\t\r\n]/u',$v) ? "'".$v : $v; },$row);
        fputcsv($fp,$row,',','"','');
    }
    public static function download() {
        if (!current_user_can(self::CAP)) wp_die('Access denied.');
        check_admin_referer('unbox_bur_csv');
        try { $report=self::scan(self::settings(wp_unslash($_POST))); } catch (\RuntimeException $e) { wp_die(esc_html($e->getMessage())); }
        nocache_headers(); header('Content-Type: text/csv; charset=UTF-8'); header('Content-Disposition: attachment; filename="unbox-block-usage-'.gmdate('Y-m-d-His').'.csv"');
        $fp=fopen('php://output','w'); fwrite($fp,"\xEF\xBB\xBF");
        self::csv($fp,['Block name','Block title','Content title','Content type','Status','Instances','Public URL','Edit URL','ID','Source']);
        foreach ($report['groups'] as $name=>$group) {
            $title=self::title($name);
            if (!$group['items']) { self::csv($fp,[$name,$title,'','','',0,'','','','']); continue; }
            foreach ($group['items'] as $item) self::csv($fp,[$name,$title,$item['title'],$item['type'],$item['status'],$item['count'],$item['view'],$item['edit'],$item['id'],$item['source']]);
        }
        if (!empty($report['skipped'])) self::csv($fp,['Notice',sprintf('%d records skipped because content exceeded %d bytes.',$report['skipped'],self::MAX_CONTENT)]);
        fclose($fp); exit;
    }
}
Reporter::init();
