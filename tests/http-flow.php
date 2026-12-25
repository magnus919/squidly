<?php
declare(strict_types=1);
// Exercise the actual native FreshRSS HTTPS routes with synthetic accounts.
// No external network, real credentials or callback request.
require '/var/www/FreshRSS/constants.php';
require FRESHRSS_PATH.'/extensions/xExtension-Squidly/vendor/autoload.php';
use Squidly\Settings;
use Squidly\Auth\{Scopes,Store,ChatGptClient};
function check(bool $v,string $name):void{if(!$v)throw new RuntimeException($name);echo "PASS HTTP $name\n";}
function request($c,string $url,array|string|null $form=null,array $headers=[]):array{
    $responseHeaders=[];
    curl_setopt_array($c,[CURLOPT_URL=>$url,CURLOPT_HTTPGET=>true,CURLOPT_HTTPHEADER=>array_merge(["Host: rss.example.test"],$headers),CURLOPT_HTTP_VERSION=>CURL_HTTP_VERSION_1_1,
        CURLOPT_RESOLVE=>['rss.example.test:443:127.0.0.1'],CURLOPT_PROXY=>'',CURLOPT_CAINFO=>'/tmp/squidly-fixture.crt',
        CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_TIMEOUT=>10,CURLOPT_HEADERFUNCTION=>static function($ch,$line)use(&$responseHeaders){if(str_contains($line,':')){[$key,$value]=explode(':',$line,2);$responseHeaders[strtolower($key)]=trim($value);}return strlen($line);}]);
    if($form!==null){curl_setopt($c,CURLOPT_POST,true);curl_setopt($c,CURLOPT_POSTFIELDS,is_array($form)?http_build_query($form):$form);}
    $body=curl_exec($c);if($body===false)throw new RuntimeException('Fixture HTTPS request failed: '.curl_error($c));
    return ['status'=>(int)curl_getinfo($c,CURLINFO_RESPONSE_CODE),'headers'=>$responseHeaders,'body'=>$body];
}
function client(){ $c=curl_init();curl_setopt($c,CURLOPT_COOKIEFILE,'');return $c; }
function fields(string $html):array{
    libxml_use_internal_errors(true);$doc=new DOMDocument();$doc->loadHTML($html);
    $out=[];foreach($doc->getElementsByTagName('input') as $input){if($input->getAttribute('type')==='hidden')$out[$input->getAttribute('name')]=$input->getAttribute('value');}return $out;
}
function location(array $r,Settings $s):string{
    $url=$r['headers']['location']??'';if(str_starts_with($url,'/'))$url=$s->base.$url;
    if(!str_starts_with($url,$s->base.'/'))throw new RuntimeException('Expected fixture redirect.');return $url;
}
$s=new Settings('https://rss.example.test',DATA_PATH.'/squidly');
$verifier=bin2hex(random_bytes(32));$challenge=rtrim(strtr(base64_encode(hash('sha256',$verifier,true)),'+/','-_'),'=');
$store=new Store($s->dataDir);
$store->registerChatGpt(['client_id'=>ChatGptClient::ID,'redirect_uris'=>[ChatGptClient::REDIRECT],'token_endpoint_auth_methods_supported'=>['none','private_key_jwt'],'grant_types'=>['authorization_code','refresh_token'],'response_types'=>['code']]);
check($store->supportsCimd(),'verified official metadata enables CIMD');
$store->registerChatGpt(['client_id'=>ChatGptClient::CODEX_ID,'application_type'=>'native','redirect_uris'=>[ChatGptClient::CODEX_REDIRECT],'token_endpoint_auth_methods_supported'=>['none'],'grant_types'=>['authorization_code','refresh_token'],'response_types'=>['code']],true);
check(ChatGptClient::validCodexRedirect('http://127.0.0.1:52546/callback'),'native loopback callback supports ephemeral port');

$codex=($argv[1]??'')==='codex';$clientName=$codex?'Codex':'ChatGPT';
$q=['response_type'=>'code','client_id'=>$codex?ChatGptClient::CODEX_ID:ChatGptClient::ID,'redirect_uri'=>$codex?'http://127.0.0.1:52546/callback':ChatGptClient::REDIRECT,'scope'=>Scopes::READ,'state'=>'synthetic-state','code_challenge'=>$challenge,'code_challenge_method'=>'S256','resource'=>$s->resource];
$url=$s->authorize.'&'.http_build_query($q);
$c=client();
$r=request($c,$s->resource);check($r['status']===401,'anonymous resource protected');
$r=request($c,$s->metadata);check($r['status']===200&&json_decode($r['body'],true)['resource']===$s->resource,'resource discovery via native API hook');
$r=request($c,$s->resource.'&route=issuer');check($r['status']===200&&json_decode($r['body'],true)['client_id_metadata_document_supported']===true,'issuer advertises automatic client metadata');
$r=request($c,$url);
check(in_array($r['status'],[302,303],true),'anonymous authorization redirects to FreshRSS login');
// A fresh cookie jar avoids curl interpreting FreshRSS's legacy-cookie deletion at the wrong default path.
$loginUrl=location($r,$s);$c=client();$r=request($c,$loginUrl);$f=fields($r['body']);
check($r['status']===200&&isset($f['_csrf'],$f['original_request']),'native login form');
$r=request($c,$s->base.'/i/?c=auth&a=login',['username'=>'alice','passwordPlain'=>'synthetic-alice-password','_csrf'=>$f['_csrf'],'original_request'=>$f['original_request']]);
check(in_array($r['status'],[302,303],true),'native form login accepted');
$r=request($c,location($r,$s));$f=fields($r['body']);
check($r['status']===200&&str_contains($r['body'],'Connect to Squidly')&&isset($f['_csrf'],$f['nonce']),'logged-in account sees consent');
$origin=$codex?'http://127.0.0.1:52546':'https://chatgpt.com';
check(str_contains($r['headers']['content-security-policy']??'',"'self' ".$origin),'consent permits exact verified callback origin');
$firstNonce=$f['nonce'];$again=request($c,$url);$f=fields($again['body']);
check($f['nonce']===$firstNonce,'refresh retains same pending consent');

$r=request($c,$s->authorize,['decision'=>'allow','_csrf'=>$f['_csrf'],'nonce'=>$f['nonce']]);
check($r['status']===303&&str_starts_with($r['headers']['location']??'',$q['redirect_uri'].'?'),'consent returns registered client via 303 GET redirect');
parse_str(parse_url($r['headers']['location'],PHP_URL_QUERY),$reply);
check(($reply['state']??null)===$q['state']&&($reply['iss']??null)===$s->issuer&&isset($reply['code']),'consent returns code, state and issuer');
$duplicate=request($c,$s->authorize,['decision'=>'allow','_csrf'=>$f['_csrf'],'nonce'=>$f['nonce']]);
check($duplicate['status']===409&&str_contains($duplicate['body'],'Authorization already sent'),'duplicate consent does not issue another code');
$form=['grant_type'=>'authorization_code','code'=>$reply['code'],'redirect_uri'=>$q['redirect_uri'],'client_id'=>$q['client_id'],'code_verifier'=>$verifier,'resource'=>$s->resource];
$r=request(client(),$s->token,$form);$token=json_decode($r['body'],true);
check($r['status']===200&&isset($token['access_token'],$token['refresh_token']),'real HTTP token exchange');
$rpc=json_encode(['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/list','params'=>(object)[]]);
$r=request(client(),$s->resource,$rpc,['Authorization: Bearer '.$token['access_token'],'Content-Type: application/json','Accept: application/json, text/event-stream','MCP-Protocol-Version: 2025-06-18']);
check($r['status']===200&&str_contains($r['body'],'get_article')&&!str_contains($r['body'],'set_read'),'authenticated real HTTP MCP read-only tool discovery');
$r=request(client(),$s->token,['grant_type'=>'refresh_token','refresh_token'=>$token['refresh_token'],'client_id'=>$q['client_id'],'resource'=>$s->resource]);
$renewed=json_decode($r['body'],true);
check($r['status']===200&&isset($renewed['access_token'],$renewed['refresh_token']),'real HTTP renewable authorization');
$r=request($c,$s->base.'/i/?c=squidly&a=account');
check($r['status']===200&&str_contains($r['body'],'Squidly connected apps')&&str_contains($r['body'],$clientName),'native connected-apps view');
$doc=new DOMDocument();libxml_use_internal_errors(true);$doc->loadHTML($r['body']);$f=[];
foreach($doc->getElementsByTagName('li') as $li){if(str_contains($li->textContent,$clientName)){$f=fields($doc->saveHTML($li));break;}}
check(isset($f['_csrf'],$f['grant']),'revocation control rendered for exact grant');
check(str_contains($r['body'],'Last successful OAuth renewal:'),'connected apps shows successful OAuth renewal');
$revokedGrant=$f['grant'];
$r=request($c,$s->base.'/i/?c=squidly&a=account',['_csrf'=>$f['_csrf'],'grant'=>$f['grant']]);
check($r['status']===303,'connected app revocation accepted');
$r=request(client(),$s->resource,$rpc,['Authorization: Bearer '.$renewed['access_token'],'Content-Type: application/json','Accept: application/json, text/event-stream']);
check($r['status']===401,'renewed access revoked from connected-apps UI');
$q['state']='synthetic-next-state';$url=$s->authorize.'&'.http_build_query($q);
$r=request($c,$url);$f=fields($r['body']);
check($r['status']===200&&isset($f['_csrf'],$f['nonce']),'subsequent consent is explicit');
$r=request($c,$s->authorize,['decision'=>'deny','_csrf'=>$f['_csrf'],'nonce'=>$f['nonce']]);
parse_str(parse_url($r['headers']['location']??'',PHP_URL_QUERY)??'',$denied);
check(($denied['error']??null)==='access_denied'&&!isset($denied['code']),'denial does not authorize client');
$q['state']='synthetic-reconnect';
$r=request($c,$s->authorize.'&'.http_build_query($q));$f=fields($r['body']);
check($r['status']===200&&isset($f['_csrf'],$f['nonce']),'reconnect presents new consent after revocation');
$r=request($c,$s->authorize,['decision'=>'allow','_csrf'=>$f['_csrf'],'nonce'=>$f['nonce']]);
parse_str(parse_url($r['headers']['location']??'',PHP_URL_QUERY)??'',$reconnect);
check($r['status']===303&&isset($reconnect['code']),'reconnect issues a code on approval');
$form['code']=$reconnect['code'];
$r=request(client(),$s->token,$form);
$reconnected=json_decode($r['body'],true);
check($r['status']===200&&isset($reconnected['access_token']),'reconnect exchanges a new code');
$newPrincipal=$store->authorize($reconnected['access_token'],$s->resource,time());
check($newPrincipal?->user==='alice'&&$newPrincipal->grant!==$revokedGrant,'re-consent authorizes the original account');
$r=request(client(),$s->resource,$rpc,['Authorization: Bearer '.$reconnected['access_token'],'Content-Type: application/json','Accept: application/json, text/event-stream','MCP-Protocol-Version: 2025-06-18']);
check($r['status']===200&&str_contains($r['body'],'get_article'),'reconnected grant can read through MCP');
check($store->authorize($renewed['access_token'],$s->resource,time())===null,'re-consent leaves the original grant revoked');
echo "Native HTTPS consent flow passed.\n";
