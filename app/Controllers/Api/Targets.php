<?php

namespace App\Controllers\Api;

use App\Libraries\PublicText;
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

                $targets[] = [
                    'format'    => $def->id,
                    'name'      => $def->name,
                    'category'  => $def->category,
                    'available' => $reason === null,
                    'reason'    => PublicText::scrub($reason),
                    'steps'     => $steps,
                ];
            }

            usort($targets, static fn (array $a, array $b): int => [$a['category'], $a['name']] <=> [$b['category'], $b['name']]);

            $actions = [];
            if (array_unique($sources) === ['pdf']) {
                $actions[] = ['action' => 'merge_pdf', 'available' => false, 'reason' => 'Segera hadir'];
            }
            $actions[] = ['action' => 'archive', 'available' => false, 'reason' => 'Segera hadir'];

            return $this->json([
                'job_id'  => $job['id'],
                'sources' => $sources,
                'targets' => $targets,
                'actions' => $actions,
            ]);
        });
    }
}
