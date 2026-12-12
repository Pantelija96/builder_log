<?php

namespace App\Services;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

final class WorkerMoney
{
    public static function cents(string|float|int|null $amount): int
    {
        return BigDecimal::of((string) ($amount ?? 0))
            ->withPointMovedRight(2)->toScale(0, RoundingMode::HalfUp)->toInt();
    }

    public static function decimal(int $cents): string
    {
        return (string) BigDecimal::of($cents)->withPointMovedLeft(2)->toScale(2);
    }

    public static function earned(int $seconds, string $hourlyRate): int
    {
        return BigDecimal::of(self::cents($hourlyRate))->multipliedBy($seconds)
            ->dividedBy(3600, 0, RoundingMode::HalfUp)->toInt();
    }
}
