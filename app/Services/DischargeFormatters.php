<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use DateTimeInterface;

class DischargeFormatters
{
    private const CARD_MONTH_ABBR = [
        1 => 'Jan.',
        2 => 'Feb.',
        3 => 'Mar.',
        4 => 'Apr.',
        5 => 'May',
        6 => 'Jun.',
        7 => 'Jul.',
        8 => 'Aug.',
        9 => 'Sep.',
        10 => 'Oct.',
        11 => 'Nov.',
        12 => 'Dec.',
    ];

    private const DISPOSITION_MAP = [
        'DISCH' => 'IMPROVED',
        'IMPR' => 'IMPROVED',
        'IMPROVED' => 'IMPROVED',
        'RECOV' => 'IMPROVED',
        'DISCHARGED / IMPROVED' => 'IMPROVED',
        'DAMA' => 'HAMA',
        'HAMA' => 'HAMA',
        'HAMA / DAMA' => 'HAMA',
        'TRANS' => 'TRANSFERRED',
        'TRANSFERRED' => 'TRANSFERRED',
        'DIEDD' => 'DIED',
        'EXPIR' => 'DIED',
        'XPIRE' => 'DIED',
        'DIED' => 'DIED',
        'EXPIRED' => 'DIED',
        'ABSC' => 'ABSCONDED',
        'ABSCONDED' => 'ABSCONDED',
    ];

    /**
     * Return [cleaned_input, zero_padded_code] for flexible iHOMIS lookup.
     *
     * @return array{0: string, 1: string}
     */
    public static function normalizeHospitalNumber(string $raw, int $padLength = 15): array
    {
        $cleaned = trim($raw);
        if ($cleaned === '') {
            return ['', ''];
        }

        $digitsOnly = ltrim($cleaned, '0');
        if ($digitsOnly === '') {
            $digitsOnly = '0';
        }

        if (ctype_digit($cleaned) && strlen($cleaned) < $padLength) {
            $padded = str_pad($cleaned, $padLength, '0', STR_PAD_LEFT);
        } elseif (ctype_digit($digitsOnly) && strlen($digitsOnly) <= $padLength) {
            $padded = str_pad($digitsOnly, $padLength, '0', STR_PAD_LEFT);
        } else {
            $padded = $cleaned;
        }

        return [$cleaned, $padded];
    }

    /**
     * Map an iHOMIS dispcode or Clearance disposition string to an RMH-BCS-F01 checkbox value.
     */
    public static function mapDisposition(?string $value): string
    {
        $key = strtoupper(trim((string) $value));
        if ($key === '') {
            return '';
        }

        return self::DISPOSITION_MAP[$key] ?? '';
    }

    public static function parseIsoDate(string|DateTimeInterface|null $value): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->startOfDay();
        }

        $text = trim($value);
        if ($text === '') {
            return null;
        }

        $prefix = substr($text, 0, 10);
        foreach (['Y-m-d', 'm/d/Y', 'Y/m/d'] as $fmt) {
            try {
                $parsed = CarbonImmutable::createFromFormat("!{$fmt}", $prefix);
                if ($parsed !== false && $parsed->format($fmt) === $prefix) {
                    return $parsed->startOfDay();
                }
            } catch (\Throwable) {
                continue;
            }
        }

        return null;
    }

    /**
     * Format 'FIRST M. LAST' for inline slip text.
     */
    public static function formatFullNameInline(
        string $first,
        string $middle = '',
        string $last = '',
        string $suffix = '',
    ): string {
        $f = mb_strtoupper(trim($first));
        $m = mb_strtoupper(trim($middle));
        $l = mb_strtoupper(trim($last));
        $s = mb_strtoupper(trim($suffix));

        $parts = [];
        if ($f !== '') {
            $parts[] = $f;
        }
        if ($m !== '') {
            $parts[] = mb_substr($m, 0, 1) . '.';
        }
        if ($l !== '') {
            $parts[] = $l;
        }
        if ($s !== '') {
            $parts[] = $s;
        }

        return implode(' ', $parts);
    }

    /**
     * Combine ward/room/bed fields cleanly without redundant separators.
     */
    public static function formatWardRoom(
        ?string $wardCode = null,
        ?string $wardName = null,
        ?string $roomName = null,
        ?string $bedName = null,
    ): string {
        $name = mb_strtoupper(trim((string) $wardName));
        $code = mb_strtoupper(trim((string) $wardCode));
        $room = mb_strtoupper(trim((string) $roomName));
        $bed = mb_strtoupper(trim((string) $bedName));

        $primary = $name !== '' ? $name : $code;
        $parts = array_values(array_unique(array_filter([$primary, $room, $bed], fn ($v) => $v !== '')));

        return implode(' / ', $parts);
    }

    /**
     * Format date as 'Dec. 08, 2026' for printed slips.
     */
    public static function formatSlipDate(string|DateTimeInterface|null $value): string
    {
        $d = self::parseIsoDate($value);
        if ($d === null) {
            return '';
        }

        $abbr = self::CARD_MONTH_ABBR[$d->month];

        return sprintf('%s %02d, %d', $abbr, $d->day, $d->year);
    }

    /**
     * Format 'HH:mm' or 'HH:mm:ss' as '01:24 PM'.
     */
    public static function formatTime12Hour(?string $timeStr): string
    {
        $text = trim((string) $timeStr);
        if ($text === '') {
            return '';
        }

        foreach (['H:i:s', 'H:i', 'g:i A', 'h:i A'] as $fmt) {
            try {
                $parsed = CarbonImmutable::createFromFormat($fmt, $text);
                if ($parsed !== false) {
                    return $parsed->format('h:i A');
                }
            } catch (\Throwable) {
                continue;
            }
        }

        return $text;
    }

    /**
     * Split a datetime string ('Y-m-d H:i:s') into ['Y-m-d', 'H:i'].
     *
     * @return array{0: string, 1: string}
     */
    public static function splitDateTimeParts(?string $dateTime): array
    {
        $text = trim((string) $dateTime);
        if ($text === '' || str_starts_with($text, '0000-00-00')) {
            return ['', ''];
        }

        try {
            $parsed = CarbonImmutable::parse($text);

            return [$parsed->format('Y-m-d'), $parsed->format('H:i')];
        } catch (\Throwable) {
            return ['', ''];
        }
    }
}
