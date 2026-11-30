<?php
declare(strict_types=1);

namespace App\Services\Providers;

use App\Core\DB;

/**
 * Testing Mode provider. Reads the database-backed simulated dataset
 * (mock_businesses). Every item it produces is DEMO data.
 */
final class MockDataProvider implements ProviderInterface
{
    public function name(): string { return 'mock'; }
    public function dataType(): string { return 'DEMO'; }
    public function isConfigured(): bool { return true; }
    public function isRemote(): bool { return false; }

    /** @return array{0:string,1:array} */
    public function buildWhere(array $p): array
    {
        $where = ['1=1'];
        $args = [];
        if (!empty($p['category_id'])) {
            $where[] = 'm.category_id = ?';
            $args[] = (int)$p['category_id'];
        }
        if (!empty($p['subcategory'])) {
            $where[] = 'm.subcategory = ?';
            $args[] = (string)$p['subcategory'];
        }
        $locs = array_values(array_filter(array_map('trim', (array)($p['locations'] ?? []))));
        if ($locs) {
            $or = [];
            foreach ($locs as $loc) {
                $or[] = '(m.city = ? OR m.district = ? OR m.state = ? OR m.postal_code = ?)';
                array_push($args, $loc, $loc, $loc, $loc);
            }
            $where[] = '(' . implode(' OR ', $or) . ')';
        }
        foreach (['city' => 'm.city', 'district' => 'm.district', 'state' => 'm.state', 'country' => 'm.country', 'postal_code' => 'm.postal_code'] as $k => $col) {
            if (!empty($p[$k])) {
                $where[] = "$col = ?";
                $args[] = (string)$p[$k];
            }
        }
        if (!empty($p['keyword'])) {
            $words = preg_split('/\s+/', mb_strtolower((string)$p['keyword'])) ?: [];
            foreach (array_slice($words, 0, 5) as $w) {
                if ($w === '' || in_array($w, ['in', 'near', 'the', 'and', 'of'], true)) {
                    continue;
                }
                $w = rtrim($w, 's') ?: $w;
                $where[] = '(LOWER(m.name) LIKE ? OR LOWER(m.keywords) LIKE ? OR LOWER(m.category_name) LIKE ?)';
                $like = '%' . addcslashes($w, '%_\\') . '%';
                array_push($args, $like, $like, $like);
            }
        }
        if (!empty($p['business_name'])) {
            $where[] = 'LOWER(m.name) LIKE ?';
            $args[] = '%' . addcslashes(mb_strtolower((string)$p['business_name']), '%_\\') . '%';
        }
        if (!empty($p['min_rating'])) {
            $where[] = 'm.rating >= ?';
            $args[] = (float)$p['min_rating'];
        }
        if (isset($p['latitude'], $p['longitude'], $p['radius_km']) && $p['latitude'] !== '' && $p['longitude'] !== '' && (float)$p['radius_km'] > 0) {
            $where[] = 'm.latitude IS NOT NULL AND (6371 * ACOS(LEAST(1, COS(RADIANS(?)) * COS(RADIANS(m.latitude)) * COS(RADIANS(m.longitude) - RADIANS(?)) + SIN(RADIANS(?)) * SIN(RADIANS(m.latitude))))) <= ?';
            array_push($args, (float)$p['latitude'], (float)$p['longitude'], (float)$p['latitude'], (float)$p['radius_km']);
        }
        return [implode(' AND ', $where), $args];
    }

    public function count(array $params): int
    {
        [$w, $a] = $this->buildWhere($params);
        return (int)DB::scalar("SELECT COUNT(*) FROM mock_businesses m WHERE $w", $a);
    }

    public function fetch(array $params, int $limit): iterable
    {
        [$w, $a] = $this->buildWhere($params);
        $a[] = max(1, $limit);
        $rows = DB::all("SELECT m.* FROM mock_businesses m WHERE $w ORDER BY m.id LIMIT ?", $a);
        foreach ($rows as $r) {
            yield [
                'source_ref' => $r['source_ref'],
                'name' => $r['name'],
                'category' => $r['category_name'],
                'address' => $r['address'],
                'phone' => $r['phone'],
                'website' => $r['website'],
                'rating' => $r['rating'] !== null ? (string)$r['rating'] : null,
                'review_count' => $r['review_count'] !== null ? (string)$r['review_count'] : null,
                'city' => $r['city'],
                'state' => $r['state'],
                'country' => $r['country'],
                'postal_code' => $r['postal_code'],
                'latitude' => $r['latitude'] !== null ? (float)$r['latitude'] : null,
                'longitude' => $r['longitude'] !== null ? (float)$r['longitude'] : null,
                'business_status' => $r['business_status'],
                'data_type' => 'DEMO',
            ];
        }
    }
}
