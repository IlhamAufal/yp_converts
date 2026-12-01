<?php

namespace App\Controllers\Api;

use App\Domain\Engines\ArchiveTool;
use CodeIgniter\HTTP\ResponseInterface;

class Targets extends BaseApiController
{
    public function index(): ResponseInterface
    {
        return $this->guard(function (): ResponseInterface {
            $jobId = $this->request->getGet('job_id');
            if (! is_string($jobId) || $jobId === '') {
                $this->fail('missing_job_id', 'Parameter job_id wajib diisi.', 400);
            }

            $job = $this->ownedJob($jobId);
            if ($job['files'] === []) {
                $this->fail('no_files', 'Job belum memiliki file.', 422);
            }

            $sources = array_values(array_unique(array_map(
                static fn (array $f): string => strtolower((string) $f['source_format']),
                $job['files'],
            )));

            $planner  = $this->planner();
            $registry = $this->registry();
            $targets  = [];

            foreach ($planner->commonTargets($sources) as $format => $plans) {
                $def = $registry->get((string) $format);
                if ($def === null) { // tidak ada di Formats::$enabled
                    continue;
                }

                $reason = null;
                $steps  = 0;
                foreach ($plans as $plan) {
                    $steps  = max($steps, $plan->stepCount());
                    $reason ??= $planner->unavailableReason($plan);
                }
                if ($reason !== null) { // engine tidak terpasang: target tidak ditampilkan
                    continue;
                }

                $targets[] = [
                    'format'    => $def->id,
                    'name'      => $def->name,
                    'category'  => $def->category,
                    'available' => true,
                    'reason'    => null,
                    'steps'     => $steps,
                ];
            }

            usort($targets, static fn (array $a, array $b): int => [$a['category'], $a['name']] <=> [$b['category'], $b['name']]);

            $actions = [];
            if ($sources === ['pdf'] && service('pdfMergeTool')->status()->available) {
                $enough    = count($job['files']) >= 2;
                $actions[] = [
                    'action'    => 'merge_pdf',
                    'available' => $enough,
                    'reason'    => $enough ? null : 'Minimal 2 file PDF untuk digabung.',
                ];
            }

            // Arsip: zip hanya butuh ekstensi PHP; 7z butuh binary. Format tanpa engine tidak ditampilkan.
            $archive = service('archiveTool');
            $formats = [];
            foreach (ArchiveTool::FORMATS as $fmt) {
                if ($archive->status($fmt)->available) {
                    $formats[] = ['format' => $fmt, 'available' => true, 'reason' => null];
                }
            }
            if ($formats !== []) {
                $actions[] = [
                    'action'    => 'archive',
                    'available' => true,
                    'reason'    => null,
                    'formats'   => $formats,
                ];
            }

            return $this->json([
                'job_id'  => $job['id'],
                'sources' => $sources,
                'targets' => $targets,
                'actions' => $actions,
            ]);
        });
    }
}
