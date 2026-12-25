<?php
declare(strict_types=1);

namespace Squidly;

use InvalidArgumentException;

final readonly class Settings {
    public string $base;
    public string $host;
    public string $resource;
    public string $issuer;
    public string $metadata;
    public string $authorize;
    public string $token;
    public string $revoke;

    public function __construct(string $base, public string $dataDir) {
        // Never construct advertised URLs from untrusted request headers.
        $p = parse_url($base);
        if (!is_array($p) || ($p['scheme'] ?? null) !== 'https' || empty($p['host'])
            || isset($p['user'], $p['pass']) || isset($p['user']) || isset($p['pass'])
            || isset($p['query']) || isset($p['fragment'])
            || preg_match('/[\x00-\x20\x7f]/', $base)
            || str_contains($base, '\\') || str_contains($base, '%')
            || preg_match('~(?:^|/)\.\.?(/|$)~', $p['path'] ?? '')) {
            throw new InvalidArgumentException('Set the canonical HTTPS FreshRSS base URL, with no credentials, query or fragment.');
        }
        if (isset($p['port']) && $p['port'] !== 443) {
            throw new InvalidArgumentException('Squidly requires public HTTPS on the default port.');
        }
        $this->base = rtrim($base, '/');
        $this->host = strtolower($p['host']);
        $this->issuer = $this->base . '/squidly';
        $this->resource = $this->base . '/api/misc.php?ext=Squidly';
        $this->metadata = $this->resource . '&route=resource';
        $this->authorize = $this->base . '/i/?c=squidly&a=authorize';
        $this->token = $this->resource . '&route=token';
        $this->revoke = $this->resource . '&route=revoke';
    }

    /** Private administrator-owned configuration; environment may override values. */
    public static function persisted(string $directory): array {
        $path=$directory.'/settings.json';
        if(!is_file($path))return [];
        if(is_link($path)||(fileperms($path)&0077)!==0||filesize($path)>16384)throw new \RuntimeException('Squidly settings are not private or invalid.');
        $data=json_decode(file_get_contents($path),true,flags:JSON_THROW_ON_ERROR);
        if(!is_array($data))throw new \RuntimeException('Invalid private settings.');
        return $data;
    }

    public function protectedResource(): array {
        return ['resource' => $this->resource, 'authorization_servers' => [$this->issuer],
            'bearer_methods_supported' => ['header'], 'scopes_supported' => Auth\Scopes::ALL];
    }

    public function authorizationMetadata(bool $cimd=false): array {
        return [
            'issuer' => $this->issuer, 'authorization_endpoint' => $this->authorize,
            'token_endpoint' => $this->token, 'revocation_endpoint' => $this->revoke,
            'response_types_supported' => ['code'], 'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_methods_supported' => ['none', 'client_secret_basic', 'client_secret_post'],
            'revocation_endpoint_auth_methods_supported' => ['none', 'client_secret_basic', 'client_secret_post'],
            'code_challenge_methods_supported' => ['S256'], 'authorization_response_iss_parameter_supported' => true,
            'scopes_supported' => Auth\Scopes::ALL,
        ]+($cimd?['client_id_metadata_document_supported'=>true]:[]);
    }
}
