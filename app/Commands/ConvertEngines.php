<?php

declare(strict_types=1);

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Engines;
use Config\Services;

/** Menampilkan status ketersediaan engine konversi. Exit code selalu 0. */
class ConvertEngines extends BaseCommand
{
    protected $group       = 'convert';
    protected $name        = 'convert:engines';
    protected $description = 'Menampilkan status engine konversi (ketersediaan, versi, alasan).';
    protected $usage       = 'convert:engines [--json]';
    protected $arguments   = [];
    protected $options     = [
        '--json' => 'Keluaran dalam format JSON.',
    ];

    /** Kunci engine => id converter yang memakainya. */
    private const ENGINE_CONVERTERS = [
        'magick'   => 'imagemagick',
        'soffice'  => 'libreoffice',
        'gs'       => 'ghostscript',
        'pdf2docx' => 'pdf2docx',
        'pandoc'   => 'pandoc',
    ];

    public function run(array $params)
    {
        $env        = Services::engineEnvironment();
        $converters = [];
        foreach (Services::converters() as $converter) {
            $converters[$converter->id()] = $converter;
        }

        $rows = [];
        foreach (array_keys(config(Engines::class)->engines) as $key) {
            $key         = (string) $key;
            $converterId = self::ENGINE_CONVERTERS[$key] ?? null;
            $status      = $converterId !== null && isset($converters[$converterId])
                ? $converters[$converterId]->status()
                : $env->status($key);

            $rows[] = [
                'engine'    => $key,
                'converter' => $converterId !== null && isset($converters[$converterId]) ? $converterId : '-',
                'available' => $status->available,
                'version'   => $status->version,
                'reason'    => $status->reason,
            ];
        }

        if (CLI::getOption('json') !== null) {
            CLI::write((string) json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return 0;
        }

        $table = array_map(static fn (array $r): array => [
            $r['engine'],
            $r['converter'],
            $r['available'] ? 'tersedia' : 'tidak tersedia',
            $r['version'] ?? '-',
            $r['reason'] ?? '-',
        ], $rows);

        CLI::table($table, ['Engine', 'Converter', 'Status', 'Versi', 'Alasan']);

        return 0;
    }
}
