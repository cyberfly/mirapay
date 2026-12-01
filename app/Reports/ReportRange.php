<?php

namespace App\Reports;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

final readonly class ReportRange
{
    public function __construct(public CarbonInterface $from, public CarbonInterface $to) {}

    public static function make(?string $from, ?string $to): self
    {
        $end = self::parse($to)?->endOfDay() ?? now()->endOfDay();
        $start = self::parse($from)?->startOfDay() ?? $end->copy()->subDays(29)->startOfDay();

        if ($start->gt($end)) {
            [$start, $end] = [$end->copy()->startOfDay(), $start->copy()->endOfDay()];
        }

        return new self($start, $end);
    }

    private static function parse(?string $value): ?CarbonInterface
    {
        if ($value === null || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $value)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }
}
