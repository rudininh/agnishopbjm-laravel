import test from 'node:test'
import assert from 'node:assert/strict'
import { shallowReactive } from 'vue'
import { loadComponent, mount, tick } from './vueRendererSupport.js'

const shops = ['Shopee GitaCollectionBJM', 'TikTok AgniShopBJM', 'Shopee AgniShopBJM']
const keys = ['shopee-gitacollectionbjm', 'tiktok-agnishopbjm', 'shopee-agnishopbjm']
const accountResults = statuses => Object.fromEntries(keys.map((key, index) => [key, {
  account_key: key, status: statuses[index], attempted_at: ['uncertain', 'verified'].includes(statuses[index]) ? '2026-12-13 08:00:00' : null,
}]))

async function panel(t, run) {
  const state = shallowReactive({ run })
  let confirmations = 0
  const view = mount(await loadComponent('../src/components/MobileVariantDeletion.vue'), {
    runner: { state, confirm: () => { confirmations++ } },
  })
  t.after(() => view.app.unmount())
  return { ...view, confirmations: () => confirmations }
}

test('confirmation queues the deletion and closes the product without a marketplace request', async t => {
  const product = { product_id: '100', product_name: 'Peci', variants: [
    { variant_id: '201', variant_name: 'Pelangi', seller_sku: 'INT-100-PELANGI' },
  ] }
  const preview = { id: 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a11', source_product_id: '100', source_variant_id: '201',
    status: 'ready', phase: 'confirm', revision: 'a'.repeat(64), can_prepare: true, can_confirm: true,
    can_step: false, can_cancel: true, accounts: accountResults(['waiting', 'waiting', 'waiting']),
    ...product.variants[0] }
  const queued = { ...preview, run_id: preview.id, operation: 'delete', status: 'draft', phase: 'prepare',
    can_confirm: false, queued_by_server: true }
  const response = data => ({ data: { data } })
  const calls = []
  const services = {
    get: async url => ({ data: { success: true, data: url.endsWith('/detail') ? product : [product],
      pagination: { current_page: 1, last_page: 1 } } }),
    queue: async () => response(calls.includes('confirm') ? [queued] : []),
    source: async () => response(null),
    deletion: { source: async () => response(null), start: async () => response(preview),
      confirm: async () => { calls.push('confirm'); return response(queued) },
      prepare: async () => calls.push('prepare'), step: async () => calls.push('step') },
  }
  const view = mount(await loadComponent('../src/pages/MobileProductManagement.vue', services), {})
  t.after(() => view.app.unmount())
  await tick()
  const card = view.all().find(el => el.props.class === 'product-card')
  await card.props.onClick({ currentTarget: card }); await tick()
  await view.button('Hapus Varian').props.onClick({ currentTarget: card }); await tick()
  await view.button('Konfirmasi Hapus Varian').props.onClick(); await tick()
  assert.deepEqual(calls, ['confirm'])
  assert.ok(!view.button('Tutup Proses Hapus'))
  assert.match(view.text(view.root), /Hapus · Pelangi/)
  await view.button('Lihat detail').props.onClick({ currentTarget: card }); await tick()
  assert.ok(!view.button('Simpan varian'))
  assert.ok(!view.button('Lanjutkan Penghapusan'))
})

test('confirmation identifies the exact SKU, stock quantity and three shops', async t => {
  const view = await panel(t, { status: 'ready', can_confirm: true, revision: 'revision', seller_sku: 'INT-100-PELANGI',
    variant_name: 'Pelangi', stock_qty: 7, accounts: accountResults(['present', 'absent', 'present']) })
  const text = view.text(view.root)
  assert.match(text, /INT-100-PELANGI/)
  assert.match(text, /Stock Master.*7 unit/)
  for (const shop of shops) assert.ok(text.includes(shop))
  assert.match(text, /tidak dapat dibatalkan/i)
  assert.equal(view.confirmations(), 0)
  const confirm = view.button('Konfirmasi Hapus Varian')
  assert.equal(confirm.props.disabled, false)
  await confirm.props.onClick()
  assert.equal(view.confirmations(), 1)
})

test('blocked last variant shows the reason and prevents confirmation', async t => {
  const view = await panel(t, { status: 'blocked', message: 'Varian terakhir tidak dapat dihapus.' })
  assert.match(view.text(view.root), /Varian terakhir tidak dapat dihapus/)
  assert.equal(view.button('Konfirmasi Hapus Varian'), undefined)
})

test('partial results show verified, uncertain and waiting accounts', async t => {
  const view = await panel(t, { status: 'reconciliation_required', can_step: true,
    accounts: accountResults(['verified', 'uncertain', 'waiting']) })
  const text = view.text(view.root)
  assert.match(text, /Shopee GitaCollectionBJM.*Terhapus terverifikasi.*TikTok AgniShopBJM.*Belum pasti.*Shopee AgniShopBJM.*Menunggu/)
  assert.ok(view.button('Periksa Status'))
  assert.ok(!view.button('Lanjutkan Penghapusan'))
})

test('the product keeps its row and locks marketplace editing until all shops verify deletion', async t => {
  const product = { product_id: '100', product_name: 'Kemeja', variants: [
    { variant_id: '201', variant_name: 'Pelangi', seller_sku: 'INT-100-PELANGI' },
  ] }
  let reads = []
  let current = { id: 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a11', source_product_id: '100', source_variant_id: '201',
    status: 'reconciliation_required', phase: keys[1], can_prepare: false, can_confirm: false, can_step: true,
    can_cancel: false, accounts: accountResults(['verified', 'uncertain', 'present']) }
  const services = {
    get: async url => {
      reads.push(url)
      const data = url.endsWith('/detail')
        ? { ...product, variants: current.status === 'completed' ? [] : product.variants }
        : [product]
      return { data: { success: true, data, pagination: { current_page: 1, last_page: 1 } } }
    },
    source: async () => ({ data: { data: null } }),
    deletion: {
      source: async () => ({ data: { data: current.status === 'completed' ? null : current } }),
      show: async () => ({ data: { data: current } }),
    },
  }
  const previous = globalThis.localStorage
  let runId
  globalThis.localStorage = { getItem: () => runId, setItem: (key, value) => { runId = value } }
  t.after(() => { if (previous) globalThis.localStorage = previous; else delete globalThis.localStorage })
  const view = mount(await loadComponent('../src/pages/MobileProductManagement.vue', services), {})
  t.after(() => view.app.unmount())
  await tick()
  const card = view.all().find(el => el.props.class === 'product-card')
  await card.props.onClick({ currentTarget: card })
  await tick()
  const activate = label => {
    const button = view.button(label)
    return button.props.onClick({ currentTarget: button })
  }
  const dialog = view.all().find(el => el.props.role === 'dialog')
  const heading = view.all().find(el => el.props.id === 'variant-deletion-title')
  const previousDocument = globalThis.document
  const document = { activeElement: heading }
  globalThis.document = document
  t.after(() => { if (previousDocument) globalThis.document = previousDocument; else delete globalThis.document })
  heading.focus = () => { document.activeElement = heading }
  dialog.contains = () => true
  dialog.querySelector = selector => selector === '#variant-deletion-title' ? heading : null
  document.activeElement = heading
  const close = view.button('Tutup Proses Hapus')
  close.focus = () => { document.activeElement = close }
  const pressTab = shiftKey => {
    let prevented = false
    dialog.props.onKeydown({ key: 'Tab', shiftKey, preventDefault: () => { prevented = true } })
    assert.equal(prevented, true)
  }
  dialog.querySelectorAll = () => []
  pressTab(false)
  pressTab(true)
  assert.equal(document.activeElement, heading)
  dialog.querySelectorAll = () => [view.button('Periksa Status'), close]
  pressTab(true)
  assert.equal(document.activeElement, close)
  await activate('Tutup Proses Hapus')
  await tick()
  assert.ok(view.button('Edit Varian').props.disabled)
  assert.ok(view.button('Tambah Varian').props.disabled)
  assert.ok(view.button('Hapus Varian').props.disabled)
  const variantHeader = view.all().find(el => el.props.class === 'variant-header')
  variantHeader.props.onClick()
  await tick()
  assert.ok(view.all().find(el => el.type === 'button' && view.text(el).includes('Simpan')).props.disabled)
  assert.equal(reads.length, 2)

  assert.ok(!view.button('Status Hapus Varian'))
  await activate('Lanjutkan penghapusan')
  current = { ...current, status: 'completed', phase: 'complete', can_step: false, accounts: accountResults(['verified', 'verified', 'verified']) }
  await activate('Periksa Status')
  await tick()
  assert.equal(reads.length, 4)
  await activate('Tutup Proses Hapus')
  await tick()
  assert.equal(view.button('Edit Varian'), undefined)
  await view.all().find(el => el.props['aria-label'] === 'Tutup detail produk').props.onClick()
  await tick()
  const reopenedCard = view.all().find(el => el.props.class === 'product-card')
  await reopenedCard.props.onClick({ currentTarget: reopenedCard })
  await tick()
  assert.equal(view.button('Tutup Proses Hapus'), undefined)
  assert.ok(!view.button('Status Hapus Varian'))
  assert.ok(!view.button('Lanjutkan penghapusan'))
  assert.ok(!view.button('Tambah Varian').props.disabled)
  assert.equal(reads.length, 5)
})
