import test from 'node:test'
import assert from 'node:assert/strict'
import { describeStbSyncWatchdog } from '../src/pages/marketplaceAutoSyncStbState.js'

test('describes an overdue STB sync as an operator warning', () => {
  assert.deepEqual(describeStbSyncWatchdog({
    status: 'warning',
    last_completed_at: '2026-11-15 05:45:00',
    overdue_seconds: 120,
    message: 'STB belum menyelesaikan order sync dalam batas waktu.'
  }), {
    label: 'Terlambat',
    badgeClass: 'error',
    detail: 'STB belum menyelesaikan order sync dalam batas waktu.',
    lastCompletedAt: '2026-11-15 05:45:00'
  })
})
