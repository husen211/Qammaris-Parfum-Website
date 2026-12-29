<?php

namespace App\Services;

/**
 * POS-PHOTO-02: the smallest product photo, for the product rows of Qammaris App (Daftar stok, Pembelian, Barang OTW).
 *
 * The App shows it in a 42 px box, so 128 px on the longest side stays sharp on a 3x phone screen; about 2 KB a photo
 * against 5 KB for the 320 px POS copy. Same rules and the same scheduler run as the POS thumbnails; only the size and
 * the directory (`media.product_list_thumbnail_directory`) differ.
 */
class ProductListThumbnails extends ProductThumbnails
{
    public const MAX_SIDE = 128;

    protected function directorySetting(): array
    {
        return ['product_list_thumbnail_directory', 'product-thumbs-128'];
    }

    protected function attemptPrefix(): string
    {
        return 'product-list-thumbnail-attempt:';
    }
}
