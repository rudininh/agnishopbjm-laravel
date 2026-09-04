<template>
  <section class="process-queue" aria-label="Antrean Proses">
    <header>
      <div>
        <h2>Antrean Proses</h2>
        <small v-if="checkedAt" class="sync" :class="{ stale: error }">Terakhir diperiksa {{ checkedAt }}</small>
      </div>
      <button type="button" :disabled="loading || saving" @click="$emit('refresh'); readWorker()">Perbarui</button>
    </header>
    <div v-if="worker !== null" class="worker">
      <strong>{{ worker ? 'Worker aktif' : 'Worker nonaktif' }}</strong>
      <button type="button" :disabled="saving" @click="toggleWorker">{{ saving ? 'Menyimpan…' : worker ? 'Nonaktifkan worker' : 'Aktifkan worker' }}</button>
      <small>{{ worker ? 'Jika dinonaktifkan, proses yang sedang berjalan tetap dilanjutkan sampai akhir siklus.' : 'Input baru tetap tersimpan. Antrean dilanjutkan saat worker aktif kembali.' }}</small>
    </div>
    <p v-if="workerError" role="alert">{{ workerError }}</p>
    <p role="status">{{ active }} proses aktif · {{ attention }} perlu tindakan</p>
    <p v-if="error" role="alert">{{ error }}</p>
    <p v-else-if="!runs.length">{{ loading && !checkedAt ? 'Memuat antrean…' : 'Belum ada proses varian.' }}</p>
    <div v-if="runs.length" class="jobs">
      <article v-for="run in runs" :key="run.run_id" :class="{ attention: needsAction(run) }">
        <strong>{{ run.operation === 'delete' ? 'Hapus' : run.operation === 'edit' ? 'Edit' : 'Tambah' }} · {{ run.variant_name || 'Produk ' + run.source_product_id }}</strong>
        <span>{{ run.seller_sku }} · {{ status(run) }}</span>
        <small v-if="run.queued_at">{{ formatTime(run.queued_at) }}</small>
        <div v-for="channel in variantChannels" :key="channel.key" class="shop">
          <span>{{ channel.label }}</span><b>{{ run.operation === 'delete' ? deletionOutcome(run, channel.account) : variantOutcome(run, channel.account) }}</b>
        </div>
        <p v-if="run.queue_notice">{{ run.queue_notice }}</p>
        <template v-if="run.operation === 'delete'">
          <button type="button" :aria-expanded="expanded === run.run_id" @click="expanded = expanded === run.run_id ? null : run.run_id">{{ expanded === run.run_id ? 'Tutup detail' : 'Lihat detail' }}</button>
          <div v-if="expanded === run.run_id">
            <p>Produk Agni {{ run.source_product_id }} · Varian {{ run.source_variant_id }}</p>
            <p>Saldo dan riwayat Stock Master tetap tersimpan.</p>
            <p v-if="cancelError" role="alert">{{ cancelError }}</p>
            <button v-if="run.can_cancel" type="button" :disabled="cancelling" @click="cancelDeletion(run)">Batalkan penghapusan</button>
          </div>
        </template>
        <button v-else type="button" @click="$emit('open', run, $event.currentTarget)">Lihat detail</button>
      </article>
    </div>
  </section>
</template>

<script setup>
import { computed, ref, onMounted } from 'vue'
import { mobileVariantService, mobileVariantDeletionService } from '@/services'
import { activeVariantRun, variantChannels, variantOutcome } from '../pages/mobileVariantEditorState'

const props = defineProps({ runs: { type: Array, required: true }, loading: Boolean, error: String, checkedAt: String })
const emit = defineEmits(['open', 'refresh'])
const expanded = ref(null)
const cancelling = ref(false)
const cancelError = ref('')
async function cancelDeletion(run) {
  if (cancelling.value || !run.can_cancel) return
  cancelling.value = true
  cancelError.value = ''
  try {
    await mobileVariantDeletionService.cancel(run.run_id)
    expanded.value = null
  } catch {
    cancelError.value = 'Pembatalan belum berhasil. Periksa kembali hasil penghapusan.'
  } finally {
    cancelling.value = false
    emit('refresh')
  }
}
function deletionOutcome(run, account) {
  const value = run.accounts?.[account]?.status
  if (value === 'uncertain') return 'Menunggu verifikasi'
  if (run.status === 'blocked' && run.phase === account) return 'Terhenti'
  if (run.status === 'running' && run.phase === account) return 'Sedang diproses'
  return ({ verified: 'Terhapus terverifikasi', already_absent: 'Sudah tidak ada', rejected: 'Ditolak',
    blocked: 'Terhenti' })[value] || (activeVariantRun(run) ? 'Menunggu' : 'Tidak diproses')
}
const worker = ref(null)
const saving = ref(false)
const workerError = ref('')
async function readWorker() {
  if (!mobileVariantService.worker || saving.value) return
  saving.value = true
  try {
    worker.value = (await mobileVariantService.worker()).data.data?.enabled ?? null
    workerError.value = ''
  } catch {
    worker.value = null
    workerError.value = 'Status worker tidak tersedia. Tekan Perbarui untuk mencoba lagi.'
  } finally { saving.value = false }
}
onMounted(readWorker)
async function toggleWorker() {
  if (saving.value || worker.value === null) return
  saving.value = true
  try {
    const target = !worker.value
    const result = (await mobileVariantService.setWorker(target)).data.data
    if (result?.enabled !== target) throw Error()
    worker.value = target
    workerError.value = ''
  } catch {
    worker.value = null
    workerError.value = 'Perubahan belum terkonfirmasi. Tekan Perbarui untuk memeriksa jadwal Windows.'
  } finally { saving.value = false }
}
const active = computed(() => props.runs.filter(activeVariantRun).length)
const needsAction = run => run.status === 'blocked' || run.required_fields?.length || run.can_repair_agni || run.can_retry_agni
  || (run.can_amend_agni && !run.agni_amendment_submitted)
const attention = computed(() => props.runs.filter(needsAction).length)
const statuses = { queued: 'Menunggu giliran', draft: 'Menyiapkan', running: 'Diproses', completed: 'Selesai',
  cancelled: 'Dibatalkan', reconciliation_required: 'Menunggu verifikasi',
  partial: 'Selesai sebagian', under_review: 'Menunggu peninjauan', submitted_unverified: 'Hasil belum pasti' }
const status = run => needsAction(run) ? 'Perlu tindakan' : statuses[run.status] || run.message || 'Menunggu'
const formatTime = value => new Date(value).toLocaleString('id-ID', { dateStyle: 'medium', timeStyle: 'short' })
</script>

<style scoped>
.process-queue { background: white; margin: 15px; padding: 14px; border-radius: 12px; color: #253247; font-size: 14px; }
header, .shop { display: flex; justify-content: space-between; align-items: center; gap: .5rem; }
h2 { font-size: 18px; margin: 0; }
.sync { display: flex; align-items: center; gap: .35rem; margin-top: .2rem; font-variant-numeric: tabular-nums; }
.sync::before { content: ''; width: .45rem; height: .45rem; border-radius: 50%; background: #15803d; }
.sync.stale::before { background: #b45309; }
p { margin: .3rem 0; }
.jobs { max-height: 44vh; overflow-y: auto; }
.worker { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .5rem; background: #f1f6fc; padding: .75rem; border-radius: .6rem; margin: .65rem 0; }
.worker small { flex-basis: 100%; line-height: 1.45; }
article { display: grid; gap: .35rem; padding: .8rem; margin-top: .65rem; background: #f4f7fa; overflow-wrap: anywhere;
  border-left: 3px solid #396e94; border-radius: .5rem; }
.attention { border-color: #b45309; background: #fff7ed; }
.shop, small { font-size: 12px; color: #475569; }
.shop b { text-align: right; }
button { border-radius: .5rem; border: 1px solid #b6c9da; color: #244a68; background: white; min-height: 44px;
  padding: .5rem .8rem; cursor: pointer; font-weight: 600; }
[role="alert"] { color: #9f321e; }
</style>
