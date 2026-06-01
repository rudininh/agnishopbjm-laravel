import test from 'node:test'
import assert from 'node:assert/strict'
import { createVariantDeletionRunner } from '../src/pages/mobileVariantDeletionState.js'

const gita = 'shopee-gitacollectionbjm'
const tiktok = 'tiktok-agnishopbjm'
const agni = 'shopee-agnishopbjm'
const runId = 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a11'
const variant = { variant_id: '201', seller_sku: 'INT-100-PELANGI' }
const response = data => ({ data: { data } })
const shops = [gita, tiktok, agni]
const run = (status, extra = {}) => {
  const phase = extra.phase ?? ({ draft: 'prepare', ready: 'confirm', completed: 'complete', cancelled: 'cancelled' })[status] ?? gita
  const statuses = status === 'draft' ? ['waiting', 'waiting', 'waiting'] : shops.map((key, index) =>
    index < shops.indexOf(phase) ? 'verified' : 'present')
  const accounts = Object.fromEntries(shops.map((key, index) => [key, {
    account_key: key, status: statuses[index], attempted_at: statuses[index] === 'verified' ? '2026-12-13 08:00:00' : null,
    ...extra.accounts?.[key],
  }]))
  return {
    id: runId, source_product_id: '100', source_variant_id: '201', status, phase, revision: 'a'.repeat(64),
    can_prepare: ['draft', 'ready'].includes(status), can_confirm: status === 'ready',
    can_step: ['running', 'reconciliation_required'].includes(status), can_cancel: false,
    ...extra, accounts,
  }
}
const running = (extra = {}) => run('running', extra)

test('a refused preview checks for an active deletion before unlocking the next variant', async () => {
  let reads = 0
  let attempts = 0
  const runner = createVariantDeletionRunner({
    source: async () => { reads++; return response(null) },
    start: async () => {
      if (++attempts === 1) throw { response: { status: 409, data: { message: 'Relasi belum lengkap.' } } }
      return response(run('ready'))
    },
  }, null)
  await runner.selectProduct('100')
  await runner.start(variant)
  assert.equal(reads, 2)
  assert.equal(runner.state.needsStatusCheck, false)
  assert.equal(runner.state.error, 'Relasi belum lengkap.')
  await runner.start(variant)
  assert.equal(runner.state.run.status, 'ready')
})

test('local preview confirms once and leaves all marketplace steps to the queue', async () => {
  const calls = []
  const runner = createVariantDeletionRunner({
    source: async () => response(null),
    start: async payload => {
      assert.equal(payload.local_preview, true)
      assert.equal(payload.seller_sku, variant.seller_sku)
      return response(run('ready'))
    },
    confirm: async () => { calls.push('confirm'); return response(run('draft', { queued_by_server: true })) },
    step: async () => calls.push('step'),
  }, null)
  await runner.selectProduct('100')
  await runner.start(variant)
  await runner.confirm()
  assert.deepEqual(calls, ['confirm'])
  assert.equal(runner.state.run.queued_by_server, true)
})

test('start pins the Agni row and stores only its returned run ID', async () => {
  const storage = new Map()
  const runner = createVariantDeletionRunner({
    source: async () => response(null),
    start: async payload => {
      assert.equal(payload.source_product_id, '100')
      assert.equal(payload.source_variant_id, '201')
      assert.match(payload.request_key, /^[a-f0-9-]{36}$/)
      return response(run('draft'))
    },
  }, { setItem: (key, value) => storage.set(key, value) })
  await runner.selectProduct('100')
  await runner.start(variant)
  assert.equal(runner.state.run.status, 'draft')
  assert.deepEqual([...storage], [['mobile-variant-deletion:100', runId]])
})

test('reload reads the saved run using GET even when a pending account can proceed', async () => {
  const calls = []
  const runner = createVariantDeletionRunner({
    show: async id => { calls.push(['GET', id]); return response(running()) },
    step: async () => { calls.push(['POST']) },
  }, { getItem: () => runId })
  await runner.selectProduct('100')
  assert.deepEqual(calls, [['GET', runId]])
  assert.equal(runner.state.run.phase, gita)
})

test('an unknown step response requires a GET before the next explicit step', async () => {
  const calls = []
  const runner = createVariantDeletionRunner({
    show: async () => { calls.push('GET'); return response(running()) },
    step: async () => { calls.push('POST'); throw Object.assign(new Error(), { response: { status: 503 } }) },
  }, { getItem: () => runId })
  await runner.selectProduct('100')
  await runner.step()
  await runner.step()
  assert.equal(runner.state.needsStatusCheck, true)
  assert.deepEqual(calls, ['GET', 'POST'])
  await runner.refresh()
  assert.deepEqual(calls, ['GET', 'POST', 'GET'])
  await runner.step()
  assert.deepEqual(calls, ['GET', 'POST', 'GET', 'POST'])
})

test('concurrent step clicks share one dispatch and stop at an uncertain account', async () => {
  let finish
  let writes = 0
  const runner = createVariantDeletionRunner({
    show: async () => response(running()),
    step: async () => {
      writes++
      return new Promise(resolve => { finish = resolve })
    },
  }, { getItem: () => runId })
  await runner.selectProduct('100')
  const first = runner.step()
  const second = runner.step()
  await Promise.resolve()
  assert.equal(writes, 1)
  finish(response(run('reconciliation_required', { can_step: true,
    accounts: { [gita]: { attempted_at: '2026-12-13 08:00:00', status: 'uncertain' } } })))
  await Promise.all([first, second])
  await runner.step()
  assert.equal(writes, 1)
})

test('confirm sends the prepared revision and can advance past a shop where the SKU was already absent', async () => {
  const calls = []
  const runner = createVariantDeletionRunner({
    show: async () => response(run('ready', { can_confirm: true, revision: 'a'.repeat(64) })),
    confirm: async (id, payload) => { calls.push([id, payload]); return response(running()) },
    step: async () => {
      calls.push('step')
      return response(calls.length === 2 ? running({
        phase: tiktok,
        accounts: { [gita]: { status: 'already_absent', attempted_at: null } },
      }) : run('blocked', { phase: tiktok }))
    },
  }, { getItem: () => runId })
  await runner.selectProduct('100')
  await runner.confirm()
  assert.deepEqual(calls, [[runId, { revision: 'a'.repeat(64), confirm_delete: true, enqueue: true }], 'step', 'step'])
  assert.equal(runner.state.run.status, 'blocked')
})

test('leaving the page stops automatic continuation after the current step', async () => {
  let writes = 0
  let finish
  let notifyStarted
  const started = new Promise(resolve => { notifyStarted = resolve })
  const runner = createVariantDeletionRunner({
    show: async () => response(run('ready', { can_confirm: true, revision: 'a'.repeat(64) })),
    confirm: async () => response(running()),
    step: async () => {
      writes++
      if (writes > 1) return response(run('blocked'))
      notifyStarted()
      return new Promise(resolve => { finish = resolve })
    },
  }, { getItem: () => runId })
  await runner.selectProduct('100')
  const confirmed = runner.confirm()
  await started
  runner.dispose()
  finish(response(running({ phase: tiktok })))
  await confirmed
  assert.equal(writes, 1)
})

for (const [description, corrupt] of [
  ['unknown phase with no accounts', value => ({ ...value, phase: 'unknown', accounts: {} })],
  ['different run UUID', value => ({ ...value, id: 'b0eebc99-9c0b-4ef8-bb6d-6bb9bd380a11' })],
  ['skipped account phase', () => running({ phase: agni })],
  ['verified prior deletion without an attempt marker', value => ({
    ...value, accounts: { ...value.accounts, [gita]: { ...value.accounts[gita], attempted_at: null } },
  })],
  ['verified prior deletion with a malformed attempt timestamp', value => ({
    ...value, accounts: { ...value.accounts, [gita]: { ...value.accounts[gita], attempted_at: 'invalid timestamp' } },
  })],
  ['next account without evidence of previous deletion', value => ({
    ...value, accounts: { ...value.accounts, [gita]: { ...value.accounts[gita], status: 'present' } },
  })],
]) {
  test('pauses automatic deletion on a successful reply with ' + description, async () => {
    const calls = []
    const runner = createVariantDeletionRunner({
      show: async () => response(run('ready')),
      confirm: async () => { calls.push('confirm'); return response(running()) },
      step: async () => {
        calls.push('step')
        return response(calls.length === 2 ? corrupt(running({ phase: tiktok })) : run('blocked', { phase: tiktok }))
      },
    }, { getItem: () => runId })
    await runner.selectProduct('100')
    await runner.confirm()
    assert.deepEqual(calls, ['confirm', 'step'])
    assert.equal(runner.state.needsStatusCheck, true)
    assert.equal(runner.state.run.phase, gita)
  })
}
