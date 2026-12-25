<?php
declare(strict_types=1);
namespace Squidly\Reader;

use Squidly\Auth\{Principal,Scopes};

final class Reader {
    public function __construct(private readonly Principal $principal) {
        // Authenticated identity is selected server-side, never by a tool argument.
        if (!\FreshRSS_UserDAO::exists($principal->user) || $principal->user===\Minz_User::INTERNAL_USER) {
            throw new \DomainException('Account unavailable.');
        }
        \FreshRSS_Context::initUser($principal->user);
        if (!\FreshRSS_Context::hasUserConf() || !\FreshRSS_Context::userConf()->enabled
            || !\FreshRSS_Context::systemConf()->api_enabled || \Minz_User::name()!==$principal->user) {
            throw new \DomainException('Account unavailable.');
        }
    }
    private function entries(): \FreshRSS_EntryDAO { return \FreshRSS_Factory::createEntryDao($this->principal->user); }
    private function feeds(): \FreshRSS_FeedDAO { return \FreshRSS_Factory::createFeedDao($this->principal->user); }
    private function cats(): \FreshRSS_CategoryDAO { return \FreshRSS_Factory::createCategoryDao($this->principal->user); }
    private function tags(): \FreshRSS_TagDAO { return \FreshRSS_Factory::createTagDao($this->principal->user); }
    private static function limit(int $limit): int { if($limit<1||$limit>100)throw new \InvalidArgumentException('Page must contain 1–100 items.');return $limit;}
    private static function id(string $id): string { if(!preg_match('/^[1-9][0-9]{0,19}$/D',$id))throw new \InvalidArgumentException('Invalid article ID.');return $id;}
    private static function offset(int $offset): int { if($offset<0||$offset>100000)throw new \InvalidArgumentException('Invalid page offset.');return $offset;}
    private static function article(\FreshRSS_Entry $e,bool $content=false,int $maxChars=18000): array {
        $a=['id'=>$e->id(),'feed_id'=>$e->feedId(),'title'=>Content::text($e->title(true),1000),
            'source_url'=>Content::link($e->link(true)),'published_at'=>$e->machineReadableDate(),
            'read'=>$e->isRead()===true,'starred'=>$e->isFavorite()===true];
        if ($content) {
            $text=Content::text($e->originalContent(),$maxChars+1);
            $a['text']=mb_substr($text,0,$maxChars,'UTF-8');$a['truncated']=mb_strlen($text,'UTF-8')>$maxChars;
        }
        return $a;
    }

    public function listFeeds(int $limit=50,int $offset=0,?int $category=null): array {
        $this->principal->require(Scopes::READ);
        $limit=self::limit($limit);$offset=self::offset($offset);
        if($category!==null&&$this->cats()->searchById($category)===null)throw new \DomainException('Category not found.');
        $rows=$category===null?$this->feeds()->listFeeds():$this->feeds()->listByCategory($category,null,null);
        $rows=array_values($rows);$page=array_slice($rows,$offset,$limit);
        return ['feeds'=>array_map(static fn(\FreshRSS_Feed $f)=>[
            'id'=>$f->id(),'name'=>Content::text($f->name(true),500),'category_id'=>$f->categoryId(),
            'unread'=>$f->nbNotRead(),'entries'=>$f->nbEntries(),'has_error'=>$f->inError(),
        ],$page),'next_offset'=>$offset+$limit<count($rows)?$offset+$limit:null];
    }
    public function listCategories(int $limit=50,int $offset=0): array {
        $this->principal->require(Scopes::READ);
        $limit=self::limit($limit);$offset=self::offset($offset);
        $all=array_values($this->cats()->listCategories(false));$page=array_slice($all,$offset,$limit);
        return ['categories'=>array_map(static fn(\FreshRSS_Category $c)=>['id'=>$c->id(),'name'=>Content::text($c->name(),500)],$page),
            'next_offset'=>$offset+$limit<count($all)?$offset+$limit:null];
    }
    public function listLabels(int $limit=50,int $offset=0): array {
        $this->principal->require(Scopes::READ);
        $limit=self::limit($limit);$offset=self::offset($offset);
        $all=array_values($this->tags()->listTags(true));$page=array_slice($all,$offset,$limit);
        return ['labels'=>array_map(static fn(\FreshRSS_Tag $t)=>['id'=>$t->id(),'name'=>Content::text($t->name(),500)],$page),
            'next_offset'=>$offset+$limit<count($all)?$offset+$limit:null];
    }
    public function search(string $query='',bool $unread=false,bool $starred=false,?int $feed=null,?int $category=null,?int $label=null,int $limit=20,?string $continuation=null): array {
        $this->principal->require(Scopes::READ);
        if(strlen($query)>1000||array_sum(array_map(static fn($x)=>$x!==null?1:0,[$feed,$category,$label]))>1)throw new \InvalidArgumentException('Use one optional feed, category or label filter and a bounded search.');
        $limit=self::limit($limit);$cursor=$continuation===null?'0':self::id($continuation);
        $where='A';$id=0;
        if($feed!==null){if($this->feeds()->searchById($feed)===null)throw new \DomainException('Feed not found.');$where='f';$id=$feed;}
        if($category!==null){if($this->cats()->searchById($category)===null)throw new \DomainException('Category not found.');$where='c';$id=$category;}
        if($label!==null){if($this->tags()->searchById($label)===null)throw new \DomainException('Label not found.');$where='t';$id=$label;}
        $state=$unread?\FreshRSS_Entry::STATE_NOT_READ:\FreshRSS_Entry::STATE_ALL;
        if($starred)$state|=\FreshRSS_Entry::STATE_FAVORITE;
        $filter=$query===''?null:new \FreshRSS_BooleanSearch($query,allowUserQueries:false,expandUserQueries:false);
        $out=[];$more=false;
        foreach($this->entries()->listWhere($where,$id,$state,$filter,sort:'id',order:'DESC',continuation_id:$cursor,limit:$limit+1) as $entry){
            if(count($out)===$limit){$more=true;break;}
            $out[]=self::article($entry);
        }
        return ['articles'=>$out,'next_cursor'=>$more?$out[array_key_last($out)]['id']:null];
    }
    public function getArticle(string $id,int $max_chars=18000): array {
        $this->principal->require(Scopes::READ);
        if($max_chars<100||$max_chars>40000)throw new \InvalidArgumentException('Invalid article excerpt length.');
        $e=$this->entries()->searchById(self::id($id));
        if($e===null)throw new \DomainException('Article not found.');
        $result=self::article($e,true,$max_chars);
        $result['labels']=array_values(array_map(static fn(array $t)=>['id'=>$t['id'],'name'=>Content::text($t['name'],500)],array_filter($this->tags()->getTagsForEntry($id),static fn(array $t)=>$t['checked']===true)));
        return $result;
    }
    public function setRead(string $id,bool $read): array {
        $this->principal->require(Scopes::ORGANIZE);
        $e=$this->entries()->searchById(self::id($id));if($e===null)throw new \DomainException('Article not found.');
        if(($e->isRead()===true)!==$read && $this->entries()->markRead($id,$read)===false)throw new \RuntimeException('Unable to update reading state.');
        return ['id'=>$id,'read'=>$this->entries()->searchById($id)?->isRead()===true];
    }
    public function setStar(string $id,bool $starred): array {
        $this->principal->require(Scopes::ORGANIZE);
        $e=$this->entries()->searchById(self::id($id));if($e===null)throw new \DomainException('Article not found.');
        if(($e->isFavorite()===true)!==$starred && $this->entries()->markFavorite($id,$starred)===false)throw new \RuntimeException('Unable to update favorite state.');
        return ['id'=>$id,'starred'=>$this->entries()->searchById($id)?->isFavorite()===true];
    }
    public function setLabel(string $id,int $label,bool $attached): array {
        $this->principal->require(Scopes::ORGANIZE);
        if($this->entries()->searchById(self::id($id))===null||$this->tags()->searchById($label)===null)throw new \DomainException('Article or label not found.');
        if(!$this->tags()->tagEntry($label,$id,$attached))throw new \RuntimeException('Unable to update label.');
        $actual=false;foreach($this->tags()->getTagsForEntry($id) as $t){if($t['id']===$label)$actual=$t['checked'];}
        return ['id'=>$id,'label_id'=>$label,'attached'=>$actual];
    }

    private static function name(string $name): string {
        $v=trim($name);
        if($v===''||mb_strlen($v,'UTF-8')>200||preg_match('/[\x00-\x1f\x7f]/',$v))throw new \InvalidArgumentException('Provide a nonempty, concise name.');
        return $v;
    }
    private function ownedFeed(int $id): \FreshRSS_Feed {
        $f=$this->feeds()->searchById($id);if($f===null)throw new \DomainException('Feed not found.');return $f;
    }
    public function subscribe(string $url,?int $category=null,string $name=''): array {
        $this->principal->require(Scopes::SUBSCRIPTIONS);
        $valid=Content::link($url);
        if($valid===null||strlen($url)>2048||parse_url($url,PHP_URL_FRAGMENT)!==null)
            throw new \InvalidArgumentException('Provide a public feed URL without credentials or token parameters.');
        if($category!==null&&$this->cats()->searchById($category)===null)throw new \DomainException('Category not found.');
        // For agent-originated network requests, require FreshRSS native public-only default.
        // Never inherit an administrator's private-network exception for an agent-chosen URL.
        $allow=getenv('INTERNAL_HOST_ALLOWLIST');
        if((is_string($allow)&&trim($allow)!=='')||!empty(\FreshRSS_Context::systemConf()->internal_host_allowlist))
            throw new \DomainException('Agent-added feeds are disabled while FreshRSS has private-network allowlist exceptions.');
        if($existing=$this->feeds()->searchByUrl($url))return ['id'=>$existing->id(),'name'=>Content::text($existing->name(true),500),'already_subscribed'=>true];
        if($name!=='')$name=self::name($name);
        $f=\FreshRSS_feed_Controller::addFeed($url,$name,$category??0);
        return ['id'=>$f->id(),'name'=>Content::text($f->name(true),500),'already_subscribed'=>false];
    }
    public function renameFeed(int $id,string $name): array {
        $this->principal->require(Scopes::SUBSCRIPTIONS);$this->ownedFeed($id);$name=self::name($name);
        if(!\FreshRSS_feed_Controller::renameFeed($id,$name))throw new \RuntimeException('Unable to rename feed.');
        return ['id'=>$id,'name'=>Content::text($this->ownedFeed($id)->name(true),500)];
    }
    public function moveFeed(int $id,int $category): array {
        $this->principal->require(Scopes::SUBSCRIPTIONS);$this->ownedFeed($id);
        if($this->cats()->searchById($category)===null)throw new \DomainException('Category not found.');
        if(!\FreshRSS_feed_Controller::moveFeed($id,$category))throw new \RuntimeException('Unable to move feed.');
        return ['id'=>$id,'category_id'=>$this->ownedFeed($id)->categoryId()];
    }
    public function unsubscribe(int $id): array {
        $this->principal->require(Scopes::SUBSCRIPTIONS);
        if($this->feeds()->searchById($id)===null)return ['id'=>$id,'subscribed'=>false];
        if(!\FreshRSS_feed_Controller::deleteFeed($id))throw new \RuntimeException('Unable to remove subscription.');
        return ['id'=>$id,'subscribed'=>$this->feeds()->searchById($id)!==null];
    }
    public function createCategory(string $name): array {
        $this->principal->require(Scopes::SUBSCRIPTIONS);$name=self::name($name);$dao=$this->cats();
        if($existing=$dao->searchByName($name))return ['id'=>$existing->id(),'name'=>$existing->name(),'created'=>false];
        $max=\FreshRSS_Context::systemConf()->limits['max_categories']??0;
        if($max>0&&$dao->count()>=$max)throw new \DomainException('Category limit reached.');
        $id=$dao->addCategory(['name'=>$name]);if(!$id)throw new \RuntimeException('Unable to add category.');
        \FreshRSS_UserDAO::touch();return ['id'=>$id,'name'=>$name,'created'=>true];
    }
    public function renameCategory(int $id,string $name): array {
        $this->principal->require(Scopes::SUBSCRIPTIONS);$name=self::name($name);$dao=$this->cats();
        $c=$dao->searchById($id);if($c===null||$c->isDefault())throw new \DomainException('Category is missing or is the default category.');
        if($dao->updateCategory($id,['name'=>$name])===false)throw new \RuntimeException('Unable to rename category.');
        \FreshRSS_UserDAO::touch();return ['id'=>$id,'name'=>$name];
    }
    public function removeCategory(int $id): array {
        $this->principal->require(Scopes::SUBSCRIPTIONS);$dao=$this->cats();$c=$dao->searchById($id);
        if($c===null)return ['id'=>$id,'exists'=>false];
        if($c->isDefault()||$dao->countFeed($id)>0)throw new \DomainException('Move feeds out of a non-default category before removing it.');
        if($dao->deleteCategory($id)===false)throw new \RuntimeException('Unable to remove category.');
        \FreshRSS_UserDAO::touch();return ['id'=>$id,'exists'=>$dao->searchById($id)!==null];
    }
    public function createLabel(string $name): array {
        $this->principal->require(Scopes::SUBSCRIPTIONS);$name=self::name($name);$dao=$this->tags();
        if($existing=$dao->searchByName($name))return ['id'=>$existing->id(),'name'=>$existing->name(),'created'=>false];
        $max=\FreshRSS_Context::systemConf()->limits['max_tags']??0;
        if($max>0&&$dao->count()>=$max)throw new \DomainException('Label limit reached.');
        $t=new \FreshRSS_Tag($name);$id=$dao->addTagObject($t);
        if(!$id)throw new \RuntimeException('Unable to add label.');
        \FreshRSS_UserDAO::touch();return ['id'=>$id,'name'=>$name,'created'=>true];
    }
    public function renameLabel(int $id,string $name): array {
        $this->principal->require(Scopes::SUBSCRIPTIONS);$name=self::name($name);$dao=$this->tags();
        if($dao->searchById($id)===null)throw new \DomainException('Label not found.');
        if($dao->updateTagName($id,$name)===false)throw new \RuntimeException('Unable to rename label.');
        \FreshRSS_UserDAO::touch();return ['id'=>$id,'name'=>$name];
    }
    public function removeLabel(int $id): array {
        $this->principal->require(Scopes::SUBSCRIPTIONS);$dao=$this->tags();
        if($dao->searchById($id)===null)return ['id'=>$id,'exists'=>false];
        if($dao->deleteTag($id)===false)throw new \RuntimeException('Unable to remove label.');
        \FreshRSS_UserDAO::touch();return ['id'=>$id,'exists'=>$dao->searchById($id)!==null];
    }
}
