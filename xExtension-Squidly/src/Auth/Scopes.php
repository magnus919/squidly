<?php
declare(strict_types=1);
namespace Squidly\Auth;

final class Scopes {
    public const READ = 'feeds.read';
    public const ORGANIZE = 'entries.write';
    public const SUBSCRIPTIONS = 'subscriptions.write';
    public const EVENTS = 'events.subscribe';
    public const ALL = [self::READ, self::ORGANIZE, self::SUBSCRIPTIONS, self::EVENTS];

    public static function normalize(array $scopes): array {
        foreach ($scopes as $scope) {
            if (!is_string($scope) || !in_array($scope, self::ALL, true)) {
                throw new \InvalidArgumentException('Unsupported permission.');
            }
        }
        $normalized = array_values(array_unique($scopes));
        sort($normalized, SORT_STRING);
        return $normalized;
    }

    public static function permit(array $scopes, string $needed): bool {
        return in_array($needed, $scopes, true);
    }
}
