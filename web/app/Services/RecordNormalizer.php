<?php
declare(strict_types=1);

namespace App\Services;

/**
 * Record processing rules (docs/AGENT_PROTOCOL.md §5). Used by the server worker
 * and re-applied server-side to everything an agent submits (never trust the client).
 */
final class RecordNormalizer
{
    /** @return array{0: ?array, 1: ?string} [record, error] */
    public static function normalize(array $item, string $enforcedDataType): array
    {
        $s = static fn($v, int $max) => $v === null ? null : (($t = mb_substr(trim((string)preg_replace('/\s+/u', ' ', (string)$v)), 0, $max)) === '' ? null : $t);
        $name = $s($item['name'] ?? null, 200);
        if ($name === null) {
            return [null, 'missing_name'];
        }
        $rec = [
            'source_ref' => $s($item['source_ref'] ?? null, 80),
            'name' => self::title($name),
            'category_name' => $s($item['category'] ?? null, 120),
            'address' => $s($item['address'] ?? null, 400),
            'phone' => self::phone($s($item['phone'] ?? null, 40)),
            'website' => self::website($s($item['website'] ?? null, 255)),
            'rating' => self::rating($item['rating'] ?? null),
            'review_count' => self::reviews($item['review_count'] ?? null),
            'city' => ($c = $s($item['city'] ?? null, 80)) ? self::title($c) : null,
            'state' => ($st = $s($item['state'] ?? null, 80)) ? self::title($st) : null,
            'country' => $s($item['country'] ?? null, 80),
            'postal_code' => $s($item['postal_code'] ?? null, 12),
            'latitude' => self::coord($item['latitude'] ?? null, 90),
            'longitude' => self::coord($item['longitude'] ?? null, 180),
            'business_status' => $s($item['business_status'] ?? null, 30),
            'data_type' => $enforcedDataType,
        ];
        return [$rec, null];
    }

    public static function title(string $s): string
    {
        $t = mb_convert_case(mb_strtolower($s), MB_CASE_TITLE, 'UTF-8');
        return (string)preg_replace_callback('/\b(Cctv|Atm|It|Seo|Llp|Pvt|Ltd)\b/u', fn($m) => match ($m[1]) {
            'Cctv' => 'CCTV', 'Atm' => 'ATM', 'It' => 'IT', 'Seo' => 'SEO', 'Llp' => 'LLP', 'Pvt' => 'Pvt', 'Ltd' => 'Ltd',
        }, $t);
    }

    public static function phone(?string $p): ?string
    {
        if ($p === null) {
            return null;
        }
        $digits = preg_replace('/\D/', '', $p) ?? '';
        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            $digits = substr($digits, 2);
        } elseif (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }
        if (strlen($digits) === 10) {
            return '+91 ' . substr($digits, 0, 5) . ' ' . substr($digits, 5);
        }
        return $p;
    }

    public static function website(?string $w): ?string
    {
        if ($w === null) {
            return null;
        }
        if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $w)) {
            $w = 'https://' . $w;
        }
        $parts = parse_url($w);
        if (!$parts || empty($parts['host']) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return null;
        }
        $out = strtolower($parts['scheme']) . '://' . strtolower($parts['host']);
        if (!empty($parts['port'])) {
            $out .= ':' . $parts['port'];
        }
        $out .= $parts['path'] ?? '';
        if (!empty($parts['query'])) {
            $out .= '?' . $parts['query'];
        }
        return mb_substr($out, 0, 255);
    }

    public static function rating(mixed $r): ?float
    {
        if ($r === null || $r === '' || !is_numeric($r)) {
            return null;
        }
        return round(max(0.0, min(5.0, (float)$r)), 1);
    }

    public static function reviews(mixed $r): ?int
    {
        if ($r === null || $r === '' || !is_numeric($r)) {
            return null;
        }
        return max(0, min(4294967295, (int)$r));
    }

    public static function coord(mixed $v, float $limit): ?float
    {
        if ($v === null || $v === '' || !is_numeric($v)) {
            return null;
        }
        $f = (float)$v;
        return abs($f) <= $limit ? round($f, 6) : null;
    }

    /** Duplicate-detection key: normalised name + phone digits + city. */
    public static function dedupeHash(array $rec): string
    {
        $name = preg_replace('/[^a-z0-9]/', '', mb_strtolower((string)$rec['name'])) ?? '';
        $phone = substr(preg_replace('/\D/', '', (string)($rec['phone'] ?? '')) ?? '', -10);
        $city = preg_replace('/[^a-z0-9]/', '', mb_strtolower((string)($rec['city'] ?? ''))) ?? '';
        return sha1($name . '|' . $phone . '|' . $city);
    }
}
