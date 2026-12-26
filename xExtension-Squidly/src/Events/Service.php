<?php
declare(strict_types=1);
namespace Squidly\Events;
use Squidly\Auth\{Principal,Scopes};
use Squidly\App;
use Squidly\Reader\Content;
use Psr\Http\Message\{ServerRequestInterface,ResponseInterface};

final class Service {
    public function __construct(private readonly Outbox $outbox,private readonly Delivery $delivery){}
    public static function hosts():array{
        $raw=getenv('SQUIDLY_EVENT_CALLBACK_HOSTS');
        if(!is_string($raw)){
            try{$raw=\Squidly\Settings::persisted(rtrim(DATA_PATH,'/').'/squidly')['event_callback_hosts']??'';}
            catch(\Throwable){return [];}
        }
        if(!is_string($raw))return [];
        return array_values(array_filter(array_map(static fn($h)=>strtolower(trim($h)),explode(',',$raw)),static fn($h)=>preg_match('/^[a-z0-9][a-z0-9.-]+[a-z0-9]$/D',$h)===1));
    }
    public static function available():bool{
        return self::hosts()!==[]&&defined('Minz_HookType::FeedsAfterActualize')&&extension_loaded('curl');
    }
    public static function batchesEnabled():bool{
        return getenv('SQUIDLY_BATCH_EVENTS')==='1';
    }
    public static function local():self{return new self(new Outbox(App::settings()->dataDir,App::store()),new Webhook(self::hosts()));}
    public static function catalogue():array{
        $events=[['name'=>'article.created','description'=>'A new article committed to your FreshRSS account.','delivery'=>['webhook'],
            'inputSchema'=>['type'=>'object','properties'=>['feed_id'=>['type'=>'integer','minimum'=>1],'category_id'=>['type'=>'integer','minimum'=>1]],'additionalProperties'=>false],
            'payloadSchema'=>['type'=>'object','properties'=>['article_id'=>['type'=>'string'],'feed_id'=>['type'=>'integer'],'category_id'=>['type'=>'integer'],'title'=>['type'=>'string']],
                'required'=>['article_id','feed_id','category_id','title'],'additionalProperties'=>false]]];
        if(self::batchesEnabled()){
            $ids=['type'=>'array','items'=>['type'=>'integer','minimum'=>1],'maxItems'=>50,'uniqueItems'=>true];
            $time=['type'=>'string','format'=>'date-time'];
            $fields=['article_id'=>['type'=>'string'],'feed_id'=>['type'=>'integer'],'category_id'=>['type'=>'integer'],
                'published_at'=>['type'=>['string','null']],'ingested_at'=>$time];
            $payload=['batch_id'=>['type'=>'string'],'window_start'=>$time,'window_end'=>$time,
                'article_count'=>['type'=>'integer'],'articles'=>['type'=>'array','items'=>['type'=>'object','properties'=>$fields,
                    'required'=>array_keys($fields),'additionalProperties'=>false]],
                'next_cursor'=>['type'=>['string','null']],'last_overflow_at'=>['type'=>['string','null']]];
            $events[]=['name'=>'article.batch','description'=>'A scheduled digest of matching new articles. Use get_event_batch to page through all metadata.',
                'delivery'=>['webhook'],'inputSchema'=>['type'=>'object','properties'=>[
                    'feed_id'=>['type'=>'integer','minimum'=>1],'category_id'=>['type'=>'integer','minimum'=>1],
                    'feed_ids'=>$ids,'category_ids'=>$ids,'cadence'=>['type'=>'string','enum'=>['daily','interval']],
                    'interval_minutes'=>['type'=>'integer','minimum'=>1,'maximum'=>10080],
                    'local_time'=>['type'=>'string','pattern'=>'^(?:[01][0-9]|2[0-3]):[0-5][0-9]$'],'timezone'=>['type'=>'string']],
                    'additionalProperties'=>false],
                'payloadSchema'=>['type'=>'object','properties'=>$payload,'required'=>array_keys($payload),'additionalProperties'=>false]];
        }
        return ['events'=>$events];
    }
    public function subscription(Principal $p,array $params,bool $remove):array|object{
        $p->require(Scopes::EVENTS);
        $name=$params['name']??null;
        $batch=$name==='article.batch'&&($remove||self::batchesEnabled());
        if((!$batch&&$name!=='article.created')||!is_array($params['arguments']??null)||!is_array($params['delivery']??null))
            throw new \InvalidArgumentException('Invalid event subscription.');
        $a=$params['arguments'];$d=$params['delivery'];
        $keys=$batch?['feed_id','category_id','feed_ids','category_ids','cadence','interval_minutes','local_time','timezone']:['feed_id','category_id'];
        if(array_diff(array_keys($a),$keys)!==[]||(!$batch&&isset($a['feed_id'],$a['category_id']))
            ||($d['mode']??null)!=='webhook'||!is_string($d['url']??null)||strlen($d['url'])>2048
            ||($params['cursor']??null)!==null)throw new \InvalidArgumentException('Unsupported subscription filter or delivery.');
        $feed=$a['feed_id']??null;$category=$a['category_id']??null;
        foreach([$feed,$category] as $value)if($value!==null&&(!is_int($value)||$value<1))throw new \InvalidArgumentException('Use an owned feed or category ID.');
        if(!App::activeUser($p->user))throw new \DomainException('Account unavailable.');
        // Unsubscription is allowed even if the originally monitored feed/category has been deleted.
        $filters=null;$schedule=null;
        if($batch){
            $filters=[self::filterIds($a['feed_ids']??[],$feed),self::filterIds($a['category_ids']??[],$category)];
            if($filters===[[],[]])throw new \InvalidArgumentException('Choose at least one feed or category for a batch.');
            if(!$remove&&array_intersect_key($a,array_flip(['cadence','local_time','timezone','interval_minutes']))!==[]){
                $schedule=BatchSchedule::parse($a);
            }
            $feed=$category=null;
        }
        $id=Outbox::id($p,$d['url'],$feed,$category,$filters);
        if($remove){$this->outbox->forget($p,$id);return (object)[];}
        if($feed!==null&&\FreshRSS_Factory::createFeedDao($p->user)->searchById($feed)===null)throw new \DomainException('Feed not found.');
        if($category!==null&&\FreshRSS_Factory::createCategoryDao($p->user)->searchById($category)===null)throw new \DomainException('Category not found.');
        foreach($filters[0]??[] as $idForFeed){
            if(\FreshRSS_Factory::createFeedDao($p->user)->searchById($idForFeed)===null)throw new \DomainException('Feed not found.');
        }
        foreach($filters[1]??[] as $idForCategory){
            if(\FreshRSS_Factory::createCategoryDao($p->user)->searchById($idForCategory)===null)throw new \DomainException('Category not found.');
        }
        if(!is_string($d['secret']??null))throw new \InvalidArgumentException('Webhook verification secret required.');
        Webhook::realSecret($d['secret']);
        $cap=$batch?2592000000:86400000;
        $ttl=$params['ttlMs']??($batch?604800000:86400000);
        if(!is_int($ttl)||$ttl<60000)throw new \InvalidArgumentException('Invalid subscription lifetime.');
        $expires=time()+intdiv(min($ttl,$cap),1000);
        $cached=$this->outbox->verified($p,$d['url'],$d['secret'],$feed,$category,time(),$filters);
        if(!$cached){
        $challenge=bin2hex(random_bytes(24));$challengeId='verify_'.bin2hex(random_bytes(16));
        $body=json_encode(['type'=>'verification','challenge'=>$challenge],JSON_THROW_ON_ERROR);
        // No event metadata is sent until the exact signed challenge is echoed by the approved receiver.
        try{$r=$this->delivery->post($d['url'],Webhook::headers($challengeId,$id,$body,$d['secret'],time()),$body);}
        catch(\Throwable $e){
            // Hostname only; never log callback path, secret, challenge or article data.
            $host=parse_url($d['url'],PHP_URL_HOST);
            $host=is_string($host)&&strlen($host)<254&&preg_match('/^[a-zA-Z0-9.-]+$/D',$host)?$host:'(invalid)';
            $reason=$e instanceof \DomainException?'destination_policy':'network_failure';
            error_log('Squidly callback verification rejected: '.$reason.' host='.$host);
            throw new CallbackError();
        }
        $returned=json_decode($r['body'],true);
        if($r['status']<200||$r['status']>=300||!is_array($returned)||!is_string($returned['challenge']??null)
            ||!hash_equals($challenge,$returned['challenge'])){
            error_log('Squidly callback verification response rejected: HTTP '.(int)$r['status']);
            throw new CallbackError();
        }
        }
        $id=$this->outbox->upsert($p,$d['url'],$d['secret'],$feed,$category,$expires,(int)(microtime(true)*1000000),!$cached,$filters,$schedule);
        return ['id'=>$id,'refreshBefore'=>gmdate(DATE_ATOM,$expires),'cursor'=>null,'truncated'=>false];
    }
    private static function filterIds(mixed $ids,?int $single):array{
        if(!is_array($ids)||!array_is_list($ids)||count($ids)>50)throw new \InvalidArgumentException('Provide at most 50 IDs per filter.');
        if($single!==null)$ids[]=$single;
        foreach($ids as $id)if(!is_int($id)||$id<1)throw new \InvalidArgumentException('Use positive integer filter IDs.');
        $ids=array_values(array_unique($ids));
        if(count($ids)>50)throw new \InvalidArgumentException('Provide at most 50 IDs per filter.');
        sort($ids,SORT_NUMERIC);
        return $ids;
    }

    public function getBatch(Principal $p,string $id,?string $cursor):array{
        return $this->outbox->getBatch($p,$id,$cursor);
    }

    public function configureBatch(Principal $p,string $id,?bool $paused,array $options):array{
        $schedule=array_filter($options,static fn($v)=>$v!==null);
        return $this->outbox->configureBatch($p,$id,$paused,$schedule===[]?null:BatchSchedule::parse($schedule),time());
    }

    public function processBatches():void{
        $now=time();
        $this->outbox->prune($now);
        foreach($this->outbox->batchUsers($now) as $user){
            try{
                if(!App::activeRefreshUser($user))continue;
                $this->collectCommitted($user,wholeQueue:true);
                $this->outbox->materializeBatches($user,time());
                $this->outbox->process($user,$this->delivery,batchOnly:true);
            }catch(\Throwable){
                \Minz_Log::warning('Squidly batch processing could not finish for this account.');
            }
        }
    }

    public static function response(Principal $principal,ServerRequestInterface $r,array $rpc):ResponseInterface{
        $id=$rpc['id']??null;$method=$rpc['method']??null;$version=$r->getHeaderLine('MCP-Protocol-Version');
        $error=static fn(int $code,string $message,int $status=200,array $data=[])=>App::json(['jsonrpc'=>'2.0','id'=>$id,'error'=>['code'=>$code,'message'=>$message]+($data===[]?[]:['data'=>$data])],$status);
        if(!is_int($id)&&!is_string($id))return $error(-32600,'Invalid event request',400);
        if(($rpc['jsonrpc']??null)!=='2.0'||$r->getMethod()!=='POST'||!is_array($rpc['params']??[]))return $error(-32600,'Invalid event request',400);
        if(!in_array($version,['','2025-03-26','2025-06-18','2025-11-25','2026-07-28'],true))return $error(-32602,'Unsupported protocol version',400);
        $params=$rpc['params']??[];
        if($version==='2026-07-28' && ($r->getHeaderLine('Mcp-Method')!==$method||($params['_meta']['io.modelcontextprotocol/protocolVersion']??null)!==$version||!is_array($params['_meta']['io.modelcontextprotocol/clientCapabilities']??null))){error_log('Squidly event request rejected: protocol metadata mismatch');return $error(-32602,'Protocol metadata mismatch',400);}
        if(!self::available()||!Scopes::permit($principal->scopes,Scopes::EVENTS))return $error(-32601,'Events are not available to this connection',404);
        try{
            $self=self::local();
            $result=match($method){
                'events/list'=>self::catalogue(),
                'events/subscribe'=>$self->subscription($principal,$params,false),
                'events/unsubscribe'=>$self->subscription($principal,$params,true),
                default=>throw new \InvalidArgumentException('Unknown event method.')
            };
            if($version==='2026-07-28')$result=(array)$result+['resultType'=>'complete','_meta'=>['io.modelcontextprotocol/serverInfo'=>['name'=>'Squidly','version'=>'0.0.1-dev']]];
            return App::json(['jsonrpc'=>'2.0','id'=>$id,'result'=>$result]);
        }catch(CallbackError $e){return $error(-32015,'Callback verification failed',400,['reason'=>'challenge_failed']);}
        catch(\DomainException|\InvalidArgumentException $e){error_log('Squidly event request rejected: invalid subscription parameters');return $error(-32602,$e->getMessage(),400);}
        catch(\Throwable){return $error(-32603,'Event request could not be completed',500);}
    }

    public static function beforeInsert(\FreshRSS_Entry $entry):?\FreshRSS_Entry{
        if(self::available()&&$entry->isUpdated()===false){
            try{
                $username=\Minz_User::name();
                if(is_string($username)&&$username!==\Minz_User::INTERNAL_USER){
                    $self=self::local();$self->outbox->stage($username,$entry->id(),$entry->feedId(),$entry->guid(),(int)(microtime(true)*1000000));
                }
            }catch(\Throwable){\Minz_Log::warning('Squidly could not stage a new article event.');}
        }
        return $entry;
    }
    public static function afterRefresh(array $feeds,int $count):void{
        if(!self::available())return;
        try{
            $user=\Minz_User::name();if(!is_string($user)||$user===\Minz_User::INTERNAL_USER||!App::activeRefreshUser($user))return;
            $result=self::local()->flushCommitted($user);
            if($result['failed']>0)\Minz_Log::warning('Squidly: '.$result['failed'].' event deliveries failed; see connected apps.');
        }catch(\Throwable){\Minz_Log::warning('Squidly event processing could not finish. FreshRSS refresh remains independent.');}
    }

    public function flushCommitted(string $user):array{
        $this->collectCommitted($user);
        return $this->outbox->process($user,$this->delivery,batchOnly:false);
    }

    private function collectCommitted(string $user,bool $wholeQueue=false):void{
        $entries=\FreshRSS_Factory::createEntryDao($user);$feedDao=\FreshRSS_Factory::createFeedDao($user);
        foreach($this->outbox->candidates($user,$wholeQueue) as $candidate){
            // FreshRSS ranks temporary IDs again when committing a batch.
            $entry=$entries->searchByGuid((int)$candidate['feed'],$candidate['guid']);
            if($entry===null)continue; // not committed, or later removed; TTL bounds retention.
            $f=$feedDao->searchById($entry->feedId());if($f===null)continue;
            $published=$entry->explicitDate();
            $this->outbox->enqueue($candidate,$f->categoryId(),Content::text($entry->title(true),500),time(),$entry->id(),
                $published===null?null:gmdate(DATE_ATOM,$published));
        }
    }
}
