<?php
declare(strict_types=1);

use Squidly\App;
use Squidly\Auth\Scopes;
use Nyholm\Psr7\ServerRequest;

final class FreshExtension_squidly_Controller extends FreshRSS_ActionController {
    private function loggedIn(): bool {
        // FreshRSS "none" authentication/anonymous browsing is not proof of account identity.
        return FreshRSS_Auth::accessNeedsLogin() && FreshRSS_Auth::hasAccess() && Minz_User::name()!==Minz_User::INTERNAL_USER;
    }
    private static function page(string $title,string $html,int $status=200,string $callbackOrigin=''): never {
        http_response_code($status);
        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'; form-action 'self'".($callbackOrigin!==''?' '.$callbackOrigin:''));
        header('X-Frame-Options: DENY');
        echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>'.App::e($title).'</title><style>body{max-width:42rem;margin:8vh auto;padding:1.5rem;font:1.1rem system-ui,sans-serif;color:#18232b;background:#f4f7fb}h1{font-size:1.8rem}main{background:white;padding:2rem;border-radius:12px}button{font:inherit;padding:.6rem 1rem;margin:.35rem;border-radius:.35rem;cursor:pointer}li{margin:.6rem 0}a{color:#07579d}code{overflow-wrap:anywhere}</style><main><h1>'.App::e($title).'</h1>'.$html.'</main>';
        exit;
    }
    private function formToken(): string {return '<input type="hidden" name="_csrf" value="'.App::e(FreshRSS_Auth::csrfToken()).'">';}
    public function authorizeAction(): void {
        try {
            $settings=App::settings();
            if(Minz_Request::isPost()){
                if(!$this->loggedIn()||!FreshRSS_Auth::isCsrfOk())self::page('Authorization refused','The session or request confirmation expired.',403);
                $nonce=is_string($_POST['nonce']??null)?$_POST['nonce']:'';
                // Consume a single selected consent atomically. Multiple browser tabs
                // may hold different pending requests; only the displayed nonce applies.
                if(!Minz_Session::lock())self::page('Authorization expired','Return to your assistant and reconnect.',400);
                $all=Minz_Session::paramArray('squidly_oauth_requests');
                $pending=$all[$nonce]??null;
                $valid=is_array($pending)&&isset($pending['user'],$pending['expires'],$pending['query'])
                    &&$pending['user']===Minz_User::name()&&(int)$pending['expires']>=time()&&is_array($pending['query']);
                $already=$valid&&($pending['used']??null)==='yes';
                if($valid&&!$already){$all[$nonce]['used']='yes';Minz_Session::_param('squidly_oauth_requests',$all);}
                Minz_Session::unlock();
                if($already)self::page('Authorization already sent','Return to your assistant. If it did not connect, start a new authorization.',409);
                if(!$valid)self::page('Authorization expired','Return to your assistant and reconnect.',400);
                $oauth=App::oauth();
                $a=$oauth->authorization((new ServerRequest('GET',$settings->authorize))->withQueryParams($pending['query']));
                $result=$oauth->complete($a,Minz_User::name(),($_POST['decision']??'')==='allow');
                // A consent form is POST; 303 explicitly changes the callback navigation to GET.
                if($result->hasHeader('Location'))$result=$result->withStatus(303);
                App::emit($result);
            }
            $query=[];
            foreach(['response_type','client_id','redirect_uri','scope','state','code_challenge','code_challenge_method','resource'] as $name){
                if(is_string($_GET[$name]??null))$query[$name]=$_GET[$name];
            }
            $authorization=App::oauth()->authorization((new ServerRequest('GET',$settings->authorize))->withQueryParams($query));
            if(!$this->loggedIn()){
                if(!FreshRSS_Auth::accessNeedsLogin())self::page('FreshRSS login required','Squidly cannot grant access on an unauthenticated instance.',403);
                Minz_Request::forward(['c'=>'auth','a'=>'login','params'=>['original_request'=>Minz_Url::serialize(['c'=>'squidly','a'=>'authorize','params'=>$query])]],true);
                exit;
            }
            if(!Minz_Session::lock())self::page('Authorization expired','Return to your assistant and reconnect.',400);
            $all=Minz_Session::paramArray('squidly_oauth_requests');
            $all=array_filter($all,static fn($v)=>is_array($v)&&(int)($v['expires']??0)>=time());
            $nonce=null;
            foreach($all as $id=>$v){
                if(($v['user']??null)===Minz_User::name()&&($v['query']??null)===$query){
                    if(($v['used']??null)==='yes'){Minz_Session::unlock();self::page('Authorization already sent','Return to your assistant. If it did not connect, start a new authorization.',409);}
                    $nonce=$id;break;
                }
            }
            if($nonce===null){
                if(count($all)>=8)$all=array_slice($all,-7,null,true);
                $nonce=bin2hex(random_bytes(24));
                $all[$nonce]=['user'=>Minz_User::name(),'expires'=>(string)(time()+300),'query'=>$query];
            }
            Minz_Session::_param('squidly_oauth_requests',$all);
            Minz_Session::unlock();
            // Safari/Chromium may apply form-action CSP to redirects following a
            // POST. The callback has already passed strict OAuth validation.
            $callback=parse_url($query['redirect_uri']);
            $callbackOrigin=$callback['scheme'].'://'.$callback['host'].(isset($callback['port'])?':'.$callback['port']:'');
            $descriptions=[Scopes::READ=>'Read your subscriptions and saved articles',Scopes::ORGANIZE=>'Change your reading state, favorites and article labels',Scopes::SUBSCRIPTIONS=>'Manage your feeds, categories and labels',Scopes::EVENTS=>'Receive new-article notifications from your chosen feeds'];
            $items='';
            foreach($authorization->getScopes() as $scope)$items.='<li>'.App::e($descriptions[$scope->getIdentifier()]??'Unknown permission').'</li>';
            self::page('Connect to Squidly','<p><strong>'.App::e($authorization->getClient()->getName()).'</strong> asks to access your FreshRSS account <strong>'.App::e(Minz_User::name()).'</strong>:</p><ul>'.$items.'</ul><p>Review these permissions. You can revoke access under Squidly connected apps.</p><form method="post" action="'.App::e($settings->authorize).'">'.$this->formToken().'<input type="hidden" name="nonce" value="'.App::e($nonce).'"><button name="decision" value="allow">Allow</button><button name="decision" value="deny">Deny</button></form>',200,$callbackOrigin);
        } catch(Throwable){self::page('Authorization failed','Check that the connection is configured correctly and try again.',400);}
    }
    private static function deliveryHistory(string $directory, \Squidly\Auth\Store $store, string $user): string {
        if (!is_file($directory.'/events.sqlite')) return '';
        $history=(new \Squidly\Events\Outbox($directory,$store))->history($user);
        $labels=['queued'=>'Queued','attempted'=>'Attempted','retry'=>'Waiting to retry',
            'acknowledged'=>'HTTP acknowledged','exhausted'=>'Delivery ended','expired'=>'Expired','canceled'=>'Canceled'];
        $summary='';
        foreach($history['summary'] as $row){
            $summary.='<li>'.App::e($labels[$row['state']]).': '.(int)$row['count'].'</li>';
        }
        $rows='';
        foreach($history['recent'] as $row){
            $attempted=$row['attempted_at']===null?'':gmdate(DATE_ATOM,(int)$row['attempted_at']);
            $rows.='<tr><td><code>'.App::e($row['event_id']).'</code></td><td><code>'.App::e($row['subscription_id']).'</code></td>'
                .'<td>'.App::e($labels[$row['state']]).'</td><td>'.(int)$row['attempts'].'</td>'
                .'<td>'.gmdate(DATE_ATOM,(int)$row['created_at']).'</td><td>'.gmdate(DATE_ATOM,(int)$row['queued_at']).'</td>'
                .'<td>'.$attempted.'</td><td>'.gmdate(DATE_ATOM,(int)$row['updated_at']).'</td></tr>';
        }
        $details=$rows===''?'<p>No recent deliveries.</p>':'<ul>'.$summary.'</ul><div style="overflow:auto"><table>'
            .'<caption>Latest delivery records in UTC</caption><thead><tr><th>Event</th><th>Subscription</th><th>Status</th><th>Attempts</th>'
            .'<th>Observed</th><th>Queued</th><th>Last attempt</th><th>Updated</th></tr></thead><tbody>'.$rows.'</tbody></table></div>';
        return '<h2>Event delivery history</h2><p>HTTP acknowledgment records the receiver response. Assistant invocation is measured separately.</p>'.$details;
    }
    public function accountAction(): void {
        if(!$this->loggedIn())self::page('Login required','Sign in to FreshRSS first.',403);
        try {
            $store=App::store();$settings=App::settings();
            $account=$settings->base.'/i/?c=squidly&a=account';
            if(Minz_Request::isPost()){
                if(!FreshRSS_Auth::isCsrfOk()||!is_string($_POST['grant']??null))self::page('Request refused','Refresh this page before trying again.',403);
                $store->revokeGrant(Minz_User::name(),$_POST['grant']);
                header('Location: '.$account,true,303);exit;
            }
            $items='';
            foreach($store->listGrants(Minz_User::name()) as $g){
                $renewal=$g['renewed_at']===null
                    ? '<p>No OAuth renewal recorded yet.</p>'
                    : '<p>Last successful OAuth renewal: <time>'.gmdate(DATE_ATOM,(int)$g['renewed_at']).'</time></p>';
                $items.='<li><strong>'.App::e($g['client_name']).'</strong> · '.App::e($g['scopes']).$renewal.'<form method="post" action="'.App::e($account).'">'.$this->formToken().'<input name="grant" type="hidden" value="'.App::e($g['id']).'"><button>Revoke access</button></form></li>';
            }
            self::page('Squidly connected apps','<p>Use this MCP server URL in your assistant:</p><p><code>'.App::e($settings->resource).'</code></p><p>Only the apps you explicitly permit get access to this account.</p>'.($items===''?'<p>No connected apps.</p>':'<ul>'.$items.'</ul>').self::deliveryHistory($settings->dataDir,$store,Minz_User::name()));
        }catch(Throwable){self::page('Squidly unavailable','Ask the server administrator to finish Squidly setup.',503);}
    }
}
