import test from 'node:test'
import assert from 'node:assert/strict'
import { destinationSummary, variantComparison } from '../src/pages/mobileCatalogComparisonState.js'

const TIKTOK = 'tiktok-agnishopbjm'

test('summary reports confirmed product, variant coverage, and stock differences', () => {
  const product = { destinations: { [TIKTOK]: {
    product_state: 'present', variant_state: 'missing_variants', source_count: 3,
    existing_count: 2, missing_count: 1, stock_same_count: 1,
    stock_different_count: 1, stock_unknown_count: 1,
  } } }

  assert.deepEqual(destinationSummary(product, TIKTOK), {
    productLabel: 'Produk ada', variantLabel: '2/3 varian ada · 1 belum ada',
    stockLabel: '1 sama · 1 beda · 1 belum dibandingkan', tone: 'warning',
  })
})

test('summary never calls an unavailable destination missing', () => {
  assert.equal(destinationSummary({ destinations: { [TIKTOK]: { product_state: 'unknown' } } }, TIKTOK).productLabel, 'Perlu diperiksa')
  assert.equal(destinationSummary({ destinations: { [TIKTOK]: { product_state: 'missing' } } }, TIKTOK).productLabel, 'Produk belum ditemukan')
})

test('variant comparison preserves zero stock and displays the difference', () => {
  const same = { stock: 0, destinations: { [TIKTOK]: { variant_state: 'present', stock_state: 'same', stock: 0 } } }
  const different = { stock: 5, destinations: { [TIKTOK]: { variant_state: 'present', stock_state: 'different', stock: 3 } } }

  assert.deepEqual(variantComparison(same, TIKTOK), { label: 'Ada · stok sama', stockLabel: '0 unit', difference: null, tone: 'success' })
  assert.deepEqual(variantComparison(different, TIKTOK), { label: 'Ada · stok beda', stockLabel: '3 unit', difference: 2, tone: 'danger' })
})

test('variant without a verified match has no synthetic stock', () => {
  const missing = { stock: 5, destinations: { [TIKTOK]: { variant_state: 'missing_variant', stock_state: 'unknown', stock: null } } }
  const unknown = { stock: 5, destinations: { [TIKTOK]: { variant_state: 'unknown', stock_state: 'unknown', stock: null } } }

  assert.equal(variantComparison(missing, TIKTOK).label, 'Varian belum ditemukan')
  assert.equal(variantComparison(missing, TIKTOK).stockLabel, '—')
  assert.equal(variantComparison(unknown, TIKTOK).label, 'Perlu diperiksa')
})
