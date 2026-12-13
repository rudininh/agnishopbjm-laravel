import test from 'node:test'
import assert from 'node:assert/strict'
import { createVariantDeletionRunner } from '../src/pages/mobileVariantDeletionState.js'

const gita = 'shopee-gitacollectionbjm'
const tiktok = 'tiktok-agnishopbjm'
const variant = { variant_id: '201', seller_sku: 'INT-100-PELANGI' }
const response = data => ({ data: { data } })
const run = (status, extra = {}) => ({ id: 'run-1', source_product_id: '100', source_variant_id: '201',
  status, phase: gita, accounts: {}, ...extra })
const running = (extra = {}) => run('running', { can_step: true, ...extra })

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
  assert.deepEqual([...storage], [['mobile-variant-deletion:100', 'run-1']])
})

test('reload reads the saved run using GET even when a pending account can proceed', async () => {
  const calls = []
  const runner = createVariantDeletionRunner({
    show: async id => { calls.push(['GET', id]); return response(running()) },
    step: async () => { calls.push(['POST']) },
  }, { getItem: () => 'run-1' })
  await runner.selectProduct('100')
  assert.deepEqual(calls, [['GET', 'run-1']])
  assert.equal(runner.state.run.phase, gita)
})

test('an unknown step response requires a GET before the next explicit step', async () => {
  const calls = []
  const runner = createVariantDeletionRunner({
    show: async () => { calls.push('GET'); return response(running()) },
    step: async () => { calls.push('POST'); throw Object.assign(new Error(), { response: { status: 503 } }) },
  }, { getItem: () => 'run-1' })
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
  }, { getItem: () => 'run-1' })
  await runner.selectProduct('100')
  const first = runner.step()
  const second = runner.step()
  await Promise.resolve()
  assert.equal(writes, 1)
  finish(response(run('reconciliation_required', { can_step: true,
    accounts: { [gita]: { attempted_at: 'yesterday', status: 'uncertain' } } })))
  await Promise.all([first, second])
  await runner.step()
  assert.equal(writes, 1)
})

test('confirm sends the prepared revision and advances only through safe stages', async () => {
  const calls = []
  const runner = createVariantDeletionRunner({
    show: async () => response(run('ready', { can_confirm: true, revision: 'rev' })),
    confirm: async (id, payload) => { calls.push([id, payload]); return response(running()) },
    step: async () => {
      calls.push('step')
      return response(calls.length === 2 ? running({ phase: tiktok }) : run('blocked'))
    },
  }, { getItem: () => 'run-1' })
  await runner.selectProduct('100')
  await runner.confirm()
  assert.deepEqual(calls, [['run-1', { revision: 'rev', confirm_delete: true }], 'step', 'step'])
  assert.equal(runner.state.run.status, 'blocked')
})

test('leaving the page stops automatic continuation after the current step', async () => {
  let writes = 0
  let finish
  let notifyStarted
  const started = new Promise(resolve => { notifyStarted = resolve })
  const runner = createVariantDeletionRunner({
    show: async () => response(run('ready', { can_confirm: true, revision: 'rev' })),
    confirm: async () => response(running()),
    step: async () => {
      writes++
      if (writes > 1) return response(run('blocked'))
      notifyStarted()
      return new Promise(resolve => { finish = resolve })
    },
  }, { getItem: () => 'run-1' })
  await runner.selectProduct('100')
  const confirmed = runner.confirm()
  await started
  runner.dispose()
  finish(response(running({ phase: tiktok })))
  await confirmed
  assert.equal(writes, 1)
})
