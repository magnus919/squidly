<?php
declare(strict_types=1);

require '/var/www/FreshRSS/constants.php';
require LIB_PATH.'/lib_rss.php';
require FRESHRSS_PATH.'/extensions/xExtension-Squidly/vendor/autoload.php';

use Squidly\App;
use Squidly\Auth\{Principal,Scopes};
use Squidly\Events\{Delivery,Outbox};
use Squidly\Reader\Reader;

function verify(bool $condition, string $label): void {
    if (!$condition) throw new RuntimeException($label);
    echo "PASS WebSub $label\n";
}
Minz_Session::init('FreshRSS', volatile:true);
FreshRSS_Context::initSystem();
Minz_Translate::init();
FreshRSS_Context::initUser('alice');
$settings=App::settings();
$store=App::store();
$canonical='https://example.test/synthetic-websub.xml';
$feed=new FreshRSS_Feed($canonical,false);
$feed->_name('Synthetic WebSub');
$category=FreshRSS_Factory::createCategoryDao('alice')->getDefault()->id();
$feed->_categoryId($category);
$feedId=FreshRSS_Factory::createFeedDao('alice')->addFeedObject($feed);
verify(is_int($feedId)&&$feedId>0,'feed seeded');
$store->register('websub-fixture','Fixture only','https://client.example.test/callback');
$grant=$store->createGrant('alice','websub-fixture',$settings->resource,[Scopes::READ,Scopes::EVENTS],time());
$outbox=new Outbox($settings->dataDir,$store);
$principal=new Principal('alice','websub-fixture',$grant,[Scopes::READ,Scopes::EVENTS]);
$deliverySecret='whsec_'.base64_encode(random_bytes(32));
$sub=$outbox->upsert($principal,'https://receiver.example.test/websub',$deliverySecret,$feedId,null,time()+600,(int)(microtime(true)*1000000));

// Seed the normal FreshRSS subscriber state inside the isolated fixture.
$key=bin2hex(random_bytes(20));
$secret=bin2hex(random_bytes(32));
$feedDirectory=PSHB_PATH.'/feeds/'.sha1($canonical);
foreach([PSHB_PATH.'/keys',$feedDirectory] as $directory){
    if(!is_dir($directory)&&!mkdir($directory,0700,true))throw new RuntimeException('Unable to create fixture state');
}
file_put_contents(PSHB_PATH.'/keys/'.$key.'.txt',$canonical);
file_put_contents($feedDirectory.'/!hub.json',json_encode(['key'=>$key,'secret'=>$secret],flags:JSON_THROW_ON_ERROR));
file_put_contents($feedDirectory.'/alice.txt','');

$published=gmdate(DATE_ATOM);
$atom=<<<XML
<feed xmlns="http://www.w3.org/2005/Atom">
  <title>Synthetic WebSub</title>
  <id>$canonical</id>
  <link rel="self" href="$canonical"/>
  <updated>$published</updated>
  <entry>
    <title>Signed fixture entry</title>
    <id>urn:squidly:websub:one</id>
    <updated>$published</updated>
    <author><name>Fixture author</name></author>
    <link href="https://example.test/fixture-entry"/>
    <content>Fixture payload</content>
  </entry>
</feed>
XML;
$callback=curl_init($settings->base.'/api/pshb.php?k='.$key);
curl_setopt_array($callback,[CURLOPT_RESOLVE=>['rss.example.test:443:127.0.0.1'],CURLOPT_PROXY=>'',
    CURLOPT_CAINFO=>'/tmp/squidly-fixture.crt',CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$atom,
    CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>12,
    CURLOPT_HTTPHEADER=>['Content-Type: application/atom+xml','X-Hub-Signature: sha256='.hash_hmac('sha256',$atom,$secret)]]);
$started=hrtime(true);
$reply=curl_exec($callback);
$websubMilliseconds[]=(hrtime(true)-$started)/1000000;
verify(curl_getinfo($callback,CURLINFO_RESPONSE_CODE)===200&&$reply==="Done: 1\n",'signed push accepted by native handler');
$history=array_values(array_filter($outbox->history('alice')['recent'],static fn(array $row):bool=>$row['subscription_id']===$sub));
verify(count($history)===1&&$history[0]['state']==='retry'&&$history[0]['attempts']===1,
    'native signed push queues and attempts delivery before returning');
$reply=curl_exec($callback);
verify(curl_getinfo($callback,CURLINFO_RESPONSE_CODE)===200&&$reply==="Done: 1\n",'repeated signed push accepted');
$history=array_values(array_filter($outbox->history('alice')['recent'],static fn(array $row):bool=>$row['subscription_id']===$sub));
verify(count($history)===1&&$history[0]['attempts']===1,'repeated push does not duplicate delivery or bypass retry time');


// Measure subsequent distinct signed pushes through the same native HTTPS route.
for($index=2;$index<=4;$index++){
    $payload=str_replace('urn:squidly:websub:one','urn:squidly:websub:'.$index,$atom);
    curl_setopt($callback,CURLOPT_POSTFIELDS,$payload);
    curl_setopt($callback,CURLOPT_HTTPHEADER,['Content-Type: application/atom+xml',
        'X-Hub-Signature: sha256='.hash_hmac('sha256',$payload,$secret)]);
    $started=hrtime(true);
    $reply=curl_exec($callback);
    $websubMilliseconds[]=(hrtime(true)-$started)/1000000;
    verify(curl_getinfo($callback,CURLINFO_RESPONSE_CODE)===200&&$reply==="Done: 1\n",'distinct signed push accepted');
}
$history=array_values(array_filter($outbox->history('alice')['recent'],static fn(array $row):bool=>$row['subscription_id']===$sub));
verify(count($history)===4&&array_sum(array_column($history,'attempts'))===4,'four native pushes produce four attempted event IDs');

// Push a burst through the native handler, then reconcile the committed feed with
// a healthy recording receiver. The isolated callback initially cannot connect.
verify(preg_match('~<entry>.*?</entry>~s',$atom,$match)===1,'burst entry template found');
$entries='';
for($index=1;$index<=24;$index++){
    $entries.=str_replace(
        ['urn:squidly:websub:one','Signed fixture entry','https://example.test/fixture-entry'],
        ['urn:squidly:websub:burst:'.$index,'Burst entry '.$index,'https://example.test/burst/'.$index],
        $match[0]
    );
}
$burst=str_replace($match[0],$entries,$atom);
curl_setopt($callback,CURLOPT_POSTFIELDS,$burst);
curl_setopt($callback,CURLOPT_HTTPHEADER,['Content-Type: application/atom+xml',
    'X-Hub-Signature: sha256='.hash_hmac('sha256',$burst,$secret)]);
$reply=curl_exec($callback);
verify(curl_getinfo($callback,CURLINFO_RESPONSE_CODE)===200&&$reply==="Done: 1\n",'native handler accepts one push with 24 entries');

$committed=(new Reader($principal))->search(feed:$feedId,limit:50)['articles'];
verify(count($committed)===28,'FreshRSS stores the four sequential entries and all 24 burst entries');
$expected=array_map(static fn(array $entry):string=>'evt_'.hash('sha256',$sub.'|'.$entry['id']),$committed);
$history=array_values(array_filter($outbox->history('alice')['recent'],static fn(array $row):bool=>$row['subscription_id']===$sub));
$queued=array_column($history,'event_id');
sort($expected);
sort($queued);
verify($queued===$expected,'native WebSub outbox has exactly one event ID for each committed entry');
$attempted=array_sum(array_column($history,'attempts'))-4;
verify($attempted>0&&$attempted<=12,'native refresh keeps its per-refresh attempt budget during the burst');

$db=new PDO('sqlite:'.$settings->dataDir.'/events.sqlite',options:[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->prepare('UPDATE deliveries SET next_at=? WHERE subscription_id=? AND delivered=0')->execute([time(),$sub]);
$receiver=new class implements Delivery {
    public array $acknowledged=[];
    public function post(string $url,array $headers,string $body):array {
        $this->acknowledged[]=json_decode($body,true,flags:JSON_THROW_ON_ERROR)['eventId'];
        return ['status'=>200,'body'=>''];
    }
};
for($refresh=0;$refresh<3;$refresh++)$outbox->process('alice',$receiver);
$acknowledged=$receiver->acknowledged;
sort($acknowledged);
verify($acknowledged===$expected,'receiver acknowledges every native WebSub event exactly once after recovery');
$reply=curl_exec($callback);
verify(curl_getinfo($callback,CURLINFO_RESPONSE_CODE)===200&&$reply==="Done: 1\n",'native handler accepts burst replay');
verify($outbox->process('alice',$receiver)['sent']===0,'burst replay creates no additional delivery');

// Polling uses FreshRSS's own fetch path and a loopback publisher only inside this isolated container.
Minz_ExtensionManager::init();
putenv('INTERNAL_HOST_ALLOWLIST=127.0.0.1:8088');
try {
    for($index=1;$index<=4;$index++){
        $feedUrl='http://127.0.0.1:8088/feed-'.$index.'.xml';
        $polled=new FreshRSS_Feed($feedUrl,false);
        $polled->_name('Synthetic polling '.$index);
        $polled->_categoryId($category);
        $pollFeedId=FreshRSS_Factory::createFeedDao('alice')->addFeedObject($polled);
        verify(is_int($pollFeedId)&&$pollFeedId>0,'polling feed seeded');
        $pollSub=$outbox->upsert($principal,'https://receiver.example.test/polling',$deliverySecret,$pollFeedId,null,time()+600,(int)(microtime(true)*1000000));
        $payload=str_replace([$canonical,'urn:squidly:websub:one'],[$feedUrl,'urn:squidly:poll:'.$index],$atom);
        $started=hrtime(true);
        $written=file_put_contents('/tmp/squidly-poll-feeds/feed-'.$index.'.xml',$payload);
        verify($written===strlen($payload),'synthetic poll publication written');
        [$updated,,$articles]=FreshRSS_feed_Controller::actualizeFeedsAndCommit(feed_id:$pollFeedId);
        $pollMilliseconds[]=(hrtime(true)-$started)/1000000;
        verify($updated===1&&$articles===1,'native poll fetch commits one entry');
        $history=array_values(array_filter($outbox->history('alice')['recent'],static fn(array $row):bool=>$row['subscription_id']===$pollSub));
        verify(count($history)===1&&$history[0]['state']==='retry'&&$history[0]['attempts']===1,'native poll attempts delivery before returning');
    }
} finally {
    putenv('INTERNAL_HOST_ALLOWLIST');
}
foreach(['websub'=>$websubMilliseconds,'poll'=>$pollMilliseconds] as $mode=>$values){
    sort($values);
    $count=count($values);
    echo 'NATIVE_LATENCY '.json_encode(['mode'=>$mode,'stage'=>'available_to_refresh_return_ms','n'=>$count,
        'p50'=>round($values[(int)ceil($count*0.50)-1],1),'p95'=>round($values[(int)ceil($count*0.95)-1],1),
        'max'=>round($values[$count-1],1)],flags:JSON_THROW_ON_ERROR)."\n";
}
