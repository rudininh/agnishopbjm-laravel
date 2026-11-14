# STB Scheduler Watchdog Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Prevent an STB order-sync command from blocking marketplace synchronization indefinitely and make missed sync intervals visible on the PC dashboard.

**Architecture:** Cron is the single STB scheduler. A background `timeout` wrapper bounds the order-sync command and retains Laravel's overlap lock. `StbRuntimeService` calculates staleness from the most recent completed `stb_order_sync` log; the dashboard shows the resulting healthy or overdue state without running a PC fallback.

**Tech Stack:** Laravel 11 scheduler and feature tests, Supervisor/cron deployment files, Vue 3.

## Global Constraints

- Stock Master remains the only stock source; no automatic PC failover writes are introduced.
- Scheduler and token secrets are never returned by status APIs or written to logs.
- STB runs only cron for Laravel scheduling; Supervisor continues to run the API and queue worker.
- Every external order-sync command has a finite wall-clock limit and leaves a short lease expiry after forced termination.

---

### Task 1: Expose order-sync staleness

**Files:**
- Modify: `backend/app/Services/StbRuntimeService.php`
- Modify: `backend/config/stb.php`
- Modify: `backend/.env.stb.example`
- Test: `backend/tests/Feature/MarketplaceOperationLeaseTest.php`

**Interfaces:**
- Produces `sync_watchdog` in `GET /api/runtime/stb-status` with `status`, `last_completed_at`, `overdue_seconds`, and a sanitized message.
- Consumes `stb.intervals.order_sync_minutes` and `stb.worker.order_sync_command_timeout_seconds`.

- [ ] **Step 1: Write the failing test**

```php
public function test_stb_status_marks_an_overdue_completed_order_sync_as_warning(): void
{
    Carbon::setTestNow('2026-11-15 06:00:00');
    Config::set('stb.intervals.order_sync_minutes', 1);
    Config::set('stb.worker.order_sync_command_timeout_seconds', 600);

    DB::table('marketplace_sync_logs')->insert([
        'source_marketplace' => 'stb_order_sync',
        'target_marketplace' => 'marketplace_orders',
        'status' => 'success',
        'message' => 'completed',
        'created_at' => '2026-11-15 05:45:00',
        'updated_at' => '2026-11-15 05:45:00',
    ]);

    $this->assertSame('warning', app(StbRuntimeService::class)->status()['sync_watchdog']['status']);
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `backend/vendor/bin/phpunit --filter=marks_an_overdue_completed_order_sync`

Expected: FAIL because `sync_watchdog` does not exist.

- [ ] **Step 3: Implement the minimal watchdog**

Calculate the allowed completion age as the configured command timeout plus two scheduled intervals. Return `ok`, `warning`, or `unknown`; never use heartbeat as evidence that an order sync completed.

- [ ] **Step 4: Run test to verify it passes**

Run: `backend/vendor/bin/phpunit --filter=marks_an_overdue_completed_order_sync`

Expected: PASS.

### Task 2: Bound scheduled execution and remove the duplicate scheduler

**Files:**
- Modify: `backend/routes/console.php`
- Modify: `deploy/stb/cron/agnishop-scheduler`
- Delete: `deploy/stb/supervisor/agnishop-scheduler.conf`
- Modify: `deploy/stb/install-armbian.sh`
- Modify: `deploy/stb/health-check.sh`
- Modify: `docs/STB_ARMBIAN_SYNC_WORKER.md`
- Modify: `docs/STB_CONFIG_REFERENCE.md`

**Interfaces:**
- Cron runs `schedule:run` once per minute with `flock`, writing scheduler output to `storage/logs/agnishop-scheduler.log`.
- Scheduled STB commands run in the background through GNU `timeout`; a timed-out order sync exits after `STB_ORDER_SYNC_COMMAND_TIMEOUT_SECONDS`.

- [ ] **Step 1: Add the failing watchdog test for a stale sync**

Use Task 1's test as the observable consequence of an uncompleted command. The status endpoint must expose the warning even while scheduler heartbeat remains current.

- [ ] **Step 2: Implement bounded order-sync execution**

Replace the STB `Schedule::command('agnishop:sync-orders ...')` event with a background `Schedule::exec()` command prefixed by:

```php
timeout --foreground --signal=TERM --kill-after=15s 600s <php> artisan agnishop:sync-orders --hours=24
```

Set its overlap TTL to at least the command timeout plus two minutes. Set the STB marketplace-operation lease default to one minute longer than the command timeout.

- [ ] **Step 3: Make cron the only scheduler**

Remove the `agnishop-scheduler` Supervisor program from installation and health checks. Cron uses a nonblocking file lock and records output to the STB scheduler log.

- [ ] **Step 4: Run focused verification**

Run: `backend/vendor/bin/phpunit --filter=MarketplaceOperationLeaseTest`

Expected: PASS.

### Task 3: Show the STB delay in the PC dashboard

**Files:**
- Modify: `frontend/src/pages/MarketplaceAutoSync.vue`
- Test: `frontend/tests/marketplaceAutoSyncState.test.js`

**Interfaces:**
- Reads `stbStatus.sync_watchdog` from the existing status endpoint.
- Shows the most recent completed STB order-sync time and explicit overdue warning.

- [ ] **Step 1: Write a failing frontend state test**

Assert a stale remote status is formatted as an operator warning rather than an online/healthy label.

- [ ] **Step 2: Implement the compact watchdog card**

Show `Normal`, `Terlambat`, or `Belum ada data` with the API message and last completed order-sync time. Do not add a button that runs stock sync from the PC.

- [ ] **Step 3: Run frontend verification**

Run: `npm --prefix frontend test -- marketplaceAutoSyncState.test.js && npm --prefix frontend run build`

Expected: PASS.

### Task 4: Deploy and verify on STB

**Files:**
- No source change beyond prior tasks.

- [ ] **Step 1: Install the updated cron file and Supervisor configuration**

Run the repository installer or copy updated deployment files, then `supervisorctl reread`, `supervisorctl update`, and restart cron.

- [ ] **Step 2: Confirm exactly two Supervisor programs remain**

Run `sudo supervisorctl status`; it must list `agnishop-api` and `agnishop-worker`, without `agnishop-scheduler`.

- [ ] **Step 3: Verify three consecutive STB completion logs**

Run `php artisan agnishop:runtime-status --json` and query the status endpoint after three minutes. `sync_watchdog.status` must be `ok` and `last_completed_at` must advance.
