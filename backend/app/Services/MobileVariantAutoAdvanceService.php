<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Throwable;

class MobileVariantAutoAdvanceService
{
    private const ACTIVE_STATUSES = ['draft', 'running', 'submitted_unverified', 'under_review'];

    public function __construct(
        private readonly MobileVariantRunService $runs,
        private readonly MarketplaceTokenRefreshService $tokens,
    ) {}

    public function run(int $limit = 10, int $maxSteps = 16): array
    {
        $ids = DB::table('mobile_variant_guards as guards')
            ->join('mobile_variant_runs as runs', 'runs.id', '=', 'guards.run_id')
            ->whereIn('runs.status', self::ACTIVE_STATUSES)
            ->orderBy('runs.updated_at')
            ->limit($limit)
            ->pluck('runs.id');
        $summary = ['checked' => 0, 'advanced' => 0, 'waiting' => 0, 'errors' => 0];

        foreach ($ids as $id) {
            $summary['checked']++;
            try {
                $current = $this->runs->show($id);
                if (! $this->canAdvance($current)) {
                    $summary['waiting']++;
                    continue;
                }
                $refresh = $this->tokens->refreshDueTokens();
                $items = collect($refresh['items'] ?? [])->keyBy('account_key');
                foreach (MobileVariantRunService::ACCOUNT_KEYS as $account) {
                    if (($items->get($account)['status'] ?? null) !== 'ok') {
                        $summary['waiting']++;
                        continue 2;
                    }
                }

                $advanced = false;
                for ($step = 0; $step < $maxSteps && $this->canAdvance($current); $step++) {
                    // step() owns the per-run lock and reconciles any recorded attempt by readback.
                    $next = $this->runs->step($id);
                    $changed = $next['status'] !== $current['status'] || $next['phase'] !== $current['phase']
                        || ($next['progress'] ?? []) !== ($current['progress'] ?? []);
                    $advanced = $advanced || $changed;
                    if (! empty($next['step_notice'])) {
                        $current = $next;
                        break;
                    }
                    if (in_array($next['status'], ['submitted_unverified', 'under_review'], true) || ! $changed) {
                        $current = $next;
                        break;
                    }
                    $current = $next;
                }
                $summary[$advanced ? 'advanced' : 'waiting']++;
            } catch (Throwable $exception) {
                report($exception);
                $summary['errors']++;
            }
        }

        return $summary;
    }

    private function canAdvance(array $run): bool
    {
        return in_array($run['status'] ?? null, self::ACTIVE_STATUSES, true)
            && empty($run['required_fields'])
            && empty($run['can_repair_agni'])
            && (empty($run['can_amend_agni']) || ! empty($run['agni_amendment_submitted']));
    }
}
