<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use DomainException;

final class MobileVariantScanBudget
{
    // Three account scans share one 900-second lease. Reserve time for in-flight
    // transport calls, identity checks, and persisting the result.
    private const SECONDS = 180;
    public const EXHAUSTED = 'Batas waktu pemeriksaan katalog tercapai. Identitas akun belum terbukti.';

    private CarbonImmutable $deadline;
    private float $monotonicDeadline;

    public function __construct()
    {
        $this->deadline = now()->toImmutable()->addSeconds(self::SECONDS);
        $this->monotonicDeadline = hrtime(true) / 1e9 + self::SECONDS;
    }

    public function expired(): bool
    {
        return now()->gte($this->deadline) || hrtime(true) / 1e9 >= $this->monotonicDeadline;
    }

    public function check(): void
    {
        if ($this->expired()) {
            throw new DomainException(self::EXHAUSTED);
        }
    }
}
