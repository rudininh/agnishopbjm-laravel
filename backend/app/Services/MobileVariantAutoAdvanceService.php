<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class MobileVariantAutoAdvanceService
{
    private const ACTIVE_STATUSES = ['draft', 'running', 'submitted_unverified', 'under_review'];

    public function __construct(
        private readonly MobileVariantRunService $runs,
        private readonly MarketplaceTokenRefreshService $tokens,
        private readonly MobileVariantDeletionRunService $deletions,
    ) {}

    public function run(int $limit = 10, int $maxSteps = 16): array
    {
        $ids = DB::table('mobile_variant_guards as guards')
            ->join('mobile_variant_runs as runs', 'runs.id', '=', 'guards.run_id')
            ->whereIn('runs.status', self::ACTIVE_STATUSES)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('mobile_variant_queue')
                ->whereColumn('mobile_variant_queue.run_id', 'runs.id'))
            ->orderBy('runs.updated_at')
            ->limit($limit)
            ->pluck('runs.id');

        return $this->advance($ids, $maxSteps, false);
    }

    public function processQueue(int $limit = 10, int $maxSteps = 16): array
    {
        $this->runs->yieldManualSkuCorrections();
        $deletes = DB::table('mobile_variant_deletion_runs as d')
            ->join('mobile_variant_guards as g', 'g.delete_run_id', '=', 'd.id')
            ->whereNotNull('d.queued_at')->whereNull('g.run_id')
            ->whereIn('d.status', ['draft', 'running', 'reconciliation_required'])
            ->selectRaw("d.id as run_id, 'delete' as kind, COALESCE(d.checked_at, d.queued_at) as due_at, 0 as position_id");
        $ids = DB::table('mobile_variant_queue as q')
            ->join('mobile_variant_guards as g', 'g.run_id', '=', 'q.run_id')
            ->join('mobile_variant_runs as r', 'r.id', '=', 'q.run_id')
            ->whereNull('g.delete_run_id')
            ->whereIn('r.status', ['queued', ...self::ACTIVE_STATUSES])
            ->selectRaw("q.run_id, 'variant' as kind, COALESCE(q.checked_at, r.created_at) as due_at, q.id as position_id")
            ->unionAll($deletes)->orderBy('due_at')->orderBy('position_id')->limit($limit)->get();

        return $this->advance($ids, $maxSteps, true);
    }

    private function advance(iterable $ids, int $maxSteps, bool $automatic): array
    {
        $summary = ['checked' => 0, 'advanced' => 0, 'waiting' => 0, 'errors' => 0];

        foreach ($ids as $job) {
            $id = $automatic ? $job->run_id : $job;
            $deleting = $automatic && $job->kind === 'delete';
            $claim = $automatic ? Cache::lock('mobile-variant-queue:'.$id, 900) : null;
            if ($claim && ! $claim->get()) continue;
            $summary['checked']++;
            $notice = null;
            try {
                if ($automatic && !$deleting) {
                    if (! DB::table('mobile_variant_guards')->where('run_id', $id)->whereNull('delete_run_id')->exists()) continue;
                    DB::table('mobile_variant_runs')->where('id', $id)->where('status', 'queued')
                        ->update(['status' => 'draft', 'phase' => 'prepare', 'updated_at' => now()]);
                }
                $current = $deleting ? $this->deletions->show($id) : $this->runs->show($id);
                if ($deleting && (!$current['queued_by_server'] || !in_array($current['status'], ['draft', 'running', 'reconciliation_required'], true))) continue;
                if (!$deleting && ! $this->canAdvance($current)) {
                    $notice = 'Periksa data varian sebelum melanjutkan.';
                    $summary['waiting']++;
                    continue;
                }
                $refresh = $this->tokens->refreshDueTokens();
                $items = collect($refresh['items'] ?? [])->keyBy('account_key');
                foreach (MobileVariantRunService::ACCOUNT_KEYS as $account) {
                    if (($items->get($account)['status'] ?? null) !== 'ok') {
                        $notice = 'Koneksi akun '.$account.' belum siap. Server akan memeriksa kembali.';
                        $summary['waiting']++;
                        continue 2;
                    }
                }

                $advanced = false;
                if ($deleting && $maxSteps > 0) {
                    DB::table('mobile_variant_deletion_runs')->where('id', $id)
                        ->update(['checked_at' => now(), 'queue_notice' => null]);
                }
                for ($step = 0; $step < $maxSteps; $step++) {
                    if ($deleting) {
                        if (!in_array($current['status'], ['draft', 'running', 'reconciliation_required'], true)) break;
                        $next = $current['status'] === 'draft'
                            ? $this->deletions->prepare($id, true) : $this->deletions->step($id, true);
                        if ($current['phase'] === $next['phase'] && $current['status'] === $next['status']) break;
                        $advanced = true;
                        $current = $next;
                        if ($next['status'] === 'reconciliation_required') break;
                        continue;
                    }
                    if (!$this->canAdvance($current)) break;
                    // step() owns the per-run lock and reconciles any recorded attempt by readback.
                    $next = $this->runs->step($id);
                    $changed = $next['status'] !== $current['status'] || $next['phase'] !== $current['phase']
                        || ($next['progress'] ?? []) !== ($current['progress'] ?? []);
                    $advanced = $advanced || $changed;
                    if (! empty($next['step_notice'])) {
                        $notice = $next['step_notice'];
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
                $notice = 'Proses terputus. Server akan memeriksa kembali status terakhir.';
                $summary['errors']++;
            } finally {
                if ($claim) {
                    try {
                        if ($deleting) {
                            DB::table('mobile_variant_deletion_runs')->where('id', $id)
                                ->update(['checked_at' => now(), 'queue_notice' => $notice]);
                        } else {
                            DB::table('mobile_variant_queue')->where('run_id', $id)
                                ->update(['checked_at' => now(), 'notice' => $notice]);
                        }
                    } finally {
                        $claim->release();
                    }
                }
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
