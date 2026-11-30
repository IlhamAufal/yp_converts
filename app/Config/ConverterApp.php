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

    /** Umur data job sebelum dibersihkan (detik). Default 24 jam. */
    public int $ttlSeconds = 86400;

    /** Direktori dasar upload/work/out. */
    public string $storageBase = WRITEPATH . 'storage';

    /** Jumlah worker paralel. */
    public int $workerCount = 2;
}
