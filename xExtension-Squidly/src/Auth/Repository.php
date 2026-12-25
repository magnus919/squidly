<?php
declare(strict_types=1);
namespace Squidly\Auth;

use League\OAuth2\Server\Entities\{AccessTokenEntityInterface,AuthCodeEntityInterface,ClientEntityInterface,RefreshTokenEntityInterface,ScopeEntityInterface};
use League\OAuth2\Server\Repositories\{AccessTokenRepositoryInterface,AuthCodeRepositoryInterface,ClientRepositoryInterface,RefreshTokenRepositoryInterface,ScopeRepositoryInterface};
use League\OAuth2\Server\Exception\OAuthServerException;
use Squidly\Auth\Entity\{AccessToken,AuthorizationCode,Client,RefreshToken,Scope};

/** One instance per request. The library drives all authorization-code, PKCE and refresh validation. */
final class Repository implements AccessTokenRepositoryInterface,AuthCodeRepositoryInterface,ClientRepositoryInterface,RefreshTokenRepositoryInterface,ScopeRepositoryInterface {
    private ?string $grantId = null;
    private ?string $replayedGrant = null;
    public function __construct(private readonly Store $store, private readonly string $resource, private readonly \Closure $activeUser) {}
    public function useConsentedGrant(string $id): void { $this->grantId=$id; }

    private function grant(string $client, ?string $user, array $scopes): array {
        $g = $this->grantId === null ? null : $this->store->grant($this->grantId);
        if ($g === null || $g['client_id'] !== $client || $g['username'] !== $user || $g['resource'] !== $this->resource
            || !($this->activeUser)($user) || array_diff($scopes,$g['scopes']) !== []) {
            throw OAuthServerException::invalidGrant('Authorization grant is no longer valid.');
        }
        return $g;
    }
    private static function scopeIds(array $scopeEntities): array {
        return Scopes::normalize(array_map(static fn(ScopeEntityInterface $scope) => $scope->getIdentifier(), $scopeEntities));
    }
    public function getClientEntity(string $clientIdentifier): ?ClientEntityInterface {
        $row=$this->store->client($clientIdentifier);
        return $row===null?null:new Client($row);
    }
    public function validateClient(string $clientIdentifier, ?string $clientSecret, ?string $grantType): bool {
        $row=$this->store->client($clientIdentifier);
        return $row !== null && in_array($grantType,['authorization_code','refresh_token'],true)
            && ($row['secret_hash'] === null ? $clientSecret === null || $clientSecret === '' : is_string($clientSecret) && password_verify($clientSecret,$row['secret_hash']));
    }
    public function getScopeEntityByIdentifier(string $identifier): ?ScopeEntityInterface {
        return in_array($identifier,Scopes::ALL,true) ? new Scope($identifier) : null;
    }
    public function finalizeScopes(array $scopes,string $grantType,ClientEntityInterface $clientEntity,?string $userIdentifier=null,?string $authCodeId=null): array {
        // Scope finalization during actual code redemption / refresh cannot widen consent.
        if ($this->grantId !== null) $this->grant($clientEntity->getIdentifier(),$userIdentifier,self::scopeIds($scopes));
        return $scopes;
    }
    public function getNewAuthCode(): AuthCodeEntityInterface { return new AuthorizationCode(); }
    public function persistNewAuthCode(AuthCodeEntityInterface $entity): void {
        $scopes=self::scopeIds($entity->getScopes());
        $g=$this->grant($entity->getClient()->getIdentifier(),$entity->getUserIdentifier(),$scopes);
        $this->store->putToken('code',$entity->getIdentifier(),$g['id'],$scopes,$entity->getExpiryDateTime()->getTimestamp());
    }
    public function revokeAuthCode(string $codeId): void { $this->store->revokeToken('code',$codeId); }
    public function isAuthCodeRevoked(string $codeId): bool {
        $r=$this->store->token('code',$codeId,time());
        if ($r===null) return true;
        $this->grantId=$r['grant_id'];
        return false;
    }
    public function getNewToken(ClientEntityInterface $clientEntity,array $scopes,?string $userIdentifier=null): AccessTokenEntityInterface {
        $token=new AccessToken(); $token->setClient($clientEntity);
        if ($userIdentifier !== null) $token->setUserIdentifier($userIdentifier);
        foreach ($scopes as $scope) $token->addScope($scope);
        return $token;
    }
    public function persistNewAccessToken(AccessTokenEntityInterface $entity): void {
        $scopes=self::scopeIds($entity->getScopes());
        $g=$this->grant($entity->getClient()->getIdentifier(),$entity->getUserIdentifier(),$scopes);
        $this->store->putToken('access',$entity->getIdentifier(),$g['id'],$scopes,$entity->getExpiryDateTime()->getTimestamp());
    }
    public function revokeAccessToken(string $tokenId): void { $this->store->revokeToken('access',$tokenId); }
    public function isAccessTokenRevoked(string $tokenId): bool { return $this->store->token('access',$tokenId,time())===null; }
    public function getNewRefreshToken(): ?RefreshTokenEntityInterface { return new RefreshToken(); }
    public function persistNewRefreshToken(RefreshTokenEntityInterface $entity): void {
        $a=$entity->getAccessToken();
        $scopes=self::scopeIds($a->getScopes());
        $g=$this->grant($a->getClient()->getIdentifier(),$a->getUserIdentifier(),$scopes);
        $this->store->putToken('refresh',$entity->getIdentifier(),$g['id'],$scopes,$entity->getExpiryDateTime()->getTimestamp());
    }
    public function revokeRefreshToken(string $tokenId): void { $this->store->revokeToken('refresh',$tokenId); }
    public function isRefreshTokenRevoked(string $tokenId): bool {
        $r=$this->store->token('refresh',$tokenId,time());
        if ($r!==null) { $this->grantId=$r['grant_id']; return false; }
        $old=$this->store->tokenRecord('refresh',$tokenId);
        // The library has already authenticated/decrypted and bound the submitted refresh token to this client.
        if ($old!==null && $old['revoked'] && $old['expires_at']>time()) $this->replayedGrant=$old['grant_id'];
        return true;
    }
    public function recordSuccessfulRefresh(): void {
        if ($this->grantId===null) throw new \LogicException('Successful refresh did not resolve its grant.');
        $this->store->recordRenewal($this->grantId,time());
    }
    public function replayedGrant(): ?string { return $this->replayedGrant; }
}
