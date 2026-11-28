<?php

return [
    'timezone' => env('HRIS_TIMEZONE', 'Asia/Jakarta'),
    // Seeds the first office (KTR-001) during migration. Afterwards offices live in the database.
    'office' => [
        'name' => 'Kantor Pangalengan',
        'latitude' => (float) env('HRIS_OFFICE_LAT', -7.182431),
        'longitude' => (float) env('HRIS_OFFICE_LNG', 107.569842),
        'radius_m' => (float) env('HRIS_OFFICE_RADIUS', 100),
    ],
];
