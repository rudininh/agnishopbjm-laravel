import test from 'node:test'
import assert from 'node:assert/strict'
import { shallowReactive } from 'vue'
import { loadComponent, mount, tick } from './vueRendererSupport.js'

const shops = ['Shopee GitaCollectionBJM', 'TikTok AgniShopBJM', 'Shopee AgniShopBJM']
const keys = ['shopee-gitacollectionbjm', 'tiktok-agnishopbjm', 'shopee-agnishopbjm']
const accountResults = statuses => Object.fromEntries(keys.map((key, index) => [key, { status: statuses[index] }]))

async function panel(t, run) {
  const state = shallowReactive({ run })
  let confirmations = 0
  const view = mount(await loadComponent('../src/components/MobileVariantDeletion.vue'), {
    runner: { state, confirm: () => { confirmations++ } },
  })
  t.after(() => view.app.unmount())
  return { ...view, confirmations: () => confirmations }
}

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
  assert.equal(view.button('Lanjutkan Penghapusan'), undefined)
})

test('the product keeps its row and locks marketplace editing until all shops verify deletion', async t => {
  const product = { product_id: '100', product_name: 'Kemeja', variants: [
    { variant_id: '201', variant_name: 'Pelangi', seller_sku: 'INT-100-PELANGI' },
  ] }
  let reads = []
  let current = { id: 'run-1', source_product_id: '100', source_variant_id: '201',
    status: 'reconciliation_required', accounts: accountResults(['verified', 'uncertain', 'waiting']) }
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
      source: async () => ({ data: { data: current } }),
      show: async () => ({ data: { data: current } }),
    },
  }
  const previous = globalThis.localStorage
  globalThis.localStorage = { getItem: () => null }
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

  await activate('Status Hapus Varian')
  current = { ...current, status: 'completed', accounts: accountResults(['verified', 'verified', 'verified']) }
  await activate('Periksa Status')
  await tick()
  assert.equal(reads.length, 4)
  await activate('Tutup Proses Hapus')
  await tick()
  assert.equal(view.button('Edit Varian'), undefined)
})
