<?php
declare(strict_types=1);
namespace Squidly\Events;

use PDO;
use Squidly\Auth\{Principal,Store,Scopes,KeyMaterial};
use Defuse\Crypto\Crypto;

/** Persistent, private, account-scoped subscription and event outbox. */
final class Outbox {
    // A pre-batch extension sees neither a matching feed nor a due delivery.
    private const BATCH_FEED=0;
    private const BATCH_DELIVERY_HELD=PHP_INT_MAX;
    private const BATCH_PENDING_LIMIT=10000;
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
CREATE INDEX IF NOT EXISTS subscriptions_expiry ON subscriptions(expires_at);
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
CREATE TABLE IF NOT EXISTS batch_subscriptions(
 subscription_id TEXT PRIMARY KEY REFERENCES subscriptions(id) ON DELETE CASCADE,
 feed_ids TEXT NOT NULL, category_ids TEXT NOT NULL, schedule TEXT NOT NULL,
 window_start INTEGER NOT NULL, window_end INTEGER NOT NULL, paused INTEGER NOT NULL DEFAULT 0,
 pending_count INTEGER NOT NULL DEFAULT 0, last_overflow_at INTEGER
);
CREATE TABLE IF NOT EXISTS batches(
 id TEXT PRIMARY KEY, subscription_id TEXT NOT NULL REFERENCES batch_subscriptions(subscription_id) ON DELETE CASCADE,
 window_start INTEGER NOT NULL, window_end INTEGER NOT NULL, article_count INTEGER NOT NULL,
 next_attempt_at INTEGER NOT NULL, last_overflow_at INTEGER, acknowledged_at INTEGER, UNIQUE(subscription_id,window_start)
);
CREATE INDEX IF NOT EXISTS batches_subscription ON batches(subscription_id,acknowledged_at);
CREATE INDEX IF NOT EXISTS batches_retention ON batches(acknowledged_at);
CREATE TABLE IF NOT EXISTS batch_articles(
 position INTEGER PRIMARY KEY, subscription_id TEXT NOT NULL REFERENCES batch_subscriptions(subscription_id) ON DELETE CASCADE,
 batch_id TEXT REFERENCES batches(id) ON DELETE CASCADE, article_id TEXT NOT NULL,
 feed_id INTEGER NOT NULL, category_id INTEGER NOT NULL, published_at TEXT, ingested_at INTEGER NOT NULL,
 UNIQUE(subscription_id,article_id)
);
CREATE INDEX IF NOT EXISTS batch_articles_pending ON batch_articles(subscription_id,batch_id,ingested_at);
CREATE INDEX IF NOT EXISTS batch_articles_page ON batch_articles(batch_id,position);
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
    public static function id(Principal $p,string $callback,?int $feed,?int $category,?array $batchFilters=null):string{
        if($batchFilters!==null)return 'sub_'.hash('sha256',json_encode([$p->grant,$p->user,'article.batch',$callback,$batchFilters],JSON_THROW_ON_ERROR));
        return 'sub_'.hash('sha256',json_encode([$p->grant,$p->user,'article.created',$callback,$feed,$category],JSON_THROW_ON_ERROR));
    }
    public function active(array $s,int $now):bool{
        $g=$this->grants->grant($s['grant_id']);
        return $g!==null&&$g['username']===$s['username']&&$s['expires_at']>$now&&Scopes::permit($g['scopes'],Scopes::EVENTS);
    }
    public function verified(Principal $p,string $callback,string $secret,?int $feed,?int $category,int $now,?array $batchFilters=null):bool{
        $id=self::id($p,$callback,$feed,$category,$batchFilters);
        $s=$this->run('SELECT s.*,v.verified_at FROM subscriptions s JOIN verifications v ON s.id=v.subscription_id WHERE s.id=?',[$id])->fetch();
        if($s===false||$s['verified_at']<$now-3600||!$this->active($s,$now))return false;
        try{return hash_equals(Crypto::decrypt($s['secret'],$this->key),$secret);}catch(\Throwable){return false;}
    }
    public function upsert(Principal $p,string $callback,string $secret,?int $feed,?int $category,int $expires,int $nowUs,bool $freshVerification=true,?array $batchFilters=null,?BatchSchedule $schedule=null):string{
        $p->require(Scopes::EVENTS);
        $g=$this->grants->grant($p->grant);
        if($g===null||$g['username']!==$p->user)throw new \DomainException('Grant is no longer active.');
        $id=self::id($p,$callback,$feed,$category,$batchFilters);
        $this->transaction(function()use($p,$id,$callback,$secret,$feed,$category,$expires,$nowUs,$freshVerification,$batchFilters,$schedule){
            $now=intdiv($nowUs,1000000);
            if($batchFilters!==null){
                $this->run('DELETE FROM subscriptions WHERE id=? AND expires_at<=?',[$id,$now]);
                if($schedule===null&&$this->run('SELECT 1 FROM batch_subscriptions WHERE subscription_id=?',[$id])->fetchColumn()===false){
                    throw new \InvalidArgumentException('Provide a schedule to create a batch subscription.');
                }
            }
            $count=(int)$this->run('SELECT count(*) FROM subscriptions WHERE username=? AND expires_at>? AND id<>?',[$p->user,$now,$id])->fetchColumn();
            if($count>=100)throw new \DomainException('Too many active event subscriptions.');
            $this->run('INSERT INTO subscriptions VALUES (?,?,?,?,?,?,?,?,?) ON CONFLICT(id) DO UPDATE SET secret=excluded.secret,expires_at=excluded.expires_at',[$id,$p->grant,$p->user,$callback,Crypto::encrypt($secret,$this->key),$batchFilters===null?$feed:self::BATCH_FEED,$category,$nowUs,$expires]);
            if($batchFilters!==null && $schedule!==null){
                $this->run('INSERT OR IGNORE INTO batch_subscriptions(subscription_id,feed_ids,category_ids,schedule,window_start,window_end) VALUES (?,?,?,?,?,?)',
                    [$id,json_encode($batchFilters[0],JSON_THROW_ON_ERROR),json_encode($batchFilters[1],JSON_THROW_ON_ERROR),
                        json_encode($schedule->options(),JSON_THROW_ON_ERROR),$now,$schedule->next($now)]);
            }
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
    public function candidates(string $user,bool $wholeQueue=false):array{
        return $this->run('SELECT * FROM candidates WHERE username=? ORDER BY observed_us LIMIT ?',[$user,$wholeQueue?10000:1000])->fetchAll();
    }
    public function discard(string $user,string $article):void{$this->run('DELETE FROM candidates WHERE username=? AND article=?',[$user,$article]);}
    public function enqueue(array $candidate,int $category,string $title,int $now,?string $committedId=null,?string $publishedAt=null):int{
        $articleId=$committedId??$candidate['article'];
        return $this->transaction(function()use($candidate,$category,$title,$now,$articleId,$publishedAt){
            $subs=$this->run('SELECT s.*,b.feed_ids,b.category_ids,b.pending_count,b.last_overflow_at FROM subscriptions s LEFT JOIN batch_subscriptions b ON b.subscription_id=s.id
                WHERE username=? AND expires_at>? AND created_us<=?
                AND (b.subscription_id IS NOT NULL OR ((feed IS NULL OR feed=?) AND (category IS NULL OR category=?)))',[$candidate['username'],$now,$candidate['observed_us'],$candidate['feed'],$category])->fetchAll();
            $n=0;
            $deferred=false;
            foreach($subs as $s){
                if(!$this->active($s,$now))continue;
                if($s['feed_ids']!==null){
                    $feeds=json_decode($s['feed_ids'],true,flags:JSON_THROW_ON_ERROR);
                    $categories=json_decode($s['category_ids'],true,flags:JSON_THROW_ON_ERROR);
                    if(in_array((int)$candidate['feed'],$feeds,true)||in_array($category,$categories,true)){
                        $this->enqueueBatchArticle($s,$articleId,(int)$candidate['feed'],$category,$publishedAt,intdiv($candidate['observed_us'],1000000),$now);
                    }
                    continue;
                }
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

    private function enqueueBatchArticle(array $sub,string $article,int $feed,int $category,?string $published,int $ingested,int $now):void{
        $id=$sub['id'];
        if((int)$sub['pending_count']>=self::BATCH_PENDING_LIMIT){
            if((int)$sub['last_overflow_at']!==$now&&$this->run('SELECT 1 FROM batch_articles WHERE subscription_id=? AND article_id=?',[$id,$article])->fetchColumn()===false){
                $this->run('UPDATE batch_subscriptions SET last_overflow_at=? WHERE subscription_id=?',[$now,$id]);
            }
            return;
        }
        $inserted=$this->run('INSERT OR IGNORE INTO batch_articles(subscription_id,article_id,feed_id,category_id,published_at,ingested_at) VALUES (?,?,?,?,?,?)',
            [$id,$article,$feed,$category,$published,$ingested])->rowCount();
        if($inserted>0)$this->run('UPDATE batch_subscriptions SET pending_count=pending_count+1 WHERE subscription_id=?',[$id]);
    }

    public function claim(string $user,int $now,?bool $batchOnly=null):?array{
        return $this->transaction(function()use($user,$now,$batchOnly){
            $r=$this->run('SELECT d.*,s.grant_id,s.username,s.callback,s.secret,s.expires_at,x.id AS batch_id
                FROM deliveries d JOIN subscriptions s ON s.id=d.subscription_id
                LEFT JOIN batches x ON x.id=d.event_id AND x.subscription_id=s.id
                LEFT JOIN batch_subscriptions b ON b.subscription_id=s.id
                WHERE COALESCE(b.paused,0)=0 AND s.username=? AND d.delivered=0 AND d.lease_until<=? AND s.expires_at>?
                AND ((CAST(? AS INTEGER)<>1 AND d.next_at<=? AND x.id IS NULL)
                    OR (CAST(? AS INTEGER)<>0 AND x.next_attempt_at<=?))
                ORDER BY COALESCE(x.next_attempt_at,d.next_at),d.event_id LIMIT 1',
                [$user,$now,$now,$batchOnly===null?-1:(int)$batchOnly,$now,$batchOnly===null?-1:(int)$batchOnly,$now])->fetch();
            if($r===false)return null;
            $r['lease_until']=$now+60;
            $this->run('UPDATE deliveries SET lease_until=? WHERE subscription_id=? AND event_id=?',[$r['lease_until'],$r['subscription_id'],$r['event_id']]);
            return $r;
        });
    }
    public function process(string $user,Delivery $transport,int $max=12,?bool $batchOnly=null):array{
        $sent=0;$failed=0;
        // The per-refresh cap and per-request timeout bound the total time spent delivering.
        $deadline=microtime(true)+12;
        for($i=0;$i<$max&&microtime(true)<$deadline;$i++){
            $r=$this->claim($user,time(),$batchOnly);
            if($r===null)break;
            $sub=$r['subscription_id'];$event=$r['event_id'];
            if($r['batch_id']===null&&!$this->active($r,time())){$this->run('DELETE FROM subscriptions WHERE id=?',[$sub]);continue;}
            $status=0;
            try{
                // Check authorization immediately before disclosing metadata.
                $live=$r;
                if($r['batch_id']!==null){
                    $live=$this->run('SELECT s.*,b.paused FROM deliveries d JOIN subscriptions s ON s.id=d.subscription_id
                        JOIN batch_subscriptions b ON b.subscription_id=s.id
                        WHERE d.subscription_id=? AND d.event_id=? AND d.delivered=0 AND d.lease_until=? AND d.lease_until>?',
                        [$sub,$event,$r['lease_until'],time()])->fetch();
                    if($live===false)continue;
                    $now=time();
                    if((int)$live['expires_at']>$now&&!$this->active($live,$now)){
                        $this->run('DELETE FROM subscriptions WHERE id=? AND grant_id=?',[$sub,$live['grant_id']]);
                        continue;
                    }
                    if((int)$live['expires_at']<=$now||(int)$live['paused']===1){
                        $this->run('UPDATE deliveries SET lease_until=0 WHERE subscription_id=? AND event_id=? AND lease_until=?',[$sub,$event,$r['lease_until']]);
                        continue;
                    }
                }elseif(!$this->active($r,time())){
                    $this->run('DELETE FROM subscriptions WHERE id=?',[$sub]);continue;
                }
                $secret=Crypto::decrypt($live['secret'],$this->key);
                $now=time();
                $this->run("UPDATE delivery_history SET state='attempted',attempted_at=?,updated_at=?,attempts=attempts+1 WHERE subscription_id=? AND event_id=? AND state IN ('queued','attempted','retry')",[$now,$now,$sub,$event]);
                $out=$transport->post($live['callback'],Webhook::headers($event,$sub,$r['body'],$secret,time()),$r['body']);
                $status=$out['status'];
            }catch(\Throwable){$status=0;}
            $state=$this->transaction(function()use($r,$status,$sub,$event){
                $now=time();
                if($r['batch_id']!==null&&$this->run('SELECT 1 FROM deliveries WHERE subscription_id=? AND event_id=? AND delivered=0 AND lease_until=?',
                    [$sub,$event,$r['lease_until']])->fetchColumn()===false)return 'canceled';
                $attempt=(int)$r['attempt']+1;
                $transient=$status===0||$status===408||$status===429||$status>=500;
                $state=match(true){
                    $status>=200&&$status<300=>'acknowledged',
                    $transient&&$attempt<8=>'retry',
                    default=>'exhausted',
                };
                // A concurrent unsubscribe may have already finalized this record.
                $this->run("UPDATE delivery_history SET state=?,updated_at=? WHERE subscription_id=? AND event_id=? AND state IN ('queued','attempted','retry')",[$state,$now,$sub,$event]);
                if($state==='acknowledged'&&$r['batch_id']!==null)$this->acknowledgeBatch($sub,$event,$now);
                if($status===410){
                    $this->run('DELETE FROM subscriptions WHERE id=?',[$sub]);
                }elseif($state==='retry'){
                    $retryAt=$now+min(3600,30*(2**$attempt));
                    if($r['batch_id']!==null)$this->run('UPDATE batches SET next_attempt_at=? WHERE id=?',[$retryAt,$event]);
                    $this->run('UPDATE deliveries SET attempt=?,next_at=?,lease_until=0 WHERE subscription_id=? AND event_id=?',
                        [$attempt,$r['batch_id']===null?$retryAt:self::BATCH_DELIVERY_HELD,$sub,$event]);
                }else{
                    $this->run('UPDATE deliveries SET delivered=1,lease_until=0,body=?,next_at=? WHERE subscription_id=? AND event_id=?',['{}',$now,$sub,$event]);
                }
                return $state;
            });
            if($state==='acknowledged')$sent++;
            if($state==='exhausted')$failed++;
        }
        if($batchOnly!==true)$this->prune(time());
        $this->run('DELETE FROM delivery_history WHERE username=? AND rowid IN (SELECT rowid FROM delivery_history WHERE username=? ORDER BY updated_at DESC,rowid DESC LIMIT -1 OFFSET 2000)',[$user,$user]);
        return ['sent'=>$sent,'failed'=>$failed];
    }

    public function prune(int $now):void{
        $this->transaction(function()use($now){
            $this->run('DELETE FROM subscriptions WHERE expires_at<=?',[$now]);
            // Candidates expire after 24 hours; keep completed IDs twice as long for deduplication.
            $this->run('DELETE FROM deliveries WHERE delivered=1 AND next_at<?',[$now-172800]);
            $this->run('DELETE FROM batches WHERE acknowledged_at<?',[$now-172800]);
            $this->run('DELETE FROM delivery_history WHERE updated_at<?',[$now-172800]);
        });
    }

    private function acknowledgeBatch(string $sub,string $event,int $now):void{
        $batch=$this->run('SELECT x.window_end AS sealed_end,x.article_count,b.window_end,b.schedule FROM batches x JOIN batch_subscriptions b
            ON b.subscription_id=x.subscription_id WHERE x.id=? AND x.subscription_id=? AND x.acknowledged_at IS NULL',[$event,$sub])->fetch();
        if($batch===false)return;
        $end=(int)$batch['sealed_end'];
        $next=(int)$batch['window_end'];
        if($next<=$end){
            $schedule=BatchSchedule::parse(json_decode($batch['schedule'],true,flags:JSON_THROW_ON_ERROR));
            $next=$schedule->next($end);
        }
        $this->run('UPDATE batch_subscriptions SET window_start=?,window_end=?,pending_count=pending_count-? WHERE subscription_id=?',[$end,$next,(int)$batch['article_count'],$sub]);
        $this->run('UPDATE batches SET acknowledged_at=? WHERE id=? AND subscription_id=?',[$now,$event,$sub]);
    }

    public function materializeBatches(string $user,int $now):int{
        return $this->transaction(function()use($user,$now){
            $due=$this->run('SELECT s.*,b.schedule,b.window_start,b.window_end,b.last_overflow_at FROM batch_subscriptions b JOIN subscriptions s ON s.id=b.subscription_id
                WHERE s.username=? AND s.expires_at>? AND b.paused=0 AND b.window_end<=?
                AND NOT EXISTS (SELECT 1 FROM batches x WHERE x.subscription_id=b.subscription_id AND x.acknowledged_at IS NULL)
                ORDER BY b.window_end,s.id LIMIT 100',[$user,$now,$now])->fetchAll();
            $created=0;
            foreach($due as $s){
                if(!$this->active($s,$now))continue;
                $schedule=BatchSchedule::parse(json_decode($s['schedule'],true,flags:JSON_THROW_ON_ERROR));
                $start=(int)$s['window_start'];
                $end=(int)$s['window_end'];
                $id='batch_'.hash('sha256',$s['id'].'|'.$start.'|'.$end);
                $count=(int)$this->run('SELECT count(*) FROM batch_articles WHERE subscription_id=? AND batch_id IS NULL AND ingested_at<?',[$s['id'],$end])->fetchColumn();
                if($count>0){
                    $overflow=$s['last_overflow_at']===null?null:(int)$s['last_overflow_at'];
                    $this->run('INSERT INTO batches(subscription_id,id,window_start,window_end,article_count,next_attempt_at,last_overflow_at) VALUES (?,?,?,?,?,?,?)',[$s['id'],$id,$start,$end,$count,$now,$overflow]);
                    $this->run('UPDATE batch_articles SET batch_id=? WHERE subscription_id=? AND batch_id IS NULL AND ingested_at<?',[$id,$s['id'],$end]);
                    $data=$this->batchPayload($id,$start,$end,$count,$overflow,0,20);
                    $body=json_encode(['eventId'=>$id,'name'=>'article.batch','timestamp'=>gmdate(DATE_ATOM,$end),'data'=>$data,'cursor'=>null],JSON_THROW_ON_ERROR);
                    $this->run('INSERT INTO deliveries(subscription_id,event_id,body,next_at) VALUES (?,?,?,?)',[$s['id'],$id,$body,self::BATCH_DELIVERY_HELD]);
                    $this->run("INSERT INTO delivery_history(username,subscription_id,event_id,state,created_at,queued_at,updated_at) VALUES (?,?,?,'queued',?,?,?)",
                        [$user,$s['id'],$id,$end,$now,$now]);
                    $created++;
                    continue;
                }
                // Empty windows have no delivery to acknowledge. Skip any subsequent
                // empty boundaries up to the first pending item or the current time.
                $first=$this->run('SELECT min(ingested_at) FROM batch_articles WHERE subscription_id=? AND batch_id IS NULL',[$s['id']])->fetchColumn();
                $end=$schedule->windowStartAt($end,$first===null?$now:min($now,(int)$first));
                $this->run('UPDATE batch_subscriptions SET window_start=?,window_end=? WHERE subscription_id=?',
                    [$end,$schedule->next($end),$s['id']]);
            }
            return $created;
        });
    }

    public function batchUsers(int $now):array{
        return $this->run('SELECT DISTINCT s.username FROM subscriptions s JOIN batch_subscriptions b ON b.subscription_id=s.id
            WHERE s.expires_at>? AND b.paused=0 AND ((b.window_end<=? AND NOT EXISTS
            (SELECT 1 FROM batches x WHERE x.subscription_id=s.id AND x.acknowledged_at IS NULL)) OR EXISTS
            (SELECT 1 FROM batches x JOIN deliveries d ON d.subscription_id=x.subscription_id AND d.event_id=x.id
                WHERE x.subscription_id=s.id AND d.delivered=0 AND x.next_attempt_at<=? AND d.lease_until<=?))
            ORDER BY s.username',[$now,$now,$now,$now])->fetchAll(PDO::FETCH_COLUMN);
    }

    private function batchPayload(string $id,int $start,int $end,int $count,?int $overflow,int $offset,int $limit):array{
        $rows=$this->run('SELECT article_id,feed_id,category_id,published_at,ingested_at FROM batch_articles WHERE batch_id=?
            ORDER BY position LIMIT ? OFFSET ?',[$id,$limit,$offset])->fetchAll();
        foreach($rows as &$row)$row['ingested_at']=gmdate(DATE_ATOM,(int)$row['ingested_at']);
        unset($row);
        return ['batch_id'=>$id,'window_start'=>gmdate(DATE_ATOM,$start),'window_end'=>gmdate(DATE_ATOM,$end),
            'article_count'=>$count,'articles'=>$rows,'next_cursor'=>$offset+count($rows)<$count?(string)($offset+count($rows)):null,
            'last_overflow_at'=>$overflow===null?null:gmdate(DATE_ATOM,$overflow)];
    }

    public function getBatch(Principal $p,string $id,?string $cursor):array{
        $p->require(Scopes::EVENTS);
        if($cursor!==null&&!preg_match('/^(?:0|[1-9][0-9]{0,8})$/D',$cursor))throw new \InvalidArgumentException('Invalid batch cursor.');
        $now=time();
        $batch=$this->run('SELECT x.*,s.username,s.grant_id,s.expires_at FROM batches x JOIN subscriptions s ON s.id=x.subscription_id
            WHERE x.id=? AND s.username=? AND s.grant_id=? AND (x.acknowledged_at IS NULL OR x.acknowledged_at>=?)',
            [$id,$p->user,$p->grant,$now-172800])->fetch();
        if($batch===false||!$this->active($batch,$now))throw new \DomainException('Batch unavailable.');
        return $this->batchPayload($id,(int)$batch['window_start'],(int)$batch['window_end'],(int)$batch['article_count'],
            $batch['last_overflow_at']===null?null:(int)$batch['last_overflow_at'],(int)$cursor,100);
    }

    public function configureBatch(Principal $p,string $id,?bool $paused,?BatchSchedule $schedule,int $now):array{
        $p->require(Scopes::EVENTS);
        return $this->transaction(function()use($p,$id,$paused,$schedule,$now){
            $batch=$this->run('SELECT s.*,b.schedule,b.window_start,b.window_end,b.paused,b.pending_count,b.last_overflow_at FROM subscriptions s
                JOIN batch_subscriptions b ON s.id=b.subscription_id WHERE s.id=? AND s.username=? AND s.grant_id=?',
                [$id,$p->user,$p->grant])->fetch();
            if($batch===false||!$this->active($batch,$now))throw new \DomainException('Batch subscription unavailable.');
            $stored=BatchSchedule::parse(json_decode($batch['schedule'],true,flags:JSON_THROW_ON_ERROR));
            $end=(int)$batch['window_end'];
            if($schedule!==null&&$schedule->options()!==$stored->options()){
                $stored=$schedule;
                $end=$schedule->next($now);
            }
            $isPaused=$paused??(bool)$batch['paused'];
            $this->run('UPDATE batch_subscriptions SET schedule=?,window_end=?,paused=? WHERE subscription_id=?',
                [json_encode($stored->options(),JSON_THROW_ON_ERROR),$end,$isPaused?1:0,$id]);
            return ['subscription_id'=>$id,'paused'=>$isPaused,'next_window_end'=>gmdate(DATE_ATOM,$end),
                'pending_count'=>(int)$batch['pending_count'],'pending_limit'=>self::BATCH_PENDING_LIMIT,
                'last_overflow_at'=>$batch['last_overflow_at']===null?null:gmdate(DATE_ATOM,(int)$batch['last_overflow_at'])]+$stored->options();
        });
    }

    public function history(string $user):array{
        $since=time()-172800;
        $summary=$this->run('SELECT state,count(*) AS count FROM delivery_history WHERE username=? AND updated_at>=? GROUP BY state',[$user,$since])->fetchAll();
        $recent=$this->run('SELECT subscription_id,event_id,state,created_at,queued_at,updated_at,attempted_at,attempts FROM delivery_history WHERE username=? AND updated_at>=? ORDER BY updated_at DESC,rowid DESC LIMIT 50',[$user,$since])->fetchAll();
        return ['summary'=>$summary,'recent'=>$recent];
    }
}
