<?php
defined( 'ABSPATH' ) || exit;
final class CAS_Bunny_Uploader {
 const VERSION = 2;
 private static $tx = null;
 private static $locks = array();
 private static $association_scope = null;
 static function boot() {
  add_action('init',array(__CLASS__,'install'));
  add_action('rest_api_init',array(__CLASS__,'routes'));
  add_action('tutor_course_builder_footer',array(__CLASS__,'editor'));
  add_filter('tutor_localize_data',array(__CLASS__,'visibility'),1000);
  add_filter('tutor_lesson_details_response',array(__CLASS__,'details'),30,2);
  add_filter('tutor_course_details_response',array(__CLASS__,'course_details'),30);
  add_action('wp_ajax_tutor_update_course',array(__CLASS__,'course_start'),5);
  add_action('tutor_after_prepare_update_post_meta',array(__CLASS__,'course_finish'),PHP_INT_MAX);
  add_filter('wp_insert_post_data',array(__CLASS__,'preserve_author'),100,4);
  add_action('wp_ajax_tutor_save_lesson',array(__CLASS__,'save_start'),5);
  add_action('tutor/lesson/created',array(__CLASS__,'save_finish'),100);
  add_action('tutor/lesson_update/after',array(__CLASS__,'save_finish'),100);
  foreach(array('add_post_metadata','update_post_metadata','delete_post_metadata') as $hook) add_filter($hook,array(__CLASS__,'guard_meta'),1,5);
  register_shutdown_function(array(__CLASS__,'shutdown'));
 }
 static function config() {
  static $config;
  if(isset($config))return $config;
  $config=array();
  if(defined('CAS_BUNNY_UPLOAD_CONFIG') && is_string(CAS_BUNNY_UPLOAD_CONFIG)){
   $path=realpath(CAS_BUNNY_UPLOAD_CONFIG);$web=realpath(ABSPATH);
   if($path && $web && 0===(fileperms($path)&0077) && !str_starts_with($path,$web.DIRECTORY_SEPARATOR) && is_file($path) && !is_link(CAS_BUNNY_UPLOAD_CONFIG)){
    $value=require $path;if(is_array($value))$config=$value;
   }
  }
  return $config;
 }
 static function enabled(){ $c=self::config();return !empty($c['enabled']) && is_string($c['library_key']??null) && !empty($c['library_key']) && function_exists('cas_video_token_key') && ''!==cas_video_token_key() && preg_match('/^[1-9][0-9]*$/',(string)($c['library_id']??'')); }
 static function table(){global $wpdb;return $wpdb->prefix.'cas_video_jobs';}
 static function install(){
  if(wp_installing())return;
  if((int)get_option('cas_bunny_schema')===self::VERSION)return;
  global $wpdb;require_once ABSPATH.'wp-admin/includes/upgrade.php';$t=self::table();$charset=$wpdb->get_charset_collate();
  dbDelta("CREATE TABLE $t (
   id char(32) NOT NULL,
   kind varchar(12) NOT NULL,
   target varchar(12) NOT NULL DEFAULT 'lesson',
   user_id bigint unsigned NOT NULL,
   course_id bigint unsigned NOT NULL,
   lesson_id bigint unsigned NOT NULL DEFAULT 0,
   context_id char(32) NOT NULL DEFAULT '',
   request_key varchar(64) DEFAULT NULL,
   video_id char(36) NOT NULL DEFAULT '',
   state varchar(20) NOT NULL,
   selection varchar(12) NOT NULL DEFAULT 'keep',
   selected_id char(32) NOT NULL DEFAULT '',
   revision bigint unsigned NOT NULL DEFAULT 0,
   data longtext NOT NULL,
   created bigint unsigned NOT NULL,
   expires bigint unsigned NOT NULL,
   PRIMARY KEY (id),
   UNIQUE KEY request_key (request_key),
   KEY user_state (user_id,state),
   KEY course (course_id),
   KEY video (video_id)
  ) $charset;");
  if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($t)))===$t&&$wpdb->get_var("SHOW COLUMNS FROM $t LIKE 'target'")==='target')update_option('cas_bunny_schema',self::VERSION,false);
 }
 static function error($code,$message,$status=400){return new WP_Error('cas_video_'.$code,$message,array('status'=>$status));}
 static function fail($code,$message,$status=400){throw new RuntimeException(wp_json_encode(array($code,$message,$status)));}
 static function row($id){global $wpdb;if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/',$id))return null;return $wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::table().' WHERE id=%s',$id),ARRAY_A);}
 static function data($row){$v=json_decode($row['data']??'{}',true);return is_array($v)?$v:array();}
 static function update($id,$values){global $wpdb;if(false===$wpdb->update(self::table(),$values,array('id'=>$id)))self::fail('store','The video change could not be recorded.',503);}
 static function cross_author_courses(){
  return current_user_can('manage_options') || (function_exists('cas_content_shared_editor') && cas_content_shared_editor(get_current_user_id()));
 }
 static function course($course){
  $p=get_post((int)$course);$u=get_current_user_id();
  return $u && (current_user_can('manage_cas_content') || current_user_can('manage_options')) && current_user_can('upload_files') && $p && 'courses'===$p->post_type && 'trash'!==$p->post_status
   && current_user_can('edit_post',$p->ID) && ((int)$p->post_author===$u || self::cross_author_courses());
 }
 static function lesson_course($id){global $wpdb;return (int)$wpdb->get_var($wpdb->prepare("SELECT c.ID FROM {$wpdb->posts} l JOIN {$wpdb->posts} t ON t.ID=l.post_parent AND t.post_type='topics' AND t.post_status<>'trash' JOIN {$wpdb->posts} c ON c.ID=t.post_parent AND c.post_type='courses' AND c.post_status<>'trash' WHERE l.ID=%d AND l.post_type='lesson' AND l.post_status<>'trash'",$id));}
 static function topic_course($id){$p=get_post((int)$id);return $p && 'topics'===$p->post_type && 'trash'!==$p->post_status?(int)$p->post_parent:0;}
 static function target($row){return $row['target']??'lesson';}
 static function object_id($row){return 'course'===self::target($row)?(int)$row['course_id']:(int)$row['lesson_id'];}
 static function authority($row,$creator=true){
  if(!$row)self::fail('forbidden','You cannot manage this video.',403);
  if('library'===self::target($row)){
   $u=get_current_user_id();
   if(!$u||!(current_user_can('manage_cas_content')||current_user_can('manage_options'))||($creator&&(int)$row['user_id']!==$u))self::fail('forbidden','You cannot manage this video.',403);
   return;
  }
  if(!self::course((int)$row['course_id']) || ($creator && (int)$row['user_id']!==get_current_user_id()))self::fail('forbidden','You cannot manage this video.',403);
  if($creator && (int)$row['lesson_id'] && !current_user_can('edit_post',(int)$row['lesson_id']))self::fail('forbidden','You cannot edit this lesson.',403);
  if((int)$row['lesson_id'] && self::lesson_course((int)$row['lesson_id'])!==(int)$row['course_id'])self::fail('moved','The lesson moved or is unavailable. Reopen it before continuing.',409);
 }
 static function lock($course){
  global $wpdb;$name='cas-video-'.sha1(DB_NAME.':'.$wpdb->prefix.':'.$course);
  if(isset(self::$locks[$name]))return;
  if(1!==(int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$name)))self::fail('busy','This course is being saved. Please try again.',409);
  self::$locks[$name]=true;
 }
 static function lockjob($id){
  global $wpdb;$name='cas-video-job-'.sha1(DB_NAME.':'.$wpdb->prefix.':'.$id);
  if(isset(self::$locks[$name]))return;
  // Short wait: the critical section is two statements. Held only around the
  // read-modify-write, never across a provider call.
  if(1!==(int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,5)',$name)))self::fail('busy','This upload is being updated. Please try again.',409);
  self::$locks[$name]=true;
 }
 static function unlockjob($id){
  global $wpdb;$name='cas-video-job-'.sha1(DB_NAME.':'.$wpdb->prefix.':'.$id);
  if(!isset(self::$locks[$name]))return;
  $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$name));unset(self::$locks[$name]);
 }
 static function unlock(){global $wpdb;foreach(self::$locks as $name=>$yes)$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$name));self::$locks=array();}
 static function raw($lesson){global $wpdb;$dest=function_exists('get_post_type')&&'courses'===get_post_type($lesson)?'course':'lesson';$rows=$wpdb->get_col($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key='_video' ORDER BY meta_id",$lesson));if(count($rows)>1)self::fail('duplicate','This '.$dest.' has duplicate video records. Ask the administrator to reconcile them.',409);if(!$rows)return array();$value=is_serialized($rows[0])?@unserialize($rows[0],array('allowed_classes'=>false,'max_depth'=>8)):$rows[0];if(!is_array($value)||!self::plain($value))self::fail('shape','This '.$dest.' has an unsupported video record. Ask the administrator to reconcile it.',409);return $value;}
 static function plain($value,$depth=0){if($depth>8||is_object($value)||is_resource($value))return false;if(is_array($value))foreach($value as $child)if(!self::plain($child,$depth+1))return false;return true;}
 static function identity($video){
  if(!is_array($video))$video=array();$media=false;foreach(array('source_video_id','source_html5','source_external_url','source_youtube','source_vimeo','source_shortcode','source_embedded') as $key)if(!empty($video[$key]))$media=true;if(!$media)return hash('sha256','empty');$ref=self::reference($video);
  if($ref)return hash('sha256','bunny:'.$ref['library'].':'.$ref['video']);
  $out=array();foreach(array('source','source_video_id','source_html5','source_external_url','source_youtube','source_vimeo','source_shortcode','source_embedded') as $k)$out[$k]=is_scalar($video[$k]??'')?(string)($video[$k]??''):wp_json_encode($video[$k]);
  return hash('sha256',wp_json_encode($out));
 }
 static function reference($video){
  if(!is_array($video)||'embedded'!==($video['source']??''))return null;
  if(!preg_match('~https://(?:iframe|video)\.mediadelivery\.net/(?:embed|play)/([0-9]+)/([a-f0-9-]{36})(?:[?"\'\s<>]|$)~i',(is_string($video['source_embedded']??null)?$video['source_embedded']:''),$m))return null;
  if(!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i',$m[2]))return null;
  return array('library'=>$m[1],'video'=>strtolower($m[2]));
 }
 static function insert($kind,$course,$lesson,$extra=array()){
  global $wpdb;$id=bin2hex(random_bytes(16));$row=array_merge(array('id'=>$id,'kind'=>$kind,'target'=>'lesson','user_id'=>get_current_user_id(),'course_id'=>$course,'lesson_id'=>$lesson,'state'=>'editing','data'=>'{}','created'=>time(),'expires'=>time()+DAY_IN_SECONDS),$extra);
  if(false===$wpdb->insert(self::table(),$row))self::fail('store','The upload job could not be created.',503);return self::row($id);
 }
 static function context($course,$lesson,$target='lesson'){
  if(!in_array($target,array('lesson','course'),true)||('course'===$target&&$lesson))self::fail('target','Invalid video destination.');
  if(!self::course($course)||($lesson && (self::lesson_course($lesson)!==$course||!current_user_can('edit_post',$lesson))))self::fail('forbidden','You cannot edit this video destination.',403);
  $object='course'===$target?$course:$lesson;
  $raw=$object?self::raw($object):array();
  $data=array('initial_lesson'=>$lesson,'base'=>self::identity($raw));
  if('course'===$target){$data['poster']=(int)($raw['poster']??0);$data['shown_poster']=self::cover_url($data['poster'])?$data['poster']:0;}
  return self::insert('context',$course,$lesson,array('target'=>$target,'data'=>wp_json_encode($data)));
 }
 static function http($method,$video='',$body=null){
  $cfg=self::config();$url='https://video.bunnycdn.com/library/'.rawurlencode((string)$cfg['library_id']).'/videos'.($video?'/'.rawurlencode($video):'');
  $args=array('method'=>$method,'timeout'=>25,'redirection'=>0,'headers'=>array('AccessKey'=>$cfg['library_key'],'Accept'=>'application/json','Content-Type'=>'application/json'));
  if(null!==$body)$args['body']=wp_json_encode($body);
  $response=apply_filters('cas_bunny_provider_response',null,$method,$video,$body);
  if(null===$response)$response=wp_remote_request($url,$args);
  if(is_wp_error($response))self::fail('provider','Bunny could not be reached. Check this upload status before retrying.',503);
  $status=wp_remote_retrieve_response_code($response);$data=json_decode(wp_remote_retrieve_body($response),true);
  if($status<200||$status>=300||!is_array($data))self::fail('provider','Bunny did not confirm the request. The existing video is unchanged.',503);
  return $data;
 }
 static function refresh($job){
  self::authority($job,false);if(in_array($job['state'],array('cancelled','unknown','creating'),true))return $job;
  $v=self::http('GET',$job['video_id']);$cfg=self::config();
  if(($v['guid']??'')!==$job['video_id']||(string)($v['videoLibraryId']??'')!==(string)$cfg['library_id'])self::fail('provider_identity','Bunny returned an unexpected video.',503);
  $state=(int)($v['status']??-1);
  $is_library='library'===self::target($job);
  $ready=$is_library
   ?(4===$state && 100===(int)($v['encodeProgress']??0) && (int)($v['length']??0)>0 && !empty($v['availableResolutions']))
   :(4===$state && (int)($v['length']??0)>0 && !empty($v['availableResolutions']) && !empty($v['outputCodecs']));
  // Merge onto the freshest stored record under a job lock, so an overlapping receipt
  // write cannot be erased by this refresh and this refresh cannot be erased by it.
  global $wpdb;self::lockjob($job['id']);try{$fresh=self::row($job['id']);if(!$fresh)return $job;
  $meta=array_merge(self::data($fresh),array('duration'=>max(0,(int)($v['length']??0)),'progress'=>max(0,min(100,(int)($v['encodeProgress']??0)))));
  $wpdb->query($wpdb->prepare('UPDATE '.self::table().' SET state=%s,data=%s WHERE id=%s AND state NOT IN (\'cancelled\',\'unknown\')',$ready?'ready':(in_array($state,array(5,6),true)?'failed':(0===$state?'uploading':'processing')),wp_json_encode($meta),$job['id']));
  }finally{self::unlockjob($job['id']);}
  return self::row($job['id']);
 }
 static function recoverable($context){
  global $wpdb;$bound=(int)$context['lesson_id']||'course'===self::target($context);
  $scope=array(get_current_user_id(),(int)$context['course_id'],(int)$context['lesson_id'],self::target($context));
  $tail=$bound?'':' AND context_id=%s';
  $latest=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::table()." WHERE kind='video' AND user_id=%d AND course_id=%d AND lesson_id=%d AND target=%s AND state<>'creating'".$tail.' ORDER BY created DESC LIMIT 1',...array_merge($scope,$bound?array():array($context['id']))),ARRAY_A);
  // A newer transfer or an unexpired ready job is the current one; never reach past it.
  if($latest&&in_array($latest['state'],array('uploading','processing'),true)&&(int)$latest['expires']>=time())return null;
  $rows=$wpdb->get_results($wpdb->prepare('SELECT * FROM '.self::table()." WHERE kind='video' AND user_id=%d AND course_id=%d AND lesson_id=%d AND target=%s AND state='ready' AND expires>%d".$tail.' ORDER BY created DESC LIMIT 5',...array_merge(array_merge($scope,array(time())),$bound?array():array($context['id']))),ARRAY_A);
  if(!$rows)return null;
  $object=self::object_id($context);$ref=$object?self::reference(self::raw($object)):null;
  $decisions=$wpdb->get_results($wpdb->prepare('SELECT * FROM '.self::table()." WHERE kind='context' AND user_id=%d AND course_id=%d AND lesson_id=%d AND target=%s AND revision>0",...$scope),ARRAY_A);
  foreach($rows as $job){
   if($ref&&(string)$ref['video']===(string)$job['video_id'])continue;
   $blocked=false;
   foreach($decisions as $d){
    // A decision binds to the job it was about, for as long as that record exists;
    // it never suppresses a transfer created after the decision.
    if($d['selected_id']===$job['id']){$blocked=true;break;}
    // A decision only covers transfers that already existed when it was made.
    // job ids captured at decision time are exact; created is the fallback for older rows.
    $known=self::data($d)['scope_ids']??null;if(is_string($known))$known=json_decode($known,true);
    $known=is_array($known)?$known:null;
    if($known!==null){if(!in_array($job['id'],$known,true))continue;$blocked=true;break;}
    if((int)$d['created']<(int)$job['created'])continue;
    $blocked=true;break;
   }
   if($blocked)continue;
   return self::view($job);
  }
  return null;
 }
 static function preview($guid){
  if('local'===wp_get_environment_type()){ $local=apply_filters('cas_bunny_test_preview',null,$guid);if($local)return $local; }
  $cfg=self::config();$url='https://iframe.mediadelivery.net/embed/'.(int)$cfg['library_id'].'/'.$guid.'?autoplay=false&preload=false';
  return function_exists('cas_video_sign_url')?cas_video_sign_url($url):null;
 }
 static function same_destination($context,$job){
  if(!$context||!$job||'video'!==($job['kind']??''))return false;
  if(self::target($job)!==self::target($context)||(int)$job['course_id']!==(int)$context['course_id'])return false;
  if((int)$job['user_id']!==(int)$context['user_id']&&!current_user_can('manage_options'))return false;
  if('course'===self::target($context))return true;
  if((int)$context['lesson_id']>0)return (int)$job['lesson_id']===(int)$context['lesson_id'];
  return (string)($job['context_id']??'')===(string)$context['id'];
 }
 static function view($row){
  global $wpdb;
  $data=self::data($row);$out=array('id'=>$row['id'],'target'=>self::target($row),'lesson'=>(int)$row['lesson_id'],'state'=>$row['state'],'revision'=>(int)$row['revision'],'selection'=>$row['selection'],'selected'=>$row['selected_id'],'duration'=>(int)($data['duration']??0),'progress'=>(int)($data['progress']??0),'received'=>(int)($data['received']??0),'expires'=>(int)$row['expires']);
  if('ready'===$row['state'])$out['preview']=self::preview($row['video_id']);
  if('context'===$row['kind']){
   $object=self::object_id($row);$raw=$object?self::raw($object):array();$ref=self::reference($raw);$cfg=self::config();
   $runtime=is_array($raw['runtime']??null)?$raw['runtime']:array();$bound=(int)$row['lesson_id']||'course'===self::target($row);$pending=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::table()." WHERE kind='video' AND user_id=%d AND course_id=%d AND lesson_id=%d AND target=%s AND state IN ('uploading','processing') AND expires>%d".($bound?'':' AND context_id=%s')." ORDER BY created DESC LIMIT 1",...array_merge(array(get_current_user_id(),(int)$row['course_id'],(int)$row['lesson_id'],self::target($row),time()),$bound?array():array($row['id']))),ARRAY_A);$out['pending']=$pending?self::view($pending):null;$out['recoverable']=self::recoverable($row);$choice=$row['selected_id']?self::row($row['selected_id']):null;$out['candidate']=$choice&&'use'===$row['selection']&&'ready'===$choice['state']&&self::same_destination($row,$choice)&&self::course((int)$choice['course_id'])?self::view($choice):null;
   $out['current']=array('duration'=>(int)($runtime['hours']??0)*3600+(int)($runtime['minutes']??0)*60+(int)($runtime['seconds']??0),'has_video'=>self::identity($raw)!==self::identity(array()),'preview'=>$ref&&(string)$ref['library']===(string)$cfg['library_id']?self::preview($ref['video']):null);
  }
  return $out;
 }
 static function permission($request){return self::enabled() && get_current_user_id() && wp_verify_nonce($request->get_header('X-WP-Nonce'),'wp_rest') && (current_user_can('manage_cas_content') || current_user_can('manage_options')) && current_user_can('upload_files')?true:self::error('forbidden','Sign in with an authorised content account.',403);}
 static function routes(){
  foreach(array('contexts','uploads','library','contexts/(?P<id>[a-f0-9]{32})','contexts/(?P<id>[a-f0-9]{32})/selection','uploads/(?P<id>[a-f0-9]{32})','uploads/(?P<id>[a-f0-9]{32})/authorisation','uploads/(?P<id>[a-f0-9]{32})/received','uploads/(?P<id>[a-f0-9]{32})/cancel') as $route){
   $method=in_array($route,array('library','contexts/(?P<id>[a-f0-9]{32})','uploads/(?P<id>[a-f0-9]{32})'),true)?'GET':'POST';
   register_rest_route('cas-video/v1','/'.$route,array('methods'=>$method,'permission_callback'=>array(__CLASS__,'permission'),'callback'=>static function($r)use($route){try{return CAS_Bunny_Uploader::api($route,$r);}catch(Throwable $e){$d=json_decode($e->getMessage(),true);return CAS_Bunny_Uploader::error($d[0]??'unexpected',$d[1]??'The video operation could not be verified. Please reload.',(int)($d[2]??503));}finally{CAS_Bunny_Uploader::unlock();}}));
  }
 }
 static function enforce_upload_quotas($uid,$now){
  global $wpdb;$since=$now-DAY_IN_SECONDS;
  $raw_count=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.self::table()." WHERE kind='video' AND user_id=%d AND created>%d",$uid,$since));
  if($raw_count>=40)self::fail('quota','The daily upload-attempt safety limit (40) has been reached. Wait 24 hours or ask the administrator.',429);
  $count=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.self::table()." WHERE kind='video' AND user_id=%d AND state NOT IN ('failed','cancelled') AND created>%d",$uid,$since));
  if($count>=20)self::fail('quota','The daily upload-job allowance (20 completed or in-progress uploads in 24 hours; failed and cancelled uploads do not count) has been reached. Ask the administrator.',429);
  $active=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.self::table()." WHERE kind='video' AND user_id=%d AND state IN ('creating','uploading','processing') AND expires>%d",$uid,$now));
  if($active>=2){
   $active_rows=$wpdb->get_results($wpdb->prepare('SELECT target,course_id,lesson_id,state,data FROM '.self::table()." WHERE kind='video' AND user_id=%d AND state IN ('creating','uploading','processing') AND expires>%d ORDER BY created DESC LIMIT 5",$uid,$now),ARRAY_A);
   $labels=array();
   foreach((array)$active_rows as $ar){
    $t=self::target($ar);
    $course_post=!empty($ar['course_id'])?get_post((int)$ar['course_id']):null;
    $course_name=$course_post&&!empty($course_post->post_title)?trim((string)$course_post->post_title):'';
    $lesson_post=!empty($ar['lesson_id'])?get_post((int)$ar['lesson_id']):null;
    $lesson_name=$lesson_post&&!empty($lesson_post->post_title)?trim((string)$lesson_post->post_title):'';
    $job_title=trim((string)(self::data($ar)['title']??''));
    if('library'===$t){
     $part=$job_title?($job_title.' (Library upload)'):'Library upload';
    }elseif('course'===$t){
     $part=$course_name?($course_name.' (Course Highlights)'):($job_title?$job_title.' (Course Highlights)':'Course Highlights');
    }else{
     $lname=$lesson_name?:$job_title;
     if($course_name&&$lname)$part=$course_name.' — '.$lname;
     elseif($lname)$part=$lname;
     elseif($course_name)$part=$course_name.' (new lesson)';
     else $part='another lesson';
    }
    if(!in_array($part,$labels,true))$labels[]=$part;
   }
   $where=$labels?' Active uploads: '.implode('; ',$labels).'.':'';
   self::fail('active','Finish or cancel an existing upload first (up to 2 active uploads allowed).'.$where,429);
  }
 }
 static function build_tus_authorisation($row){
  $cfg=self::config();$now=time();$expires=min((int)$row['expires'],$now+2*HOUR_IN_SECONDS);$endpoint='https://video.bunnycdn.com/tusupload';
  if('local'===wp_get_environment_type())$endpoint=apply_filters('cas_bunny_test_upload_endpoint',$endpoint,$row);
  return array('endpoint'=>$endpoint,'video'=>$row['video_id'],'library'=>(string)$cfg['library_id'],'now'=>$now,'expires'=>$expires,'signature'=>hash('sha256',$cfg['library_id'].$cfg['library_key'].$expires.$row['video_id']));
 }
 static function sanitize_library_title($raw){
  $s=is_scalar($raw)?(string)$raw:'';
  $s=preg_replace('/[\x00-\x1F\x7F]+/u',' ',$s);
  $s=sanitize_text_field($s);
  $s=trim(preg_replace('/\s+/u',' ',$s));
  if(''===$s)return 'Untitled Video';
  if(function_exists('mb_substr'))return trim(mb_substr($s,0,200,'UTF-8'))?:'Untitled Video';
  return trim(substr($s,0,200))?:'Untitled Video';
 }
 static function library_view($row){
  $data=self::data($row);
  $out=array('id'=>$row['id'],'guid'=>(string)($row['video_id']??''),'title'=>(string)($data['title']??''),'target'=>'library','target_type'=>'library','post_id'=>0,'state'=>$row['state'],'duration'=>(int)($data['duration']??0),'progress'=>(int)($data['progress']??0),'received'=>(int)($data['received']??0),'expires'=>(int)$row['expires']);
  if('ready'===$row['state']&&!empty($row['video_id']))$out['preview']=self::preview($row['video_id']);
  return $out;
 }
 static function library_create(array $params){
  global $wpdb;
  if(!self::enabled())self::fail('unconfigured','Bunny Stream is awaiting server configuration.',503);
  $uid=get_current_user_id();
  if(!$uid)self::fail('unauthorized','Sign in to upload Bunny videos.',401);
  if(!(current_user_can('manage_cas_content')||current_user_can('manage_options')))self::fail('forbidden','You do not have permission to upload Bunny videos.',403);
  $target_type=isset($params['target_type'])&&is_string($params['target_type'])?trim($params['target_type']):'library';
  if('library'!==$target_type)self::fail('target','Dashboard uploads must use target_type=library.',400);
  $post_id=isset($params['post_id'])?(int)$params['post_id']:0;
  if(0!==$post_id)self::fail('post_id','Library uploads must use post_id=0.',400);
  $request=isset($params['request'])&&is_string($params['request'])?trim($params['request']):'';
  if(''===$request){$request=bin2hex(random_bytes(16));}
  elseif(!preg_match('/^[a-f0-9]{32}$/',$request))self::fail('request','Invalid upload request.',400);
  $title=self::sanitize_library_title($params['title']??'');
  $key=hash('sha256',$uid.':library:'.$request);
  $existing_id=$wpdb->get_var($wpdb->prepare('SELECT id FROM '.self::table().' WHERE request_key=%s',$key));
  if($existing_id){
   $existing=self::row($existing_id);
   if($existing&&(int)$existing['user_id']===$uid&&'library'===self::target($existing))return self::library_view($existing);
  }
  self::lock('library-'.$uid);
  self::enforce_upload_quotas($uid,time());
  $job=self::insert('video',0,0,array('target'=>'library','context_id'=>'','state'=>'creating','request_key'=>$key,'data'=>wp_json_encode(array('title'=>$title))));
  self::unlock();
  try{
   $v=self::http('POST','',array('title'=>$title));
   if((isset($v['videoLibraryId'])&&(string)$v['videoLibraryId']!==(string)self::config()['library_id'])||!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i',$v['guid']??''))self::fail('provider','Bunny did not confirm a video ID.',503);
   $guid=strtolower($v['guid']);
   self::update($job['id'],array('video_id'=>$guid));
   $wpdb->query($wpdb->prepare('UPDATE '.self::table()." SET state='uploading' WHERE id=%s AND state='creating'",$job['id']));
   if(function_exists('cas_audit_log'))cas_audit_log('bunny_library_upload_created','job='.substr($job['id'],0,8).' guid='.$guid);
  }catch(Throwable $e){
   $wpdb->query($wpdb->prepare('UPDATE '.self::table()." SET state='unknown' WHERE id=%s AND state='creating'",$job['id']));
   throw $e;
  }
  return self::library_view(self::row($job['id']));
 }
 static function library_authorisation($id){
  $row=self::row($id);self::authority($row,true);
  if('video'!==$row['kind']||'library'!==self::target($row))self::fail('wrong_job','Invalid upload job.',400);
  if(!in_array($row['state'],array('uploading','processing'),true)||(int)$row['expires']<time()||!$row['video_id'])self::fail('expired','This upload cannot be resumed. Check its status.',409);
  return self::build_tus_authorisation($row);
 }
 static function library_received($id){
  $row=self::row($id);self::authority($row,true);
  if('video'!==$row['kind']||'library'!==self::target($row))self::fail('wrong_job','Invalid upload job.',400);
  if(!in_array($row['state'],array('uploading','processing','ready'),true))self::fail('state','This upload is not awaiting receipt confirmation.',409);
  self::lockjob($row['id']);
  try{
   $fresh=self::row($row['id']);
   $data=self::data($fresh);
   if(empty($data['received'])){$data['received']=time();self::update($row['id'],array('data'=>wp_json_encode($data)));}
  }finally{self::unlockjob($row['id']);}
  return self::library_view(self::row($row['id']));
 }
 static function library_status($id){
  $row=self::row($id);self::authority($row,true);
  if('video'!==$row['kind']||'library'!==self::target($row))self::fail('wrong_job','Invalid upload job.',400);
  $refreshed=self::refresh($row);
  if('ready'===$refreshed['state']&&class_exists('CAS_Bunny_Inventory'))CAS_Bunny_Inventory::clear_cache();
  return self::library_view($refreshed);
 }
 static function library_cancel($id){
  global $wpdb;
  $row=self::row($id);self::authority($row,true);
  if('video'!==$row['kind']||'library'!==self::target($row))self::fail('wrong_job','Invalid upload job.',400);
  self::lockjob($id);
  try{
   $changed=$wpdb->query($wpdb->prepare('UPDATE '.self::table()." SET state='cancelled' WHERE id=%s AND state IN ('creating','uploading','processing','failed','unknown')",$id));
   if(1!==$changed)self::fail('complete','The upload is complete or already cancelled.',409);
  }finally{self::unlockjob($id);}
  if(class_exists('CAS_Bunny_Inventory'))CAS_Bunny_Inventory::clear_cache();
  if(function_exists('cas_audit_log'))cas_audit_log('bunny_library_upload_cancelled','job='.substr($id,0,8).' guid='.($row['video_id']?:'none'));
  return self::library_view(self::row($id));
 }
 static function api($route,$r){
  global $wpdb;$course=absint($r['course']);$id=$r['id'];
  if('contexts'===$route)return self::view(self::context($course,absint($r['lesson']),$r['target']??'lesson'));
  if('library'===$route){
   self::fail('forbidden','Choosing an existing video is disabled. Upload a video directly for this destination.',403);
  }
  if('uploads'===$route){
   $ctx=self::row($r['context']);self::authority($ctx);$dest='course'===self::target($ctx)?'course':'lesson';if('context'!==$ctx['kind']||'editing'!==$ctx['state']||(int)$ctx['expires']<time())self::fail('expired','Reopen the '.$dest.' before uploading.',409);
   $request=$r['request'];if(!is_string($request)||!preg_match('/^[a-f0-9]{32}$/',$request))self::fail('request','Invalid upload request.');
   $title=sanitize_text_field((string)$r['title']);if(!$title||strlen($title)>500)self::fail('title','Enter a '.$dest.' name before uploading.');
   $key=hash('sha256',get_current_user_id().':'.$ctx['id'].':'.$request);$existing=$wpdb->get_var($wpdb->prepare('SELECT id FROM '.self::table().' WHERE request_key=%s',$key));if($existing)return self::view(self::row($existing));
   self::lock((int)$ctx['course_id']);
   self::enforce_upload_quotas(get_current_user_id(),time());
   $job=self::insert('video',(int)$ctx['course_id'],(int)$ctx['lesson_id'],array('target'=>self::target($ctx),'context_id'=>$ctx['id'],'state'=>'creating','request_key'=>$key,'data'=>wp_json_encode(array('title'=>$title))));self::unlock();
   try{$v=self::http('POST','',array('title'=>$title.' ['.substr($job['id'],0,8).']'));if((isset($v['videoLibraryId'])&&(string)$v['videoLibraryId']!==(string)self::config()['library_id'])||!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i',$v['guid']??''))self::fail('provider','Bunny did not confirm a video ID.',503);self::update($job['id'],array('video_id'=>strtolower($v['guid'])));$wpdb->query($wpdb->prepare('UPDATE '.self::table()." SET state='uploading' WHERE id=%s AND state='creating'",$job['id']));}catch(Throwable $e){$wpdb->query($wpdb->prepare('UPDATE '.self::table()." SET state='unknown' WHERE id=%s AND state='creating'",$job['id']));throw $e;}
   return self::view(self::row($job['id']));
  }
  $row=self::row($id);self::authority($row);$dest='course'===self::target($row)?'course':'lesson';if(str_starts_with($route,'contexts/')){
   if('context'!==$row['kind'])self::fail('wrong_job','Invalid editor session.');
   if(str_ends_with($route,'/selection')){
    if('editing'!==$row['state']||(int)$row['expires']<time())self::fail('saved','Reopen the '.$dest.' before choosing another video.',409);
    $selection=$r['selection'];if(!in_array($selection,array('keep','use','remove'),true))self::fail('selection','Invalid video choice.');$chosen='';
    if('use'===$selection){$job=self::row($r['video']);self::authority($job,true);if(!self::same_destination($row,$job))self::fail('destination','Only a video uploaded for this destination can be attached here.',403);if('course'===self::target($row)&&true!==$r->get_param('public_preview'))self::fail('public_preview','Confirm that this film is approved for the public course preview.',403);$job=self::refresh($job);if('ready'!==$job['state'])self::fail('not_ready','The video is not ready yet.',409);$chosen=$job['id'];}
    self::lock((int)$row['course_id']);$row=self::row($id);if('editing'!==$row['state']||(int)$row['expires']<time())self::fail('saved','Reopen the '.$dest.'.',409);
    $data=self::data($row);$data['public_ack']='course'===self::target($row)&&'use'===$selection?$chosen:'';
    // Record which transfers already existed, so a later replacement is unambiguous
    // even when both records share a second-granularity timestamp.
    $bound=(int)$row['lesson_id']||'course'===self::target($row);
    $existing=$wpdb->get_col($wpdb->prepare('SELECT id FROM '.self::table()." WHERE kind='video' AND user_id=%d AND course_id=%d AND lesson_id=%d AND target=%s".($bound?'':' AND context_id=%s'),get_current_user_id(),(int)$row['course_id'],(int)$row['lesson_id'],self::target($row),...($bound?array():array($row['id']))));
    $data['scope_ids']=array_values(array_map('strval',(array)$existing));
    self::update($id,array('selection'=>$selection,'selected_id'=>$chosen,'revision'=>(int)$row['revision']+1,'data'=>wp_json_encode($data)));return self::view(self::row($id));
   }return self::view($row);
  }
  if('video'!==$row['kind'])self::fail('wrong_job','Invalid upload job.');
  if(str_ends_with($route,'/cancel')){self::lock((int)$row['course_id']);$ctx=self::row($row['context_id']);if(!$ctx||'editing'!==$ctx['state'])self::fail('saved','This video may already be saved. Reopen the '.$dest.' to check.',409);$changed=$wpdb->query($wpdb->prepare('UPDATE '.self::table()." SET state='cancelled' WHERE id=%s AND state IN ('creating','uploading','processing','failed','unknown')",$id));if(1!==$changed)self::fail('complete','The upload is complete or already cancelled. Keep or remove its '.$dest.' selection instead.',409);if($ctx['selected_id']===$id)self::update($ctx['id'],array('selected_id'=>'','selection'=>'keep','revision'=>(int)$ctx['revision']+1));return self::view(self::row($id));}
  if(str_ends_with($route,'/authorisation')){
   $ctx=self::row($row['context_id']);$next=$r['context']?self::row($r['context']):null;if($next){self::authority($next);if('context'!==$next['kind']||'editing'!==$next['state']||(int)$next['course_id']!==(int)$row['course_id']||self::target($next)!==self::target($row)||((int)$row['lesson_id'] && (int)$next['lesson_id']!==(int)$row['lesson_id']))self::fail('context','Resume this upload in its original '.$dest.'.',409);self::update($row['id'],array('context_id'=>$next['id']));$ctx=$next;}if(!$ctx||'editing'!==$ctx['state']||(int)$ctx['expires']<time()||!in_array($row['state'],array('uploading','processing'),true)||(int)$row['expires']<time()||!$row['video_id'])self::fail('expired','This upload cannot be resumed. Check its status.',409);
   return self::build_tus_authorisation($row);
  }
  if(str_ends_with($route,'/received')){
   // Bunny answered the whole transfer. Record that once, so a departure message is
   // backed by durable state rather than a browser progress display or a Ready status.
   if(!in_array($row['state'],array('uploading','processing','ready'),true))self::fail('state','This upload is not awaiting receipt confirmation.',409);
   self::lockjob($row['id']);
   try{$data=self::data(self::row($row['id']));if(empty($data['received'])){$data['received']=time();self::update($row['id'],array('data'=>wp_json_encode($data)));}}
   finally{self::unlockjob($row['id']);}
   return self::view(self::row($row['id']));
  }
  return self::view(self::refresh($row));
 }
 static function editor(){
  $course=isset($_GET['course_id'])&&is_scalar($_GET['course_id'])?absint($_GET['course_id']):0;
  if(!self::course($course))return;
  if(!self::enabled()){echo '<p class="notice notice-info">Lesson video uploads are awaiting private server configuration and provider verification. Existing videos are unchanged.</p>';return;}
  wp_enqueue_script('cas-bunny-tus',plugins_url('vendor/tus.min.js',__FILE__),array(),'4.3.1',true);
  wp_enqueue_script('cas-bunny-editor',plugins_url('assets/editor.js',__FILE__),array('cas-bunny-tus','wp-element','tutor-course-builder'),'1.3.2',true);
  wp_enqueue_style('cas-bunny-editor',plugins_url('assets/editor.css',__FILE__),array(),'1.3.2');
  wp_localize_script('cas-bunny-editor','casBunnyEditor',array('course'=>$course,'user'=>get_current_user_id(),'root'=>rest_url('cas-video/v1/'),'nonce'=>wp_create_nonce('wp_rest'),'coverHelp'=>'Choose a public image to show before the highlights video plays. This does not change the film or the Course Card Cover. Save the course to apply it. Recommended 16:9 (width:height), e.g. 1920 × 1080 px (width × height). The cover crops to the player frame. This is a recommendation, not an upload requirement.'));
 }
 static function visibility($data){
  $course=isset($_GET['course_id'])&&is_scalar($_GET['course_id'])?absint($_GET['course_id']):0;
  if(self::enabled()&&self::course($course)){
   $role=current_user_can('administrator')?'admin':'instructor';
   if(!is_array($data['visibility_control']??null))$data['visibility_control']=array();if(!is_array($data['visibility_control']['course_builder']??null))$data['visibility_control']['course_builder']=array();
   $data['visibility_control']['course_builder']['basics_intro_video_'.$role]='off';
   if(!(current_user_can('manage_options')&&!empty($_GET['cas_bunny_advanced']))){$data['visibility_control']['course_builder']['curriculum_lesson_video_'.$role]='off';
   $data['visibility_control']['course_builder']['curriculum_lesson_video_playback_time_'.$role]='off';}
  }return $data;
 }
 static function details($data,$id){
  if(!self::enabled())return $data;
  try{$course=self::lesson_course((int)$id);if(self::course($course)){$ctx=self::context($course,(int)$id);$data['_cas_bunny_edit']=$ctx['id'].':0';}}catch(Throwable $e){$data['_cas_bunny_edit']='';}
  return $data;
 }
 static function cover_url($id){
  return function_exists('cas_course_highlights_public_image')&&cas_course_highlights_public_image($id)&&current_user_can('read_post',$id)?wp_get_attachment_image_url($id,'large'):false;
 }
 static function cover_choice($value){
  // Tutor serializes its native image picker to a JSON object, or "null" on removal.
  if('null'===$value)return 0;
  $image=is_string($value)?json_decode(wp_unslash($value),true):null;
  $id=$image['id']??null;
  if((!is_int($id)&&!is_string($id))||!preg_match('/^[1-9][0-9]*$/D',(string)$id)||!($id=filter_var($id,FILTER_VALIDATE_INT)))self::fail('cover','Choose a valid cover image from the Media Library.',400);
  return $id;
 }
 static function course_details($data){
  if(!self::enabled())return $data;
  try{$course=absint($data['ID']??0);if(self::course($course)){
   $ctx=self::context($course,0,'course');$data['_cas_bunny_course_edit']=$ctx['id'].':0';
   $id=self::data($ctx)['poster'];
   $url=self::cover_url($id);
   $data['_cas_bunny_course_cover']=$url?array('id'=>$id,'url'=>$url):null;
  }}catch(Throwable $e){$data['_cas_bunny_course_edit']='';}
  return $data;
 }
 static function course_start(){self::begin('course');}
 static function course_finish($id){if(self::$tx&&'course'===self::$tx['target'])self::save_finish($id);}
 static function save_start(){self::begin('lesson');}
 static function begin($target){
  if(!self::enabled())return;
  try{
   if(!function_exists('cas_builder_nonce_valid')||!cas_builder_nonce_valid()||'POST'!==($_SERVER['REQUEST_METHOD']??''))self::fail('nonce','Reopen the editor and try again.',403);
   $courseMode='course'===$target;
   $topic=isset($_POST['topic_id'])&&is_scalar($_POST['topic_id'])?absint($_POST['topic_id']):0;
   $course=$courseMode?(isset($_POST['course_id'])&&is_scalar($_POST['course_id'])?absint($_POST['course_id']):0):self::topic_course($topic);
   $lesson=$courseMode?0:(isset($_POST['lesson_id'])&&is_scalar($_POST['lesson_id'])?absint($_POST['lesson_id']):0);$object=$courseMode?$course:$lesson;
   if(!self::course($course)||($lesson&&self::lesson_course($lesson)!==$course)||($lesson&&!current_user_can('edit_post',$lesson)))self::fail('forbidden','You cannot save this video destination.',403);
   $field=$courseMode?'_cas_bunny_course_edit':'_cas_bunny_edit';$token=$_POST[$field]??'';if(!is_string($token))self::fail('context','Invalid editor session.');
   $ctx=null;$revision=0;
   if($token){
    if(!preg_match('/^([a-f0-9]{32}):([0-9]+)$/',$token,$m))self::fail('context','Reopen the editor before saving.',409);
    $ctx=self::row($m[1]);$revision=(int)$m[2];self::authority($ctx);
    if('context'!==$ctx['kind']||self::target($ctx)!==$target||(int)$ctx['course_id']!==$course||(int)('saved'===$ctx['state']?(self::data($ctx)['initial_lesson']??$ctx['lesson_id']):$ctx['lesson_id'])!==$lesson)self::fail('context','The video selection belongs to a different destination.',409);
   }
   if(!$courseMode&&$lesson&&!$ctx)self::fail('context','Reopen the lesson to load its current video before saving.',409);
   $posted=is_array($_POST['video']??null)?wp_unslash($_POST['video']):array();$payload=wp_unslash($_POST);unset($payload['_tutor_nonce'],$payload['_wpnonce']);$payload['video']=self::identity($posted);$fingerprint=hash('sha256',wp_json_encode($payload));
   if($ctx&&'saved'===$ctx['state']){
    $savedObject=$courseMode?$course:(int)$ctx['lesson_id'];
    $data=self::data($ctx);$savedRaw=self::raw($savedObject);
    if(($data['payload']??'')===$fingerprint&&($data['saved_identity']??'')===self::identity($savedRaw)&&(!$courseMode||!isset($data['saved_cover'])||(int)($savedRaw['poster']??0)===$data['saved_cover']))wp_send_json(array('status_code'=>200,'message'=>'This change was already saved.','data'=>$savedObject));
    self::fail('used','This editor session was already saved. Reopen the editor.',409);
   }
   $selected=null;
   if($ctx&&'use'===$ctx['selection']&&0!==$revision){
    $selected=self::row($ctx['selected_id']);self::authority($selected,true);
    if(!self::same_destination($ctx,$selected))self::fail('destination','Only a video uploaded for this destination can be attached here.',403);
    $selected=self::refresh($selected);if('ready'!==$selected['state'])self::fail('ready','Wait until the chosen video is ready before saving.',409);
   }
   self::lock($course);global $wpdb;$tables=array($wpdb->posts,$wpdb->postmeta,self::table());$formats=implode(',',array_fill(0,3,'%s'));
   $engines=$wpdb->get_col($wpdb->prepare("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ($formats)",$tables));
   if(count($engines)!==3||array_filter($engines,static function($engine){return 'INNODB'!==strtoupper($engine);}))self::fail('engine','Video saving needs transactional database tables. Contact the administrator.',503);
   // A material save must see the poster committed by the previous image-lock holder.
   if(($courseMode||!empty($_POST['tutor_attachments']))&&false===$wpdb->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED'))self::fail('isolation','The save could not verify image visibility.',503);
   if(false===$wpdb->query('START TRANSACTION'))self::fail('transaction','The save could not be started.',503);
   self::$tx=array('target'=>$target,'object'=>$object,'course'=>$course,'lesson'=>$lesson,'context'=>$ctx?$ctx['id']:null,'selected'=>$selected?$selected['id']:null,'payload'=>$fingerprint,'initial_lesson'=>$lesson,'expected'=>null,'connection'=>self::connection(),'touched'=>array($object));
   $wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE ID=%d FOR UPDATE",$course));
   if(!$courseMode){$wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE ID=%d FOR UPDATE",$topic));if($lesson)$wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE ID=%d FOR UPDATE",$lesson));}
   if(!self::course($course)||(!$courseMode&&self::topic_course($topic)!==$course)||($lesson&&self::lesson_course($lesson)!==$course))self::fail('moved','The course or lesson changed. Reopen the editor.',409);
   $raw=$object?self::raw($object):array();
   if($ctx){
    $wpdb->get_var($wpdb->prepare('SELECT id FROM '.self::table().' WHERE id=%s FOR UPDATE',$ctx['id']));$ctx=self::row($ctx['id']);
    if(0===$revision&&(int)$ctx['revision']>0){$ctx['selection']='keep';$ctx['selected_id']='';$selected=null;self::$tx['selected']=null;self::update($ctx['id'],array('selection'=>'keep','selected_id'=>''));}
    if('editing'!==$ctx['state']||(0!==$revision&&(int)$ctx['revision']!==$revision)||(int)$ctx['expires']<time())self::fail('stale','The video choice changed. Reopen the editor.',409);
    if((self::data($ctx)['base']??'')!==self::identity($raw))self::fail('conflict','The saved video changed in another editor. Reopen it to keep the latest version.',409);
   }
   if($courseMode){
    $existing=(int)($raw['poster']??0);$poster=$existing;
    if(isset($_POST['_cas_bunny_course_cover'])&&'undefined'!==$_POST['_cas_bunny_course_cover']){
     $requested=self::cover_choice($_POST['_cas_bunny_course_cover']);
     // An unchanged (including hidden/unavailable) picker must never overwrite a newer cover.
     $base=$ctx?self::data($ctx):array();
     $original=(int)($base['poster']??0);
     $shown=$base['shown_poster']??0;
     if($requested!==$shown){
      if(!$ctx||!array_key_exists('poster',$base)||$existing!==$original)self::fail('cover_conflict','The saved cover may have changed. Reopen the editor before changing it.',409);
      if($requested){
       if(!function_exists('cas_private_image_write_lock')||!cas_private_image_write_lock($requested))self::fail('cover_busy','This cover image is being saved elsewhere. Please try again.',409);
       // Discard any WordPress metadata cached before this request acquired the image lock.
       wp_cache_delete($requested,'post_meta');
       if(!self::cover_url($requested))self::fail('cover','Choose a public image you can access, not private course materials.',403);
       self::$tx['new_cover']=$requested;
      }
      $poster=$requested;
     }
    }
    foreach((array)($_POST['tutor_attachments']??array()) as $id)if($poster&&is_scalar($id)&&ctype_digit((string)$id)&&$poster===(int)$id)self::fail('cover','Use a separate public image for the cover, not a course material.',403);
    self::$tx['cover']=$poster;
    self::$tx['poster_url']=$poster===$existing?($raw['poster_url']??null):null;
   }
   if($selected){
    $selected=self::row($selected['id']);if('ready'!==$selected['state'])self::fail('cancelled','The chosen upload is no longer available.',409);
    if($courseMode&&(self::data($ctx)['public_ack']??'')!==$selected['id'])self::fail('public_preview','Confirm this film is approved for the public course preview.',403);
    $cfg=self::config();$seconds=(int)(self::data($selected)['duration']??0);
    $posted=array('source'=>'embedded','source_embedded'=>'<iframe src="https://iframe.mediadelivery.net/embed/'.(int)$cfg['library_id'].'/'.$selected['video_id'].'?autoplay=false&amp;preload=false" loading="lazy" allow="accelerometer;gyroscope;encrypted-media;picture-in-picture" allowfullscreen></iframe>','runtime'=>array('hours'=>(int)floor($seconds/3600),'minutes'=>(int)floor($seconds%3600/60),'seconds'=>$seconds%60));
   }elseif($ctx&&'remove'===$ctx['selection']){$posted=array();if($courseMode)unset($_POST['video']);else $_POST['video']=array('source'=>'-1');}
   elseif($courseMode||!current_user_can('manage_options')){
    if((!$courseMode||isset($_POST['video']))&&self::identity($posted)!==self::identity($raw))self::fail('unapproved','Use the upload control for a new film.',403);$posted=$raw;
   }
   if(!($ctx&&'remove'===$ctx['selection'])){
    if(!empty($posted['source_embedded']))$posted['source_embedded']=preg_replace_callback('~https://(?:iframe|video)\.mediadelivery\.net/[^"\'\s<>]+~i',static function($m){return remove_query_arg(array('token','expires'),html_entity_decode($m[0],ENT_QUOTES,'UTF-8'));},$posted['source_embedded']);
    if($courseMode&&empty($posted['source']))unset($_POST['video']);else $_POST['video']=$posted?wp_slash($posted):array('source'=>'-1');
   }
   self::$tx['expected']=self::identity($posted);
  }catch(Throwable $e){self::rollback();$d=json_decode($e->getMessage(),true);wp_send_json(array('status_code'=>(int)($d[2]??503),'message'=>$d[1]??'The save could not be verified. Reopen the editor before retrying.'),(int)($d[2]??503));}
 }
 static function build_video_meta($guid,$seconds,$existing=array(),$preserve_poster=false){
  $cfg=self::config();$seconds=max(0,(int)$seconds);
  $meta=array('source'=>'embedded','source_embedded'=>'<iframe src="https://iframe.mediadelivery.net/embed/'.(int)$cfg['library_id'].'/'.$guid.'?autoplay=false&amp;preload=false" loading="lazy" allow="accelerometer;gyroscope;encrypted-media;picture-in-picture" allowfullscreen></iframe>','runtime'=>array('hours'=>(int)floor($seconds/3600),'minutes'=>(int)floor($seconds%3600/60),'seconds'=>$seconds%60));
  if($preserve_poster&&is_array($existing)){
   if(!empty($existing['poster']))$meta['poster']=(int)$existing['poster'];
   if(isset($existing['poster_url'])&&is_string($existing['poster_url'])&&''!==$existing['poster_url'])$meta['poster_url']=$existing['poster_url'];
  }
  return $meta;
 }
 static function with_association_scope(array $allowed_posts,callable $callback){
  $prev=self::$association_scope;self::$association_scope=$allowed_posts;
  try{return $callback();}finally{self::$association_scope=$prev;}
 }
 static function guard_meta($check,$id,$key,$value=null,$previous=null){
  if('_video'!==$key||!in_array(get_post_type($id),array('lesson','courses'),true)||!self::enabled())return $check;
  try{
   $type=get_post_type($id);$dest='courses'===$type?'course':'lesson';$course='courses'===$type?(int)$id:self::lesson_course((int)$id);if(!$course)self::fail('graph','The lesson has no valid owning course.',403);
   if(self::$tx){if(self::connection()!==self::$tx['connection'])self::fail('uncertain','The database connection changed. Check the '.$dest.' before retrying.',503);if($course!==self::$tx['course']||('course'===self::$tx['target']?'courses'!==$type||self::$tx['object']!==(int)$id:'lesson'!==$type||(self::$tx['lesson']&&(int)$id!==self::$tx['lesson'])))self::fail('target','The save targeted a different video destination.',409);self::$tx['object']=(int)$id;if('lesson'===self::$tx['target'])self::$tx['lesson']=(int)$id;self::$tx['touched'][]=(int)$id;}
   elseif(is_array(self::$association_scope)&&isset(self::$association_scope[(int)$id])&&(int)self::$association_scope[(int)$id]===$course&&current_user_can('edit_post',$id)){self::lock($course);}
   else{if(!((defined('WP_CLI')&&WP_CLI)||(current_user_can('manage_options')&&current_user_can('edit_post',$id))))self::fail('context','Use the native '.$dest.' editor to change its video.',403);self::lock($course);}
  }catch(Throwable $e){self::rollback();$d=json_decode($e->getMessage(),true);wp_die(esc_html($d[1]??'The video write was refused.'),'',array('response'=>(int)($d[2]??403)));}return $check;
 }
 static function preserve_author($data,$postarr,$raw,$update){if(self::$tx && $update && in_array($data['post_type']??'',array('lesson','courses'),true) && !empty($postarr['ID'])){$post=get_post((int)$postarr['ID']);if($post)$data['post_author']=$post->post_author;}return $data;}
 static function save_finish($id){
  if(!self::$tx)return;
  $dest='course'===(self::$tx['target']??'lesson')?'course':'lesson';
  try{global $wpdb;$tx=self::$tx;$id=(int)$id;
   if('lesson'===$tx['target']&&!$tx['lesson']&&self::lesson_course($id)===$tx['course']){self::$tx['lesson']=$id;self::$tx['object']=$id;self::$tx['touched'][]=$id;$tx=self::$tx;}if($tx['object']!==$id||('lesson'===$tx['target']?self::lesson_course($id)!==$tx['course']:$id!==$tx['course'])||self::identity(self::raw($id))!==$tx['expected'])self::fail('readback','The saved video could not be verified.',503);
   if('course'===$tx['target']){
    if(self::connection()!==$tx['connection'])self::fail('uncertain','The database connection changed. Check the course before retrying.',503);
    if(!empty($tx['new_cover'])&&(!cas_private_image_write_lock($tx['new_cover'])||!self::cover_url($tx['new_cover'])))self::fail('cover_visibility','The cover is no longer available as a public image. Choose another image.',409);
    $video=self::raw($id);$withCover=$video;
    if((int)($video['poster']??0)!==$tx['cover']){
     if($tx['cover'])$withCover['poster']=$tx['cover'];else unset($withCover['poster']);
    }
    if(null!==$tx['poster_url'])$withCover['poster_url']=$tx['poster_url'];else unset($withCover['poster_url']);
    if($withCover!==$video)update_post_meta($id,'_video',wp_slash($withCover));
    if(self::raw($id)!==$withCover)self::fail('cover_readback','The saved Highlights cover could not be verified.',503);
   }
   if(self::connection()!==$tx['connection'])self::fail('uncertain','The database connection changed. Check the saved '.$dest.' before retrying.',503);if($tx['context']){$saved=array('initial_lesson'=>$tx['initial_lesson'],'payload'=>$tx['payload'],'saved_identity'=>$tx['expected']);$prior=self::data(self::row($tx['context']));if('course'===$tx['target'])$saved['saved_cover']=$tx['cover'];if(array_key_exists('scope_ids',$prior))$saved['scope_ids']=$prior['scope_ids'];self::update($tx['context'],array('state'=>'saved','lesson_id'=>'lesson'===$tx['target']?$id:0,'data'=>wp_json_encode($saved)));}
   if('lesson'===$tx['target'])$wpdb->query($wpdb->prepare('UPDATE '.self::table()." SET lesson_id=%d WHERE context_id=%s AND kind='video' AND lesson_id=0 AND target='lesson'",$id,$tx['context']??''));
   if($tx['selected']){$job=self::row($tx['selected']);if(!$job||'ready'!==$job['state'])self::fail('cancelled','The chosen video changed before the save completed.',409);if('lesson'===$tx['target']&&!(int)$job['lesson_id'])self::update($job['id'],array('lesson_id'=>$id));}
   if(self::connection()!==$tx['connection'])self::fail('uncertain','The database connection changed. Check the saved '.$dest.' before retrying.',503);if(false===$wpdb->query('COMMIT'))self::fail('commit','The save could not be confirmed.',503);self::$tx=null;self::unlock();
  }catch(Throwable $e){self::rollback();$d=json_decode($e->getMessage(),true);wp_send_json(array('status_code'=>503,'message'=>$d[1]??'The '.$dest.' save failed and was rolled back.'),503);}
 }
 static function connection(){global $wpdb;try{return $wpdb->dbh instanceof mysqli?(int)mysqli_thread_id($wpdb->dbh):0;}catch(Throwable $e){return 0;}}
 static function rollback(){if(self::$tx){global $wpdb;$uncertain=self::connection()!==self::$tx['connection'];$wpdb->query('ROLLBACK');if($uncertain&&self::$tx['context'])$wpdb->update(self::table(),array('state'=>'uncertain'),array('id'=>self::$tx['context']));foreach(self::$tx['touched'] as $id)if($id){clean_post_cache($id);wp_cache_delete($id,'post_meta');}self::$tx=null;}self::unlock();}
 static function shutdown(){self::rollback();self::unlock();}
 static function import_references($approved,$target='lesson'){
  if(!current_user_can('manage_options'))self::fail('forbidden','Administrator import required.',403);
  global $wpdb;$cfg=self::config();$created=array();if(!in_array($target,array('lesson','course'),true))self::fail('target','Invalid catalogue destination.');
  foreach($approved as $item){$object=(int)($item['lesson']??$item['course']??0);$lesson='lesson'===$target?$object:0;$raw=self::raw($object);if(!hash_equals((string)($item['fingerprint']??''),hash('sha256',wp_json_encode($raw))))self::fail('preimage','The approved '.$target.' video changed before catalogue import.',409);$ref=self::reference($raw);$course='course'===$target&&'courses'===get_post_type($object)?$object:self::lesson_course($lesson);if(!$ref||!$course||(string)$ref['library']!==(string)($cfg['library_id']??''))self::fail('library','The approved reference is outside this configured library.',409);
   $old=$wpdb->get_var($wpdb->prepare('SELECT id FROM '.self::table()." WHERE video_id=%s AND course_id=%d AND kind='catalog' AND target=%s",$ref['video'],$course,$target));if($old){$created[]=$old;continue;}
   $runtime=$raw['runtime']??array();$duration=(int)($runtime['hours']??0)*3600+(int)($runtime['minutes']??0)*60+(int)($runtime['seconds']??0);
   $row=self::insert('catalog',$course,$lesson,array('target'=>$target,'state'=>'ready','video_id'=>$ref['video'],'data'=>wp_json_encode(array('duration'=>$duration,'title'=>get_the_title($object)))));$created[]=$row['id'];
  }return $created;
 }

}
