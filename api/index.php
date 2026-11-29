<?php

// Create storage directories in /tmp for Vercel
$storagePath = '/tmp/storage';
foreach ([
    '/framework/cache/data',
    '/framework/sessions',
    '/framework/views',
    '/logs',
    '/app/public',
] as $dir) {
    if (!is_dir($storagePath . $dir)) {
        mkdir($storagePath . $dir, 0775, true);
    }
}

// Point Laravel to /tmp/storage
putenv('APP_STORAGE=' . $storagePath);

require __DIR__ . '/../public/index.php';
