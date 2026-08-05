<?php
declare(strict_types=1);

namespace SepGateway;

/**
 * Normalize Iranian mobile numbers for SEP CellNumber (docs: 9120000000).
 */
final class Phone
{
    public static function toCellNumber(?string $raw): string
    {
        $phone = preg_replace('/\D+/', '', (string) $raw) ?: '';
        if ($phone === '') {
            return '';
        }
        if (str_starts_with($phone, '98') && strlen($phone) > 10) {
            $phone = substr($phone, 2);
        }
        if (str_starts_with($phone, '0')) {
            $phone = substr($phone, 1);
        }
        if (! preg_match('/^9\d{9}$/', $phone)) {
            return '';
        }

        return $phone;
    }
}
