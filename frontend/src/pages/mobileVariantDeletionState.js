import { shallowReactive } from 'vue'
import { generateRequestKey } from './mobileVariantEditorState.js'

export const deletionShops = [
  { key: 'shopee-gitacollectionbjm', label: 'Shopee GitaCollectionBJM' },
  { key: 'tiktok-agnishopbjm', label: 'TikTok AgniShopBJM' },
  { key: 'shopee-agnishopbjm', label: 'Shopee AgniShopBJM' },
]

const shopKeys = deletionShops.map(({ key }) => key)
const terminalStatuses = ['completed', 'blocked', 'cancelled']
const resolvedStatuses = ['verified', 'already_absent']
const attemptedStatuses = ['verified', 'uncertain', 'rejected']
const attemptTimestamp = /^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})?$/
const accountStatuses = ['waiting', 'present', 'absent', 'uncertain', ...resolvedStatuses, 'blocked', 'rejected']
const phasesByStatus = {
  draft: ['prepare'],
  ready: ['confirm'],
  running: shopKeys,
  reconciliation_required: shopKeys,
  blocked: ['prepare', 'confirm', ...shopKeys],
  completed: ['complete'],
  cancelled: ['cancelled'],
}
const runUuid = /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i
const decimalId = /^[1-9][0-9]{0,18}$/

export function deletionVerified(run) {
  return run?.status === 'completed' && shopKeys.every(key => resolvedStatuses.includes(run.accounts?.[key]?.status))
}

export function deletionTerminal(run) {
  return terminalStatuses.includes(run?.status)
}

export function canDispatchDeletion(run) {
  const index = shopKeys.indexOf(run?.phase)
  if (run?.status !== 'running' || run.can_step !== true || index < 0) return false
  const account = run.accounts?.[run.phase]
  return account?.attempted_at === null && ['present', 'absent'].includes(account?.status)
    && shopKeys.slice(0, index).every(key => resolvedStatuses.includes(run.accounts?.[key]?.status))
}

function validRun(run, productId) {
  if (!runUuid.test(run?.id ?? '') || String(run.source_product_id) !== productId
    || !decimalId.test(String(run.source_variant_id ?? '')) || !Object.hasOwn(phasesByStatus, run.status)
    || !phasesByStatus[run.status].includes(run.phase)) return false
  if (run.can_prepare !== ['draft', 'ready'].includes(run.status) || run.can_confirm !== (run.status === 'ready')
    || run.can_step !== ['running', 'reconciliation_required'].includes(run.status) || typeof run.can_cancel !== 'boolean') return false
  if (run.can_confirm && !/^[a-f0-9]{64}$/.test(run.revision ?? '')) return false
  if (!shopKeys.every(key => {
    const account = run.accounts?.[key]
    if (account?.account_key !== key || !accountStatuses.includes(account.status)) return false
    if (!attemptedStatuses.includes(account.status)) return account.attempted_at === null
    return typeof account.attempted_at === 'string' && attemptTimestamp.test(account.attempted_at)
      && Number.isFinite(Date.parse(account.attempted_at.replace(' ', 'T')))
  })) return false
  if (run.status === 'completed') return deletionVerified(run)
  if (run.status === 'running') {
    const account = run.accounts[run.phase]
    // A concurrent read can see a journaled attempt before the write finishes.
    return canDispatchDeletion(run) || account.status === 'uncertain'
  }
  return true
}

function validStep(before, after) {
  if (after.status === 'cancelled') return true
  const index = shopKeys.indexOf(before.phase)
  if (after.phase === before.phase) return ['running', 'reconciliation_required', 'blocked'].includes(after.status)
  if (!resolvedStatuses.includes(after.accounts[before.phase].status)) return false
  if (index === shopKeys.length - 1) return deletionVerified(after)
  return after.status === 'running' && after.phase === shopKeys[index + 1]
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

  function readResponse(response, { allowMissing = false, id, variantId, transition = () => true } = {}) {
    const run = response?.data?.data
    if (allowMissing && run === null) return null
    if (!validRun(run, productId) || (id && run.id !== id)
      || (variantId && String(run.source_variant_id) !== variantId) || !transition(run)) {
      throw Error('Status penghapusan belum dapat dipastikan.')
    }
    return run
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
    try {
      const storedId = storage?.getItem(storageKey())
      if (runUuid.test(storedId ?? '')) savedRunId = storedId
    }
    catch { /* Recover using source GET. */ }
    return refresh()
  }

  async function readSource() {
    return readResponse(await api.source(productId), { allowMissing: true })
  }

  function refresh() {
    return perform(async () => {
      let run
      if (savedRunId) {
        try {
          run = readResponse(await api.show(savedRunId), { id: savedRunId })
          if (deletionTerminal(run)) run = (await readSource()) ?? run
        } catch (error) {
          if (error.response?.status !== 404) throw error
          run = await readSource()
        }
      } else run = await readSource()
      state.needsStatusCheck = false
      return save(run)
    })
  }

  function start(variant) {
    if (inFlight) return inFlight
    if (state.needsStatusCheck || (state.run && !deletionTerminal(state.run))) return
    save(null)
    return perform(async () => {
      const variantId = String(variant.variant_id)
      let response
      try {
        response = await api.start({
          request_key: generateRequestKey(),
          source_product_id: productId,
          source_variant_id: variantId,
          local_preview: true,
          seller_sku: variant.seller_sku,
        })
      } catch (error) {
        if (![409, 422].includes(error.response?.status)) throw error
        const active = await readSource()
        state.error = active ? 'Ada proses penghapusan aktif pada produk ini.' :
          (error.response.data?.message || 'Pratinjau ditolak. Periksa SKU dan Stock Master.')
        save(active)
        return null
      }
      return save(readResponse(response, { variantId, transition: run => ['draft', 'ready'].includes(run.status) }))
    })
  }

  async function applyAction(action, transition, payload) {
    const before = state.run
    return save(readResponse(await api[action](before.id, payload), {
      id: before.id,
      variantId: String(before.source_variant_id),
      transition: after => transition(before, after),
    }))
  }

  function prepare() {
    if (inFlight) return inFlight
    if (!state.run?.can_prepare || state.run.queued_by_server || state.needsStatusCheck) return
    return perform(() => applyAction('prepare', (before, after) => ['draft', 'ready', 'blocked'].includes(after.status)))
  }

  function cancel() {
    if (inFlight) return inFlight
    if (!state.run?.can_cancel || state.needsStatusCheck) return
    return perform(() => applyAction('cancel', (before, after) => after.status === 'cancelled'))
  }

  function confirm() {
    if (inFlight) return inFlight
    if (!state.run?.can_confirm || state.needsStatusCheck) return
    return perform(async () => {
      await applyAction('confirm', (before, after) => after.queued_by_server === true
        || (after.status === 'running' && after.phase === shopKeys[0]),
        { revision: state.run.revision, confirm_delete: true, enqueue: true })
      if (state.run.queued_by_server) return state.run
      while (!disposed && canDispatchDeletion(state.run)) {
        const phase = state.run.phase
        const run = await applyAction('step', validStep)
        if (run.phase === phase) break
      }
      return state.run
    })
  }

  function step() {
    if (inFlight) return inFlight
    if (state.needsStatusCheck || state.run?.queued_by_server || !canDispatchDeletion(state.run)) return
    return perform(() => applyAction('step', validStep))
  }

  function dispose() { disposed = true }

  return { state, selectProduct, start, prepare, confirm, step, refresh, cancel, dispose }
}
