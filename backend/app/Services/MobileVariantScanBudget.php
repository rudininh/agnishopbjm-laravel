<?php

namespace App\Services;

use Carbon\CarbonImmutable;

final class MobileVariantScanBudget
{
    // Account scans share one 900-second lease; TikTok may need two product
    // versions for each catalog item, so its scan receives a larger share.
    private const SECONDS = 180;
    public const EXHAUSTED = 'Batas waktu pemeriksaan katalog tercapai. Identitas akun belum terbukti.';

    private CarbonImmutable $deadline;
    private float $monotonicDeadline;

    public function __construct(int $seconds = self::SECONDS)
    {
        $this->deadline = now()->toImmutable()->addSeconds($seconds);
        $this->monotonicDeadline = hrtime(true) / 1e9 + $seconds;
    }

    public function expired(): bool
    {
        return now()->gte($this->deadline) || hrtime(true) / 1e9 >= $this->monotonicDeadline;
    }

    public function check(): void
    {
        if ($this->expired()) {
            throw new MobileVariantIncompleteRead(self::EXHAUSTED);
        }
    }
}
