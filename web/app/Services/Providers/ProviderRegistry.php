<?php
declare(strict_types=1);

namespace App\Services\Providers;

final class ProviderRegistry
{
    /** @var array<string, class-string<ProviderInterface>> */
    private const MAP = [
        'mock' => MockDataProvider::class,
        'google_places' => GooglePlacesProvider::class,
    ];

    public static function get(string $name): ProviderInterface
    {
        $cls = self::MAP[$name] ?? null;
        if ($cls === null) {
            throw new \InvalidArgumentException('Unknown provider');
        }
        return new $cls();
    }

    public static function forMode(string $mode): ProviderInterface
    {
        return self::get($mode === 'live' ? 'google_places' : 'mock');
    }

    public static function names(): array
    {
        return array_keys(self::MAP);
    }
}
