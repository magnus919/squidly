<?php
declare(strict_types=1);
namespace Squidly\Events;

/** Signed Standard Webhooks delivery with explicitly approved public HTTPS hosts. */
final class Webhook implements Delivery {
    public function __construct(private readonly array $allowedHosts) {}
    public function post(string $url,array $headers,string $body):array{
        $p=parse_url($url);
        if(!is_array($p)||($p['scheme']??null)!=='https'||empty($p['host'])||isset($p['user'])||isset($p['pass'])
            ||isset($p['fragment'])||(isset($p['port'])&&$p['port']!==443)||strlen($url)>2048
            ||preg_match('/[\x00-\x20\x7f]/',$url)||str_contains($url,'\\'))throw new \DomainException('HTTPS callback required.');
        $host=strtolower($p['host']);
        if(!in_array($host,$this->allowedHosts,true)||filter_var($host,FILTER_VALIDATE_IP)||!preg_match('/^[a-z0-9][a-z0-9.-]+[a-z0-9]$/D',$host))throw new \DomainException('Callback hostname has not been approved.');
        // Resolve immediately before every request, reject any non-global result, and pin TLS connection to an approved address.
        $records=@dns_get_record($host,DNS_A|DNS_AAAA);
        if($records===false)throw new \RuntimeException('Callback DNS unavailable.');
        $ips=[];
        foreach($records as $record){
            $ip=$record['ip']??$record['ipv6']??null;
            if($ip===null)continue;
            if(!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_GLOBAL_RANGE))throw new \DomainException('Callback destination must be globally routable.');
            $ips[]=$ip;
        }
        if($ips===[])throw new \RuntimeException('Callback DNS unavailable.');
        $ip=$ips[0];if(str_contains($ip,':'))$ip='['.$ip.']';
        $received='';$handle=curl_init($url);
        if($handle===false)throw new \RuntimeException('Callback network error.');
        try{
            curl_setopt_array($handle,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,CURLOPT_HTTPHEADER=>$headers,
                CURLOPT_CONNECTTIMEOUT_MS=>2000,CURLOPT_TIMEOUT_MS=>5000,
                CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_FOLLOWLOCATION=>false,
                (defined('CURLOPT_PROTOCOLS_STR')?constant('CURLOPT_PROTOCOLS_STR'):CURLOPT_PROTOCOLS)=>(defined('CURLOPT_PROTOCOLS_STR')?'HTTPS':CURLPROTO_HTTPS),CURLOPT_PROXY=>'',CURLOPT_RESOLVE=>[$host.':443:'.$ip],
                CURLOPT_WRITEFUNCTION=>static function($ch,string $s)use(&$received):int {
                    if(strlen($received)+strlen($s)>16384)return 0;
                    $received.=$s;return strlen($s);
                }]);
            if(curl_exec($handle)===false)throw new \RuntimeException('Callback network error.');
            return ['status'=>(int)curl_getinfo($handle,CURLINFO_RESPONSE_CODE),'body'=>$received];
        }finally{curl_close($handle);}
    }

    public static function realSecret(string $encoded):string{
        if(!str_starts_with($encoded,'whsec_')||strlen($encoded)>128)throw new \InvalidArgumentException('Invalid webhook signing secret.');
        $raw=base64_decode(substr($encoded,6),true);
        if($raw===false||strlen($raw)<24||strlen($raw)>64)throw new \InvalidArgumentException('Invalid webhook signing secret.');
        return $raw;
    }
    public static function headers(string $deliveryId,string $subscription,string $body,string $secret,int $at):array{
        $signature=base64_encode(hash_hmac('sha256',$deliveryId.'.'.$at.'.'.$body,self::realSecret($secret),true));
        return ['Content-Type: application/json','webhook-id: '.$deliveryId,'webhook-timestamp: '.$at,'webhook-signature: v1,'.$signature,'X-MCP-Subscription-Id: '.$subscription];
    }
}
