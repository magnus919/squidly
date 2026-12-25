<?php
declare(strict_types=1);
require dirname(__DIR__).'/xExtension-Squidly/vendor/autoload.php';
use Squidly\Settings;
use Squidly\Auth\{KeyMaterial,Store,OAuth,Scopes};
use League\OAuth2\Server\Exception\OAuthServerException;
use Nyholm\Psr7\ServerRequest;

// This mode is invoked only by the fixture below. Synthetic tokens cross stdin.
if (($argv[1] ?? null) === '--renew-after-restart') {
    $fixture = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    $settings = new Settings($fixture['base'], $fixture['directory']);
    $oauth = new OAuth($settings, new Store($settings->dataDir), static fn(?string $user): bool => $user === 'alice');
    $response = $oauth->token((new ServerRequest('POST', $settings->token))->withParsedBody($fixture['refresh']));
    echo json_encode(['status' => $response->getStatusCode(), 'tokens' => body($response)], JSON_THROW_ON_ERROR);
    exit;
}

function renewInNewProcess(Settings $settings, array $refresh): array {
    $process = proc_open([PHP_BINARY, __FILE__, '--renew-after-restart'], [
        0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR,
    ], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Unable to start renewal fixture process.');
    try {
        fwrite($pipes[0], json_encode([
            'base' => $settings->base, 'directory' => $settings->dataDir, 'refresh' => $refresh,
        ], JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $result = stream_get_contents($pipes[1]);
    } finally {
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) fclose($pipe);
        }
        $status = proc_close($process);
    }
    if ($status !== 0) throw new RuntimeException('Renewal fixture process failed.');
    return json_decode($result, true, flags: JSON_THROW_ON_ERROR);
}

function check(bool $value,string $label): void { if (!$value) throw new RuntimeException($label); echo "PASS $label\n"; }
function expectFailure(callable $operation, string $exception, string $label, ?string $oauthError = null): void {
    try {
        $operation();
    } catch (Throwable $error) {
        if (!$error instanceof $exception) {
            throw new RuntimeException($label . ': expected ' . $exception . ', received ' . $error::class, 0, $error);
        }
        if ($oauthError !== null) {
            check($error instanceof OAuthServerException && $error->getErrorType() === $oauthError, $label);
        } else {
            check(true, $label);
        }
        return;
    }
    throw new RuntimeException('Expected failure: ' . $label);
}
function b64url(string $b):string{return rtrim(strtr(base64_encode($b),'+/','-_'),'=');}
function request(string $uri,array $q):ServerRequest {return (new ServerRequest('GET',$uri))->withQueryParams($q);}
function params(string $uri):array{parse_str(parse_url($uri,PHP_URL_QUERY)??'', $p);return $p;}
function body($r):array{return json_decode((string)$r->getBody(),true,flags:JSON_THROW_ON_ERROR);}

$dir=sys_get_temp_dir().'/squidly-test-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
try {
  KeyMaterial::initialize($dir);
  $s=new Settings('https://rss.example.test',$dir);
  $store=new Store($dir);
  $store->register('chatgpt-test','Test assistant','https://client.example.test/callback');
  $active=static fn(?string $u):bool=>in_array($u,['alice','bob'],true);
  $fresh=static fn()=>new OAuth($s,$store,$active);
  check($s->protectedResource()['resource']===$s->resource,'resource metadata bound to configured site');
  expectFailure(fn()=>new Settings('http://rss.example.test',$dir),InvalidArgumentException::class,'insecure public URL denied');
  expectFailure(fn()=>new Settings('https://user:pass@rss.example.test',$dir),InvalidArgumentException::class,'URL credentials denied');
  expectFailure(fn()=>$store->register('bad-client','Bad','http://client.example.test/callback'),InvalidArgumentException::class,'untrusted redirect scheme denied');
  $verifier=b64url(random_bytes(40));
  $query=['response_type'=>'code','client_id'=>'chatgpt-test','redirect_uri'=>'https://client.example.test/callback','scope'=>Scopes::READ.' '.Scopes::EVENTS,
      'state'=>'test-state','code_challenge'=>b64url(hash('sha256',$verifier,true)),'code_challenge_method'=>'S256','resource'=>$s->resource];
  expectFailure(fn()=>$fresh()->authorization(request($s->authorize,array_replace($query,['resource'=>'https://other.example.test/mcp']))),OAuthServerException::class,'wrong audience request rejected','invalid_request');
  expectFailure(fn()=>$fresh()->authorization(request($s->authorize,array_replace($query,['redirect_uri'=>'https://other.example.test/callback']))),OAuthServerException::class,'unregistered redirect rejected','invalid_request');
  expectFailure(fn()=>$fresh()->authorization(request($s->authorize,array_replace($query,['code_challenge_method'=>'plain']))),OAuthServerException::class,'PKCE downgrade rejected','invalid_request');

  $o=$fresh();$a=$o->authorization(request($s->authorize,$query));
  $approved=$o->complete($a,'alice',true);
  $callback=params($approved->getHeaderLine('Location'));
  check($callback['state']==='test-state'&&$callback['iss']===$s->issuer&&!empty($callback['code']),'explicit consent issues code and preserves state/issuer');
  $exchange=['grant_type'=>'authorization_code','client_id'=>'chatgpt-test','redirect_uri'=>$query['redirect_uri'],'code'=>$callback['code'],'code_verifier'=>$verifier,'resource'=>$s->resource];
  $tokenRequest=static fn(array $data)=>(new ServerRequest('POST',$s->token))->withParsedBody($data);
  check($fresh()->token($tokenRequest(array_replace($exchange,['code_verifier'=>b64url(random_bytes(40))])))->getStatusCode()===400,'incorrect PKCE verifier rejected');
  $r=$fresh()->token($tokenRequest($exchange));
  check($r->getStatusCode()===200,'authorization code exchanged through maintained library');
  $t=body($r);
  check(!empty($t['access_token'])&&!empty($t['refresh_token']),'access and renewable token returned');
  $bearer=static fn(string $token)=>(new ServerRequest('POST',$s->resource,['Authorization'=>'Bearer '.$token]));
  $principal=$fresh()->authenticate($bearer($t['access_token']));
  check($principal?->user==='alice' && $principal->client==='chatgpt-test','principal resolves from persisted grant');
  $principal->require(Scopes::READ);
  expectFailure(fn()=>$principal->require(Scopes::ORGANIZE),DomainException::class,'read grant cannot mutate reading state');
  check($store->authorize($t['access_token'],'https://other.example.test/',time())===null,'access token audience checked');
  check($fresh()->token($tokenRequest($exchange))->getStatusCode()===400,'code cannot be exchanged twice');
  check($store->listGrants('bob')===[]&&!$store->revokeGrant('bob',$principal->grant),'other account cannot revoke or list grant');

  $refresh=['grant_type'=>'refresh_token','client_id'=>'chatgpt-test','refresh_token'=>$t['refresh_token'],'resource'=>$s->resource];
  check($store->listGrants('alice')[0]['renewed_at']===null,'initial token exchange does not record a renewal');
  $renewalStarted=time();
  $rr=renewInNewProcess($s,$refresh);
  check($rr['status']===200,'refresh works in a new process using persisted keys and grants');
  $new=$rr['tokens'];
  $renewedGrant=$store->listGrants('alice')[0];
  check($renewedGrant['id']===$principal->grant && $renewedGrant['renewed_at']>=$renewalStarted && $renewedGrant['renewed_at']<=time(),'successful renewal records the original grant and time');
  check($store->listGrants('bob')===[],'another account cannot see the renewal');
  $p2=$fresh()->authenticate($bearer($new['access_token']));
  check($p2?->grant===$principal->grant,'refresh keeps same durable consent grant');
  check($fresh()->authenticate($bearer($t['access_token']))===null,'refresh invalidates previous access token');
  check($fresh()->token($tokenRequest($refresh))->getStatusCode()===400,'consumed refresh token cannot be replayed');
  check($fresh()->authenticate($bearer($new['access_token']))===null,'refresh token replay invalidates grant family');

  $o=$fresh();$a=$o->authorization(request($s->authorize,$query));$b=$o->complete($a,'bob',true);
  $ex2=array_replace($exchange,['code'=>params($b->getHeaderLine('Location'))['code']]);
  $tb=body($fresh()->token($tokenRequest($ex2)));
  $pb=$fresh()->authenticate($bearer($tb['access_token']));
  check($pb?->user==='bob','second account receives separate grant');
  check($store->revokeGrant('bob',$pb->grant),'own consent revoked');
  check($fresh()->authenticate($bearer($tb['access_token']))===null,'revoked access rejected immediately');
  check($fresh()->token($tokenRequest(array_replace($refresh,['refresh_token'=>$tb['refresh_token']])))->getStatusCode()===400,'revoked grant cannot refresh');
  $o=$fresh();$a=$o->authorization(request($s->authorize,$query));
  $denied=$o->complete($a,'alice',false);
  check((params($denied->getHeaderLine('Location'))['error']??null)==='access_denied','declined consent returns OAuth denial');
} finally {
  // Only test-owned, disposable synthetic storage.
  foreach (glob($dir.'/{*,.[!.]*}',GLOB_BRACE) as $f) if (is_file($f)) unlink($f);
  rmdir($dir);
}
