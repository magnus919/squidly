<?php
declare(strict_types=1);

namespace Squidly\Events;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final readonly class BatchSchedule {
    private function __construct(
        public string $cadence,
        public ?int $intervalMinutes,
        public ?string $localTime,
        public ?string $timezone,
    ) {}

    public static function parse(array $options): self {
        $cadence = $options['cadence'] ?? 'daily';
        $minutes = $options['interval_minutes'] ?? null;
        $localTime = $options['local_time'] ?? null;
        $timezone = $options['timezone'] ?? null;
        if ($cadence === 'interval' && is_int($minutes) && $minutes >= 1 && $minutes <= 10080
            && $localTime === null && $timezone === null) {
            return new self('interval', $minutes, null, null);
        }
        if ($cadence === 'daily' && $minutes === null && is_string($localTime) && is_string($timezone)
            && preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $localTime)
            && ($timezone === 'UTC' || in_array($timezone, DateTimeZone::listIdentifiers(), true))) {
            return new self('daily', null, $localTime, $timezone);
        }
        throw new InvalidArgumentException('Use a daily local_time (HH:MM) and IANA timezone, or interval cadence with 1–10080 interval_minutes.');
    }

    public function next(int $after): int {
        if ($this->intervalMinutes !== null) return $after + $this->intervalMinutes * 60;
        $zone = new DateTimeZone($this->timezone);
        $local = (new DateTimeImmutable('@'.$after))->setTimezone($zone);
        $day = new DateTimeImmutable($local->format('Y-m-d'), new DateTimeZone('UTC'));
        for ($i = 0; $i < 3; $i++, $day = $day->modify('+1 day')) {
            $wall = $day->format('Y-m-d').' '.$this->localTime;
            $naive = new DateTimeImmutable($wall, new DateTimeZone('UTC'));
            $time = $naive->getTimestamp();
            $matches = [];
            foreach ($zone->getTransitions($time - 86400, $time + 86400) as $transition) {
                $candidate = $time - $transition['offset'];
                if ((new DateTimeImmutable('@'.$candidate))->setTimezone($zone)->format('Y-m-d H:i') === $wall) {
                    $matches[] = $candidate;
                }
            }
            // Choose the first occurrence in a fold. PHP advances nonexistent
            // wall times by the DST gap (for example, 02:30 becomes 03:30).
            $due = $matches === [] ? (new DateTimeImmutable($wall, $zone))->getTimestamp() : min($matches);
            if ($due > $after) return $due;
        }
        throw new \LogicException('Could not resolve the next digest boundary.');
    }

    public function options(): array {
        return ['cadence'=>$this->cadence, 'interval_minutes'=>$this->intervalMinutes,
            'local_time'=>$this->localTime, 'timezone'=>$this->timezone];
    }

    public function windowStartAt(int $start,int $through):int {
        if ($this->intervalMinutes !== null) {
            $seconds=$this->intervalMinutes*60;
            return $start+intdiv($through-$start,$seconds)*$seconds;
        }
        for ($end=$this->next($start);$end<=$through;$end=$this->next($start)) $start=$end;
        return $start;
    }
}
