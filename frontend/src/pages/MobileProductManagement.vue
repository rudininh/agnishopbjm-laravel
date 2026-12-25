<template>
  <div class="mobile-product-page">
    <!-- Header -->
    <header class="mobile-header">
      <h1>📱 Kelola Produk</h1>
      <p class="subtitle">Katalog Shopee AgniShopBJM</p>
    </header>

    <section class="variant-entry" aria-labelledby="variant-entry-title" :inert="!!selectedProductData">
      <div>
        <p class="variant-entry-eyebrow">VARIAN PRODUK</p>
        <h2 id="variant-entry-title">Kelola varian di 3 marketplace</h2>
        <p>Pilih produk Shopee Agni di bawah untuk menambah, mengedit, atau menghapus variannya. Harga dan foto Gita serta TikTok dapat berbeda; stok mengikuti Stock Master.</p>
        <div class="variant-entry-channels" aria-label="Marketplace yang dikelola">
          <span>Shopee AgniShopBJM</span><span>Shopee GitaCollectionBJM</span><span>TikTok AgniShopBJM</span>
        </div>
      </div>
      <a class="variant-entry-action" href="#agni-product-search">Pilih produk Agni ↓</a>
    </section>

    <MobileVariantQueue :inert="!!selectedProductData" :runs="queue" :loading="queueLoading" :error="queueError"
      :checked-at="queueCheckedAt" @refresh="refreshQueue" @open="openQueueDetail" />

    <details class="mobile-access-guide" :inert="!!selectedProductData">
      <summary>Panduan membuka halaman ini di HP</summary>
      <div class="guide-header">
        <p class="guide-eyebrow">Akses dari handphone</p>
        <h2 id="mobile-access-guide-title">Panduan membuka halaman ini di HP</h2>
      </div>
      <ol class="guide-steps">
        <li>Pastikan handphone dan komputer server berada pada jaringan Wi-Fi yang sama.</li>
        <li>
          Buka browser di handphone, lalu masukkan alamat:
          <code class="guide-url">{{ mobileAccessUrl }}</code>
        </li>
        <li>
          Jika alamat tersebut tidak terbuka, gunakan alamat IP komputer sebagai cadangan:
          <code>{{ lanAccessUrl }}</code>.
        </li>
        <li>Jika suatu saat alamat tersebut berubah, cari IP komputer melalui Command Prompt dengan menjalankan <code>ipconfig</code>, lalu gunakan nilai IPv4 Address pada jaringan yang sedang dipakai.</li>
        <li>Pilih produk Agni untuk melihat varian, mengubah harga, atau memulai proses tambah, edit, dan hapus varian tiga marketplace.</li>
      </ol>
    </details>

    <section class="stock-master-panel" :inert="!!selectedProductData" aria-labelledby="stock-master-title">
      <div class="stock-master-heading">
        <p class="stock-master-eyebrow">Sumber stok harian</p>
        <h2 id="stock-master-title">Stock Master</h2>
        <p>Catat barang masuk, penjualan, retur, barang rusak, dan koreksi di sini. Marketplace belum diperbarui otomatis.</p>
      </div>

      <input
        v-model="stockMasterSearch"
        type="search"
        class="form-input"
        placeholder="Cari SKU, nama produk, atau varian Stock Master"
        @input="debouncedStockMasterSearch"
      />

      <p v-if="stockMasterLoading" class="stock-master-status">Mencari Stock Master...</p>
      <p v-else-if="stockMasterError" class="stock-master-error">{{ stockMasterError }}</p>

      <div v-if="stockMasterResults.length" class="stock-master-results">
        <button
          v-for="item in stockMasterResults"
          :key="item.id"
          type="button"
          :class="['stock-master-result', { selected: selectedStockMaster?.id === item.id }]"
          @click="selectStockMaster(item)"
        >
          <strong>{{ item.product_name || item.internal_sku }}</strong>
          <span>{{ item.variant_name || 'Varian standar' }} · {{ item.internal_sku }}</span>
          <b>{{ item.stock_qty }} unit</b>
        </button>
      </div>

      <form v-if="selectedStockMaster" class="stock-adjustment-form" @submit.prevent="submitStockAdjustment">
        <div class="selected-stock-master">
          <strong>{{ selectedStockMaster.product_name || selectedStockMaster.internal_sku }}</strong>
          <span>{{ selectedStockMaster.variant_name || 'Varian standar' }} · Stok Master {{ selectedStockMaster.stock_qty }} unit</span>
        </div>

        <div class="stock-adjustment-grid">
          <label class="form-group">
            <span>Arah stok</span>
            <select v-model="stockAdjustment.direction" class="form-input">
              <option value="increase">Tambah stok</option>
              <option value="decrease">Kurangi stok</option>
            </select>
          </label>
          <label class="form-group">
            <span>Jumlah</span>
            <input v-model.number="stockAdjustment.quantity" type="number" min="1" class="form-input" required />
          </label>
        </div>

        <label class="form-group">
          <span>Alasan</span>
          <select v-model="stockAdjustment.reason" class="form-input" required>
            <option value="receiving">Barang masuk</option>
            <option value="sale">Penjualan</option>
            <option value="return">Retur</option>
            <option value="damaged">Barang rusak</option>
            <option value="correction">Koreksi stok</option>
          </select>
        </label>
        <label class="form-group">
          <span>Catatan (opsional)</span>
          <textarea v-model="stockAdjustment.note" class="form-input" rows="2" placeholder="Contoh: nomor pesanan atau penerimaan barang"></textarea>
        </label>
        <button type="submit" class="btn-primary" :disabled="stockAdjustmentSubmitting">
          {{ stockAdjustmentSubmitting ? 'Mencatat...' : 'Catat Penyesuaian Stock Master' }}
        </button>
      </form>

      <div v-if="selectedStockMaster" class="delivery-state-list">
        <h3>Status tujuan marketplace</h3>
        <p v-for="state in Object.values(selectedStockMaster.delivery_states || {})" :key="state.account_key">
          <strong>{{ state.name }}:</strong> {{ formatDeliveryState(state.status) }}
        </p>
      </div>

      <div v-if="stockAdjustmentHistory.length" class="stock-history">
        <h3>Riwayat terakhir</h3>
        <p v-for="entry in stockAdjustmentHistory" :key="entry.id">
          {{ entry.delta > 0 ? '+' : '' }}{{ entry.delta }} unit · {{ entry.reason }} · stok akhir {{ entry.after_quantity }}
        </p>
      </div>
    </section>

    <!-- Search -->
    <div id="agni-product-search" class="search-section" :inert="!!selectedProductData">
      <div class="search-box">
        <input 
          v-model="searchQuery" 
          type="search" 
          placeholder="Cari nama produk, varian, atau SKU Shopee Agni"
          @input="debouncedSearch"
          class="search-input"
        />
      </div>
      <p class="catalog-note">Daftar hanya dari Shopee AgniShopBJM. Status TikTok dan Gita berdasarkan katalog tersimpan; stok dibandingkan per varian dengan Shopee Agni.</p>
    </div>

    <!-- Loading State -->
    <div v-if="loading" class="loading-state">
      <div class="spinner"></div>
      <p>Memuat produk...</p>
    </div>

    <!-- Error State -->
    <div v-else-if="error" class="error-state">
      <p>❌ {{ error }}</p>
      <button @click="loadProducts" class="retry-btn">Coba Lagi</button>
    </div>

    <!-- Products List -->
    <div v-else class="products-list" :inert="!!selectedProductData">
      <button
        v-for="product in products" 
        :key="product.product_id"
        type="button"
        class="product-card"
        :data-product-id="product.product_id"
        @click="selectProduct(product, $event.currentTarget)"
      >
        <div class="product-image">
          <img 
            :src="product.shopee_image || '/placeholder.png'"
            :alt="product.product_name"
            @error="handleImageError"
          />
        </div>
        <div class="product-info">
          <h3>{{ product.product_name }}</h3>
          <div class="marketplace-badges">
            <span class="badge shopee">Shopee AgniShopBJM</span>
            <span :class="['badge', product.is_active ? 'active-product' : 'inactive-product']">{{ product.is_active ? 'Aktif' : 'Nonaktif' }}</span>
          </div>
          <div class="product-stats">
            <span>Stok Shopee Agni: {{ product.shopee_stock ?? '—' }}</span>
            <span v-if="product.updated_at"> · Data {{ formatCachedAt(product.updated_at) }}</span>
          </div>
          <span class="product-variant-action">Buka untuk tambah, edit, atau hapus varian ›</span>
          <div class="destination-list">
            <div v-for="account in comparisonAccounts" :key="account.key" :class="['destination-card', destinationSummary(product, account.key).tone]">
              <strong>{{ account.label }}</strong>
              <span>{{ destinationSummary(product, account.key).productLabel }}</span>
              <small>{{ destinationSummary(product, account.key).variantLabel }}</small>
              <small>{{ destinationSummary(product, account.key).stockLabel }}</small>
              <small v-if="product.destinations?.[account.key]?.updated_at">Data {{ formatCachedAt(product.destinations[account.key].updated_at) }}</small>
            </div>
          </div>
        </div>
        <div class="product-arrow">›</div>
      </button>

      <!-- Empty State -->
      <div v-if="products.length === 0" class="empty-state">
        <p>📦 Tidak ada produk ditemukan</p>
      </div>

      <!-- Load More -->
      <div v-if="hasMore" class="load-more">
        <button @click="loadMore" :disabled="loadingMore" class="load-more-btn">
          {{ loadingMore ? 'Memuat...' : 'Muat Lebih Banyak' }}
        </button>
      </div>
    </div>

    <!-- Product Detail Modal -->
    <div v-if="selectedProductData" class="modal-backdrop" @click.self="closeModal">
      <div ref="modal" class="modal-content" role="dialog" tabindex="-1" aria-modal="true" aria-labelledby="mobile-product-title" @keydown="modalKeys">
        <div class="modal-header">
          <h2 id="mobile-product-title">{{ selectedProductData.product_name }}</h2>
          <button ref="closeButton" @click="closeModal" class="close-btn" aria-label="Tutup detail produk" :disabled="editorBusy || deletionBusy || updating">✕</button>
        </div>

        <div v-if="deletionOpen" class="modal-body">
          <MobileVariantDeletion :runner="deletionRunner" :variant="deletingVariant"
            :catalog-loading="deletionCatalogLoading" :catalog-error="deletionCatalogError" @close="closeDeletion" @queued="deletionQueued" />
        </div>
        <div v-else-if="editorOpen" class="modal-body">
          <MobileVariantEditor :product="selectedProductData" :variant="editingVariant" :runner="runner"
            @busy="editorBusy = $event" @close="closeEditor" />
        </div>
        <div v-else class="modal-body">
          <!-- Product Image -->
          <div class="detail-image">
            <img 
              :src="selectedProductData.main_image || '/placeholder.png'" 
              :alt="selectedProductData.product_name"
              @error="handleImageError"
            />
          </div>

          <!-- Marketplace Badge -->
          <div class="detail-badge">
            <span class="badge shopee">Shopee AgniShopBJM</span>
            <small v-if="selectedProductData.updated_at">Data Shopee tersimpan: {{ formatCachedAt(selectedProductData.updated_at) }}</small>
          </div>

          <div class="destination-list detail-destinations">
            <div v-for="account in comparisonAccounts" :key="account.key" :class="['destination-card', destinationSummary(selectedProductData, account.key).tone]">
              <strong>{{ account.label }}</strong>
              <span>{{ destinationSummary(selectedProductData, account.key).productLabel }}</span>
              <small>{{ destinationSummary(selectedProductData, account.key).variantLabel }}</small>
              <small>{{ destinationSummary(selectedProductData, account.key).stockLabel }}</small>
              <small v-if="selectedProductData.destinations?.[account.key]?.updated_at">Data {{ formatCachedAt(selectedProductData.destinations[account.key].updated_at) }}</small>
            </div>
          </div>

          <!-- Variants List -->
          <div class="variants-section">
            <p v-if="variantCatalogError" role="alert">{{ variantCatalogError }} <button type="button" :disabled="variantCatalogLoading" @click="refreshVariantCatalog(catalogRetry)">Muat ulang katalog</button></p>
            <p v-if="deletionRunner.state.run?.queued_by_server && deletionLocked" class="catalog-note">Penghapusan sedang diproses. Pantau hasilnya di Antrean Proses.</p>
            <p v-else-if="queueLocked" class="catalog-note">Varian sedang dalam antrean. Anda tetap bisa menambah atau mengedit varian. Tutup detail produk untuk melihat Antrean Proses.</p>
            <p v-else-if="canPauseDraft && !deletionLocked" class="catalog-note">Draf tambah varian akan dijeda selama penghapusan. Anda bisa melanjutkannya setelah selesai atau batal.</p>
            <p v-else-if="variantLocked && !deletionLocked && !runner.state.busy" class="catalog-note">Selesaikan proses varian yang aktif sebelum menghapus.</p>
            <button v-if="deletionLocked && !deletionBusy && !deletionRunner.state.run?.queued_by_server" type="button"
              ref="deletionStatusButton" class="btn-secondary" :disabled="deletionBusy"
              @click="openDeletion(null, $event.currentTarget)">Lanjutkan penghapusan</button>
            <button v-if="!deletionLocked && !runner.state.busy && (variantLocked || runner.state.run)" type="button" ref="statusButton" class="btn-secondary"
              :disabled="updating" @click="openEditor(null, $event.currentTarget)">{{ runner.state.run?.phase === 'prepare' ? 'Lanjutkan draf lama' : 'Lanjutkan proses manual' }}</button>
            <button v-else type="button" data-add-variant class="btn-primary" :disabled="updating || deletionLocked || variantLocked || loading" @click="openEditor(null, $event.currentTarget)">Tambah Varian</button>
            <template v-if="runner.state.run?.can_cancel_draft && !deletionLocked && !runner.state.needsStatusCheck">
              <button v-if="!confirmDraftCancel" type="button" class="btn-secondary" :disabled="updating || runner.state.busy"
                @click="confirmDraftCancel = true">Batalkan draf lama</button>
              <div v-else class="catalog-note">
                <p>Batalkan draf ini? Isian draf akan hilang. Stok dan varian di marketplace tetap sama.</p>
                <button type="button" class="btn-secondary" :disabled="runner.state.busy"
                  @click="confirmDraftCancel = false; draftCancelError = ''">Pertahankan draf</button>
                <button type="button" class="btn-primary" :disabled="updating || runner.state.busy"
                  @click="cancelLegacyDraft">Ya, batalkan draf</button>
                <p v-if="draftCancelError" role="alert">{{ draftCancelError }}</p>
              </div>
            </template>
            <h3>Varian Produk ({{ selectedProductData.variants.length }})</h3>
            <p v-if="!selectedProductData.variants.length" class="catalog-note">Produk Shopee Agni ini belum memiliki data varian yang dapat dibandingkan.</p>
            
            <div 
              v-for="variant in selectedProductData.variants" 
              :key="variant.variant_id"
              class="variant-card"
            >
              <div class="variant-header" @click="toggleVariant(variant.variant_id)">
                <div class="variant-image">
                  <img 
                    v-if="variant.image_url" 
                    :src="variant.image_url" 
                    :alt="variant.variant_name"
                    @error="handleImageError"
                  />
                  <div v-else class="image-placeholder">📦</div>
                </div>
                <div class="variant-info">
                  <strong>{{ variant.variant_name || 'Varian Standar' }}</strong>
                  <small>SKU: {{ variant.seller_sku || '-' }} · Stok Agni: {{ variant.stock ?? '—' }} unit</small>
                </div>
                <button class="expand-btn">
                  {{ expandedVariants.includes(variant.variant_id) ? '▼' : '▶' }}
                </button>
              </div>

              <button type="button" :data-edit-id="variant.variant_id" class="btn-secondary" :disabled="variantLocked || deletionLocked || updating || !!runner.state.run"
                @click="openEditor(variant, $event.currentTarget)">Edit Varian</button>
              <button type="button" :data-delete-id="variant.variant_id" class="btn-secondary"
                :disabled="deleteDisabled"
                @click="openDeletion(variant, $event.currentTarget)">Hapus Varian</button>
              <p v-if="deleteDisabled && !deletionBusy && !loading" class="catalog-note">
                {{ deletionLocked ? 'Periksa penghapusan yang aktif di bagian atas atau Antrean Proses.' :
                  queueLocked ? 'Tunggu antrean produk ini selesai.' : 'Selesaikan proses varian aktif terlebih dahulu.' }}
              </p>
              <div class="variant-marketplace-comparisons">
                <div v-for="account in comparisonAccounts" :key="account.key" :class="['variant-comparison', variantComparison(variant, account.key).tone]">
                  <strong>{{ account.label }}</strong>
                  <span>{{ variantComparison(variant, account.key).label }}</span>
                  <small>Stok {{ variantComparison(variant, account.key).stockLabel }}<template v-if="variantComparison(variant, account.key).difference !== null"> · Selisih {{ variantComparison(variant, account.key).difference }} unit</template></small>
                </div>
              </div>

              <!-- Variant Details (Expanded) -->
              <div v-if="expandedVariants.includes(variant.variant_id)" class="variant-details">
                <div class="detail-row">
                  <span class="detail-label">Harga Jual:</span>
                  <span class="detail-value">Rp {{ formatNumber(variant.price || 0) }}</span>
                </div>
                <div class="detail-row">
                  <span class="detail-label">Harga Modal:</span>
                  <span class="detail-value">Rp {{ formatNumber(variant.cost_price || 0) }}</span>
                </div>
                <div class="detail-row">
                  <span class="detail-label">Laba Kotor:</span>
                  <span class="detail-value profit">Rp {{ formatNumber((variant.price || 0) - (variant.cost_price || 0)) }}</span>
                </div>
                <div class="detail-row">
                  <span class="detail-label">Stok Shopee Agni:</span>
                  <span class="detail-value">{{ variant.stock ?? '—' }} unit</span>
                </div>
                <p class="stock-master-notice">Untuk mengubah stok, gunakan panel Stock Master di atas. Form ini hanya untuk harga.</p>

                <!-- Edit Form -->
                <div class="edit-form">
                  <div class="form-group">
                    <label>Harga Jual:</label>
                    <input 
                      v-model.number="editForm[variant.variant_id].price" 
                      type="number" 
                      min="0"
                      step="1000"
                      class="form-input"
                    />
                  </div>
                  <div class="form-group">
                    <label>Harga Modal:</label>
                    <input 
                      v-model.number="editForm[variant.variant_id].cost_price" 
                      type="number" 
                      min="0"
                      step="1000"
                      class="form-input"
                    />
                  </div>

                  <div class="form-actions">
                    <button 
                      @click="updateVariant(variant)"
                      :disabled="updating || variantLocked || queueLocked || deletionLocked"
                      class="btn-primary"
                    >
                      {{ updating ? 'Menyimpan...' : '💾 Simpan' }}
                    </button>
                    <button 
                      @click="resetForm(variant)"
                      class="btn-secondary"
                    >
                      🔄 Reset
                    </button>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- Success Toast -->
    <div v-if="successMessage" class="toast success">
      ✅ {{ successMessage }}
    </div>

  </div>
</template>

<script setup>
import { ref, reactive, computed, nextTick, shallowRef, onMounted, onBeforeUnmount, watch } from 'vue'
import MobileVariantEditor from '../components/MobileVariantEditor.vue'
import MobileVariantQueue from '../components/MobileVariantQueue.vue'
import MobileVariantDeletion from '../components/MobileVariantDeletion.vue'
import { mobileVariantDeletionService, mobileVariantService } from '@/services'
import { createVariantDeletionRunner, deletionTerminal, deletionVerified } from './mobileVariantDeletionState'
import { activeVariantRun, createVariantRunner } from './mobileVariantEditorState'
import api from '@/services/api'
import { createAdjustmentPayload, formatDeliveryState } from './mobileStockMasterState'
import { destinationSummary, variantComparison } from './mobileCatalogComparisonState'

// State
const loading = ref(false)
const loadingMore = ref(false)
const updating = ref(false)
const error = ref('')
const successMessage = ref('')
const searchQuery = ref('')
const products = ref([])
const selectedProductData = ref(null)
const runner = shallowRef(null)
const queue = shallowRef([])
const queueLoading = ref(false)
const queueError = ref('')
const queueCheckedAt = ref('')
const queueDetail = ref(false)
const catalogRetry = shallowRef(null)
const queueLocked = computed(() => queue.value.some(run =>
  String(run.source_product_id) === String(selectedProductData.value?.product_id) && activeVariantRun(run)))
let queueTimer
const queueDocument = globalThis.document
const queueWindow = globalThis.window
let queueRevision = 0
let disposed = false
const deletionRunner = shallowRef(null)
const deletionOpen = ref(false)
const deletingVariant = ref(null)
const deletionStatusButton = ref(null)
const deletionCatalogLoading = ref(false)
const deletionCatalogError = ref('')
const variantCatalogLoading = ref(false)
const variantCatalogError = ref('')
const deletionBusy = computed(() => deletionRunner.value?.state.busy || deletionCatalogLoading.value)
const deletionLocked = computed(() => {
  const state = deletionRunner.value?.state
  return deletionBusy.value || state?.needsStatusCheck
    || (!!state?.run && !['blocked', 'cancelled'].includes(state.run.status)
      && (!deletionVerified(state.run) || !!deletionCatalogError.value))
})
const editorOpen = ref(false)
const editingVariant = ref(null)
const editorBusy = ref(false)
const modal = ref(null)
const closeButton = ref(null)
const statusButton = ref(null)
const confirmDraftCancel = ref(false)
const draftCancelError = ref('')
let detailLauncher
let editorLauncher
let deletionLauncher
let refreshedDeletionId
let refreshedVariantRunId
const variantLocked = computed(() => {
  const state = runner.value?.state
  return !!state && (state.busy || state.needsStatusCheck || state.canDiscardDraft || state.run?.can_repair_agni || state.run?.can_amend_agni
    || state.run?.required_fields?.length > 0
    || (!!state.run && !['partial', 'completed', 'blocked'].includes(state.run.status)))
})
const expandedVariants = ref([])
const canPauseDraft = computed(() => {
  const state = runner.value?.state
  return state?.run?.can_pause_for_deletion === true && !state.busy && !state.needsStatusCheck
    && !state.run.queued_by_server && state.run.phase === 'prepare'
})
const deleteDisabled = computed(() => loading.value || updating.value || stockAdjustmentSubmitting.value
  || queueLocked.value || deletionLocked.value || (variantLocked.value && !canPauseDraft.value))
const editForm = reactive({})
const stockMasterSearch = ref('')
const stockMasterResults = ref([])
const selectedStockMaster = ref(null)
const stockMasterLoading = ref(false)
const stockMasterError = ref('')
const stockAdjustmentSubmitting = ref(false)
const stockAdjustmentHistory = ref([])
const stockAdjustment = reactive({
  direction: 'decrease',
  quantity: 1,
  reason: 'sale',
  note: '',
})
const fallbackImage = '/agni-logo.png'
const mobileAccessUrl = 'http://agnishopbjm-laravel.test/mobile/kelola-produk'
const lanAccessUrl = 'http://192.168.18.6/mobile/kelola-produk'

// Pagination
const currentPage = ref(1)
const totalPages = ref(1)

const comparisonAccounts = [
  { key: 'tiktok-agnishopbjm', label: 'TikTok AgniShopBJM' },
  { key: 'shopee-gitacollectionbjm', label: 'Shopee GitaCollectionBJM' },
]

// Computed
const hasMore = computed(() => currentPage.value < totalPages.value)

// Methods
let catalogRequest = 0
const loadProducts = async (reset = true) => {
  const request = ++catalogRequest
  try {
    if (reset) {
      loading.value = true
      currentPage.value = 1
      products.value = []
    } else {
      loadingMore.value = true
    }
    
    error.value = ''

    const response = await api.get('/mobile/products', {
      params: {
        search: searchQuery.value.trim(),
        page: currentPage.value,
        per_page: 20,
      }
    })

    if (request !== catalogRequest) return true
    if (response.data.success) {
      if (reset) {
        products.value = response.data.data
      } else {
        products.value.push(...response.data.data)
      }
      
      currentPage.value = response.data.pagination.current_page
      totalPages.value = response.data.pagination.last_page
      return true
    } else {
      error.value = response.data.message || 'Gagal memuat produk'
    }
  } catch (err) {
    if (request !== catalogRequest) return true
    error.value = err.response?.data?.message || 'Terjadi kesalahan saat memuat produk'
    console.error('Error loading products:', err)
  } finally {
    if (request === catalogRequest) {
      loading.value = false
      loadingMore.value = false
    }
  }
}

const loadMore = () => {
  currentPage.value++
  loadProducts(false)
}

let searchTimeout
const debouncedSearch = () => {
  catalogRequest++
  loading.value = true
  clearTimeout(searchTimeout)
  searchTimeout = setTimeout(() => {
    loadProducts(true)
  }, 300)
}

let stockMasterSearchTimeout
const debouncedStockMasterSearch = () => {
  clearTimeout(stockMasterSearchTimeout)
  stockMasterSearchTimeout = setTimeout(() => {
    loadStockMaster()
  }, 350)
}

const loadStockMaster = async () => {
  if (!stockMasterSearch.value.trim()) {
    stockMasterResults.value = []
    return
  }

  try {
    stockMasterLoading.value = true
    stockMasterError.value = ''
    const response = await api.get('/mobile/stock-master/search', {
      params: { search: stockMasterSearch.value, per_page: 10 },
    })
    stockMasterResults.value = response.data.data || []
  } catch (err) {
    stockMasterError.value = err.response?.data?.message || 'Gagal mencari Stock Master.'
  } finally {
    stockMasterLoading.value = false
  }
}

const selectStockMaster = async (item) => {
  selectedStockMaster.value = item
  stockAdjustmentHistory.value = []

  try {
    const response = await api.get('/mobile/stock-master/adjustments', {
      params: { stock_master_id: item.id, limit: 5 },
    })
    stockAdjustmentHistory.value = response.data.data || []
  } catch (err) {
    stockMasterError.value = err.response?.data?.message || 'Gagal memuat riwayat stok.'
  }
}

const submitStockAdjustment = async () => {
  try {
    stockAdjustmentSubmitting.value = true
    stockMasterError.value = ''
    const payload = createAdjustmentPayload({
      stockMasterId: selectedStockMaster.value?.id,
      ...stockAdjustment,
    })
    const response = await api.post('/mobile/stock-master/adjustments', payload)
    const adjustment = response.data.data
    selectedStockMaster.value = {
      ...selectedStockMaster.value,
      stock_qty: adjustment.after_quantity,
      delivery_states: adjustment.delivery_states,
    }
    stockAdjustmentHistory.value = [adjustment, ...stockAdjustmentHistory.value].slice(0, 5)
    stockAdjustment.quantity = 1
    stockAdjustment.note = ''
    showSuccess('Penyesuaian Stock Master berhasil dicatat. Marketplace belum diperbarui otomatis.')
  } catch (err) {
    stockMasterError.value = err.response?.data?.message || err.message || 'Gagal mencatat penyesuaian stok.'
  } finally {
    stockAdjustmentSubmitting.value = false
  }
}

function rememberQueueRun(run) {
  const previous = queue.value.find(row => row.run_id === run.run_id)
  if (!previous) queue.value = [run, ...queue.value]
  else queue.value = queue.value.map(row => row === previous ? { ...row, ...run } : row)
}

function pollQueue() {
  if (disposed || queueDocument?.hidden || queueLoading.value) return
  return refreshQueue()
}

function queueVisibilityChanged() {
  clearTimeout(queueTimer)
  if (!queueDocument?.hidden) pollQueue()
}

async function refreshQueue() {
  if (disposed) return
  clearTimeout(queueTimer)
  const revision = ++queueRevision
  queueLoading.value = true
  let runs
  try {
    runs = (await mobileVariantService.queue()).data.data
    if (disposed || revision !== queueRevision) return
    if (!Array.isArray(runs)) throw Error()
    queueCheckedAt.value = new Date().toLocaleTimeString('id-ID', { hour12: false })
    queueError.value = ''
  } catch {
    if (!disposed && revision === queueRevision) queueError.value = 'Antrean belum dapat diperbarui. Sistem akan mencoba lagi secara otomatis.'
    return
  } finally {
    if (!disposed && revision === queueRevision) {
      queueLoading.value = false
      if (!queueDocument?.hidden) {
        const delay = queueError.value ? 4000 : runs.some(activeVariantRun) ? 2000 : 8000
        queueTimer = setTimeout(pollQueue, delay)
      }
    }
  }

  // Catalog reads can take longer than a queue poll.
  try {
    const pending = new Set(queue.value.filter(activeVariantRun).map(run => run.run_id))
    queue.value = runs
    const finished = runs.filter(run => pending.has(run.run_id) && ['completed', 'complete'].includes(run.phase)
      && ['partial', 'completed'].includes(run.status))
    const deletion = deletionRunner.value?.state.run
    if (deletion?.queued_by_server && !deletionTerminal(deletion)
      && runs.some(row => row.run_id === deletion.id && deletionTerminal(row)) && !queueDetail.value && selectedProductData.value) {
      await deletionRunner.value.refresh()
    }
    const current = finished.find(run => String(run.source_product_id) === String(selectedProductData.value?.product_id))
    if (current && !queueDetail.value && current.operation !== 'delete') await refreshVariantCatalog(current)
    else if (finished.length) await loadProducts(true)
  } catch {
    if (!disposed && revision === queueRevision) queueError.value = 'Status antrean diterima, tetapi detail produk belum dapat diperbarui.'
  }
}

function deletionQueued(run) {
  rememberQueueRun({ ...run, operation: 'delete', run_id: run.id })
  closeModal()
  showSuccess('Penghapusan masuk Antrean Proses. Anda bisa menutup halaman ini.')
  refreshQueue()
}

function queued(run) {
  rememberQueueRun(run)
  editorBusy.value = false
  if (editorOpen.value) closeEditor()
  showSuccess('Varian masuk antrean. Silakan lanjutkan pengisian.')
  refreshQueue()
}

async function openQueueDetail(run, launcher) {
  if (loading.value || selectedProductData.value) return
  detailLauncher = launcher
  // Isolate queue details from localStorage, which belongs to the next product draft.
  runner.value = createVariantRunner(mobileVariantService, null, { snapshot: run })
  queueDetail.value = true
  editingVariant.value = run.source_variant_id ? { variant_id: run.source_variant_id, seller_sku: run.seller_sku,
    variant_name: run.variant_name } : null
  selectedProductData.value = { product_id: run.source_product_id, product_name: run.seller_sku || run.variant_name || 'Antrean Proses' }
  editorOpen.value = true
  try { await runner.value.resume(run.source_product_id) }
  catch { /* Show the last queue snapshot with a status check. */ }
}

const selectProduct = async (product, launcher) => {
  if (loading.value || selectedProductData.value) return
  detailLauncher = launcher
  try {
    loading.value = true
    const productId = product.product_id

    const response = await api.get('/mobile/products/detail', {
      params: {
        product_id: productId,
      }
    })

    if (response.data.success) {
      runner.value = createVariantRunner(mobileVariantService, globalThis.localStorage, { onQueued: queued })
      variantCatalogError.value = ''
      deletionRunner.value = createVariantDeletionRunner(mobileVariantDeletionService, globalThis.localStorage)
      deletionCatalogError.value = ''
      selectedProductData.value = response.data.data
      
      // Initialize edit form for all variants
      selectedProductData.value.variants.forEach(variant => {
        editForm[variant.variant_id] = {
          price: variant.price || 0,
          cost_price: variant.cost_price || 0,
        }
      })
      
      expandedVariants.value = []
      await deletionRunner.value.selectProduct(productId)
      try {
        const active = await runner.value.resume(productId)
        if (active?.queued_by_server) {
          rememberQueueRun(active)
          refreshQueue()
        } else if (active?.status === 'completed' && !variantLocked.value) {
          runner.value.reset()
        }
      }
      catch { /* The editor keeps the saved request and offers a status check. */ }
      const deletion = deletionRunner.value.state
      if ((deletion.run && !deletion.run.queued_by_server && !deletionTerminal(deletion.run)) || deletion.needsStatusCheck || deletionCatalogError.value) {
        openDeletion(null)
      }
      else if (!runner.value.state.run?.can_cancel_draft && runner.value.state.run?.phase !== 'prepare' && (runner.value.state.run || variantLocked.value)) openEditor(null)
      else await nextTick(() => closeButton.value?.focus())
    } else {
      error.value = response.data.message || 'Gagal memuat detail produk'
    }
  } catch (err) {
    error.value = err.response?.data?.message || 'Terjadi kesalahan'
    console.error('Error loading product detail:', err)
  } finally {
    loading.value = false
  }
}

async function cancelLegacyDraft() {
  draftCancelError.value = ''
  try {
    await runner.value.cancelDraft()
  } catch (err) {
    draftCancelError.value = err.response?.data?.message || 'Pembatalan belum terkonfirmasi. Coba lagi atau buka ulang produk.'
    return
  }
  showSuccess('Draf lama dibatalkan. Anda bisa menambah varian baru.')
  refreshQueue()
}

function openEditor(variant, launcher) {
  if (editorOpen.value || deletionOpen.value || deletionLocked.value || updating.value || runner.value.state.busy) return
  editorLauncher = launcher
  const savedId = runner.value.state.run?.source_variant_id
  editingVariant.value = savedId ? selectedProductData.value.variants.find(row => String(row.variant_id) === String(savedId)) : variant
  editorOpen.value = true
}

async function closeEditor() {
  if (editorBusy.value) return
  if (queueDetail.value) return closeModal()
  editorOpen.value = false
  await nextTick()
  const target = statusButton.value || (editingVariant.value
    ? modal.value?.querySelector?.('[data-edit-id="' + editingVariant.value.variant_id + '"]')
    : modal.value?.querySelector?.('[data-add-variant]'))
  ;(target || closeButton.value || editorLauncher)?.focus()
}

async function openDeletion(variant, launcher) {
  if (editorOpen.value || deletionOpen.value || updating.value) return
  if (variant && deleteDisabled.value) return
  deletionLauncher = launcher
  deletingVariant.value = variant
  deletionOpen.value = true
  await nextTick()
  if (modal.value) modal.value.scrollTop = 0
  if (variant) {
    const run = await deletionRunner.value.start(variant)
    if (run?.can_prepare && !run.can_confirm) await deletionRunner.value.prepare()
  }
}

async function closeDeletion() {
  if (deletionBusy.value) return
  if (deletionTerminal(deletionRunner.value.state.run) && !runner.value.state.run && !runner.value.state.needsStatusCheck) {
    // Another device may have started deletion while a manual draft was paused.
    try { await runner.value.resume(selectedProductData.value.product_id) }
    catch { /* Keep the recovery action available when the status check fails. */ }
  }
  deletionOpen.value = false
  await nextTick()
  const id = deletingVariant.value?.variant_id
  const launchButton = id && modal.value?.querySelector?.('[data-delete-id="' + id + '"]:enabled')
  ;(launchButton || deletionStatusButton.value || closeButton.value || deletionLauncher)?.focus()
}

watch(() => deletionRunner.value?.state.run, async (run, previous) => {
  if (!deletionVerified(run) || deletionCatalogLoading.value || refreshedDeletionId === run.id) return
  if (!previous && !selectedProductData.value?.variants.some(row => String(row.variant_id) === String(run.source_variant_id))) {
    return
  }
  deletionCatalogLoading.value = true
  deletionCatalogError.value = ''
  try {
    const response = await api.get('/mobile/products/detail', { params: { product_id: run.source_product_id } })
    if (!response.data.success) throw Error(response.data.message)
    selectedProductData.value = response.data.data
    for (const variant of selectedProductData.value.variants) resetForm(variant)
    if (!(await loadProducts(true))) throw Error(error.value)
    refreshedDeletionId = run.id
  } catch {
    deletionCatalogError.value = 'Katalog belum dapat dimuat ulang. Tekan Periksa Status untuk mencoba lagi.'
  } finally {
    deletionCatalogLoading.value = false
  }
})

async function refreshVariantCatalog(run) {
  if (!run || run.phase !== 'completed' || !['completed', 'partial'].includes(run.status)
    || variantCatalogLoading.value || refreshedVariantRunId === run.run_id
    || String(selectedProductData.value?.product_id) !== String(run.source_product_id)) return
  variantCatalogLoading.value = true
  const selectedRunner = runner.value
  variantCatalogError.value = ''
  try {
    const response = await api.get('/mobile/products/detail', { params: { product_id: run.source_product_id } })
    if (!response.data.success) throw Error(response.data.message)
    if (runner.value !== selectedRunner || !selectedProductData.value) return
    selectedProductData.value = response.data.data
    for (const variant of selectedProductData.value.variants) resetForm(variant)
    if (!(await loadProducts(true))) throw Error(error.value)
    refreshedVariantRunId = run.run_id
  } catch {
    catalogRetry.value = run
    variantCatalogError.value = 'Katalog varian belum dapat dimuat ulang.'
  } finally {
    variantCatalogLoading.value = false
  }
}

watch(() => runner.value?.state.run, run => {
  confirmDraftCancel.value = false
  draftCancelError.value = ''
  if (!run) return
  if (queueDetail.value) {
    const previous = queue.value.find(row => row.run_id === run.run_id)
    if (previous && activeVariantRun(previous) && run.phase === 'completed') loadProducts(true)
    rememberQueueRun(run)
  } else refreshVariantCatalog(run)
})

function modalKeys(event) {
  if (event.key === 'Escape') {
    event.preventDefault()
    if (deletionOpen.value) closeDeletion()
    else if (editorOpen.value) closeEditor()
    else closeModal()
  }
  if (event.key !== 'Tab') return
  const dialog = modal.value
  const controls = [...dialog.querySelectorAll('button:enabled, input:enabled, select:enabled, textarea:enabled')]
  const first = controls[0], last = controls.at(-1)
  if (deletionOpen.value) {
    const heading = dialog.querySelector('#variant-deletion-title')
    const active = document.activeElement
    if (!first || !dialog.contains(active) || active === heading) {
      event.preventDefault()
      const target = (event.shiftKey ? last : first) || heading || dialog
      target.focus()
      return
    }
  }
  if ((event.shiftKey && document.activeElement === first) || (!event.shiftKey && document.activeElement === last)) {
    event.preventDefault()
    ;(event.shiftKey ? last : first)?.focus()
  }
}

onBeforeUnmount(() => {
  disposed = true
  catalogRequest++
  clearTimeout(searchTimeout)
  clearTimeout(queueTimer)
  queueDocument?.removeEventListener?.('visibilitychange', queueVisibilityChanged)
  queueWindow?.removeEventListener?.('online', pollQueue)
  queueWindow?.removeEventListener?.('pageshow', pollQueue)
  deletionRunner.value?.dispose()
})

const closeModal = () => {
  if (editorBusy.value || deletionBusy.value || runner.value?.state.busy || updating.value) return
  deletionOpen.value = false
  editorOpen.value = false
  const wasQueueDetail = queueDetail.value
  queueDetail.value = false
  if (wasQueueDetail) refreshQueue()
  const productId = selectedProductData.value.product_id
  selectedProductData.value = null
  expandedVariants.value = []
  nextTick(() => {
    if (wasQueueDetail) return detailLauncher?.focus()
    const target = globalThis.document?.querySelector?.('[data-product-id="' + productId + '"]')
    ;(target || detailLauncher)?.focus()
  })
}

const toggleVariant = (variantId) => {
  const index = expandedVariants.value.indexOf(variantId)
  if (index > -1) {
    expandedVariants.value.splice(index, 1)
  } else {
    expandedVariants.value.push(variantId)
  }
}

const updateVariant = async (variant) => {
  if (variantLocked.value || queueLocked.value || deletionLocked.value || updating.value || editorOpen.value || deletionOpen.value) return
  try {
    updating.value = true
    const formData = editForm[variant.variant_id]

    const response = await api.post('/mobile/products/update-stock-price', {
      marketplace: 'shopee',
      product_id: selectedProductData.value.product_id,
      variant_id: variant.variant_id,
      price: formData.price,
      cost_price: formData.cost_price,
    })

    if (response.data.success) {
      // Update local data
      variant.price = formData.price
      variant.cost_price = formData.cost_price

      showSuccess('Berhasil diupdate!')
      
      // Refresh products list
      loadProducts(true)
    } else {
      error.value = response.data.message || 'Gagal update'
    }
  } catch (err) {
    error.value = err.response?.data?.message || 'Terjadi kesalahan saat update'
    console.error('Error updating variant:', err)
  } finally {
    updating.value = false
  }
}

const resetForm = (variant) => {
  editForm[variant.variant_id] = {
    price: variant.price || 0,
    cost_price: variant.cost_price || 0,
  }
}

const showSuccess = (message) => {
  successMessage.value = message
  setTimeout(() => {
    successMessage.value = ''
  }, 3000)
}

const formatNumber = (value) => {
  if (!value) return '0'
  return new Intl.NumberFormat('id-ID').format(value)
}

const formatCachedAt = (value) => String(value || '').replace('T', ' ').slice(0, 16)

const handleImageError = (e) => {
  e.target.src = fallbackImage
}

// Lifecycle
onMounted(() => {
  loadProducts()
  queueDocument?.addEventListener?.('visibilitychange', queueVisibilityChanged)
  queueWindow?.addEventListener?.('online', pollQueue)
  queueWindow?.addEventListener?.('pageshow', pollQueue)
  pollQueue()
})
</script>

<style scoped>
.mobile-product-page {
  min-height: 100vh;
  background: #f5f5f5;
  padding-bottom: 20px;
}

.mobile-header {
  background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
  color: white;
  padding: 20px;
  text-align: center;
  box-shadow: 0 2px 10px rgba(0,0,0,0.1);
}

.mobile-header h1 {
  margin: 0;
  font-size: 24px;
  font-weight: 600;
}

.subtitle {
  margin: 5px 0 0;
  opacity: 0.9;
  font-size: 14px;
}

.variant-entry {
  margin: 14px 15px;
  padding: 18px;
  border-radius: 16px;
  background: #eef2ff;
  border: 1px solid #c7d2fe;
  color: #1e293b;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
}

.variant-entry-eyebrow {
  margin: 0 0 4px;
  color: #4338ca;
  font-size: 11px;
  font-weight: 800;
  letter-spacing: .08em;
}

.variant-entry h2 { margin: 0 0 6px; font-size: 19px; }
.variant-entry p:not(.variant-entry-eyebrow) { margin: 0; font-size: 13px; line-height: 1.5; }
.variant-entry-channels { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 12px; }
.variant-entry-channels span { padding: 5px 8px; border-radius: 999px; background: white; font-size: 11px; font-weight: 600; }
.variant-entry-action { display: inline-block; border-radius: 9px; padding: 10px 14px; background: #4338ca; color: white; font-weight: 700; text-decoration: none; font-size: 13px; }
.variant-entry-action:focus-visible { outline: 3px solid #0f172a; outline-offset: 3px; }
.product-variant-action { display: inline-block; margin-top: 8px; color: #4338ca; font-weight: 700; font-size: 12px; }

.search-section {
  background: white;
  padding: 15px;
  box-shadow: 0 2px 5px rgba(0,0,0,0.05);
}

.search-box {
  margin-bottom: 12px;
}

.catalog-note {
  color: #475569;
  font-size: 12px;
  line-height: 1.45;
  margin: 0;
}

.search-input {
  width: 100%;
  padding: 12px 15px;
  border: 2px solid #e0e0e0;
  border-radius: 25px;
  font-size: 15px;
  outline: none;
  transition: all 0.3s;
}

.search-input:focus {
  border-color: #667eea;
  box-shadow: 0 0 0 3px rgba(102, 126, 234, 0.1);
}

.filter-tabs {
  display: flex;
  gap: 8px;
  overflow-x: auto;
  -webkit-overflow-scrolling: touch;
}

.tab-btn {
  flex: 1;
  min-width: 100px;
  padding: 10px 16px;
  border: 2px solid #e0e0e0;
  background: white;
  border-radius: 20px;
  font-size: 14px;
  font-weight: 500;
  cursor: pointer;
  transition: all 0.3s;
  white-space: nowrap;
}

.tab-btn.active {
  background: #667eea;
  color: white;
  border-color: #667eea;
}

.loading-state, .error-state {
  text-align: center;
  padding: 40px 20px;
}

.spinner {
  width: 40px;
  height: 40px;
  margin: 0 auto 15px;
  border: 4px solid #f3f3f3;
  border-top: 4px solid #667eea;
  border-radius: 50%;
  animation: spin 1s linear infinite;
}

@keyframes spin {
  0% { transform: rotate(0deg); }
  100% { transform: rotate(360deg); }
}

.retry-btn {
  margin-top: 15px;
  padding: 10px 24px;
  background: #667eea;
  color: white;
  border: none;
  border-radius: 20px;
  font-size: 14px;
  cursor: pointer;
}

.products-list {
  padding: 15px;
}

.product-card {
  background: white;
  border: 0;
  border-radius: 12px;
  color: inherit;
  font: inherit;
  padding: 15px;
  margin-bottom: 12px;
  display: flex;
  align-items: flex-start;
  gap: 12px;
  text-align: left;
  width: 100%;
  box-shadow: 0 2px 8px rgba(0,0,0,0.08);
  cursor: pointer;
  transition: all 0.3s;
}

.product-card:active {
  transform: scale(0.98);
  box-shadow: 0 1px 4px rgba(0,0,0,0.12);
}

.product-image {
  flex-shrink: 0;
  width: 70px;
  height: 70px;
  border-radius: 8px;
  overflow: hidden;
  background: #f5f5f5;
}

.product-image img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.product-info {
  flex: 1;
  min-width: 0;
}

.product-info h3 {
  margin: 0 0 8px;
  font-size: 15px;
  font-weight: 600;
  color: #333;
  overflow: hidden;
  text-overflow: ellipsis;
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
}

.marketplace-badges {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin-bottom: 8px;
}

.badge {
  display: inline-block;
  padding: 4px 10px;
  border-radius: 12px;
  font-size: 11px;
  font-weight: 600;
}

.badge.shopee {
  background: #ee4d2d;
  color: white;
}

.badge.tiktok {
  background: #000;
  color: white;
}

.badge.active-product {
  background: #dcfce7;
  color: #166534;
}

.badge.inactive-product {
  background: #e2e8f0;
  color: #475569;
}

.destination-list {
  display: grid;
  gap: 8px;
  margin-top: 10px;
}

.destination-card,
.variant-comparison {
  background: #f8fafc;
  border-left: 3px solid #94a3b8;
  border-radius: 7px;
  display: grid;
  gap: 2px;
  padding: 8px 10px;
}

.destination-card strong,
.variant-comparison strong {
  font-size: 12px;
}

.destination-card span,
.variant-comparison span {
  font-size: 12px;
  font-weight: 600;
}

.destination-card small,
.variant-comparison small {
  color: #475569;
  font-size: 11px;
  line-height: 1.35;
}

.destination-card.success,
.variant-comparison.success { border-color: #16a34a; }
.destination-card.warning,
.variant-comparison.warning { border-color: #d97706; }
.destination-card.danger,
.variant-comparison.danger { border-color: #dc2626; }

.detail-destinations {
  margin: 0 0 18px;
}

.variant-marketplace-comparisons {
  display: grid;
  gap: 6px;
  padding: 0 12px 12px;
}

.product-stats {
  font-size: 12px;
  color: #666;
}

.stat {
  margin-bottom: 2px;
}

.stat .label {
  font-weight: 600;
  margin-right: 4px;
}

.product-arrow {
  font-size: 24px;
  color: #ccc;
  flex-shrink: 0;
}

.empty-state {
  text-align: center;
  padding: 60px 20px;
  color: #999;
  font-size: 15px;
}

.load-more {
  text-align: center;
  margin-top: 20px;
}

.load-more-btn {
  padding: 12px 32px;
  background: white;
  border: 2px solid #667eea;
  color: #667eea;
  border-radius: 25px;
  font-size: 14px;
  font-weight: 600;
  cursor: pointer;
}

.load-more-btn:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

/* Modal Styles */
.modal-backdrop {
  position: fixed;
  top: 0;
  left: 0;
  right: 0;
  bottom: 0;
  background: rgba(0,0,0,0.5);
  display: flex;
  align-items: flex-end;
  z-index: 1000;
  animation: fadeIn 0.3s;
}

@keyframes fadeIn {
  from { opacity: 0; }
  to { opacity: 1; }
}

.modal-content {
  background: white;
  width: 100%;
  max-height: 90vh;
  border-radius: 20px 20px 0 0;
  overflow-y: auto;
  animation: slideUp 0.3s;
}

@keyframes slideUp {
  from { transform: translateY(100%); }
  to { transform: translateY(0); }
}

.modal-header {
  position: sticky;
  top: 0;
  background: white;
  padding: 20px;
  border-bottom: 1px solid #e0e0e0;
  display: flex;
  justify-content: space-between;
  align-items: center;
  z-index: 10;
}

.modal-header h2 {
  margin: 0;
  font-size: 18px;
  font-weight: 600;
  flex: 1;
  padding-right: 10px;
}

.close-btn {
  width: 32px;
  height: 32px;
  border-radius: 50%;
  border: none;
  background: #f5f5f5;
  font-size: 20px;
  cursor: pointer;
  flex-shrink: 0;
}

.modal-body {
  padding: 20px;
}

.detail-image {
  width: 100%;
  height: 200px;
  border-radius: 12px;
  overflow: hidden;
  margin-bottom: 15px;
  background: #f5f5f5;
}

.detail-image img {
  width: 100%;
  height: 100%;
  object-fit: contain;
}

.detail-badge {
  margin-bottom: 20px;
}

.detail-badge small {
  color: #64748b;
  display: block;
  margin-top: 5px;
}

.variants-section h3 {
  margin: 0 0 15px;
  font-size: 16px;
  font-weight: 600;
}

.variant-card {
  background: #f9f9f9;
  border-radius: 12px;
  margin-bottom: 12px;
  overflow: hidden;
}

.variant-header {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 12px;
  cursor: pointer;
}

.variant-image {
  width: 50px;
  height: 50px;
  border-radius: 8px;
  overflow: hidden;
  background: white;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.variant-image img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.image-placeholder {
  font-size: 24px;
}

.variant-info {
  flex: 1;
  min-width: 0;
}

.variant-info strong {
  display: block;
  font-size: 14px;
  margin-bottom: 4px;
  color: #333;
}

.variant-info small {
  font-size: 12px;
  color: #666;
}

.expand-btn {
  width: 30px;
  height: 30px;
  border-radius: 50%;
  border: none;
  background: white;
  cursor: pointer;
  flex-shrink: 0;
}

.variant-details {
  padding: 15px;
  background: white;
  border-top: 1px solid #e0e0e0;
}

.detail-row {
  display: flex;
  justify-content: space-between;
  padding: 8px 0;
  border-bottom: 1px solid #f0f0f0;
}

.detail-row:last-of-type {
  border-bottom: none;
  margin-bottom: 15px;
}

.detail-label {
  font-size: 13px;
  color: #666;
}

.detail-value {
  font-size: 14px;
  font-weight: 600;
  color: #333;
}

.detail-value.profit {
  color: #27ae60;
}

.edit-form {
  margin-top: 15px;
  padding-top: 15px;
  border-top: 2px solid #f0f0f0;
}

.form-group {
  margin-bottom: 12px;
}

.form-group label {
  display: block;
  font-size: 13px;
  font-weight: 600;
  margin-bottom: 6px;
  color: #333;
}

.form-input {
  width: 100%;
  padding: 10px 12px;
  border: 2px solid #e0e0e0;
  border-radius: 8px;
  font-size: 14px;
  outline: none;
  transition: border-color 0.3s;
}

.form-input:focus {
  border-color: #667eea;
}

.form-actions {
  display: flex;
  gap: 10px;
  margin-top: 15px;
}

.btn-primary, .btn-secondary {
  flex: 1;
  padding: 12px;
  border: none;
  border-radius: 8px;
  font-size: 14px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.3s;
}

.btn-primary {
  background: #667eea;
  color: white;
}

.btn-primary:active {
  background: #5568d3;
}

.btn-primary:disabled, .btn-secondary:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

.btn-secondary {
  background: #f5f5f5;
  color: #666;
}

.btn-secondary:active {
  background: #e0e0e0;
}

/* Toast */
.toast {
  position: fixed;
  bottom: 20px;
  left: 50%;
  transform: translateX(-50%);
  padding: 12px 24px;
  border-radius: 25px;
  font-size: 14px;
  font-weight: 600;
  box-shadow: 0 4px 12px rgba(0,0,0,0.15);
  z-index: 2000;
  animation: slideUpToast 0.3s;
}

@keyframes slideUpToast {
  from {
    opacity: 0;
    transform: translateX(-50%) translateY(20px);
  }
  to {
    opacity: 1;
    transform: translateX(-50%) translateY(0);
  }
}

.toast.success {
  background: #27ae60;
  color: white;
}

.mobile-access-guide {
  background: #f0f9ff;
  border-left: 4px solid #0284c7;
  color: #0f172a;
  margin: 16px 16px 0;
  padding: 16px;
  font-size: 14px;
}

.mobile-access-guide summary {
  color: #0c4a6e;
  cursor: pointer;
  font-weight: 700;
}

.mobile-access-guide[open] summary {
  margin-bottom: 12px;
}

.guide-header {
  margin-bottom: 12px;
}

.guide-eyebrow {
  color: #0369a1;
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0;
  margin: 0 0 4px;
  text-transform: uppercase;
}

.guide-header h2 {
  color: #0c4a6e;
  font-size: 16px;
  line-height: 1.3;
  margin: 0;
}

.guide-steps {
  line-height: 1.5;
  margin: 0;
  padding-left: 20px;
}

.guide-steps li + li {
  margin-top: 8px;
}

.guide-steps code {
  background: #dbeafe;
  border: 1px solid #bfdbfe;
  color: #0c4a6e;
  display: inline-block;
  font-family: monospace;
  font-size: 12px;
  margin-top: 4px;
  max-width: 100%;
  overflow-wrap: anywhere;
  padding: 2px 4px;
}

.guide-steps .guide-url {
  display: block;
}

.stock-master-panel {
  background: #ecfdf5;
  border: 1px solid #a7f3d0;
  border-radius: 12px;
  margin: 16px;
  padding: 16px;
}

.stock-master-heading h2,
.delivery-state-list h3,
.stock-history h3 {
  color: #065f46;
  font-size: 18px;
  margin: 0 0 6px;
}

.stock-master-eyebrow {
  color: #047857;
  font-size: 11px;
  font-weight: 700;
  margin: 0 0 4px;
  text-transform: uppercase;
}

.stock-master-heading > p:last-child,
.stock-master-status,
.stock-master-error,
.stock-master-notice {
  color: #475569;
  font-size: 13px;
  line-height: 1.45;
}

.stock-master-error {
  color: #b91c1c;
}

.stock-master-results,
.delivery-state-list,
.stock-history {
  display: grid;
  gap: 8px;
  margin-top: 12px;
}

.stock-master-result {
  background: white;
  border: 1px solid #bbf7d0;
  border-radius: 8px;
  cursor: pointer;
  display: grid;
  gap: 3px;
  padding: 10px;
  text-align: left;
}

.stock-master-result.selected {
  border: 2px solid #059669;
}

.stock-master-result span,
.selected-stock-master span {
  color: #64748b;
  font-size: 12px;
}

.stock-adjustment-form {
  background: white;
  border-radius: 10px;
  margin-top: 12px;
  padding: 12px;
}

.selected-stock-master {
  display: grid;
  gap: 3px;
  margin-bottom: 12px;
}

.stock-adjustment-grid {
  display: grid;
  gap: 12px;
  grid-template-columns: repeat(2, minmax(0, 1fr));
}

/* Responsive adjustments */
@media (min-width: 768px) {
  .mobile-product-page {
    max-width: 600px;
    margin: 0 auto;
  }
  
  .modal-content {
    max-width: 600px;
    margin: 0 auto;
  }
}
</style>
