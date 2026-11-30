<?php
declare(strict_types=1);

namespace App\Services\Providers;

/**
 * A data provider produces raw source items for an extraction job.
 * The extraction engine is provider-agnostic: items are staged, then processed by
 * desktop agents or the server worker, then saved as business_records.
 */
interface ProviderInterface
{
    /** Machine name, e.g. "mock" or "google_places". */
    public function name(): string;

    /** "DEMO" for simulated data, "LIVE" for real business data. */
    public function dataType(): string;

    /** Whether credentials/configuration needed by the provider are present. */
    public function isConfigured(): bool;

    /** Whether fetch() calls an external network service (staged via background queue). */
    public function isRemote(): bool;

    /**
     * Return up to $limit raw items. Each item is an associative array with keys:
     * source_ref, name, category, address, phone, website, rating, review_count, city,
     * state, country, postal_code, latitude, longitude, business_status, data_type.
     *
     * @return iterable<array<string,mixed>>
     */
    public function fetch(array $params, int $limit): iterable;

    /** Count of matching items (may be an estimate for remote providers). */
    public function count(array $params): int;
}
