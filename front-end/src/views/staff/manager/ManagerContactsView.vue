<script setup lang="ts">
import { nextTick, ref, watch } from 'vue'
import { contactTopics, getContact, listContacts, replyToContact, type ContactDetail, type ContactSummary } from '@/api/contact'

const status = ref<'' | 'pending' | 'replied'>('')
const page = ref(1)
const lastPage = ref(1)
const rows = ref<ContactSummary[]>([])
const listLoading = ref(false)
const listError = ref('')
const listRevision = ref(0)
const selectedId = ref<number | null>(null)
const detail = ref<ContactDetail | null>(null)
const detailLoading = ref(false)
const detailError = ref('')
const detailRevision = ref(0)
const detailHeading = ref<HTMLElement | null>(null)
const draft = ref('')
const sending = ref(false)
const replyError = ref('')
const notice = ref('')
const date = new Intl.DateTimeFormat('vi-VN', { dateStyle: 'short', timeStyle: 'short' })

watch([status, page, listRevision], async ([filter, currentPage], _, onCleanup) => {
    const controller = new AbortController()
    onCleanup(() => controller.abort())
    listLoading.value = true
    listError.value = ''
    try {
        const result = await listContacts(currentPage, filter, controller.signal)
        if (!controller.signal.aborted) {
            lastPage.value = result.last_page
            if (currentPage > result.last_page) page.value = result.last_page
            else rows.value = result.data
        }
    } catch {
        if (!controller.signal.aborted) listError.value = 'Chưa tải được danh sách liên hệ.'
    } finally {
        if (!controller.signal.aborted) listLoading.value = false
    }
}, { immediate: true })

watch([selectedId, detailRevision], async ([id], _, onCleanup) => {
    const controller = new AbortController()
    onCleanup(() => controller.abort())
    detail.value = null
    detailError.value = ''
    replyError.value = ''
    draft.value = ''
    notice.value = ''
    detailLoading.value = id !== null
    if (id === null) return
    try {
        const result = await getContact(id, controller.signal)
        if (!controller.signal.aborted) {
            detail.value = result
            detailLoading.value = false
            await nextTick()
            detailHeading.value?.focus()
        }
    } catch {
        if (!controller.signal.aborted) detailError.value = 'Chưa tải được nội dung liên hệ.'
    } finally {
        if (!controller.signal.aborted) detailLoading.value = false
    }
})

async function sendReply(): Promise<void> {
    const id = detail.value?.id
    if (!id || sending.value || !draft.value.trim()) return
    sending.value = true
    replyError.value = ''
    try {
        detail.value = await replyToContact(id, draft.value.trim())
        listRevision.value++
        notice.value = 'Đã lưu phản hồi.'
    } catch (err) {
        const data = (err as { response?: { data?: { message?: string; errors?: { reply?: string[] } } } }).response?.data
        replyError.value = data?.errors?.reply?.[0] ?? data?.message ?? 'Chưa gửi được phản hồi. Vui lòng thử lại.'
    } finally {
        sending.value = false
    }
}
</script>

<template>
    <div class="contacts">
        <section class="panel inbox" aria-labelledby="inbox-title">
            <header class="inbox-head">
                <h2 id="inbox-title">Hộp thư liên hệ</h2>
                <label>Trạng thái
                    <select v-model="status" :disabled="sending" @change="page = 1">
                        <option value="">Tất cả</option>
                        <option value="pending">Chờ phản hồi</option>
                        <option value="replied">Đã phản hồi</option>
                    </select>
                </label>
            </header>
            <p v-if="listLoading" class="state" role="status">Đang tải lời nhắn…</p>
            <p v-else-if="listError" class="state" role="alert">{{ listError }} <button type="button" @click="listRevision++">Thử lại</button></p>
            <p v-else-if="!rows.length" class="state">Chưa có lời nhắn phù hợp.</p>
            <ul v-else class="messages">
                <li v-for="row in rows" :key="row.id">
                    <button type="button" :aria-pressed="selectedId === row.id" :disabled="sending" @click="selectedId = row.id">
                        <strong>{{ row.name }}</strong>
                        <span>{{ contactTopics[row.topic] }}</span>
                        <time :datetime="row.created_at">{{ date.format(new Date(row.created_at)) }}</time>
                        <span class="status" :class="{ pending: !row.replied_at }">{{ row.replied_at ? 'Đã phản hồi' : 'Chờ phản hồi' }}</span>
                    </button>
                </li>
            </ul>
            <nav v-if="lastPage > 1" class="pages" aria-label="Trang hộp thư">
                <button type="button" :disabled="page === 1 || listLoading" @click="page--">Trước</button>
                <span>Trang {{ page }} / {{ lastPage }}</span>
                <button type="button" :disabled="page === lastPage || listLoading" @click="page++">Sau</button>
            </nav>
        </section>

        <section class="panel detail" aria-label="Nội dung liên hệ">
            <p v-if="detailLoading" role="status">Đang tải nội dung…</p>
            <p v-else-if="detailError" role="alert">{{ detailError }} <button type="button" @click="detailRevision++">Thử lại</button></p>
            <p v-else-if="!detail">Chọn một lời nhắn để đọc và phản hồi.</p>
            <template v-else>
                <h2 ref="detailHeading" tabindex="-1">{{ contactTopics[detail.topic] }}</h2>
                <dl class="sender">
                    <div><dt>Người gửi</dt><dd>{{ detail.name }}</dd></div>
                    <div><dt>Email</dt><dd>{{ detail.email }}</dd></div>
                    <div v-if="detail.phone"><dt>Điện thoại</dt><dd>{{ detail.phone }}</dd></div>
                    <div v-if="detail.address"><dt>Địa chỉ</dt><dd>{{ detail.address }}</dd></div>
                </dl>
                <h3>Lời nhắn</h3>
                <p class="message-text">{{ detail.message }}</p>
                <ul v-if="detail.images?.length" class="sent-images">
                    <li v-for="path in detail.images" :key="path">
                        <a :href="`/storage/${path}`" target="_blank" rel="noopener noreferrer"><img :src="`/storage/${path}`" alt="Ảnh khách gửi kèm" loading="lazy" /></a>
                    </li>
                </ul>
                <section v-if="detail.reply" class="reply">
                    <h3>Phản hồi của nhà hàng</h3>
                    <p class="message-text">{{ detail.reply }}</p>
                    <p v-if="detail.has_customer_account" class="muted">Đã gửi thông báo đến tài khoản khách.</p>
                    <p v-else-if="detail.reply_emailed_at" class="muted">Đã gửi email thông báo.</p>
                </section>
                <form v-else class="reply" @submit.prevent="sendReply">
                    <label for="contact-reply">Phản hồi cho khách</label>
                    <textarea id="contact-reply" v-model="draft" rows="5" maxlength="5000" required :disabled="sending" />
                    <p v-if="replyError" role="alert">{{ replyError }}
                        <button type="button" @click="detailRevision++">Tải lại liên hệ</button>
                    </p>
                    <button class="primary" type="submit" :disabled="sending || !draft.trim()">{{ sending ? 'Đang gửi…' : 'Gửi phản hồi' }}</button>
                </form>
                <p v-if="notice" role="status">{{ notice }}</p>
            </template>
        </section>
    </div>
</template>

<style scoped>
.contacts { display: grid; grid-template-columns: minmax(250px, 1fr) minmax(0, 1.6fr); align-items: start; gap: 20px; padding: var(--space-5); }
.panel { min-width: 0; border: 1px solid var(--color-border); border-radius: var(--radius-lg); background: var(--color-surface); color: var(--color-text); }
.inbox-head, .detail, .state, .pages { padding: 16px; }
.inbox-head { display: grid; gap: 10px; }
h2, h3, p { margin: 0; }
h2 { font-size: 18px; }
h3 { font-size: 15px; margin-bottom: 8px; }
label { display: grid; gap: 5px; font-weight: 600; }
input, select, textarea, button { font: inherit; }
input, select, textarea { width: 100%; border: 1px solid var(--color-border-strong); border-radius: var(--radius-md); padding: 8px 10px; background: var(--color-surface); color: var(--color-text); }
input, select, button { min-height: 44px; }
button { border: 1px solid var(--color-border); border-radius: var(--radius-md); padding: 7px 12px; background: var(--color-surface); color: var(--color-text); cursor: pointer; }
button:disabled { opacity: .6; cursor: default; }
.messages { list-style: none; margin: 0; padding: 0; }
.messages button { width: 100%; display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 5px 8px; border: 0; border-top: 1px solid var(--color-border); border-radius: 0; padding: 12px 16px; text-align: left; overflow-wrap: anywhere; }
.messages button :is(strong, time) { grid-column: 1; }
.messages button span:first-of-type { grid-row: 2; grid-column: 1; }
.messages button[aria-pressed='true'] { background: var(--color-brand-soft); box-shadow: inset 3px 0 var(--color-brand-primary); }
.messages time, .muted { color: var(--color-text-muted); font-size: 13px; }
.status { grid-column: 2; grid-row: 1; color: var(--color-text-muted); font-size: 12px; font-weight: 700; }
.status.pending { color: var(--color-brand-ink); }
.pages { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
.sender { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px 16px; }
.sender dt { color: var(--color-text-muted); font-size: 13px; }
.sender dd { margin: 0; overflow-wrap: anywhere; }
.message-text { white-space: pre-wrap; overflow-wrap: anywhere; padding: 12px; border-radius: var(--radius-md); background: var(--color-background); }
.sent-images { display: flex; flex-wrap: wrap; gap: 10px; margin: 12px 0; padding: 0; list-style: none; }
.sent-images img { width: 96px; height: 96px; object-fit: cover; border-radius: var(--radius-md); display: block; }
.reply { display: grid; gap: 10px; margin: 20px 0 10px; padding-top: 16px; border-top: 1px solid var(--color-border); }
.reply button { justify-self: start; }
.primary { border-color: transparent; background: var(--color-brand-action); color: var(--color-text-inverse); }
@media (max-width: 800px) { .contacts { grid-template-columns: minmax(0, 1fr); padding: var(--space-3); } }
</style>
