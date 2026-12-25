<?php
declare(strict_types=1);
namespace Squidly\Auth;

/** Opt-in registration of OpenAI's published, stable client metadata document.
 * Uses the public-client/PKCE method; no arbitrary URL fetching or dynamic registration.
 */
final class ChatGptClient {
    public const ID='https://chatgpt.com/oauth/client.json';
    public const REDIRECT='https://chatgpt.com/connector_platform_oauth_redirect';
    public const CODEX_ID='https://chatgpt.com/oauth/codex/client.json';
    public const CODEX_REDIRECT='http://127.0.0.1/callback';
    public static function validate(array $doc, bool $codex=false): void {
        $id=$codex?self::CODEX_ID:self::ID;
        $redirect=$codex?self::CODEX_REDIRECT:self::REDIRECT;
        if(($doc['client_id']??null)!==$id||($codex&&($doc['application_type']??null)!=='native')
            ||!is_array($doc['redirect_uris']??null)||!in_array($redirect,$doc['redirect_uris'],true)
            ||!is_array($doc['token_endpoint_auth_methods_supported']??null)||!in_array('none',$doc['token_endpoint_auth_methods_supported'],true)
            ||!is_array($doc['grant_types']??null)||array_diff(['authorization_code','refresh_token'],$doc['grant_types'])!==[]
            ||!is_array($doc['response_types']??null)||!in_array('code',$doc['response_types'],true))
            throw new \RuntimeException('OpenAI client metadata is incompatible with the configured public-client policy.');
    }
    /** Exact loopback host and path; only the ephemeral port may differ, per RFC 8252. */
    public static function validCodexRedirect(string $uri):bool {
        return preg_match('~^http://127\.0\.0\.1:([1-9][0-9]{0,4})/callback$~D',$uri,$m)===1&&(int)$m[1]<=65535;
    }
    /** Administrator invokes at install time, never from an untrusted request. */
    public static function fetch(bool $codex=false): array {
        $ch=curl_init($codex?self::CODEX_ID:self::ID);if($ch===false)throw new \RuntimeException('Cannot retrieve client metadata.');
        $body='';
        try{
            curl_setopt_array($ch,[CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_CONNECTTIMEOUT_MS=>3000,CURLOPT_TIMEOUT_MS=>10000,
                CURLOPT_HTTPHEADER=>['Accept: application/json'],CURLOPT_PROXY=>'',
                CURLOPT_WRITEFUNCTION=>static function($ch,string $bytes)use(&$body):int{if(strlen($body)+strlen($bytes)>32768)return 0;$body.=$bytes;return strlen($bytes);}]);
            if(curl_exec($ch)===false||curl_getinfo($ch,CURLINFO_RESPONSE_CODE)!==200)throw new \RuntimeException('Could not retrieve official client metadata.');
            $doc=json_decode($body,true,flags:JSON_THROW_ON_ERROR);
            if(!is_array($doc))throw new \RuntimeException('Invalid client metadata.');
            self::validate($doc,$codex);return $doc;
        }finally{curl_close($ch);}
    }
}
