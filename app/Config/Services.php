<?php

namespace Config;

use App\Domain\Core\Converter;
use App\Domain\Core\FormatRegistry;
use App\Domain\Core\JobQueue;
use App\Domain\Core\RoutePlanner;
use App\Domain\Engines\ArchiveTool;
use App\Domain\Engines\GdImageConverter;
use App\Domain\Engines\GhostscriptConverter;
use App\Domain\Engines\PandocConverter;
use App\Domain\Engines\ImageMagickConverter;
use App\Domain\Engines\LibreOfficeConverter;
use App\Domain\Engines\Pdf2DocxConverter;
use App\Domain\Engines\PdfMergeTool;
use App\Domain\Infrastructure\EngineEnvironment;
use App\Domain\Infrastructure\ProcessRunner;
use App\Domain\Infrastructure\MysqlConnection;
use App\Domain\Infrastructure\StorageManager;
use App\Libraries\OwnerContext;
use CodeIgniter\Config\BaseService;
use PDO;

/**
 * Services Configuration file.
 *
 * Services are simply other classes/libraries that the system uses
 * to do its job. This is used by CodeIgniter to allow the core of the
 * framework to be swapped out easily without affecting the usage within
 * the rest of your application.
 *
 * This file holds any application-specific services, or service overrides
 * that you might need. An example has been included with the general
 * method format you should use for your service methods. For more examples,
 * see the core Services file at system/Config/Services.php.
 */
class Services extends BaseService
{
    /*
     * public static function example($getShared = true)
     * {
     *     if ($getShared) {
     *         return static::getSharedInstance('example');
     *     }
     *
     *     return new \CodeIgniter\Example();
     * }
     */

    public static function processRunner(bool $getShared = true): ProcessRunner
    {
        if ($getShared) {
            return static::getSharedInstance('processRunner');
        }

        return new ProcessRunner();
    }

    public static function engineEnvironment(bool $getShared = true): EngineEnvironment
    {
        if ($getShared) {
            return static::getSharedInstance('engineEnvironment');
        }

        return new EngineEnvironment(config(Engines::class)->engines, static::processRunner());
    }

    /** Registry v1 yang disaring ke Formats::$enabled (urutan mengikuti daftar enabled). */
    public static function formatRegistry(bool $getShared = true): FormatRegistry
    {
        if ($getShared) {
            return static::getSharedInstance('formatRegistry');
        }

        $all      = FormatRegistry::default();
        $filtered = new FormatRegistry();
        foreach (config(Formats::class)->enabled as $id) {
            $def = $all->get((string) $id);
            if ($def !== null) {
                $filtered->register($def);
            }
        }

        return $filtered;
    }

    /** @return list<Converter> */
    public static function converters(bool $getShared = true): array
    {
        if ($getShared) {
            return static::getSharedInstance('converters');
        }

        $env    = static::engineEnvironment();
        $runner = static::processRunner();

        return [
            new ImageMagickConverter($env, $runner),
            new LibreOfficeConverter($env, $runner),
            new GhostscriptConverter($env, $runner),
            new Pdf2DocxConverter($env, $runner),
            new PandocConverter($env, $runner),
            new GdImageConverter(config(ConverterApp::class)->gdImageFallback),
        ];
    }

    /** Penggabung PDF (Ghostscript, engine key "gs"). */
    public static function pdfMergeTool(bool $getShared = true): PdfMergeTool
    {
        if ($getShared) {
            return static::getSharedInstance('pdfMergeTool');
        }

        return new PdfMergeTool(static::engineEnvironment(), static::processRunner());
    }

    /** Pembuat arsip: zip lewat ext-zip, 7z lewat binary (engine key "7z"). */
    public static function archiveTool(bool $getShared = true): ArchiveTool
    {
        if ($getShared) {
            return static::getSharedInstance('archiveTool');
        }

        return new ArchiveTool(static::engineEnvironment(), static::processRunner());
    }

    public static function routePlanner(bool $getShared = true): RoutePlanner
    {
        if ($getShared) {
            return static::getSharedInstance('routePlanner');
        }

        return new RoutePlanner(static::converters(), config(Engines::class)->priority);
    }

    public static function storageManager(bool $getShared = true): StorageManager
    {
        if ($getShared) {
            return static::getSharedInstance('storageManager');
        }

        return new StorageManager(config(ConverterApp::class)->storageBase);
    }

    /** Koneksi PDO MySQL untuk antrean (bukan koneksi query-builder CI4); nilai dari Config\Database::$default (.env). */
    public static function jobDatabase(bool $getShared = true): PDO
    {
        if ($getShared) {
            return static::getSharedInstance('jobDatabase');
        }

        $db = config(Database::class)->default;

        return MysqlConnection::open([
            'host'     => (string) $db['hostname'],
            'port'     => (int) ($db['port'] ?? 3306),
            'database' => (string) $db['database'],
            'username' => (string) $db['username'],
            'password' => (string) $db['password'],
            'charset'  => (string) ($db['charset'] ?? 'utf8mb4'),
        ]);
    }

    /** Identitas anonim request ini (diisi OwnerTokenFilter). */
    public static function ownerContext(bool $getShared = true): OwnerContext
    {
        if ($getShared) {
            return static::getSharedInstance('ownerContext');
        }

        return new OwnerContext();
    }

    public static function jobQueue(bool $getShared = true): JobQueue
    {
        if ($getShared) {
            return static::getSharedInstance('jobQueue');
        }

        return new JobQueue(static::jobDatabase());
    }
}