<?php
/**
 * Independent GA4 read-only reporting candidate. No frontend tags, no property writes.
 * Reuses GREC_Secrets and the existing Engagement Core administrator/Abilities model.
 */
if (!defined('ABSPATH')) { exit; }
final class GREC_GA4 {
    private const SCOPE = 'https://www.googleapis.com/auth/analytics.readonly';
    private const CFG = 'grec_ga4_readonly_config';
    private const GRANT = 'grec_ga4_readonly_grant';
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const DATA = 'https://analyticsdata.googleapis.com/';
    private const ADMIN = 'https://analyticsadmin.googleapis.com/';
    private const HTTP_TIMEOUT = 8;
    private const HTTP_BUDGET = 20;
    public static function init(): void {
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('admin_post_grec_ga4_save', [__CLASS__, 'save']);
        add_action('admin_post_grec_ga4_connect', [__CLASS__, 'connect']);
        add_action('admin_post_grec_ga4_callback', [__CLASS__, 'callback']);
        add_action('admin_post_grec_ga4_disconnect', [__CLASS__, 'disconnect']);
        add_action('wp_abilities_api_init', [__CLASS__, 'abilities'], 31);
    }
    public static function allowed(): bool { return current_user_can('manage_options'); }
    private static function guard(): void { if (!self::allowed()) { wp_die('Administrator access required.', '', ['response'=>403]); } }
    private static function cfg(): array { return GREC_Secrets::open(self::option_raw(self::CFG)??''); }
    private static function option_raw(string $key): ?string {
        global $wpdb;
        $raw=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",$key));
        return is_string($raw)?$raw:null;
    }
    // Grant row doubles as a persistent authorization generation. Never read it
    // from the option cache: callback and disconnect may execute concurrently.
    private static function grant_raw(): ?string {
        return self::option_raw(self::GRANT);
    }
    private static function grant(): array { return GREC_Secrets::open(self::grant_raw()??''); }
    private static function grant_row(): ?string {
        $raw=self::grant_raw();
        if ($raw===null) {
            add_option(self::GRANT,GREC_Secrets::seal(['generation'=>bin2hex(random_bytes(32))]),'',false);
            $raw=self::grant_raw();
        }
        return $raw;
    }
    private static function grant_cas(string $expected,array $next): bool {
        global $wpdb;
        $sealed=GREC_Secrets::seal($next);
        $n=$wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(option_value AS BINARY) = CAST(%s AS BINARY)",$sealed,self::GRANT,$expected));
        if ($n!==1) { return false; }
        wp_cache_delete(self::GRANT,'options');
        wp_cache_delete('notoptions','options');
        wp_cache_delete('alloptions','options');
        return true;
    }
    private static function invalidate_grant(): bool {
        for ($i=0;$i<4;$i++) {
            $raw=self::grant_row();
            if ($raw===null) { return false; }
            if (self::grant_cas($raw,['generation'=>bin2hex(random_bytes(32))])) { return true; }
        }
        return false;
    }
    private static function complete_grant(string $expected_hash,array $next): bool {
        $raw=self::grant_raw();
        if ($raw===null||!hash_equals(hash('sha256',$raw),$expected_hash)) { return false; }
        $next['generation']=bin2hex(random_bytes(32));
        return self::grant_cas($raw,$next);
    }
    private static function fingerprint(array $c): string { return hash('sha256',wp_json_encode($c)); }
    private static function redirect(): string { return admin_url('admin-post.php?action=grec_ga4_callback'); }
    private static function notice(string $code): void {
        wp_safe_redirect(add_query_arg('ga4_status',$code,admin_url('admin.php?page=grec-ga4'))); exit;
    }
    private static function status_message($code): string {
        $messages=[
            'INVALID_CONFIGURATION'=>'Check the property ID and OAuth client configuration.',
            'SECURE_WORDPRESS_KEYS_REQUIRED'=>'Secure WordPress keys are required.',
            'AUTHORIZATION_STATE_BUSY'=>'Authorization state changed. Please retry.',
            'CONFIGURATION_SAVE_FAILED'=>'Configuration could not be saved.',
            'CONFIGURATION_SAVED'=>'Configuration saved.',
            'CONFIGURE_FIRST'=>'Save the GA4 configuration first.',
            'AUTHORIZATION_STATE_UNAVAILABLE'=>'Authorization could not be started.',
            'INVALID_OAUTH_STATE'=>'Invalid OAuth state.',
            'EXPIRED_OR_MISMATCHED_OAUTH_STATE'=>'OAuth state expired or did not match.',
            'AUTHORIZATION_SUPERSEDED'=>'Authorization was superseded.',
            'AUTHORIZATION_CANCELLED'=>'Authorization cancelled.',
            'READONLY_GRANT_REQUIRED'=>'A valid read-only grant is required.',
            'PROPERTY_SITE_BINDING_FAILED'=>'Property could not be verified for this site.',
            'CONFIGURATION_CHANGED'=>'Configuration changed during authorization.',
            'CONNECTED_READONLY'=>'Read-only connection completed.',
            'LOCAL_GRANT_REMOVED'=>'Local authorization removed.',
        ];
        return is_string($code)?($messages[$code]??''):'';
    }
    private static function err(string $code,string $message,int $status=400): WP_Error {
        return new WP_Error('grec_ga4_'.$code,$message,['status'=>$status]);
    }
    private static function base64url(string $s): string { return rtrim(strtr(base64_encode($s),'+/','-_'),'='); }
    private static function ready(array $c): bool {
        return !empty($c['client_id']) && !empty($c['client_secret']) && preg_match('/^[1-9][0-9]{0,19}$/D',(string)($c['property']??''));
    }
    public static function status($input=[]) {
        if (!self::allowed()) { return self::err('forbidden','Administrator access required.',403); }
        $c=self::cfg(); $g=self::grant();
        return ['provider'=>'GA4','mode'=>'independent-readonly-oauth','property'=>$c['property']??null,
            'configured'=>self::ready($c), 'connected'=>self::ready($c)&&!empty($g['refresh_token'])&&($g['scope']??'')===self::SCOPE&&hash_equals(self::fingerprint($c),(string)($g['config_hash']??'')),
            'scope'=>self::SCOPE,'frontend_tracking_changed'=>false,
            'path_exploration'=>'native Google UI or separately authorized existing raw export',
            'user_explorer'=>'native Google UI only in this candidate',
            'bigquery'=>'link discovery only; no creation or billing'];
    }
    public static function menu(): void {
        add_submenu_page('engagement-core','GA4 behaviour','GA4 behaviour','manage_options','grec-ga4',[__CLASS__,'render']);
    }
    public static function render(): void {
        self::guard(); $c=self::cfg(); $status=self::status();
        echo '<div class="wrap"><h1>Engagement Core — GA4 behaviour</h1><p>Read-only reporting. Existing Site Kit and tracking tags stay unchanged.</p>';
        echo '<p>Connection: '.esc_html($status['connected']?'Connected':'Not connected').'</p>';
        $message=self::status_message(isset($_GET['ga4_status'])&&is_string($_GET['ga4_status'])?wp_unslash($_GET['ga4_status']):null);
        if ($message!=='') { echo '<p>Action result: '.esc_html($message).'</p>'; }
        echo '<p>Enable Analytics Data API and Analytics Admin API in the approved Google Cloud project. Authorized redirect URI: <code>'.esc_html(self::redirect()).'</code></p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="grec_ga4_save">';
        wp_nonce_field('grec_ga4_save');
        echo '<p><label>GA4 property ID <input name="property" value="'.esc_attr($c['property']??'').'" required pattern="[0-9]+"></label></p>';
        echo '<p><label>Google OAuth client ID <input name="client_id" size="60" value="'.esc_attr($c['client_id']??'').'" required></label></p>';
        echo '<p><label>Client secret (blank retains saved secret) <input name="client_secret" type="password" autocomplete="new-password"></label></p>';
        submit_button('Save independent GA4 configuration'); echo '</form>';
        if ($status['configured']) { echo '<p><a class="button button-primary" href="'.esc_url(wp_nonce_url(admin_url('admin-post.php?action=grec_ga4_connect'),'grec_ga4_connect')).'">Connect Google read-only</a></p>'; }
        if ($status['configured']) {
            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="grec_ga4_disconnect">';
            wp_nonce_field('grec_ga4_disconnect'); submit_button('Disconnect or cancel pending GA4 authorization','secondary'); echo '</form>';
        }
        if ($status['connected']) {
            $choices=['discover','choices','scroll','path_choice','choice_location','events','landing','device','funnel'];
            $i=['preset'=>'discover','start_date'=>gmdate('Y-m-d',time()-31*86400),'end_date'=>gmdate('Y-m-d',time()-86400)];
            $submitted=isset($_POST['ga4_report_nonce']);
            if ($submitted) {
                check_admin_referer('grec_ga4_report','ga4_report_nonce');
                foreach (array_keys($i) as $key) {
                    $value=$_POST[$key]??null;
                    $i[$key]=is_string($value)?sanitize_text_field(wp_unslash($value)):'';
                }
            }
            echo '<form method="post">'; wp_nonce_field('grec_ga4_report','ga4_report_nonce');
            echo '<label>Report <select name="preset">';
            foreach ($choices as $preset) { echo '<option value="'.esc_attr($preset).'"'.selected($i['preset'],$preset,false).'>'.esc_html($preset).'</option>'; }
            echo '</select></label> <label>Start <input type="date" name="start_date" value="'.esc_attr($i['start_date']).'"></label> <label>End <input type="date" name="end_date" value="'.esc_attr($i['end_date']).'"></label>';
            submit_button('Read historical report'); echo '</form>';
            if ($submitted) {
                $r=$i['preset']==='discover'?self::discover():($i['preset']==='funnel'?self::funnel($i):self::report($i));
                echo '<pre style="white-space:pre-wrap">'.esc_html(is_wp_error($r)?$r->get_error_message():wp_json_encode($r,JSON_PRETTY_PRINT)).'</pre>';
            }
            echo '<p><a href="https://analytics.google.com/" rel="noopener noreferrer">Open native GA4 Path Exploration and User Explorer</a>. No historical data is fabricated or backfilled.</p>';
        }
        echo '</div>';
    }
    public static function save(): void {
        self::guard(); check_admin_referer('grec_ga4_save'); $old=self::cfg();
        // Reject malformed arrays rather than coercing them to strings or reusing a saved secret.
        foreach (['property','client_id','client_secret'] as $key) {
            if (array_key_exists($key,$_POST)&&!is_string($_POST[$key])) { self::notice('INVALID_CONFIGURATION'); }
        }
        $p=trim(wp_unslash($_POST['property']??'')); $id=trim(wp_unslash($_POST['client_id']??''));
        $secret=trim(wp_unslash($_POST['client_secret']??'')); if ($secret==='') { $secret=(string)($old['client_secret']??''); }
        if (!preg_match('/^[1-9][0-9]{0,19}$/D',$p)||!preg_match('/^[A-Za-z0-9._-]+\.apps\.googleusercontent\.com$/D',$id)||strlen($id)>300||$secret===''||strlen($secret)>2048||preg_match('/[\x00-\x1f\x7f]/',$secret)) { self::notice('INVALID_CONFIGURATION'); }
        if (!defined('AUTH_KEY')||!defined('SECURE_AUTH_KEY')||strlen(AUTH_KEY)<32||strlen(SECURE_AUTH_KEY)<32||AUTH_KEY==='put your unique phrase here'||SECURE_AUTH_KEY==='put your unique phrase here') { self::notice('SECURE_WORDPRESS_KEYS_REQUIRED'); }
        $c=['property'=>$p,'client_id'=>$id,'client_secret'=>$secret];
        if (!hash_equals(self::fingerprint($old),self::fingerprint($c))) {
            if (!self::invalidate_grant()) { self::notice('AUTHORIZATION_STATE_BUSY'); }
            if (!update_option(self::CFG,GREC_Secrets::seal($c),false)) { self::notice('CONFIGURATION_SAVE_FAILED'); }
        }
        self::notice('CONFIGURATION_SAVED');
    }
    public static function connect(): void {
        self::guard(); check_admin_referer('grec_ga4_connect'); $c=self::cfg(); if (!self::ready($c)) { self::notice('CONFIGURE_FIRST'); }
        $state=bin2hex(random_bytes(32)); $verifier=self::base64url(random_bytes(48));
        $raw=self::grant_row(); if ($raw===null) { self::notice('AUTHORIZATION_STATE_UNAVAILABLE'); }
        if (!set_transient('grec_ga4_state_'.hash('sha256',$state),GREC_Secrets::seal(['owner'=>get_current_user_id(),'config_hash'=>self::fingerprint($c),'verifier'=>$verifier,'grant_hash'=>hash('sha256',$raw)]),600)) { self::notice('AUTHORIZATION_STATE_UNAVAILABLE'); }
        $url=add_query_arg(['client_id'=>$c['client_id'],'redirect_uri'=>self::redirect(),'response_type'=>'code','scope'=>self::SCOPE,'access_type'=>'offline','prompt'=>'consent','state'=>$state,'code_challenge'=>self::base64url(hash('sha256',$verifier,true)),'code_challenge_method'=>'S256'],self::AUTH_URL);
        wp_redirect($url,302,'Engagement Core GA4'); exit;
    }
    public static function callback(): void {
        self::guard(); $c=self::cfg();
        if (!is_string($_GET['state']??null)) { self::notice('INVALID_OAUTH_STATE'); }
        if (array_key_exists('code',$_GET)&&!is_string($_GET['code'])) { self::notice('AUTHORIZATION_CANCELLED'); }
        $state=wp_unslash($_GET['state']);
        if (!preg_match('/^[a-f0-9]{64}$/D',$state)) { self::notice('INVALID_OAUTH_STATE'); }
        $key='grec_ga4_state_'.hash('sha256',$state); $sealed=get_transient($key); $s=is_string($sealed)?GREC_Secrets::open($sealed):[];
        if (!delete_transient($key)||!is_array($s)||(int)($s['owner']??0)!==get_current_user_id()||!hash_equals(self::fingerprint($c),(string)($s['config_hash']??''))) { self::notice('EXPIRED_OR_MISMATCHED_OAUTH_STATE'); }
        $raw=self::grant_raw();
        if ($raw===null||!hash_equals(hash('sha256',$raw),(string)($s['grant_hash']??''))) { self::notice('AUTHORIZATION_SUPERSEDED'); }
        $code=wp_unslash($_GET['code']??'');
        if (!self::ready($c)||isset($_GET['error'])||$code===''||strlen($code)>4096) { self::notice('AUTHORIZATION_CANCELLED'); }
        $deadline=self::deadline();
        $t=self::token_request(['client_id'=>$c['client_id'],'client_secret'=>$c['client_secret'],'grant_type'=>'authorization_code','redirect_uri'=>self::redirect(),'code'=>$code,'code_verifier'=>$s['verifier']],$deadline);
        if (is_wp_error($t)||empty($t['refresh_token'])||!self::scope_ok($t,true)) { self::notice('READONLY_GRANT_REQUIRED'); }
        $streams=self::api_with_token(self::ADMIN.'v1beta/properties/'.$c['property'].'/dataStreams?pageSize=50',$t['access_token'],$deadline);
        if (is_wp_error($streams)||!self::streams_match($streams,home_url('/'))) { self::notice('PROPERTY_SITE_BINDING_FAILED'); }
        if (!hash_equals(self::fingerprint($c),self::fingerprint(self::cfg()))) { self::notice('CONFIGURATION_CHANGED'); }
        if (!self::complete_grant((string)$s['grant_hash'],['refresh_token'=>$t['refresh_token'],'config_hash'=>self::fingerprint($c),'scope'=>self::SCOPE])) { self::notice('AUTHORIZATION_SUPERSEDED'); }
        self::notice('CONNECTED_READONLY');
    }
    public static function disconnect(): void {
        self::guard(); check_admin_referer('grec_ga4_disconnect');
        if (!self::invalidate_grant()) { self::notice('AUTHORIZATION_STATE_BUSY'); }
        self::notice('LOCAL_GRANT_REMOVED');
    }
    private static function scope_ok(array $t,bool $required): bool {
        if (!isset($t['scope'])) { return !$required; }
        $scopes=preg_split('/\s+/',trim((string)$t['scope'])); return $scopes===[self::SCOPE];
    }
    public static function streams_match(array $data,string $site): bool {
        if (!empty($data['nextPageToken'])||empty($data['dataStreams'])||!is_array($data['dataStreams'])) { return false; }
        $a=wp_parse_url($site); if (!is_array($a)||($a['scheme']??'')!=='https'||empty($a['host'])) { return false; }
        foreach ($data['dataStreams'] as $s) {
            if (!is_array($s)||($s['type']??'')!=='WEB_DATA_STREAM'||!is_array($s['webStreamData']??null)||!is_string($s['webStreamData']['defaultUri']??null)) { return false; }
            $b=wp_parse_url($s['webStreamData']['defaultUri']);
            if (!is_array($b)||($b['scheme']??'')!=='https'||strtolower($b['host']??'')!==strtolower($a['host'])||($b['port']??443)!==($a['port']??443)||isset($b['user'])||isset($b['pass'])) { return false; }
        }
        return true;
    }
    // A monotonic operation deadline bounds all sequential requests without caching grants or origin checks.
    private static function deadline(): float { return hrtime(true)/1e9+self::HTTP_BUDGET; }
    private static function remaining_timeout(float $deadline): int {
        return max(0,min(self::HTTP_TIMEOUT,(int)floor($deadline-hrtime(true)/1e9)));
    }
    private static function token_request(array $body,float $deadline) {
        $timeout=self::remaining_timeout($deadline);
        if (!$timeout) { return self::err('time_budget','GA4 request time budget exhausted.',504); }
        $r=wp_remote_post(self::TOKEN_URL,['timeout'=>$timeout,'redirection'=>0,'limit_response_size'=>65536,'body'=>$body]);
        if (is_wp_error($r)||wp_remote_retrieve_response_code($r)!==200) { return self::err('token_failed','Google token exchange or refresh failed.',502); }
        $v=json_decode(wp_remote_retrieve_body($r),true);
        return is_array($v)&&is_string($v['access_token']??null)&&$v['access_token']!==''?$v:self::err('invalid_token','Google did not return a valid access token.',502);
    }
    private static function access() {
        $deadline=self::deadline();
        $c=self::cfg(); $g=self::grant();
        if (!self::ready($c)||empty($g['refresh_token'])||($g['scope']??'')!==self::SCOPE||!hash_equals(self::fingerprint($c),(string)($g['config_hash']??''))) { return self::err('not_connected','Connect the same-site GA4 property in Engagement Core first.',403); }
        $t=self::token_request(['client_id'=>$c['client_id'],'client_secret'=>$c['client_secret'],'grant_type'=>'refresh_token','refresh_token'=>$g['refresh_token']],$deadline);
        if (is_wp_error($t)) { return $t; }
        if (!self::scope_ok($t,false)||!hash_equals(self::fingerprint($c),self::fingerprint(self::cfg()))||!hash_equals(self::fingerprint($g),self::fingerprint(self::grant()))) { return self::err('grant_changed','GA4 grant changed or was disconnected.',403); }
        $streams=self::api_with_token(self::ADMIN.'v1beta/properties/'.$c['property'].'/dataStreams?pageSize=50',$t['access_token'],$deadline);
        if (is_wp_error($streams)||!self::streams_match($streams,home_url('/'))) { return self::err('property_binding','Configured GA4 property is not exclusively bound to this site.',403); }
        if (!hash_equals(self::fingerprint($c),self::fingerprint(self::cfg()))||!hash_equals(self::fingerprint($g),self::fingerprint(self::grant()))) { return self::err('grant_changed','GA4 grant changed or was disconnected.',403); }
        return ['token'=>$t['access_token'],'property'=>$c['property'],'deadline'=>$deadline,'config_hash'=>self::fingerprint($c),'grant_hash'=>self::fingerprint($g)];
    }
    private static function api_with_token(string $url,string $token,float $deadline,$body=null) {
        $timeout=self::remaining_timeout($deadline);
        if (!$timeout) { return self::err('time_budget','GA4 request time budget exhausted.',504); }
        $args=['timeout'=>$timeout,'redirection'=>0,'limit_response_size'=>2097152,'headers'=>['Authorization'=>'Bearer '.$token,'Accept'=>'application/json']];
        if ($body!==null) { $args['method']='POST'; $args['headers']['Content-Type']='application/json'; $args['body']=wp_json_encode($body); }
        $r=wp_remote_request($url,$args); if (is_wp_error($r)) { return self::err('network','Google reporting request failed.',502); }
        $code=wp_remote_retrieve_response_code($r); if ($code<200||$code>=300) { return self::err('google_'.$code,'Google reporting API returned HTTP '.$code.'.',502); }
        $v=json_decode(wp_remote_retrieve_body($r),true); return is_array($v)?$v:self::err('invalid_response','Invalid or oversized Google response.',502);
    }
    private static function property_api(array $a,string $operation,$body=null) {
        // Fixed operation map; no caller-controlled URL, property ID or raw SQL.
        $map=['metadata'=>self::DATA.'v1beta/properties/%s/metadata','report'=>self::DATA.'v1beta/properties/%s:runReport',
            'funnel'=>self::DATA.'v1alpha/properties/%s:runFunnelReport','retention'=>self::ADMIN.'v1beta/properties/%s/dataRetentionSettings',
            'links'=>self::ADMIN.'v1alpha/properties/%s/bigQueryLinks?pageSize=50'];
        if (!isset($map[$operation])) { return self::err('operation','Unsupported operation.'); }
        if (!hash_equals($a['config_hash'],self::fingerprint(self::cfg()))||!hash_equals($a['grant_hash'],self::fingerprint(self::grant()))) { return self::err('grant_changed','GA4 grant changed or was disconnected.',403); }
        $r=self::api_with_token(sprintf($map[$operation],$a['property']),$a['token'],$a['deadline'],$body);
        if (!hash_equals($a['config_hash'],self::fingerprint(self::cfg()))||!hash_equals($a['grant_hash'],self::fingerprint(self::grant()))) { return self::err('grant_changed','GA4 grant changed or was disconnected.',403); }
        return $r;
    }
    public static function discover($input=[]) {
        if (!self::allowed()) { return self::err('forbidden','Administrator access required.',403); }
        $a=self::access(); if (is_wp_error($a)) { return $a; }
        $m=self::property_api($a,'metadata'); $r=self::property_api($a,'retention'); $b=self::property_api($a,'links');
        $dims=[]; if (!is_wp_error($m)) { foreach (($m['dimensions']??[]) as $d) { if (!empty($d['customDefinition'])) { $dims[]=$d['apiName']??''; } } }
        $links=[]; if (!is_wp_error($b)) { foreach (($b['bigQueryLinks']??[]) as $l) { $links[]=['dailyExportEnabled'=>$l['dailyExportEnabled']??null,'streamingExportEnabled'=>$l['streamingExportEnabled']??null,'freshDailyExportEnabled'=>$l['freshDailyExportEnabled']??null]; } }
        return ['custom_dimensions'=>is_wp_error($m)?['error'=>$m->get_error_code()]:$dims,
            'retention'=>is_wp_error($r)?['error'=>$r->get_error_code()]:array_intersect_key($r,array_flip(['eventDataRetention','userDataRetention','resetUserDataOnNewActivity'])),
            'bigquery_links'=>is_wp_error($b)?['error'=>$b->get_error_code()]:['count'=>count($links),'links'=>$links,'more_pages'=>!empty($b['nextPageToken']),'historical_tables_verified'=>false],
            'path_user_explorer'=>'Native Google UI or separate retained raw-event access; no individual identifiers returned.'];
    }
    public static function dates($input) {
        if (!is_array($input)) { return self::err('input','Report input must be an object.'); }
        $s=$input['start_date']??gmdate('Y-m-d',time()-31*86400); $e=$input['end_date']??gmdate('Y-m-d',time()-86400);
        $parsed=[]; $utc=new DateTimeZone('UTC');
        foreach ([$s,$e] as $d) {
            if (!is_string($d)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$d)) { return self::err('dates','Use valid YYYY-MM-DD dates.'); }
            $dt=DateTimeImmutable::createFromFormat('!Y-m-d',$d,$utc);
            if (!$dt||$dt->format('Y-m-d')!==$d) { return self::err('dates','Use valid YYYY-MM-DD dates.'); }
            $parsed[]=$dt;
        }
        if ($s>$e||$e>gmdate('Y-m-d')||$parsed[1]->getTimestamp()-$parsed[0]->getTimestamp()>90*86400) { return self::err('range','Use an ordered, nonfuture date range of at most 91 days.'); }
        return [['startDate'=>$s,'endDate'=>$e]];
    }
    public static function presets(): array {
        // Generic events/landing/device presets plus explicitly Moksha-scoped choice and scroll presets.
        $eventMetrics=['eventCount','totalUsers'];
        return [
            'choices'=>[['pagePath','eventName','linkText','linkUrl'],$eventMetrics,['moksha_choice_click','moksha_first_choice','book_now_click','whatsapp_click']],
            'scroll'=>[['pagePath','customEvent:percent_scrolled'],$eventMetrics,['scroll_depth']],
            'path_choice'=>[['pagePath','eventName','customEvent:choice_path'],$eventMetrics,['moksha_choice_click','moksha_first_choice']],
            'choice_location'=>[['pagePath','eventName','customEvent:choice_location'],$eventMetrics,['moksha_choice_click','moksha_first_choice']],
            'events'=>[['eventName'],$eventMetrics,[]],
            'landing'=>[['landingPage'],['sessions','engagedSessions','bounceRate','averageSessionDuration'],[]],
            'device'=>[['deviceCategory','eventName'],$eventMetrics,[]],
        ];
    }
    public static function report($input=[]) {
        if (!self::allowed()) { return self::err('forbidden','Administrator access required.',403); }
        $dates=self::dates($input); if (is_wp_error($dates)) { return $dates; }
        $p=$input['preset']??'choices'; $presets=self::presets();
        if (!is_string($p)||!isset($presets[$p])) { return self::err('preset','Unsupported report preset.'); }
        [$dims,$metrics,$events]=$presets[$p]; $offset=$input['offset']??0;
        if (!is_int($offset)||$offset<0||$offset>10000) { return self::err('offset','Offset must be an integer from 0 to 10000.'); }
        $a=self::access(); if (is_wp_error($a)) { return $a; }
        $custom=array_values(array_filter($dims,static function($d){return strpos($d,'customEvent:')===0;}));
        if ($custom) {
            $m=self::property_api($a,'metadata'); if (is_wp_error($m)) { return $m; }
            $names=array_column($m['dimensions']??[],'apiName');
            if (array_diff($custom,$names)) { return self::err('dimension_unavailable','Required custom dimension is not registered or available; no historical breakdown can be inferred.',409); }
        }
        $body=['dateRanges'=>$dates,'dimensions'=>array_map(static function($n){return ['name'=>$n];},$dims),
            'metrics'=>array_map(static function($n){return ['name'=>$n];},$metrics),'limit'=>250,'offset'=>$offset,'returnPropertyQuota'=>true];
        if ($events) { $body['dimensionFilter']=['filter'=>['fieldName'=>'eventName','inListFilter'=>['values'=>$events,'caseSensitive'=>true]]]; }
        $r=self::property_api($a,'report',$body); if (is_wp_error($r)) { return $r; }
        foreach (($r['rows']??[]) as $i=>$row) {
            foreach (($row['dimensionValues']??[]) as $j=>$v) { $r['rows'][$i]['dimensionValues'][$j]['value']=self::safe_dimension($dims[$j]??'',(string)($v['value']??'')); }
        }
        $r['grec_provenance']=['preset'=>$p,'dates'=>$dates,'offset'=>$offset,'source'=>'GA4 Data API','url_values_redacted'=>true,'rows_not_reaggregated'=>true,'not_a_sequential_funnel'=>true];
        return $r;
    }
    private static function decode_bounded(string $v): string {
        // Decode at most three levels; callers reject residual encoded bytes.
        for ($i=0;$i<3;$i++) { $next=rawurldecode($v); if ($next===$v) { break; } $v=$next; }
        return $v;
    }
    private static function sensitive_value(string $v): bool {
        // Screen the same decoded representation as the numeric-path check.
        $v=self::decode_bounded($v);
        if (preg_match('/%[0-9a-f]{2}/i',$v)) { return true; }
        if (!preg_match('//u',$v)||preg_match('~[\x00-\x1f\x7f<>@]|https?://|[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}|[a-f0-9]{32,}|(?:\+?\d[\s().-]*){7,}~i',$v)) { return true; }
        // Preserve ordinary lowercase word slugs; keep mixed-case/digit and opaque long tokens redacted.
        preg_match_all('~[A-Za-z0-9_-]{40,}~',$v,$matches);
        foreach ($matches[0] as $token) {
            if (!preg_match('~^[a-z]+(?:-[a-z]+)+$~D',$token)) { return true; }
        }
        return false;
    }
    private static function truncate_utf8(string $v): string {
        if (!preg_match('//u',$v)) { return '[redacted]'; }
        if (function_exists('mb_substr')) { return mb_substr($v,0,180,'UTF-8'); }
        $v=substr($v,0,180);
        while ($v!==''&&!preg_match('//u',$v)) { $v=substr($v,0,-1); }
        return $v;
    }
    public static function safe_dimension(string $dim,string $v): string {
        if (in_array($dim,['pagePath','landingPage','linkUrl'],true)) {
            if ($v===''||$v==='(not set)') { return $v; }
            if (preg_match('~[\x00-\x20\x7f\\\\]~',$v)) { return '[redacted]'; }
            $p=wp_parse_url($v); if (!is_array($p)||isset($p['user'])||isset($p['pass'])) { return '[redacted]'; }
            if (isset($p['scheme'])&&(!in_array(strtolower($p['scheme']),['http','https'],true)||empty($p['host']))) { return '[redacted]'; }
            $path=$p['path']??'/'; $home=wp_parse_url(home_url('/'));
            if (isset($p['host'])&&strtolower($p['host'])!==strtolower($home['host']??'')) { return '[external destination]'; }
            if ($path===''||$path[0]!=='/') { return '[redacted path]'; }
            if (preg_match('~/(checkout|cart|my-account|staff-booking|self-check-in|pos)(?:/|$)~i',$path,$m)) { return '/'.strtolower($m[1]).'/'; }
            $numeric_path=self::decode_bounded($path);
            // Exempt only a leading plausible year followed by a calendar month or end of path.
            $numeric_path=preg_replace('~^/(?:19|20)\d{2}(?=/(?:0[1-9]|1[0-2])(?:/|$)|/?$)~','/year',$numeric_path);
            if (self::sensitive_value($path)||preg_match('~/\d{4,}(?:/|$)~',$numeric_path)) { return '[redacted path]'; }
            return self::truncate_utf8($path);
        }
        if (strpos($v,'?')!==false||self::sensitive_value($v)) { return '[redacted label]'; }
        return self::truncate_utf8(wp_strip_all_tags($v));
    }
    public static function funnel($input=[]) {
        if (!self::allowed()) { return self::err('forbidden','Administrator access required.',403); }
        $dates=self::dates($input); if (is_wp_error($dates)) { return $dates; }
        $a=self::access(); if (is_wp_error($a)) { return $a; }
        $steps=[['name'=>'Homepage viewed','filterExpression'=>['andGroup'=>['expressions'=>[
            ['funnelEventFilter'=>['eventName'=>'page_view']],
            ['funnelFieldFilter'=>['fieldName'=>'pagePathPlusQueryString','stringFilter'=>['matchType'=>'FULL_REGEXP','value'=>'^/([?].*)?]
        ]]]]];
        foreach (['book_now_click'=>'Booking action','begin_checkout'=>'Checkout started','purchase'=>'Purchase recorded'] as $event=>$label) {
            $steps[]=['name'=>$label,'isDirectlyFollowedBy'=>false,'filterExpression'=>['funnelEventFilter'=>['eventName'=>$event]]];
        }
        $r=self::property_api($a,'funnel',['dateRanges'=>$dates,'funnel'=>['isOpenFunnel'=>false,'steps'=>$steps],
            'funnelBreakdown'=>['breakdownDimension'=>['name'=>'deviceCategory']]]);
        if (is_wp_error($r)) { return $r; }
        $r['grec_provenance']=['source'=>'GA4 native funnel (v1alpha)','dates'=>$dates,'closed_funnel'=>true,'allows_intervening_events'=>true,'not_same_session_guaranteed'=>true,'purchase_not_reconciled_to_woocommerce'=>true]; return $r;
    }
    public static function abilities(): void {
        if (!function_exists('wp_register_ability')) { return; }
        $dates=['start_date'=>['type'=>'string','pattern'=>'^\d{4}-\d{2}-\d{2}$'],'end_date'=>['type'=>'string','pattern'=>'^\d{4}-\d{2}-\d{2}$']];
        $defs=[
            'ga4-status'=>['GA4 connection status','status',[]],
            'ga4-discover'=>['GA4 custom dimensions, retention and export-link discovery','discover',[]],
            'ga4-report'=>['GA4 bounded historical aggregate report','report',['type'=>'object','properties'=>array_merge($dates,['preset'=>['type'=>'string','enum'=>array_keys(self::presets())],'offset'=>['type'=>'integer','minimum'=>0,'maximum'=>10000]]),'additionalProperties'=>false]],
            'ga4-funnel'=>['GA4 native homepage booking funnel (preview API)','funnel',['type'=>'object','properties'=>$dates,'additionalProperties'=>false]],
        ];
        foreach ($defs as $slug=>$d) {
            $args=['label'=>$d[0],'description'=>$d[0].'. Independent read-only Google grant; no credentials, raw user identifiers or property changes.','category'=>'wp-control','execute_callback'=>[__CLASS__,$d[1]],'permission_callback'=>[__CLASS__,'allowed'],
                'meta'=>['public'=>true,'show_in_rest'=>true,'mcp'=>['public'=>true],'annotations'=>['readonly'=>true,'destructive'=>false,'idempotent'=>true]]];
            $args['input_schema']=$d[2]?:['type'=>'object','properties'=>(object)[],'additionalProperties'=>false]; wp_register_ability('wp-control/'.$slug,$args);
        }
    }
}
,'caseSensitive'=>true]]]
        ]]]]];
        foreach (['book_now_click'=>'Booking action','begin_checkout'=>'Checkout started','purchase'=>'Purchase recorded'] as $event=>$label) {
            $steps[]=['name'=>$label,'isDirectlyFollowedBy'=>false,'filterExpression'=>['funnelEventFilter'=>['eventName'=>$event]]];
        }
        $r=self::property_api($a,'funnel',['dateRanges'=>$dates,'funnel'=>['isOpenFunnel'=>false,'steps'=>$steps],
            'funnelBreakdown'=>['breakdownDimension'=>['name'=>'deviceCategory']]]);
        if (is_wp_error($r)) { return $r; }
        $r['grec_provenance']=['source'=>'GA4 native funnel (v1alpha)','dates'=>$dates,'closed_funnel'=>true,'allows_intervening_events'=>true,'not_same_session_guaranteed'=>true,'purchase_not_reconciled_to_woocommerce'=>true]; return $r;
    }
    public static function abilities(): void {
        if (!function_exists('wp_register_ability')) { return; }
        $dates=['start_date'=>['type'=>'string','pattern'=>'^\d{4}-\d{2}-\d{2}$'],'end_date'=>['type'=>'string','pattern'=>'^\d{4}-\d{2}-\d{2}$']];
        $defs=[
            'ga4-status'=>['GA4 connection status','status',[]],
            'ga4-discover'=>['GA4 custom dimensions, retention and export-link discovery','discover',[]],
            'ga4-report'=>['GA4 bounded historical aggregate report','report',['type'=>'object','properties'=>array_merge($dates,['preset'=>['type'=>'string','enum'=>array_keys(self::presets())],'offset'=>['type'=>'integer','minimum'=>0,'maximum'=>10000]]),'additionalProperties'=>false]],
            'ga4-funnel'=>['GA4 native homepage booking funnel (preview API)','funnel',['type'=>'object','properties'=>$dates,'additionalProperties'=>false]],
        ];
        foreach ($defs as $slug=>$d) {
            $args=['label'=>$d[0],'description'=>$d[0].'. Independent read-only Google grant; no credentials, raw user identifiers or property changes.','category'=>'wp-control','execute_callback'=>[__CLASS__,$d[1]],'permission_callback'=>[__CLASS__,'allowed'],
                'meta'=>['public'=>true,'show_in_rest'=>true,'mcp'=>['public'=>true],'annotations'=>['readonly'=>true,'destructive'=>false,'idempotent'=>true]]];
            $args['input_schema']=$d[2]?:['type'=>'object','properties'=>(object)[],'additionalProperties'=>false]; wp_register_ability('wp-control/'.$slug,$args);
        }
    }
}
