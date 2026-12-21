<template>
  <section class="variant-editor" aria-labelledby="variant-editor-title">
    <h3 id="variant-editor-title" ref="heading" tabindex="-1">{{ title }}</h3>
    <section v-if="run" class="process-log" aria-label="Log proses varian" aria-live="polite">
      <strong>Rincian proses</strong>
      <ol ref="logEntries">
        <li v-for="(entry, index) in run.progress || []" :key="index" :class="entry.status">
          <span class="log-state">[{{ logStatus(entry.status) }}]</span>
          <span><b v-if="accountLabel(entry.account)">{{ accountLabel(entry.account) }} · </b>{{ entry.message }}</span>
        </li>
        <li v-if="run.step_notice" class="blocked"><span class="log-state">[TERTAHAN]</span><span>{{ run.step_notice }}</span></li>
        <li v-if="busy" class="running"><span class="log-state">[PROSES]</span><span>{{ currentStep }}</span></li>
      </ol>
    </section>
    <p v-if="run" role="status">{{ run.message }}</p>
    <ul v-if="run" class="results" aria-label="Hasil per toko">
      <li v-for="channel in channels" :key="channel.key">
        <strong>{{ channel.label }}</strong>
        <span>{{ outcome(channel.account) }}</span>
        <small v-if="run.accounts?.[channel.account]?.reason">{{ run.accounts[channel.account].reason }}</small>
      </li>
    </ul>
    <p v-if="run?.operation === 'add' && run.stock_master_id && run.accounts?.[channels[0].account]?.status !== 'verified'">
      Stok awal sudah tercatat di Stock Master. Hubungan dengan varian Agni belum terverifikasi.
    </p>
    <p v-if="message" role="alert">{{ message }}</p>
    <p v-if="state.needsStatusCheck">Status tersimpan sedang diperiksa otomatis.</p>
    <p v-if="run && !terminal">Proses berjalan di server dan tetap lanjut saat editor ditutup. Status di sini diperbarui otomatis saat terbuka.</p>
    <form v-if="run?.can_repair_agni || (run?.can_amend_agni && !run?.agni_amendment_submitted && !amendmentSubmitted)" class="variant-form" @submit.prevent="repairAgniModel">
      <fieldset :disabled="busy">
        <legend>Perbaiki model Shopee Agni</legend>
        <p>Stok awal dan foto sudah tercatat. Isi harga yang benar dan berat SKU. Harga Gita dan TikTok yang masih sama dengan harga Agni lama akan ikut berubah.</p>
        <p v-if="modelDefaults">Rekomendasi dari {{ modelDefaults.source_count }} varian Shopee Agni yang harganya dan beratnya sama.</p>
        <p v-else-if="!tierLoading && !tierError">Harga dan berat varian Agni tidak seragam. Periksa dan isi harga dan berat secara manual.</p>
        <p v-if="tierError" role="alert">{{ tierError }} <button type="button" @click="loadTierDefinitions">Coba lagi</button></p>
        <label>Harga Shopee Agni (Rp)
          <input :value="repairPrice" name="repair-price" type="number" min="1" step="1" required @input="setRepairPrice($event.target.value)" />
        </label>
        <label>Berat SKU (gram)
          <input :value="repairWeight" name="repair-weight" type="number" min="0.001" step="any" required @input="setRepairWeight($event.target.value)" />
        </label>
      </fieldset>
      <button type="submit" class="save" :disabled="busy || !repairReady">Perbaiki model Agni</button>
    </form>
    <template v-if="state.canDiscardDraft">
      <p>Ada identitas draf lama untuk produk ini. Buang draf untuk memulai pengisian baru.</p>
      <button type="button" :disabled="busy" @click="discard">Buang draf lama</button>
    </template>
    <form v-if="showForm" class="variant-form" @submit.prevent="save">
      <fieldset :disabled="busy">
        <legend>{{ run ? 'Koreksi varian' : 'Identitas varian' }}</legend>
        <template v-if="!run || required.includes('variation_values')">
          <p>Nama tingkat mengikuti produk Shopee Agni. Isi nilai pilihan untuk tiap tingkat.</p>
          <p v-if="variant?.variant_name">Varian saat ini: {{ variant.variant_name }}</p>
          <p v-if="tierLoading">Membaca tingkat variasi Agni…</p>
          <p v-if="tierError" role="alert">{{ tierError }} <button type="button" @click="loadTierDefinitions">Coba lagi</button></p>
          <div v-for="(tier, index) in tiers" :key="index" class="tier">
            <span>Nama tingkat {{ index + 1 }}: <strong>{{ tier.name }}</strong></span>
            <label>Nilai pilihan {{ index + 1 }}<input :value="tier.value" :name="'tier-value-' + index" required @input="setTierValue(index, $event.target.value)" /></label>
          </div>
        </template>
        <template v-if="!run || required.includes('seller_sku')">
          <p v-if="draft.operation === 'edit'">SKU lama: {{ draft.oldSellerSku || 'Belum tersedia' }}</p>
          <label>SKU penjual<input :value="draft.sellerSku" name="seller_sku" maxlength="100" required @input="draft.setSellerSku($event.target.value)" /></label>
        </template>
        <label v-if="!run && draft.operation === 'add'">Stok awal Stock Master
          <input v-model.number="draft.initialStock" name="initial_stock" type="number" min="0" step="1" required />
        </label>
        <label v-if="(!run && draft.operation === 'add') || required.includes('sku_weight')">Berat SKU (gram)
          <input :value="run ? weight : draft.weight" name="sku_weight" type="number" min="0.001" step="any" required
            @input="run ? weight = $event.target.value : draft.setWeight($event.target.value)" />
        </label>
        <template v-if="required.includes('sku_dimensions')">
          <label v-for="(label, side) in sides" :key="side">{{ label }} SKU (cm)
            <input v-model="dimensions[side]" :name="side" type="number" min="0.001" step="any" required />
          </label>
        </template>
      </fieldset>
      <p v-if="!run">Harga dan foto Gita serta TikTok mengikuti Agni sampai Anda mengubahnya untuk toko tersebut.</p>
      <p v-if="!run && draft.operation === 'add' && modelDefaults">Harga dan berat diisi dari {{ modelDefaults.source_count }} varian Shopee Agni yang seragam. Anda boleh mengubahnya.</p>
      <p v-if="!run && draft.operation === 'add' && !modelDefaults && !tierLoading && !tierError">Harga dan berat varian Agni tidak seragam. Isi harga dan berat secara manual.</p>
      <p v-if="!run || required.some(key => key.startsWith('images.'))" id="variant-photo-rules">
        Satu foto per toko. JPEG atau PNG, maksimal 5 MiB, lebar dan tinggi masing-masing 300–4000 piksel.
      </p>
      <fieldset v-for="channel in photoChannels" :key="channel.key" :disabled="busy">
        <legend>{{ channel.label }}</legend>
        <label v-if="!run">Harga jual (Rp)
          <input :name="'price-' + channel.key" type="number" min="1" step="1" required :value="draft.prices[channel.key]"
            @input="draft.setPrice(channel.key, $event.target.value === '' ? '' : Number($event.target.value))" />
        </label>
        <label>{{ run ? 'Foto pengganti' : 'Foto varian' }}
          <input :name="'image-' + channel.key" type="file" accept="image/jpeg,image/png" aria-describedby="variant-photo-rules"
            @change="upload(channel.key, $event.target)" />
        </label>
        <img v-if="draft.photos[channel.key]" :src="draft.photos[channel.key]" :alt="'Foto varian ' + channel.label" />
      </fieldset>
      <button type="submit" class="save" :disabled="busy || !supportedCorrection || (needsTiers && !tierReady)">{{ run ? 'Simpan koreksi' : 'Simpan varian' }}</button>
    </form>
    <button v-if="state.needsStatusCheck || uncertain" type="button" :disabled="busy" @click="checkStatus">Periksa status</button>
    <button v-else-if="run?.can_retry_agni" type="button" :disabled="busy" @click="perform(() => runner.retryAgni())">{{ run.stock_master_id ? 'Buka kembali proses Agni' : 'Periksa ulang katalog Agni' }}</button>
    <button v-else-if="canAdvance" type="button" :disabled="busy" @click="perform(advance)">Lanjutkan proses</button>
    <p v-if="busy" role="status">Memproses permintaan…</p>
    <button v-if="terminal" type="button" :disabled="busy" @click="finish">Selesai</button>
    <button v-else type="button" :disabled="busy" @click="emit('close')">Tutup editor</button>
  </section>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { mobileVariantService } from '@/services'
import { createVariantDraft, createVariantRunner } from '../pages/mobileVariantEditorState'

const props = defineProps({ product: { type: Object, required: true }, variant: Object, runner: Object })
const emit = defineEmits(['close', 'busy'])
const runner = props.runner ?? createVariantRunner(mobileVariantService, globalThis.localStorage)
const state = runner.state
const channels = [
  { key: 'agni', account: 'shopee-agnishopbjm', label: 'Shopee AgniShopBJM' },
  { key: 'gita', account: 'shopee-gitacollectionbjm', label: 'Shopee GitaCollectionBJM' },
  { key: 'tiktok', account: 'tiktok-agnishopbjm', label: 'TikTok AgniShopBJM' },
]
const labels = { verified: 'Terverifikasi', skipped: 'Dilewati', blocked: 'Perlu tindakan', running: 'Sedang diproses',
  under_review: 'Menunggu peninjauan', submitted_unverified: 'Hasil belum pasti' }
const logLabels = { verified: 'OK', rejected: 'DITOLAK', blocked: 'TERTAHAN', skipped: 'LEWATI', submitted_unverified: 'CEK' }
const phaseLabels = { prepare: 'Memeriksa identitas tiga toko…', stock_recording: 'Mencatat stok awal…',
  agni_submitting: 'Menyiapkan foto Shopee Agni…', agni_planning: 'Menyiapkan perubahan Shopee Agni…',
  agni_mutating: 'Mengirim atau memverifikasi perubahan Shopee Agni…',
  gita_preparing: 'Memeriksa produk Shopee Gita…', gita_planning: 'Menyiapkan perubahan Shopee Gita…',
  gita_mutating: 'Mengirim atau memverifikasi perubahan Shopee Gita…',
  tiktok_preparing: 'Memeriksa produk TikTok…', tiktok_planning: 'Menyiapkan perubahan TikTok…',
  tiktok_mutating: 'Mengirim atau memverifikasi perubahan TikTok…' }
const maxImageBytes = 5 * 1024 * 1024
const sides = { length: 'Panjang', width: 'Lebar', height: 'Tinggi' }
const message = ref('')
const heading = ref(null)
const logEntries = ref(null)
const working = ref(false)
const busy = computed(() => working.value || state.busy)
const run = computed(() => state.run)
const currentStep = computed(() => phaseLabels[run.value?.phase] || 'Memperbarui status proses…')
const required = computed(() => (run.value ? run.value.required_fields : props.product.required_fields) ?? [])
const terminal = computed(() => !state.needsStatusCheck && !run.value?.can_repair_agni && !run.value?.can_amend_agni && !required.value.length
  && ['partial', 'completed', 'blocked'].includes(run.value?.status))
const uncertain = computed(() => ['submitted_unverified', 'under_review'].includes(run.value?.status))
const amendmentSubmitted = ref(false)
const canAdvance = computed(() => !state.needsStatusCheck && (!run.value?.can_amend_agni || run.value?.agni_amendment_submitted || amendmentSubmitted.value)
  && !required.value.length && ['draft', 'running'].includes(run.value?.status))
const showForm = computed(() => !state.needsStatusCheck && !state.canDiscardDraft && (!run.value || required.value.length))
const needsTiers = computed(() => showForm.value && (!run.value || required.value.includes('variation_values')))
const supportedCorrection = computed(() => !run.value || required.value.every(key =>
  ['seller_sku', 'variation_values', 'sku_weight', 'sku_dimensions', ...channels.map(ch => 'images.' + ch.key)].includes(key)))
const photoChannels = computed(() => channels.filter(ch => !run.value || required.value.includes('images.' + ch.key)))
const title = computed(() => run.value ? 'Proses varian tiga toko' : props.variant ? 'Edit Varian' : 'Tambah Varian')
const draft = ref(createVariantDraft(props.product, props.variant))
const tiers = ref([])
const tierLoading = ref(false)
const tierReady = ref(false)
const tierError = ref('')
const modelDefaults = ref(null)
const weight = ref('')
const repairPrice = ref('')
const repairWeight = ref('')
let repairPriceOverridden = false
let repairWeightOverridden = false
function setRepairPrice(value) { repairPrice.value = value === '' ? '' : Number(value); repairPriceOverridden = true }
function setRepairWeight(value) { repairWeight.value = value; repairWeightOverridden = true }
const repairReady = computed(() => tierReady.value && !tierLoading.value && !tierError.value
  && Number.isSafeInteger(Number(repairPrice.value)) && Number(repairPrice.value) > 0
  && Number.isFinite(Number(repairWeight.value)) && Number(repairWeight.value) > 0)
const dimensions = reactive({ length: '', width: '', height: '' })
const staged = new Map()
const replacements = new Map()
let mounted = true
let statusTimer = null
const shouldPollStatus = () => (state.needsStatusCheck && Boolean(state.requestKey))
  || ['draft', 'running', 'submitted_unverified', 'under_review'].includes(run.value?.status)
function scheduleStatusPoll() {
  if (mounted && shouldPollStatus() && statusTimer === null) statusTimer = setTimeout(pollStatus, 5000)
}
async function pollStatus() {
  statusTimer = null
  if (!mounted || !shouldPollStatus()) return
  if (busy.value) { scheduleStatusPoll(); return }
  try {
    await runner.resume(props.product.product_id)
    if (mounted) message.value = ''
  } catch (err) {
    if (mounted) message.value = err.response?.data?.message || err.message || 'Status proses belum dapat dibaca.'
  } finally { scheduleStatusPoll() }
}

async function loadTierDefinitions() {
  if (tierLoading.value) return
  tierLoading.value = true
  tierReady.value = false
  tierError.value = ''
  modelDefaults.value = null
  try {
    const data = (await mobileVariantService.tiers(props.product.product_id)).data.data
    if (!Array.isArray(data?.tiers) || data.tiers.length < 1 || data.tiers.length > 2
      || data.tiers.some(tier => typeof tier.name !== 'string' || !tier.name.trim())) throw new Error('Tingkat variasi Agni tidak lengkap.')
    if (!mounted) return
    const current = data.variants?.[String(props.variant?.variant_id)] ?? []
    tiers.value = data.tiers.map(({ name }, index) => ({ name, value: current[index]?.name === name ? current[index].value : '' }))
    draft.value.updateSkuFromTiers(tiers.value)
    modelDefaults.value = data.model_defaults ?? null
    if (!run.value && draft.value.operation === 'add') draft.value.applyModelDefaults(modelDefaults.value)
    if ((run.value?.can_repair_agni || run.value?.can_amend_agni) && modelDefaults.value) {
      if (!repairPriceOverridden) repairPrice.value = modelDefaults.value.price
      if (!repairWeightOverridden) repairWeight.value = String(modelDefaults.value.sku_weight.value)
    }
    tierReady.value = true
  } catch (err) {
    if (mounted) tierError.value = err.response?.data?.message || err.message || 'Tingkat variasi Agni gagal dibaca.'
  } finally { tierLoading.value = false }
}
function setTierValue(index, value) {
  const changed = tiers.value[index].value !== value
  tiers.value[index].value = value
  draft.value.updateSkuFromTiers(tiers.value, changed)
}
function outcome(account) {
  const row = run.value.accounts?.[account]
  if (row?.reason_code === 'marketplace_rejected') return 'Ditolak marketplace'
  return labels[row?.status] || ({ skip: labels.skipped, blocked: labels.blocked })[row?.action] || 'Belum diproses'
}
function accountLabel(account) { return channels.find(channel => channel.account === account)?.label || '' }
function logStatus(status) { return logLabels[status] || 'INFO' }
async function perform(action) {
  if (busy.value) return
  working.value = true
  emit('busy', true)
  message.value = ''
  try { await action() }
  catch (err) { message.value = err.response?.data?.message || (err.response ? 'Permintaan varian gagal.' : err.message) }
  finally { working.value = false; emit('busy', false) }
}
function clearAssets() {
  for (const url of staged.keys()) URL.revokeObjectURL(url)
  staged.clear()
  replacements.clear()
}
function discard() {
  if (!runner.reset()) return
  clearAssets()
  draft.value = createVariantDraft(props.product, props.variant)
  tiers.value = []
  loadTierDefinitions()
  weight.value = ''
  modelDefaults.value = null
  Object.assign(dimensions, { length: '', width: '', height: '' })
  message.value = ''
}
function finish() {
  if (runner.reset()) emit('close')
}
function upload(channel, input) {
  const file = input.files?.[0]
  if (!file) return
  input.value = ''
  return perform(() => stagePhoto(channel, file))
}
async function stagePhoto(channel, file) {
  if (!['image/jpeg', 'image/png'].includes(file.type) || file.size > maxImageBytes) {
    throw new Error('Pilih JPEG atau PNG maksimal 5 MiB.')
  }
  const asset = await runner.upload(file)
  if (!mounted) return
  const url = URL.createObjectURL(file)
  staged.set(url, asset.asset_id)
  if (run.value) replacements.set(channel, asset.asset_id)
  draft.value.setPhoto(channel, url)
}
async function stageCachedPhoto() {
  const photo = draft.value.photos.agni
  if (!photo || staged.has(photo)) return
  const fallback = 'Foto katalog belum dapat disiapkan. Unggah foto Agni dari perangkat, lalu simpan kembali.'
  try {
    const url = new URL(photo, globalThis.location?.href)
    if (!['https:', 'http:'].includes(url.protocol) || url.username || url.password) throw new Error()
    const res = await fetch(url, { credentials: 'omit', referrerPolicy: 'no-referrer', redirect: 'error',
      signal: AbortSignal.timeout(20000) })
    const type = res.headers.get('content-type')?.split(';')[0].trim().toLowerCase()
    if (!res.ok || !['image/jpeg', 'image/png'].includes(type) || Number(res.headers.get('content-length')) > maxImageBytes) {
      throw new Error()
    }
    const reader = res.body.getReader()
    const chunks = []
    let size = 0
    while (true) {
      const { done, value } = await reader.read()
      if (done) break
      size += value.byteLength
      if (size > maxImageBytes) {
        await reader.cancel()
        throw new Error()
      }
      chunks.push(value)
    }
    if (mounted) await stagePhoto('agni', new Blob(chunks, { type }))
  } catch {
    throw new Error(fallback)
  }
}
function fields() {
  const values = {}
  if (!run.value || required.value.includes('seller_sku')) values.seller_sku = draft.value.sellerSku
  if (!run.value || required.value.includes('variation_values')) values.variation_values = tiers.value.map(tier => ({ ...tier }))
  if ((!run.value && draft.value.operation === 'add') || required.value.includes('sku_weight')) {
    values.sku_weight = { value: String(run.value ? weight.value : draft.value.weight), unit: 'GRAM' }
  }
  if (required.value.includes('sku_dimensions')) values.sku_dimensions = {
    ...Object.fromEntries(Object.entries(dimensions).map(([key, value]) => [key, String(value)])), unit: 'CENTIMETER',
  }
  for (const { key } of photoChannels.value) {
    const id = run.value ? replacements.get(key) : staged.get(draft.value.photos[key])
    if (id) (values.images ??= {})[key] = id
    else if (run.value) throw new Error('Unggah foto pengganti untuk toko ini.')
  }
  return values
}
async function advance() {
  let samePhaseSteps = 0
  while (mounted && canAdvance.value) {
    const previous = run.value.phase
    const next = await runner.step()
    if (next.step_notice) {
      message.value = next.step_notice
      break
    }
    if (next.phase !== previous) samePhaseSteps = 0
    else {
      // Shopee performs several mutations and final readback under one public phase.
      // Bound unchanged snapshots because a busy lease returns that same phase.
      samePhaseSteps++
      if (!['agni_mutating', 'gita_mutating'].includes(previous) || samePhaseSteps >= 6) break
    }
  }
}
function save() {
  return perform(async () => {
    if (!showForm.value || !supportedCorrection.value || (needsTiers.value && !tierReady.value)) return
    if (!run.value && draft.value.operation === 'add' && (
      Object.values(draft.value.prices).some(price => !Number.isSafeInteger(Number(price)) || Number(price) <= 0 || price === '')
      || !Number.isFinite(Number(draft.value.weight)) || Number(draft.value.weight) <= 0)) {
      throw new Error('Isi harga dan berat SKU sebelum menyimpan varian.')
    }
    if (!run.value) await stageCachedPhoto()
    if (!mounted) return
    const input = fields()
    if (run.value) {
      await runner.correct(input)
      replacements.clear()
    }
    else {
      const { operation, productId, variantId, prices, initialStock } = draft.value
      await runner.start({ ...input, operation, source_product_id: String(productId), prices: { ...prices },
        ...(operation === 'add' ? { initial_stock: initialStock } : { source_variant_id: String(variantId) }) })
    }
    await advance()
  })
}
function repairAgniModel() {
  return perform(async () => {
    if ((!run.value?.can_repair_agni && !run.value?.can_amend_agni) || !repairReady.value) return
    await runner.repairAgni({ price: Number(repairPrice.value),
      sku_weight: { value: String(repairWeight.value), unit: 'GRAM' } })
    amendmentSubmitted.value = true
    await advance()
  })
}
function checkStatus() {
  return perform(async () => {
    const previous = run.value
    const refreshOnly = state.needsStatusCheck
    const current = await runner.resume(props.product.product_id)
    // An unknown HTTP outcome requires a GET-only recovery. A subsequent explicit
    // check can reconcile an already recorded marketplace attempt on the server.
    if (!refreshOnly && uncertain.value && previous?.run_id === current?.run_id && previous.phase === current.phase
      && ['agni_mutating', 'gita_mutating', 'tiktok_mutating'].includes(current.phase)) await runner.step()
  })
}
onMounted(() => {
  heading.value?.focus()
  if (!props.runner) perform(() => runner.resume(props.product.product_id))
  else scheduleStatusPoll()
})
watch(() => [run.value?.status, state.needsStatusCheck], () => {
  if (shouldPollStatus()) scheduleStatusPoll()
  else if (statusTimer !== null) { clearTimeout(statusTimer); statusTimer = null }
})
watch(needsTiers, needed => { if (needed && !tierReady.value && !tierLoading.value) loadTierDefinitions() }, { immediate: true })
watch(() => Boolean(run.value?.can_repair_agni || run.value?.can_amend_agni), needed => {
  if (needed && !tierLoading.value) loadTierDefinitions()
}, { immediate: true })
watch(() => run.value?.agni_repair, repair => {
  if ((run.value?.can_repair_agni || run.value?.can_amend_agni) && repair) {
    repairPriceOverridden = false
    repairWeightOverridden = false
    repairPrice.value = repair.price
    repairWeight.value = repair.sku_weight?.unit === 'GRAM' ? repair.sku_weight.value
      : repair.sku_weight?.unit === 'KILOGRAM' ? String(Number(repair.sku_weight.value) * 1000) : ''
  }
}, { immediate: true })
watch(() => run.value?.can_amend_agni, canAmend => {
  if (!canAmend) amendmentSubmitted.value = false
})
watch(() => [run.value?.progress, busy.value, currentStep.value], async () => {
  await nextTick()
  if (logEntries.value) logEntries.value.scrollTop = logEntries.value.scrollHeight
}, { flush: 'post', immediate: true })
onBeforeUnmount(() => { mounted = false; if (statusTimer !== null) clearTimeout(statusTimer); clearAssets() })
</script>

<style scoped>
.variant-editor { display: grid; gap: .9rem; color: #253247; overflow-wrap: anywhere; }
.variant-editor h3, .variant-editor p, .results { margin: 0; }
.variant-editor h3 { font-size: 1.3rem; }
.process-log { display: grid; gap: .4rem; padding: .75rem; border-radius: .55rem; background: #152235; color: #eef5ff; font: .78rem/1.55 ui-monospace, SFMono-Regular, Consolas, monospace; }
.process-log ol { list-style: none; display: grid; gap: .3rem; max-height: 230px; overflow: auto; margin: 0; padding: 0; }
.process-log li { display: flex; gap: .6rem; overflow-wrap: anywhere; }
.process-log b { font-weight: 600; }
.log-state { flex: 0 0 75px; color: #8fe5b4; }
.process-log .rejected .log-state, .process-log .blocked .log-state { color: #ffb7a5; }
.process-log .submitted_unverified .log-state, .process-log .running .log-state { color: #f5d88c; }
.variant-editor p, .results { font-size: .92rem; line-height: 1.5; }
.variant-form, fieldset, label, .results { display: grid; gap: .6rem; min-width: 0; }
fieldset { border: 1px solid #cad4e2; border-radius: .65rem; padding: .85rem; }
legend, label, .results strong { font-weight: 600; }
label { gap: .25rem; font-size: .9rem; }
input, button { box-sizing: border-box; width: 100%; min-width: 0; max-width: 100%; min-height: 44px; border-radius: .45rem; font: inherit; }
input { border: 1px solid #8b9bb1; padding: .55rem; background: white; }
button { padding: .55rem .8rem; border: 1px solid #99a9bd; background: white; color: #24415e; cursor: pointer; }
button.save { background: #244a68; color: white; font-weight: 650; }
button:disabled { opacity: .55; cursor: wait; }
:focus-visible { outline: 3px solid #3169a0; outline-offset: 2px; }
.tier { display: grid; gap: .65rem; grid-template-columns: repeat(auto-fit, minmax(min(100%, 10rem), 1fr)); }
img { max-width: 6rem; max-height: 6rem; border-radius: .35rem; }
.results { padding: 0; list-style: none; }
.results li { display: grid; padding: .65rem .85rem; border-left: 3px solid #7892ab; background: #f4f7fa; }
[role="alert"] { color: #8b3029; }
</style>
