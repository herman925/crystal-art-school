<?php
/** Offline synthetic regression against the actual uploader handlers. Run: php tests/bunny-uploader/ready-return-portable.php */
define('ABSPATH', __DIR__.'/nonexistent-wordpress/');
error_reporting(E_ALL & ~E_WARNING); // The private config file is outside this fixture.
define('ARRAY_A', 'ARRAY_A');
define('DAY_IN_SECONDS', 86400);
define('DB_NAME', 'synthetic');
function wp_json_encode($v){return json_encode($v);}
function get_current_user_id(){global $user;return $user;}
function current_user_can($cap,...$args){return true;}
function get_post($id){return (object)['ID'=>$id,'post_type'=>'courses','post_status'=>'publish','post_author'=>1];}
function get_post_type($id){return 20===$id||30===$id||40===$id||50===$id||60===$id||70===$id||80===$id||90===$id||100===$id?'lesson':'courses';}
function is_serialized($v){return false;}
function absint($v){return abs((int)$v);}
function wp_send_json($data,$status=200){throw new Exception('wp_send_json '.json_encode($data));}
function clean_post_cache($id){}
function wp_cache_delete($id,$group=''){}
function sanitize_text_field($v){return $v;}
$provider=[];$failLookup=false;
function apply_filters($hook,$value,...$args){global $provider,$failLookup;if('cas_bunny_provider_response'!==$hook)return $value;[$method]=$args;if('POST'===$method)return ['response'=>['code'=>200],'body'=>json_encode($provider)];return $failLookup?['response'=>['code'=>503],'body'=>'{}']:['response'=>['code'=>200],'body'=>json_encode($provider)];}
function is_wp_error($v){return false;}
function wp_remote_retrieve_response_code($v){return $v['response']['code'];}
function wp_remote_retrieve_body($v){return $v['body'];}
function wp_get_environment_type(){return 'local';}
function cas_video_sign_url($v){return $v;}
class Request implements ArrayAccess {private $d;function __construct($d){$this->d=$d;}function offsetExists($k):bool{return isset($this->d[$k]);}function offsetGet($k):mixed{return $this->d[$k]??null;}function offsetSet($k,$v):void{$this->d[$k]=$v;}function offsetUnset($k):void{unset($this->d[$k]);}function get_param($k){return $this[$k];}}
class FakeDB {
 public $prefix='ca_',$rows=[],$locks=[],$hook=null,$unlockedWrites=[],$armed=false,$expectLock=true;
 function prepare($sql,...$a){return [$sql,$a];}
 function insert($t,$row){$this->rows[$row['id']]=array_merge(['revision'=>0,'selection'=>'keep','selected_id'=>'','video_id'=>'','context_id'=>''],$row);return 1;}
 function update($t,$values,$where){if(!isset($this->rows[$where['id']]))return false;if(isset($values['data'])&&'video'===($this->rows[$where['id']]['kind']??'')&&empty($this->locks))$this->unlockedWrites[]=$where['id'];$this->rows[$where['id']]=array_merge($this->rows[$where['id']],$values);return 1;}
 function get_var($q){[$sql,$a]=$q;if(str_contains($sql,'GET_LOCK')){if(!empty($this->locks[$a[0]]))return 0;$this->locks[$a[0]]=1;return 1;}
  if(str_contains($sql,'RELEASE_LOCK')){unset($this->locks[$a[0]]);return 1;}if(str_contains($sql,'SELECT c.ID'))return 10;if(str_contains($sql,'SELECT id FROM')){foreach($this->rows as $r)if(($r['request_key']??null)===$a[0])return $r['id'];return null;}if(str_contains($sql,'COUNT(*)')){[$user,$course,$lesson,$target,$now]=$a;return count(array_filter($this->rows,fn($r)=>'context'===$r['kind']&&$r['user_id']===$user&&$r['course_id']===$course&&$r['lesson_id']===$lesson&&$r['target']===$target&&$r['revision']>0&&$r['expires']>$now));}throw new Exception('Unexpected get_var '.$sql);}
 function get_col($q){[$sql,$a]=$q;if(!is_array($a))return [];
  if(str_contains($sql,'SELECT id FROM')&&!str_contains($sql,'postmeta')){[$user,$course,$lesson,$target]=$a;$bound=!str_contains($sql,'context_id=%s');$ctx=$bound?null:$a[4];
   return array_values(array_map(fn($r)=>$r['id'],array_filter($this->rows,fn($r)=>'video'===$r['kind']&&$r['user_id']===$user&&$r['course_id']===$course&&$r['lesson_id']===$lesson&&$r['target']===$target&&($bound||$r['context_id']===$ctx))));}
  return [];}
 function get_results($q,$mode){[$sql,$a]=$q;if($this->hook&&str_contains($sql,"kind='context'")){$f=$this->hook;$f(null);}
  if(str_contains($sql,"kind='video'")){[$user,$course,$lesson,$target,$now]=$a;$bound=!str_contains($sql,'context_id=%s');$ctx=$bound?null:$a[5];
   $rows=array_values(array_filter($this->rows,fn($r)=>'video'===$r['kind']&&$r['user_id']===$user&&$r['course_id']===$course&&$r['lesson_id']===$lesson&&$r['target']===$target&&$r['state']==='ready'&&$r['expires']>$now&&($bound||$r['context_id']===$ctx)));
   usort($rows,fn($x,$y)=>$y['created']<=>$x['created']);return array_slice($rows,0,5);}
  if(str_contains($sql,"kind='context'")){[$user,$course,$lesson,$target]=$a;
   $rows=array_values(array_filter($this->rows,fn($r)=>'context'===$r['kind']&&$r['user_id']===$user&&$r['course_id']===$course&&$r['lesson_id']===$lesson&&$r['target']===$target&&$r['revision']>0));
   usort($rows,fn($x,$y)=>$x['created']<=>$y['created']);return $rows;}
  throw new Exception('Unexpected get_results '.$sql);}
 function get_row($q,$mode){[$sql,$a]=$q;if(str_contains($sql,'WHERE id=%s')){$row=$this->rows[$a[0]]??null;if($this->hook&&$row){$f=$this->hook;$f($a[0]);}return $row;}[$user,$course,$lesson,$target,$now]=$a;$recover=str_contains($sql,"state<>'creating'")&&!str_contains($sql,"state IN ('uploading'");$rows=array_values(array_filter($this->rows,fn($r)=>'video'===$r['kind']&&$r['user_id']===$user&&$r['course_id']===$course&&$r['lesson_id']===$lesson&&$r['target']===$target&&$r['expires']>$now&&($recover?'creating'!==$r['state']:in_array($r['state'],['uploading','processing'],true))));usort($rows,fn($x,$y)=>$y['created']<=>$x['created']);return $rows[0]??null;}
 function query($q){if($q==='COMMIT'||$q==='ROLLBACK'||$q==='START TRANSACTION')return true;[$sql,$a]=$q;if(str_contains($sql,'SET lesson_id=%d WHERE context_id=%s')){[$lid,$ctxId]=$a;foreach($this->rows as $k=>$r)if($r['context_id']===$ctxId&&'video'===$r['kind']&&0===(int)$r['lesson_id'])  $this->rows[$k]['lesson_id']=$lid;return 1;}
  if(str_contains($sql,'SET state=%s,data=%s')&&isset($this->rows[$a[2]])&&empty($this->locks))$this->unlockedWrites[]=$a[2];
  if(str_contains($sql,'SET state=%s,data=%s')&&isset($this->rows[$a[2]])&&in_array($this->rows[$a[2]]['state'],['cancelled','unknown'],true))return 0;if(str_contains($sql,"state='cancelled'")){if(!in_array($this->rows[$a[0]]['state'],['creating','uploading','processing','failed','unknown'],true))return 0;$this->rows[$a[0]]['state']='cancelled';return 1;}if(str_contains($sql,"SET state='uploading'")){$this->rows[$a[0]]['state']='uploading';return 1;}if(str_contains($sql,'SET state=%s,data=%s')){$this->rows[$a[2]]['state']=$a[0];$this->rows[$a[2]]['data']=$a[1];return 1;}throw new Exception('Unexpected query '.$sql);}
}
$wpdb=new FakeDB();$user=1;
require __DIR__.'/../../wp-content/plugins/cas-bunny-uploader/includes.php';
$provider=['guid'=>'aaaaaaaa-aaaa-4aaa-8aaa-000000000001','videoLibraryId'=>'','status'=>0,'length'=>12,'availableResolutions'=>'720p','outputCodecs'=>'x264','encodeProgress'=>0];
$tick=0;
function api($route,$args=[]){try{return CAS_Bunny_Uploader::api($route,new Request($args));}finally{CAS_Bunny_Uploader::unlock();}}
function insist($v,$m){if(!$v)throw new Exception($m);}
function ctx($lesson){return api('contexts',['course'=>10,'lesson'=>$lesson]);}
function upload($c,$tag){global $tick;++$tick;$j=api('uploads',['context'=>$c['id'],'title'=>'Film '.$tag,'request'=>substr(hash('sha256','req'.$tag.$tick),0,32)]);$j['created']=time()-100+$tick;CAS_Bunny_Uploader::update($j['id'],['created'=>$j['created']]);return $j;}
function refresh($id,$providerStatus){global $provider,$user;$keep=$user;$user=1;$provider['status']=$providerStatus;try{return api('uploads/(?P<id>[a-f0-9]{32})',['id'=>$id]);}finally{$user=$keep;}}
function choose($c,$j){return api('contexts/(?P<id>[a-f0-9]{32})/selection',['id'=>$c['id'],'selection'=>'use','video'=>$j['id']]);}
function later($c,$selection){return api('contexts/(?P<id>[a-f0-9]{32})/selection',['id'=>$c['id'],'selection'=>$selection]);}
function jobCount(){global $wpdb;return count(array_filter($wpdb->rows,fn($r)=>'video'===$r['kind']));}
$checks=0;function ok($v,$m){global $checks;insist($v,$m);++$checks;}

// 1. Leave during confirmed processing; reopening returns the same job.
$c=ctx(20);$a=upload($c,'a');ok('processing'===refresh($a['id'],2)['state'],'1 processing recorded');
ok(ctx(20)['pending']['id']===$a['id'],'1 leave-and-reopen finds same processing job');
ok(null===ctx(20)['recoverable'],'1 processing is never shown as ready');

// 2. Still processing after a long wait: refresh only, no second upload.
$jobs=jobCount();ok('processing'===refresh($a['id'],7)['state'],'2 still processing after delay');
ok(jobCount()===$jobs,'2 long wait creates no new job');

// 3. Ready, then the selection lookup fails; the job must remain recoverable and retryable.
ok('ready'===refresh($a['id'],4)['state'],'3 ready recorded');
$failLookup=true;
try{choose(ctx(20),$a);throw new Exception('3 expected temporary failure');}catch(RuntimeException $e){ok(503===(json_decode($e->getMessage(),true)[2]??0),'3 provider failure is reported');}
$failLookup=false;
$r=ctx(20);ok(null===($r['candidate']??null),'3 failure auto-selected nothing');
ok(($r['recoverable']['id']??null)===$a['id'],'3 ready job recoverable after failed selection');
ok(($retried=choose($r,$a))['selected']===$a['id'],'3 retry attaches the same job');
ok(null===ctx(20)['recoverable'],'3 attached job no longer offered');
ok(jobCount()===$jobs,'3 retry created no job');

// 4. A deliberate "keep saved video" is retained and not offered again.
$c4=ctx(30);$b=upload($c4,'b');refresh($b['id'],4);
$keepCtx4=ctx(30);ok('keep'===later($keepCtx4,'keep')['selection'],'4 keep recorded');
ok(null===ctx(30)['recoverable'],'4 keep suppresses the ready offer');
ok(''===ctx(30)['selected'],'4 keep attached nothing automatically');

// 5. A deliberate removal is retained.
$c5=ctx(40);$d=upload($c5,'d');refresh($d['id'],4);
$remCtx=ctx(40);ok('remove'===later($remCtx,'remove')['selection'],'5 remove recorded');
ok(null===ctx(40)['recoverable'],'5 remove suppresses the ready offer');

// 6. A newer job supersedes the older unsaved one.
$c6=ctx(50);$old=upload($c6,'e');refresh($old['id'],4);
$newer=upload($c6,'f');
ok(null===ctx(50)['recoverable'],'6 active newer transfer suppresses the older offer');
ok(ctx(50)['pending']['id']===$newer['id'],'6 newer job is the one being transferred');
refresh($newer['id'],4);
ok(ctx(50)['recoverable']['id']===$newer['id'],'6 newest ready job offered');

// 7. Cancelled jobs never become recoverable.
$c7=ctx(60);$x=upload($c7,'7');api('uploads/(?P<id>[a-f0-9]{32})/cancel',['id'=>$x['id']]);
ok(null===ctx(60)['recoverable'],'7 cancelled job not offered');

// 8. Wrong account and wrong lesson cannot recover this job.
$c8=ctx(70);$own=upload($c8,'8');refresh($own['id'],4);
$user=2;ok(($other=ctx(70))['recoverable']===null||$other['recoverable']['id']!==$own['id'],'8 other account cannot recover');
$user=1;ok(($foreign=ctx(80))['recoverable']===null||$foreign['recoverable']['id']!==$own['id'],'8 other lesson cannot recover');

// 9. Expired jobs are not offered.
$c9=ctx(90);$old2=upload($c9,'9');refresh($old2['id'],4);CAS_Bunny_Uploader::update($old2['id'],['expires'=>time()-1]);
ok(($exp=CAS_Bunny_Uploader::recoverable(CAS_Bunny_Uploader::row(ctx(90)['id'])))===null||$exp['id']!==$old2['id'],'9 expired job not offered');


// 10. B1: an earlier deliberate Remove must not hide a later replacement after a transient selection failure.
$c10=ctx(100);$first=upload($c10,'a1');refresh($first['id'],4);
later(ctx(100),'remove');
$replacement=upload($c10,'a2');$replacement['created']=time()+5;CAS_Bunny_Uploader::update($replacement['id'],['created'=>$replacement['created']]);refresh($replacement['id'],4);
$failLookup=true;
try{choose(ctx(100),$replacement);throw new Exception('10 expected transient failure');}catch(RuntimeException $e){ok(503===(json_decode($e->getMessage(),true)[2]??0),'10 transient selection failure');}
$failLookup=false;
ok(($r10=ctx(100))['recoverable']['id']===$replacement['id'],'10 replacement still offered after earlier Remove');
ok((choose($r10,$replacement))['selected']===$replacement['id'],'10 replacement attaches on retry');

// 11. B2: suppression follows the job, not the deciding context's lifetime.
// A deliberate use decision, then that deciding context expires while the job stays live.
$c11b=ctx(110);$b2=upload($c11b,'b2');refresh($b2['id'],4);
$useCtx=ctx(110);choose($useCtx,$b2);
foreach($wpdb->rows as $id=>$row)if('context'===$row['kind']&&(int)$row['lesson_id']===110&&$row['selected_id']===$b2['id'])$wpdb->rows[$id]['expires']=time()-1;$wpdb->rows[$useCtx['id']]['expires']=time()-1;
$r11=ctx(110)['recoverable'];ok($r11===null||$r11['id']!==$b2['id'],'11 expired deciding context still suppresses the attached job');

// 12. B4: a cancelled newest job must not mask an older ready job that is still eligible.
$c12=ctx(120);$older=upload($c12,'c1');refresh($older['id'],4);
$newest=upload($c12,'c2');refresh($newest['id'],0,false);
api('uploads/(?P<id>[a-f0-9]{32})/cancel',['id'=>$newest['id']]);
ok(($r12=ctx(120))['recoverable']['id']===$older['id'],'12 cancelled newer job does not mask older ready job');

// 13. A failed newest job must not mask an older ready job either.
$c13=ctx(130);$prev=upload($c13,'d1');refresh($prev['id'],4);
$bad=upload($c13,'d2');refresh($bad['id'],5);
ok(($r13=ctx(130))['recoverable']['id']===$prev['id'],'13 failed newer job does not mask older ready job');

// 14. Ordinary authorized save clears the offer without a new transfer.
$c14=ctx(140);$saved=upload($c14,'e1');refresh($saved['id'],4);$jobs=jobCount();
ok(''===ctx(140)['selected'],'14 nothing auto-selected on reopen');
ok((choose(ctx(140),$saved))['selected']===$saved['id'],'14 explicit selection');
ok(null===ctx(140)['recoverable'],'14 saved choice clears the offer');
ok(jobCount()===$jobs,'14 recovery created no job');


// 15. F1: a keep and a legitimate replacement in the SAME second must still recover the replacement.
$c15=ctx(150);$prior=upload($c15,'f1');refresh($prior['id'],4);
$keepCtx=ctx(150);later($keepCtx,'keep');
ok(null===ctx(150)['recoverable'],'15 a keep suppresses the transfer it decided about');
$sameRaw=api('uploads',['context'=>api('contexts',['course'=>10,'lesson'=>150])['id'],'title'=>'Film f2','request'=>bin2hex(random_bytes(16))]);
$same=['id'=>bin2hex(random_bytes(16))]+$sameRaw;
$wpdb->rows[$same['id']]=array_merge($wpdb->rows[$sameRaw['id']],['id'=>$same['id'],'request_key'=>null,'video_id'=>'eeeeeeee-eeee-4eee-8eee-0000000000aa']);
$provider['guid']='eeeeeeee-eeee-4eee-8eee-0000000000aa';
$stamp=time();CAS_Bunny_Uploader::update($prior['id'],['created'=>$stamp]);CAS_Bunny_Uploader::update($same['id'],['created'=>$stamp]);$wpdb->rows[$keepCtx['id']]['created']=$stamp;$wpdb->rows[$keepCtx['id']]['expires']=time()-1;
refresh($same['id'],4);
$r15=ctx(150);ok(($r15['recoverable']['id']??null)===$same['id'],'15 same-second replacement recovered after a keep');
// The earlier discarded upload must not come back when the replacement is decided.
choose($r15,$same);
$after=ctx(150)['recoverable'];
ok($after===null||$after['id']!==$prior['id'],'15 earlier discarded upload not revived');

// 16. Handoff receipt is durable and separate from processing/ready.
$c16=ctx(160);$h=upload($c16,'g1');$provider['status']=2;refresh($h['id'],2);
ok(0===ctx(160)['pending']['received'],'16 no receipt before Bunny answers the transfer');
$rec=api('uploads/(?P<id>[a-f0-9]{32})/received',['id'=>$h['id']]);
ok($rec['received']>0,'16 receipt recorded once the whole file is answered');
ok('processing'===$rec['state'],'16 receipt is independent of processing state');
$again=api('uploads/(?P<id>[a-f0-9]{32})/received',['id'=>$h['id']]);
ok($again['received']===$rec['received'],'16 receipt timestamp is idempotent');
ok(ctx(160)['pending']['received']===$rec['received'],'16 receipt survives reopening the lesson');
$provider['status']=4;refresh($h['id'],4);
$r16=ctx(160);ok($r16['selected']==='','16 receipt never auto-attaches a selection');
ok(($r16['recoverable']['id']??null)===$h['id'],'16 ready job is offered for a deliberate choice');


// 17. G1: an overlapping status refresh holding a stale snapshot must not erase the receipt.
$c17=ctx(170);$g1=upload($c17,'h1');refresh($g1['id'],2);
$stale=CAS_Bunny_Uploader::row($g1['id']); // a status request already in flight
$rec17=api('uploads/(?P<id>[a-f0-9]{32})/received',['id'=>$g1['id']]);
ok($rec17['received']>0,'17 receipt recorded');
$provider['status']=3;CASH_REFRESH_STALE:
CAS_Bunny_Uploader::refresh($stale); // same job, pre-receipt snapshot
$after17=CAS_Bunny_Uploader::row($g1['id']);
ok((int)(json_decode($after17['data'],true)['received']??0)===$rec17['received'],'17 overlapping status check preserves the receipt');
ok('processing'===$after17['state'],'17 status refresh still applies its own update');
$recAgain=api('uploads/(?P<id>[a-f0-9]{32})/received',['id'=>$g1['id']]);
ok($recAgain['received']===$rec17['received'],'17 receipt stays idempotent after an overlapping refresh');

// 18. G1: a stale refresh must not undo a newer terminal state.
$c18=ctx(180);$g2=upload($c18,'h2');$stale18=CAS_Bunny_Uploader::row($g2['id']);refresh($g2['id'],2);
api('uploads/(?P<id>[a-f0-9]{32})/received',['id'=>$g2['id']]);
api('uploads/(?P<id>[a-f0-9]{32})/cancel',['id'=>$g2['id']]);
CAS_Bunny_Uploader::refresh($stale18);
ok('cancelled'===CAS_Bunny_Uploader::row($g2['id'])['state'],'18 stale refresh does not revive a terminal job');

// 19. G2: an ordinary save keeps the per-job decision history.
$c19=ctx(190);$prior19=upload($c19,'h3');refresh($prior19['id'],4);
$decideCtx=ctx(190);later($decideCtx,'keep');
$kept=json_decode(CAS_Bunny_Uploader::row($decideCtx['id'])['data'],true);
ok(in_array($prior19['id'],$kept['scope_ids']??[],true),'19 decision records the transfers it covers');
// Drive the real save_finish with a synthetic transaction, so the production line is exercised.
$ref=new ReflectionClass('CAS_Bunny_Uploader');$txProp=$ref->getProperty('tx');$txProp->setAccessible(true);
$txProp->setValue(null,array('target'=>'lesson','object'=>190,'course'=>10,'lesson'=>190,'context'=>$decideCtx['id'],'selected'=>null,'payload'=>'p','initial_lesson'=>190,'expected'=>CAS_Bunny_Uploader::identity(CAS_Bunny_Uploader::raw(190)),'connection'=>0,'touched'=>array(190)));
CAS_Bunny_Uploader::save_finish(190);$txProp->setValue(null,null);
$afterSave=json_decode(CAS_Bunny_Uploader::row($decideCtx['id'])['data'],true);
ok(in_array($prior19['id'],$afterSave['scope_ids']??[],true),'19 save preserves the decision history');
ok('saved'===CAS_Bunny_Uploader::row($decideCtx['id'])['state'],'19 ordinary save still marks the context saved');

// 20. G2: after that save, a same-second replacement is still recoverable, and the discarded one is not.
$c20=ctx(190);$sameRaw20=api('uploads',['context'=>$c20['id'],'title'=>'Film h4','request'=>bin2hex(random_bytes(16))]);
$same20=['id'=>bin2hex(random_bytes(16))]+$sameRaw20;
$wpdb->rows[$same20['id']]=array_merge($wpdb->rows[$sameRaw20['id']],['id'=>$same20['id'],'request_key'=>null,'video_id'=>'ffffffff-ffff-4fff-8fff-0000000000bb']);
$provider['guid']='ffffffff-ffff-4fff-8fff-0000000000bb';
$stamp20=time();CAS_Bunny_Uploader::update($prior19['id'],['created'=>$stamp20]);CAS_Bunny_Uploader::update($same20['id'],['created'=>$stamp20]);$wpdb->rows[$decideCtx['id']]['created']=$stamp20;
refresh($same20['id'],4);
$r20=ctx(190);
ok(($r20['recoverable']['id']??null)===$same20['id'],'20 same-second replacement recovered after an ordinary save');
ok(''===$r20['selected'],'20 recovery after save attaches nothing automatically');
ok($r20['recoverable']['id']!==$prior19['id'],'20 earlier discarded transfer not revived');


// 21-24. Ordinary receipt/status interleaving forced at the read/write boundary.
// A competing session runs between the writer's read and its UPDATE. It must apply exactly
// once, in that window, and only if the writer is not holding the shared job lock.
function jobLock($id){global $wpdb;return 'cas-video-job-'.sha1(DB_NAME.':'.$wpdb->prefix.':'.$id);}
function interleave($jobId,$mutate){
 global $wpdb;$state=(object)['fired'=>0,'blocked'=>false,'pending'=>null];
 // Deferred: applied by the caller AFTER the writer finishes, simulating a session that
 // waited for the lock. That is what a correctly serialised writer produces.
 $wpdb->hook=function($id)use($wpdb,$jobId,&$state,$mutate){
  if((string)$id!==(string)$jobId||$state->fired||$state->skip>0){if($state->skip>0)$state->skip--;return;}
  $state->fired++;
  $name=jobLock($jobId);$got=(int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$name));
  if(1!==$got){$state->blocked=true;$state->pending=$mutate;return;} // writer holds it
  // Writer holds nothing: the competing write lands inside the window and may be clobbered.
  $d=json_decode($wpdb->rows[$jobId]['data'],true);$d=$mutate($d);$wpdb->rows[$jobId]['data']=json_encode($d);
  $state->applied=$d;$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$name));
 };
 return $state;
}

// 21. A receipt write competing with a status refresh.
$c21=ctx(210);$g21=upload($c21,'i1');refresh($g21['id'],2);
$wpdb->rows[$g21['id']]['data']=json_encode(array('title'=>'x'));
$provider['status']=3;$start21=CAS_Bunny_Uploader::row($g21['id']);
$st21=interleave($g21['id'],function($d){$d['received']=time();return $d;});
CAS_Bunny_Uploader::refresh($start21);$wpdb->hook=null;
if($st21->blocked&&$st21->pending){$f=$st21->pending;$d=json_decode(CAS_Bunny_Uploader::row($g21['id'])['data'],true);$d=$f($d);CAS_Bunny_Uploader::update($g21['id'],['data'=>wp_json_encode($d)]);}
$d21=json_decode(CAS_Bunny_Uploader::row($g21['id'])['data'],true);
ok($st21->fired>0,'21 the competing session reached the read/write boundary');
ok($st21->blocked,'21 the refresh holds the job lock across its read and write');
ok(!empty($d21['received']),'21 the receipt survives an overlapping status refresh');
ok(isset($d21['progress'])&&'processing'===CAS_Bunny_Uploader::row($g21['id'])['state'],'21 progress and state still recorded');
ok(empty($wpdb->locks),'21 the lock is released after the refresh');

// 22. A status refresh competing with a receipt write.
$c22=ctx(220);$g22=upload($c22,'i2');refresh($g22['id'],2);
$wpdb->rows[$g22['id']]['data']=json_encode(array('title'=>'x','progress'=>10,'duration'=>12));
$st22=interleave($g22['id'],function($d){$d['progress']=55;$d['duration']=30;return $d;});$st22->skip=1;
$rec22=api('uploads/(?P<id>[a-f0-9]{32})/received',['id'=>$g22['id']]);$wpdb->hook=null;
if($st22->blocked&&$st22->pending){$f=$st22->pending;$d=json_decode(CAS_Bunny_Uploader::row($g22['id'])['data'],true);$d=$f($d);CAS_Bunny_Uploader::update($g22['id'],['data'=>wp_json_encode($d)]);}
$d22=json_decode(CAS_Bunny_Uploader::row($g22['id'])['data'],true);
ok($st22->fired>0,'22 the competing session reached the read/write boundary');
ok($st22->blocked,'22 the receipt holds the job lock across its read and write');
ok($rec22['received']>0&&!empty($d22['received']),'22 the receipt is recorded');
ok(55===(int)($d22['progress']??0)&&30===(int)($d22['duration']??0),'22 progress and runtime survive the receipt');
ok(empty($wpdb->locks),'22 the lock is released after the receipt');

// 24. Contention is a retryable refusal, and a retry after release succeeds.
$c24=ctx(240);$g24=upload($c24,'i4');refresh($g24['id'],2);
$held=$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',jobLock($g24['id'])));
ok(1===(int)$held,'24 test session acquires the job lock');
$busy=null;
try{api('uploads/(?P<id>[a-f0-9]{32})/received',['id'=>$g24['id']]);}catch(RuntimeException $e){$busy=json_decode($e->getMessage(),true);}
ok(is_array($busy)&&'busy'===$busy[0]&&409===(int)$busy[2],'24 contention returns a retryable busy refusal');
ok(0===(int)(json_decode(CAS_Bunny_Uploader::row($g24['id'])['data'],true)['received']??0),'24 the refused write changed nothing');
$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',jobLock($g24['id'])));
$retry=api('uploads/(?P<id>[a-f0-9]{32})/received',['id'=>$g24['id']]);
ok($retry['received']>0,'24 the retry after release succeeds');
ok(empty($wpdb->locks),'24 no lock left behind by the refusal');

// 23. A terminal job is never revived by either ordering.
$c23=ctx(230);$g23=upload($c23,'i3');refresh($g23['id'],2);
api('uploads/(?P<id>[a-f0-9]{32})/cancel',['id'=>$g23['id']]);
try{api('uploads/(?P<id>[a-f0-9]{32})/received',['id'=>$g23['id']]);ok(false,'23 receipt must be refused on a terminal job');}catch(RuntimeException $e){ok(true,'23 receipt refused on a terminal job');}
$provider['status']=3;$start23=CAS_Bunny_Uploader::row($g23['id']);CAS_Bunny_Uploader::refresh($start23);
ok('cancelled'===CAS_Bunny_Uploader::row($g23['id'])['state'],'23 terminal state not revived by a status refresh');

echo json_encode(['passed'=>true,'checks'=>$checks])."\n";
