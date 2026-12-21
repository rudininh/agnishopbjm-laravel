<template>
  <section class="deletion-panel" aria-labelledby="variant-deletion-title">
    <h3 id="variant-deletion-title" ref="heading" tabindex="-1">Hapus Varian</h3>
    <dl v-if="run || variant" class="variant-identity">
      <dt>Varian</dt><dd>{{ run?.variant_name || variant?.variant_name || '—' }}</dd>
      <dt>SKU</dt><dd>{{ run?.seller_sku || variant?.seller_sku || '—' }}</dd>
      <dt>Stok Stock Master</dt><dd>{{ run?.stock_qty == null ? '—' : run.stock_qty + ' unit' }}</dd>
    </dl>
    <ol class="deletion-progress" aria-label="Status tiga marketplace" aria-live="polite">
      <li v-for="shop in deletionShops" :key="shop.key">
        <strong>{{ shop.label }}</strong>
        <span>{{ accountLabels[run?.accounts?.[shop.key]?.status] || 'Menunggu' }}</span>
      </li>
    </ol>
    <p v-if="state.busy" role="status">Memproses status marketplace…</p>
    <p v-if="state.error || run?.message" role="status">{{ state.error || run.message }}</p>
    <p v-if="run?.status === 'reconciliation_required' && !run.message" role="status">
      Hasil penghapusan belum pasti. Periksa status sebelum melanjutkan.
    </p>
    <p v-if="run?.status === 'completed' && deletionVerified(run)" role="status">Varian sudah tidak ada di ketiga marketplace.</p>
    <p v-else-if="run?.status === 'cancelled'" role="status">Proses penghapusan dibatalkan.</p>
    <p v-else-if="run?.status === 'blocked' && !run.message" role="status">Proses penghapusan diblokir.</p>
    <p v-if="catalogError" role="status">{{ catalogError }}</p>
    <p v-if="run?.can_confirm" class="delete-warning">
      Hapus SKU <strong>{{ run.seller_sku }}</strong> dari Shopee GitaCollectionBJM, TikTok AgniShopBJM, dan Shopee AgniShopBJM.
      Penghapusan marketplace tidak dapat dibatalkan dari dialog ini. Saldo dan riwayat Stock Master tetap tersimpan.
      Setelah konfirmasi, komputer server akan memeriksa data dan memproses penghapusan melalui Antrean Proses.
    </p>
    <div class="deletion-actions">
      <button v-if="run?.can_prepare && !run.queued_by_server && !run.can_confirm && !state.needsStatusCheck" type="button"
        :disabled="busy" @click="runner.prepare()">Muat Pratinjau</button>
      <button v-if="run?.can_confirm && !state.needsStatusCheck" type="button" class="delete-confirm"
        :disabled="busy || !run.seller_sku || !run.revision" @click="confirmDeletion">Konfirmasi Hapus Varian</button>
      <button v-if="!run?.queued_by_server && canDispatchDeletion(run) && !state.needsStatusCheck" type="button" class="delete-confirm"
        :disabled="busy" @click="runner.step()">Lanjutkan Penghapusan</button>
      <button v-if="run || state.needsStatusCheck" type="button" :disabled="busy"
        @click="runner.refresh()">Periksa Status</button>
      <button v-if="run?.can_cancel && !state.needsStatusCheck" type="button" :disabled="busy"
        @click="runner.cancel()">Batalkan Proses</button>
      <button type="button" :disabled="busy" @click="$emit('close')">Tutup Proses Hapus</button>
    </div>
  </section>
</template>

<script setup>
import { computed, onMounted, onUpdated, ref } from 'vue'
import { canDispatchDeletion, deletionShops, deletionVerified } from '../pages/mobileVariantDeletionState'

const props = defineProps({ runner: { type: Object, required: true }, variant: Object, catalogLoading: Boolean, catalogError: String })
const emit = defineEmits(['close', 'queued'])
async function confirmDeletion() {
  const result = await props.runner.confirm()
  if (result?.queued_by_server) emit('queued', result)
}

const heading = ref(null)
const state = computed(() => props.runner.state)
const run = computed(() => state.value.run)
const busy = computed(() => state.value.busy || props.catalogLoading)

const accountLabels = {
  waiting: 'Menunggu',
  present: 'Varian ditemukan',
  absent: 'Sudah tidak ada',
  already_absent: 'Sudah tidak ada',
  verified: 'Terhapus terverifikasi',
  rejected: 'Ditolak',
  blocked: 'Diblokir',
  uncertain: 'Belum pasti',
}

onMounted(() => heading.value?.focus())

onUpdated(() => {
  const active = globalThis.document?.activeElement
  if (active && (active === document.body || active.disabled)) heading.value?.focus()
})
</script>

<style scoped>
.variant-identity {
  display: grid;
  grid-template-columns: max-content minmax(0, 1fr);
  gap: .5rem 1rem;
}

dd { margin: 0; overflow-wrap: anywhere; }

.deletion-progress {
  background: #192335;
  color: #f1f5f9;
  border-radius: .5rem;
  padding: .75rem .75rem .75rem 2.25rem;
}

.deletion-progress li { padding: .4rem 0; }
.deletion-progress span { display: block; color: #cbd5e1; }
.delete-warning { border-left: 3px solid #b91c1c; padding-left: .75rem; }

.deletion-actions { display: flex; gap: .5rem; flex-wrap: wrap; }

.deletion-actions button {
  min-height: 44px;
  padding: .5rem .75rem;
  border: 1px solid #bec8d6;
  border-radius: .4rem;
  background: #fff;
  color: #192335;
  font: inherit;
}

.deletion-actions .delete-confirm { background: #a11616; color: white; border-color: #a11616; }
.deletion-actions button:disabled { opacity: .55; }
</style>
