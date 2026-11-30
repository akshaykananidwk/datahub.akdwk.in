<?php
declare(strict_types=1);

namespace App\Services\Providers;

use App\Core\Crypto;
use App\Core\DB;

/**
 * Live Mode provider (future): Google Places API (New) Text Search.
 * Inactive until an administrator stores an API key in API Settings and enables it.
 * Produces LIVE records. Not exercised in Testing Mode.
 */
final class GooglePlacesProvider implements ProviderInterface
{
    private const ENDPOINT = 'https://places.googleapis.com/v1/places:searchText';
    private const FIELD_MASK = 'places.id,places.displayName,places.formattedAddress,places.nationalPhoneNumber,places.internationalPhoneNumber,places.websiteUri,places.rating,places.userRatingCount,places.location,places.businessStatus,places.addressComponents,nextPageToken';

    private ?array $config = null;

    public function name(): string { return 'google_places'; }
    public function dataType(): string { return 'LIVE'; }
    public function isRemote(): bool { return true; }

    private function config(): array
    {
        return $this->config ??= (DB::one('SELECT * FROM api_configurations WHERE provider = "google_places"') ?? []);
    }

    public function isConfigured(): bool
    {
        $c = $this->config();
        return !empty($c['is_enabled']) && !empty($c['api_key_enc']);
    }

    public function count(array $params): int
    {
        return min((int)($params['limit'] ?? 60), 60); // Text Search returns at most 60 results per query.
    }

    public function fetch(array $params, int $limit): iterable
    {
        if (!$this->isConfigured()) {
            throw new ProviderNotConfiguredException('Google Places API is not configured. Add an API key in API Settings to use Live Mode.');
        }
        $key = (string)Crypto::decrypt($this->config()['api_key_enc']);
        $query = trim(implode(' ', array_filter([$params['keyword'] ?? '', $params['business_name'] ?? '', $params['category_name'] ?? '', 'in', $params['location_text'] ?? ''])));
        $body = ['textQuery' => $query, 'pageSize' => 20, 'languageCode' => 'en', 'regionCode' => 'IN'];
        if (!empty($params['latitude']) && !empty($params['longitude'])) {
            $body['locationBias'] = ['circle' => ['center' => ['latitude' => (float)$params['latitude'], 'longitude' => (float)$params['longitude']], 'radius' => min(50000.0, (float)($params['radius_km'] ?? 5) * 1000)]];
        }
        $yielded = 0;
        $pageToken = null;
        do {
            if ($pageToken) {
                $body['pageToken'] = $pageToken;
            }
            $start = microtime(true);
            [$status, $resp] = $this->post($body, $key);
            DB::insert('api_usage_logs', ['provider' => 'google_places', 'endpoint' => 'places:searchText', 'status_code' => $status, 'cost_units' => 1, 'job_id' => $params['job_id'] ?? null, 'duration_ms' => (int)((microtime(true) - $start) * 1000), 'created_at' => date('Y-m-d H:i:s')]);
            if ($status !== 200) {
                throw new \RuntimeException('Google Places API error (HTTP ' . $status . '): ' . ($resp['error']['message'] ?? 'unknown'));
            }
            foreach ($resp['places'] ?? [] as $pl) {
                if ($yielded >= $limit) {
                    return;
                }
                $comp = $this->components($pl['addressComponents'] ?? []);
                $yielded++;
                yield [
                    'source_ref' => 'gp:' . ($pl['id'] ?? bin2hex(random_bytes(6))),
                    'name' => $pl['displayName']['text'] ?? '',
                    'category' => $params['category_name'] ?? null,
                    'address' => $pl['formattedAddress'] ?? null,
                    'phone' => $pl['nationalPhoneNumber'] ?? $pl['internationalPhoneNumber'] ?? null,
                    'website' => $pl['websiteUri'] ?? null,
                    'rating' => $pl['rating'] ?? null,
                    'review_count' => $pl['userRatingCount'] ?? null,
                    'city' => $comp['locality'] ?? null,
                    'state' => $comp['administrative_area_level_1'] ?? null,
                    'country' => $comp['country'] ?? null,
                    'postal_code' => $comp['postal_code'] ?? null,
                    'latitude' => $pl['location']['latitude'] ?? null,
                    'longitude' => $pl['location']['longitude'] ?? null,
                    'business_status' => $pl['businessStatus'] ?? null,
                    'data_type' => 'LIVE',
                ];
            }
            $pageToken = $resp['nextPageToken'] ?? null;
            if ($pageToken) {
                usleep(1_500_000); // next page token becomes valid after a short delay
            }
        } while ($pageToken && $yielded < $limit);
    }

    private function components(array $comps): array
    {
        $out = [];
        foreach ($comps as $c) {
            foreach ($c['types'] ?? [] as $t) {
                $out[$t] ??= $c['longText'] ?? null;
            }
        }
        return $out;
    }

    /** @return array{0:int,1:array} */
    private function post(array $body, string $key): array
    {
        $ch = curl_init(self::ENDPOINT);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Goog-Api-Key: ' . $key, 'X-Goog-FieldMask: ' . self::FIELD_MASK],
        ]);
        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$status, is_string($raw) ? (json_decode($raw, true) ?: []) : []];
    }
}
