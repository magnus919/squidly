<?php
declare(strict_types=1);
namespace Squidly\Auth;

/** The authenticated account and grant; constructed only after credential verification. */
final readonly class Principal {
    public array $scopes;
    public function __construct(public string $user, public string $client, public string $grant, array $scopes) {
        if ($user === '' || $client === '' || $grant === '') {
            throw new \InvalidArgumentException('Authenticated account, client and grant required.');
        }
        $this->scopes = Scopes::normalize($scopes);
    }
    public function require(string $scope): void {
        if (!Scopes::permit($this->scopes, $scope)) {
            throw new \DomainException('This connection does not have the required permission.');
        }
    }
}
