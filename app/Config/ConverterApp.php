<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Batas dan lokasi penyimpanan aplikasi konversi.
 * Override lewat .env, mis. `converterApp.maxFileBytes = 52428800`.
 */
class ConverterApp extends BaseConfig
{
    /** Ukuran maksimum satu file (byte). Default 100 MB. */
    public int $maxFileBytes = 100 * 1024 * 1024;

    /** Total ukuran maksimum satu job (byte). Default 500 MB. */
    public int $maxJobBytes = 500 * 1024 * 1024;

    /** Jumlah file maksimum per job. */
    public int $maxFilesPerJob = 20;

    /** Umur data job sebelum dibersihkan (detik). Default 1 jam (aplikasi publik). */
    public int $ttlSeconds = 3600;

    /** Direktori dasar upload/work/out. */
    public string $storageBase = WRITEPATH . 'storage';

    /** Batas total penyimpanan (input + output semua job aktif, byte). Default 5 GB. Lewat batas: upload ditolak 503. */
    public int $maxTotalStorageBytes = 5 * 1024 * 1024 * 1024;

    /** Batas request per menit, dihitung terpisah per IP dan per owner_token (token bucket). */
    public int $uploadLimitPerMinute = 60;
    public int $jobCreateLimitPerMinute = 10;
    public int $readLimitPerMinute = 120;

    /** Awalan kunci cache throttler (diubah pada tes agar tidak berbagi hitungan). */
    public string $throttlePrefix = 'ypthr';

    /** Masa berlaku cookie owner_token (detik). Default 30 hari. */
    public int $ownerCookieSeconds = 2592000;

    /** Jumlah worker paralel. */
    public int $workerCount = 2;

    /** Konversi JPG/PNG/WEBP/GIF/BMP lewat ekstensi GD bila ImageMagick tidak terpasang. */
    public bool $gdImageFallback = true;
}
