<?php
declare(strict_types=1);
namespace Squidly\Events;

use PDO;
use Squidly\Auth\{Principal,Store,Scopes,KeyMaterial};
use Defuse\Crypto\Crypto;

/** Persistent, private, account-scoped subscription and event outbox. */
final class Outbox {
    private readonly PDO $db;
    private readonly \Defuse\Crypto\Key $key;
    public function __construct(string $directory,private readonly Store $grants){
        $this->key=KeyMaterial::load($directory)->encryptionKey;
        $file=$directory.'/events.sqlite';
        if(is_link($file))throw new \RuntimeException('Unsafe event store.');
        $old=umask(0077);
        try{$this->db=new PDO('sqlite:'.$file,options:[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);}finally{umask($old);}
        if((fileperms($file)&0077)!==0)throw new \RuntimeException('Event store must be private.');
        $this->db->exec('PRAGMA foreign_keys=ON; PRAGMA busy_timeout=5000; PRAGMA journal_mode=WAL;');
        $this->db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS subscriptions(
 id TEXT PRIMARY KEY, grant_id TEXT NOT NULL, username TEXT NOT NULL, callback TEXT NOT NULL, secret TEXT NOT NULL,
 feed INTEGER, category INTEGER, created_us INTEGER NOT NULL, expires_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS subscriptions_user ON subscriptions(username,expires_at);
CREATE TABLE IF NOT EXISTS verifications(
 subscription_id TEXT PRIMARY KEY REFERENCES subscriptions(id) ON DELETE CASCADE,
 verified_at INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS candidates(
 username TEXT NOT NULL, article TEXT NOT NULL, feed INTEGER NOT NULL, guid TEXT NOT NULL, observed_us INTEGER NOT NULL,
 PRIMARY KEY(username,article)
);
CREATE TABLE IF NOT EXISTS deliveries(
 subscription_id TEXT NOT NULL REFERENCES subscriptions(id) ON DELETE CASCADE,
 event_id TEXT NOT NULL, body TEXT NOT NULL, next_at INTEGER NOT NULL, attempt INTEGER NOT NULL DEFAULT 0,
 lease_until INTEGER NOT NULL DEFAULT 0, delivered INTEGER NOT NULL DEFAULT 0,
 PRIMARY KEY(subscription_id,event_id)
);
CREATE INDEX IF NOT EXISTS next_deliveries ON deliveries(delivered,next_at,lease_until);
CREATE TABLE IF NOT EXISTS delivery_history(
 username TEXT NOT NULL, subscription_id TEXT NOT NULL, event_id TEXT NOT NULL,
 state TEXT NOT NULL, created_at INTEGER NOT NULL, queued_at INTEGER NOT NULL,
 updated_at INTEGER NOT NULL, attempted_at INTEGER, attempts INTEGER NOT NULL DEFAULT 0,
 PRIMARY KEY(subscription_id,event_id)
);
CREATE INDEX IF NOT EXISTS delivery_history_user ON delivery_history(username,updated_at DESC);
CREATE INDEX IF NOT EXISTS delivery_history_age ON delivery_history(updated_at);
CREATE TRIGGER IF NOT EXISTS delivery_history_subscription_removed
BEFORE DELETE ON subscriptions
BEGIN
 UPDATE delivery_history
 SET state=CASE WHEN OLD.expires_at<=unixepoch() THEN 'expired' ELSE 'canceled' END,
     updated_at=unixepoch()
 WHERE subscription_id=OLD.id AND state IN ('queued','attempted','retry');
END;
SQL);
    }
    private function run(string $sql,array $params=[]):\PDOStatement{$v=$this->db->prepare($sql);$v->execute($params);return $v;}
    private function transaction(callable $fn):mixed{
        $this->db->exec('BEGIN IMMEDIATE');
        try{$v=$fn();$this->db->exec('COMMIT');return $v;}catch(\Throwable $e){$this->db->exec('ROLLBACK');throw $e;}
    }
    public static function id(Principal $p,string $callback,?int $feed,?int $category):string{
        return 'sub_'.hash('sha256',json_encode([$p->grant,$p->user,'article.created',$callback,$feed,$category],JSON_THROW_ON_ERROR));
    }
    public function active(array $s,int $now):bool{
        $g=$this->grants->grant($s['grant_id']);
        return $g!==null&&$g['username']===$s['username']&&$s['expires_at']>$now&&Scopes::permit($g['scopes'],Scopes::EVENTS);
    }
    public function verified(Principal $p,string $callback,string $secret,?int $feed,?int $category,int $now):bool{
        $id=self::id($p,$callback,$feed,$category);
        $s=$this->run('SELECT s.*,v.verified_at FROM subscriptions s JOIN verifications v ON s.id=v.subscription_id WHERE s.id=?',[$id])->fetch();
        if($s===false||$s['verified_at']<$now-3600||!$this->active($s,$now))return false;
        try{return hash_equals(Crypto::decrypt($s['secret'],$this->key),$secret);}catch(\Throwable){return false;}
    }
    public function upsert(Principal $p,string $callback,string $secret,?int $feed,?int $category,int $expires,int $nowUs,bool $freshVerification=true):string{
        $p->require(Scopes::EVENTS);
        $g=$this->grants->grant($p->grant);
        if($g===null||$g['username']!==$p->user)throw new \DomainException('Grant is no longer active.');
        $id=self::id($p,$callback,$feed,$category);
        $this->transaction(function()use($p,$id,$callback,$secret,$feed,$category,$expires,$nowUs,$freshVerification){
            $count=(int)$this->run('SELECT count(*) FROM subscriptions WHERE username=? AND expires_at>? AND id<>?',[$p->user,time(),$id])->fetchColumn();
            if($count>=100)throw new \DomainException('Too many active event subscriptions.');
            $this->run('INSERT INTO subscriptions VALUES (?,?,?,?,?,?,?,?,?) ON CONFLICT(id) DO UPDATE SET secret=excluded.secret,expires_at=excluded.expires_at',[$id,$p->grant,$p->user,$callback,Crypto::encrypt($secret,$this->key),$feed,$category,$nowUs,$expires]);
            if($freshVerification)$this->run('INSERT INTO verifications VALUES (?,?) ON CONFLICT(subscription_id) DO UPDATE SET verified_at=excluded.verified_at',[$id,intdiv($nowUs,1000000)]);
        });
        return $id;
    }
    public function forget(Principal $p,string $id):void{
        $p->require(Scopes::EVENTS);
        $this->run('DELETE FROM subscriptions WHERE id=? AND grant_id=? AND username=?',[$id,$p->grant,$p->user]);
    }
    public function stage(string $user,string $id,int $feed,string $guid,int $nowUs):void{
        // Only hold metadata for accounts with active subscriptions; never retain bodies.
        $any=$this->run('SELECT 1 FROM subscriptions WHERE username=? AND expires_at>? LIMIT 1',[$user,intdiv($nowUs,1000000)])->fetchColumn();
        if($any===false)return;
        $this->run('DELETE FROM candidates WHERE observed_us<?',[$nowUs-86400*1000000]);
        $count=(int)$this->run('SELECT count(*) FROM candidates WHERE username=?',[$user])->fetchColumn();
        if($count>=10000)throw new \RuntimeException('Candidate queue limit reached.');
        $this->run('INSERT OR IGNORE INTO candidates VALUES (?,?,?,?,?)',[$user,$id,$feed,$guid,$nowUs]);
    }
    public function candidates(string $user):array{return $this->run('SELECT * FROM candidates WHERE username=? ORDER BY observed_us LIMIT 1000',[$user])->fetchAll();}
    public function discard(string $user,string $article):void{$this->run('DELETE FROM candidates WHERE username=? AND article=?',[$user,$article]);}
    public function enqueue(array $candidate,int $category,string $title,int $now,?string $committedId=null):int{
        $articleId=$committedId??$candidate['article'];
        return $this->transaction(function()use($candidate,$category,$title,$now,$articleId){
            $subs=$this->run('SELECT * FROM subscriptions WHERE username=? AND expires_at>? AND created_us<=? AND (feed IS NULL OR feed=?) AND (category IS NULL OR category=?)',[$candidate['username'],$now,$candidate['observed_us'],$candidate['feed'],$category])->fetchAll();
            $n=0;
            $deferred=false;
            foreach($subs as $s){
                if(!$this->active($s,$now))continue;
                $id='evt_'.hash('sha256',$s['id'].'|'.$articleId);
                // A prior refresh may already have queued or delivered this event.
                if($this->run('SELECT 1 FROM deliveries WHERE subscription_id=? AND event_id=?',[$s['id'],$id])->fetchColumn()!==false)continue;
                $body=json_encode(['eventId'=>$id,'name'=>'article.created','timestamp'=>gmdate(DATE_ATOM,intdiv($candidate['observed_us'],1000000)),
                    'data'=>['article_id'=>$articleId,'feed_id'=>(int)$candidate['feed'],'category_id'=>$category,'title'=>$title],'cursor'=>null],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
                $queued=(int)$this->run('SELECT count(*) FROM deliveries WHERE subscription_id=? AND delivered=0',[$s['id']])->fetchColumn();
                if($queued>=5000){
                    $deferred=true;
                    continue;
                }
                $this->run('INSERT INTO deliveries(subscription_id,event_id,body,next_at) VALUES (?,?,?,?)',[$s['id'],$id,$body,$now]);
                $this->run('INSERT INTO delivery_history(username,subscription_id,event_id,state,created_at,queued_at,updated_at) VALUES (?,?,?,?,?,?,?) ON CONFLICT(subscription_id,event_id) DO UPDATE SET state=excluded.state,created_at=excluded.created_at,queued_at=excluded.queued_at,updated_at=excluded.updated_at,attempted_at=NULL,attempts=0',
                    [$s['username'],$s['id'],$id,'queued',intdiv($candidate['observed_us'],1000000),$now,$now]);
                $n++;
            }
            if(!$deferred)$this->discard($candidate['username'],$candidate['article']);
            return $n;
        });
    }
    public function claim(string $user,int $now):?array{
        return $this->transaction(function()use($user,$now){
            $r=$this->run('SELECT d.*,s.grant_id,s.username,s.callback,s.secret,s.expires_at FROM deliveries d JOIN subscriptions s ON s.id=d.subscription_id WHERE s.username=? AND d.delivered=0 AND d.next_at<=? AND d.lease_until<=? AND s.expires_at>? ORDER BY d.next_at,d.event_id LIMIT 1',[$user,$now,$now,$now])->fetch();
            if($r===false)return null;
            $this->run('UPDATE deliveries SET lease_until=? WHERE subscription_id=? AND event_id=?',[$now+60,$r['subscription_id'],$r['event_id']]);
            return $r;
        });
    }
    public function process(string $user,Delivery $transport,int $max=12):array{
        $sent=0;$failed=0;
        // The per-refresh cap and per-request timeout bound the total time spent delivering.
        $deadline=microtime(true)+12;
        for($i=0;$i<$max&&microtime(true)<$deadline;$i++){
            $r=$this->claim($user,time());
            if($r===null)break;
            $sub=$r['subscription_id'];$event=$r['event_id'];
            if(!$this->active($r,time())){$this->run('DELETE FROM subscriptions WHERE id=?',[$sub]);continue;}
            $status=0;
            try{
                $secret=Crypto::decrypt($r['secret'],$this->key);
                // Check authorization immediately before disclosing metadata.
                if(!$this->active($r,time())){$this->run('DELETE FROM subscriptions WHERE id=?',[$sub]);continue;}
                $now=time();
                $this->run("UPDATE delivery_history SET state='attempted',attempted_at=?,updated_at=?,attempts=attempts+1 WHERE subscription_id=? AND event_id=? AND state IN ('queued','attempted','retry')",[$now,$now,$sub,$event]);
                $out=$transport->post($r['callback'],Webhook::headers($event,$sub,$r['body'],$secret,time()),$r['body']);
                $status=$out['status'];
            }catch(\Throwable){$status=0;}
            $state=$this->transaction(function()use($r,$status,$sub,$event){
                $now=time();
                $attempt=(int)$r['attempt']+1;
                $transient=$status===0||$status===408||$status===429||$status>=500;
                $state=match(true){
                    $status>=200&&$status<300=>'acknowledged',
                    $transient&&$attempt<8=>'retry',
                    default=>'exhausted',
                };
                // A concurrent unsubscribe may have already finalized this record.
                $this->run("UPDATE delivery_history SET state=?,updated_at=? WHERE subscription_id=? AND event_id=? AND state IN ('queued','attempted','retry')",[$state,$now,$sub,$event]);
                if($status===410){
                    $this->run('DELETE FROM subscriptions WHERE id=?',[$sub]);
                }elseif($state==='retry'){
                    $this->run('UPDATE deliveries SET attempt=?,next_at=?,lease_until=0 WHERE subscription_id=? AND event_id=?',[$attempt,$now+min(3600,30*(2**$attempt)),$sub,$event]);
                }else{
                    $this->run('UPDATE deliveries SET delivered=1,lease_until=0,body=?,next_at=? WHERE subscription_id=? AND event_id=?',['{}',$now,$sub,$event]);
                }
                return $state;
            });
            if($state==='acknowledged')$sent++;
            if($state==='exhausted')$failed++;
        }
        $this->run('DELETE FROM subscriptions WHERE expires_at<=?',[time()]);
        // Candidates expire after 24 hours; keep completed IDs twice as long for deduplication.
        $this->run('DELETE FROM deliveries WHERE delivered=1 AND next_at<?',[time()-172800]);
        $this->run('DELETE FROM delivery_history WHERE updated_at<?',[time()-172800]);
        $this->run('DELETE FROM delivery_history WHERE username=? AND rowid IN (SELECT rowid FROM delivery_history WHERE username=? ORDER BY updated_at DESC,rowid DESC LIMIT -1 OFFSET 2000)',[$user,$user]);
        return ['sent'=>$sent,'failed'=>$failed];
    }

    public function history(string $user):array{
        $since=time()-172800;
        $summary=$this->run('SELECT state,count(*) AS count FROM delivery_history WHERE username=? AND updated_at>=? GROUP BY state',[$user,$since])->fetchAll();
        $recent=$this->run('SELECT subscription_id,event_id,state,created_at,queued_at,updated_at,attempted_at,attempts FROM delivery_history WHERE username=? AND updated_at>=? ORDER BY updated_at DESC,rowid DESC LIMIT 50',[$user,$since])->fetchAll();
        return ['summary'=>$summary,'recent'=>$recent];
    }
}
