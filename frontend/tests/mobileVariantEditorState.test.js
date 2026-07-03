import test from 'node:test'
import assert from 'node:assert/strict'
import { buildVariantSku, createVariantDraft, createVariantRunner } from '../src/pages/mobileVariantEditorState.js'

const product = { product_id: '9007199254741011', price_min: 15000 }
const variant = { variant_id: '89', seller_sku: 'LAMA', price: '17000', stock: 23, image_url: '/cached/variant.jpg' }
const run = { run_id: 'run-1', source_product_id: product.product_id, phase: 'prepare', status: 'draft', required_fields: [] }
const preparedAsset = '67720947-e307-40ba-b2f7-0803ca668f8c'
const replacementAsset = '9878cdd1-0433-4783-82dc-578dd931fdeb'
const response = data => ({ data: { data } })

function inMemoryStorage() {
  const entries = new Map()
  return {
    getItem: key => entries.get(key) ?? null,
    setItem: (key, value) => entries.set(key, value),
    removeItem: key => entries.delete(key),
    saved: () => [...entries.values()].map(value => JSON.parse(value)),
  }
}

test('uncertain cancellation keeps identity until recovery sees cancellation and looks up the current product', async () => {
  const storage = inMemoryStorage()
  const runner = createVariantRunner({
    source: async () => response({ ...run, can_cancel_draft: true }),
    cancelDraft: async () => { throw new Error('Offline') },
  }, storage)
  await runner.resume(product.product_id)
  await assert.rejects(runner.cancelDraft(), /Offline/)
  assert.equal(storage.saved()[0].runId, run.run_id)
  const recovered = createVariantRunner({
    show: async () => response({ ...run, status: 'cancelled', phase: 'cancelled' }),
    source: async () => response({ ...run, run_id: 'new' }),
  }, storage)
  await recovered.resume(product.product_id)
  assert.equal(recovered.state.run.run_id, 'new')
  assert.deepEqual(storage.saved(), [{ runId: 'new' }])
})

test('new add waits for a proven sibling price and weight while photos follow Agni', () => {
  const draft = createVariantDraft(product)
  assert.equal(draft.operation, 'add')
  assert.equal(draft.initialStock, 0)
  assert.deepEqual(draft.prices, { agni: '', gita: '', tiktok: '' })
  assert.equal(draft.weight, '')
  draft.setPhoto('agni', 'photo-a')
  assert.deepEqual(draft.photos, { agni: 'photo-a', gita: 'photo-a', tiktok: 'photo-a' })
})

test('uniform sibling defaults fill all prices and weight without replacing manual overrides', () => {
  const draft = createVariantDraft(product)
  draft.setPrice('gita', 12000)
  draft.setWeight('90')
  draft.applyModelDefaults({ price: 9999, sku_weight: { value: '80', unit: 'GRAM' }, source_count: 6 })
  assert.deepEqual(draft.prices, { agni: 9999, gita: 12000, tiktok: 9999 })
  assert.equal(draft.weight, '90')
  draft.setPrice('agni', 11000)
  draft.applyModelDefaults({ price: 9999, sku_weight: { value: '80', unit: 'GRAM' }, source_count: 6 })
  assert.deepEqual(draft.prices, { agni: 11000, gita: 12000, tiktok: 11000 })
})

test('builds seller SKU from one or two variation values using the Shopee template', () => {
  assert.equal(buildVariantSku('100', [{ value: 'Biru' }]), 'INT-100-BIRU')
  assert.equal(buildVariantSku('100', [{ value: 'Rose Gold' }, { value: 'M/XL' }]), 'INT-100-ROSE-GOLD-M-XL')
  assert.equal(buildVariantSku('100', [{ value: '***' }]), 'INT-100-X')
  assert.equal(buildVariantSku('100', [{ value: 'A/' }, { value: 'B' }]), 'INT-100-A-B')
  assert.equal(buildVariantSku('100', [{ value: 'ß' }]), 'INT-100-X')
  assert.equal(buildVariantSku('100', [{ value: '' }]), '')
})

test('add draft refreshes generated SKU until the operator edits it', () => {
  const draft = createVariantDraft(product)
  draft.updateSkuFromTiers([{ value: 'Biru' }])
  assert.equal(draft.sellerSku, 'INT-9007199254741011-BIRU')
  draft.updateSkuFromTiers([{ value: 'Merah' }])
  assert.equal(draft.sellerSku, 'INT-9007199254741011-MERAH')
  draft.setSellerSku('CUSTOM')
  draft.updateSkuFromTiers([{ value: 'Hijau' }])
  assert.equal(draft.sellerSku, 'CUSTOM')
})

test('edit keeps the existing SKU until a variation value changes, then follows the template', () => {
  const draft = createVariantDraft(product, variant)
  draft.updateSkuFromTiers([{ value: 'Merah' }])
  assert.equal(draft.sellerSku, 'LAMA')
  draft.updateSkuFromTiers([{ value: 'Rose Gold' }], true)
  assert.equal(draft.sellerSku, 'INT-9007199254741011-ROSE-GOLD')
  draft.setSellerSku('MANUAL')
  draft.updateSkuFromTiers([{ value: 'Biru' }], true)
  assert.equal(draft.sellerSku, 'MANUAL')
})

test('keeps explicit destination overrides when Agni changes', () => {
  const draft = createVariantDraft(product, variant)
  assert.equal(draft.photos.tiktok, '/cached/variant.jpg')
  draft.setPrice('gita', 17000)
  draft.setPhoto('tiktok', null)
  draft.setPrice('agni', 22000)
  draft.setPhoto('agni', 'photo-b')
  assert.deepEqual(draft.prices, { agni: 22000, gita: 17000, tiktok: 22000 })
  assert.deepEqual(draft.photos, { agni: 'photo-b', gita: 'photo-b', tiktok: null })
})

test('edit retains the original SKU and omits editable stock', () => {
  const draft = createVariantDraft(product, variant)
  assert.equal(draft.operation, 'edit')
  assert.equal(draft.productId, product.product_id)
  assert.equal(draft.variantId, '89')
  assert.equal(draft.sellerSku, 'LAMA')
  draft.sellerSku = 'BARU'
  assert.equal(draft.oldSellerSku, 'LAMA')
  assert.equal(draft.initialStock, null)
})

test('coalesces duplicate steps and excludes a different action while the request is pending', async () => {
  let finishStep
  let stepCount = 0
  const active = { ...run, phase: 'stock_recording', status: 'running' }
  const runner = createVariantRunner({
    source: async () => response(run),
    step: () => {
      stepCount++
      return new Promise(resolve => { finishStep = resolve })
    },
    correct: () => assert.fail('Correction raced with step'),
  }, inMemoryStorage())
  await runner.resume(product.product_id)
  const step = runner.step()
  assert.equal(runner.step(), step)
  await assert.rejects(runner.correct({ seller_sku: 'A' }))
  assert.equal(runner.state.busy, true)
  finishStep(response(active))
  assert.equal(await step, active)
  assert.equal(runner.state.busy, false)
  assert.equal(stepCount, 1)
})

test('saved queue identity belongs to queue details, not the next product form', async () => {
  const storage = inMemoryStorage()
  storage.setItem('mobile-variant-editor:' + product.product_id, JSON.stringify({ runId: run.run_id }))
  const automatic = { ...run, queued_by_server: true, status: 'running' }
  const api = { show: async () => response(automatic) }
  const form = createVariantRunner(api, storage)
  assert.equal(await form.resume(product.product_id), automatic)
  assert.equal(form.state.run, null)
  assert.deepEqual(storage.saved(), [])
  const details = createVariantRunner(api, null, { snapshot: automatic })
  await details.resume(product.product_id)
  assert.equal(details.state.run, automatic)
})

test('reload reads a saved run with GET and persists only run identity', async () => {
  const storage = inMemoryStorage()
  let requestKey
  const runner = createVariantRunner({
    start: async payload => {
      requestKey = payload.request_key
      return response({ ...run, message: 'ready' })
    },
  }, storage)
  await runner.start({ source_product_id: product.product_id, seller_sku: 'SKU', images: { agni: preparedAsset } })
  assert.match(requestKey, /^[\da-f-]{36}$/)
  assert.deepEqual(storage.saved(), [{ runId: run.run_id, requestKey }])
  const calls = []
  const fresh = createVariantRunner({
    show: async id => {
      calls.push(['GET run', id])
      return response(run)
    },
    step: () => assert.fail('Reload posted a step'),
  }, storage)
  assert.equal(await fresh.resume(product.product_id), run)
  assert.deepEqual(calls, [['GET run', run.run_id]])
})

test('uncertain step requires a status read and does not replay the POST', async () => {
  const calls = []
  const runner = createVariantRunner({
    source: async () => response(run),
    step: async () => {
      calls.push('POST step')
      throw new Error('timeout')
    },
    show: async () => {
      calls.push('GET run')
      return response({ ...run, status: 'submitted_unverified' })
    },
  }, inMemoryStorage())
  await runner.resume(product.product_id)
  await assert.rejects(runner.step(), /timeout/)
  assert.equal(runner.state.needsStatusCheck, true)
  await assert.rejects(runner.step())
  assert.equal((await runner.resume(product.product_id)).status, 'submitted_unverified')
  assert.deepEqual(calls, ['POST step', 'GET run'])
})

test('lost queue response recovers the exact request, even with a different active run on the product', async () => {
  const storage = inMemoryStorage()
  const producer = createVariantRunner({ start: async () => { throw Error('timeout') } }, storage)
  await assert.rejects(producer.start({ source_product_id: product.product_id }))
  const key = producer.state.requestKey
  const accepted = { ...run, queued_by_server: true, run_id: 'second', status: 'queued' }
  const runner = createVariantRunner({
    queuedRequest: async id => { assert.equal(id, key); return response(accepted) },
    source: async () => response({ ...run, queued_by_server: true }),
  }, storage)
  assert.equal(await runner.resume(product.product_id), accepted)
  assert.equal(runner.state.run, null)
  assert.equal(runner.state.requestKey, null)
  assert.deepEqual(storage.saved(), [])
})

test('lost legacy start response recovers via source GET without repeating start', async () => {
  const storage = inMemoryStorage()
  const producer = createVariantRunner({ start: async () => { throw new Error('connection lost') } }, storage)
  await assert.rejects(producer.start({ source_product_id: product.product_id }))
  assert.deepEqual(Object.keys(storage.saved()[0]), ['requestKey'])
  const fresh = createVariantRunner({
    queuedRequest: async () => response(null),
    source: async id => {
      assert.equal(id, product.product_id)
      return response(run)
    },
    start: () => assert.fail('Restarted creation on reload'),
  }, storage)
  assert.equal(await fresh.resume(product.product_id), run)
})

test('uploads before start with the draft key and replaces a corrective image using the run ID', async () => {
  const image = new Blob(['image'], { type: 'image/jpeg' })
  const storage = inMemoryStorage()
  let key
  const runner = createVariantRunner({
    source: async () => response(null),
    upload: async (uploaded, requestKey) => {
      assert.equal(uploaded, image)
      key = requestKey
      return response({ asset_id: preparedAsset })
    },
    start: async payload => {
      assert.equal(payload.request_key, key)
      return response(run)
    },
  }, storage)
  await runner.resume(product.product_id)
  assert.deepEqual(await runner.upload(image), { asset_id: preparedAsset })
  await runner.start({ source_product_id: product.product_id, images: { agni: preparedAsset } })
  const correction = { ...run, required_fields: ['images.agni'] }
  const fresh = createVariantRunner({
    source: async () => response(correction),
    replacementAsset: async (id, uploaded) => {
      assert.equal(id, run.run_id)
      assert.equal(uploaded, image)
      return response({ asset_id: replacementAsset })
    },
    correct: async (id, payload) => {
      assert.equal(id, run.run_id)
      assert.deepEqual(payload, { images: { agni: replacementAsset } })
      return response(run)
    },
  }, inMemoryStorage())
  await fresh.resume(product.product_id)
  assert.equal(fresh.state.requestKey, null)
  const asset = await fresh.upload(image)
  assert.equal(await fresh.correct({ images: { agni: asset.asset_id } }), run)
})

test('edit start omits the opening stock and preserves staged images', async () => {
  let sent
  const runner = createVariantRunner({
    start: async payload => {
      sent = payload
      return response(run)
    },
  }, inMemoryStorage())
  await runner.start({ operation: 'edit', source_product_id: product.product_id, initial_stock: null,
    images: { agni: preparedAsset, gita: null } })
  assert.equal(Object.hasOwn(sent, 'initial_stock'), false)
  assert.deepEqual(sent.images, { agni: preparedAsset, gita: null })
})

test('start rejects a preview URL before issuing a mutation or generating a key', async () => {
  const storage = inMemoryStorage()
  let sent = false
  const runner = createVariantRunner({
    start: async () => {
      sent = true
      return response(run)
    },
  }, storage)
  await assert.rejects(runner.start({ source_product_id: product.product_id, images: { agni: variant.image_url } }), /UUID/)
  assert.equal(sent, false)
  assert.deepEqual(storage.saved(), [])
  assert.equal(runner.state.needsStatusCheck, false)
})

test('correct rejects any non-UUID replacement without issuing the POST', async () => {
  let sent = false
  const runner = createVariantRunner({
    source: async () => response({ ...run, required_fields: ['images.agni'] }),
    correct: async () => {
      sent = true
      return response(run)
    },
  }, inMemoryStorage())
  await runner.resume(product.product_id)
  for (const asset of [variant.image_url, null]) {
    await assert.rejects(runner.correct({ images: { agni: asset } }), /UUID/)
  }
  assert.equal(sent, false)
})

test('upload rejects an invalid staged asset response', async () => {
  const runner = createVariantRunner({
    source: async () => response(null),
    upload: async () => response({ asset_id: variant.image_url }),
  }, inMemoryStorage())
  await runner.resume(product.product_id)
  await assert.rejects(runner.upload(new Blob(['image'])), /unggahan foto varian tidak valid/)
})

test('a successful empty recovery permits explicitly replacing a stale request key', async () => {
  const storage = inMemoryStorage()
  const keys = []
  const runner = createVariantRunner({
    queuedRequest: async () => response(null),
    source: async () => response(null),
    start: async payload => {
      keys.push(payload.request_key)
      if (keys.length < 3) throw new Error('No start response')
      return response(run)
    },
  }, storage)

  await assert.rejects(runner.start({ source_product_id: product.product_id, seller_sku: 'ORIGINAL' }))
  assert.equal(runner.reset(), false)
  assert.equal(await runner.resume(product.product_id), null)
  await assert.rejects(runner.start({ source_product_id: product.product_id, seller_sku: 'ORIGINAL' }))
  assert.equal(keys[0], keys[1])
  assert.equal(await runner.resume(product.product_id), null)
  assert.equal(runner.reset(), true)
  assert.deepEqual(storage.saved(), [])
  assert.equal(await runner.start({ source_product_id: product.product_id, seller_sku: 'CHANGED' }), run)
  assert.notEqual(keys[2], keys[1])
})
