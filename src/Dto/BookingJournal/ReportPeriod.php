<?php

declare(strict_types=1);

namespace App\Dto\BookingJournal;

/**
 * The part of a year a journal report covers: one month, one quarter or the whole year.
 * Written as a key in the URL: m1 … m12, q1 … q4 or y.
 */
final readonly class ReportPeriod
{
    public const YEAR = 'y';

    private function __construct(
        public string $key,
        public int $firstMonth,
        public int $lastMonth,
    ) {
    }

    /** An unknown or missing key falls back to the whole year. */
    public static function fromKey(?string $key): self
    {
        if (null !== $key && 1 === preg_match('/^([mq])(\d{1,2})$/', $key, $m)) {
            $number = (int) $m[2];
            if ('m' === $m[1] && $number >= 1 && $number <= 12) {
                return new self('m'.$number, $number, $number);
            }
            if ('q' === $m[1] && $number >= 1 && $number <= 4) {
                return new self('q'.$number, $number * 3 - 2, $number * 3);
            }
        }

        return new self(self::YEAR, 1, 12);
    }

    /**
     * Every period of a year in the order of the period select.
     *
     * @return list<self>
     */
    public static function all(): array
    {
        $periods = [self::fromKey(self::YEAR)];
        foreach (range(1, 4) as $quarter) {
            $periods[] = self::fromKey('q'.$quarter);
        }
        foreach (range(1, 12) as $month) {
            $periods[] = self::fromKey('m'.$month);
        }

        return $periods;
    }

    /** @return 'month'|'quarter'|'year' */
    public function kind(): string
    {
        return match ($this->key[0]) {
            'm' => 'month',
            'q' => 'quarter',
            default => 'year',
        };
    }

    /** Number of the month or quarter; 0 for the year. */
    public function number(): int
    {
        return self::YEAR === $this->key ? 0 : (int) substr($this->key, 1);
    }

    public function contains(int $month): bool
    {
        return $month >= $this->firstMonth && $month <= $this->lastMonth;
    }

    /**
     * This period cut off after the given month, so a year still running is compared with the
     * same months of the year before; null when nothing of the period is left.
     */
    public function upTo(int $month): ?self
    {
        if ($month >= $this->lastMonth) {
            return $this;
        }

        return $month < $this->firstMonth ? null : new self($this->key.'-'.$month, $this->firstMonth, $month);
    }

    /** The months from January up to the end of this period, for year-to-date figures. */
    public function yearToDate(): self
    {
        return new self('ytd'.$this->lastMonth, 1, $this->lastMonth);
    }
}
