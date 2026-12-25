<?php
declare(strict_types=1);
namespace Squidly\Auth\Entity;

/** Opaque access token: the library generates the identifier; only its digest is kept.
 * The colocated resource server authorizes by looking it up in the local grant store.
 */
final class AccessToken implements \League\OAuth2\Server\Entities\AccessTokenEntityInterface {
    use \League\OAuth2\Server\Entities\Traits\EntityTrait;
    use \League\OAuth2\Server\Entities\Traits\TokenEntityTrait;
    public function setPrivateKey(\League\OAuth2\Server\CryptKeyInterface $privateKey): void {}
    public function toString(): string { return $this->getIdentifier(); }
}
