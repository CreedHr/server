<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Map Provider Configuration
    |--------------------------------------------------------------------------
    |
    | Default provider is OpenStreetMap (free, no API key required).
    | Set MAP_PROVIDER to "google" or "mapbox" and provide the matching key
    | when switching providers in the future.
    |
    */

    'enabled' => env('MAP_ENABLED', true),

    'provider' => env('MAP_PROVIDER', 'openstreetmap'),

    'tile_url' => env('MAP_TILE_URL', 'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png'),

    'tile_attribution' => env(
        'MAP_TILE_ATTRIBUTION',
        '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
    ),

    'default_zoom' => (int) env('MAP_DEFAULT_ZOOM', 15),

    'default_lat' => (float) env('MAP_DEFAULT_LAT', 20.5937),

    'default_lng' => (float) env('MAP_DEFAULT_LNG', 78.9629),

    'google_maps_api_key' => env('GOOGLE_MAPS_API_KEY', ''),

    'mapbox_access_token' => env('MAPBOX_ACCESS_TOKEN', ''),

    'geocoding_url' => env('MAP_GEOCODING_URL', 'https://nominatim.openstreetmap.org/reverse'),

    'geocoding_user_agent' => env('MAP_GEOCODING_USER_AGENT', 'CareerCreedHRMS-Attendance/1.0'),

];
