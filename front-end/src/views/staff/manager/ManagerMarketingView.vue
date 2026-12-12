<template>
    <div class="marketing-page">
        <header class="page-head">
            <div>
                <h2>Quản lý bài viết</h2>
                <p>Soạn và đăng bài giới thiệu món ăn, combo và câu chuyện ẩm thực trong Tin mới.</p>
            </div>
            <div class="head-cta">
                <button
                    v-if="store.viewMode === 'active' && activeSection !== 'blog'"
                    class="btn primary"
                    :disabled="store.mutating"
                    @click="openCreate"
                >
                    + Viết bài mới
                </button>
                <button
                    v-if="activeSection === 'blog'"
                    class="btn primary"
                    :disabled="blogStore.mutating"
                    @click="openCreateBlog"
                >
                    + Tạo bài viết
                </button>
            </div>
        </header>

        <div class="view-toggle" role="tablist" aria-label="Phân khu">
            <button
                role="tab"
                :aria-selected="activeSection === 'blog'"
                :class="{ active: activeSection === 'blog' }"
                @click="switchSection('blog')"
            >
                Bài trong Tin mới
                <span v-if="activeSection === 'blog'" class="tab-pill">{{ blogStore.meta.total }}</span>
            </button>
            <button
                role="tab"
                :aria-selected="activeSection === 'asset'"
                :class="{ active: activeSection === 'asset' }"
                @click="switchSection('asset')"
            >
                Bài viết với AI
            </button>
        </div>

        <!-- =========================================================== -->
        <!-- AI CONTENT SECTION                                          -->
        <!-- =========================================================== -->
        <template v-if="activeSection === 'asset'">
            <div class="studio-steps" aria-label="Quy trình xuất bản">
                <span :class="{ active: tab === 'create' }"><b>1</b> Chọn chủ đề</span>
                <span :class="{ active: tab === 'review' }"><b>2</b> Đọc và chỉnh</span>
                <span><b>3</b> Xuất bản lên website</span>
            </div>
            <div class="view-toggle" role="tablist" aria-label="Chế độ xem">
                <button
                    role="tab"
                    :aria-selected="store.viewMode === 'active'"
                    :class="{ active: store.viewMode === 'active' }"
                    @click="switchView('active')"
                >
                    Đang hoạt động
                </button>
                <button
                    role="tab"
                    :aria-selected="store.viewMode === 'trash'"
                    :class="{ active: store.viewMode === 'trash' }"
                    @click="switchView('trash')"
                >
                    Thùng rác
                    <span v-if="store.viewMode === 'trash'" class="tab-pill">{{ store.meta.total }}</span>
                </button>
            </div>

            <nav class="tabs" role="tablist" aria-label="Khu vực làm việc">
                <button role="tab" :aria-selected="tab === 'list'" :class="{ active: tab === 'list' }" @click="switchTab('list')">
                    Bản thảo ({{ store.meta.total }})
                </button>
                <button
                    v-if="store.viewMode === 'active'"
                    role="tab"
                    :aria-selected="tab === 'create'"
                    :class="{ active: tab === 'create' }"
                    @click="switchTab('create')"
                >
                    Viết bài
                </button>
                <button
                    v-if="store.viewMode === 'active'"
                    role="tab"
                    :aria-selected="tab === 'review'"
                    :class="{ active: tab === 'review' }"
                    @click="switchTab('review')"
                >
                    Xem bài AI
                    <span v-if="reviewId" class="tab-pill">#{{ reviewId }}</span>
                </button>
            </nav>

        <!-- ============ TAB: LIST ============ -->
        <section v-if="tab === 'list'" class="list-section">
            <div class="filter-row">
                <select v-model="filter.status" @change="onFilterChange">
                    <option value="">Tất cả trạng thái</option>
                    <option v-for="s in statuses" :key="s" :value="s">{{ statusLabel(s) }}</option>
                </select>
                <input v-model="filter.q" type="text" placeholder="Tìm theo chủ đề…" aria-label="Tìm theo chủ đề" @keyup.enter="onFilterChange" />
                <button class="btn ghost" @click="onFilterChange">Lọc</button>
            </div>

            <div v-if="store.loading" class="state">Đang tải…</div>
            <div v-else-if="store.error" class="state error">{{ store.error }}</div>
            <div v-else-if="store.rows.length === 0" class="state empty">
                Chưa có bản thảo nào. <button type="button" class="link" @click="switchTab('create')">Viết bài đầu tiên →</button>
            </div>
            <div v-else class="asset-grid">
                <article v-for="row in store.rows" :key="row.id" class="asset-card" :data-status="row.status">
                    <header class="card-head">
                        <span class="channel-pill" :data-channel="row.channel">{{ channelLabel(row.channel) }}</span>
                        <span class="status-pill" :data-status="row.status">{{ statusLabel(row.status) }}</span>
                    </header>
                    <h3 class="card-title">{{ row.subject }}</h3>
                    <div class="card-meta">
                        <span>Giọng văn: <strong>{{ toneLabel(row.tone) }}</strong></span>
                        <span>{{ row.versions_count ?? (row.versions?.length ?? 0) }} bản viết</span>
                    </div>
                    <footer class="card-foot">
                        <button
                            v-if="store.viewMode === 'active'"
                            class="btn ghost sm"
                            @click="openReview(row)"
                        >
                            Xem và xuất bản
                        </button>
                        <button
                            v-if="store.viewMode === 'active'"
                            class="btn danger sm"
                            @click="onArchive(row)"
                        >
                            Lưu trữ
                        </button>
                        <template v-else>
                            <button
                                class="btn ghost sm"
                                :disabled="store.mutating"
                                @click="onRestore(row)"
                            >
                                Khôi phục
                            </button>
                            <button
                                class="btn danger sm"
                                :disabled="store.mutating"
                                @click="onForceDelete(row)"
                            >
                                Xoá vĩnh viễn
                            </button>
                        </template>
                    </footer>
                </article>
            </div>

            <nav v-if="store.meta.last_page > 1" class="pagination">
                <button :disabled="store.meta.current_page <= 1" @click="store.loadAssets(store.meta.current_page - 1)">‹ Trước</button>
                <span>Trang {{ store.meta.current_page }} / {{ store.meta.last_page }} ({{ store.meta.total }} asset)</span>
                <button :disabled="store.meta.current_page >= store.meta.last_page" @click="store.loadAssets(store.meta.current_page + 1)">Sau ›</button>
            </nav>
        </section>

        <!-- ============ TAB: CREATE ============ -->
        <section v-if="tab === 'create'" class="create-section">
            <form class="create-form" @submit.prevent="onCreate">
                <div class="form-intro">
                    <span class="eyebrow">BƯỚC 1 / 3</span>
                    <h3>Hôm nay bạn muốn kể chuyện gì?</h3>
                    <p>Chọn món hoặc combo muốn giới thiệu. Bạn cũng có thể viết bài từ một chủ đề riêng.</p>
                    <p>Bài viết do AI viết dài tối thiểu 500 từ, tối đa 900 từ để thành một bài đọc hoàn chỉnh.</p>
                </div>

                <div v-if="store.context?.topic_suggestions?.length" class="topic-suggestions">
                    <span class="topic-suggestions__label">Gợi ý chủ đề theo món</span>
                    <ul>
                        <li v-for="s in store.context.topic_suggestions" :key="s.subject">
                            <button type="button" class="topic-chip" @click="applySuggestion(s)">
                                <strong>{{ s.subject }}</strong>
                                <small>{{ s.reason }}</small>
                            </button>
                        </li>
                    </ul>
                </div>
                <div class="grid">
                    <label class="field span-2">
                        <span>Giọng văn</span>
                        <select v-model="form.tone">
                            <option v-for="t in (store.context?.tones ?? [])" :key="t" :value="t">{{ toneLabel(t) }}</option>
                        </select>
                    </label>
                    <div class="field span-2">
                        <label for="marketing-selection"><span>Nội dung quảng bá</span></label>
                        <div class="content-picker">
                            <select id="marketing-selection" v-model="selectionKey" :disabled="!store.context || selectedContent.length >= 20">
                                <option value="">Chọn món hoặc combo</option>
                                <optgroup v-for="group in contentGroups" :key="group.type" :label="group.label">
                                    <option v-for="item in group.items" :key="item.id" :value="group.type + ':' + item.id"
                                        :disabled="selectedContent.some(selected => selected.type === group.type && selected.id === item.id)">
                                        {{ item.name }}{{ item.price != null ? ' · ' + formatVnd(item.price) + ' đ' : '' }}
                                    </option>
                                    <option v-if="!group.items.length" disabled>Không có lựa chọn</option>
                                </optgroup>
                            </select>
                            <button type="button" class="btn" :disabled="!selectionKey || selectedContent.length >= 20" @click="addContent">Thêm</button>
                        </div>
                        <ul v-if="selectedContent.length" class="content-chips" aria-label="Nội dung đã chọn">
                            <li v-for="item in selectedContent" :key="item.type + ':' + item.id">
                                {{ item.groupLabel }} · {{ item.name }}
                                <button type="button" :aria-label="'Bỏ ' + item.groupLabel + ' ' + item.name"
                                    @click="selectedContent = selectedContent.filter(selected => selected !== item)">×</button>
                            </li>
                        </ul>
                        <small v-if="selectedContent.length >= 20" role="status">Đã chọn tối đa 20 mục.</small>
                        <small v-if="store.contextLoading" role="status">Đang tải danh sách món và combo…</small>
                        <button v-else-if="!store.context" type="button" class="btn" @click="loadContentOptions">Tải lại danh sách</button>
                    </div>
                    <label class="field span-2">
                        <span>Chủ đề bài viết</span>
                        <input ref="subjectInputRef" v-model="form.subject" type="text" maxlength="200"
                            placeholder="Ví dụ: Một bữa mì cay ấm lòng ngày mưa" :required="!selectedContent.length" />
                        <small v-if="selectedContent.length">Có thể để trống để lấy chủ đề từ các mục đã chọn.</small>
                    </label>
                </div>

                <p class="brand-info" v-if="store.context">
                    {{ store.context.store_info }}
                </p>

                <div class="form-actions">
                    <button type="submit" class="btn primary" :disabled="store.mutating">
                        {{ store.mutating ? 'Đang viết bài…' : 'Viết bản nháp với AI →' }}
                    </button>
                </div>
            </form>
        </section>

        <!-- ============ TAB: REVIEW ============ -->
        <section v-if="tab === 'review'" class="review-section">
            <div v-if="!reviewId" class="state empty">Chọn một bản thảo để xem và xuất bản.</div>
            <div v-else-if="store.currentLoading" class="state">Đang tải asset…</div>
            <article v-else-if="store.current" class="review-detail">
                <header class="review-head">
                    <div>
                        <span class="channel-pill" :data-channel="store.current.channel">{{ channelLabel(store.current.channel) }}</span>
                        <span class="status-pill" :data-status="store.current.status">{{ statusLabel(store.current.status) }}</span>
                    </div>
                    <button class="btn primary sm" :disabled="store.mutating" @click="onGenerate">
                        Viết lại bản khác
                    </button>
                </header>

                <h2 class="review-title">{{ store.current.subject }}</h2>
                <p class="review-meta">Mục đăng: <strong>Tin mới</strong> · Giọng văn: <strong>{{ toneLabel(store.current.tone) }}</strong> · {{ store.current.versions?.length ?? 0 }} bản viết</p>
                <p class="review-guidance">Đọc kỹ thông tin món, giá và ưu đãi. Bạn có thể sửa nội dung trước khi xuất bản.</p>
                <div class="cover-picker">
                    <label for="marketing-cover-item">Ảnh bìa từ thực đơn</label>
                    <select id="marketing-cover-item" v-model="coverMenuItemId">
                        <option :value="null">Không dùng ảnh bìa</option>
                        <option v-for="item in menuItemsWithImages" :key="item.id" :value="item.id">{{ item.name }}</option>
                    </select>
                    <img v-if="selectedCoverItem?.image_url" :src="imageUrl(selectedCoverItem.image_url)" :alt="`Ảnh bìa món ${selectedCoverItem.name}`" />
                    <small v-else-if="store.contextLoading">Đang tải ảnh món từ thực đơn…</small>
                    <small v-else-if="menuItemsWithImages.length === 0">Chưa tải được danh sách ảnh món. Hãy tải lại trang để thử lại.</small>
                    <small v-else>Chọn món có ảnh để xem trước. Ảnh này sẽ xuất hiện trên trang khách hàng.</small>
                </div>

                <div class="version-stack">
                    <article
                        v-for="v in store.current.versions ?? []"
                        :key="v.id"
                        class="version-card"
                        :data-selected="v.is_selected ? 'true' : 'false'"
                    >
                        <header class="version-head">
                            <span class="version-num">Bản viết {{ v.version_number }}</span>
                            <span class="provider-pill" :data-provider="v.provider">{{ v.provider }}</span>
                            <button
                                v-if="!v.is_selected && store.current.status !== 'ARCHIVED'"
                                class="btn ghost sm"
                                :disabled="store.mutating"
                                @click="onSelectVersion(v.id)"
                            >
                                Chọn bản này
                            </button>
                            <button
                                v-if="store.current.status !== 'ARCHIVED'"
                                class="btn ghost sm"
                                :disabled="store.mutating || blogStore.mutating"
                                @click="openEditVersion(v)"
                            >
                                Sửa nội dung
                            </button>
                            <button
                                v-if="store.current.status !== 'ARCHIVED'"
                                class="btn ghost sm"
                                :disabled="blogStore.mutating"
                                @click="onPushVersionToBlog(v)"
                            >
                                Lưu thành nháp website
                            </button>
                            <button
                                v-if="store.current.status !== 'ARCHIVED'"
                                class="btn danger sm"
                                :disabled="store.mutating || v.is_selected || (store.current.versions?.length ?? 0) <= 1"
                                :title="v.is_selected ? 'Bản đang duyệt, không thể xoá' : (store.current.versions?.length ?? 0) <= 1 ? 'Bản viết cuối cùng, không thể xoá' : 'Xoá bản viết này để viết lại bản khác'"
                                @click="onDeleteVersion(v)"
                            >
                                Xoá bản này
                            </button>
                            <button
                                v-if="store.current.status !== 'ARCHIVED'"
                                class="btn primary sm"
                                :disabled="store.mutating || blogStore.mutating || publishingVersionId !== null"
                                @click="onPublishVersionToWebsite(v)"
                            >
                                {{ publishingVersionId === v.id ? 'Đang xuất bản…' : 'Xuất bản lên website' }}
                            </button>
                            <span v-if="v.is_selected" class="approved-pill">Đã duyệt</span>
                        </header>

                        <h4 v-if="v.headline" class="version-headline">{{ v.headline }}</h4>
                        <p v-if="v.caption" class="version-caption">{{ v.caption }}</p>
                        <pre v-if="v.body" class="version-body">{{ v.body }}</pre>
                        <div v-if="v.hashtags && v.hashtags.length" class="hashtags">
                            <span v-for="tag in v.hashtags" :key="tag" class="hashtag">{{ tag }}</span>
                        </div>
                    </article>
                </div>
            </article>
        </section>
        </template>

        <!-- =========================================================== -->
        <!-- BLOG SECTION                                                 -->
        <!-- =========================================================== -->
        <template v-if="activeSection === 'blog'">
            <section class="blog-list-section">
                <form class="filter-row" @submit.prevent="onBlogFilter">
                    <select v-model="blogFilters.status" @change="onBlogFilter">
                        <option value="">Tất cả trạng thái</option>
                        <option value="DRAFT">Bản nháp</option>
                        <option value="PUBLISHED">Đã xuất bản</option>
                        <option value="ARCHIVED">Lưu trữ</option>
                    </select>
                    <select v-model="blogFilters.category" @change="onBlogFilter">
                        <option value="">Tất cả danh mục</option>
                        <option value="NEWS">Tin tức</option>
                        <option value="NEW_DISH">Món mới</option>
                        <option value="EVENT">Sự kiện</option>
                        <option value="CULINARY">Cẩm nang ẩm thực</option>
                    </select>
                    <input v-model="blogFilters.search" type="text" placeholder="Tìm theo tiêu đề…" @keyup.enter="onBlogFilter" />
                    <button type="button" class="btn ghost" @click="onBlogFilter">Lọc</button>
                </form>

                <div v-if="blogStore.loading" class="state">Đang tải…</div>
                <div v-else-if="blogStore.error" class="state error">{{ blogStore.error }}</div>
                <div v-else-if="blogStore.rows.length === 0" class="state empty">
                    Chưa có bài viết nào. <button type="button" class="link" @click="openCreateBlog">Tạo bài viết đầu tiên →</button>
                </div>
                <div v-else class="asset-grid">
                    <article
                        v-for="b in blogStore.rows"
                        :key="b.id"
                        class="asset-card blog-card"
                        :data-status="b.status"
                    >
                        <div v-if="b.cover_image" class="blog-cover">
                            <img :src="imageUrl(b.cover_image)" :alt="b.title" loading="lazy" />
                        </div>
                        <div v-else class="blog-cover fallback" :aria-label="'Không có ảnh bìa cho ' + b.title">
                            <span>{{ blogInitials(b.title) }}</span>
                        </div>
                        <header class="card-head">
                            <span class="status-pill" :data-status="b.status">{{ blogStatusLabel(b.status) }}</span>
                        </header>
                        <h3 class="card-title">{{ b.title }}</h3>
                        <p v-if="b.excerpt" class="blog-excerpt">{{ b.excerpt }}</p>
                        <div class="card-meta">
                            <span v-if="b.author">{{ b.author.name }}</span>
                            <span v-if="b.published_at">{{ formatDate(b.published_at) }}</span>
                            <span v-else class="muted">Chưa xuất bản</span>
                            <span v-if="b.reading_time" class="muted">· {{ b.reading_time }} phút đọc</span>
                        </div>
                        <footer class="card-foot blog-actions">
                            <button class="btn ghost sm" @click="openEditBlog(b)">Sửa</button>
                            <button
                                v-if="b.status !== 'PUBLISHED'"
                                class="btn primary sm"
                                :disabled="blogStore.mutating"
                                @click="onPublishBlog(b)"
                            >
                                Xuất bản
                            </button>
                            <button
                                v-if="b.status === 'PUBLISHED'"
                                class="btn ghost sm"
                                :disabled="blogStore.mutating"
                                @click="onArchiveBlog(b)"
                            >
                                Lưu trữ
                            </button>
                            <button class="btn danger sm" :disabled="blogStore.mutating" @click="onDeleteBlog(b)">Xoá</button>
                        </footer>
                    </article>
                </div>

                <nav v-if="blogStore.meta.last_page > 1" class="pagination">
                    <button :disabled="blogStore.meta.current_page <= 1" @click="blogStore.loadBlogs(blogStore.meta.current_page - 1)">
                        ‹ Trước
                    </button>
                    <span>Trang {{ blogStore.meta.current_page }} / {{ blogStore.meta.last_page }} ({{ blogStore.meta.total }} bài)</span>
                    <button :disabled="blogStore.meta.current_page >= blogStore.meta.last_page" @click="blogStore.loadBlogs(blogStore.meta.current_page + 1)">
                        Sau ›
                    </button>
                </nav>
            </section>
        </template>

        <BlogFormModal
            ref="blogFormRef"
            :blog="editingBlog"
            @save="onSaveBlog"
            @cancel="editingBlog = null"
        />

        <VersionEditModal
            ref="editModalRef"
            :version="editingVersion"
            :content-type="store.current?.content_type"
            @save="onSaveVersion"
            @cancel="editingVersion = null"
        />
    </div>
</template>

<script setup lang="ts">
import { onMounted, reactive, ref, computed } from 'vue'
import { useAppDialog } from '@/composables/useAppDialog'
import { useToast } from '@/composables/useStaffUtils'
import { useMarketingStudioStore } from '@/stores/marketingStudio'
import { useBlogManagerStore } from '@/stores/blogManager'
import VersionEditModal from '@/components/manager/promotions/VersionEditModal.vue'
import BlogFormModal from '@/components/manager/promotions/BlogFormModal.vue'
import type { CreateAssetPayload, MarketingAsset, MarketingSelection, MarketingVersion } from '@/api/marketing'
import type { ManagerBlog, BlogPayload } from '@/api/managerBlog'
import { pushAssetVersionToBlog } from '@/api/marketing'
import { imageUrl } from '@/utils/image'

const store = useMarketingStudioStore()
const blogStore = useBlogManagerStore()
const appDialog = useAppDialog()
const toast = useToast()

const statuses = ['DRAFT', 'IN_REVIEW', 'APPROVED', 'SCHEDULED', 'PUBLISHED', 'ARCHIVED'] as const
type StatusValue = (typeof statuses)[number]

const tab = ref<'list' | 'create' | 'review'>('list')
const reviewId = ref<number | null>(null)

const activeSection = ref<'asset' | 'blog'>('blog')
const editingBlog = ref<ManagerBlog | null>(null)
const subjectInputRef = ref<HTMLInputElement | null>(null)
const selectionKey = ref('')
const selectedContent = ref<Array<MarketingSelection & { name: string; groupLabel: string }>>([])
const contentGroups = computed<Array<{
    type: MarketingSelection['type']; label: string; items: Array<{ id: number; name: string; price?: number }>
}>>(() => [
    { type: 'menu', label: 'Món ăn', items: store.context?.menu_items ?? [] },
    { type: 'combo', label: 'Combo', items: store.context?.combos?.map(item => ({ id: item.id, name: item.title, price: item.combo_price })) ?? [] },
])
const publishingVersionId = ref<number | null>(null)
const websiteDraftIds = new Map<number, number>()
const coverMenuItemId = ref<number | null>(null)
const menuItemsWithImages = computed(() => store.context?.menu_items.filter((item) => item.image_url) ?? [])
const selectedCoverItem = computed(() => menuItemsWithImages.value.find((item) => item.id === coverMenuItemId.value))
const blogFormRef = ref<InstanceType<typeof BlogFormModal> | null>(null)

const blogFilters = reactive({
    status: '' as '' | 'DRAFT' | 'PUBLISHED' | 'ARCHIVED',
    category: '' as '' | 'NEWS' | 'NEW_DISH' | 'EVENT' | 'CULINARY',
    search: '' as string,
})

const filter = reactive({
    status: '' as '' | StatusValue,
    channel: 'BLOG' as string,
    q: '' as string,
})

const form = reactive<{
    channel: 'FACEBOOK' | 'INSTAGRAM' | 'TIKTOK' | 'ZALO' | 'BLOG' | 'EMAIL'
    content_type: 'POST' | 'STORY' | 'REEL_SCRIPT' | 'BLOG_ARTICLE' | 'EMAIL_BLAST'
    tone: 'FUN' | 'WARM' | 'PREMIUM' | 'CASUAL' | 'PUNCHY'
    subject: string
}>({
    channel: 'BLOG',
    content_type: 'BLOG_ARTICLE',
    tone: 'WARM',
    subject: '',
})

onMounted(onBlogFilter)

async function loadContentOptions() {
    try {
        await store.loadContext(true)
    } catch {
        toast.error('Không tải được danh sách món và combo.')
    }
}

function switchSection(section: 'asset' | 'blog') {
    if (activeSection.value === section) return
    activeSection.value = section
    if (section === 'blog') {
        onBlogFilter()
    } else {
        if (!store.context) void loadContentOptions()
        store.setFilter({ channel: 'BLOG' })
        void store.loadAssets(1)
    }
}

function switchTab(t: 'list' | 'create' | 'review') {
    tab.value = t
    if (t === 'list') store.loadAssets(1)
}

function onBlogFilter() {
    blogStore.setFilter({
        status: blogFilters.status as any,
        news_section: 'NEWS',
        category: blogFilters.category as any,
        search: blogFilters.search,
    })
    void blogStore.loadBlogs(1)
}

function openCreateBlog() {
    editingBlog.value = null
    blogFormRef.value?.open()
}

async function openEditBlog(b: ManagerBlog) {
    try {
        editingBlog.value = await blogStore.loadBlog(b.id)
        blogFormRef.value?.open()
    } catch {
        toast.error('Không tải được chi tiết bài viết.')
    }
}

async function onSaveBlog(payload: BlogPayload & { id?: number }) {
    try {
        if (payload.id) {
            await blogStore.update(payload.id, payload)
        } else {
            await blogStore.create(payload)
        }
        editingBlog.value = null
    } catch (e: any) {
        toast.error(e?.response?.data?.message || 'Lưu bài viết thất bại.')
    }
}

async function onPublishBlog(b: ManagerBlog) {
    if (!await appDialog.confirm({ title: 'Xuất bản bài viết?', message: `“${b.title}” sẽ hiển thị công khai trên trang khách hàng.`, confirmLabel: 'Xuất bản', tone: 'warning' })) return
    try {
        await blogStore.publish(b.id)
    } catch (e: any) {
        toast.error(e?.response?.data?.message || 'Xuất bản thất bại.')
    }
}

async function onArchiveBlog(b: ManagerBlog) {
    if (!await appDialog.confirm({ title: 'Lưu trữ bài viết?', message: `“${b.title}” sẽ được chuyển vào mục đã lưu trữ.`, confirmLabel: 'Lưu trữ' })) return
    try {
        await blogStore.archive(b.id)
    } catch (e: any) {
        toast.error(e?.response?.data?.message || 'Lưu trữ thất bại.')
    }
}

async function onDeleteBlog(b: ManagerBlog) {
    if (!await appDialog.confirm({ title: 'Xóa vĩnh viễn bài viết?', message: `“${b.title}” sẽ bị xóa và không thể khôi phục.`, confirmLabel: 'Xóa bài viết', tone: 'danger' })) return
    try {
        await blogStore.remove(b.id)
    } catch (e: any) {
        toast.error(e?.response?.data?.message || 'Xóa thất bại.')
    }
}

async function onPushVersionToBlog(v: MarketingVersion) {
    if (!store.current) return
    if (!await appDialog.confirm({ title: 'Tạo bản nháp Blog?', message: `Version ${v.version_number} sẽ được tạo thành bài viết nháp trong mục Blog.`, confirmLabel: 'Tạo bản nháp' })) return
    try {
        const blog = await pushAssetVersionToBlog(store.current.id, { version_id: v.id, menu_item_id: coverMenuItemId.value, news_section: 'NEWS', category: 'NEW_DISH' })
        toast.success('Đã tạo bài viết nháp trong Blog nhà hàng.')
        // Switch sang blog section để user xem ngay.
        activeSection.value = 'blog'
        void blogStore.loadBlogs(1)
        void blog
    } catch (e: any) {
        toast.error(e?.response?.data?.message || 'Đẩy lên Blog thất bại.')
    }
}

async function onPublishVersionToWebsite(v: MarketingVersion) {
    if (!store.current || publishingVersionId.value !== null) return
    const assetId = store.current.id
    if (!await appDialog.confirm({
        title: 'Xuất bản bài viết?',
        message: `Bản viết ${v.version_number} sẽ xuất hiện trên trang khách hàng. Hãy chắc chắn bạn đã kiểm tra nội dung.`,
        confirmLabel: 'Xuất bản',
        tone: 'warning',
    })) return
    publishingVersionId.value = v.id
    try {
        if (!v.is_selected) await store.selectAssetVersion(assetId, v.id)
        let blogId = websiteDraftIds.get(v.id)
        if (!blogId) {
            const blog = await pushAssetVersionToBlog(assetId, { version_id: v.id, menu_item_id: coverMenuItemId.value, news_section: 'NEWS', category: 'NEW_DISH' })
            blogId = blog.id
            websiteDraftIds.set(v.id, blogId)
        }
        await blogStore.publish(blogId)
        websiteDraftIds.delete(v.id)
        toast.success('Bài viết đã xuất bản trên trang khách hàng.')
        activeSection.value = 'blog'
        await blogStore.loadBlogs(1)
    } catch (e: any) {
        toast.error(e?.response?.data?.message || 'Chưa thể xuất bản. Nếu đã tạo bản nháp, hãy mở mục Bài trong Tin mới để tiếp tục.')
    } finally {
        publishingVersionId.value = null
    }
}

function onFilterChange() {
    store.setFilter({ status: filter.status as any, channel: filter.channel, q: filter.q })
    store.loadAssets(1)
}

function addContent() {
    const [type, id] = selectionKey.value.split(':')
    const group = contentGroups.value.find(group => group.type === type)
    const item = group?.items.find(item => item.id === Number(id))
    if (!group || !item || selectedContent.value.length >= 20 ||
        selectedContent.value.some(selected => selected.type === group.type && selected.id === item.id)) return
    selectedContent.value.push({ type: group.type, id: item.id, name: item.name, groupLabel: group.label })
    selectionKey.value = ''
}

async function onCreate() {
    if (store.mutating) return
    if (!form.subject.trim() && !selectedContent.value.length) {
        toast.warning('Nhập chủ đề hoặc chọn nội dung muốn quảng bá.')
        return
    }
    const payload: CreateAssetPayload = {
        channel: form.channel,
        content_type: form.content_type,
        tone: form.tone,
        subject: form.subject.trim(),
        selections: selectedContent.value.map(({ type, id }) => ({ type, id })),
        news_section: 'NEWS',
    }
    try {
        const created = await store.create(payload)
        tab.value = 'review'
        reviewId.value = created.id
        coverMenuItemId.value = Number(created.context_payload?.menu_item_id) || null
    } catch (e: any) {
        const validation = e?.response?.data?.errors
        const fieldError = validation && Object.values(validation).flat().find((message) => typeof message === 'string')
        toast.error(
            (typeof fieldError === 'string' && fieldError)
            || e?.response?.data?.message
            || (e?.code === 'ECONNABORTED' ? 'AI xử lý quá lâu. Hãy kiểm tra danh sách bản thảo trước khi thử lại.' : '')
            || 'Không kết nối được máy chủ. Vui lòng kiểm tra backend rồi thử lại.',
        )
        if (validation?.selections) await loadContentOptions()
    }
}

function openCreate() {
    tab.value = 'create'
}

async function openReview(row: MarketingAsset) {
    tab.value = 'review'
    reviewId.value = row.id
    await store.loadAsset(row.id)
    coverMenuItemId.value = Number(store.current?.context_payload?.menu_item_id) || null
}

async function onGenerate() {
    if (!store.current || store.mutating) return
    try {
        await store.generateVersion(store.current.id)
    } catch (e: any) {
        const errors = e?.response?.data?.errors
        toast.error(errors?.body?.[0] || errors?.selections?.[0] || e?.response?.data?.message || 'Không tạo được phiên bản mới. Vui lòng thử lại.')
    }
}

async function onSelectVersion(vid: number) {
    if (!store.current) return
    await store.selectAssetVersion(store.current.id, vid)
}

async function onDeleteVersion(v: MarketingVersion) {
    if (!store.current) return
    if (!await appDialog.confirm({ title: 'Xoá bản viết này?', message: `Bản viết ${v.version_number} sẽ bị xoá. Bạn có thể “Viết lại bản khác” sau đó.`, confirmLabel: 'Xoá bản viết', tone: 'danger' })) return
    try {
        await store.deleteAssetVersion(store.current.id, v.id)
        toast.success('Đã xoá bản viết. Bạn có thể viết lại bản khác.')
    } catch (e: any) {
        const validation = e?.response?.data?.errors
        toast.error(validation?.version?.[0] || validation?.asset?.[0] || e?.response?.data?.message || 'Không xoá được bản viết.')
    }
}

function applySuggestion(s: NonNullable<typeof store.context>['topic_suggestions'][number]) {
    form.subject = s.subject
    if (s.selection && !selectedContent.value.some(selected => selected.type === s.selection!.type && selected.id === s.selection!.id)) {
        const group = contentGroups.value.find(group => group.type === s.selection!.type)
        const item = group?.items.find(item => item.id === s.selection!.id)
        if (group && item) {
            selectedContent.value.push({ type: group.type, id: item.id, name: item.name, groupLabel: group.label })
        }
    }
    subjectInputRef.value?.focus()
}

async function onArchive(row: MarketingAsset) {
    if (!await appDialog.confirm({ title: 'Lưu trữ nội dung?', message: `“${row.subject}” sẽ được chuyển vào thùng rác và có thể khôi phục.`, confirmLabel: 'Lưu trữ' })) return
    await store.archive(row.id)
}

async function onRestore(row: MarketingAsset) {
    if (!await appDialog.confirm({ title: 'Khôi phục nội dung?', message: `“${row.subject}” sẽ được đưa về bản nháp.`, confirmLabel: 'Khôi phục' })) return
    try {
        await store.restoreAsset(row.id)
    } catch (e: any) {
        toast.error(e?.response?.data?.message || 'Không thể khôi phục nội dung.')
    }
}

async function onForceDelete(row: MarketingAsset) {
    const ok = await appDialog.confirm({
        title: 'Xóa vĩnh viễn nội dung?',
        message: `“${row.subject}” cùng toàn bộ phiên bản và tệp đính kèm sẽ bị xóa, không thể khôi phục.`,
        confirmLabel: 'Tiếp tục xác nhận',
        tone: 'danger',
    })
    if (!ok) return
    const typed = await appDialog.prompt({ title: 'Xác nhận xóa vĩnh viễn', message: 'Nhập yes để xóa vĩnh viễn nội dung này.', label: 'Nhập yes', placeholder: 'yes', confirmLabel: 'Xóa vĩnh viễn', tone: 'danger' })
    if (typed?.trim().toLowerCase() !== 'yes') {
        toast.info('Đã hủy thao tác xóa.')
        return
    }
    try {
        await store.forceDeleteAsset(row.id)
    } catch (e: any) {
        toast.error(e?.response?.data?.message || 'Không thể xóa nội dung.')
    }
}

/* ===== Edit version ===== */

const editModalRef = ref<InstanceType<typeof VersionEditModal> | null>(null)
const editingVersion = ref<MarketingVersion | null>(null)

function openEditVersion(v: MarketingVersion) {
    editingVersion.value = v
    editModalRef.value?.open()
}

async function onSaveVersion(payload: {
    headline: string
    caption: string
    body: string
    hashtags: string[]
}) {
    if (!store.current || !editingVersion.value) return
    try {
        await store.updateAssetVersion(store.current.id, editingVersion.value.id, payload)
        editingVersion.value = null
    } catch (e: any) {
        toast.error(e?.response?.data?.message || 'Không thể lưu phiên bản.')
    }
}

function switchView(mode: 'active' | 'trash') {
    store.setViewMode(mode)
    if (mode === 'active') store.setFilter({ channel: 'BLOG' })
    // Reset tab về list để tránh nhảy sang review/create khi chuyển thùng rác.
    tab.value = 'list'
    reviewId.value = null
    store.loadAssets(1)
}

/* ===== Labels ===== */

const labels = {
    channel: { FACEBOOK: 'Facebook', INSTAGRAM: 'Instagram', TIKTOK: 'TikTok', ZALO: 'Zalo', BLOG: 'Blog', EMAIL: 'Email' } as const,
    content_type: { POST: 'Bài viết', STORY: 'Story', REEL_SCRIPT: 'Kịch bản Reel', BLOG_ARTICLE: 'Bài blog', EMAIL_BLAST: 'Email blast' } as const,
    tone: { FUN: 'Vui vẻ', WARM: 'Ấm áp', PREMIUM: 'Sang trọng', CASUAL: 'Đời thường', PUNCHY: 'Gọn mạnh' } as const,
    status: {
        DRAFT: 'Bản nháp', IN_REVIEW: 'Đang duyệt', APPROVED: 'Đã duyệt',
        SCHEDULED: 'Đã lên lịch', PUBLISHED: 'Đã đăng', REJECTED: 'Bị từ chối', ARCHIVED: 'Đã lưu trữ',
    } as const,
}

function channelLabel(c: string) { return (labels.channel as any)[c] ?? c }
function contentTypeLabel(t: string) { return (labels.content_type as any)[t] ?? t }
function toneLabel(t: string) { return (labels.tone as any)[t] ?? t }
function statusLabel(s: string) { return (labels.status as any)[s] ?? s }

const blogLabels = {    status: { DRAFT: 'Bản nháp', PUBLISHED: 'Đã xuất bản', ARCHIVED: 'Lưu trữ' } as const,
}
function blogStatusLabel(s: string) { return (blogLabels.status as any)[s] ?? s }
function blogInitials(title: string): string {
    return title
        .split(/\s+/)
        .slice(0, 2)
        .map((w) => w[0]?.toUpperCase() ?? '')
        .join('')
}
function formatDate(iso: string | null | undefined): string {
    if (!iso) return ''
    try { return new Date(iso).toLocaleDateString('vi-VN') } catch { return '' }
}

function formatVnd(n: number) { return n.toLocaleString('vi-VN') }
</script>

<style scoped>
/* ============================================================
 * Restaurant-aligned UI — không phá design system hiện tại.
 * ============================================================ */

.marketing-page {
    padding: 24px;
    width: 100%;
    min-width: 0;
    box-sizing: border-box;
    overflow-wrap: anywhere;
    max-width: 1280px;
    margin: 0 auto;
    font-family: var(--font-family-base, system-ui);
    color: var(--color-charcoal-black, #1a1a1a);
}

.page-head {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 16px;
    flex-wrap: wrap;
    margin-bottom: 24px;
}
.page-head h2 {
    margin: 6px 0 4px;
    font-size: 26px;
    line-height: 1.2;
}
.page-head p { color: rgba(0, 0, 0, 0.55); margin: 0; font-size: 14px; }

.tabs {
    display: flex;
    gap: 4px;
    border-bottom: 1px solid rgba(0, 0, 0, 0.08);
    margin-bottom: 20px;
    flex-wrap: wrap;
}
.tabs button {
    padding: 10px 16px;
    background: transparent;
    border: 0;
    border-bottom: 2px solid transparent;
    font-size: 14px;
    font-weight: 500;
    color: rgba(0, 0, 0, 0.6);
    cursor: pointer;
    font-family: inherit;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    transition: color 0.12s, border-color 0.12s;
}
.tabs button:hover { color: rgba(0, 0, 0, 0.85); }
.tabs button.active {
    color: var(--color-chili-red, #d71920);
    border-bottom-color: var(--color-chili-red, #d71920);
    font-weight: 600;
}
.tab-pill {
    background: rgba(215, 25, 32, 0.1);
    color: var(--color-chili-red, #d71920);
    font-size: 11px;
    font-weight: 600;
    padding: 2px 6px;
    border-radius: 999px;
}

/* ===== Filter ===== */
.filter-row {
    display: flex;
    gap: 10px;
    margin-bottom: 16px;
    flex-wrap: wrap;
}
.filter-row select,
.filter-row input {
    padding: 8px 12px;
    border: 1px solid rgba(0, 0, 0, 0.12);
    border-radius: 8px;
    background: #fff;
    font-size: 13px;
    font-family: inherit;
}
.filter-row input { min-width: min(220px, 100%); }
.filter-row input, .filter-row select { max-width: 100%; }

/* ===== Asset grid ===== */
.asset-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(min(280px, 100%), 1fr));
    gap: 14px;
}
.asset-card {
    min-width: 0;
    background: #fff;
    border: 1px solid rgba(0, 0, 0, 0.08);
    border-radius: 12px;
    padding: 14px;
    transition: box-shadow 0.15s, transform 0.15s;
}
.asset-card:hover {
    box-shadow: 0 6px 16px rgba(0, 0, 0, 0.06);
    transform: translateY(-1px);
}
.card-head {
    display: flex;
    justify-content: space-between;
    gap: 6px;
    margin-bottom: 8px;
}
.card-title {
    margin: 0 0 6px;
    font-size: 15px;
    line-height: 1.35;
}
.card-meta {
    display: flex;
    justify-content: space-between;
    color: rgba(0, 0, 0, 0.55);
    font-size: 12px;
    margin-bottom: 12px;
}
.card-foot { display: flex; flex-wrap: wrap; gap: 8px; }

.channel-pill,
.status-pill {
    padding: 3px 8px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 600;
}
.channel-pill {
    background: rgba(26, 14, 6, 0.06);
    color: rgba(26, 14, 6, 0.7);
}
.status-pill[data-status="APPROVED"] { background: rgba(22, 163, 74, 0.12); color: #166534; }
.status-pill[data-status="PUBLISHED"] { background: rgba(22, 163, 74, 0.18); color: #15803d; }
.status-pill[data-status="DRAFT"]     { background: rgba(0, 0, 0, 0.06);        color: rgba(0, 0, 0, 0.55); }
.status-pill[data-status="ARCHIVED"]  { background: rgba(0, 0, 0, 0.06);        color: rgba(0, 0, 0, 0.55); }
.status-pill[data-status="IN_REVIEW"] { background: rgba(245, 158, 11, 0.14);  color: #92400e; }
.status-pill[data-status="REJECTED"]  { background: rgba(217, 25, 32, 0.10);   color: var(--color-chili-red, #d71920); }
.status-pill[data-status="SCHEDULED"] { background: rgba(59, 130, 246, 0.12);  color: #1d4ed8; }

.provider-pill[data-provider="HUMAN"]  { background: rgba(217, 25, 32, 0.10); color: var(--color-chili-red, #d71920); }
.provider-pill[data-provider="GEMINI"] { background: rgba(15, 118, 110, 0.10); color: #0f766e; }
.provider-pill[data-provider="OPENAI"] { background: rgba(124, 58, 237, 0.10); color: #6d28d9; }

/* ===== View toggle (Đang hoạt động / Thùng rác) ===== */
.view-toggle {
    display: inline-flex;
    flex-wrap: wrap;
    max-width: 100%;
    gap: 4px;
    padding: 4px;
    background: rgba(0, 0, 0, 0.04);
    border-radius: 999px;
    margin-bottom: 16px;
}
.view-toggle button {
    border: 0;
    background: transparent;
    padding: 8px 14px;
    border-radius: 999px;
    font-size: 13px;
    font-weight: 600;
    color: rgba(0, 0, 0, 0.6);
    cursor: pointer;
    font-family: inherit;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    transition: background 0.12s, color 0.12s;
}
.view-toggle button:hover { color: rgba(0, 0, 0, 0.85); }
.view-toggle button.active {
    background: #fff;
    color: var(--color-chili-red, #d71920);
    box-shadow: 0 1px 3px rgba(0, 0, 0, 0.08);
}

/* ===== Blog list ===== */
.blog-list-section { display: flex; flex-direction: column; }
.blog-card {
    flex-direction: column;
    align-items: stretch;
    padding: 0;
    overflow: hidden;
}
.blog-cover {
    width: 100%;
    aspect-ratio: 16 / 9;
    background: rgba(26, 14, 6, 0.05);
    overflow: hidden;
    position: relative;
}
.blog-cover img {
    width: 100%;
    height: 100%;
    object-fit: cover;
    display: block;
    transition: transform 0.3s ease;
}
.blog-card:hover .blog-cover img {
    transform: scale(1.04);
}
.blog-cover.fallback {
    background: linear-gradient(135deg, var(--color-chili-red, #d71920), #ff574c);
    color: #fff;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 36px;
    font-weight: 800;
    letter-spacing: -1px;
}
.blog-card .card-head {
    margin-bottom: 8px;
    padding: 12px 14px 0;
}
.blog-card .card-title,
.blog-card .blog-excerpt,
.blog-card .card-meta,
.blog-card .card-foot {
    padding-left: 14px;
    padding-right: 14px;
}
.blog-card .card-foot {
    padding-bottom: 14px;
    padding-top: 4px;
}
.blog-excerpt {
    color: rgba(0, 0, 0, 0.6);
    font-size: 13px;
    line-height: 1.5;
    margin: 4px 0 10px;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
}
.blog-actions {
    flex-wrap: wrap;
}
.blog-actions .btn { flex: 1 1 auto; min-width: 80px; }
.muted { color: rgba(0, 0, 0, 0.5); font-size: 12px; }

/* ===== Create form ===== */
.create-form {
    background: #fff;
    border: 1px solid rgba(0, 0, 0, 0.08);
    border-radius: 12px;
    padding: clamp(20px, 3vw, 32px);
    max-width: 760px;
}
.studio-steps {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    margin: 4px 0 20px;
    color: var(--color-gray-600);
    font-size: 13px;
}
.studio-steps span { display: inline-flex; align-items: center; gap: 7px; }
.studio-steps b {
    display: inline-grid;
    place-items: center;
    width: 23px;
    height: 23px;
    border: 1px solid var(--color-gray-300);
    border-radius: 50%;
    font-size: 12px;
}
.studio-steps .active { color: var(--color-chili-red); font-weight: 700; }
.studio-steps .active b { color: #fff; background: var(--color-chili-red); border-color: var(--color-chili-red); }
.form-intro { margin-bottom: 24px; }
.form-intro h3 { font-size: clamp(20px, 2vw, 26px); margin: 6px 0 8px; }
.form-intro p { margin: 0; color: var(--color-gray-600); line-height: 1.6; }

.topic-suggestions { margin-top: 16px; }
.topic-suggestions__label {
    display: block;
    font-size: 12px;
    font-weight: 700;
    letter-spacing: .4px;
    text-transform: uppercase;
    color: rgba(0, 0, 0, .55);
    margin-bottom: 8px;
}
.topic-suggestions ul { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: 8px; }
.topic-chip {
    display: flex;
    flex-direction: column;
    gap: 2px;
    text-align: left;
    max-width: 100%;
    padding: 8px 12px;
    border: 1px solid rgba(215, 25, 32, .25);
    border-radius: 10px;
    background: #fff8f4;
    color: #652527;
    font: inherit;
    cursor: pointer;
    transition: background .12s, border-color .12s, transform .12s;
}
.topic-chip:hover { background: #fff1f2; border-color: #d71920; transform: translateY(-1px); }
.topic-chip:focus-visible { outline: 3px solid #d71920; outline-offset: 2px; }
.topic-chip strong { font-size: 13px; font-weight: 600; }
.topic-chip small { font-size: 11px; color: rgba(101, 37, 39, .7); }
.grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 14px;
}
.field { display: flex; flex-direction: column; min-width: 0; gap: 6px; font-size: 13px; }
.field.span-2 { grid-column: span 2; }
.field span { font-weight: 600; color: rgba(0, 0, 0, 0.7); }
.content-picker { display: flex; gap: 8px; }
.content-picker select { flex: 1; min-width: 0; }
.content-chips { display: flex; flex-wrap: wrap; gap: 6px; list-style: none; padding: 0; margin: 0; }
.content-chips li { display: flex; align-items: center; gap: 6px; padding: 3px 4px 3px 10px; border-radius: 6px; background: #f6e9e9; color: #652527; }
.content-chips button { min-width: 26px; min-height: 26px; padding: 0; border: 0; border-radius: 4px; background: transparent; color: inherit; font: inherit; font-size: 18px; cursor: pointer; }
.content-chips button:hover { background: #efd5d5; }
.content-chips button:focus-visible { outline: 2px solid currentColor; }
.field input,
.field select {
    min-width: 0;
    max-width: 100%;
    padding: 9px 12px;
    border: 1px solid rgba(0, 0, 0, 0.12);
    border-radius: 8px;
    font-size: 14px;
    font-family: inherit;
}
.field input:focus,
.field select:focus {
    border-color: var(--color-chili-red, #d71920);
    outline: 2px solid rgba(215, 25, 32, 0.15);
}
.brand-info {
    margin: 16px 0 0;
    padding: 12px 14px;
    background: rgba(215, 25, 32, 0.06);
    border-left: 3px solid var(--color-chili-red, #d71920);
    border-radius: 6px;
    color: rgba(0, 0, 0, 0.7);
    font-size: 13px;
}
.form-actions { margin-top: 16px; display: flex; justify-content: flex-end; }

/* ===== Review ===== */
.review-detail {
    background: #fff;
    border: 1px solid rgba(0, 0, 0, 0.08);
    border-radius: 12px;
    padding: 20px;
}
.review-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 8px;
    margin-bottom: 14px;
    flex-wrap: wrap;
}
.review-title { margin: 0 0 6px; font-size: 22px; line-height: 1.25; }
.review-meta { color: rgba(0, 0, 0, 0.55); font-size: 13px; margin: 0 0 18px; }
.review-guidance { margin: 0 0 20px; color: var(--color-gray-700); font-size: 14px; line-height: 1.6; }
.cover-picker {
    display: grid;
    gap: 10px;
    max-width: 420px;
    margin: 0 0 24px;
}
.cover-picker label { font-size: 14px; font-weight: 700; }
.cover-picker select { padding: 10px 12px; border: 1px solid var(--color-gray-300); border-radius: 8px; background: #fff; font: inherit; }
.cover-picker select:focus-visible { outline: 2px solid var(--color-chili-red); outline-offset: 2px; }
.cover-picker img { display: block; width: 100%; aspect-ratio: 16 / 9; object-fit: cover; border-radius: 8px; }
.cover-picker small { color: var(--color-gray-600); line-height: 1.5; }

.version-stack { display: flex; flex-direction: column; gap: 14px; }
.version-card {
    border: 1px solid rgba(0, 0, 0, 0.08);
    border-radius: 10px;
    padding: 16px;
    background: #fafafa;
    position: relative;
}
.version-card[data-selected="true"] {
    border-color: rgba(22, 163, 74, 0.4);
    background: rgba(22, 163, 74, 0.04);
}
.version-head {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-bottom: 10px;
    flex-wrap: wrap;
}
.version-num { font-weight: 700; font-size: 13px; }
.provider-pill {
    background: rgba(26, 14, 6, 0.06);
    color: rgba(26, 14, 6, 0.7);
    font-size: 11px;
    padding: 2px 8px;
    border-radius: 999px;
}
.approved-pill {
    background: rgba(22, 163, 74, 0.16);
    color: #166534;
    font-size: 11px;
    font-weight: 700;
    padding: 3px 10px;
    border-radius: 999px;
}
.version-headline { margin: 0 0 8px; font-size: 16px; }
.version-caption {
    margin: 0 0 10px;
    font-size: 14px;
    line-height: 1.55;
    white-space: pre-wrap;
}
.version-body {
    margin: 0 0 10px;
    padding: 20px;
    background: #fff;
    border: 1px solid rgba(0, 0, 0, 0.08);
    border-radius: 8px;
    font-family: inherit;
    font-size: 15px;
    white-space: pre-wrap;
    line-height: 1.75;
    color: rgba(0, 0, 0, 0.78);
}
.hashtags { display: flex; flex-wrap: wrap; gap: 6px; }
.hashtag {
    background: rgba(215, 25, 32, 0.08);
    color: var(--color-chili-red, #d71920);
    font-size: 12px;
    padding: 3px 8px;
    border-radius: 999px;
}

/* ===== Buttons (shared) ===== */
.btn {
    padding: 9px 14px;
    border-radius: 8px;
    font-size: 13px;
    font-weight: 600;
    border: 1px solid transparent;
    cursor: pointer;
    font-family: inherit;
    transition: background 0.12s, color 0.12s, border-color 0.12s;
}
.btn.primary {
    background: var(--color-chili-red, #d71920);
    color: #fff;
}
.btn.primary:hover:not(:disabled) { background: #b91518; }
.btn.ghost {
    background: transparent;
    border-color: rgba(0, 0, 0, 0.12);
    color: rgba(0, 0, 0, 0.7);
}
.btn.ghost:hover:not(:disabled) { background: rgba(0, 0, 0, 0.04); }
.btn.danger {
    background: transparent;
    border-color: rgba(215, 25, 32, 0.25);
    color: var(--color-chili-red, #d71920);
}
.btn.danger:hover:not(:disabled) { background: rgba(215, 25, 32, 0.08); }
.btn.sm { padding: 6px 10px; font-size: 12px; }
.btn:disabled { opacity: 0.5; cursor: not-allowed; }

.link {
    display: inline-flex;
    align-items: center;
    min-height: 40px;
    margin-left: 8px;
    padding: 8px 14px;
    background: #fff8f4;
    border: 1px solid rgba(215, 25, 32, 0.35);
    border-radius: 9px;
    color: #991b1b;
    font-weight: 700;
    cursor: pointer;
    font-family: inherit;
    box-shadow: 0 4px 12px rgba(94, 15, 24, 0.08);
    transition: background-color 160ms ease, border-color 160ms ease, transform 160ms ease;
}

.link:hover {
    background: #fff1f2;
    border-color: #d71920;
    transform: translateY(-1px);
}

.link:active {
    transform: translateY(0);
}

.link:focus-visible {
    outline: 3px solid #d71920;
    outline-offset: 2px;
}

.pagination {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: center;
    gap: 12px;
    margin-top: 20px;
    color: rgba(0, 0, 0, 0.6);
    font-size: 13px;
}

.state {
    text-align: center;
    padding: 48px 16px;
    color: rgba(0, 0, 0, 0.5);
    font-size: 14px;
}
.state.error { color: var(--color-chili-red, #d71920); }
.state.empty { color: rgba(0, 0, 0, 0.45); }

@media (max-width: 768px) {
    .marketing-page { padding: 0; }
    .grid { grid-template-columns: minmax(0, 1fr); }
    .field.span-2 { grid-column: auto; }
}
</style>
