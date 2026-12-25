import test from 'node:test'
import assert from 'node:assert/strict'
import { loadComponent, mount, tick } from './vueRendererSupport.js'
import { createPinia, setActivePinia } from 'pinia'
import { useAuthStore } from '../src/stores/authStore.js'
import { createServer } from 'vite'
import { shallowReactive } from 'vue'

const product = { product_id: '12', product_name: 'Kemeja', price_min: 12000, variants: [
  { variant_id: '22', variant_name: 'Merah', seller_sku: 'K-M', price: 13000, stock: 9 },
] }
const response = data => ({ data: { data } })
const run = (status, phase, extra = {}) => ({ run_id: 'saved', source_product_id: '12', operation: 'add',
  phase, status, accounts: {}, required_fields: [], ...extra })
const asset = '123e4567-e89b-12d3-a456-426614174000'
const cachedUrl = 'https://cdn.example.test/catalog/photo.jpg'
const cachedProduct = { ...product, variants: [{ ...product.variants[0], image_url: cachedUrl }] }
async function detail(t, overrides = {}, detailProduct = product, token = 'operator') {
  const previousStorage = globalThis.localStorage
  if (!previousStorage) globalThis.localStorage = { getItem: () => null, setItem() {}, removeItem() {} }
  t.after(() => { if (!previousStorage) delete globalThis.localStorage })
  setActivePinia(createPinia())
  useAuthStore().setToken(token)
  const api = { queue: async () => response([]), queuedRequest: async () => response(null),
    get: async url => ({ data: { success: true, data: url.endsWith('detail') ? detailProduct : [detailProduct],
    pagination: { current_page: 1, last_page: 1 } } }), source: async () => response(null),
    tiers: async () => response({ tiers: [{ name: 'Warna' }], variants: {
      '22': [{ name: 'Warna', value: 'Merah' }],
    } }), ...overrides }
  const view = mount(await loadComponent('../src/pages/MobileProductManagement.vue', api), {})
  t.after(() => view.app.unmount())
  await tick()
  const card = view.all().find(el => el.props.class === 'product-card')
  await card.props.onClick({ currentTarget: card })
  await tick()
  return view
}
function click(view, label) {
  const button = view.button(label)
  assert.ok(button, 'missing button ' + label)
  assert.ok(!button.props.disabled, 'disabled button ' + label)
  return button.props.onClick({ currentTarget: button })
}
const field = (view, name) => view.all().find(el => el.type === 'input' && el.props.name === name)
function fill(view, name, value) {
  const el = field(view, name)
  assert.ok(el, 'missing field ' + name)
  if (el.props.onInput) el.props.onInput({ target: { value } })
  else el.props['onUpdate:modelValue'](value)
}
const submit = view => view.all().find(el => el.type === 'form' && el.props.class === 'variant-form').props.onSubmit({ preventDefault() {} })

const automatic = (extra = {}) => run('queued', 'queued', { queued_by_server: true, seller_sku: 'K-A', variant_name: 'Abu', ...extra })

test('an older catalog request cannot overwrite newer product search results', async t => {
  let search
  t.mock.method(globalThis, 'setTimeout', (handler, delay) => { if (delay < 1000) search = handler; return 5 })
  t.mock.method(globalThis, 'clearTimeout', () => {})
  const requests = []
  const view = mount(await loadComponent('../src/pages/MobileProductManagement.vue', {
    queue: async () => response([]),
    get: async (url, { params }) => new Promise(resolve => requests.push({ params, resolve })),
  }), {})
  t.after(() => view.app.unmount())
  await tick()
  const input = view.all().find(el => el.props.class === 'search-input')
  input.props['onUpdate:modelValue']('peci')
  input.props.onInput()
  search()
  await tick()
  assert.equal(requests[1].params.search, 'peci')
  const result = data => ({ data: { success: true, data, pagination: { current_page: 1, last_page: 1 } } })
  requests[1].resolve(result([{ ...product, product_name: 'PECI Rajut' }]))
  await tick()
  requests[0].resolve(result([]))
  await tick()
  assert.match(view.text(view.root), /PECI Rajut/)
})

test('server can pause and resume the queue without submitting a variant', async t => {
  const writes = []
  const view = mount(await loadComponent('../src/components/MobileVariantQueue.vue', {
    worker: async () => response({ enabled: true }),
    setWorker: async enabled => { writes.push(enabled); return response({ enabled }) },
  }), { runs: [] })
  t.after(() => view.app.unmount())
  await tick()
  await click(view, 'Nonaktifkan worker'); await tick()
  await click(view, 'Aktifkan worker'); await tick()
  assert.deepEqual(writes, [false, true])
})

test('one product accepts consecutive adds and edits with fresh forms and keys while direct writes stay locked', async t => {
  const queue = [automatic()]
  const writes = []
  let tierReads = 0
  const view = await detail(t, {
    tiers: async () => {
      tierReads++
      return response({ tiers: [{ name: 'Warna' }], variants: { '22': [{ name: 'Warna', value: 'Merah' }] } })
    },
    source: async () => response(queue[0]),
    queue: async () => response([...queue]),
    start: async payload => {
      writes.push(payload)
      queue.unshift(automatic({ ...payload, run_id: String(writes.length) }))
      return response(queue[0])
    },
  })
  for (const color of ['Biru', 'Hijau']) {
    await click(view, 'Tambah Varian'); await tick()
    assert.equal(field(view, 'tier-value-0').value, '')
    fill(view, 'tier-value-0', color)
    fill(view, 'price-agni', '12000')
    fill(view, 'sku_weight', '90')
    await submit(view); await tick()
    assert.match(view.text(view.root), /masuk antrean/i)
  }
  assert.equal(tierReads, 1, 'consecutive additions reuse the current product tier names')
  await click(view, 'Edit Varian'); await tick()
  assert.equal(tierReads, 2, 'edits still read current marketplace values')
  await submit(view); await tick()
  assert.deepEqual(writes.map(row => row.seller_sku), ['INT-12-BIRU', 'INT-12-HIJAU', 'K-M'])
  assert.equal(new Set(writes.map(row => row.request_key)).size, 3)
  assert.equal(view.button('Hapus Varian').props.disabled, true)
  view.all().find(el => el.props.class === 'variant-header').props.onClick()
  await tick()
  assert.equal(view.button('💾 Simpan').props.disabled, true)
  assert.equal(view.button('Jalankan proses sekarang'), undefined)
})

test('queue details use the exact run, allow corrections, and never post a browser step', async t => {
  let current = automatic({ status: 'blocked', phase: 'blocked', required_fields: ['seller_sku'],
    queue_notice: 'Periksa SKU yang sama.', accounts: {
      'shopee-agnishopbjm': { status: 'verified' }, 'shopee-gitacollectionbjm': { status: 'skipped' },
      'tiktok-agnishopbjm': { status: 'blocked' },
    } })
  const writes = []
  const view = await detail(t, {
    queue: async () => response([current]),
    show: async id => { assert.equal(id, 'saved'); return response(current) },
    correct: async (id, values) => {
      writes.push([id, values])
      current = automatic({ status: 'submitted_unverified', phase: 'agni_mutating', required_fields: [] })
      return response(current)
    },
    step: async () => { writes.push('unexpected step') },
  })
  await click(view, '✕'); await tick()
  const panel = view.all().find(el => el.props['aria-label'] === 'Antrean Proses')
  assert.ok(panel)
  assert.match(view.text(panel), /K-A.*Terverifikasi.*Dilewati.*Perlu tindakan/)
  assert.match(view.text(panel), /Periksa SKU yang sama/)
  await click(view, 'Lihat detail'); await tick()
  fill(view, 'seller_sku', 'FIXED')
  await submit(view); await tick()
  await click(view, 'Periksa status'); await tick()
  assert.deepEqual(writes, [['saved', { seller_sku: 'FIXED' }]])
  assert.equal(view.button('Jalankan proses sekarang'), undefined)
  await click(view, 'Tutup editor'); await tick()
  assert.equal(view.all().find(el => el.props.role === 'dialog'), undefined)
})

test('queue wakes on foreground, recovers offline and tracks marketplace status without a click', async t => {
  const doc = new EventTarget()
  const win = new EventTarget()
  const previous = { document: globalThis.document, window: globalThis.window }
  globalThis.document = doc
  globalThis.window = win
  t.after(() => Object.assign(globalThis, previous))
  let poll, delay, reads = 0
  t.mock.method(globalThis, 'setTimeout', (fn, ms) => { poll = fn; delay = ms; return 7 })
  t.mock.method(globalThis, 'clearTimeout', () => {})
  const view = await detail(t, { queue: async () => {
    reads++
    if (reads === 1) return response([])
    if (reads === 3) throw Error('Offline')
    return response([automatic({ status: 'running', accounts: {
      'shopee-agnishopbjm': { status: reads === 2 ? 'running' : 'verified' },
    } })])
  } })
  const panel = view.all().find(el => el.props['aria-label'] === 'Antrean Proses')
  assert.match(view.text(panel), /Terakhir diperiksa/)
  doc.hidden = true
  doc.dispatchEvent(new Event('visibilitychange'))
  await poll()
  assert.equal(reads, 1)
  doc.hidden = false
  doc.dispatchEvent(new Event('visibilitychange')); await tick()
  assert.match(view.text(panel), /Sedang diproses/)
  assert.equal(delay, 2000)
  await poll(); await tick()
  assert.match(view.text(panel), /Sedang diproses/)
  assert.match(view.text(panel), /mencoba lagi/i)
  win.dispatchEvent(new Event('online')); await tick()
  assert.match(view.text(panel), /Terverifikasi/)
  assert.doesNotMatch(view.text(panel), /mencoba lagi/i)
})

test('queue polling refreshes completed variants but preserves an in-progress draft', async t => {
  let poll
  t.mock.method(globalThis, 'setTimeout', (handler, delay) => { if (delay === 2000) poll = handler; return 5 })
  t.mock.method(globalThis, 'clearTimeout', () => {})
  let current = automatic()
  const view = await detail(t, {
    queue: async () => response([current]),
    get: async url => ({ data: { success: true, data: url.endsWith('detail') ?
      (current.status === 'queued' ? product : { ...product, variants: [...product.variants,
        { variant_id: '34', variant_name: 'Abu', seller_sku: 'K-A-NEW' }] }) : [product],
      pagination: { current_page: 1, last_page: 1 } } }),
  })
  await click(view, 'Tambah Varian'); await tick()
  fill(view, 'tier-value-0', 'Cokelat')
  current = automatic({ status: 'partial', phase: 'completed' })
  assert.equal(typeof poll, 'function')
  await poll(); await tick()
  assert.equal(field(view, 'tier-value-0').value, 'Cokelat')
  await click(view, 'Tutup editor'); await tick()
  assert.match(view.text(view.root), /K-A-NEW/)
  assert.equal(view.button('Hapus Varian').props.disabled, false)
})

test('visitor can open variant editor and recover status without login', async t => {
  let lookups = 0
  const view = await detail(t, { source: async () => { lookups++; return response(null) } }, product, null)
  assert.equal(lookups, 1)
  assert.match(view.text(view.root), /Kemeja/)
  assert.match(view.text(view.root), /Kelola varian di 3 marketplace/)
  assert.ok(view.button('Tambah Varian'))
  assert.ok(!view.all().some(el => el.type === 'a' && el.props.href === '/login'))
})

test('editor entry is visible before selecting a product and each card explains the next step', async t => {
  const view = await detail(t)
  assert.match(view.text(view.root), /Kelola varian di 3 marketplace/)
  const card = view.all().find(el => el.props.class === 'product-card')
  assert.match(view.text(card), /Buka untuk tambah, edit, atau hapus varian/)
  assert.ok(view.all().some(el => el.type === 'a' && el.props.href === '#agni-product-search'))
})

test('new variant uses live Agni tier names and fills SKU from entered values', async t => {
  const view = await detail(t, { tiers: async () => response({ tiers: [{ name: 'Warna' }, { name: 'Ukuran' }], variants: {} }) })
  await click(view, 'Tambah Varian'); await tick()
  assert.equal(field(view, 'tier-name-0'), undefined)
  assert.equal(field(view, 'tier-name-1'), undefined)
  assert.match(view.text(view.root), /Warna/)
  assert.match(view.text(view.root), /Ukuran/)
  fill(view, 'tier-value-0', 'Rose Gold')
  fill(view, 'tier-value-1', 'M/XL')
  await tick()
  assert.equal(field(view, 'seller_sku').props.value, 'INT-12-ROSE-GOLD-M-XL')
  fill(view, 'seller_sku', 'CUSTOM')
  fill(view, 'tier-value-1', 'L')
  await tick()
  assert.equal(field(view, 'seller_sku').props.value, 'CUSTOM')
})

test('uniform Agni models fill new variant prices and weight while a Gita override stays independent', async t => {
  let input
  const defaults = { price: 9999, sku_weight: { value: '80', unit: 'GRAM' }, source_count: 6 }
  const view = await detail(t, {
    tiers: async () => response({ tiers: [{ name: 'Warna' }], variants: {}, model_defaults: defaults }),
    upload: async () => response({ asset_id: asset }),
    start: async payload => { input = payload; return response(run('blocked', 'blocked')) },
  })
  await click(view, 'Tambah Varian'); await tick()
  assert.equal(field(view, 'price-agni')?.value, 9999)
  assert.equal(field(view, 'price-gita')?.value, 9999)
  assert.equal(field(view, 'sku_weight')?.value, '80')
  assert.match(view.text(view.root), /6 varian/)
  fill(view, 'price-gita', '12000')
  fill(view, 'tier-value-0', 'Biru')
  await field(view, 'image-agni').props.onChange({ target: { files: [new Blob(['image'], { type: 'image/png' })] } })
  await submit(view); await tick()
  assert.deepEqual(input.prices, { agni: 9999, gita: 12000, tiktok: 9999 })
  assert.deepEqual(input.sku_weight, { value: '80', unit: 'GRAM' })
})

test('mixed Agni models leave new variant price and weight for manual entry', async t => {
  let writes = 0
  const view = await detail(t, { tiers: async () => response({ tiers: [{ name: 'Warna' }], variants: {}, model_defaults: null }),
    start: async () => { writes++ } })
  await click(view, 'Tambah Varian'); await tick()
  assert.equal(field(view, 'price-agni')?.value, '')
  assert.equal(field(view, 'sku_weight')?.value, '')
  await submit(view); await tick()
  assert.equal(writes, 0)
  assert.match(view.text(view.root), /isi harga dan berat/i)
})

test('failed Agni tier read blocks saving instead of guessing tier names', async t => {
  let writes = 0
  const view = await detail(t, { tiers: async () => { throw new Error('Shopee tidak tersedia') },
    start: async () => { writes++ } })
  await click(view, 'Tambah Varian'); await tick()
  assert.match(view.text(view.root), /Shopee tidak tersedia/)
  assert.equal(field(view, 'tier-name-0'), undefined)
  assert.equal(view.button('Simpan varian').props.disabled, true)
  await submit(view); await tick()
  assert.equal(writes, 0)
})

test('a stale browser token does not redirect the public editor route', async t => {
  const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' })
  t.after(() => server.close())
  const { mobileVariantService } = await server.ssrLoadModule('/src/services/index.js')
  const { default: api } = await server.ssrLoadModule('/src/services/api.js')
  const previousWindow = globalThis.window
  globalThis.window = { location: { pathname: '/mobile/kelola-produk', href: '/mobile/kelola-produk' } }
  t.after(() => { globalThis.window = previousWindow })
  let lookups = 0
  api.defaults.adapter = config => {
    lookups++
    return Promise.reject(Object.assign(new Error('Expired'), { config, response: { status: 401 } }))
  }
  const view = await detail(t, { source: id => mobileVariantService.source(id) })
  assert.equal(lookups, 1)
  assert.equal(window.location.href, '/mobile/kelola-produk')
  assert.match(view.text(view.root), /Kemeja/)
  assert.match(view.text(view.root), /Status tersimpan sedang diperiksa otomatis/)
  assert.ok(!view.all().some(el => el.type === 'a' && el.props.href === '/login'))
})

test('variant step waits through the complete three-account catalog budget', async t => {
  const previousStorage = globalThis.localStorage
  globalThis.localStorage = { getItem: () => null, setItem() {}, removeItem() {} }
  t.after(() => { globalThis.localStorage = previousStorage })
  setActivePinia(createPinia())
  const server = await createServer({ server: { middlewareMode: true }, appType: 'custom' })
  t.after(() => server.close())
  const { mobileVariantService } = await server.ssrLoadModule('/src/services/index.js')
  const { default: api } = await server.ssrLoadModule('/src/services/api.js')
  const previous = api.defaults.adapter
  t.after(() => { api.defaults.adapter = previous })
  let timeout
  api.defaults.adapter = config => {
    timeout = config.timeout
    return Promise.resolve({ data: { data: {} }, status: 200, config })
  }

  await mobileVariantService.step('test-run')
  assert.ok(timeout >= 900000, `step timeout ${timeout}ms is shorter than the catalog budget`)
})

test('adding a two-level variant submits zero stock, independent prices and uploaded photo IDs then steps serially', async t => {
  let input
  const calls = []
  const view = await detail(t, {
    source: async () => { calls.push('lookup'); return response(null) },
    tiers: async () => response({ tiers: [{ name: 'Warna' }, { name: 'Ukuran' }], variants: {} }),
    upload: async () => { calls.push('upload'); return response({ asset_id: asset }) },
    start: async payload => { calls.push('start'); input = payload; return response(run('draft', 'prepare')) },
    step: async () => { calls.push('step'); return response(run('completed', 'completed')) },
  })
  await click(view, 'Tambah Varian'); await tick()
  fill(view, 'tier-value-0', 'Biru')
  fill(view, 'tier-value-1', 'M')
  fill(view, 'seller_sku', 'K-BM')
  fill(view, 'price-gita', '15000'); fill(view, 'price-agni', '14000')
  fill(view, 'sku_weight', '80')
  const photo = field(view, 'image-agni')
  await photo.props.onChange({ target: { files: [new Blob(['image'], { type: 'image/png' })] } }); await tick()
  await submit(view); await tick()
  assert.deepEqual(calls, ['lookup', 'upload', 'start'])
  await click(view, 'Jalankan proses sekarang'); await tick()
  assert.deepEqual(calls, ['lookup', 'upload', 'start', 'step'])
  assert.deepEqual(input.variation_values, [{ name: 'Warna', value: 'Biru' }, { name: 'Ukuran', value: 'M' }])
  assert.equal(input.initial_stock, 0)
  assert.deepEqual(input.prices, { agni: 14000, gita: 15000, tiktok: 14000 })
  assert.deepEqual(input.sku_weight, { value: '80', unit: 'GRAM' })
  assert.deepEqual(input.images, { agni: asset, gita: asset, tiktok: asset })
  assert.equal(input.seller_sku, 'K-BM')
})

test('editing from the variant row retains identity and omits stock and unrequested measurements', async t => {
  let input
  const view = await detail(t, { start: async payload => { input = payload; return response(run('blocked', 'blocked')) } })
  await click(view, 'Edit Varian'); await tick()
  assert.match(view.text(view.root), /SKU lama.*K-M/)
  assert.equal(field(view, 'initial_stock'), undefined)
  assert.equal(field(view, 'sku_weight'), undefined)
  fill(view, 'tier-value-0', 'Merah')
  fill(view, 'seller_sku', 'NEW')
  await submit(view); await tick()
  assert.equal(input.source_variant_id, '22')
  assert.equal(input.operation, 'edit')
  assert.equal(Object.hasOwn(input, 'initial_stock'), false)
  assert.equal(Object.hasOwn(input, 'images'), false)
})

test('opening a product with an uncertain run restores account outcomes and locks legacy price writes', async t => {
  const calls = []
  const saved = run('under_review', 'tiktok_mutating', { accounts: {
    'shopee-agnishopbjm': { status: 'verified' }, 'shopee-gitacollectionbjm': { status: 'skipped', message: 'Produk tujuan tidak ditemukan.' },
    'tiktok-agnishopbjm': { status: 'under_review' },
  } })
  const view = await detail(t, { source: async () => { calls.push('source'); return response(saved) },
    show: async () => { calls.push('show'); return response(saved) },
    step: async () => { calls.push('step'); return response(run('submitted_unverified', 'tiktok_mutating', {
      accounts: { 'tiktok-agnishopbjm': { status: 'submitted_unverified' } },
    })) } })
  assert.deepEqual(calls, ['source'])
  assert.match(view.text(view.root), /Terverifikasi/)
  assert.match(view.text(view.root), /Dilewati/)
  assert.match(view.text(view.root), /Menunggu peninjauan/)
  assert.ok(!view.button('Tambah Varian') || view.button('Tambah Varian').props.disabled)
  await click(view, 'Periksa status'); await tick()
  assert.deepEqual(calls, ['source', 'show', 'step'])
  assert.match(view.text(view.root), /Hasil belum pasti/)
})

test('open editor refreshes an uncertain run without a status-button click or marketplace step', async t => {
  let timer
  let reads = 0
  let steps = 0
  t.mock.method(globalThis, 'setTimeout', (callback, delay) => {
    if (delay === 5000) timer = callback
    return 123
  })
  t.mock.method(globalThis, 'clearTimeout', () => {})
  const pending = run('submitted_unverified', 'agni_mutating')
  const view = await detail(t, {
    source: async () => response(pending),
    show: async () => { reads++; return response(run('completed', 'completed')) },
    step: async () => { steps++; return response(pending) },
  })
  assert.equal(typeof timer, 'function')
  timer(); await tick()
  assert.equal(reads, 1)
  assert.equal(steps, 0)
  assert.ok(view.button('Selesai'))
})

test('completed background variant run reloads the product catalog in the open modal', async t => {
  let timer
  let detailReads = 0
  t.mock.method(globalThis, 'setTimeout', (callback, delay) => {
    if (delay === 5000) timer = callback
    return 123
  })
  t.mock.method(globalThis, 'clearTimeout', () => {})
  const refreshed = { ...product, variants: [...product.variants, {
    variant_id: '33', variant_name: 'Mandai', seller_sku: 'INT-12-MANDAI', price: 20000, stock: 1,
  }] }
  const view = await detail(t, {
    get: async url => {
      const isDetail = url.endsWith('detail')
      if (isDetail) detailReads++
      const data = isDetail ? (detailReads === 1 ? product : refreshed) : [product]
      return { data: { success: true, data, pagination: { current_page: 1, last_page: 1 } } }
    },
    source: async () => response(run('submitted_unverified', 'agni_mutating')),
    show: async () => response(run('completed', 'completed')),
  })
  assert.doesNotMatch(view.text(view.root), /INT-12-MANDAI/)
  timer(); await tick(); await tick()
  assert.equal(detailReads, 2)
  await click(view, 'Selesai'); await tick()
  assert.match(view.text(view.root), /INT-12-MANDAI/)
})

test('a recovered correction uploads only the offered account image before continuing', async t => {
  let corrected
  const view = await detail(t, { source: async () => response(run('blocked', 'blocked', { required_fields: ['images.gita'],
    accounts: { 'shopee-gitacollectionbjm': { status: 'blocked' } } })),
    replacementAsset: async id => { assert.equal(id, 'saved'); return response({ asset_id: asset }) },
    correct: async (id, data) => { corrected = data; return response(run('partial', 'completed')) } })
  assert.match(view.text(view.root), /Perlu tindakan/)
  assert.equal(field(view, 'image-agni'), undefined)
  await field(view, 'image-gita').props.onChange({ target: { files: [new Blob(['img'], { type: 'image/png' })] } }); await tick()
  await submit(view); await tick()
  assert.deepEqual(corrected, { images: { gita: asset } })
})

test('SKU measurements appear only when the product contract requests them', async t => {
  let input
  const view = await detail(t, { start: async payload => { input = payload; return response(run('blocked', 'blocked')) } },
    { ...product, required_fields: ['sku_weight', 'sku_dimensions'] })
  await click(view, 'Tambah Varian'); await tick()
  fill(view, 'tier-value-0', 'Kuning'); fill(view, 'seller_sku', 'SKU')
  fill(view, 'price-agni', '12000')
  fill(view, 'sku_weight', '125'); fill(view, 'length', '12'); fill(view, 'width', '9'); fill(view, 'height', '4')
  await submit(view); await tick()
  assert.deepEqual(input.sku_weight, { value: '125', unit: 'GRAM' })
  assert.deepEqual(input.sku_dimensions, { length: '12', width: '9', height: '4', unit: 'CENTIMETER' })
})


test('manual process button finishes consecutive successful Shopee mutations within a single phase', async t => {
  let steps = 0
  const view = await detail(t, { start: async () => response(run('running', 'agni_mutating')),
    step: async () => response(++steps < 3 ? run('running', 'agni_mutating') : run('completed', 'completed')) })
  await click(view, 'Edit Varian'); await tick()
  fill(view, 'tier-value-0', 'Merah')
  await submit(view); await tick()
  assert.equal(steps, 0)
  await click(view, 'Jalankan proses sekarang'); await tick()
  assert.equal(steps, 3)
  assert.ok(view.button('Selesai'))
})

test('a correction requires a replacement upload even when the expired draft photo was staged in this tab', async t => {
  let writes = 0
  const view = await detail(t, {
    upload: async () => response({ asset_id: asset }),
    start: async () => response(run('blocked', 'blocked', { required_fields: ['images.gita'] })),
    correct: async () => { writes++; return response(run('completed', 'completed')) },
  })
  await click(view, 'Edit Varian'); await tick()
  fill(view, 'tier-value-0', 'Merah')
  await field(view, 'image-agni').props.onChange({ target: { files: [new Blob(['img'], { type: 'image/png' })] } }); await tick()
  await submit(view); await tick()
  await submit(view); await tick()
  assert.equal(writes, 0)
  assert.match(view.text(view.root), /Unggah foto pengganti/)
})

test('an uncertain start requires GET recovery and an explicit stale draft reset clears staged IDs', async t => {
  let lookups = 0
  const inputs = []
  const view = await detail(t, {
    source: async () => { lookups++; return response(null) },
    upload: async () => response({ asset_id: asset }),
    start: async payload => {
      inputs.push(payload)
      if (inputs.length === 1) throw new Error('Offline')
      return response(run('completed', 'completed'))
    },
  })
  await click(view, 'Edit Varian'); await tick()
  fill(view, 'tier-value-0', 'Merah')
  await field(view, 'image-agni').props.onChange({ target: { files: [new Blob(['img'], { type: 'image/png' })] } }); await tick()
  await submit(view); await tick()
  await click(view, 'Periksa status'); await tick()
  assert.equal(lookups, 2); assert.equal(inputs.length, 1)
  await click(view, 'Buang draf lama'); await tick()
  fill(view, 'tier-value-0', 'Merah')
  await submit(view); await tick()
  assert.notEqual(inputs[1].request_key, inputs[0].request_key)
  assert.equal(Object.hasOwn(inputs[1], 'images'), false)
})

test('completed history leaves a fresh product form available without status controls', async t => {
  const view = await detail(t, { source: async () => response(run('completed', 'completed')) })
  assert.ok(!view.button('Status proses varian'))
  assert.ok(!view.button('Selesai'))
  await click(view, 'Tambah Varian'); await tick()
  assert.ok(view.button('Simpan varian'))
})

test('only a pausable manual draft allows deletion while direct edits stay locked', async t => {
  const view = await detail(t, { source: async () => response(run('running', 'prepare', { can_pause_for_deletion: true })) })
  assert.ok(!view.button('Hapus Varian').props.disabled)
  assert.ok(view.button('Edit Varian').props.disabled)
})

test('cancel a legacy draft only after confirmation and reopen add', async t => {
  const calls = []
  const view = await detail(t, {
    source: async () => response(run('running', 'prepare', { can_cancel_draft: true })),
    cancelDraft: async id => { calls.push(id); return response(run('cancelled', 'cancelled')) },
  })
  await click(view, 'Batalkan draf lama'); await tick()
  await click(view, 'Pertahankan draf'); await tick()
  assert.deepEqual(calls, [])
  await click(view, 'Batalkan draf lama'); await tick()
  await click(view, 'Ya, batalkan draf'); await tick()
  assert.deepEqual(calls, ['saved'])
  await click(view, 'Tambah Varian'); await tick()
  assert.ok(view.button('Simpan varian'))
})

test('legacy preparation stays accessible without opening over product details', async t => {
  let writes = 0
  const view = await detail(t, { source: async () => response(run('running', 'prepare')), post: () => { writes++ } })
  assert.ok(!view.button('Status proses varian'))
  assert.ok(!view.button('Tutup editor'))
  assert.ok(view.button('Hapus Varian').props.disabled)
  await click(view, 'Lanjutkan draf lama'); await tick()
  await click(view, 'Tutup editor'); await tick()
  assert.equal(view.button('Edit Varian').props.disabled, true)
  view.all().find(el => el.props.class === 'variant-header').props.onClick()
  await tick()
  const price = view.all().find(el => el.type === 'button' && view.text(el).includes('Simpan'))
  assert.equal(price.props.disabled, true)
  await price.props.onClick()
  assert.equal(writes, 0)
})

test('cached Agni photo is uploaded once and inherited without replacing an explicitly staged Gita photo', async t => {
  const override = 'ef895690-732a-4697-8c58-c2fca3e04710'
  const reads = []
  t.mock.method(globalThis, 'fetch', async (url, options) => {
    reads.push(String(url))
    assert.equal(options.credentials, 'omit')
    return new Response(new Blob(['cached'], { type: 'image/jpeg' }))
  })
  let payload
  const view = await detail(t, {
    upload: async file => response({ asset_id: await file.text() === 'cached' ? asset : override }),
    start: async data => { payload = data; return response(run('completed', 'completed')) },
  }, cachedProduct)
  await click(view, 'Edit Varian'); await tick()
  fill(view, 'tier-value-0', 'Merah')
  await field(view, 'image-gita').props.onChange({target: {files: [new Blob(['override'], {type:'image/png'})]}})
  await submit(view); await tick()
  assert.deepEqual(reads, [cachedUrl])
  assert.deepEqual(payload.images, { agni: asset, gita: override, tiktok: asset })
})

test('an inaccessible cached photo requires a manual upload before saving', async t => {
  t.mock.method(globalThis, 'fetch', async () => { throw new Error('CORS') })
  const payloads = []
  const view = await detail(t, {
    upload: async () => response({ asset_id: asset }),
    start: async data => { payloads.push(data); return response(run('completed', 'completed')) },
  }, cachedProduct)
  await click(view, 'Edit Varian'); await tick()
  fill(view, 'tier-value-0', 'Merah')
  await submit(view); await tick()
  assert.equal(payloads.length, 0)
  assert.match(view.text(view.root), /unggah.*foto.*Agni/i)
  await field(view, 'image-agni').props.onChange({target: {files: [new Blob(['manual'], {type:'image/png'})]}})
  await submit(view); await tick()
  assert.deepEqual(payloads[0].images, { agni: asset, gita: asset, tiktok: asset })
})

test('blocked preflight action without a status shows the reason and action needed', async t => {
  const view = await detail(t, {source: async () => response(run('blocked', 'blocked', {accounts: {
    'shopee-agnishopbjm': {action: 'blocked', reason: 'SKU sudah digunakan.'},
  }}))})
  const row = view.all().find(el => el.type === 'li' && view.text(el).includes('SKU sudah digunakan.'))
  assert.match(view.text(row), /Perlu tindakan/)
})

test('popup shows the persisted step log above shop results after reload', async t => {
  const saved = run('blocked', 'blocked', { stock_master_id: 7, progress: [
    { account: null, step: 'stock_recording', status: 'verified', message: 'Stok awal tercatat di Stock Master.' },
    { account: 'shopee-agnishopbjm', step: 'update_tier_variation', status: 'verified', message: 'Perbarui pilihan variasi — terverifikasi.' },
    { account: 'shopee-agnishopbjm', step: 'add_model', status: 'rejected', message: 'Tambah model varian — ditolak marketplace.' },
    { account: 'tiktok-agnishopbjm', step: 'account_snapshot', status: 'blocked', message: 'Pemeriksaan akun tertahan: Snapshot akun tidak lengkap. Belum ada perubahan yang dikirim.' },
  ], accounts: { 'shopee-agnishopbjm': { status: 'blocked', reason_code: 'marketplace_rejected' } } })
  const view = await detail(t, { source: async () => response(saved) })
  const log = view.all().find(el => el.props['aria-label'] === 'Log proses varian')
  assert.ok(log)
  const lines = view.text(log)
  assert.match(lines, /Tambah model varian.*ditolak marketplace/)
  assert.match(lines, /Belum ada perubahan yang dikirim/)
  const results = view.all().find(el => el.props['aria-label'] === 'Hasil per toko')
  assert.ok(view.all().indexOf(log) < view.all().indexOf(results))
})

test('process log scrolls to the newest outcome when a run changes', async t => {
  const initial = run('running', 'agni_mutating', { progress: [
    { account: null, step: 'draft', status: 'verified', message: 'Draf varian dibuat.' },
  ] })
  const state = shallowReactive({ run: initial, busy: false, needsStatusCheck: false, canDiscardDraft: false })
  const view = mount(await loadComponent('../src/components/MobileVariantEditor.vue', {}),
    { product, runner: { state } })
  t.after(() => view.app.unmount())
  await tick()
  const list = view.all().find(el => el.type === 'ol')
  list.scrollHeight = 600
  list.scrollTop = 0
  state.run = { ...initial, status: 'blocked', phase: 'blocked', progress: [...initial.progress,
    { account: 'shopee-agnishopbjm', step: 'add_model', status: 'rejected', message: 'Tambah model varian ditolak.' }] }
  await tick()
  assert.equal(list.scrollTop, 600)
})

test('blocked unsent Agni run offers explicit reopening before marketplace steps', async t => {
  let retries = 0
  let steps = 0
  const blocked = run('blocked', 'blocked', { can_retry_agni: true, stock_master_id: 5,
    accounts: { 'shopee-agnishopbjm': { status: 'blocked', reason_code: 'preflight_blocked' } } })
  const view = await detail(t, { source: async () => response(blocked),
    retryAgni: async () => { retries++; return response(run('running', 'agni_mutating')) },
    step: async () => { steps++; return response(run('completed', 'completed')) } })
  await click(view, 'Buka kembali proses Agni'); await tick()
  assert.equal(retries, 1)
  assert.equal(steps, 0)
  assert.ok(view.button('Jalankan proses sekarang'))
})

test('pre-stock source retry says it rereads Agni and does not advance automatically', async t => {
  let retries = 0
  let steps = 0
  const blocked = run('blocked', 'blocked', { can_retry_agni: true, stock_master_id: null,
    accounts: { 'shopee-agnishopbjm': { action: 'blocked', reason: 'Snapshot akun tidak lengkap.' } } })
  const view = await detail(t, { source: async () => response(blocked),
    retryAgni: async () => { retries++; return response(run('running', 'prepare')) },
    step: async () => { steps++; return response(run('completed', 'completed')) } })
  await click(view, 'Periksa ulang katalog Agni'); await tick()
  assert.equal(retries, 1)
  assert.equal(steps, 0)
  assert.ok(view.button('Jalankan proses sekarang'))
})

test('continue shows an expired Agni token notice and stops the automatic step loop', async t => {
  let steps = 0
  const waiting = run('running', 'agni_planning', { stock_master_id: 7 })
  const view = await detail(t, {
    source: async () => response(waiting),
    step: async () => {
      steps++
      return response({ ...waiting, step_notice: 'Segarkan token Shopee Agni, lalu lanjutkan proses.' })
    },
  })
  await click(view, 'Jalankan proses sekarang'); await tick()
  assert.equal(steps, 1)
  assert.match(view.text(view.root), /Segarkan token Shopee Agni, lalu lanjutkan proses/)
  assert.ok(view.all().some(el => el.props.role === 'alert'
    && /Segarkan token Shopee Agni/.test(view.text(el))))
})

test('rejected Agni model offers price and weight correction on the saved run', async t => {
  const calls = []
  const saved = run('blocked', 'blocked', { can_repair_agni: true,
    agni_repair: { price: 100000, sku_weight: null }, stock_master_id: 7,
    accounts: { 'shopee-agnishopbjm': { status: 'blocked', reason_code: 'marketplace_rejected' } } })
  const view = await detail(t, {
    source: async () => response(saved),
    repairAgni: async (id, payload) => {
      calls.push(['repair', id, payload])
      return response(run('running', 'agni_planning', { stock_master_id: 7 }))
    },
    step: async () => { calls.push(['step']); return response(run('completed', 'completed')) },
  })
  assert.equal(field(view, 'repair-price')?.value, 100000)
  assert.ok(field(view, 'repair-weight'))
  fill(view, 'repair-price', '9999')
  fill(view, 'repair-weight', '80')
  await tick()
  await view.all().find(el => el.type === 'form' && view.text(el).includes('Perbaiki model Shopee Agni'))
    .props.onSubmit({ preventDefault() {} }); await tick()
  assert.deepEqual(calls, [['repair', 'saved', { price: 9999, sku_weight: { value: '80', unit: 'GRAM' } }]])
  await click(view, 'Jalankan proses sekarang'); await tick()
  assert.equal(calls.at(-1)[0], 'step')
})

test('rejected Agni model uses fresh uniform sibling values instead of saved wrong values', async t => {
  const saved = run('blocked', 'blocked', { can_repair_agni: true,
    agni_repair: { price: 100000, sku_weight: { value: '100', unit: 'GRAM' } } })
  const view = await detail(t, {
    source: async () => response(saved),
    tiers: async () => response({ tiers: [{ name: 'Warna' }], variants: {},
      model_defaults: { price: 9999, sku_weight: { value: '80', unit: 'GRAM' }, source_count: 6 } }),
  })
  assert.equal(field(view, 'repair-price')?.value, 9999)
  assert.equal(field(view, 'repair-weight')?.value, '80')
  assert.match(view.text(view.root), /6 varian/)
})

test('active unsent Agni amendment waits for form submission before any step', async t => {
  const calls = []
  const active = run('running', 'agni_mutating', { can_amend_agni: true,
    agni_repair: { price: 100000, sku_weight: { value: '100', unit: 'GRAM' } } })
  const view = await detail(t, {
    source: async () => response(active),
    tiers: async () => response({ tiers: [{ name: 'Warna' }], variants: {},
      model_defaults: { price: 9999, sku_weight: { value: '80', unit: 'GRAM' }, source_count: 6 } }),
    repairAgni: async (_id, payload) => { calls.push(['repair', payload]); return response(run('running', 'agni_planning', {
      can_amend_agni: true, agni_repair: { price: 9999, sku_weight: { value: '80', unit: 'GRAM' } },
    })) },
    step: async () => { calls.push(['step']); return response(run('completed', 'completed')) },
  })
  assert.equal(field(view, 'repair-price')?.value, 9999)
  assert.equal(field(view, 'repair-weight')?.value, '80')
  assert.equal(view.button('Jalankan proses sekarang'), undefined)
  assert.deepEqual(calls, [])
  await view.all().find(el => el.type === 'form' && view.text(el).includes('Perbaiki model Shopee Agni'))
    .props.onSubmit({ preventDefault() {} }); await tick()
  assert.deepEqual(calls, [['repair', { price: 9999, sku_weight: { value: '80', unit: 'GRAM' } }]])
  await click(view, 'Jalankan proses sekarang'); await tick()
  assert.equal(calls.at(-1)[0], 'step')
})

test('saved Agni amendment no longer asks for the same correction after reload', async t => {
  const view = await detail(t, { source: async () => response(run('running', 'agni_mutating', {
    can_amend_agni: true, agni_amendment_submitted: true,
  })) })
  assert.equal(view.button('Perbaiki model Agni'), undefined)
  assert.ok(view.button('Jalankan proses sekarang'))
})

test('repair does not submit saved values while the fresh Agni recommendation is loading', async t => {
  let releaseTiers
  let repairs = 0
  const view = await detail(t, {
    source: async () => response(run('running', 'agni_mutating', { can_amend_agni: true,
      agni_repair: { price: 100000, sku_weight: { value: '100', unit: 'GRAM' } } })),
    tiers: () => new Promise(resolve => { releaseTiers = resolve }),
    repairAgni: async () => { repairs++ },
  })
  assert.equal(view.button('Perbaiki model Agni').props.disabled, true)
  await view.all().find(el => el.type === 'form' && view.text(el).includes('Perbaiki model Shopee Agni'))
    .props.onSubmit({ preventDefault() {} }); await tick()
  assert.equal(repairs, 0)
  releaseTiers(response({ tiers: [{ name: 'Warna' }], variants: {},
    model_defaults: { price: 9999, sku_weight: { value: '80', unit: 'GRAM' }, source_count: 6 } }))
  await tick()
  assert.equal(view.button('Perbaiki model Agni').props.disabled, false)
})

test('a repairable rejected run keeps legacy price edits locked after closing the editor', async t => {
  const saved = run('blocked', 'blocked', { can_repair_agni: true,
    agni_repair: { price: 100000, sku_weight: null } })
  const view = await detail(t, { source: async () => response(saved) })
  await click(view, 'Tutup editor'); await tick()
  view.all().find(el => el.props.class === 'variant-header').props.onClick()
  await tick()
  assert.equal(view.button('💾 Simpan').props.disabled, true)
})
