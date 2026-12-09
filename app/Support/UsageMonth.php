<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/** A calendar month in Nairobi time ("2026-11"), for message counts and WhatsApp costs. */
final readonly class UsageMonth
{
    public const TIMEZONE = 'Africa/Nairobi';

    private function __construct(public CarbonImmutable $start) {}

    public static function of(string $month): self
    {
        return new self(CarbonImmutable::createFromFormat('!Y-m', $month, self::TIMEZONE));
    }

    public static function current(): self
    {
        return self::of(CarbonImmutable::now(self::TIMEZONE)->format('Y-m'));
    }

    public function previous(): self
    {
        return new self($this->start->subMonth());
    }

    public function key(): string
    {
        return $this->start->format('Y-m');
    }

    /** The first moment of the next month. */
    public function end(): CarbonImmutable
    {
        return $this->start->addMonth();
    }

    /** A Nairobi date or moment as the UTC string the database stores. */
    public static function utc(CarbonImmutable $at): string
    {
        return $at->utc()->format('Y-m-d H:i:s');
    }
}
