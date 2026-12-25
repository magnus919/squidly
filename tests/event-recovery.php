<?php
declare(strict_types=1);

require '/var/www/FreshRSS/constants.php';
require LIB_PATH.'/lib_rss.php';
require FRESHRSS_PATH.'/extensions/xExtension-Squidly/vendor/autoload.php';

use Squidly\App;
use Squidly\Auth\{KeyMaterial,Scopes};
use Squidly\Events\{Delivery,Outbox,Service};
use Squidly\Reader\Reader;

function verify(bool $condition, string $label): void {
    if (!$condition) throw new RuntimeException($label);
    echo "PASS recovery $label\n";
}

Minz_Session::init('FreshRSS', volatile:true);
FreshRSS_Context::initSystem();
Minz_Translate::init();
FreshRSS_Context::initUser('alice');

$settings = App::settings();
if (($argv[1] ?? null) === 'prepare') KeyMaterial::initialize($settings->dataDir);
$store = App::store();
$outbox = new Outbox($settings->dataDir, $store);
$fixtureFile = $settings->dataDir.'/fixture-recovery.json';
$receiver = new class implements Delivery {
    public array $received = [];
    public function post(string $url, array $headers, string $body): array {
        $message = json_decode($body, true, flags:JSON_THROW_ON_ERROR);
        if (isset($message['challenge'])) return ['status'=>200, 'body'=>json_encode(['challenge'=>$message['challenge']])];
        $this->received[] = $message['eventId'];
        return ['status'=>200, 'body'=>''];
    }
};
$service = new Service($outbox, $receiver);

if (($argv[1] ?? null) === 'prepare') {
    $store->register('recovery-fixture', 'Fixture only', 'https://client.example.test/callback');
    $grant = $store->createGrant('alice', 'recovery-fixture', $settings->resource, [Scopes::READ, Scopes::EVENTS], time());
    $token = bin2hex(random_bytes(40));
    $store->putToken('access', $token, $grant, [Scopes::READ, Scopes::EVENTS], time()+1800);
    $principal = $store->authorize($token, $settings->resource, time());
    verify($principal !== null, 'fixture authorizes before container removal');

    $category = FreshRSS_Factory::createCategoryDao('alice')->getDefault()->id();
    $feed = new FreshRSS_Feed('https://example.test/recovery.rss', false);
    $feed->_categoryId($category);
    $feedId = FreshRSS_Factory::createFeedDao('alice')->addFeedObject($feed);
    verify((bool)$feedId, 'fixture feed is persisted');
    $subscription = ['name'=>'article.created', 'arguments'=>['feed_id'=>$feedId],
        'delivery'=>['mode'=>'webhook', 'url'=>'https://receiver.example.test/recovery',
            'secret'=>'whsec_'.base64_encode(random_bytes(32))]];
    $sub = $service->subscription($principal, $subscription, false)['id'];
    $id = '1730000000000901';
    $entry = new FreshRSS_Entry($feedId, 'recovery-guid', 'Recovery fixture', 'Fixture author',
        '<p>Fixture body</p>', 'https://example.test/recovery-article', time());
    $entry->_id($id);
    $entry->_isUpdated(false);
    Service::beforeInsert($entry);
    verify(FreshRSS_Factory::createEntryDao('alice')->addEntry($entry->toArray(), false) === true, 'article committed');
    $candidates = array_column($outbox->candidates('alice'), null, 'article');
    verify(isset($candidates[$id]), 'recovery article was staged');
    $candidate = $candidates[$id];
    verify($outbox->enqueue($candidate, $category, 'Recovery fixture', time()) === 1, 'committed delivery persists before container removal');
    $previous = umask(0077);
    try {
        file_put_contents($fixtureFile,json_encode(compact('token','subscription','sub','id','candidate','category'),flags:JSON_THROW_ON_ERROR));
    } finally { umask($previous); }
    exit;
}

$phase = $argv[1] ?? null;
if (!in_array($phase, ['resume','rollback'], true)) throw new InvalidArgumentException('Use prepare, resume or rollback.');
$fixture = json_decode(file_get_contents($fixtureFile), true, flags:JSON_THROW_ON_ERROR);
if ($phase === 'rollback') {
    verify($store->authorize($fixture['token'], $settings->resource, time()) === null, 'extension rollback preserves revocation');
    verify(FreshRSS_Factory::createEntryDao('alice')->searchById($fixture['id'])?->id() === $fixture['id'],
        'extension rollback preserves the FreshRSS article');
    verify($outbox->process('alice', $receiver)['sent'] === 0 && $receiver->received === [],
        'rolled-back extension cannot deliver revoked work');
    unlink($fixtureFile);
    exit;
}
$principal = $store->authorize($fixture['token'], $settings->resource, time());
verify($principal?->user === 'alice', 'replacement container authorizes the existing grant');
verify((new Reader($principal))->getArticle($fixture['id'])['id'] === $fixture['id'], 'replacement container reads persisted article');
verify($service->subscription($principal, $fixture['subscription'], false)['id'] === $fixture['sub'], 'renewal after recreation preserves subscription identity');
verify($service->flushCommitted('alice')['sent'] === 1, 'pending event resumes in replacement container');
$expected = 'evt_'.hash('sha256',$fixture['sub'].'|'.$fixture['id']);
verify($receiver->received === [$expected], 'exact stable event ID acknowledged');
verify($service->flushCommitted('alice')['sent'] === 0, 'later refresh does not duplicate the event');

$expiring = $fixture['subscription'];
$expiring['delivery']['url'] = 'https://receiver.example.test/expiry';
$expiredId = $service->subscription($principal, $expiring, false)['id'];
$expiredCandidate = $fixture['candidate'];
$expiredCandidate['observed_us'] = (int)(microtime(true)*1000000);
verify($outbox->enqueue($expiredCandidate, $fixture['category'], 'Recovery fixture', time()) === 1, 'expiry fixture has one pending event');
$db = new PDO('sqlite:'.$settings->dataDir.'/events.sqlite', options:[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->prepare('UPDATE subscriptions SET expires_at=? WHERE id=?')->execute([time()-1,$expiredId]);
verify($service->flushCommitted('alice')['sent'] === 0 && $receiver->received === [$expected], 'expired subscription cannot deliver queued work');
$expiredHistory = array_filter($outbox->history('alice')['recent'],
    static fn(array $row): bool => $row['subscription_id'] === $expiredId && $row['state'] === 'expired');
verify(count($expiredHistory) === 1, 'expired delivery stays visible without delivery authority');

$other = $fixture['subscription'];
$other['delivery']['url'] = 'https://receiver.example.test/revoke';
$service->subscription($principal, $other, false);
// The new subscription must predate the candidate for this second fixture operation.
$candidate = $fixture['candidate'];
$candidate['observed_us'] = (int)(microtime(true)*1000000);
verify($outbox->enqueue($candidate, $fixture['category'], 'Recovery fixture', time()) === 1, 'second subscription has one pending event');
verify($store->revokeGrant('alice', $principal->grant), 'owner revokes grant');
verify($service->flushCommitted('alice')['sent'] === 0 && $receiver->received === [$expected], 'revoked pending event never reaches the receiver');
verify($store->authorize($fixture['token'],$settings->resource,time()) === null, 'revocation invalidates the reopened access grant');
