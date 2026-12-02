<?php
// Synthetic test: no WordPress install, real credentials, network or production events.
define('ABSPATH', __DIR__);
define('AUTH_KEY', str_repeat('fixture-auth-',5));
define('SECURE_AUTH_KEY', str_repeat('fixture-secure-',5));
class WP_Error {
    private $code; private $message;
    function __construct($c,$m,$d=[]){$this->code=$c;$this->message=$m;}
    function get_error_code(){return $this->code;}
    function get_error_message(){return $this->message;}
}
function is_wp_error($x){return $x instanceof WP_Error;}
function wp_json_encode($x,$flags=0){return json_encode($x,$flags);}
function get_option($k,$default=''){return $GLOBALS['opts'][$k]??$default;}
function add_option($k,$v,$deprecated='',$autoload=false){if(array_key_exists($k,$GLOBALS['opts']))return false;$GLOBALS['opts'][$k]=$v;return true;}
function wp_cache_delete($k,$group){return true;}
class Fixture_DB {
    public $options='wp_options';
    public $before_cas=null;
    public function prepare($sql,...$args){return [$sql,$args];}
    public function get_var($q){if(strpos($q[0],'SELECT option_value')!==0)throw new Exception('Unexpected SELECT');return $GLOBALS['opts'][$q[1][0]]??null;}
    public function query($q){
        if(strpos($q[0],'UPDATE wp_options SET option_value')!==0)throw new Exception('Unexpected UPDATE');
        if($this->before_cas!==null){$cb=$this->before_cas;$this->before_cas=null;$cb();}
        [$next,$key,$expected]=$q[1];
        if(!isset($GLOBALS['opts'][$key])||$GLOBALS['opts'][$key]!==$expected)return 0;
        $GLOBALS['opts'][$key]=$next;return 1;
    }
}
$GLOBALS['wpdb']=new Fixture_DB();

function current_user_can($cap){return $GLOBALS['admin']&&$cap==='manage_options';}
function home_url($path='/'){return 'https://fixture.example'.$path;}
function wp_parse_url($u){return parse_url($u);}
function wp_strip_all_tags($s){return strip_tags($s);}
function wp_remote_retrieve_response_code($r){return $r['code'];}
function wp_remote_retrieve_body($r){return json_encode($r['body']);}
function wp_remote_post($url,$args){
    $GLOBALS['calls'][]=[$url,$args];
    if ($url!=='https://oauth2.googleapis.com/token') { throw new Exception('Unexpected OAuth origin'); }
    return ['code'=>200,'body'=>['access_token'=>'synthetic-access-token','scope'=>$GLOBALS['scope']]];
}
function wp_remote_request($url,$args){
    $GLOBALS['calls'][]=[$url,$args];
    if (strpos($url,'/dataStreams?')!==false) {return ['code'=>200,'body'=>$GLOBALS['streams']];}
    if (substr($url,-9)==='/metadata') {return ['code'=>200,'body'=>['dimensions'=>[['apiName'=>'customEvent:choice_path','customDefinition'=>true]]]];}
    if (strpos($url,'/dataRetentionSettings')!==false){return ['code'=>200,'body'=>['eventDataRetention'=>'TWO_MONTHS','resetUserDataOnNewActivity'=>true]];}
    if (strpos($url,'/bigQueryLinks?')!==false){return ['code'=>200,'body'=>['bigQueryLinks'=>[['dailyExportEnabled'=>true]]]];}
    if (substr($url,-10)===':runReport'){return ['code'=>200,'body'=>['rowCount'=>1,'rows'=>[['dimensionValues'=>[['value'=>'/'],['value'=>'moksha_choice_click'],['value'=>'Reserve'],['value'=>'https://fixture.example/checkout/?token=DO_NOT_EXPOSE#private']],'metricValues'=>[['value'=>'3'],['value'=>'2']]]]]];}
    if (substr($url,-16)===':runFunnelReport'){return ['code'=>200,'body'=>['funnelTable'=>['rows'=>[]]]];}
    throw new Exception('Unexpected provider route');
}
require dirname(__DIR__).'/src/class-grec-secrets.php';
require dirname(__DIR__).'/src/class-grec-ga4.php';
$GLOBALS['admin']=true; $GLOBALS['calls']=[]; $GLOBALS['scope']='https://www.googleapis.com/auth/analytics.readonly';
$GLOBALS['streams']=['dataStreams'=>[['type'=>'WEB_DATA_STREAM','webStreamData'=>['defaultUri'=>'https://fixture.example/']]]];
$c=['property'=>'12345','client_id'=>'test.apps.googleusercontent.com','client_secret'=>'fixture-only'];
$g=['refresh_token'=>'fixture-refresh','config_hash'=>hash('sha256',wp_json_encode($c)),'scope'=>$GLOBALS['scope']];
$GLOBALS['opts']=['grec_ga4_readonly_config'=>GREC_Secrets::seal($c),'grec_ga4_readonly_grant'=>GREC_Secrets::seal($g)];
$passed=0; function check($ok,$label){if(!$ok){fwrite(STDERR,"FAIL $label\n");exit(1);}echo "PASS $label\n";$GLOBALS['passed']++;}
check(GREC_GA4::status()['connected'],'stored readonly grant');
check(strpos(json_encode(GREC_GA4::status()),'fixture-refresh')===false,'no secret in status');
check(GREC_GA4::streams_match($GLOBALS['streams'],'https://fixture.example/'),'same-site stream');
check(!GREC_GA4::streams_match(['dataStreams'=>[['type'=>'WEB_DATA_STREAM','webStreamData'=>['defaultUri'=>'https://other.example/']]]],'https://fixture.example/'),'cross-site stream rejected');
check(!GREC_GA4::streams_match(array_merge($GLOBALS['streams'],['nextPageToken'=>'next']),'https://fixture.example/'),'incomplete stream inventory rejected');
check(!GREC_GA4::streams_match(['dataStreams'=>[['type'=>'IOS_APP_DATA_STREAM']]],'https://fixture.example/'),'mixed app property rejected');
check(is_wp_error(GREC_GA4::dates(['start_date'=>'2026-02-30','end_date'=>'2026-03-01'])),'invalid dates rejected');
check(is_wp_error(GREC_GA4::dates(['start_date'=>'2024-01-01','end_date'=>'2024-12-31'])),'unbounded date range rejected');
check(GREC_GA4::safe_dimension('linkUrl','https://fixture.example/checkout/?token=secret#fragment')==='/checkout/','query and fragment redaction');
check(GREC_GA4::safe_dimension('linkUrl','https://other.example/private?secret=x')==='[external destination]','external URL redaction');
check(GREC_GA4::safe_dimension('linkText','<img src="https://example.com/secret">')==='[redacted label]','markup redaction');
$GLOBALS['admin']=false; $before=count($GLOBALS['calls']);
check(is_wp_error(GREC_GA4::report()),'non-admin blocked');
check(count($GLOBALS['calls'])===$before,'non-admin no network');
$GLOBALS['admin']=true;
check(is_wp_error(GREC_GA4::report(['preset'=>'raw_sql'])),'unsupported preset rejected');
$r=GREC_GA4::report(['preset'=>'choices','property'=>'999999','start_date'=>gmdate('Y-m-d',time()-7*86400),'end_date'=>gmdate('Y-m-d',time()-86400)]);
check(!is_wp_error($r)&&$r['rowCount']===1,'historical report fixture');
check(strpos(json_encode($r),'DO_NOT_EXPOSE')===false,'report token redaction');
$last=end($GLOBALS['calls']);check($last[0]==='https://analyticsdata.googleapis.com/v1beta/properties/12345:runReport','caller property override ignored');
check(json_decode($last[1]['body'],true)['limit']===250,'bounded request');
check($last[1]['redirection']===0,'no redirect forwarding');
$r=GREC_GA4::report(['preset'=>'scroll']);check(is_wp_error($r)&&$r->get_error_code()==='grec_ga4_dimension_unavailable','unregistered scroll dimension fails closed');
$r=GREC_GA4::discover();check(!is_wp_error($r)&&$r['custom_dimensions']===['customEvent:choice_path'],'metadata discovery');
check($r['retention']['eventDataRetention']==='TWO_MONTHS','retention read');
check($r['bigquery_links']['count']===1&&!$r['bigquery_links']['historical_tables_verified'],'link not confused with historical export');
$r=GREC_GA4::funnel();check(!is_wp_error($r)&&$r['grec_provenance']['closed_funnel'],'native funnel fixture');
$last=end($GLOBALS['calls']);$body=json_decode($last[1]['body'],true);
check(count($body['funnel']['steps'])===4&&!$body['funnel']['isOpenFunnel'],'fixed ordered funnel');
$homepage=$body['funnel']['steps'][0]['filterExpression']['andGroup']['expressions'][1]['funnelFieldFilter'];
check($homepage['fieldName']==='pagePathPlusQueryString'&&$homepage['stringFilter']['matchType']==='FULL_REGEXP','exploration-supported homepage filter');
$homepagePattern='~'.$homepage['stringFilter']['value'].'~D';
foreach (['/','/?utm_source=qa','/?'] as $path) { check(preg_match($homepagePattern,$path)===1,'homepage query semantics preserved'); }
foreach (['/book/','/foo?next=/','//external','/foo','/?x=1'.chr(10).'/foo'] as $path) { check(preg_match($homepagePattern,$path)===0,'non-homepage path rejected'); }

$GLOBALS['scope']='https://www.googleapis.com/auth/analytics.edit';
check(is_wp_error(GREC_GA4::report()),'write scope rejected');
$GLOBALS['scope']='https://www.googleapis.com/auth/analytics.readonly';
$GLOBALS['streams']=['dataStreams'=>[['type'=>'WEB_DATA_STREAM','webStreamData'=>['defaultUri'=>'https://other.example/']]]];
check(is_wp_error(GREC_GA4::report()),'property drift rejected on reporting');
unset($GLOBALS['opts']['grec_ga4_readonly_grant']);
check(is_wp_error(GREC_GA4::report()),'missing grant rejected');
// Exercise the actual grant fencing helpers with deterministic CAS interleavings.
function invoke_grant_helper($name,...$args){$m=new ReflectionMethod('GREC_GA4',$name);$m->setAccessible(true);return $m->invoke(null,...$args);}
$key='grec_ga4_readonly_grant';
$raw=invoke_grant_helper('grant_row');check(is_string($raw),'initial generation row created');
$h=hash('sha256',$raw);
check(invoke_grant_helper('invalidate_grant'),'disconnect advances generation');
check(!invoke_grant_helper('complete_grant',$h,$g),'stale callback after disconnect denied');
check(!GREC_GA4::status()['connected'],'disconnect leaves no connected grant');
$h=hash('sha256',invoke_grant_helper('grant_row'));
check(invoke_grant_helper('complete_grant',$h,$g),'current generation callback commits');
check(!invoke_grant_helper('complete_grant',$h,$g),'competing callback cannot replace committed grant');
check(GREC_GA4::status()['connected'],'winning callback remains connected');
$h=hash('sha256',invoke_grant_helper('grant_row'));
$GLOBALS['wpdb']->before_cas=function(){if(!invoke_grant_helper('invalidate_grant'))throw new Exception('Interleaved disconnect failed');};
check(!invoke_grant_helper('complete_grant',$h,$g),'disconnect between read and atomic write wins');
check(!GREC_GA4::status()['connected'],'lost CAS cannot resurrect token');
$h=hash('sha256',invoke_grant_helper('grant_row'));
check(invoke_grant_helper('complete_grant',$h,$g),'fresh explicit authorization works');
check(invoke_grant_helper('invalidate_grant'),'second disconnect succeeds');
check(!GREC_GA4::status()['connected'],'final disconnected state');
// Independent-review privacy, timezone and fresh-config regressions.
foreach (['tel:+919876543210','javascript:alert(1)','mailto:private@example.invalid','data:text/plain,private','https:private'] as $uri) {
    check(GREC_GA4::safe_dimension('linkUrl',$uri)==='[redacted]','reject non-web or malformed scheme');
}
foreach (['123e4567-e89b-12d3-a456-426614174000',str_repeat('a',32),'123e4567%2De89b%2D12d3%2Da456%2D426614174000','%2531%2532%2533%2534%2535%2536%2537%2538'] as $token) {
    check(GREC_GA4::safe_dimension('pagePath','/visit/'.$token)==='[redacted path]','identifier path redaction');
    check(GREC_GA4::safe_dimension('linkText',$token)==='[redacted label]','identifier label redaction');
}
check(GREC_GA4::safe_dimension('linkUrl','https://fixture.example/ritual-menu/?token=private')==='/ritual-menu/','ordinary route preserved');
$long=str_repeat('é',179).'漢字';
check((bool)preg_match('//u',GREC_GA4::safe_dimension('linkText',$long)),'UTF8 truncation remains valid');
check(GREC_GA4::safe_dimension('linkText',"\xff")==='[redacted label]','invalid UTF8 fails closed');
$tz=date_default_timezone_get();
foreach (['Asia/Kolkata','America/New_York','UTC'] as $zone) {
    date_default_timezone_set($zone);
    check(!is_wp_error(GREC_GA4::dates(['start_date'=>'2024-02-29','end_date'=>'2024-03-01'])),'valid leap date in '.$zone);
    check(is_wp_error(GREC_GA4::dates(['start_date'=>'2025-02-29','end_date'=>'2025-03-01'])),'invalid leap date in '.$zone);
    check(!is_wp_error(GREC_GA4::dates(['start_date'=>'2024-01-01','end_date'=>'2024-03-31'])),'90 day UTC interval in '.$zone);
    check(is_wp_error(GREC_GA4::dates(['start_date'=>'2024-01-01','end_date'=>'2024-04-01'])),'91 day UTC interval denied in '.$zone);
}
date_default_timezone_set($tz);
$GLOBALS['admin']=false;
check(is_wp_error(GREC_GA4::status()),'status forbidden is WP_Error');
$GLOBALS['admin']=true;
$before=invoke_grant_helper('cfg');
$GLOBALS['opts']['grec_ga4_readonly_config']=GREC_Secrets::seal(array_merge($before,['property'=>'54321']));
check(invoke_grant_helper('cfg')['property']==='54321','config re-read observes updated database value');
$GLOBALS['opts']['grec_ga4_readonly_config']=GREC_Secrets::seal($before);
// R3 review regressions.
foreach (['/wood-fired-sauna-and-ice-bath-wellness-ritual/','/2026/11/post-name/','/1999/12/31/post-name/','/2026/','/2026'] as $route) {
    check(GREC_GA4::safe_dimension('pagePath',$route)===$route,'normal long slug or date permalink preserved');
}
foreach (['/booking/1234/','/visit/2026/secret/','/2026/13/visit/','/2026/11/123456/','/visit/'.str_repeat('aB9-',12),'/visit/'.str_repeat('z',42),'/visit/'.str_repeat('aB9_',12)] as $route) {
    check(GREC_GA4::safe_dimension('pagePath',$route)==='[redacted path]','numeric or opaque identifier still denied');
}
foreach ([null,42,'broken',['type'=>'WEB_DATA_STREAM','webStreamData'=>'bad'],['type'=>'WEB_DATA_STREAM','webStreamData'=>['defaultUri'=>[]]],['type'=>'WEB_DATA_STREAM','webStreamData'=>['defaultUri'=>42]]] as $stream) {
    check(!GREC_GA4::streams_match(['dataStreams'=>[$stream]],'https://fixture.example/'),'malformed stream fails closed');
}
check(invoke_grant_helper('status_message','CONFIGURATION_SAVED')==='Configuration saved.','known admin status message');
check(invoke_grant_helper('status_message','arbitrary injected status')==='','unknown admin status ignored');
check(invoke_grant_helper('status_message',[])==='','non-string admin status ignored');
$before=count($GLOBALS['calls']);
$expired=hrtime(true)/1e9-1;
$err=invoke_grant_helper('token_request',[],$expired);
check(is_wp_error($err)&&$err->get_error_code()==='grec_ga4_time_budget','expired token budget denied');
$err=invoke_grant_helper('api_with_token','https://analyticsdata.googleapis.com/fixture','synthetic',$expired);
check(is_wp_error($err)&&$err->get_error_code()==='grec_ga4_time_budget','expired API budget denied');
check(count($GLOBALS['calls'])===$before,'expired budget does not call network');
check(invoke_grant_helper('remaining_timeout',hrtime(true)/1e9+100)===8,'individual timeout capped at eight seconds');
check(invoke_grant_helper('remaining_timeout',hrtime(true)/1e9+2)<=2,'remaining budget constrains next request');
foreach ($GLOBALS['calls'] as $call) {
    if (($call[1]['timeout']??99)>8||($call[1]['timeout']??0)<1) { throw new Exception('HTTP timeout outside budget'); }
}
check(true,'all previous provider requests used bounded timeout');
// R4: all path checks must inspect the same bounded-decoded representation.
foreach (['1234','12345','123456'] as $id) {
    $encoded=implode('',array_map(static function($c){return '%'.bin2hex($c);},str_split($id)));
    for ($depth=1;$depth<=4;$depth++) {
        check(GREC_GA4::safe_dimension('pagePath','/booking/'.$encoded.'/')==='[redacted path]','numeric ID rejected at encoding depth '.$depth);
        $encoded=str_replace('%','%25',$encoded);
    }
}
check(GREC_GA4::safe_dimension('pagePath','/2026/11/post-name/')==='/2026/11/post-name/','year exemption retained');
check(GREC_GA4::safe_dimension('pagePath','/2026/11/%2531%2532%2533%2534/')==='[redacted path]','encoded ID after year still redacted');
check(invoke_grant_helper('decode_bounded','%252531%252532%252533%252534')==='1234','shared decoder three passes');
echo "TOTAL $passed passed\n";
