<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require dirname(__DIR__).'/vendor/autoload.php';
use Squidly\Settings;
use Squidly\Auth\{Store,KeyMaterial,ChatGptClient};
$options=getopt('', ['base-url:','data-dir:','client-id::','name::','redirect-uri::','discovery-file::','persist-settings','event-callback-hosts::','register-chatgpt-cimd','register-codex-cimd']);
try{
    $s=new Settings((string)($options['base-url']??''),(string)($options['data-dir']??''));
    if($s->dataDir===''||$s->dataDir[0]!=='/')throw new InvalidArgumentException('Provide an absolute private data directory.');
    KeyMaterial::initialize($s->dataDir);
    $store=new Store($s->dataDir);
    if(array_key_exists('persist-settings',$options)){
        $file=$s->dataDir.'/settings.json';
        if(is_link($file)||file_exists($file))throw new InvalidArgumentException('Private settings already exist; review and update them explicitly.');
        $hosts=(string)($options['event-callback-hosts']??'');
        foreach(explode(',',$hosts) as $host)if($host!==''&&!preg_match('/^[a-z0-9][a-z0-9.-]+[a-z0-9]$/D',strtolower(trim($host))))throw new InvalidArgumentException('Specify exact receiver hostnames.');
        $json=json_encode(['public_base_url'=>$s->base,'event_callback_hosts'=>$hosts],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES);
        $old=umask(0077);try{$h=fopen($file,'xb');if(!$h||fwrite($h,$json)!==strlen($json))throw new RuntimeException('Unable to persist private settings.');fclose($h);chmod($file,0600);}finally{umask($old);}
    }
    if(array_key_exists('register-chatgpt-cimd',$options)){
        $store->registerChatGpt(ChatGptClient::fetch());
        echo "Registered verified ChatGPT client metadata document\n";
    }
    if(array_key_exists('register-codex-cimd',$options)){
        $store->registerChatGpt(ChatGptClient::fetch(true),true);
        echo "Registered verified Codex native client metadata document\n";
    }
    if(isset($options['client-id'])){
        $id=(string)$options['client-id'];$name=(string)($options['name']??'');$redirect=(string)($options['redirect-uri']??'');
        $store->register($id,$name,$redirect); // public client, PKCE required
        echo "Registered public client: $id\n";
    }
    if(isset($options['discovery-file'])){
        $p=(string)$options['discovery-file'];
        if($p===''||$p[0]!=='/'||is_link($p)||file_exists($p))throw new InvalidArgumentException('Specify a new absolute discovery metadata path; existing files are not overwritten.');
        $out=json_encode($s->authorizationMetadata($store->supportsCimd()),JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        $h=fopen($p,'xb');if(!$h||fwrite($h,$out)!==strlen($out))throw new RuntimeException('Could not publish metadata.');
        fclose($h);chmod($p,0644);
    }
    echo "MCP: ".$s->resource."\nIssuer: ".$s->issuer."\nAuthorization: ".$s->authorize."\n";
}catch(Throwable $e){fwrite(STDERR,"Setup failed; check the specified path, prerequisites and registration.\n");exit(1);}
