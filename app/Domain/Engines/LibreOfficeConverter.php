<?php

declare(strict_types=1);

namespace App\Domain\Engines;

use App\Domain\Core\ConversionCanceled;
use App\Domain\Core\ConversionEdge;
use App\Domain\Core\ConversionStep;
use App\Domain\Core\Converter;
use App\Domain\Core\EngineStatus;
use App\Domain\Infrastructure\EngineEnvironment;
use App\Domain\Infrastructure\ProcessRunner;
use RuntimeException;

/** Konversi dokumen Office lewat soffice headless. Sekuensial, profil per job, makro nonaktif. */
final class LibreOfficeConverter implements Converter
{
    private const ENGINE_KEY = 'soffice';

    private const TO_PDF = ['docx', 'doc', 'xlsx', 'xls', 'pptx', 'ppt', 'odt', 'ods', 'odp', 'rtf', 'txt', 'html'];

    private const OFFICE_PAIRS = [
        ['doc', 'docx'], ['docx', 'odt'], ['odt', 'docx'],
        ['xls', 'xlsx'], ['xlsx', 'ods'], ['ods', 'xlsx'],
        ['ppt', 'pptx'], ['pptx', 'odp'], ['odp', 'pptx'],
        ['docx', 'rtf'], ['rtf', 'docx'], ['docx', 'doc'],
        ['xlsx', 'xls'], ['pptx', 'ppt'],
        // Teks polos (file .txt atau hasil ekstraksi PDF) menjadi dokumen Office.
        ['txt', 'docx'], ['txt', 'odt'],
    ];

    /**
     * Nilai opsi --convert-to per format target. Tanpa tanda kutip: command dijalankan tanpa shell,
     * sehingga kutip akan ikut terkirim ke LibreOffice dan filter tidak dikenali.
     */
    private const FILTERS = [
        'pdf'  => 'pdf',
        'docx' => 'docx:MS Word 2007 XML',
        'doc'  => 'doc:MS Word 97',
        'odt'  => 'odt',
        'rtf'  => 'rtf',
        'txt'  => 'txt:Text',
        'html' => 'html',
        'xlsx' => 'xlsx:Calc MS Excel 2007 XML',
        'xls'  => 'xls:MS Excel 97',
        'ods'  => 'ods',
        'pptx' => 'pptx:Impress MS PowerPoint 2007 XML',
        'ppt'  => 'ppt:MS PowerPoint 97',
        'odp'  => 'odp',
    ];

    /** @var array<string,true>|null */
    private ?array $edgeIndex = null;

    public function __construct(
        private readonly EngineEnvironment $env,
        private readonly ProcessRunner $runner,
    ) {
    }

    public function id(): string
    {
        return 'libreoffice';
    }

    public function edges(): array
    {
        $edges = [];
        foreach (self::TO_PDF as $from) {
            $cost    = in_array($from, ['txt', 'html'], true) ? 15 : 10;
            $edges[] = new ConversionEdge($from, 'pdf', $this->id(), $cost);
        }
        foreach (self::OFFICE_PAIRS as [$from, $to]) {
            $edges[] = new ConversionEdge($from, $to, $this->id(), 15);
        }
        foreach (['docx', 'odt', 'rtf'] as $from) {
            foreach (['txt', 'html'] as $to) {
                $edges[] = new ConversionEdge($from, $to, $this->id(), 20);
            }
        }

        return $edges;
    }

    public function status(): EngineStatus
    {
        return $this->env->status(self::ENGINE_KEY);
    }

    public function maxParallelism(): int
    {
        return 1;
    }

    public function convert(ConversionStep $step, callable $onProgress): array
    {
        if (! $this->supports($step->from, $step->to)) {
            throw new RuntimeException("LibreOffice tidak mendukung konversi {$step->from} ke {$step->to}.");
        }
        if (! is_file($step->inputPath)) {
            throw new RuntimeException('File input tidak ditemukan atau bukan file biasa.');
        }

        $onProgress(0);

        $profileDir = rtrim($step->workDir, '/\\') . DIRECTORY_SEPARATOR . 'lo_profile';
        $this->prepareProfile($step->workDir);
        if (! is_dir($step->outputDir) && ! @mkdir($step->outputDir, 0775, true) && ! is_dir($step->outputDir)) {
            throw new RuntimeException('Folder output tidak dapat dibuat.');
        }

        $base      = bin2hex(random_bytes(8));
        $inputCopy = rtrim($step->workDir, '/\\') . DIRECTORY_SEPARATOR . $base . '.' . $step->from;
        if (! @copy($step->inputPath, $inputCopy)) {
            throw new RuntimeException('Gagal menyalin input ke folder kerja.');
        }

        try {
            $result = $this->runner->run(
                $this->buildCommand($step, $inputCopy),
                $step->workDir,
                $this->env->timeout(self::ENGINE_KEY),
                $step->isCanceled,
                1048576,
                ['HOME' => $profileDir],
            );
        } finally {
            @unlink($inputCopy);
        }

        if ($result->canceled) {
            $this->discardOutputs($step->outputDir, $base);
            throw new ConversionCanceled();
        }
        if ($result->timedOut) {
            $this->discardOutputs($step->outputDir, $base);
            throw new RuntimeException('LibreOffice melewati batas waktu.');
        }
        if ($result->exitCode !== 0) {
            $this->discardOutputs($step->outputDir, $base);
            $err = substr(trim($result->stderr), 0, 500);
            throw new RuntimeException("LibreOffice gagal (exit code {$result->exitCode}): {$err}");
        }

        $output = rtrim($step->outputDir, '/\\') . DIRECTORY_SEPARATOR . $base . '.' . $step->to;
        if (! is_file($output) || filesize($output) === 0) {
            throw new RuntimeException('LibreOffice tidak menghasilkan file output.');
        }

        $onProgress(100);

        return [$output];
    }

    /** @return list<string> */
    public function buildCommand(ConversionStep $step, string $inputCopy): array
    {
        $filter = self::FILTERS[$step->to] ?? $step->to;

        return [
            $this->env->path(self::ENGINE_KEY),
            '-env:UserInstallation=' . self::profileUrl($step->workDir),
            '--headless',
            '--invisible',
            '--nologo',
            '--nodefault',
            '--nolockcheck',
            '--norestore',
            '--convert-to',
            $filter,
            '--outdir',
            $step->outputDir,
            ProcessRunner::safeArg($inputCopy),
        ];
    }

    /** URL file:// untuk profil LibreOffice di dalam workDir (`file:///C:/...` di Windows). */
    public static function profileUrl(string $workDir): string
    {
        $path = rtrim(str_replace('\\', '/', $workDir), '/') . '/lo_profile';

        $prefix = '';
        if (preg_match('#^([A-Za-z]:)(/.*)?$#', $path, $m) === 1) {
            $prefix = '/' . $m[1];
            $path   = $m[2] ?? '';
        }

        $encoded = implode('/', array_map('rawurlencode', explode('/', $path)));

        return 'file://' . $prefix . ($encoded !== '' && $encoded[0] !== '/' ? '/' : '') . $encoded;
    }

    /** Membuat lo_profile dan menulis kebijakan makro (level VeryHigh, eksekusi dimatikan). */
    public function prepareProfile(string $workDir): void
    {
        $dir = rtrim($workDir, '/\\') . DIRECTORY_SEPARATOR . 'lo_profile' . DIRECTORY_SEPARATOR . 'user';
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException('Folder profil LibreOffice tidak dapat dibuat.');
        }

        $xcu = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<oor:items xmlns:oor="http://openoffice.org/2001/registry" xmlns:xs="http://www.w3.org/2001/XMLSchema" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">
<item oor:path="/org.openoffice.Office.Common/Security/Scripting"><prop oor:name="MacroSecurityLevel" oor:op="fuse"><value>3</value></prop></item>
<item oor:path="/org.openoffice.Office.Common/Security/Scripting"><prop oor:name="DisableMacrosExecution" oor:op="fuse"><value>true</value></prop></item>
</oor:items>
XML;

        if (@file_put_contents($dir . DIRECTORY_SEPARATOR . 'registrymodifications.xcu', $xcu) === false) {
            throw new RuntimeException('Gagal menulis konfigurasi profil LibreOffice.');
        }
    }

    /** Hapus file parsial <base>.* di folder output (nama dasar acak, hanya milik langkah ini). */
    private function discardOutputs(string $outputDir, string $base): void
    {
        foreach (glob(rtrim($outputDir, '/\\') . DIRECTORY_SEPARATOR . $base . '.*') ?: [] as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
    }

    private function supports(string $from, string $to): bool
    {
        if ($this->edgeIndex === null) {
            $this->edgeIndex = [];
            foreach ($this->edges() as $e) {
                $this->edgeIndex[$e->from . '>' . $e->to] = true;
            }
        }

        return isset($this->edgeIndex[$from . '>' . $to]);
    }
}
