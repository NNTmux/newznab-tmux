<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Time ranges offered on the trending pages and feeds. The value is the `range` query parameter.
 */
enum TrendingRange: string
{
    case Day = '24h';

    case Week = '7d';

    case Month = '30d';

    /**
     * Number of calendar days the range covers, today included.
     */
    public function days(): int
    {
        return match ($this) {
            self::Day => 1,
            self::Week => 7,
            self::Month => 30,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Day => '24 hours',
            self::Week => '7 days',
            self::Month => '30 days',
        };
    }

    /**
     * Range named by a request value; anything unknown means the default 24 hours.
     */
    public static function fromInput(mixed $value): self
    {
        return is_string($value) ? (self::tryFrom($value) ?? self::Day) : self::Day;
    }
}
