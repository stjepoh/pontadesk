<?php
declare(strict_types=1);

namespace App\Support;

final class WorkLogBilling
{
    public static function isBilled(array $row): bool
    {
        return (int) ($row['billed'] ?? 0) === 1;
    }

    public static function amount(array $row, float $hourlyRate): float
    {
        return round(((int) ($row['duration_minutes'] ?? 0) / 60) * $hourlyRate, 2);
    }
}
