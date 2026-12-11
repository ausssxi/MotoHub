<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    // 在庫画像の参照先ディスク。'public'（ローカル）か 'r2_images'（R2）。
    // config 経由にすることで config:cache 済みでも切替が効く（config以外の env() は
    // config:cache 済み環境で .env を読まず常に既定値になるため）。
    'listing_image_disk' => env('LISTING_IMAGE_DISK', 'public'),

    // 車種画像（models/...）の参照先ディスク。listing_image_disk と同じ考え方。
    // 既定は 'public'（現状維持）。R2へアップロードし件数を確認したうえで
    // .env の MODEL_IMAGE_DISK=r2_images に切り替える。
    'model_image_disk' => env('MODEL_IMAGE_DISK', 'public'),

    // 品番の写真（parts/...）の参照先ディスク。listing_image_disk と同じ考え方。
    // ★ これは「自分で撮った写真」だけを置く場所。モールの画像は保存しない。
    'part_photo_disk' => env('PART_PHOTO_DISK', 'public'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => env('APP_URL').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        // Cloudflare R2（S3互換）。本番バックアップ保存先（spatie/laravel-backup）。
        // R2 は path-style エンドポイントを要求するため use_path_style_endpoint=true。
        'r2' => [
            'driver' => 's3',
            'key' => env('R2_ACCESS_KEY_ID'),
            'secret' => env('R2_SECRET_ACCESS_KEY'),
            'region' => env('R2_DEFAULT_REGION', 'auto'),
            'bucket' => env('R2_BUCKET'),
            'endpoint' => env('R2_ENDPOINT'),
            'use_path_style_endpoint' => env('R2_USE_PATH_STYLE_ENDPOINT', true),
            'throw' => false,
            'report' => false,
        ],

        // Cloudflare R2（S3互換）。在庫画像（listings/...）の退避先。
        // バックアップ用 r2 とは別バケット(motohub-images)・別資格情報(R2_IMAGES_*)。
        // 公開URLは Custom Domain https://img.motohub.jp（R2_IMAGES_URL）から生成する。
        // R2 は path-style エンドポイントを要求するため use_path_style_endpoint=true。
        'r2_images' => [
            'driver' => 's3',
            'key' => env('R2_IMAGES_ACCESS_KEY_ID'),
            'secret' => env('R2_IMAGES_SECRET_ACCESS_KEY'),
            'region' => env('R2_IMAGES_DEFAULT_REGION', 'auto'),
            'bucket' => env('R2_IMAGES_BUCKET'),
            'url' => env('R2_IMAGES_URL'),
            'endpoint' => env('R2_IMAGES_ENDPOINT'),
            'use_path_style_endpoint' => true,
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
