<?php
declare(strict_types=1);
namespace Squidly;

use Squidly\Auth\{Store,OAuth};
use Squidly\Mcp\ToolServer;
use Nyholm\Psr7\{Response};
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;
use Psr\Http\Message\{ResponseInterface,ServerRequestInterface};
use Laminas\HttpHandlerRunner\Emitter\SapiEmitter;

final class App {
    public static function settings(): Settings {
        $base=getenv('SQUIDLY_PUBLIC_BASE_URL');
        $dir=rtrim(DATA_PATH,'/').'/squidly';
        if(!is_string($base)||$base==='')$base=Settings::persisted($dir)['public_base_url']??null;
        if(!is_string($base)||$base==='')throw new \RuntimeException('Squidly requires a configured public HTTPS URL.');
        return new Settings($base,$dir);
    }
    public static function store(): Store {return new Store(self::settings()->dataDir);}
    public static function activeUser(?string $user): bool {
        return self::eligibleUser($user, \FreshRSS_Context::systemConf());
    }
    public static function activeRefreshUser(string $user): bool {
        $system=\FreshRSS_Context::systemConf();
        if($system->auth_type==='none'){
            // FreshRSS's WebSub handler sets its request-local auth mode to none.
            // Check the actual installation policy without changing the request context.
            $system=\FreshRSS_SystemConfiguration::init(DATA_PATH.'/config.php',FRESHRSS_PATH.'/config.default.php');
        }
        return self::eligibleUser($user,$system);
    }
    private static function eligibleUser(?string $user,\FreshRSS_SystemConfiguration $system): bool {
        if(!is_string($user)||$user===\Minz_User::INTERNAL_USER||\FreshRSS_user_Controller::checkUsername($user)!==true||!\FreshRSS_UserDAO::exists($user)
            || !$system->api_enabled || $system->auth_type==='none')return false;
        // The API hook uses a volatile session. Browser controller uses the currently authenticated user only.
        \FreshRSS_Context::initUser($user);
        return \FreshRSS_Context::hasUserConf() && \FreshRSS_Context::userConf()->enabled && \Minz_User::name()===$user;
    }
    public static function oauth(): OAuth {return new OAuth(self::settings(),self::store(),self::activeUser(...));}
    public static function globals(): ServerRequestInterface {
        $f=new Psr17Factory();
        $request=(new ServerRequestCreator($f,$f,$f,$f))->fromGlobals();
        // Nyholm initializes Host from the URI and then appends the SAPI Host header.
        // Preserve the single original HTTP Host value for exact host validation.
        $host=$_SERVER['HTTP_HOST']??null;
        if(is_string($host)&&$host!=='')$request=$request->withHeader('Host',$host);
        return $request;
    }
    public static function json(array $data,int $status=200,array $headers=[]): ResponseInterface {
        return new Response($status,['Content-Type'=>'application/json','Cache-Control'=>'no-store']+$headers, json_encode($data,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE));
    }
    public static function emit(ResponseInterface $response): never {(new SapiEmitter())->emit($response);exit;}
    public static function api(ServerRequestInterface $request): ResponseInterface {
        $settings=self::settings();
        $expected=$settings->host;
        $host=strtolower($request->getHeaderLine('Host'));
        if(!in_array($host,[$expected,$expected.':443'],true))return self::json(['error'=>'Invalid host'],403);
        $origin=$request->getHeaderLine('Origin');
        if($origin!=='' && !in_array($origin,['https://'.$expected,'https://'.$expected.':443'],true))return self::json(['error'=>'Invalid origin'],403);
        $route=$request->getQueryParams()['route']??'mcp';
        if(!is_string($route))return self::json(['error'=>'Invalid route'],400);
        if($route==='resource'){
            return $request->getMethod()==='GET'?self::json($settings->protectedResource()):self::json(['error'=>'Method not allowed'],405,['Allow'=>'GET']);
        }
        if($route==='issuer'){
            return $request->getMethod()==='GET'?self::json($settings->authorizationMetadata(self::store()->supportsCimd())):self::json(['error'=>'Method not allowed'],405,['Allow'=>'GET']);
        }
        if($route==='token'){
            if($request->getMethod()!=='POST')return self::json(['error'=>'Method not allowed'],405,['Allow'=>'POST']);
            if(!str_starts_with(strtolower($request->getHeaderLine('Content-Type')),'application/x-www-form-urlencoded')
                || (int)$request->getHeaderLine('Content-Length')>16384)return self::json(['error'=>'invalid_request'],400);
            return self::oauth()->token($request);
        }
        if($route==='revoke'){
            if($request->getMethod()!=='POST')return self::json(['error'=>'Method not allowed'],405,['Allow'=>'POST']);
            if(!str_starts_with(strtolower($request->getHeaderLine('Content-Type')),'application/x-www-form-urlencoded')||(int)$request->getHeaderLine('Content-Length')>16384)return self::json(['error'=>'invalid_request'],400);
            return self::oauth()->revoke($request);
        }
        if($route!=='mcp')return self::json(['error'=>'Not found'],404);
        $p=self::oauth()->authenticate($request);
        if($p===null)return self::json(['error'=>'invalid_token'],401,['WWW-Authenticate'=>'Bearer resource_metadata="'.$settings->metadata.'"']);
        $stream=$request->getBody();
        if($request->getMethod()==='POST'&&$stream->isSeekable()){
            $raw=$stream->read(262145);$stream->rewind();
            if(strlen($raw)>262144)return self::json(['error'=>'Request too large'],413);
            $rpc=json_decode($raw,true);
            if(is_array($rpc)&&in_array($rpc['method']??null,['events/list','events/subscribe','events/unsubscribe'],true))return \Squidly\Events\Service::response($p,$request,$rpc);
        }
        return ToolServer::serve($settings,$p,$request);
    }
    public static function handle(): never {
        try{self::emit(self::api(self::globals()));}
        catch(\Throwable){self::emit(self::json(['error'=>'Squidly unavailable; check private server diagnostics.'],503));}
    }
    public static function e(string $s): string {return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
}
