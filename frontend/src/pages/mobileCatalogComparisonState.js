export function destinationSummary(product, accountKey) {
  const state = product?.destinations?.[accountKey]
  if (state?.product_state === 'missing') {
    return { productLabel: 'Produk belum ditemukan', variantLabel: '—', stockLabel: '—', tone: 'danger' }
  }
  if (state?.product_state !== 'present') {
    return { productLabel: 'Perlu diperiksa', variantLabel: 'Varian perlu diperiksa', stockLabel: 'Stok belum dapat dibandingkan', tone: 'muted' }
  }

  const source = Number(state.source_count || 0)
  const existing = Number(state.existing_count || 0)
  const missing = Number(state.missing_count || 0)
  const same = Number(state.stock_same_count || 0)
  const different = Number(state.stock_different_count || 0)
  const unknown = Number(state.stock_unknown_count || 0)
  const variantLabel = `${existing}/${source} varian ada${missing ? ` · ${missing} belum ada` : ''}`
  const stockParts = [`${same} sama`, `${different} beda`]
  if (unknown) stockParts.push(`${unknown} belum dibandingkan`)

  return {
    productLabel: 'Produk ada',
    variantLabel,
    stockLabel: stockParts.join(' · '),
    tone: missing || unknown ? 'warning' : different ? 'danger' : 'success',
  }
}

export function variantComparison(variant, accountKey) {
  const state = variant?.destinations?.[accountKey]
  if (state?.variant_state === 'missing_product') {
    return { label: 'Produk belum ditemukan', stockLabel: '—', difference: null, tone: 'danger' }
  }
  if (state?.variant_state === 'missing_variant') {
    return { label: 'Varian belum ditemukan', stockLabel: '—', difference: null, tone: 'warning' }
  }
  if (state?.variant_state !== 'present') {
    return { label: 'Perlu diperiksa', stockLabel: '—', difference: null, tone: 'muted' }
  }

  const stock = state.stock
  const stockLabel = stock === null || stock === undefined ? '—' : `${stock} unit`
  const difference = state.stock_state === 'different' && Number.isFinite(Number(variant.stock)) && Number.isFinite(Number(stock))
    ? Math.abs(Number(variant.stock) - Number(stock)) : null
  const labels = { same: 'Ada · stok sama', different: 'Ada · stok beda' }

  return {
    label: labels[state.stock_state] || 'Ada · stok belum dapat dibandingkan',
    stockLabel,
    difference,
    tone: state.stock_state === 'same' ? 'success' : state.stock_state === 'different' ? 'danger' : 'warning',
  }
}
