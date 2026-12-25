<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require dirname(__DIR__).'/vendor/autoload.php';
use Squidly\Settings;
use Squidly\Auth\{Store,KeyMaterial};
$options=getopt('', ['base-url:','data-dir:','client-id::','name::','redirect-uri::','discovery-file::']);
try{
    $s=new Settings((string)($options['base-url']??''),(string)($options['data-dir']??''));
    if($s->dataDir===''||$s->dataDir[0]!=='/')throw new InvalidArgumentException('Provide an absolute private data directory.');
    KeyMaterial::initialize($s->dataDir);
    $store=new Store($s->dataDir);
    if(isset($options['client-id'])){
        $id=(string)$options['client-id'];$name=(string)($options['name']??'');$redirect=(string)($options['redirect-uri']??'');
        $store->register($id,$name,$redirect); // public client, PKCE required
        echo "Registered public client: $id\n";
    }
    if(isset($options['discovery-file'])){
        $p=(string)$options['discovery-file'];
        if($p===''||$p[0]!=='/'||is_link($p)||file_exists($p))throw new InvalidArgumentException('Specify a new absolute discovery metadata path; existing files are not overwritten.');
        $out=json_encode($s->authorizationMetadata(),JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        $h=fopen($p,'xb');if(!$h||fwrite($h,$out)!==strlen($out))throw new RuntimeException('Could not publish metadata.');
        fclose($h);chmod($p,0644);
    }
    echo "MCP: ".$s->resource."\nIssuer: ".$s->issuer."\nAuthorization: ".$s->authorize."\n";
}catch(Throwable $e){fwrite(STDERR,"Setup failed; check the specified path, prerequisites and registration.\n");exit(1);}
