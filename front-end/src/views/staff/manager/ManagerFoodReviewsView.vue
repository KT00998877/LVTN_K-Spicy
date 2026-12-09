<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { fetchManagerReviews, saveManagerReply, setReviewHidden, suggestManagerReply } from '@/api/review'
import type { Review } from '@/types/review'
import AsyncPhoto from '@/components/ui/AsyncPhoto.vue'
import { useAppDialog } from '@/composables/useAppDialog'

const appDialog = useAppDialog()

const items = ref<Review[]>([])
const page = ref(1)
const lastPage = ref(1)
const total = ref(0)
const selectedId = ref<number | null>(null)
const detailEl = ref<HTMLElement | null>(null)
const visibility = ref<'all' | 'visible' | 'hidden'>('all')
const rating = ref('all')
const replyFilter = ref<'all' | 'replied' | 'unreplied'>('all')
const searchInput = ref('')
const query = ref('')
const loading = ref(false)
const busyId = ref<number | null>(null)
const suggesting = ref(false)
const editing = ref(false)
const draft = ref('')
const suggestions = ref<string[]>([])
const error = ref('')
const notice = ref('')
let searchTimer: ReturnType<typeof setTimeout> | undefined
let requestId = 0

const selected = computed(() => items.value.find(item => item.id === selectedId.value) ?? null)
const pageAverage = computed(() => items.value.length
  ? (items.value.reduce((sum, item) => sum + item.rating, 0) / items.value.length).toFixed(1)
  : '—')
const pageUnreplied = computed(() => items.value.filter(item => !item.manager_reply).length)

async function load() {
  const current = ++requestId
  loading.value = true
  error.value = ''
  try {
    const result = await fetchManagerReviews(page.value, visibility.value === 'all' ? undefined : visibility.value === 'hidden', {
      ...(query.value ? { q: query.value } : {}),
      ...(rating.value !== 'all' ? { rating: Number(rating.value) } : {}),
      ...(replyFilter.value !== 'all' ? { reply: replyFilter.value } : {}),
    })
    if (current !== requestId) return
    if (page.value > result.meta.last_page) {
      page.value = result.meta.last_page
      await load()
      return
    }
    items.value = result.items
    lastPage.value = result.meta.last_page
    total.value = result.meta.total
    if (!items.value.some(item => item.id === selectedId.value)) selectedId.value = items.value[0]?.id ?? null
    editing.value = false
    suggestions.value = []
  } catch {
    if (current === requestId) error.value = 'Không tải được đánh giá. Vui lòng thử lại.'
  } finally {
    if (current === requestId) loading.value = false
  }
}

function resetAndLoad() { page.value = 1; void load() }
watch([visibility, rating, replyFilter], resetAndLoad)
watch(searchInput, value => {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(() => { query.value = value.trim(); resetAndLoad() }, 350)
})
onMounted(load)
onUnmounted(() => clearTimeout(searchTimer))

function select(item: Review) {
  selectedId.value = item.id
  editing.value = false
  suggestions.value = []
  error.value = ''
  notice.value = ''
  void nextTick(() => {
    if (window.matchMedia('(max-width: 900px)').matches) detailEl.value?.scrollIntoView({ behavior: 'smooth', block: 'start' })
  })
}

function startReply(item: Review) {
  editing.value = true
  draft.value = item.manager_reply ?? ''
  suggestions.value = []
  error.value = ''
}

async function suggest(item: Review) {
  suggesting.value = true
  error.value = ''
  try {
    suggestions.value = await suggestManagerReply(item.id)
    if (!suggestions.value.length) notice.value = 'Chưa có gợi ý phù hợp. Bạn có thể tự viết phản hồi.'
  } catch {
    error.value = 'Chưa tạo được gợi ý AI. Bạn vẫn có thể tự viết phản hồi.'
  } finally {
    suggesting.value = false
  }
}

async function save(item: Review) {
  const text = draft.value.trim()
  if (!text || text.length > 1000) { error.value = 'Phản hồi cần có từ 1 đến 1000 ký tự.'; return }
  busyId.value = item.id
  error.value = ''
  try {
    const updated = await saveManagerReply(item.id, text)
    items.value = items.value.map(row => row.id === item.id ? updated : row)
    editing.value = false
    suggestions.value = []
    notice.value = 'Đã lưu phản hồi cho khách hàng.'
    if (replyFilter.value === 'unreplied') await load()
  } catch { error.value = 'Không lưu được phản hồi. Vui lòng thử lại.' }
  finally { busyId.value = null }
}

async function toggle(item: Review) {
  if (!item.is_hidden && !await appDialog.confirm({
    title: 'Ẩn đánh giá này?',
    message: 'Dùng cho đánh giá có nội dung vi phạm. Nhận xét chê món hoặc chấm ít sao vẫn có thể được hiển thị.',
    confirmLabel: 'Ẩn đánh giá',
  })) return
  busyId.value = item.id
  error.value = ''
  try {
    await setReviewHidden(item.id, !item.is_hidden)
    notice.value = item.is_hidden ? 'Đã hiển thị lại đánh giá.' : 'Đã ẩn đánh giá.'
    await load()
  } catch { error.value = 'Không cập nhật được trạng thái đánh giá. Vui lòng thử lại.' }
  finally { busyId.value = null }
}

function changePage(next: number) { page.value = next; void load() }
function date(value: string | null) { return value ? new Date(value).toLocaleDateString('vi-VN') : '—' }
</script>

<template>
  <main class="reviews-manager">
    <header class="rm-header">
      <div><span class="rm-eyebrow">CHẤT LƯỢNG MÓN ĂN / PHẢN HỒI KHÁCH HÀNG</span><h1>Đánh giá món</h1><p>Lắng nghe trải nghiệm của khách, trả lời đúng lúc và quản lý nội dung hiển thị.</p></div>
      <button type="button" class="rm-refresh" :disabled="loading" @click="load">↻ <span>Làm mới</span></button>
    </header>

    <section class="rm-overview" aria-label="Tổng quan trang đánh giá hiện tại">
      <div><span>Đánh giá phù hợp bộ lọc</span><strong>{{ total }}</strong><small>trên tất cả các trang</small></div>
      <div><span>Điểm trung bình</span><strong>{{ pageAverage }}<small v-if="items.length"> / 5</small></strong><small>trong {{ items.length }} đánh giá ở trang này</small></div>
      <div><span>Chưa phản hồi</span><strong>{{ pageUnreplied }}</strong><small>trong {{ items.length }} đánh giá ở trang này</small></div>
    </section>

    <section class="rm-workspace" aria-label="Danh sách và nội dung đánh giá">
      <div class="rm-list-panel">
        <div class="rm-list-head"><div><span class="rm-eyebrow">HỘP THƯ ĐÁNH GIÁ</span><h2>Nhận xét của khách</h2></div><span class="rm-count">{{ total }} đánh giá</span></div>
        <div class="rm-filters">
          <label class="rm-search"><span class="sr-only">Tìm món, khách hàng hoặc nội dung đánh giá</span><span aria-hidden="true">⌕</span><input v-model="searchInput" type="search" placeholder="Tìm món, khách hàng, nhận xét…" /></label>
          <div class="rm-filter-row"><label>Hiển thị<select v-model="visibility"><option value="all">Tất cả</option><option value="visible">Đang hiện</option><option value="hidden">Đã ẩn</option></select></label><label>Số sao<select v-model="rating"><option value="all">Mọi mức</option><option v-for="star in [5, 4, 3, 2, 1]" :key="star" :value="String(star)">{{ star }} sao</option></select></label><label>Phản hồi<select v-model="replyFilter"><option value="all">Tất cả</option><option value="unreplied">Chưa trả lời</option><option value="replied">Đã trả lời</option></select></label></div>
        </div>

        <div v-if="loading" class="rm-state" role="status">Đang tải đánh giá…</div>
        <div v-else-if="error && !items.length" class="rm-state" role="alert">{{ error }} <button type="button" @click="load">Thử lại</button></div>
        <div v-else-if="!items.length" class="rm-state"><strong>Chưa có đánh giá phù hợp</strong><p>Thử đổi bộ lọc hoặc tìm bằng tên món, khách hàng, nội dung nhận xét.</p></div>
        <div v-else class="rm-list" aria-label="Danh sách đánh giá">
          <button v-for="item in items" :key="item.id" type="button" class="rm-list-item" :class="{ active: selectedId === item.id }" :aria-pressed="selectedId === item.id" @click="select(item)">
            <span class="rm-list-item__top"><strong>{{ item.menu_item?.name ?? `Món #${item.menu_item_id}` }}</strong><span class="rm-stars" :aria-label="`${item.rating} trên 5 sao`">★ {{ item.rating }}</span></span>
            <span class="rm-list-item__meta">{{ item.user?.name ?? 'Khách hàng' }} · {{ date(item.created_at) }}</span>
            <span class="rm-list-item__comment">{{ item.comment || 'Khách chỉ chấm sao cho món này.' }}</span>
            <span class="rm-list-item__bottom"><span :class="item.is_hidden ? 'rm-tag rm-tag--hidden' : 'rm-tag rm-tag--visible'">{{ item.is_hidden ? 'Đã ẩn' : 'Hiển thị' }}</span><span :class="item.manager_reply ? 'rm-tag rm-tag--replied' : 'rm-tag rm-tag--pending'">{{ item.manager_reply ? 'Đã phản hồi' : 'Chờ phản hồi' }}</span></span>
          </button>
        </div>
        <nav v-if="lastPage > 1" class="rm-pagination" aria-label="Phân trang đánh giá"><button type="button" :disabled="page <= 1 || loading" @click="changePage(page - 1)">← Trước</button><span>Trang {{ page }} / {{ lastPage }}</span><button type="button" :disabled="page >= lastPage || loading" @click="changePage(page + 1)">Sau →</button></nav>
      </div>

      <section ref="detailEl" class="rm-detail-panel" aria-label="Chi tiết đánh giá đã chọn">
        <div v-if="!selected" class="rm-detail-empty"><span aria-hidden="true">✦</span><h2>Chọn một đánh giá để bắt đầu</h2><p>Nhận xét, hình ảnh và công cụ phản hồi sẽ hiển thị tại đây.</p></div>
        <template v-else>
          <header class="rm-detail-head"><div><span class="rm-eyebrow">CHI TIẾT ĐÁNH GIÁ #{{ selected.id }}</span><h2>{{ selected.menu_item?.name ?? `Món #${selected.menu_item_id}` }}</h2></div><span :class="selected.is_hidden ? 'rm-tag rm-tag--hidden' : 'rm-tag rm-tag--visible'">{{ selected.is_hidden ? 'Đã ẩn' : 'Đang hiển thị' }}</span></header>
          <div class="rm-reviewer"><span class="rm-avatar" aria-hidden="true">{{ (selected.user?.name ?? 'K').charAt(0).toUpperCase() }}</span><div><strong>{{ selected.user?.name ?? 'Khách hàng' }}</strong><span>{{ date(selected.created_at) }}</span></div><span class="rm-reviewer__rating" :aria-label="`${selected.rating} trên 5 sao`">★ {{ selected.rating }}/5</span></div>
          <div class="rm-review-body"><p class="rm-detail-label">NỘI DUNG ĐÁNH GIÁ</p><p class="rm-comment">{{ selected.comment || 'Khách hàng đã chấm sao nhưng không viết nhận xét.' }}</p><div v-if="selected.photos.length" class="rm-photos"><a v-for="photo in selected.photos" :key="photo.id" :href="photo.url" target="_blank" rel="noopener noreferrer" :aria-label="`Mở ảnh đánh giá món ${selected.menu_item?.name ?? ''}`"><AsyncPhoto :src="photo.url" :alt="`Ảnh khách hàng đánh giá món ${selected.menu_item?.name ?? ''}`" lazy /></a></div></div>
          <div v-if="selected.manager_reply && !editing" class="rm-saved-reply"><span class="rm-detail-label">PHẢN HỒI TỪ K-SPICY</span><p>{{ selected.manager_reply }}</p><small>Đã phản hồi {{ date(selected.manager_replied_at ?? null) }}</small></div>
          <div v-if="editing" class="rm-editor"><div class="rm-editor__heading"><div><span class="rm-detail-label">SOẠN PHẢN HỒI</span><p>Phản hồi sẽ hiển thị với khách. Kiểm tra nội dung trước khi lưu.</p></div><span>{{ draft.length }}/1000</span></div><label :for="`reply-${selected.id}`" class="sr-only">Phản hồi khách hàng</label><textarea :id="`reply-${selected.id}`" v-model="draft" maxlength="1000" rows="5" placeholder="Viết lời cảm ơn hoặc giải đáp cụ thể cho khách…" :disabled="busyId === selected.id" /><button type="button" class="rm-ai" :disabled="suggesting || busyId === selected.id" @click="suggest(selected)">{{ suggesting ? 'Đang tạo gợi ý…' : '✦ Gợi ý phản hồi bằng AI' }}</button><div v-if="suggestions.length" class="rm-suggestions"><strong>Chọn bản nháp phù hợp</strong><button v-for="(text, index) in suggestions" :key="index" type="button" :class="{ selected: draft === text }" :aria-pressed="draft === text" @click="draft = text"><span>PHƯƠNG ÁN {{ index + 1 }}</span>{{ text }}</button></div><div class="rm-actions"><button type="button" @click="editing = false; suggestions = []">Hủy</button><button type="button" class="rm-primary" :disabled="busyId === selected.id" @click="save(selected)">{{ busyId === selected.id ? 'Đang lưu…' : 'Lưu phản hồi' }}</button></div></div>
          <p v-if="error && selected" class="rm-error" role="alert">{{ error }}</p><p v-if="notice" class="rm-notice" role="status">{{ notice }}</p>
          <div v-if="!editing" class="rm-detail-actions"><button type="button" class="rm-primary" @click="startReply(selected)">{{ selected.manager_reply ? 'Sửa phản hồi' : 'Phản hồi khách hàng' }}</button><button type="button" :disabled="busyId === selected.id || loading" @click="toggle(selected)">{{ busyId === selected.id ? 'Đang cập nhật…' : selected.is_hidden ? 'Hiển thị lại' : 'Ẩn đánh giá' }}</button></div>
        </template>
      </section>
    </section>
  </main>
</template>

<style scoped>
.rm-photos a { --photo-size: 88px; border-radius: 10px; overflow: hidden; }
.reviews-manager{--rm-accent:var(--color-brand-action);--rm-soft:var(--color-background-alt);color:var(--color-text);max-width:1560px;display:grid;gap:24px}
:global(:root[data-theme='dark']) .reviews-manager{--rm-accent:#ff8a82}
.rm-header{display:flex;align-items:end;justify-content:space-between;gap:20px}.rm-eyebrow,.rm-detail-label{color:var(--rm-accent);font-size:11px;font-weight:800;letter-spacing:.14em}.rm-header h1{font:800 clamp(28px,3vw,40px)/1.15 var(--font-display);margin:8px 0}.rm-header p{color:var(--color-text-muted);margin:0;line-height:1.6}
.reviews-manager button{font:inherit;cursor:pointer}.reviews-manager button:disabled{opacity:.55;cursor:wait}.reviews-manager :is(button,input,select,textarea):focus-visible{outline:3px solid var(--rm-accent);outline-offset:2px}.rm-refresh{min-height:44px;border:1px solid var(--color-border);border-radius:10px;background:var(--color-surface);color:var(--color-text);padding:8px 16px;font-weight:700!important;white-space:nowrap}
.rm-overview{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}.rm-overview>div{display:grid;gap:6px;padding:20px 24px;border:1px solid var(--color-border);border-radius:16px;background:var(--color-surface)}.rm-overview span{font-size:13px;color:var(--color-text-muted)}.rm-overview strong{font:800 32px/1.15 var(--font-display);font-variant-numeric:tabular-nums}.rm-overview strong small{font-size:15px;color:var(--color-text-muted)}.rm-overview>div>small{color:var(--color-text-muted);font-size:12px}
.rm-workspace{display:grid;grid-template-columns:minmax(330px,.92fr) minmax(0,1.45fr);gap:18px;align-items:start}.rm-list-panel,.rm-detail-panel{min-width:0;border:1px solid var(--color-border);border-radius:18px;background:var(--color-surface);overflow:hidden}.rm-list-head{padding:24px 24px 18px;display:flex;justify-content:space-between;align-items:end;gap:12px}.rm-list-head h2,.rm-detail-head h2{margin:6px 0 0;font:800 clamp(20px,2vw,27px)/1.25 var(--font-display)}.rm-count{color:var(--color-text-muted);font-size:12px;white-space:nowrap}
.rm-filters{padding:0 24px 20px}.rm-search{display:flex;align-items:center;gap:10px;min-height:44px;padding:0 12px;border:1px solid var(--color-border-strong);border-radius:10px;background:var(--rm-soft);color:var(--color-text-muted)}.rm-search>span:not(.sr-only){font-size:24px;line-height:1}.rm-search input{width:100%;border:0;outline:0;background:transparent;color:var(--color-text);font:inherit;font-size:14px}.rm-search input::placeholder{color:var(--color-text-muted)}.rm-filter-row{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;margin-top:12px}.rm-filter-row label{display:grid;gap:5px;color:var(--color-text-muted);font-size:12px;font-weight:650}.rm-filter-row select{min-width:0;width:100%;height:40px;padding:0 9px;border:1px solid var(--color-border);border-radius:9px;background:var(--color-surface);color:var(--color-text);font:inherit;font-size:13px}
.rm-list{max-height:740px;overflow:auto;border-top:1px solid var(--color-border)}.rm-list-item{display:grid;gap:7px;width:100%;padding:18px 24px;text-align:left;color:var(--color-text);background:var(--color-surface);border:0;border-bottom:1px solid var(--color-border);border-left:3px solid transparent}.rm-list-item:hover{background:var(--rm-soft)}.rm-list-item.active{background:var(--rm-soft);border-left-color:var(--rm-accent)}.rm-list-item__top,.rm-list-item__bottom{display:flex;align-items:center;justify-content:space-between;gap:10px}.rm-list-item__top strong{font-size:15px;line-height:1.4}.rm-stars{white-space:nowrap;color:var(--rm-accent);font-weight:800}.rm-list-item__meta,.rm-list-item__comment{font-size:13px;color:var(--color-text-muted)}.rm-list-item__comment{overflow:hidden;white-space:nowrap;text-overflow:ellipsis}.rm-list-item__bottom{justify-content:flex-start;margin-top:3px}
.rm-tag{display:inline-block;padding:5px 9px;border-radius:99px;font-size:11px;font-weight:750;white-space:nowrap}.rm-tag--visible{background:var(--status-success-bg);color:var(--status-success-text)}.rm-tag--hidden{background:var(--rm-soft);color:var(--color-text-muted)}.rm-tag--replied{background:var(--color-info-bg);color:var(--color-text)}.rm-tag--pending{background:var(--status-warning-bg);color:var(--status-warning-text)}.rm-pagination{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:14px 24px;color:var(--color-text-muted);font-size:13px}.rm-pagination button{border:0;background:transparent;color:var(--color-text);font-weight:700}
.rm-state{padding:48px 24px;text-align:center;color:var(--color-text-muted);border-top:1px solid var(--color-border)}.rm-state strong{color:var(--color-text)}.rm-state p{line-height:1.6}.rm-state button{margin-top:12px;padding:8px 14px;border:1px solid var(--color-border);border-radius:8px;background:var(--color-surface);color:var(--color-text)}
.rm-detail-panel{padding:clamp(22px,3vw,36px);scroll-margin-top:24px}.rm-detail-head{display:flex;justify-content:space-between;align-items:start;gap:20px;padding-bottom:24px;border-bottom:1px solid var(--color-border)}.rm-reviewer{display:flex;align-items:center;gap:12px;padding:25px 0}.rm-avatar{display:grid;place-items:center;width:42px;height:42px;border-radius:50%;background:var(--color-brand-soft);color:var(--color-brand-ink);font-weight:800}.rm-reviewer>div{display:grid;gap:3px}.rm-reviewer>div span{color:var(--color-text-muted);font-size:12px}.rm-reviewer__rating{margin-left:auto;color:var(--rm-accent);font-weight:800;font-variant-numeric:tabular-nums}.rm-review-body{padding:23px 0;border-block:1px solid var(--color-border)}.rm-review-body .rm-detail-label{margin:0 0 16px}.rm-comment{margin:0;color:var(--color-text);font-size:clamp(16px,1.5vw,19px);line-height:1.65;white-space:pre-wrap;overflow-wrap:anywhere}.rm-photos{display:flex;flex-wrap:wrap;gap:10px;margin-top:20px}.rm-photos img{display:block;width:88px;height:88px;object-fit:cover;border-radius:10px;border:1px solid var(--color-border)}
.rm-saved-reply,.rm-editor{margin-top:24px;padding:20px;border-radius:12px;background:var(--rm-soft);border:1px solid var(--color-border)}.rm-saved-reply p{margin:12px 0;white-space:pre-wrap;line-height:1.6;overflow-wrap:anywhere}.rm-saved-reply small{color:var(--color-text-muted)}.rm-detail-actions,.rm-actions{display:flex;flex-wrap:wrap;gap:10px;margin-top:24px}.rm-detail-actions button,.rm-actions button,.rm-ai{min-height:44px;padding:10px 16px;border:1px solid var(--color-border-strong);border-radius:9px;background:var(--color-surface);color:var(--color-text);font-weight:700!important}.rm-detail-actions .rm-primary,.rm-actions .rm-primary{background:var(--color-brand-action);border-color:var(--color-brand-action);color:#fff}.rm-detail-empty{text-align:center;padding:90px 20px;color:var(--color-text-muted)}.rm-detail-empty>span{font-size:32px;color:var(--rm-accent)}.rm-detail-empty h2{color:var(--color-text);font-size:20px}.rm-detail-empty p{line-height:1.6}
.rm-editor__heading{display:flex;justify-content:space-between;gap:12px}.rm-editor__heading p{margin:7px 0 14px;color:var(--color-text-muted);font-size:13px;line-height:1.5}.rm-editor__heading>span{color:var(--color-text-muted);font-size:12px}.rm-editor textarea{box-sizing:border-box;width:100%;resize:vertical;padding:14px;border:1px solid var(--color-border-strong);border-radius:9px;background:var(--color-surface);color:var(--color-text);font:inherit;line-height:1.6}.rm-ai{margin-top:12px;color:var(--rm-accent);border-color:var(--rm-accent)}.rm-suggestions{display:grid;gap:9px;margin-top:18px}.rm-suggestions>strong{font-size:13px}.rm-suggestions button{display:grid;gap:7px;width:100%;padding:13px;text-align:left;line-height:1.5;border:1px solid var(--color-border);border-radius:9px;background:var(--color-surface);color:var(--color-text)}.rm-suggestions button.selected{border-color:var(--rm-accent);box-shadow:0 0 0 1px var(--rm-accent)}.rm-suggestions button span{font-size:11px;color:var(--rm-accent);font-weight:800;letter-spacing:.1em}.rm-error,.rm-notice{padding:12px 15px;border-radius:9px;line-height:1.5}.rm-error{background:var(--status-error-bg);color:var(--status-error-text)}.rm-notice{background:var(--status-success-bg);color:var(--status-success-text)}.sr-only{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0}
@media(max-width:900px){.rm-workspace{grid-template-columns:1fr}.rm-list{max-height:480px}.rm-detail-panel{scroll-margin-top:20px}}
@media(max-width:580px){.rm-header{align-items:start}.rm-header p{font-size:13px}.rm-refresh{padding-inline:10px}.rm-refresh span{display:none}.rm-overview{grid-template-columns:1fr 1fr}.rm-overview>div:first-child{grid-column:1/-1}.rm-overview>div{padding:15px}.rm-list-head,.rm-filters,.rm-list-item,.rm-pagination{padding-inline:16px}.rm-filter-row{gap:6px}.rm-filter-row select{font-size:12px}.rm-detail-head{flex-wrap:wrap}.rm-detail-panel{padding:20px}}
</style>
