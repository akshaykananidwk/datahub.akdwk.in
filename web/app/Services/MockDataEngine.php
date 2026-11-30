<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Uuid;

/**
 * Mock Data Engine — generates and imports the SIMULATED source dataset used in
 * Testing Mode. All generated businesses are fictional:
 *  - phone numbers use the non-allocated Indian prefix 555xx (never a real subscriber)
 *  - websites use the IANA-reserved example.com domain
 *  - names/addresses are synthesised from word lists
 * Records produced from this dataset are always stored with data_type = DEMO.
 */
final class MockDataEngine
{
    private const PREFIX = [
        'Hotels' => ['Hotel', 'Grand', 'The', 'Royal', 'Sea View', 'Comfort'], 'Restaurants' => ['Spice', 'Annapurna', 'Tandoor', 'Masala', 'Swad', 'Rasoi'],
        'Hospitals' => ['City', 'Sanjeevani', 'Lifeline', 'Shree', 'Apex', 'Care'], 'Clinics' => ['Dr. Mehta', 'Smile', 'Wellness', 'Family', 'Dr. Shah', 'Healing'],
        'Schools' => ['Little', 'Bright', 'St. Mary', 'Gyan', 'Vidya', 'Navrachna'], 'Colleges' => ['National', 'Sardar', 'Global', 'Kalinga', 'Saraswati', 'Modern'],
        'Computer Shops' => ['Tech', 'Byte', 'Infinity', 'Cyber', 'Digital', 'Smart'], 'Mobile Shops' => ['Mobile', 'Phone', 'Cell', 'Talk', 'Connect', 'Gadget'],
        'Electronics Stores' => ['Electro', 'Power', 'Volt', 'Galaxy', 'Prime', 'Sun'], 'Real Estate' => ['Dream', 'Shubh', 'Skyline', 'Prime', 'Landmark', 'Nest'],
        'Automobile Dealers' => ['Highway', 'Speed', 'Royal', 'Metro', 'Wheels', 'Drive'], 'Automobile Service Centers' => ['Quick', 'Pit Stop', 'Auto', 'Motor', 'Expert', 'Garage'],
        'CCTV Dealers' => ['Secure', 'Eagle Eye', 'Vision', 'Guardian', 'Watch', 'Safe'], 'Hardware Shops' => ['Shree', 'Krishna', 'Steel', 'Iron', 'Patel', 'Bharat'],
        'Supermarkets' => ['Fresh', 'Daily', 'Value', 'Super', 'Apna', 'Green'], 'Shopping Malls' => ['Central', 'City', 'Crystal', 'Alpha One', 'Phoenix', 'Grand'],
        'Travel Agencies' => ['Holiday', 'Yatra', 'Wanderlust', 'Safar', 'Globe', 'Journey'], 'Digital Marketing Agencies' => ['Pixel', 'Growth', 'Click', 'Brand', 'Viral', 'Rank'],
        'Banks' => ['Sahyog', 'Janata', 'Pragati', 'Unity', 'Navnirman', 'Samruddhi'], 'Other Businesses' => ['Om', 'Sai', 'Jay', 'Star', 'Classic', 'Ever'],
    ];
    private const SUFFIX = [
        'Hotels' => ['Residency', 'Inn', 'Palace', 'Suites', 'Stay', 'Retreat'], 'Restaurants' => ['Kitchen', 'Dhaba', 'Restaurant', 'Bistro', 'Thali House', 'Cafe'],
        'Hospitals' => ['Hospital', 'Multispeciality Hospital', 'Medical Centre', 'Heart Institute'], 'Clinics' => ['Clinic', 'Dental Care', 'Skin Clinic', 'Polyclinic'],
        'Schools' => ['Public School', 'High School', 'International School', 'Vidyalaya'], 'Colleges' => ['College', 'Institute of Technology', 'Commerce College', 'Arts College'],
        'Computer Shops' => ['Computers', 'Systems', 'IT Solutions', 'Laptop Hub'], 'Mobile Shops' => ['Mobiles', 'Point', 'World', 'Zone'],
        'Electronics Stores' => ['Electronics', 'Appliances', 'Home Store', 'Digital'], 'Real Estate' => ['Realty', 'Properties', 'Estates', 'Infra'],
        'Automobile Dealers' => ['Motors', 'Automobiles', 'Cars', 'Hyundai World'], 'Automobile Service Centers' => ['Car Care', 'Service Station', 'Auto Works', 'Garage'],
        'CCTV Dealers' => ['Security Systems', 'CCTV Solutions', 'Surveillance', 'Technologies'], 'Hardware Shops' => ['Hardware', 'Traders', 'Hardware & Sanitary', 'Tools'],
        'Supermarkets' => ['Mart', 'Supermarket', 'Bazaar', 'Hypermarket'], 'Shopping Malls' => ['Mall', 'Square', 'Plaza', 'Centre'],
        'Travel Agencies' => ['Travels', 'Tours', 'Holidays', 'Tours & Travels'], 'Digital Marketing Agencies' => ['Media', 'Digital', 'Labs', 'Marketing'],
        'Banks' => ['Co-operative Bank', 'Bank', 'Sahakari Bank', 'Finance Bank'], 'Other Businesses' => ['Enterprises', 'Services', 'Agency', 'Associates'],
    ];
    private const STREETS = ['MG Road', 'Station Road', 'Ring Road', 'Market Yard', 'College Road', 'Gandhi Marg', 'Nehru Nagar', 'Tilak Chowk', 'Lake View Road', 'Industrial Estate', 'Main Bazaar', 'Highway Road', 'Civil Lines', 'Shastri Nagar', 'Sardar Patel Road'];
    private const AREAS = ['Sector 4', 'Old City', 'New Colony', 'Central Area', 'East Zone', 'West End', 'Riverside', 'Green Park', 'Satellite', 'Navrangpura'];
    private const STATUSES = ['OPERATIONAL', 'OPERATIONAL', 'OPERATIONAL', 'OPERATIONAL', 'OPERATIONAL', 'OPERATIONAL', 'OPERATIONAL', 'CLOSED_TEMPORARILY', 'CLOSED_PERMANENTLY'];

    /** Generate $count simulated businesses. Returns number inserted. */
    public function generate(int $count, ?int $seed = null, ?array $onlyCategoryIds = null, ?array $onlyCities = null): int
    {
        $count = max(1, min(20000, $count));
        if ($seed !== null) {
            mt_srand($seed);
        }
        $cats = DB::all('SELECT id, name, search_keywords FROM categories WHERE deleted_at IS NULL AND is_active = 1' . ($onlyCategoryIds ? ' AND id IN (' . implode(',', array_map('intval', $onlyCategoryIds)) . ')' : '') . ' ORDER BY id');
        $locs = DB::all('SELECT * FROM locations WHERE deleted_at IS NULL AND is_active = 1 ORDER BY id');
        if ($onlyCities) {
            $locs = array_values(array_filter($locs, fn($l) => in_array($l['city'], $onlyCities, true)));
        }
        if (!$cats || !$locs) {
            throw new \RuntimeException('At least one active category and location are required to generate demo data.');
        }
        $batch = 'gen-' . date('YmdHis') . '-' . bin2hex(random_bytes(2));
        $start = (int)DB::scalar('SELECT COALESCE(MAX(id),0) FROM mock_businesses') + 1;
        $rows = [];
        $now = date('Y-m-d H:i:s');
        for ($i = 0; $i < $count; $i++) {
            // round-robin guarantees every category and every city is represented
            $cat = $cats[$i % count($cats)];
            $loc = $locs[intdiv($i, count($cats)) % count($locs)];
            if ($i >= count($cats) * count($locs)) {
                $cat = $cats[mt_rand(0, count($cats) - 1)];
                $loc = $locs[mt_rand(0, count($locs) - 1)];
            }
            $pre = self::PREFIX[$cat['name']] ?? self::PREFIX['Other Businesses'];
            $suf = self::SUFFIX[$cat['name']] ?? self::SUFFIX['Other Businesses'];
            $name = $pre[mt_rand(0, count($pre) - 1)] . ' ' . $suf[mt_rand(0, count($suf) - 1)];
            if (mt_rand(0, 2) === 0) {
                $name .= ' ' . $loc['city'];
            }
            $seq = $start + $i;
            $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($name)) ?? '', '-') . '-' . $seq;
            $lat = $loc['latitude'] !== null ? (float)$loc['latitude'] + (mt_rand(-400, 400) / 10000) : null;
            $lng = $loc['longitude'] !== null ? (float)$loc['longitude'] + (mt_rand(-400, 400) / 10000) : null;
            // deliberately imperfect raw data so the processing pipeline has real work to do
            $rawName = match (mt_rand(0, 9)) { 0 => '  ' . strtolower($name) . ' ', 1 => strtoupper($name), default => $name };
            if (mt_rand(1, 100) === 1) {
                $rawName = '   '; // ~1% invalid rows → surface as failed records in jobs
            }
            $rows[] = [
                'source_ref' => sprintf('mock:%07d', $seq),
                'category_id' => (int)$cat['id'],
                'category_name' => $cat['name'],
                'subcategory' => null,
                'name' => $rawName,
                'address' => sprintf('%d, %s, %s, %s, %s %s', mt_rand(1, 450), self::STREETS[mt_rand(0, count(self::STREETS) - 1)], self::AREAS[mt_rand(0, count(self::AREAS) - 1)], $loc['city'], $loc['state'], $loc['postal_code'] ?? ''),
                'phone' => mt_rand(0, 12) === 0 ? null : sprintf('555%02d %05d', mt_rand(0, 99), mt_rand(0, 99999)),
                'website' => mt_rand(0, 3) === 0 ? null : (mt_rand(0, 1) ? 'https://' : '') . $slug . '.example.com',
                'rating' => mt_rand(0, 15) === 0 ? null : number_format(mt_rand(25, 50) / 10, 1, '.', ''),
                'review_count' => mt_rand(0, 2500),
                'city' => mt_rand(0, 6) === 0 ? strtolower((string)$loc['city']) : $loc['city'],
                'district' => $loc['district'],
                'state' => $loc['state'],
                'country' => $loc['country'],
                'postal_code' => $loc['postal_code'],
                'latitude' => $lat !== null ? round($lat, 6) : null,
                'longitude' => $lng !== null ? round($lng, 6) : null,
                'business_status' => self::STATUSES[mt_rand(0, count(self::STATUSES) - 1)],
                'keywords' => mb_substr(strtolower($cat['name'] . ',' . ($cat['search_keywords'] ?? '')), 0, 500),
                'origin' => 'generated',
                'import_batch' => $batch,
                'created_at' => $now,
            ];
        }
        DB::transaction(fn() => DB::insertMany('mock_businesses', $rows));
        return count($rows);
    }

    /** Import CSV (header row required). Returns [inserted, skipped, errors[]]. */
    public function importCsv(string $path): array
    {
        $fh = fopen($path, 'rb');
        if (!$fh) {
            throw new \RuntimeException('Cannot read uploaded file');
        }
        $header = fgetcsv($fh, 0, ',', '"', '');
        if (!$header) {
            throw new \RuntimeException('CSV file is empty');
        }
        $header = array_map(fn($h) => strtolower(trim((string)preg_replace('/^\xEF\xBB\xBF/', '', (string)$h))), $header);
        $items = [];
        while (($row = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            if (count($row) === 1 && trim((string)$row[0]) === '') {
                continue;
            }
            $items[] = array_combine($header, array_pad(array_slice($row, 0, count($header)), count($header), null));
            if (count($items) > 20000) {
                break;
            }
        }
        fclose($fh);
        return $this->importItems($items, 'csv_import');
    }

    public function importJson(string $path): array
    {
        $data = json_decode((string)file_get_contents($path), true);
        if (!is_array($data)) {
            throw new \RuntimeException('Invalid JSON file');
        }
        if (isset($data['records']) && is_array($data['records'])) {
            $data = $data['records'];
        }
        return $this->importItems(array_slice(array_values($data), 0, 20000), 'json_import');
    }

    /** Accepted columns: name, category, address, phone, website, rating, review_count, city, district, state, country, postal_code, latitude, longitude, business_status, keywords */
    public function importItems(array $items, string $origin): array
    {
        $cats = [];
        foreach (DB::all('SELECT id, name, slug FROM categories WHERE deleted_at IS NULL') as $c) {
            $cats[strtolower($c['name'])] = $c;
            $cats[$c['slug']] = $c;
        }
        $other = $cats['other businesses'] ?? null;
        $batch = 'imp-' . date('YmdHis') . '-' . bin2hex(random_bytes(2));
        $start = (int)DB::scalar('SELECT COALESCE(MAX(id),0) FROM mock_businesses') + 1;
        $rows = [];
        $errors = [];
        $skipped = 0;
        $now = date('Y-m-d H:i:s');
        foreach ($items as $i => $it) {
            if (!is_array($it)) {
                $skipped++;
                continue;
            }
            $it = array_change_key_case($it, CASE_LOWER);
            $name = trim((string)($it['name'] ?? ''));
            if ($name === '') {
                $skipped++;
                if (count($errors) < 20) {
                    $errors[] = 'Row ' . ($i + 2) . ': missing name';
                }
                continue;
            }
            $cat = $cats[strtolower(trim((string)($it['category'] ?? '')))] ?? $other;
            $num = static fn($v) => is_numeric($v) ? $v : null;
            $rows[] = [
                'source_ref' => sprintf('mock:%07d', $start + count($rows)),
                'category_id' => $cat['id'] ?? null,
                'category_name' => mb_substr($cat['name'] ?? (string)($it['category'] ?? 'Other Businesses'), 0, 120),
                'subcategory' => isset($it['subcategory']) ? mb_substr((string)$it['subcategory'], 0, 120) : null,
                'name' => mb_substr($name, 0, 200),
                'address' => isset($it['address']) ? mb_substr((string)$it['address'], 0, 400) : null,
                'phone' => isset($it['phone']) ? mb_substr((string)$it['phone'], 0, 40) : null,
                'website' => isset($it['website']) ? mb_substr((string)$it['website'], 0, 255) : null,
                'rating' => ($r = $num($it['rating'] ?? null)) !== null ? max(0, min(5, round((float)$r, 1))) : null,
                'review_count' => ($rc = $num($it['review_count'] ?? null)) !== null ? max(0, (int)$rc) : null,
                'city' => isset($it['city']) ? mb_substr((string)$it['city'], 0, 80) : null,
                'district' => isset($it['district']) ? mb_substr((string)$it['district'], 0, 80) : null,
                'state' => isset($it['state']) ? mb_substr((string)$it['state'], 0, 80) : null,
                'country' => mb_substr((string)($it['country'] ?? 'India'), 0, 80),
                'postal_code' => isset($it['postal_code']) ? mb_substr((string)$it['postal_code'], 0, 12) : null,
                'latitude' => ($la = $num($it['latitude'] ?? null)) !== null && abs((float)$la) <= 90 ? (float)$la : null,
                'longitude' => ($lo = $num($it['longitude'] ?? null)) !== null && abs((float)$lo) <= 180 ? (float)$lo : null,
                'business_status' => mb_substr((string)($it['business_status'] ?? 'OPERATIONAL'), 0, 30),
                'keywords' => isset($it['keywords']) ? mb_substr((string)$it['keywords'], 0, 500) : strtolower((string)($cat['name'] ?? '')),
                'origin' => $origin,
                'import_batch' => $batch,
                'created_at' => $now,
            ];
        }
        DB::transaction(fn() => DB::insertMany('mock_businesses', $rows));
        return [count($rows), $skipped, $errors];
    }

    public function stats(): array
    {
        return [
            'total' => (int)DB::scalar('SELECT COUNT(*) FROM mock_businesses'),
            'categories' => (int)DB::scalar('SELECT COUNT(DISTINCT category_id) FROM mock_businesses'),
            'cities' => (int)DB::scalar('SELECT COUNT(DISTINCT LOWER(city)) FROM mock_businesses'),
            'by_origin' => DB::all('SELECT origin, COUNT(*) c FROM mock_businesses GROUP BY origin'),
            'batches' => DB::all('SELECT import_batch, origin, COUNT(*) c, MIN(created_at) created_at FROM mock_businesses GROUP BY import_batch, origin ORDER BY created_at DESC LIMIT 20'),
        ];
    }

    public function purge(): int
    {
        return DB::query('DELETE FROM mock_businesses')->rowCount();
    }

    public static function uuid(): string
    {
        return Uuid::v4();
    }
}
