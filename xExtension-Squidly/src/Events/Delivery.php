<?php
declare(strict_types=1);
namespace Squidly\Events;

interface Delivery {
    /** @return array{status:int,body:string} */
    public function post(string $url,array $headers,string $body): array;
}
