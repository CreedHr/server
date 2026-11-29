<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class MapGeocodingService
{
    public function reverseGeocode(float $latitude, float $longitude): ?string
    {
        if (! config('maps.enabled')) {
            return null;
        }

        $url = config('maps.geocoding_url');

        if (empty($url)) {
            return null;
        }

        try {
            $response = Http::withHeaders([
                'User-Agent' => config('maps.geocoding_user_agent'),
                'Accept' => 'application/json',
            ])->get($url, [
                'lat' => $latitude,
                'lon' => $longitude,
                'format' => 'json',
            ]);

            if (! $response->successful()) {
                return null;
            }

            $data = $response->json();

            return $data['display_name'] ?? null;
        } catch (\Throwable $e) {
            Log::warning('Reverse geocoding failed: ' . $e->getMessage());

            return null;
        }
    }
}
