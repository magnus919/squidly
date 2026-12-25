<?php
declare(strict_types=1);
namespace Squidly\Auth;

use DateInterval;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\{AuthCodeGrant,RefreshTokenGrant};
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use Nyholm\Psr7\{Response,Uri};
use Psr\Http\Message\{ResponseInterface,ServerRequestInterface};
use Squidly\Settings;
use Squidly\Auth\Entity\User;

/** OAuth protocol orchestration; maintained League library validates requests and exchanges.
 * Browser session/CSRF and consent are intentionally supplied by the FreshRSS controller, never the token API.
 */
final class OAuth {
    private readonly Repository $repo;
    private readonly AuthorizationServer $server;
    public function __construct(private readonly Settings $settings,private readonly Store $store,private readonly \Closure $activeUser) {
        $keys=KeyMaterial::load($settings->dataDir);
        $this->repo=new Repository($store,$settings->resource,$activeUser);
        $this->server=new AuthorizationServer($this->repo,$this->repo,$this->repo,$keys->privateKeyPath,$keys->encryptionKey);
        $code=new AuthCodeGrant($this->repo,$this->repo,new DateInterval('PT5M'));
        $code->setRefreshTokenTTL(new DateInterval('P14D'));
        $refresh=new RefreshTokenGrant($this->repo);
        $refresh->setRefreshTokenTTL(new DateInterval('P14D'));
        $this->server->enableGrantType($code,new DateInterval('PT30M'));
        $this->server->enableGrantType($refresh,new DateInterval('PT30M'));
        $this->server->setDefaultScope(Scopes::READ);
    }
    public function authorization(ServerRequestInterface $request): AuthorizationRequestInterface {
        $q=$request->getQueryParams();
        if (($q['resource']??null)!==$this->settings->resource) throw OAuthServerException::invalidRequest('resource');
        if (($q['response_type']??null)!=='code' || ($q['code_challenge_method']??null)!=='S256'
            || !is_string($q['code_challenge']??null) || !is_string($q['state']??null) || $q['state']===''
            || !is_string($q['redirect_uri']??null) || !is_string($q['client_id']??null)) {
            throw OAuthServerException::invalidRequest('authorization request');
        }
        $c=$this->store->client($q['client_id']);
        if ($c===null) throw OAuthServerException::invalidRequest('client_id');
        $valid=$c['id']===ChatGptClient::CODEX_ID&&$c['redirect_uri']===ChatGptClient::CODEX_REDIRECT
            ?ChatGptClient::validCodexRedirect($q['redirect_uri']):$c['redirect_uri']===$q['redirect_uri'];
        if(!$valid)throw OAuthServerException::invalidRequest('redirect_uri');
        return $this->server->validateAuthorizationRequest($request);
    }
    public function complete(AuthorizationRequestInterface $request,string $username,bool $approved): ResponseInterface {
        if (!($this->activeUser)($username)) throw OAuthServerException::accessDenied();
        $request->setUser(new User($username));
        $request->setAuthorizationApproved($approved);
        try {
            $response=$this->store->transaction(function() use ($request,$username,$approved) {
                if ($approved) {
                    $scopes=array_map(static fn($s)=>$s->getIdentifier(),$request->getScopes());
                    $id=$this->store->createGrant($username,$request->getClient()->getIdentifier(),$this->settings->resource,$scopes,time());
                    $this->repo->useConsentedGrant($id);
                }
                return $this->server->completeAuthorizationRequest($request,new Response());
            });
        } catch (OAuthServerException $e) {
            if ($approved) throw $e;
            $response=$e->generateHttpResponse(new Response());
        }
        // RFC 9207 issuer identifier on authorization responses. Preserve the library's exact redirect.
        if ($response->hasHeader('Location')) {
            $uri=new Uri($response->getHeaderLine('Location'));
            $query=$uri->getQuery();
            $uri=$uri->withQuery($query.($query===''?'':'&').'iss='.rawurlencode($this->settings->issuer));
            $response=$response->withHeader('Location',(string)$uri);
        }
        return $response->withHeader('Cache-Control','no-store')->withHeader('Referrer-Policy','no-referrer');
    }
    public function token(ServerRequestInterface $request): ResponseInterface {
        $body=$request->getParsedBody();
        if (!is_array($body) || ($body['resource']??null)!==$this->settings->resource) {
            return OAuthServerException::invalidRequest('resource')->generateHttpResponse(new Response());
        }
        try {
            return $this->store->transaction(function()use($request,$body){
                $response=$this->server->respondToAccessTokenRequest($request,new Response());
                if(($body['grant_type']??null)==='refresh_token'&&$response->getStatusCode()===200){
                    $this->repo->recordSuccessfulRefresh();
                }
                return $response;
            });
        } catch (OAuthServerException $e) {
            $replay=$this->repo->replayedGrant();
            if ($replay !== null && ($g=$this->store->grant($replay))!==null) {
                $this->store->revokeGrant($g['username'],$g['id']);
            }
            return $e->generateHttpResponse(new Response())->withHeader('Cache-Control','no-store');
        }
    }
    public function revoke(ServerRequestInterface $request): ResponseInterface {
        $b=$request->getParsedBody();
        if (!is_array($b)||!is_string($b['token']??null)||strlen($b['token'])>8192) return OAuthServerException::invalidRequest('token')->generateHttpResponse(new Response());
        $client=$b['client_id']??null;$secret=$b['client_secret']??null;
        if($request->hasHeader('Authorization')){
            if($client!==null||$secret!==null||!preg_match('/^Basic ([A-Za-z0-9+\/]+=*)$/iD',$request->getHeaderLine('Authorization'),$m))
                return OAuthServerException::invalidClient($request)->generateHttpResponse(new Response());
            $raw=base64_decode($m[1],true);
            if($raw===false||!str_contains($raw,':'))return OAuthServerException::invalidClient($request)->generateHttpResponse(new Response());
            [$client,$secret]=array_map('urldecode',explode(':',$raw,2));
        }
        if(!is_string($client)||($secret!==null&&!is_string($secret))||!$this->repo->validateClient($client,$secret,'refresh_token'))
            return OAuthServerException::invalidClient($request)->generateHttpResponse(new Response());
        $token=$b['token'];
        $row=$this->store->tokenRecord('access',$token);
        if($row===null){
            try {
                $decoded=json_decode(\Defuse\Crypto\Crypto::decrypt($token,KeyMaterial::load($this->settings->dataDir)->encryptionKey),true,flags:JSON_THROW_ON_ERROR);
                if(is_array($decoded)&&($decoded['client_id']??null)===$client&&is_string($decoded['refresh_token_id']??null))
                    $row=$this->store->tokenRecord('refresh',$decoded['refresh_token_id']);
            }catch(\Throwable){ /* Unknown or invalid token: RFC 7009 returns success. */ }
        }
        if($row!==null&&($g=$this->store->grant($row['grant_id']))!==null&&$g['client_id']===$client&&$g['resource']===$this->settings->resource)
            $this->store->revokeGrant($g['username'],$g['id']);
        return new Response(200,['Cache-Control'=>'no-store']);
    }
    public function authenticate(ServerRequestInterface $request): ?Principal {
        if (!preg_match('/^Bearer ([A-Za-z0-9_-]{32,512})$/iD',$request->getHeaderLine('Authorization'),$m)) return null;
        $p=$this->store->authorize($m[1],$this->settings->resource,time());
        return $p!==null && ($this->activeUser)($p->user) ? $p : null;
    }
}
