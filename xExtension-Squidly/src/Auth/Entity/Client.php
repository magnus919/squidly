<?php
declare(strict_types=1);
namespace Squidly\Auth\Entity;
final class Client implements \League\OAuth2\Server\Entities\ClientEntityInterface {
    use \League\OAuth2\Server\Entities\Traits\EntityTrait;
    use \League\OAuth2\Server\Entities\Traits\ClientTrait;
    public function __construct(array $row) {
        $this->setIdentifier($row['id']);
        $this->name = $row['name'];
        $this->redirectUri = $row['redirect_uri'];
        $this->isConfidential = $row['secret_hash'] !== null;
    }
    public function supportsGrantType(string $grantType): bool {
        return in_array($grantType, ['authorization_code','refresh_token'], true);
    }
}
