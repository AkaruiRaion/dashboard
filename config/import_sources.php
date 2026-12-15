<?php

use App\Services\Dashboard\ImportFiles;

$sources = [];
foreach (['equipment' => 60, 'kpi' => 60, 'opim' => 30, 'ssz' => 15] as $source => $interval) {
    $prefix = 'SMB_'.strtoupper($source).'_';
    $sources[$source] = [
        'enabled' => filter_var(env($prefix.'ENABLED', false), FILTER_VALIDATE_BOOL),
        'directory' => env($prefix.'DIRECTORY', ''),
        'filename' => env($prefix.'FILENAME', ''),
        'interval' => (int) env($prefix.'INTERVAL', $interval),
        'format' => $source === 'opim' ? 'original' : 'xlsx',
        'year' => env($prefix.'YEAR'),
        'mode' => env($prefix.'MODE', 'skip'),
        'max_bytes' => (int) env($prefix.'MAX_BYTES', ImportFiles::maxBytes($source)),
        'ready' => env($prefix.'READY', ''),
        'stable' => filter_var(env($prefix.'STABLE', true), FILTER_VALIDATE_BOOL),
    ];
}

return [
    'quality_mssql' => [
        'enabled' => filter_var(env('QUALITY_SYNC_ENABLED', false), FILTER_VALIDATE_BOOL),
        'allow_production' => filter_var(env('QUALITY_SYNC_ALLOW_PRODUCTION', false), FILTER_VALIDATE_BOOL),
        'daily_time' => '03:00',
        'max_rows' => (int) env('QUALITY_SYNC_MAX_ROWS', 10000),
    ],
    'enabled' => filter_var(env('SMB_IMPORT_ENABLED', false), FILTER_VALIDATE_BOOL),
    'allow_production' => filter_var(env('SMB_IMPORT_ALLOW_PRODUCTION', false), FILTER_VALIDATE_BOOL),
    'sources' => $sources,
];
