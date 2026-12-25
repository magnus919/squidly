<?php
declare(strict_types=1);
namespace Squidly\Auth\Entity;
final class RefreshToken implements \League\OAuth2\Server\Entities\RefreshTokenEntityInterface {
    use \League\OAuth2\Server\Entities\Traits\EntityTrait;
    use \League\OAuth2\Server\Entities\Traits\RefreshTokenTrait;
}
