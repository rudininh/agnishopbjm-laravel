import { shallowReactive } from 'vue'
import { generateRequestKey } from './mobileVariantEditorState.js'

export const deletionShops = [
  { key: 'shopee-gitacollectionbjm', label: 'Shopee GitaCollectionBJM' },
  { key: 'tiktok-agnishopbjm', label: 'TikTok AgniShopBJM' },
  { key: 'shopee-agnishopbjm', label: 'Shopee AgniShopBJM' },
]

const terminalStatuses = ['completed', 'blocked', 'cancelled']

export function deletionVerified(run) {
  return run?.status === 'completed' && deletionShops.every(({ key }) =>
    ['verified', 'already_absent'].includes(run.accounts?.[key]?.status))
}

export function canDispatchDeletion(run) {
  const account = run?.accounts?.[run.phase]
  return run?.status === 'running' && run.can_step && !account?.attempted_at && account?.status !== 'uncertain'
}

export function createVariantDeletionRunner(api, storage) {
  const state = shallowReactive({ run: null, busy: false, needsStatusCheck: false, error: '' })
  let productId
  let savedRunId
  let inFlight
  let disposed = false

  const storageKey = () => 'mobile-variant-deletion:' + productId
  function save(run) {
    state.run = run
    savedRunId = run?.id ?? null
    try {
      if (savedRunId) storage?.setItem(storageKey(), savedRunId)
      else storage?.removeItem(storageKey())
    } catch {
      // The source endpoint can recover the active run when storage is unavailable.
    }
    return run
  }

  function readResponse(response, allowMissing = false) {
    const run = response?.data?.data
    if (allowMissing && run === null) return save(null)
    if (typeof run?.id !== 'string' || String(run.source_product_id) !== productId || typeof run.status !== 'string') {
      throw Error('Status penghapusan belum dapat dipastikan.')
    }
    return save(run)
  }

  function perform(operation) {
    if (inFlight) return inFlight
    state.busy = true
    state.error = ''
    inFlight = Promise.resolve().then(() => disposed ? null : operation()).catch(error => {
      state.needsStatusCheck = true
      state.error = error.response?.data?.message || 'Status penghapusan belum dapat dipastikan. Periksa status.'
      return null
    }).finally(() => {
      state.busy = false
      inFlight = null
    })
    return inFlight
  }

  function selectProduct(id) {
    if (inFlight) return inFlight
    productId = String(id).replace(/^0+(?=\d)/, '')
    state.run = null
    savedRunId = null
    try { savedRunId = storage?.getItem(storageKey()) }
    catch { /* Recover using source GET. */ }
    return refresh()
  }

  function refresh() {
    return perform(async () => {
      let run
      if (savedRunId) {
        try {
          run = readResponse(await api.show(savedRunId))
        } catch (error) {
          if (error.response?.status !== 404) throw error
          run = readResponse(await api.source(productId), true)
        }
        if (terminalStatuses.includes(run?.status)) {
          const active = await api.source?.(productId)
          if (active?.data?.data) run = readResponse(active)
        }
      } else run = readResponse(await api.source(productId), true)
      state.needsStatusCheck = false
      return run
    })
  }

  function start(variant) {
    if (inFlight) return inFlight
    if (state.needsStatusCheck || (state.run && !terminalStatuses.includes(state.run.status))) return
    state.run = null
    return perform(async () => readResponse(await api.start({
      request_key: generateRequestKey(),
      source_product_id: productId,
      source_variant_id: String(variant.variant_id),
    })))
  }

  function runAction(action, allowed, payload) {
    if (inFlight) return inFlight
    if (!allowed || state.needsStatusCheck) return
    return perform(async () => readResponse(await api[action](state.run.id, payload)))
  }

  function prepare() {
    return runAction('prepare', state.run?.can_prepare)
  }

  function cancel() {
    return runAction('cancel', state.run?.can_cancel)
  }

  async function advance() {
    const phase = state.run.phase
    const run = readResponse(await api.step(state.run.id))
    return run.phase !== phase
  }

  function confirm() {
    if (inFlight) return inFlight
    if (!state.run?.can_confirm || state.needsStatusCheck) return
    return perform(async () => {
      readResponse(await api.confirm(state.run.id, { revision: state.run.revision, confirm_delete: true }))
      while (!disposed && canDispatchDeletion(state.run)) {
        if (!(await advance())) break
      }
      return state.run
    })
  }

  function step() {
    if (inFlight) return inFlight
    if (state.needsStatusCheck || !canDispatchDeletion(state.run)) return
    return perform(async () => {
      await advance()
      return state.run
    })
  }

  function dispose() { disposed = true }

  return { state, selectProduct, start, prepare, confirm, step, refresh, cancel, dispose }
}
