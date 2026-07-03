import { shallowReactive } from 'vue'

const TARGETS = ['gita', 'tiktok']
const STORAGE_PREFIX = 'mobile-variant-editor:'
export const variantChannels = [
  { key: 'agni', account: 'shopee-agnishopbjm', label: 'Shopee AgniShopBJM' },
  { key: 'gita', account: 'shopee-gitacollectionbjm', label: 'Shopee GitaCollectionBJM' },
  { key: 'tiktok', account: 'tiktok-agnishopbjm', label: 'TikTok AgniShopBJM' },
]
const labels = { verified: 'Terverifikasi', skipped: 'Dilewati', blocked: 'Perlu tindakan', running: 'Sedang diproses',
  under_review: 'Menunggu peninjauan', submitted_unverified: 'Hasil belum pasti' }

export function variantOutcome(run, account) {
  const row = run.accounts?.[account]
  if (row?.reason_code === 'marketplace_rejected') return 'Ditolak marketplace'
  return labels[row?.status] || ({ skip: labels.skipped, blocked: labels.blocked })[row?.action] || 'Belum diproses'
}

export function activeVariantRun(run) {
  return !!run.required_fields?.length || !['partial', 'completed', 'blocked', 'cancelled'].includes(run.status)
}

export function buildVariantSku(itemId, tiers) {
  if (!Array.isArray(tiers) || tiers.length === 0 || tiers.some(tier => !String(tier.value ?? '').trim())) return ''
  const fragment = tiers.map(tier => String(tier.value).trim()).join(' / ').replace(/[a-z]/g, letter => letter.toUpperCase())
    .replace(/[^A-Z0-9_-]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 30) || 'X'
  return `INT-${String(itemId).trim()}-${fragment}`
}

const ASSET_ID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i

function isAssetId(value) {
  return typeof value === 'string' && value.length === 36 && ASSET_ID.test(value)
}

function validateImages(payload, allowNull) {
  if (!Object.hasOwn(payload, 'images')) return
  const { images } = payload
  if (!images || typeof images !== 'object' || Array.isArray(images)
    || Object.values(images).some(id => !(allowNull && id === null) && !isAssetId(id))) {
    throw new Error('Gambar varian harus memakai UUID aset unggahan.')
  }
}

export function createVariantDraft(product, variant = null) {
  const price = variant ? Number(variant.price ?? product.price ?? product.price_min ?? 0) : ''
  const photo = variant?.image_url ?? null
  const priceOverrides = new Set()
  const photoOverrides = new Set()
  let skuOverridden = false
  let weightOverridden = false
  let agniPriceOverridden = false

  function setChannel(values, overrides, channel, value) {
    values[channel] = value
    if (channel === 'agni') {
      for (const target of TARGETS) {
        if (!overrides.has(target)) values[target] = value
      }
    } else {
      overrides.add(channel)
    }
  }

  return {
    operation: variant ? 'edit' : 'add',
    productId: product.product_id,
    variantId: variant?.variant_id ?? null,
    sellerSku: variant?.seller_sku ?? '',
    oldSellerSku: variant?.seller_sku ?? '',
    prices: { agni: price, gita: price, tiktok: price },
    weight: '',
    photos: { agni: photo, gita: photo, tiktok: photo },
    initialStock: variant ? null : 0,
    setSellerSku(value) {
      this.sellerSku = value
      skuOverridden = true
    },
    updateSkuFromTiers(tiers, changed = false) {
      if ((this.operation === 'add' || changed) && !skuOverridden) this.sellerSku = buildVariantSku(this.productId, tiers)
    },
    setPrice(channel, value) {
      if (channel === 'agni') agniPriceOverridden = true
      setChannel(this.prices, priceOverrides, channel, value)
    },
    setWeight(value) {
      this.weight = value
      weightOverridden = true
    },
    applyModelDefaults(defaults) {
      if (this.operation !== 'add' || !Number.isSafeInteger(defaults?.price) || defaults.price <= 0
        || defaults.sku_weight?.unit !== 'GRAM' || !Number.isFinite(Number(defaults.sku_weight.value))
        || Number(defaults.sku_weight.value) <= 0) return
      if (!agniPriceOverridden) this.prices.agni = defaults.price
      for (const target of TARGETS) {
        if (!priceOverrides.has(target)) this.prices[target] = this.prices.agni
      }
      if (!weightOverridden) this.weight = String(defaults.sku_weight.value)
    },
    setPhoto(channel, value) {
      setChannel(this.photos, photoOverrides, channel, value)
    },
  }
}

export function generateRequestKey() {
  // getRandomValues is available on HTTP operator workstations as well as HTTPS.
  const bytes = globalThis.crypto.getRandomValues(new Uint8Array(16))
  bytes[6] = (bytes[6] & 0x0f) | 0x40
  bytes[8] = (bytes[8] & 0x3f) | 0x80
  const hex = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('')
  return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-')
}

export function createVariantRunner(api, storage, { snapshot, onQueued } = {}) {
  const state = shallowReactive({
    run: null, busy: false, needsStatusCheck: false, requestKey: null, canDiscardDraft: false,
  })
  let productId = null
  let savedRunId = null
  let addTiers = null
  let inFlight = null
  let action = null

  function selectProduct(id) {
    const sourceId = String(id ?? '').replace(/^0+(?=\d)/, '')
    if (!/^\d+$/.test(sourceId)) throw new Error('Identitas produk Agni tidak valid.')
    if (sourceId === productId) return
    productId = sourceId
    let saved
    try {
      saved = JSON.parse(storage?.getItem(STORAGE_PREFIX + productId) ?? 'null')
    } catch {
      // An unavailable store or invalid saved identity can be recovered by source GET.
    }
    savedRunId = typeof saved?.runId === 'string' ? saved.runId : null
    state.requestKey = typeof saved?.requestKey === 'string' ? saved.requestKey : null
    state.run = null
    state.canDiscardDraft = false
    state.needsStatusCheck = Boolean(savedRunId || state.requestKey)
  }

  function persist() {
    const identity = {}
    if (savedRunId) identity.runId = savedRunId
    if (state.requestKey) identity.requestKey = state.requestKey
    try {
      const key = STORAGE_PREFIX + productId
      if (Object.keys(identity).length) storage?.setItem(key, JSON.stringify(identity))
      else storage?.removeItem(key)
    } catch {
      // The server's source lookup can still recover an active run.
    }
  }

  function clearDraft() {
    savedRunId = null
    state.run = null
    state.requestKey = null
    state.canDiscardDraft = false
    persist()
  }

  function requestKey() {
    if (!state.requestKey) {
      state.requestKey = generateRequestKey()
      persist()
    }
    return state.requestKey
  }

  function validateRun(run) {
    if (!run?.run_id || String(run.source_product_id) !== productId
      || (snapshot && (run.run_id !== snapshot.run_id || !run.queued_by_server))) {
      throw new Error('Status proses produk Agni tidak valid.')
    }
  }

  function acceptRun(run) {
    validateRun(run)
    state.run = run
    savedRunId = run.run_id
    persist()
    return run
  }

  function acceptSubmission(run) {
    if (!run?.queued_by_server) return acceptRun(run)
    validateRun(run)
    state.requestKey = null
    state.canDiscardDraft = false
    state.needsStatusCheck = false
    persist()
    onQueued?.(run)
    return run
  }

  if (snapshot) {
    selectProduct(snapshot.source_product_id)
    acceptRun(snapshot)
  }

  function serialise(name, work) {
    if (inFlight) {
      if (name === action && name === 'step') return inFlight
      return Promise.reject(new Error('Tunggu permintaan varian yang sedang berjalan.'))
    }

    state.busy = true
    action = name
    inFlight = work().finally(() => {
      inFlight = null
      action = null
      state.busy = false
    })
    return inFlight
  }

  async function submit(send) {
    try {
      return await send()
    } catch (error) {
      if (![400, 401, 403, 404, 413, 422, 429].includes(error.response?.status)) {
        state.needsStatusCheck = true
      }
      throw error
    }
  }

  function requireStatus() {
    if (state.needsStatusCheck) throw new Error('Periksa status proses sebelum melanjutkan.')
  }

  function requireRun() {
    requireStatus()
    if (!state.run) throw new Error('Proses varian belum tersedia.')
    return state.run.run_id
  }

  return {
    state,
    async tierDefinitions(product, adding) {
      // Scope suggestions to this open product. A catalog refresh replaces the product object.
      if (adding && addTiers?.product === product && Date.now() < addTiers.until) return addTiers.data
      addTiers = null
      const data = (await api.tiers(product.product_id)).data.data
      if (adding && Array.isArray(data?.tiers) && [1, 2].includes(data.tiers.length)
        && data.tiers.every(tier => typeof tier.name === 'string' && tier.name.trim())) {
        addTiers = { product, data, until: Date.now() + 60000 }
      }
      return data
    },
    start(payload) {
      return serialise('start', async () => {
        selectProduct(payload.source_product_id)
        requireStatus()
        if (state.run) throw new Error('Selesaikan proses varian sebelum membuat draf baru.')
        validateImages(payload, true)
        const input = { ...payload }
        if (input.operation === 'edit') delete input.initial_stock
        state.canDiscardDraft = false
        return submit(async () => acceptSubmission((await api.start({
          ...input,
          source_product_id: productId,
          request_key: requestKey(),
        })).data.data))
      })
    },
    resume(sourceId) {
      return serialise('resume', async () => {
        selectProduct(sourceId)
        state.needsStatusCheck = true
        state.canDiscardDraft = false
        if (savedRunId) {
          try {
            const run = (await api.show(savedRunId)).data.data
            if (!snapshot && run?.status === 'cancelled' && run.run_id === savedRunId) {
              validateRun(run)
              clearDraft()
            } else {
              if (!snapshot && run?.queued_by_server) {
                validateRun(run)
                clearDraft()
              } else acceptRun(run)
              state.needsStatusCheck = false
              return run
            }
          } catch (error) {
            if (snapshot || error.response?.status !== 404) throw error
            savedRunId = null
          }
        }

        // The active source may be an older job. Only this key proves our submission arrived.
        if (state.requestKey) {
          const queued = (await api.queuedRequest(state.requestKey)).data.data
          if (queued !== null) {
            if (!queued?.queued_by_server) throw new Error('Status antrean tidak valid.')
            return acceptSubmission(queued)
          }
        }
        const run = (await api.source(productId)).data.data
        if (run !== null && !run?.queued_by_server) {
          acceptRun(run)
        } else {
          if (run) validateRun(run)
          state.run = null
          savedRunId = null
          state.canDiscardDraft = Boolean(state.requestKey)
          persist()
        }
        state.needsStatusCheck = false
        return run
      })
    },
    cancelDraft() {
      return serialise('cancel', async () => {
        const id = requireRun()
        if (!state.run.can_cancel_draft || state.run.queued_by_server) throw new Error('Draf tidak dapat dibatalkan.')
        const run = (await api.cancelDraft(id)).data.data
        validateRun(run)
        if (run.run_id !== id || run.status !== 'cancelled') throw new Error('Pembatalan belum terkonfirmasi.')
        clearDraft()
      })
    },
    step() {
      return serialise('step', async () => {
        const runId = requireRun()
        if (state.run.queued_by_server) throw new Error('Proses ini dijalankan otomatis di komputer server.')
        return submit(async () => acceptRun((await api.step(runId)).data.data))
      })
    },
    repairAgni(payload) {
      return serialise('repair-agni', async () => {
        const runId = requireRun()
        if (!state.run.can_repair_agni && !state.run.can_amend_agni) throw new Error('Proses Agni ini tidak dapat dikoreksi.')
        return submit(async () => acceptRun((await api.repairAgni(runId, payload)).data.data))
      })
    },
    retryAgni() {
      return serialise('retry-agni', async () => {
        const runId = requireRun()
        if (!state.run.can_retry_agni) throw new Error('Proses Agni ini tidak dapat dibuka kembali.')
        return submit(async () => acceptRun((await api.retryAgni(runId)).data.data))
      })
    },
    correct(payload) {
      return serialise('correct', async () => {
        const runId = requireRun()
        validateImages(payload, false)
        return submit(async () => acceptRun((await api.correct(runId, payload)).data.data))
      })
    },
    upload(image) {
      return serialise('upload', async () => {
        requireStatus()
        if (!productId) throw new Error('Pilih produk Agni sebelum mengunggah foto.')
        if (state.run && !state.run.required_fields?.some(field => field.startsWith('images.'))) {
          throw new Error('Proses ini tidak menunggu koreksi gambar.')
        }
        return submit(async () => {
          const result = state.run
            ? await api.replacementAsset(state.run.run_id, image)
            : await api.upload(image, requestKey())
          const asset = result.data.data
          if (!isAssetId(asset?.asset_id)) throw new Error('Hasil unggahan foto varian tidak valid.')
          return asset
        })
      })
    },
    reset() {
      if (state.busy || state.needsStatusCheck || state.run?.required_fields?.length) return false
      if (state.run ? !['completed', 'partial', 'blocked'].includes(state.run.status) : !state.canDiscardDraft) return false
      clearDraft()
      return true
    },
  }
}
