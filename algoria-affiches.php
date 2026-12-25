<?php
/**
 * Plugin Name: Algoria Affiches
 * Description: Make flyers interactive. Recognize phone numbers, addresses, dates and QR codes locally, then review links on the original image.
 * Version: 1.0.2
 * Requires at least: 6.6
 * Requires PHP: 8.2
 * Author: Algoria
 * License: GPL-3.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: algoria-affiches
 */
namespace Algoria\Affiches;
defined( 'ABSPATH' ) || exit;
abstract class App {
    const KEY = 'algoria_affiches';
    const SLUG = 'algoria-affiches';
    const NAME = 'Algoria Affiches';
    const TYPE = 'algoria_affiches';
    const GUIDE = 'https://app-demo.ch/extensions-algoria/#affiches';
    public static function boot() {
        add_action( 'init', function(){
            register_post_type( self::TYPE, ['public'=>false,'show_ui'=>false,'show_in_rest'=>false,'exclude_from_search'=>true,'can_export'=>false,'supports'=>[],'delete_with_user'=>false,'rewrite'=>false,'query_var'=>false] );
            add_shortcode( self::KEY, [static::class,'view'] );
        });
        add_filter('plugin_action_links_'.plugin_basename(__FILE__),function($links){
            array_unshift($links,'<a href="'.esc_url(self::adminUrl()).'">Réglages</a>'); return $links;
        });
        add_action('admin_menu',function(){
            add_management_page(self::NAME,self::NAME,'manage_options',self::SLUG,[static::class,'dashboard']);
        });
        foreach(['admin_post_','admin_post_nopriv_'] as $hook) add_action($hook.self::KEY,[static::class,'handle']);
        add_action('admin_enqueue_scripts',function($hook){
            if($hook==='tools_page_'.self::SLUG) self::assets(true);
        });
        if(in_array(self::KEY,['algoria_tablees','algoria_tournees'],true)){
            add_action('template_redirect',function(){
                if(self::field('algoria_affiches_devis')||self::field('algoria_affiches_invite')){
                    nocache_headers();header('Referrer-Policy: no-referrer');header('X-Robots-Tag: noindex, nofollow');
                }
            });
        }
        if(method_exists(static::class,'hooks')) static::hooks();
    }
    public static function assets($admin=false) {
        wp_enqueue_style(self::SLUG,plugins_url('style.css',__FILE__),[],'1.0.2');
        $file=$admin?'admin':'front';
        if(file_exists(__DIR__.'/'.$file.'.js')) wp_enqueue_script(self::SLUG.'-'.$file,plugins_url($file.'.js',__FILE__),[],'1.0.2',true);
    }
    public static function adminUrl(){ return admin_url('tools.php?page='.self::SLUG); }
    public static function pro(){ return class_exists(__NAMESPACE__.'\Entitlement') && Entitlement::enabled(); }
    public static function get($key,$default=[]){ return get_option(self::KEY.'_'.$key,$default); }
    public static function set($key,$value){ update_option(self::KEY.'_'.$key,$value,false); }
    public static function record($id,$kind=''){
        $post=get_post(absint($id));
        if(!$id || !$post || $post->post_type!==self::TYPE || $post->post_status!=='private' || ($kind && $post->post_title!==$kind)) return [];
        $data=get_post_meta($post->ID,'_algoria_affiches_data',true);
        return is_array($data)?['id'=>$post->ID,'kind'=>$post->post_title]+$data:[];
    }
    public static function rows($kind,$limit=-1){
        $list=get_posts(['post_status'=>'private','post_type'=>self::TYPE,'title'=>$kind,'numberposts'=>$limit,'orderby'=>'ID','order'=>'DESC','suppress_filters'=>false]);
        $out=[];
        foreach($list as $p) if($row=self::record($p->ID,$kind)) $out[$p->ID]=$row;
        return $out;
    }
    public static function save($kind,$data,$id=0){
        if($id) self::need(self::record($id,$kind),'Fiche introuvable.');
        else {
            $id=wp_insert_post(['post_type'=>self::TYPE,'post_status'=>'private','post_title'=>$kind,'post_author'=>get_current_user_id()],true);
            self::need(!is_wp_error($id) && $id,'Enregistrement indisponible.');
        }
        unset($data['id'],$data['kind']);
        if(!update_post_meta($id,'_algoria_affiches_data',wp_slash($data)) && get_post_meta($id,'_algoria_affiches_data',true)!==$data) throw new \RuntimeException('Enregistrement interrompu.');
        return (int)$id;
    }
    public static function remove($row){if($row && self::record($row['id'],$row['kind'])) wp_delete_post($row['id'],true);}
    public static function need($ok,$msg='Vérifiez les informations saisies.'){ if(!$ok) throw new \InvalidArgumentException(esc_html($msg)); }
    // Read-only presentation keys. No state is changed by a query argument.
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    public static function field($key,$default=''){return isset($_GET[$key]) && is_string($_GET[$key])?sanitize_text_field(wp_unslash($_GET[$key])):$default;}
    public static function money($cents){return number_format_i18n($cents/100,2).' CHF';}
    public static function cents($s){
        $s=str_replace(',','.',trim($s));
        self::need(preg_match('/^\d{1,7}(\.\d{1,2})?$/D',$s),'Montant invalide.');
        return (int)round(100*(float)$s);
    }
    public static function day($s){
        $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$s,wp_timezone());
        self::need($date && $s===$date->format('Y-m-d') && $s>=wp_date('Y-m-d'),'Choisissez une date valide, aujourd’hui ou plus tard.');
        return $s;
    }
    public static function contact($q){
        self::need(!empty($q['name']) && is_email($q['email']??''),'Renseignez votre nom et une adresse e-mail valide.');
        return ['name'=>mb_substr($q['name'],0,100),'email'=>sanitize_email($q['email']),'created'=>time()];
    }
    public static function mail($to,$subject,$message){
        return wp_mail($to,self::NAME.' · '.$subject,$message);
    }
    // Serialise claims within a blog, including simultaneous submissions from two visitors.
    public static function locked($fn){
        global $wpdb;
        $key='algoria_affiches:'.md5(DB_NAME.'|'.$wpdb->prefix.self::SLUG);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $locked=$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 6)',$key));
        self::need((int)$locked===1,'Une autre opération est en cours. Réessayez dans un instant.');
        try{return $fn();} finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$key));
        }
    }
    public static function throttle($max=15){
        $key=self::KEY.'_'.wp_hash(sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR']??''))).'_'.floor(time()/600);
        $n=(int)get_transient($key);
        self::need($n<$max,'Trop de demandes. Réessayez dans quelques minutes.');
        set_transient($key,$n+1,610);
    }
    public static function handle(){
        $op=isset($_POST['task']) && is_string($_POST['task'])?sanitize_key(wp_unslash($_POST['task'])):'';
        check_admin_referer(self::KEY.'_'.$op,'algoria_affiches_check');
        $public=in_array($op,static::PUBLIC_TASKS,true);
        if(!$public && !current_user_can('manage_options')) wp_die('Accès refusé.','',['response'=>403]);
        $url=$public?wp_validate_redirect(wp_get_referer() ?: '',home_url('/')):self::adminUrl();
        $error=false;
        try{
            if($public) { self::need(empty($_POST['algoria_affiches_address2'])); self::throttle(); }
            $q=static::readInput($op);
            $id=absint($q['id']??0);
            $msg=self::locked(function() use($op,$q,$id,$public){
                if(!$public && $op==='remove'){
                    $r=self::record($id); self::need($r);
                    if(method_exists(static::class,'beforeDelete')) static::beforeDelete($r);
                    self::remove($r); return 'Fiche supprimée.';
                }
                return static::act($op,$q,$id);
            });
        }catch(\InvalidArgumentException $e){ $error=true; $msg=$e->getMessage(); }
        catch(\Throwable $e){ $error=true; $msg='Opération interrompue. Vérifiez le résultat avant de réessayer.'; if(defined('WP_DEBUG') && WP_DEBUG && wp_get_environment_type()==='local') throw $e; }
        $key=wp_generate_password(24,false);
        set_transient(self::KEY.'_'.$key,[$error,$msg],180);
        wp_safe_redirect(add_query_arg(self::KEY.'_msg',$key,remove_query_arg(self::KEY.'_msg',$url)).'#'.self::KEY,303);
        exit;
    }
    public static function notice(){
        $key=self::field(self::KEY.'_msg');
        if(preg_match('/^[a-z0-9]{24}$/iD',$key) && ($info=get_transient(self::KEY.'_'.$key))){
            delete_transient(self::KEY.'_'.$key);
            echo '<p role="status" class="alg-note '.($info[0]?'alg-error':'').'">'.esc_html($info[1]).'</p>';
        }
    }
    public static function open($op,$id=0,$cls=''){
        echo '<form method="post" enctype="multipart/form-data" class="alg-form '.esc_attr($cls).'" action="'.esc_url(admin_url('admin-post.php')).'">';
        wp_nonce_field(self::KEY.'_'.$op,'algoria_affiches_check');
        foreach(['action'=>self::KEY,'task'=>$op,'id'=>$id] as $k=>$v) echo '<input type="hidden" name="'.esc_attr($k).'" value="'.esc_attr($v).'">';
        echo '<input type="text" class="alg-trap" name="algoria_affiches_address2" tabindex="-1" aria-hidden="true" autocomplete="off">';
    }
    public static function input($name,$label,$type='text',$value='',$required=true,$placeholder=''){
        echo '<label>'.esc_html($label).'<input type="'.esc_attr($type).'" name="'.esc_attr($name).'" value="'.esc_attr($value).'" placeholder="'.esc_attr($placeholder).'" '.($required?'required':'').($type==='number'?' min="0" step="1"':'').' maxlength="240"></label>';
    }
    public static function contacts(){ self::input('name','Votre nom'); self::input('email','E-mail','email'); }
    public static function close($label){echo '<button type="submit">'.esc_html($label).'</button></form>';}
    public static function btn($task,$id,$label){self::open($task,$id,'alg-inline');self::close($label);}
    public static function erase($id){self::open('remove',$id,'alg-inline alg-delete');echo '<label><input type="checkbox" required> Confirmer</label>';self::close('Supprimer');}
    public static function code($id=0){
        echo '<code>['.esc_html(self::KEY.($id?' id="'.absint($id).'"':'')).']</code>';
    }
    public static function view($attrs=[]){
        self::assets(); ob_start();
        echo '<section class="alg-panel" id="'.esc_attr(self::KEY).'">';
        self::notice(); static::show(absint($attrs['id']??0)); echo '</section>'; return ob_get_clean();
    }
    public static function dashboard(){
        if(!current_user_can('manage_options')) return;
        echo '<div class="wrap alg-panel" id="'.esc_attr(self::KEY).'"><header><span>ALGORIA &nbsp; / &nbsp; WORDPRESS</span><h1>'.esc_html(self::NAME).'</h1><p>Sélectionnez une affiche, vérifiez les liens puis copiez le code proposé dans votre page.</p></header>';
        self::notice();
        static::manage();
        echo '<details class="alg-card"><summary>'.esc_html(self::NAME).' Plus · '.(self::pro()?'actif':'options').'</summary><p>Comparaison des éditions, reconnaissance de produits et coupons WooCommerce, statistiques de clics.</p>';
        if(class_exists(__NAMESPACE__.'\Entitlement')) Entitlement::panel();
        else echo '<a href="'.esc_url(self::GUIDE).'">Guide et module complémentaire</a>';
        echo '</details></div>';
    }
}

final class Plugin extends App{
    const PUBLIC_TASKS=[];
    public static function hooks(){
        add_action('init',[self::class,'upgradePosters'],15);
        add_action('admin_enqueue_scripts',function($hook){
            if($hook!=='tools_page_'.self::SLUG)return;
            wp_enqueue_media();
            wp_enqueue_script(self::SLUG.'-qr',plugins_url('jsQR.js',__FILE__),[],'1.4.0',true);
            if(self::pro()) Extra::admin();
        },8);
    }
    // Versions up to 1.0.1 used these two names. Retain post IDs and hit counters.
    public static function upgradePosters(){
        if(self::get('storage_v2',false)) return;
        $ids=get_posts([
            'post_type'=>'alg_affiches','post_status'=>'private','title'=>'poster',
            'numberposts'=>-1,'fields'=>'ids',
        ]);
        foreach($ids as $id){
            $data=get_post_meta($id,'_alg_data',true);
            if(!is_array($data) || !isset($data['title'],$data['image'],$data['updated'],$data['zones']) || !is_array($data['zones'])) continue;
            $meta='_'.self::KEY.'_data';
            if(!metadata_exists('post',$id,$meta)) add_post_meta($id,$meta,wp_slash($data),true);
            if(get_post_meta($id,$meta,true)!==$data || !set_post_type($id,self::TYPE)) return;
            delete_post_meta($id,'_alg_data');
        }
        self::set('storage_v2',1);
    }
    public static function readInput($op){
        check_admin_referer(self::KEY.'_'.$op,'algoria_affiches_check');
        self::need(isset($_POST['id']) && is_scalar($_POST['id']));
        $q=['id'=>absint($_POST['id'])];
        if($op!=='save') return $q;
        self::need(isset($_POST['image']) && is_scalar($_POST['image']));
        $q['title']=sanitize_text_field(wp_unslash($_POST['title']??''));
        $q['image']=absint($_POST['image']);
        self::need(isset($_POST['algoria_affiches_zones']) && is_array($_POST['algoria_affiches_zones']));
        $count=count($_POST['algoria_affiches_zones']);
        self::need($count>0 && $count<=60,'Ajoutez entre 1 et 60 zones.');
        $q['zones']=[];
        for($i=0;$i<$count;$i++){
            self::need(isset($_POST['algoria_affiches_zones'][$i]) && is_array($_POST['algoria_affiches_zones'][$i]));
            self::need(is_string($_POST['algoria_affiches_zones'][$i]['url']??null));
            $zone=[
                'label'=>sanitize_text_field(wp_unslash($_POST['algoria_affiches_zones'][$i]['label']??'')),
                'url'=>wp_strip_all_tags(wp_unslash($_POST['algoria_affiches_zones'][$i]['url'])),
            ];
            foreach(['x','y','w','h'] as $key){
                $zone[$key]=sanitize_text_field(wp_unslash($_POST['algoria_affiches_zones'][$i][$key]??''));
            }
            $q['zones'][]=$zone;
        }
        $q['zones']=self::clean($q['zones']);
        return $q;
    }
    private static function destination($value){
        $value=trim($value);
        $error='Vérifiez la destination du lien.';
        self::need((bool)preg_match('~^(?:https?://|mailto:|tel:)~i',$value),$error);
        $url=esc_url_raw($value,['https','http','tel','mailto']);
        self::need($url!=='' && $url===$value,$error);
        if(str_starts_with($url,'mailto:')){
            $email=sanitize_email(substr($url,7));
            self::need(is_email($email) && 'mailto:'.$email===$url,$error);
            return 'mailto:'.$email;
        }
        if(str_starts_with($url,'tel:')){
            self::need((bool)preg_match('/^tel:\+?\d{6,16}$/D',$url),$error);
            return $url;
        }
        self::need(preg_match('~^https?://~i',$url) && filter_var($url,FILTER_VALIDATE_URL),$error);
        return $url;
    }
    public static function clean($items){
        self::need(is_array($items) && count($items)<=60);
        $rows=[];
        foreach($items as $a){
            self::need(is_array($a) && is_string($a['label']??null) && is_string($a['url']??null));
            $label=sanitize_text_field($a['label']);
            self::need($label!=='','Vérifiez le libellé.');
            $url=self::destination($a['url']);
            foreach(['x','y','w','h'] as $k){
                self::need(is_numeric($a[$k]??null) && $a[$k]>=0 && $a[$k]<=100);
                $a[$k]=round($a[$k],3);
            }
            self::need($a['w']>0 && $a['h']>0 && $a['x']+$a['w']<=100.01 && $a['y']+$a['h']<=100.01,'Zone hors de l’image.');
            $rows[]=compact('label','url')+array_intersect_key($a,array_flip(['x','y','w','h']));
        }
        return $rows;
    }
    public static function act($op,$q,$id){
        self::need($op==='save' && !empty($q['title']) && wp_attachment_is_image(absint($q['image']??0)));
        $items=self::clean($q['zones']??[]);
        self::need($items,'Ajoutez une zone avant publication.');
        $img=absint($q['image']);
        if($id && self::record($id,'poster')){
            $hits=self::get('hits'.$id);$old=self::record($id,'poster');$counts=[];
            foreach($old['zones'] as $pos=>$zone)$counts[$zone['url']]=($counts[$zone['url']]??0)+($hits[$pos]??0);
            $next=[];foreach($items as $pos=>$zone){$next[$pos]=$counts[$zone['url']]??0;unset($counts[$zone['url']]);}
            self::set('hits'.$id,$next);
        }
        self::save('poster',['title'=>sanitize_text_field($q['title']),'image'=>$img,'updated'=>time(),'zones'=>$items],$id);
        return 'Affiche publiée. Copiez le code sous son titre.';
    }
    public static function manage(){
        $r=self::record(absint(self::field('edit')),'poster');
        echo '<div class="alg-card" id="alg-studio" data-base="'.esc_url(plugin_dir_url(__FILE__)).'"><h2>'.($r?'Modifier l’affiche':'Nouvelle affiche').'</h2>';
        self::open('save',$r['id']??0);
        self::input('title','Titre et texte alternatif','text',$r['title']??'');
        echo '<button type="button" id="alg-media">Choisir une image</button><input type="hidden" name="image" value="'.absint($r['image']??0).'"><div class="alg-wide"><div class="alg-wall"><img alt="" data-src="'.esc_url($r?wp_get_attachment_url($r['image']):'').'"></div><p role="status"></p><button type="button" id="alg-scan">Analyser l’image</button> <button type="button" id="alg-add">Ajouter une zone</button><p>Les positions et dimensions sont exprimées en pourcentage. Vérifiez chaque lien avant publication.</p><div id="alg-zones" data-zones="'.esc_attr(wp_json_encode($r['zones']??[])).'"></div></div>';
        self::close('Valider et publier');echo '</div>';
        foreach(self::rows('poster') as $a){
            echo '<div class="alg-card"><h3>'.esc_html($a['title']).'</h3>'; self::code($a['id']);
            echo ' <a href="'.esc_url(add_query_arg('edit',$a['id'],self::adminUrl())).'">Modifier ou remplacer</a> ';
            self::erase($a['id']);if(self::pro()) Extra::stats($a);echo '</div>';
        }
    }
    public static function show($id){
        $p=self::record($id,'poster');if(!$p)return;
        echo '<div class="alg-wall">'.wp_get_attachment_image($p['image'],'full',false,['alt'=>$p['title']]);
        foreach($p['zones'] as $i=>$a){
            $style="left:{$a['x']}%;top:{$a['y']}%;width:{$a['w']}%;height:{$a['h']}%";
            echo '<a data-link="'.absint($i).'" href="'.esc_url($a['url']).'" aria-label="'.esc_attr($a['label']).'" style="'.esc_attr($style).'"></a>';
        }
        echo '</div><div class="alg-links">';
        foreach($p['zones'] as $i=>$a) echo '<a class="alg-link" data-link="'.absint($i).'" href="'.esc_url($a['url']).'">'.esc_html($a['label']).'</a>';
        echo '</div>';
        if(self::pro())Extra::track($id);
    }
}

add_action( 'plugins_loaded', [ Plugin::class, 'boot' ], 30 );
