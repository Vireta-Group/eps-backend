<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Library Digital Resource Storage
    |--------------------------------------------------------------------------
    | Cloud (AWS S3 / Cloudflare R2) or local disk used for digital library
    | resources. Set LIBRARY_STORAGE_DISK to "s3", "r2" or "local".
    */
    'storage_disk' => env('LIBRARY_STORAGE_DISK', 'local'),

    /*
    | Optional path to clamscan binary. When configured, uploads are also
    | scanned with ClamAV in addition to built-in signature heuristics.
    */
    'clamav_path' => env('LIBRARY_CLAMAV_PATH'),

    // Days a newly added digital resource is highlighted as "New Addition".
    'new_addition_days' => (int) env('LIBRARY_NEW_ADDITION_DAYS', 30),

    // Default reissue fee suggestion (Bangladesh Taka).
    'default_reissue_fee' => (float) env('LIBRARY_CARD_REISSUE_FEE', 100),
];
