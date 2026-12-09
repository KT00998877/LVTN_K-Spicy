<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { contactTopics, getMyContact, listMyContacts, type CustomerContact } from '@/api/contact'
import { useCustomerNotificationsStore } from '@/stores/customerNotifications'

const props = defineProps<{ revision: number }>()
const route = useRoute()
const notifications = useCustomerNotificationsStore()
const targetId = computed(() => typeof route.query.tin === 'string' && /^[1-9]\d*$/.test(route.query.tin) ? route.query.tin : '')
const heading = ref<HTMLElement | null>(null)
const messages = ref<CustomerContact[]>([])
const page = ref(1)
const lastPage = ref(1)
const refresh = ref(0)
const loading = ref(true)
const error = ref('')
const date = new Intl.DateTimeFormat('vi-VN', { dateStyle: 'short', timeStyle: 'short' })

watch([targetId, () => props.revision], () => { page.value = 1 })
watch(() => notifications.latest, (item) => {
    if (item?.data.event === 'CONTACT_REPLIED') refresh.value++
})

watch([targetId, page, () => props.revision, refresh], async ([id, currentPage], previous, onCleanup) => {
    const controller = new AbortController()
    onCleanup(() => controller.abort())
    const focusTarget = id && id !== previous[0]
    loading.value = true
    error.value = ''
    try {
        const result = id
            ? { data: [await getMyContact(id, controller.signal)], last_page: 1 }
            : await listMyContacts(currentPage, controller.signal)
        if (controller.signal.aborted) return
        messages.value = result.data
        lastPage.value = result.last_page
    } catch (err) {
        if (controller.signal.aborted) return
        const status = (err as { response?: { status?: number } }).response?.status
        error.value = status === 404 ? 'Không tìm thấy lời nhắn trong tài khoản của bạn.' : 'Chưa tải được lời nhắn. Vui lòng thử lại.'
    } finally {
        if (!controller.signal.aborted) {
            loading.value = false
            if (focusTarget) {
                await nextTick()
                if (!controller.signal.aborted) heading.value?.focus()
            }
        }
    }
}, { immediate: true })
</script>

<template>
    <section class="contact-history" aria-labelledby="contact-history-heading">
        <header>
            <h2 id="contact-history-heading" ref="heading" tabindex="-1">{{ targetId ? 'Chi tiết lời nhắn' : 'Lời nhắn của bạn' }}</h2>
            <RouterLink v-if="targetId" :to="{ name: 'contact' }">Xem tất cả lời nhắn</RouterLink>
        </header>
        <p v-if="loading" role="status">Đang tải lời nhắn…</p>
        <p v-else-if="error" role="alert">{{ error }} <button type="button" @click="refresh++">Thử lại</button></p>
        <p v-else-if="!messages.length">Bạn chưa gửi lời nhắn nào.</p>
        <div v-else class="history-list">
            <details v-for="item in messages" :key="item.id" :open="targetId ? true : undefined">
                <summary>
                    <strong>{{ contactTopics[item.topic] }}</strong>
                    <span class="message-status">{{ item.replied_at ? 'Đã phản hồi' : 'Chờ phản hồi' }}</span>
                    <time :datetime="item.created_at">{{ date.format(new Date(item.created_at)) }}</time>
                </summary>
                <div class="history-content">
                    <h3>Lời nhắn của bạn</h3>
                    <p>{{ item.message }}</p>
                    <div v-if="item.reply" class="reply">
                        <h3>Phản hồi của nhà hàng</h3>
                        <p>{{ item.reply }}</p>
                        <time v-if="item.replied_at" :datetime="item.replied_at">{{ date.format(new Date(item.replied_at)) }}</time>
                    </div>
                </div>
            </details>
        </div>
        <nav v-if="!targetId && lastPage > 1" aria-label="Trang lịch sử liên hệ">
            <button type="button" :disabled="loading || page === 1" @click="page--">Trước</button>
            <span>Trang {{ page }} / {{ lastPage }}</span>
            <button type="button" :disabled="loading || page === lastPage" @click="page++">Sau</button>
        </nav>
    </section>
</template>

<style scoped>
.contact-history {
    grid-column: 1 / -1;
    min-width: 0;
    padding: clamp(20px, 4vw, 32px);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-xl);
    background: var(--color-surface);
    color: var(--color-text);
}
header { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: 8px 20px; margin-bottom: 16px; }
h2 { font-size: 20px; margin: 0; scroll-margin-top: calc(var(--navbar-height) + 16px); }
header a { color: var(--color-brand-ink); text-decoration: underline; }
.history-list { display: grid; gap: 10px; }
details { border: 1px solid var(--color-border); border-radius: var(--radius-md); }
summary { padding: 14px 16px; cursor: pointer; overflow-wrap: anywhere; }
summary > * { display: inline-block; margin: 2px 10px 2px 0; }
.message-status { padding: 2px 8px; border-radius: var(--radius-sm); background: var(--color-brand-soft); color: var(--color-brand-ink); font-size: 13px; font-weight: 600; }
time { font-size: 13px; }
.history-content { display: grid; gap: 8px; padding: 0 16px 16px; }
.history-content h3 { font-size: 15px; margin: 0; }
.history-content p { margin: 0; white-space: pre-wrap; overflow-wrap: anywhere; }
.reply { display: grid; gap: 6px; margin-top: 6px; padding: 12px; border-radius: var(--radius-md); background: var(--color-brand-soft); }
nav { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; margin-top: 12px; }
button { min-height: 44px; padding: 6px 12px; border: 1px solid var(--color-border); border-radius: var(--radius-md); background: var(--color-surface); color: inherit; cursor: pointer; }
button:disabled { opacity: 0.55; cursor: default; }
</style>
