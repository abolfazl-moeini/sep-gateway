<?php
declare(strict_types=1);

namespace SepGateway;

/**
 * Convert store amounts to SEP Amount (integer IRR, no separators).
 */
final class Amount
{
    public const MODE_AUTO = 'auto';
    public const MODE_IRR = 'irr';
    public const MODE_IRT = 'irt';

    /**
     * @param float|int|string $total Order/cart total in the given currency unit
     * @param string $currency ISO-like code (IRT/TOMAN/TMN trigger ×10 in auto mode)
     * @param string $mode auto|irr|irt
     */
    public static function toIrr(float|int|string $total, string $currency = 'IRR', string $mode = self::MODE_AUTO): int
    {
        $amount = (float) $total;
        $mode = strtolower(trim($mode));
        if ($mode === self::MODE_AUTO) {
            $mode = in_array(strtoupper(trim($currency)), ['IRT', 'TOMAN', 'TMN'], true)
                ? self::MODE_IRT
                : self::MODE_IRR;
        }

        return (int) round($mode === self::MODE_IRT ? $amount * 10 : $amount);
    }

    public static function meetsMinimum(int $amountIrr): bool
    {
        return $amountIrr >= Config::MIN_AMOUNT_IRR;
    }
}
