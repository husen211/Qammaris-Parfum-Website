<?php

return [
    'blog_disk' => env('BLOG_MEDIA_DISK', 'public'),
    'blog_resize' => env('BLOG_MEDIA_RESIZE', true),
    'product_disk' => env('PRODUCT_MEDIA_DISK', 'public'),
    'product_directory' => env('PRODUCT_MEDIA_DIRECTORY', 'products'),
    // POS-PHOTO-01: 320 px WebP copies of product photos for the Qammaris POS, on the product disk.
    'product_thumbnail_directory' => env('PRODUCT_THUMBNAIL_DIRECTORY', 'product-thumbs'),
    'migration_target_disk' => env('PRODUCT_MEDIA_TARGET_DISK', 'r2'),
    'manifest_disk' => env('PRODUCT_MEDIA_MANIFEST_DISK', 'local'),
    'manifest_directory' => env('PRODUCT_MEDIA_MANIFEST_DIRECTORY', 'media-migrations'),
];
