<?php

return [

    /*
    | Limit upload "Supporting documents" di form appraisal.
    |
    | Default 10MB total per appraisal. Kalau large_upload.enabled = true, karyawan yang employee_id-nya
    | terdaftar di large_upload.employees (user yang login / yang meng-upload, bukan pemilik appraisal) memakai limit besar.
    | Daftar kosong = tidak ada yang mendapat limit besar.
    |
    | per_save_mb = total file baru dalam satu kali simpan. Harus di bawah limit request Cloudflare (100MB
    | untuk plan Free/Pro) dan post_max_size / upload_max_filesize PHP.
    |
    | Setelah mengubah .env di server jalankan: php artisan config:cache
    */

    'default_total_mb' => 10,

    'large_upload' => [
        'enabled' => (bool) env('APPRAISAL_LARGE_UPLOAD_ENABLED', false),
        'employees' => array_values(array_filter(array_map('trim', explode(',', (string) env('APPRAISAL_LARGE_UPLOAD_EMPLOYEES', ''))))),
        'total_mb' => (int) env('APPRAISAL_LARGE_UPLOAD_TOTAL_MB', 150),
        'per_save_mb' => (int) env('APPRAISAL_LARGE_UPLOAD_PER_SAVE_MB', 90),
    ],

];
