<?php
declare(strict_types=1);
require '/var/www/FreshRSS/constants.php';
require LIB_PATH.'/lib_rss.php';
require FRESHRSS_PATH.'/extensions/xExtension-Squidly/vendor/autoload.php';
use Squidly\App;
use Squidly\Auth\{KeyMaterial,Scopes};
use Squidly\Reader\Reader;
use Squidly\Events\{BatchSchedule,Outbox,Service,Delivery};
use Nyholm\Psr7\ServerRequest;

function check(bool $v,string $name):void{if(!$v)throw new RuntimeException($name);echo "PASS $name\n";}
function fails(callable $f,string $name):void{try{$f();}catch(Throwable){check(true,$name);return;}throw new RuntimeException("Expected failure: $name");}
Minz_Session::init('FreshRSS',volatile:true);
FreshRSS_Context::initSystem();
Minz_Translate::init();

function seed(string $user,string $id,string $title):array{
    FreshRSS_Context::initUser($user);
    $cats=FreshRSS_Factory::createCategoryDao($user);$cat=$cats->getDefault();
    if($cat===null)throw new RuntimeException('Test default category missing');
    $feed=new FreshRSS_Feed('https://example.test/'.$user.'.rss',false);
    $feed->_categoryId($cat->id());$feed->_name($user.' feed');
    $feedId=FreshRSS_Factory::createFeedDao($user)->addFeedObject($feed);
    if(!$feedId)throw new RuntimeException('Unable to seed feed');
    $entry=new FreshRSS_Entry($feedId,'guid-'.$id,$title,'Test author','<p>Test body</p><script>not content</script>','https://example.test/articles/'.$id,time());
    $entry->_id($id);
    $e=FreshRSS_Factory::createEntryDao($user);
    if(!$e->addEntry($entry->toArray(),false))throw new RuntimeException('Unable to seed article');
    $tag=new FreshRSS_Tag('Reading');$tagId=FreshRSS_Factory::createTagDao($user)->addTagObject($tag);
    return [$feedId,$tagId];
}

$aId='1730000000000000';$bId='1730000000000001';
[$feedA,$labelA]=seed('alice',$aId,'Alice private article');[$feedB]=seed('bob',$bId,'Bob private article');
$settings=App::settings();KeyMaterial::initialize($settings->dataDir);
$store=App::store();$store->register('integration-client','Test only','https://client.example.test/callback');
$aGrant=$store->createGrant('alice','integration-client',$settings->resource,Scopes::ALL,time());
$bGrant=$store->createGrant('bob','integration-client',$settings->resource,[Scopes::READ],time());
$aToken=bin2hex(random_bytes(40));$bToken=bin2hex(random_bytes(40));
$store->putToken('access',$aToken,$aGrant,Scopes::ALL,time()+600);
$store->putToken('access',$bToken,$bGrant,[Scopes::READ],time()+600);
$a=$store->authorize($aToken,$settings->resource,time());$b=$store->authorize($bToken,$settings->resource,time());
$reader=new Reader($a);
check(count($reader->listFeeds()['feeds'])===1,'Alice owns one feed');
check($reader->search(unread:true)['articles'][0]['id']===$aId,'Alice unread scoped');
check($reader->getArticle($aId)['text']==='Test body','saved HTML strips scripts/tags');
fails(fn()=>$reader->getArticle($bId),'Alice cannot fetch Bob article');
check($reader->setStar($aId,true)['starred']===true,'star update');
check($reader->setRead($aId,true)['read']===true,'read update');
check($reader->setLabel($aId,$labelA,true)['attached']===true,'label update');
check(count($reader->getArticle($aId)['labels'])===1,'article shows attached label');
$readerB=new Reader($b);
check($readerB->search()['articles'][0]['id']===$bId,'Bob reader scoped');
fails(fn()=>$readerB->setRead($bId,true),'read-only token cannot change reading state');
fails(fn()=>$readerB->getArticle($aId),'Bob cannot fetch Alice article');

function rpc(string $token,string $method,array $params, string $version='2025-06-18'):array{
    $s=App::settings();
    $headers=['Host'=>$s->host,'Authorization'=>'Bearer '.$token,'Content-Type'=>'application/json','Accept'=>'application/json, text/event-stream','MCP-Protocol-Version'=>$version];
    if($version==='2026-07-28'){
        $params['_meta']=['io.modelcontextprotocol/protocolVersion'=>$version,'io.modelcontextprotocol/clientCapabilities'=>(object)[]];
        $headers['Mcp-Method']=$method;if(isset($params['name']))$headers['Mcp-Name']=$params['name'];
    }
    $req=new ServerRequest('POST',$s->resource,$headers,json_encode(['jsonrpc'=>'2.0','id'=>1,'method'=>$method,'params'=>(object)$params],JSON_THROW_ON_ERROR));
    $r=App::api($req);
    if($r->getStatusCode()!==200)throw new RuntimeException('SDK HTTP '.$r->getStatusCode().': '.substr((string)$r->getBody(),0,1000));
    $body=(string)$r->getBody();
    // Handshake transport may return an SSE event.
    if(str_starts_with($r->getHeaderLine('Content-Type'),'text/event-stream')){
        foreach(explode("\n",$body) as $l)if(str_starts_with($l,'data: ')){$body=substr($l,6);break;}
    }
    $data=json_decode($body,true,flags:JSON_THROW_ON_ERROR);
    if(isset($data['error']))throw new RuntimeException(json_encode($data['error']));
    return $data['result'];
}
$init=rpc($aToken,'initialize',['protocolVersion'=>'2025-06-18','capabilities'=>(object)[],'clientInfo'=>['name'=>'test','version'=>'1']]);
check(isset($init['capabilities']['tools']),'legacy initialize');
check(isset($init['capabilities']['events']),'legacy event capability');
$tools=rpc($aToken,'tools/list',[])['tools'];
check(in_array('set_read',array_column($tools,'name'),true),'legacy scoped tools listed');
$queueTool=array_values(array_filter($tools,fn($t)=>$t['name']==='open_reading_queue'))[0];
check(($queueTool['_meta']['ui']['resourceUri']??null)==='ui://squidly/reader.html','reading queue UI metadata');
$queue=rpc($bToken,'tools/call',['name'=>'open_reading_queue','arguments'=>['unread'=>false]]);
check(($queue['structuredContent']['can_organize']??true)===false,'read-only widget receives no mutation permission');
$view=rpc($aToken,'resources/read',['uri'=>'ui://squidly/reader.html']);
check(($view['contents'][0]['mimeType']??null)==='text/html;profile=mcp-app'&&str_contains($view['contents'][0]['text'],'Squidly reading queue'),'UI resource delivered');
$t=rpc($bToken,'tools/list',[])['tools'];
check(!in_array('set_read',array_column($t,'name'),true),'read-only client sees no mutation tools');
$call=rpc($bToken,'tools/call',['name'=>'get_article','arguments'=>['id'=>$bId]]);
check(($call['structuredContent']['id']??null)===$bId&&!($call['isError']??false),'legacy SDK tool retrieves scoped entry');
$modern=rpc($aToken,'server/discover',[],'2026-07-28');
check(isset($modern['capabilities']['tools']),'modern discovery');
check(isset($modern['capabilities']['events']),'modern event capability');
$mcall=rpc($aToken,'tools/call',['name'=>'get_article','arguments'=>['id'=>$aId]],'2026-07-28');
check(($mcall['structuredContent']['id']??null)===$aId,'modern SDK tool retrieves owned entry');
$r=App::api(new ServerRequest('POST',$settings->resource,['Host'=>$settings->host,'Content-Type'=>'application/json'],'{}'));
check($r->getStatusCode()===401&&str_contains($r->getHeaderLine('WWW-Authenticate'),'resource_metadata'),'anonymous MCP challenges with resource discovery');
$catalogue=rpc($aToken,'events/list',[],'2026-07-28');
check(($catalogue['events'][0]['name']??null)==='article.created','event catalogue');
$reader=new Reader($a);
$category=$reader->createCategory('Research');
check($category['created']===true,'category creation');
check($reader->createCategory('Research')['created']===false,'category creation idempotent');
check($reader->renameCategory($category['id'],'New research')['name']==='New research','category rename');
check($reader->moveFeed($feedA,$category['id'])['category_id']===$category['id'],'move owned feed');
check($reader->renameFeed($feedA,'Renamed feed')['name']==='Renamed feed','rename owned feed');
fails(fn()=>$reader->removeCategory($category['id']),'nonempty category cannot be removed');
$label=$reader->createLabel('Later');
check($label['created']===true,'label created');
check($reader->renameLabel($label['id'],'Read later')['name']==='Read later','label renamed');
check($reader->removeLabel($label['id'])['exists']===false,'label removed');
fails(fn()=>$readerB->createCategory('Forbidden'),'read-only principal cannot create category');
$transport=new class implements Delivery {
    public array $messages=[];
    public function post(string $url,array $headers,string $body):array {
        $parsed=json_decode($body,true,flags:JSON_THROW_ON_ERROR);
        $this->messages[]=[$headers,$parsed];
        return ['status'=>200,'body'=>json_encode(isset($parsed['challenge'])?['challenge'=>$parsed['challenge']]:[])];
    }
};
$outbox=new Outbox($settings->dataDir,$store);
$service=new Service($outbox,$transport);
$subscription=['name'=>'article.created','arguments'=>['feed_id'=>$feedA],'delivery'=>['mode'=>'webhook','url'=>'https://receiver.example.test/events','secret'=>'whsec_'.base64_encode(random_bytes(32))]];
$sub=$service->subscription($a,$subscription,false);
check(str_starts_with($sub['id'],'sub_'),'verified event subscription');
check($service->subscription($a,$subscription,false)['id']===$sub['id']&&count($transport->messages)===1,'idempotent refresh caches verification');

$now=(int)(microtime(true)*1000000);
$outbox->stage('alice',$aId,$feedA,'guid-'.$aId,$now);
check(count($outbox->candidates('alice'))===1,'event candidate staged');
check($outbox->process('alice',$transport)['sent']===0,'no delivery before commit check');
$candidate=$outbox->candidates('alice')[0];
check($outbox->enqueue($candidate,$category['id'],'Alice private article',time())===1,'event committed to outbox');
check($outbox->enqueue($candidate,$category['id'],'Alice private article',time())===0,'duplicate event deduplicated');
$outbox=new Outbox($settings->dataDir,$store);
check($outbox->process('bob',$transport)['sent']===0,'Bob cannot deliver Alice events');
check($outbox->process('alice',$transport)['sent']===1,'durable event delivered');
check($transport->messages[1][1]['data']['article_id']===$aId,'event carries expected minimal metadata');
check($outbox->process('alice',$transport)['sent']===0,'event is not replayed after success');
$history=$outbox->history('alice');
check($history['summary']===[['state'=>'acknowledged','count'=>1]],'history distinguishes HTTP acknowledgment');
check($history['recent'][0]['attempts']===1&&$history['recent'][0]['attempted_at']!==null,'history records attempt count and time');
check($outbox->history('bob')===['summary'=>[],'recent'=>[]],'another account cannot see delivery history');
check(!str_contains(json_encode($history), 'receiver.example.test')&&!str_contains(json_encode($history), 'Alice private article'),'history omits private destination and article data');

// Exercise real extension registration and actual FreshRSS hook ordering against
// a newly committed synthetic article; the isolated network cannot reach callbacks.
FreshRSS_Context::initUser('alice');
Minz_ExtensionManager::init();
$newId='1730000000000009';
$newEntry=new FreshRSS_Entry($feedA,'guid-'.$newId,'New hook article','Synthetic author','<p>New article</p>','https://example.test/articles/'.$newId,time());
$newEntry->_id($newId);$newEntry->_isUpdated(false);
$entryDao=FreshRSS_Factory::createEntryDao('alice');
$staged=Minz_ExtensionManager::callHook(Minz_HookType::EntryBeforeInsert,$newEntry);
check($staged instanceof FreshRSS_Entry&&count($outbox->candidates('alice'))===1,'native registered before-insert hook stages new entry');
check($entryDao->addEntry($staged->toArray(),false)===true,'native DAO commits synthetic entry');
Minz_ExtensionManager::callHook(Minz_HookType::FeedsAfterActualize,[],1);
check(count($outbox->candidates('alice'))===0,'native after-refresh hook verifies commit and queues entry');
$pending=$outbox->claim('alice',time()+120);
check($pending!==null&&json_decode($pending['body'],true)['data']['article_id']===$newId,'undelivered native event remains durably queued for retry');
$service->subscription($a,$subscription,true);

// A full queue must still drain, and partial fan-out must survive the next refresh.
$saturated=$service->subscription($a,$subscription,false)['id'];
$otherSubscription=$subscription;
$otherSubscription['delivery']['url']='https://receiver.example.test/other';
$other=$service->subscription($a,$otherSubscription,false)['id'];
$db=new PDO('sqlite:'.$settings->dataDir.'/events.sqlite',options:[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$seed=$db->prepare(<<<'SQL'
WITH RECURSIVE rows(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM rows WHERE n<5000)
INSERT INTO deliveries(subscription_id,event_id,body,next_at)
SELECT ?, 'fixture_' || n, '{}', CASE WHEN n=1 THEN ? ELSE ? END FROM rows
SQL);
$now=time();
$seed->execute([$saturated,$now-1,$now+3600]);
$outbox->stage('alice',$newId,$feedA,'guid-'.$newId,(int)(microtime(true)*1000000));
check($service->flushCommitted('alice')['sent']===2,'saturated queue drains due work while other subscription receives the article');
check(count($outbox->candidates('alice'))===1,'candidate retained while one subscription is full');
check($service->flushCommitted('alice')['sent']===1,'next refresh delivers only the deferred subscription copy');
check($outbox->candidates('alice')===[],'candidate cleared after fan-out completes');
check($service->flushCommitted('alice')['sent']===0,'later refresh does not replay either copy');
$articleEvents=array_column(array_filter(array_column($transport->messages,1),
    static fn(array $message):bool=>($message['data']['article_id']??null)===$newId),'eventId');
$expectedEvents=array_map(static fn(string $id):string=>'evt_'.hash('sha256',$id.'|'.$newId),[$other,$saturated]);
check($articleEvents===$expectedEvents,'each subscription receives its stable event ID exactly once in the fixture');
$service->subscription($a,$subscription,true);
$service->subscription($a,$otherSubscription,true);
$diagnosticSub=$service->subscription($a,$otherSubscription,false)['id'];
$deliveryStatus=new class implements Delivery {
    public int $status=503;
    public function post(string $url,array $headers,string $body):array {
        return ['status'=>$this->status,'body'=>''];
    }
};
$outbox->stage('alice',$newId,$feedA,'guid-'.$newId,(int)(microtime(true)*1000000));
$outbox->enqueue($outbox->candidates('alice')[0],$category['id'],'Private diagnostic article',time());
$outbox->process('alice',$deliveryStatus);
$states=array_column($outbox->history('alice')['summary'],'count','state');
check(($states['retry']??0)===1,'transient receiver failure is visible as a retry');
$db->prepare('UPDATE deliveries SET next_at=0 WHERE subscription_id=?')->execute([$diagnosticSub]);
$deliveryStatus->status=400;
$outbox->process('alice',$deliveryStatus);
$states=array_column($outbox->history('alice')['summary'],'count','state');
check(($states['exhausted']??0)===1&&($states['retry']??0)===0,'terminal failure remains distinct from acknowledgment');
$outbox->stage('alice',$aId,$feedA,'guid-'.$aId,(int)(microtime(true)*1000000));
$outbox->enqueue($outbox->candidates('alice')[0],$category['id'],'Private diagnostic article',time());
$service->subscription($a,$otherSubscription,true);
$states=array_column($outbox->history('alice')['summary'],'count','state');
check(($states['canceled']??0)===1&&($states['exhausted']??0)===1,'unsubscribe retains canceled and terminal history');
check($outbox->process('alice',$transport)['sent']===0,'retained history confers no delivery authority');
$db->exec("UPDATE delivery_history SET updated_at=0 WHERE state='canceled'");
$outbox->process('alice',$transport);
check((int)$db->query("SELECT count(*) FROM delivery_history WHERE state='canceled'")->fetchColumn()===0,'old delivery history is removed during processing');

// Fixture-only clock around durable writes. SQLite timestamps have millisecond precision.
$db->exec(<<<'SQL'
CREATE TABLE fixture_delivery_times(event_id TEXT PRIMARY KEY, queued_ms REAL, attempted_ms REAL, acknowledged_ms REAL);
CREATE TRIGGER fixture_queued AFTER INSERT ON delivery_history BEGIN
 INSERT INTO fixture_delivery_times(event_id,queued_ms)
 VALUES(NEW.event_id, CAST(strftime('%s','now') AS REAL)*1000 + CAST(substr(strftime('%f','now'),4,3) AS REAL));
END;
CREATE TRIGGER fixture_transition AFTER UPDATE OF state ON delivery_history BEGIN
 UPDATE fixture_delivery_times SET
 attempted_ms=CASE WHEN NEW.state='attempted' THEN CAST(strftime('%s','now') AS REAL)*1000 + CAST(substr(strftime('%f','now'),4,3) AS REAL) ELSE attempted_ms END,
 acknowledged_ms=CASE WHEN NEW.state='acknowledged' THEN CAST(strftime('%s','now') AS REAL)*1000 + CAST(substr(strftime('%f','now'),4,3) AS REAL) ELSE acknowledged_ms END
 WHERE event_id=NEW.event_id;
END;
SQL);
// Reconcile a burst against receiver observations, independently of outbox status.
$receiver=new class implements Delivery {
    public array $attempts=[];
    public array $acknowledged=[];
    public array $receivedAt=[];
    public function post(string $url,array $headers,string $body):array {
        $message=json_decode($body,true,flags:JSON_THROW_ON_ERROR);
        if(isset($message['challenge']))return ['status'=>200,'body'=>json_encode(['challenge'=>$message['challenge']])];
        $event=$message['eventId'];
        $this->attempts[$event]=($this->attempts[$event]??0)+1;
        if(count($this->attempts)===1&&$this->attempts[$event]===1)return ['status'=>503,'body'=>''];
        $this->acknowledged[]=$event;
        $this->receivedAt[$event]=microtime(true)*1000;
        return ['status'=>200,'body'=>''];
    }
};
$burstService=new Service($outbox,$receiver);
$burstFeed=$burstService->subscription($a,$subscription,false)['id'];
$categorySubscription=$otherSubscription;
$categorySubscription['arguments']=['category_id'=>$category['id']];
$burstCategory=$burstService->subscription($a,$categorySubscription,false)['id'];
$unmatchedSubscription=$otherSubscription;
$unmatchedSubscription['arguments']=['category_id'=>FreshRSS_Factory::createCategoryDao('alice')->getDefault()->id()];
$burstService->subscription($a,$unmatchedSubscription,false);

$expected=[];
$articleTimes=[];
for($i=0;$i<30;$i++){
    $id=(string)(1730000000000100+$i);
    $entry=new FreshRSS_Entry($feedA,'burst-'.$id,'Burst article '.$i,'Fixture author','<p>Fixture body</p>','https://example.test/burst/'.$id,time());
    $entry->_id($id);$entry->_isUpdated(false);
    $ingested=microtime(true)*1000;
    $staged=Minz_ExtensionManager::callHook(Minz_HookType::EntryBeforeInsert,$entry);
    check($staged instanceof FreshRSS_Entry&&$entryDao->addEntry($staged->toArray(),false)===true,'burst entry committed');
    $committed=microtime(true)*1000;
    foreach([$burstFeed,$burstCategory] as $idForSubscription){
        $event='evt_'.hash('sha256',$idForSubscription.'|'.$id);
        $expected[]=$event;
        $articleTimes[$event]=[$i<3?'sequential':'burst',$ingested,$committed];
    }
    if($i<3)$burstService->flushCommitted('alice');
}
$update=$entryDao->searchById('1730000000000100');
$update->_isUpdated(true);
$beforeUpdate=count($outbox->candidates('alice'));
Minz_ExtensionManager::callHook(Minz_HookType::EntryBeforeInsert,$update);
check(count($outbox->candidates('alice'))===$beforeUpdate,'existing article update does not stage another event');
$outbox->stage('alice','1730000000000999',$feedA,'uncommitted',(int)(microtime(true)*1000000));
check($burstService->flushCommitted('bob')['sent']===0,'another account cannot drain the burst');
for($i=0;$i<8;$i++){
    // Advance the retry schedule explicitly instead of sleeping in CI.
    $db->exec('UPDATE deliveries SET next_at=0 WHERE delivered=0 AND attempt>0');
    $burstService->flushCommitted('alice');
}
$acknowledged=$receiver->acknowledged;
sort($expected);sort($acknowledged);
check($acknowledged===$expected,'exactly 60 matching burst event IDs acknowledged across two filters');
check(array_sum($receiver->attempts)===61,'one transient failure produces one additional transport attempt');
$timings=[];
foreach($db->query('SELECT * FROM fixture_delivery_times') as $timing){
    $event=$timing['event_id'];
    if(!isset($articleTimes[$event])||$receiver->attempts[$event]!==1)continue;
    [$mode,$ingested,$committed]=$articleTimes[$event];
    $timings[$mode]['ingest_to_commit_ms'][]=$committed-$ingested;
    $timings[$mode]['commit_to_queue_ms'][]=$timing['queued_ms']-$committed;
    $timings[$mode]['queue_to_attempt_ms'][]=$timing['attempted_ms']-$timing['queued_ms'];
    $timings[$mode]['attempt_to_receiver_ms'][]=$receiver->receivedAt[$event]-$timing['attempted_ms'];
    $timings[$mode]['receiver_to_ack_ms'][]=$timing['acknowledged_ms']-$receiver->receivedAt[$event];
}
check(count($timings['sequential']['ingest_to_commit_ms']??[])===5,'timing captures all five non-retried sequential deliveries');
check(count($timings['burst']['ingest_to_commit_ms']??[])===54,'timing captures all 54 burst deliveries');
foreach($timings as $mode=>$stages){
    foreach($stages as $stage=>$values){
        sort($values);
        $count=count($values);
        check($values[0]>=-1,'timing stage order within fixture clock precision');
        $summary=['n'=>$count,'p50'=>max(0,round($values[(int)ceil($count*0.50)-1],1)),
            'p95'=>max(0,round($values[(int)ceil($count*0.95)-1],1)),'max'=>max(0,round($values[$count-1],1))];
        echo 'LATENCY '.json_encode(['mode'=>$mode,'stage'=>$stage]+$summary,flags:JSON_THROW_ON_ERROR)."\n";
    }
}
$db->exec('DROP TRIGGER fixture_queued; DROP TRIGGER fixture_transition; DROP TABLE fixture_delivery_times');

check(count($outbox->candidates('alice'))===1,'only the uncommitted candidate remains');
check($burstService->flushCommitted('alice')['sent']===0,'repeat flush emits no additional event');
foreach([$subscription,$categorySubscription,$unmatchedSubscription] as $registered){
    $burstService->subscription($a,$registered,true);
}

check(array_column($catalogue['events'],'name')===['article.created'],'batch catalogue is opt-in');
putenv('SQUIDLY_BATCH_EVENTS=1');
$batchCatalogue=rpc($aToken,'events/list',[],'2026-07-28');
check(array_column($batchCatalogue['events'],'name')===['article.created','article.batch']
    &&$batchCatalogue['events'][0]===$catalogue['events'][0],'batch discovery preserves immediate contract');
$batchReceiver=new class implements Delivery {
    public array $bodies=[];
    public function post(string $url,array $headers,string $body):array {
        $message=json_decode($body,true,flags:JSON_THROW_ON_ERROR);
        if(isset($message['challenge']))return ['status'=>200,'body'=>json_encode(['challenge'=>$message['challenge']])];
        $this->bodies[]=$body;
        return ['status'=>count($this->bodies)===1?503:204,'body'=>''];
    }
};
$batchService=new Service($outbox,$batchReceiver);
$batchRequest=$subscription;
$batchRequest['name']='article.batch';
$batchRequest['arguments']=['feed_ids'=>[$feedA],'category_ids'=>[$category['id']],
    'cadence'=>'daily','local_time'=>'08:00','timezone'=>'America/New_York'];
$batchSubscription=$batchService->subscription($a,$batchRequest,false)['id'];
check($batchSubscription!==$sub['id'],'immediate and daily subscriptions can share a callback and feed');
$windowEnd=time()-1;
$windowStart=$windowEnd-86400;
$db->prepare('UPDATE subscriptions SET created_us=? WHERE id=?')->execute([$windowStart*1000000,$batchSubscription]);
$db->prepare('UPDATE batch_subscriptions SET window_start=?,window_end=? WHERE subscription_id=?')->execute([$windowStart,$windowEnd,$batchSubscription]);
$batchIds=[];
for($i=0;$i<50;$i++){
    $id=(string)(1730000000010000+$i);
    $guid='digest-'.$id;
    $ingestedAt=$windowStart+60+$i*1700;
    $entry=new FreshRSS_Entry($feedA,$guid,'Digest article '.$i,'Fixture author','<p>Only requested explicitly</p>','https://example.test/digest/'.$id,$ingestedAt-60);
    $entry->_id($id);
    $outbox->stage('alice',$id,$feedA,$guid,$ingestedAt*1000000);
    check($entryDao->addEntry($entry->toArray(),false)===true,'digest fixture article committed');
    if($i<49)$batchService->flushCommitted('alice');
    $batchIds[]=$id;
}
check($outbox->materializeBatches('alice',$windowEnd-1)===0&&$batchReceiver->bodies===[],'50 arrivals cause no early native deliveries');
$db->prepare("WITH RECURSIVE ids(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM ids WHERE n<1000)
    INSERT INTO candidates SELECT 'alice', 'uncommitted-page-'||n, ?, 'uncommitted-page-'||n, ? FROM ids")
    ->execute([$feedA,($windowStart+60)*1000000]);
$batchService->processBatches();
// The subsequent HTTP/WebSub fixture reuses this FreshRSS installation.
$db->exec("DELETE FROM candidates WHERE username='alice' AND article LIKE 'uncommitted-page-%'");
check(count($batchReceiver->bodies)===1,'worker sends one native batch event to the receiver');
$digest=json_decode($batchReceiver->bodies[0],true,flags:JSON_THROW_ON_ERROR);
$batchId=$digest['eventId'];
$window=$db->prepare('SELECT window_start,window_end FROM batch_subscriptions WHERE subscription_id=?');
$window->execute([$batchSubscription]);
$savedWindow=$window->fetch(PDO::FETCH_ASSOC);
$window->closeCursor();
check((int)$savedWindow['window_start']===$windowStart,'503 does not advance the delivery checkpoint');
check($digest['name']==='article.batch'&&$digest['cursor']===null&&$digest['data']['batch_id']===$batchId
    &&$digest['data']['window_start']===gmdate(DATE_ATOM,$windowStart)&&$digest['data']['window_end']===gmdate(DATE_ATOM,$windowEnd)
    &&$digest['data']['article_count']===50&&count($digest['data']['articles'])===20,'native envelope and byte-bounded overflow preview');
$next=$digest['data']['next_cursor'];
$page=rpc($aToken,'tools/call',['name'=>'get_event_batch','arguments'=>['batch_id'=>$batchId,'cursor'=>$next]],'2026-07-28')['structuredContent'];
$digestRows=array_merge($digest['data']['articles'],$page['articles']);
check($page['next_cursor']===null&&array_column($digestRows,'article_id')===$batchIds,'continuation retrieves all 50 articles once across overlapping filters');
check($digestRows[0]['feed_id']===$feedA&&$digestRows[0]['category_id']===$category['id']
    &&strtotime($digestRows[0]['published_at'])===$windowStart&&strtotime($digestRows[0]['ingested_at'])===$windowStart+60
    &&strlen($batchReceiver->bodies[0])<8192,'IDs, timestamps and bounded metadata reach the event');
check($reader->getArticle($batchIds[0])['read']===false,'digest leaves reading state unchanged');
$otherGrant=$store->createGrant('bob','integration-client',$settings->resource,Scopes::ALL,time());
$otherToken=bin2hex(random_bytes(40));
$store->putToken('access',$otherToken,$otherGrant,Scopes::ALL,time()+600);
$other=$store->authorize($otherToken,$settings->resource,time());
fails(fn()=>$batchService->getBatch($other,$batchId,$next),'another account with event scope cannot read batch metadata');
fails(fn()=>$batchService->configureBatch($other,$batchSubscription,true,[]),'another account with event scope cannot pause the subscription');
$configure=fn(array $options)=>rpc($aToken,'tools/call',['name'=>'configure_event_batch','arguments'=>['subscription_id'=>$batchSubscription]+$options])['structuredContent'];
check($configure(['paused'=>true])['paused']===true,'pause through the existing event grant');
$db->prepare('UPDATE batches SET next_attempt_at=0 WHERE id=?')->execute([$batchId]);
$batchService=new Service(new Outbox($settings->dataDir,$store),$batchReceiver);
$batchService->processBatches();
check(count($batchReceiver->bodies)===1,'paused retry remains queued across restart');
$batchRenewal=$batchRequest;
$batchRenewal['arguments']=array_intersect_key($batchRequest['arguments'],['feed_ids'=>true,'category_ids'=>true]);
check($batchService->subscription($a,$batchRenewal,false)['id']===$batchSubscription&&$configure([])['paused']===true,
    'native renewal without a schedule keeps subscription identity, cadence and pause state');
$newSchedule=$configure(['paused'=>false,'cadence'=>'interval','interval_minutes'=>60]);
check($newSchedule['paused']===false&&$newSchedule['interval_minutes']===60,'resume and change cadence without reauthorization');
$batchService->processBatches();
check(count($batchReceiver->bodies)===2&&$batchReceiver->bodies[0]===$batchReceiver->bodies[1],'restarted worker retries byte-identical event and receives one acknowledgment');
$window->execute([$batchSubscription]);
$savedWindow=$window->fetch(PDO::FETCH_ASSOC);
$window->closeCursor();
check((int)$savedWindow['window_start']===$windowEnd&&(int)$savedWindow['window_end']===strtotime($newSchedule['next_window_end']),'acknowledgment advances checkpoint and preserves changed cadence');
check($outbox->materializeBatches('alice',(int)$savedWindow['window_end'])===0,'second empty delivery window creates no event');
$batchService->processBatches();
check(count($batchReceiver->bodies)===2,'no additional deliveries after acknowledgment');
$spring=BatchSchedule::parse(['local_time'=>'02:30','timezone'=>'America/New_York']);
$fall=BatchSchedule::parse(['local_time'=>'01:30','timezone'=>'America/New_York']);
check($spring->next(strtotime('2026-03-08T00:00:00Z'))===strtotime('2026-03-08T07:30:00Z'),'spring DST gap shifts wall time forward');
check($fall->next(strtotime('2026-11-01T00:00:00Z'))===strtotime('2026-11-01T05:30:00Z')
    &&$fall->next(strtotime('2026-11-01T05:30:00Z'))===strtotime('2026-11-02T06:30:00Z'),'fall DST fold delivers only at first occurrence');

$capacity=$configure(['paused'=>true]);
check($capacity['pending_count']===0&&$capacity['last_overflow_at']===null,'acknowledgment releases pending capacity');
// Set the accounting high-water mark directly to test the overflow branch without 10,000 inserts.
$db->prepare('UPDATE batch_subscriptions SET pending_count=? WHERE subscription_id=?')->execute([$capacity['pending_limit'],$batchSubscription]);
$immediate=$service->subscription($a,$subscription,false)['id'];
$overflowTime=time();
$outbox->enqueue(['username'=>'alice','article'=>'1730000000099999','feed'=>$feedA,'observed_us'=>(int)(microtime(true)*1000000)],
    $category['id'],'Over-capacity article',$overflowTime);
$afterOverflow=$configure([]);
check($afterOverflow['pending_count']===$capacity['pending_limit']&&strtotime($afterOverflow['last_overflow_at'])===$overflowTime,
    'paused batch bounds new membership and reports overflow');
check($outbox->process('alice',$transport,batchOnly:false)['sent']===1,'batch capacity does not block immediate delivery');
$service->subscription($a,$subscription,true);

$db->prepare('UPDATE batches SET acknowledged_at=? WHERE id=?')->execute([time()-172801,$batchId]);
$batchService->processBatches();
$retained=$db->prepare('SELECT count(*) FROM batch_articles WHERE batch_id=?');
$retained->execute([$batchId]);
check((int)$retained->fetchColumn()===0,'idle worker removes past-retention batch metadata');
$retained->closeCursor();
fails(fn()=>$batchService->getBatch($a,$batchId,$next),'expired continuation is unavailable');
$db->prepare('UPDATE subscriptions SET expires_at=? WHERE id=?')->execute([time()-1,$batchSubscription]);
fails(fn()=>$batchService->subscription($a,$batchRenewal,false),'an expired batch subscription requires a new schedule');
check($batchService->subscription($a,$batchRequest,false)['id']===$batchSubscription&&$configure([])['pending_count']===0
    &&$configure([])['paused']===false,'re-registration after expiry resets batch state before cleanup');

$raceEnd=time();
$db->prepare('UPDATE subscriptions SET created_us=? WHERE id=?')->execute([($raceEnd-2)*1000000,$batchSubscription]);
$db->prepare('UPDATE batch_subscriptions SET window_start=?,window_end=? WHERE subscription_id=?')->execute([$raceEnd-2,$raceEnd,$batchSubscription]);
$outbox->enqueue(['username'=>'alice','article'=>'1730000000099998','feed'=>$feedA,'observed_us'=>($raceEnd-1)*1000000],
    $category['id'],'Unsubscribe race article',$raceEnd);
check($outbox->materializeBatches('alice',$raceEnd)===1,'unsubscribe race starts with a queued batch');
// Rehearse the old predicates before the first attempt changes any delivery state.
$legacyFilter=$db->prepare('SELECT 1 FROM subscriptions WHERE id=? AND (feed IS NULL OR feed=?) AND (category IS NULL OR category=?)');
$legacyFilter->execute([$batchSubscription,$feedA,$category['id']]);
$legacyDelivery=$db->prepare('SELECT 1 FROM deliveries WHERE subscription_id=? AND delivered=0 AND next_at<=?');
$legacyDelivery->execute([$batchSubscription,time()]);
check($legacyFilter->fetchColumn()===false&&$legacyDelivery->fetchColumn()===false,'pre-batch extension cannot enqueue or deliver against a newly queued batch');
$db->exec(<<<'SQL'
CREATE TRIGGER fixture_unsubscribe_on_claim AFTER UPDATE OF lease_until ON deliveries
WHEN NEW.event_id LIKE 'batch_%' AND NEW.lease_until>0 BEGIN
 DELETE FROM subscriptions WHERE id=NEW.subscription_id;
END;
SQL);
$batchService->processBatches();
$db->exec('DROP TRIGGER fixture_unsubscribe_on_claim');
check(count($batchReceiver->bodies)===2,'unsubscribe immediately after claim prevents the webhook post');
$batchService->subscription($a,$batchRequest,false);
$configure(['paused'=>true]);
$db->prepare('UPDATE subscriptions SET expires_at=? WHERE id=?')->execute([time()-1,$batchSubscription]);
$batchService->processBatches();
$retained=$db->prepare('SELECT count(*) FROM batch_subscriptions WHERE subscription_id=?');
$retained->execute([$batchSubscription]);
check((int)$retained->fetchColumn()===0,'idle worker removes expired paused subscriptions');
$retained->closeCursor();
$batchService->subscription($a,$batchRequest,false);
putenv('SQUIDLY_BATCH_EVENTS=0');
fails(fn()=>$batchService->subscription($a,$batchRequest,false),'disabled batch discovery prevents new or renewed subscriptions');
rpc($aToken,'events/unsubscribe',$batchRequest,'2026-07-28');
$retained->execute([$batchSubscription]);
check((int)$retained->fetchColumn()===0,'owning grant can unsubscribe even when batch events are disabled');
$retained->closeCursor();

check($reader->unsubscribe($feedA)['subscribed']===false,'remove owned subscription');
check($reader->removeCategory($category['id'])['exists']===false,'empty category removed');
echo "FreshRSS and MCP integration passed.\n";
