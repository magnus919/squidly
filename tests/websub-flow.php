<?php
declare(strict_types=1);

require '/var/www/FreshRSS/constants.php';
require LIB_PATH.'/lib_rss.php';
require FRESHRSS_PATH.'/extensions/xExtension-Squidly/vendor/autoload.php';

use Squidly\App;
use Squidly\Auth\{Principal,Scopes};
use Squidly\Events\Outbox;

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
$grant=$store->createGrant('alice','websub-fixture',$settings->resource,[Scopes::EVENTS],time());
$outbox=new Outbox($settings->dataDir,$store);
$principal=new Principal('alice','websub-fixture',$grant,[Scopes::EVENTS]);
$sub=$outbox->upsert($principal,'https://receiver.example.test/websub','fixture-only',$feedId,null,time()+600,(int)(microtime(true)*1000000));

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
$reply=curl_exec($callback);
verify(curl_getinfo($callback,CURLINFO_RESPONSE_CODE)===200&&$reply==="Done: 1\n",'signed push accepted by native handler');
$history=array_values(array_filter($outbox->history('alice')['recent'],static fn(array $row):bool=>$row['subscription_id']===$sub));
verify(count($history)===1&&$history[0]['state']==='retry'&&$history[0]['attempts']===1,
    'native signed push queues and attempts delivery before returning');
$reply=curl_exec($callback);
verify(curl_getinfo($callback,CURLINFO_RESPONSE_CODE)===200&&$reply==="Done: 1\n",'repeated signed push accepted');
$history=array_values(array_filter($outbox->history('alice')['recent'],static fn(array $row):bool=>$row['subscription_id']===$sub));
verify(count($history)===1&&$history[0]['attempts']===1,'repeated push does not duplicate delivery or bypass retry time');
