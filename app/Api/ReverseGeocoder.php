<?php

namespace App\Api;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Turns a GPS point into a readable place name ("New Mahavir Nagar, Tilak Nagar, Delhi") for
 * attendance punches. Uses Google's Geocoding API when GOOGLE_GEOCODING_KEY is set, otherwise
 * OpenStreetMap Nominatim (free, no key, max ~1 request/second). Results are cached per ~10 m
 * cell, and any failure returns null so a punch is never blocked by the lookup.
 */
class ReverseGeocoder
{
    public static function name(float $latitude, float $longitude): ?string
    {
        if (! config('services.geocoding.enabled', true)) {
            return null;
        }
        $key = sprintf('geo:%.4f,%.4f', $latitude, $longitude);
        $cached = Cache::get($key);
        if ($cached !== null) {
            return $cached === '' ? null : $cached;
        }

        try {
            $name = config('services.geocoding.google_key')
                ? self::google($latitude, $longitude)
                : self::nominatim($latitude, $longitude);
        } catch (\Throwable $e) {
            Log::warning('Reverse geocoding failed: ' . $e->getMessage());
            $name = null;
        }

        // remember misses briefly, hits for a month
        Cache::put($key, $name ?? '', $name ? now()->addDays(30) : now()->addMinutes(10));

        return $name;
    }

    private static function nominatim(float $latitude, float $longitude): ?string
    {
        $response = Http::timeout(5)
            ->withHeaders([
                // Nominatim's usage policy requires an identifying User-Agent
                'User-Agent' => config('services.geocoding.user_agent')
                    ?: (config('app.name', 'HRM') . ' attendance (' . config('app.url') . ')'),
            ])
            ->get(config('services.geocoding.nominatim_url', 'https://nominatim.openstreetmap.org/reverse'), [
                'format' => 'jsonv2',
                'lat' => $latitude,
                'lon' => $longitude,
                // locality level: at street level OSM often only knows "West, Delhi" for
                // unnamed lanes, while zoom 15 returns the colony ("New Mahavir Nagar")
                'zoom' => 15,
                'addressdetails' => 1,
                'accept-language' => 'en',
            ]);
        if (! $response->ok()) {
            return null;
        }
        $address = (array) $response->json('address', []);
        $parts = [];
        $fields = ['road', 'locality', 'neighbourhood', 'residential', 'quarter', 'suburb', 'hamlet', 'village', 'town', 'city_district', 'state_district', 'city', 'state'];
        $values = [];
        foreach ($fields as $field) {
            $value = trim((string) ($address[$field] ?? ''));
            if ($value !== '' && ! in_array($value, $values, true)) {
                $values[] = $value;
            }
        }
        // drop a vague city_district already inside a longer part ("West" in "West Delhi")
        $district = trim((string) ($address['city_district'] ?? ''));
        foreach ($values as $value) {
            $inside = false;
            foreach ($values as $other) {
                if ($value === $district && $other !== $value && stripos($other, $value) !== false) {
                    $inside = true;
                    break;
                }
            }
            if (! $inside) {
                $parts[] = $value;
            }
        }
        if (! $parts) {
            return $response->json('display_name') ?: null;
        }

        // the most specific few: e.g. "New Mahavir Nagar, West Delhi, Delhi"
        return implode(', ', array_slice($parts, 0, 3));
    }

    private static function google(float $latitude, float $longitude): ?string
    {
        $response = Http::timeout(5)->get('https://maps.googleapis.com/maps/api/geocode/json', [
            'latlng' => $latitude . ',' . $longitude,
            'key' => config('services.geocoding.google_key'),
            'language' => 'en',
        ]);
        if (! $response->ok() || $response->json('status') !== 'OK') {
            return null;
        }
        $address = (string) $response->json('results.0.formatted_address', '');
        // drop the postcode / country tail: "…, Delhi, 110018, India" → "…, Delhi"
        $address = preg_replace('/,\s*\d{5,6}(,\s*[^,]+)?$|,\s*India$/', '', $address);

        return $address !== '' ? $address : null;
    }
}
