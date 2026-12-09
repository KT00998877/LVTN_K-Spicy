<script setup lang="ts">
import { nextTick, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import apiClient from '@/api/client'
import { useAuthStore } from '@/stores/auth'
import StarRating from '@/components/review/StarRating.vue'

const props = defineProps<{ comboId: number }>()
type Review = { id: number; rating: number; comment: string | null; created_at: string | null; user: { name: string } }
const auth = useAuthStore()
const route = useRoute()
const reviews = ref<Review[]>([])
const count = ref(0)
const average = ref(0)
const breakdown = ref<Record<number, number>>({})
const page = ref(1)
const lastPage = ref(1)
const eligible = ref(false)
const existingReview = ref<Review | null>(null)
const rating = ref(5)
const comment = ref('')
const editing = ref(false)
const reviewForm = ref<HTMLFormElement | null>(null)
const autoOpenHandled = ref(false)
const loading = ref(true)
const eligibilityLoaded = ref(false)
const eligibilityError = ref(false)
const saving = ref(false)
const error = ref('')

async function load(nextPage = 1) {
  loading.value = true
  error.value = ''
  try {
    const { data } = await apiClient.get(`/combos/${props.comboId}/reviews`, { params: { page: nextPage } })
    reviews.value = data.data.items
    count.value = data.data.summary.count
    average.value = data.data.summary.average
    breakdown.value = data.data.summary.breakdown ?? {}
    page.value = data.data.meta.current_page
    lastPage.value = data.data.meta.last_page
  } catch {
    error.value = 'Không tải được đánh giá combo. Vui lòng thử lại.'
  } finally {
    loading.value = false
  }

  eligible.value = false
  eligibilityLoaded.value = !auth.isAuthenticated
  eligibilityError.value = false
  if (!auth.isAuthenticated) return
  try {
    const { data } = await apiClient.get(`/combos/${props.comboId}/reviews/eligibility`)
    eligible.value = data.data.can_review === true
    existingReview.value = data.data.existing_review
    rating.value = existingReview.value?.rating ?? 5
    comment.value = existingReview.value?.comment ?? ''
    eligibilityLoaded.value = true
    if (route.query.review === '1' && !autoOpenHandled.value && eligible.value) {
      autoOpenHandled.value = true
      await toggleEditor()
    }
  } catch {
    eligibilityLoaded.value = false
    eligibilityError.value = true
  }
}

async function save() {
  if (!eligible.value || saving.value) return
  saving.value = true
  error.value = ''
  try {
    await apiClient.post(`/combos/${props.comboId}/reviews`, { rating: rating.value, comment: comment.value })
    editing.value = false
    await load(1)
  } catch {
    error.value = 'Không lưu được đánh giá. Vui lòng thử lại.'
  } finally {
    saving.value = false
  }
}

async function toggleEditor() {
  editing.value = !editing.value
  if (editing.value) {
    await nextTick()
    reviewForm.value?.scrollIntoView({ behavior: 'smooth', block: 'center' })
    reviewForm.value?.querySelector('select')?.focus()
  }
}

watch([() => props.comboId, () => auth.isAuthenticated, () => auth.user?.id], () => {
  editing.value = false
  existingReview.value = null
  autoOpenHandled.value = false
  load(1)
}, { immediate: true })
</script>

<template>
  <section class="combo-reviews" aria-labelledby="combo-reviews-title">
    <header class="reviews-head">
      <div>
        <h2 id="combo-reviews-title">Đánh giá từ khách hàng</h2>
        <p>Trải nghiệm thực tế từ những khách hàng đã mua combo này</p>
      </div>
      <div class="review-action">
        <RouterLink v-if="!auth.isAuthenticated" :to="{ name: 'login', query: { redirect: route.fullPath } }" class="review-link">Đăng nhập để đánh giá</RouterLink>
        <button v-else-if="eligible" type="button" class="review-write" @click="toggleEditor">
          {{ existingReview ? 'Sửa đánh giá' : 'Viết đánh giá' }}
        </button>
        <p v-else-if="eligibilityLoaded" class="review-hint">Bạn cần hoàn thành đơn có combo này để đánh giá.</p>
        <p v-else-if="eligibilityError" class="review-hint" role="alert">Không kiểm tra được quyền đánh giá. Vui lòng tải lại trang.</p>
        <p v-else class="review-hint" role="status">Đang kiểm tra quyền đánh giá…</p>
      </div>
    </header>

    <div class="review-summary" aria-label="Tổng quan đánh giá combo">
      <div class="summary-avg">
        <strong class="avg-number">{{ count ? average.toFixed(1) : '—' }}</strong>
        <StarRating :value="average" readonly size="md" />
        <span class="avg-count">{{ count }} đánh giá</span>
      </div>
      <div class="summary-breakdown">
        <div v-for="star in [5, 4, 3, 2, 1]" :key="star" class="breakdown-row">
          <span>{{ star }} sao</span>
          <div class="breakdown-track" role="meter" :aria-label="`${star} sao`" :aria-valuenow="breakdown[star] ?? 0" :aria-valuemin="0" :aria-valuemax="Math.max(count, 1)">
            <div class="breakdown-fill" :style="{ width: `${count ? ((breakdown[star] ?? 0) / count) * 100 : 0}%` }" />
          </div>
          <span class="breakdown-count">{{ breakdown[star] ?? 0 }}</span>
        </div>
      </div>
    </div>

    <form v-if="editing && eligible" ref="reviewForm" class="review-form" @submit.prevent="save">
      <h3>{{ existingReview ? 'Sửa đánh giá combo' : 'Viết đánh giá combo' }}</h3>
      <label>Số sao
        <select v-model.number="rating">
          <option v-for="star in 5" :key="star" :value="star">{{ star }} sao</option>
        </select>
      </label>
      <label>Nhận xét
        <textarea v-model="comment" maxlength="1000" rows="3" placeholder="Chia sẻ trải nghiệm của bạn về combo" />
      </label>
      <div class="form-actions">
        <button type="button" class="review-cancel" @click="editing = false">Hủy</button>
        <button type="submit" class="review-save" :disabled="saving">{{ saving ? 'Đang lưu…' : 'Lưu đánh giá' }}</button>
      </div>
    </form>

    <div v-if="error" class="review-error" role="alert">
      <p>{{ error }}</p>
      <button type="button" @click="load(page)">Thử lại</button>
    </div>
    <div v-else-if="loading" class="review-empty" role="status">Đang tải đánh giá…</div>
    <div v-else-if="reviews.length === 0" class="review-empty">
      <svg width="56" height="56" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
        <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z" />
      </svg>
      <p>Chưa có đánh giá nào cho combo này.</p>
    </div>
    <ul v-else class="review-list">
      <li v-for="review in reviews" :key="review.id" class="review-item">
        <div class="review-meta">
          <span class="review-avatar" aria-hidden="true">{{ review.user.name.charAt(0).toUpperCase() }}</span>
          <div>
            <strong>{{ review.user.name }}</strong>
            <div class="review-details">
              <span class="review-stars" :aria-label="`${review.rating} trên 5 sao`">{{ '★'.repeat(review.rating) }}{{ '☆'.repeat(5 - review.rating) }}</span>
              <time v-if="review.created_at" :datetime="review.created_at">{{ new Date(review.created_at).toLocaleDateString('vi-VN') }}</time>
            </div>
          </div>
        </div>
        <p v-if="review.comment">{{ review.comment }}</p>
      </li>
    </ul>
    <nav v-if="lastPage > 1" class="review-pages" aria-label="Trang đánh giá combo">
      <button type="button" :disabled="page <= 1 || loading" @click="load(page - 1)">Trang trước</button>
      <span>{{ page }} / {{ lastPage }}</span>
      <button type="button" :disabled="page >= lastPage || loading" @click="load(page + 1)">Trang sau</button>
    </nav>
  </section>
</template>

<style scoped>
.combo-reviews { border-top: 1px solid var(--color-border); padding-top: 3rem; color: var(--color-text); }
.reviews-head { display: flex; align-items: center; justify-content: space-between; gap: 1.5rem; flex-wrap: wrap; margin-bottom: 1.5rem; }
.reviews-head h2 { margin: 0; font-size: 1.45rem; line-height: 1.25; }
.reviews-head p { margin: .35rem 0 0; color: var(--color-text-muted, var(--color-gray-600)); }
.review-action { max-width: 390px; }
.review-hint { padding: .7rem 1rem; border-radius: .75rem; background: var(--color-surface); font-size: .9rem; }
.review-link, .review-write { display: inline-flex; align-items: center; min-height: 44px; padding: .65rem 1rem; border: 1px solid var(--color-border); border-radius: .7rem; background: var(--color-surface); color: var(--color-text); font: inherit; font-weight: 700; text-decoration: none; cursor: pointer; }
.review-link:hover, .review-write:hover { border-color: var(--color-chili-red); }
.review-summary { display: grid; grid-template-columns: 250px minmax(0, 1fr); gap: 2rem; padding: 1.75rem; border: 1px solid var(--color-border); border-radius: 1rem; background: var(--color-surface); }
.summary-avg { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: .6rem; border-right: 1px solid var(--color-border); }
.avg-number { font-size: 3rem; line-height: 1; }
.avg-count, .breakdown-count { color: var(--color-text-muted, var(--color-gray-600)); }
.summary-breakdown { display: grid; gap: .7rem; align-content: center; }
.breakdown-row { display: grid; grid-template-columns: 65px minmax(0, 1fr) 35px; align-items: center; gap: 1rem; font-size: .9rem; }
.breakdown-track { height: 9px; overflow: hidden; border-radius: 10px; background: var(--color-background); }
.breakdown-fill { height: 100%; border-radius: inherit; background: #e4b25d; }
.breakdown-count { text-align: right; }
.review-empty { display: grid; justify-items: center; gap: .6rem; padding: 4rem 1rem; text-align: center; color: var(--color-text-muted, var(--color-gray-600)); }
.review-empty svg { color: var(--color-border); }
.review-list { display: grid; gap: 1rem; margin: 2rem 0; padding: 0; list-style: none; }
.review-item { padding: 1rem; border: 1px solid var(--color-border); border-radius: .8rem; background: var(--color-surface); }
.review-item > p { margin: .8rem 0 0; white-space: pre-wrap; }
.review-meta, .review-details { display: flex; align-items: center; gap: .75rem; }
.review-avatar { display: grid; place-items: center; width: 42px; height: 42px; border-radius: 50%; background: var(--color-background); font-weight: 700; }
.review-details { font-size: .85rem; color: var(--color-text-muted, var(--color-gray-600)); }
.review-stars { color: #bf8118; }
.review-form { display: grid; gap: .8rem; margin: 1.5rem 0; padding: 1.5rem; border: 1px solid var(--color-border); border-radius: 1rem; background: var(--color-surface); }
.review-form h3 { margin: 0; }
.review-form label { display: grid; gap: .35rem; font-weight: 600; }
.review-form select, .review-form textarea { width: 100%; padding: .7rem; border: 1px solid var(--color-border); border-radius: .5rem; background: var(--color-background); color: var(--color-text); font: inherit; }
.form-actions, .review-pages { display: flex; justify-content: flex-end; align-items: center; gap: .75rem; }
.review-save, .review-cancel, .review-pages button, .review-error button { min-height: 44px; padding: .6rem 1rem; border: 1px solid var(--color-border); border-radius: .6rem; background: var(--color-surface); color: var(--color-text); font: inherit; cursor: pointer; }
.review-save { border-color: var(--color-chili-red); background: var(--color-chili-red); color: #fff; }
button:disabled { opacity: .5; cursor: not-allowed; }
.review-error { margin: 1.5rem 0; padding: 1rem; border-radius: .7rem; background: var(--color-error-bg, #fff1f1); color: var(--color-error, #b91c1c); }
.review-pages { justify-content: center; margin: 1.5rem 0; }
@media (max-width: 700px) { .review-summary { grid-template-columns: 1fr; gap: 1.25rem; padding: 1.25rem; } .summary-avg { border-right: 0; border-bottom: 1px solid var(--color-border); padding-bottom: 1.25rem; } .breakdown-row { gap: .5rem; } }
</style>
