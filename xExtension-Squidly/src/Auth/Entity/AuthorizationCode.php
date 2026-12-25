<?php
declare(strict_types=1);
namespace Squidly\Auth\Entity;
final class AuthorizationCode implements \League\OAuth2\Server\Entities\AuthCodeEntityInterface {
    use \League\OAuth2\Server\Entities\Traits\EntityTrait;
    use \League\OAuth2\Server\Entities\Traits\TokenEntityTrait;
    use \League\OAuth2\Server\Entities\Traits\AuthCodeTrait;
}
