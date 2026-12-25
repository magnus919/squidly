<?php
declare(strict_types=1);
namespace Squidly\Auth;

use PDO;

final class Store {
    private readonly PDO $db;

    public function __construct(string $directory) {
        if (!is_dir($directory) || is_link($directory) || (fileperms($directory) & 0077) !== 0) {
            throw new \RuntimeException('OAuth storage must be initialized in a private directory.');
        }
        $file = $directory . '/oauth.sqlite';
        if (is_link($file)) throw new \RuntimeException('OAuth storage cannot be a symlink.');
        $old = umask(0077);
        try {
            $this->db = new PDO('sqlite:' . $file, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        } finally { umask($old); }
        if ((fileperms($file) & 0077) !== 0) throw new \RuntimeException('OAuth database permissions are too broad.');
        $this->db->exec('PRAGMA foreign_keys=ON; PRAGMA busy_timeout=5000; PRAGMA journal_mode=WAL;');
        $this->db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS clients (
 id TEXT PRIMARY KEY, name TEXT NOT NULL, redirect_uri TEXT NOT NULL,
 secret_hash TEXT, enabled INTEGER NOT NULL CHECK(enabled IN (0,1))
);
CREATE TABLE IF NOT EXISTS grants (
 id TEXT PRIMARY KEY, username TEXT NOT NULL, client_id TEXT NOT NULL REFERENCES clients(id),
 resource TEXT NOT NULL, scopes TEXT NOT NULL, created_at INTEGER NOT NULL,
 revoked INTEGER NOT NULL DEFAULT 0 CHECK(revoked IN (0,1))
);
CREATE TABLE IF NOT EXISTS tokens (
 kind TEXT NOT NULL CHECK(kind IN ('code','access','refresh')),
 digest TEXT NOT NULL, grant_id TEXT NOT NULL REFERENCES grants(id),
 scope TEXT NOT NULL, expires_at INTEGER NOT NULL, revoked INTEGER NOT NULL DEFAULT 0 CHECK(revoked IN (0,1)),
 PRIMARY KEY(kind,digest)
);
CREATE TABLE IF NOT EXISTS grant_renewal (
 grant_id TEXT PRIMARY KEY REFERENCES grants(id) ON DELETE CASCADE,
 renewed_at INTEGER NOT NULL
);
CREATE TRIGGER IF NOT EXISTS clear_revoked_grant_renewal AFTER UPDATE OF revoked ON grants
WHEN NEW.revoked=1
BEGIN
 DELETE FROM grant_renewal WHERE grant_id=NEW.id;
END;
CREATE INDEX IF NOT EXISTS tokens_grant ON tokens(grant_id);
CREATE INDEX IF NOT EXISTS grants_user ON grants(username);
SQL);
    }

    public function transaction(callable $operation): mixed {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $result = $operation();
            $this->db->exec('COMMIT');
            return $result;
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    private function run(string $sql, array $params = []): \PDOStatement {
        $s = $this->db->prepare($sql);
        $s->execute($params);
        return $s;
    }
    private function one(string $sql, array $params = []): ?array {
        $r = $this->run($sql, $params)->fetch();
        return $r === false ? null : $r;
    }

    public function register(string $id, string $name, string $redirect, ?string $secret = null): void {
        if (!preg_match('/^[A-Za-z0-9._-]{8,128}$/D', $id) || $name === '' || strlen($name) > 100
            || !filter_var($redirect, FILTER_VALIDATE_URL) || parse_url($redirect, PHP_URL_SCHEME) !== 'https'
            || parse_url($redirect, PHP_URL_USER) !== null || parse_url($redirect, PHP_URL_PASS) !== null
            || parse_url($redirect, PHP_URL_FRAGMENT) !== null || strlen($redirect) > 2048
            || ($secret !== null && strlen($secret) < 32)) {
            throw new \InvalidArgumentException('Invalid explicit OAuth client registration.');
        }
        $this->run('INSERT INTO clients(id,name,redirect_uri,secret_hash,enabled) VALUES (?,?,?,?,1)',
            [$id,$name,$redirect,$secret === null ? null : password_hash($secret, PASSWORD_DEFAULT)]);
    }
    /** Explicit administrator registration after verifying the official CIMD document. */
    public function registerChatGpt(array $metadata,bool $codex=false): void {
        ChatGptClient::validate($metadata,$codex);
        $this->run('INSERT INTO clients(id,name,redirect_uri,secret_hash,enabled) VALUES (?,?,?,NULL,1) ON CONFLICT(id) DO NOTHING',
            [$codex?ChatGptClient::CODEX_ID:ChatGptClient::ID,$codex?'Codex':'ChatGPT',$codex?ChatGptClient::CODEX_REDIRECT:ChatGptClient::REDIRECT]);
    }
    public function supportsCimd(): bool {return $this->client(ChatGptClient::ID)!==null||$this->client(ChatGptClient::CODEX_ID)!==null;}
    public function client(string $id): ?array {
        return $this->one('SELECT * FROM clients WHERE id=? AND enabled=1', [$id]);
    }

    public function createGrant(string $user, string $client, string $resource, array $scopes, int $now): string {
        if ($user === '' || $resource === '' || $this->client($client) === null) {
            throw new \DomainException('Cannot authorize this account or client.');
        }
        $id = bin2hex(random_bytes(24));
        $this->run('INSERT INTO grants(id,username,client_id,resource,scopes,created_at) VALUES (?,?,?,?,?,?)',
            [$id,$user,$client,$resource,json_encode(Scopes::normalize($scopes), JSON_THROW_ON_ERROR),$now]);
        return $id;
    }

    public function grant(string $id): ?array {
        $r = $this->one('SELECT g.* FROM grants g JOIN clients c ON c.id=g.client_id WHERE g.id=? AND g.revoked=0 AND c.enabled=1', [$id]);
        if ($r !== null) $r['scopes'] = json_decode($r['scopes'],true,flags:JSON_THROW_ON_ERROR);
        return $r;
    }

    public function listGrants(string $user): array {
        return $this->run('SELECT g.id,c.name AS client_name,g.scopes,g.created_at,r.renewed_at FROM grants g JOIN clients c ON c.id=g.client_id LEFT JOIN grant_renewal r ON r.grant_id=g.id WHERE g.username=? AND g.revoked=0 AND c.enabled=1 ORDER BY g.created_at DESC', [$user])->fetchAll();
    }

    public function recordRenewal(string $grantId, int $renewedAt): void {
        $this->run('INSERT INTO grant_renewal(grant_id,renewed_at) VALUES (?,?) ON CONFLICT(grant_id) DO UPDATE SET renewed_at=excluded.renewed_at',
            [$grantId,$renewedAt]);
    }

    public function revokeGrant(string $user, string $id): bool {
        return $this->run('UPDATE grants SET revoked=1 WHERE id=? AND username=? AND revoked=0', [$id,$user])->rowCount() === 1;
    }
    public function putToken(string $kind, string $identifier, string $grant, array $scopes, int $expires): void {
        $g = $this->grant($grant);
        if ($g === null || array_diff(Scopes::normalize($scopes), $g['scopes']) !== []) {
            throw new \DomainException('Invalid or insufficient OAuth grant.');
        }
        $this->run('INSERT INTO tokens(kind,digest,grant_id,scope,expires_at) VALUES (?,?,?,?,?)',
            [$kind,hash('sha256',$identifier),$grant,json_encode(Scopes::normalize($scopes),JSON_THROW_ON_ERROR),$expires]);
    }
    public function token(string $kind, string $identifier, int $now): ?array {
        return $this->one('SELECT t.*,g.username,g.client_id,g.resource FROM tokens t JOIN grants g ON g.id=t.grant_id JOIN clients c ON c.id=g.client_id WHERE t.kind=? AND t.digest=? AND t.revoked=0 AND t.expires_at>? AND g.revoked=0 AND c.enabled=1',
            [$kind,hash('sha256',$identifier),$now]);
    }
    public function tokenRecord(string $kind, string $identifier): ?array {
        return $this->one('SELECT kind,grant_id,revoked,expires_at FROM tokens WHERE kind=? AND digest=?', [$kind,hash('sha256',$identifier)]);
    }
    public function revokeToken(string $kind, string $identifier): void {
        $this->run('UPDATE tokens SET revoked=1 WHERE kind=? AND digest=?', [$kind,hash('sha256',$identifier)]);
    }
    public function authorize(string $bearer, string $resource, int $now): ?Principal {
        if ($bearer === '' || strlen($bearer) > 4096) return null;
        $row = $this->token('access',$bearer,$now);
        if ($row === null || $row['resource'] !== $resource) return null;
        return new Principal($row['username'],$row['client_id'],$row['grant_id'],json_decode($row['scope'],true,flags:JSON_THROW_ON_ERROR));
    }
}
