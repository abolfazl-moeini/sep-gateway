<?php
declare(strict_types=1);

namespace WPDev\SepGateway;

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
        if (strpos($phone, '98') === 0 && strlen($phone) > 10) {
            $phone = (string) substr($phone, 2);
        }
        if (strpos($phone, '0') === 0) {
            $phone = (string) substr($phone, 1);
        }
        if (! preg_match('/^9\d{9}$/', $phone)) {
            return '';
        }

        return $phone;
    }
}
