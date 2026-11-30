<?php

namespace Config;

use App\Domain\Core\Converter;
use App\Domain\Core\FormatRegistry;
use App\Domain\Core\JobQueue;
use App\Domain\Core\RoutePlanner;
use App\Domain\Engines\ImageMagickConverter;
use App\Domain\Engines\LibreOfficeConverter;
use App\Domain\Infrastructure\EngineEnvironment;
use App\Domain\Infrastructure\ProcessRunner;
use App\Domain\Infrastructure\SqliteConnection;
use App\Domain\Infrastructure\StorageManager;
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
        ];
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

    /** Koneksi PDO SQLite untuk antrean (bukan koneksi database CI4). */
    public static function jobDatabase(bool $getShared = true): PDO
    {
        if ($getShared) {
            return static::getSharedInstance('jobDatabase');
        }

        $dir = WRITEPATH . 'database';
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new \RuntimeException('Folder database tidak dapat dibuat.');
        }

        return SqliteConnection::open($dir . DIRECTORY_SEPARATOR . 'yp_convert.sqlite');
    }

    public static function jobQueue(bool $getShared = true): JobQueue
    {
        if ($getShared) {
            return static::getSharedInstance('jobQueue');
        }

        return new JobQueue(static::jobDatabase());
    }
}