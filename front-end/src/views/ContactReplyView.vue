<script setup lang="ts">
import { ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { contactTopics, trackContact } from '@/api/contact'
import NavbarHome from '@/components/home/NavbarHome.vue'
import FooterHome from '@/components/home/FooterHome.vue'

const route = useRoute()
const contact = ref<Awaited<ReturnType<typeof trackContact>> | null>(null)
const loading = ref(false)
const error = ref('')
const reload = ref(0)
const date = new Intl.DateTimeFormat('vi-VN', { dateStyle: 'short', timeStyle: 'short' })

watch([() => route.params.id, () => route.hash, reload], async ([id, hash], _, onCleanup) => {
    const controller = new AbortController()
    onCleanup(() => controller.abort())
    error.value = ''
    contact.value = null
    const key = hash.match(/^#k-([a-f0-9]{64})$/)?.[1]
    if (!key) {
        error.value = 'Liên kết theo dõi không hợp lệ. Vui lòng mở đúng liên kết bạn đã nhận.'
        loading.value = false
        return
    }
    loading.value = true
    try {
        const result = await trackContact(String(id), key, controller.signal)
        if (!controller.signal.aborted) contact.value = result
    } catch (err) {
        if (!controller.signal.aborted) {
            const status = (err as { response?: { status?: number } }).response?.status
            error.value = status === 404 ? 'Không tìm thấy liên hệ này. Vui lòng kiểm tra lại liên kết.'
                : 'Chưa tải được phản hồi. Vui lòng thử lại.'
        }
    } finally {
        if (!controller.signal.aborted) loading.value = false
    }
}, { immediate: true })
</script>

<template>
    <NavbarHome />
    <main class="contact-tracking">
        <RouterLink :to="{ name: 'contact' }" class="back-link">← Về trang Liên hệ</RouterLink>
        <section class="tracking-panel" aria-labelledby="tracking-title">
            <h1 id="tracking-title">Theo dõi liên hệ</h1>
            <p v-if="loading" role="status">Đang tải liên hệ…</p>
            <p v-else-if="error" role="alert">{{ error }}</p>
            <template v-else-if="contact">
                <p class="tracking-topic">{{ contactTopics[contact.topic] }} · {{ date.format(new Date(contact.created_at)) }}</p>
                <article v-if="contact.reply" class="tracking-reply">
                    <h2>Phản hồi từ K-SPICY</h2>
                    <p>{{ contact.reply }}</p>
                    <time v-if="contact.replied_at" :datetime="contact.replied_at">{{ date.format(new Date(contact.replied_at)) }}</time>
                </article>
                <div v-else class="tracking-reply">
                    <h2>Đang chờ nhà hàng phản hồi</h2>
                    <p>Nhà hàng đã nhận lời nhắn. Bạn có thể lưu liên kết này để quay lại xem phản hồi.</p>
                </div>
            </template>
            <button v-if="!loading && !contact?.reply" type="button" class="tracking-refresh" @click="reload++">Cập nhật</button>
        </section>
    </main>
    <FooterHome />
</template>

<style scoped>
.contact-tracking { max-width: 760px; min-height: 53vh; margin: 0 auto; padding: 38px 20px 60px; }
.back-link { display: inline-block; margin-bottom: 16px; color: var(--color-text); font-weight: 600; }
.tracking-panel { padding: clamp(20px, 4vw, 40px); border: 1px solid var(--color-border); border-top: 3px solid var(--color-brand-primary); border-radius: var(--radius-xl); background: var(--color-surface); box-shadow: var(--shadow-sm); }
h1 { margin: 0 0 12px; font-size: clamp(23px, 4vw, 32px); }
.tracking-topic, time { color: var(--color-text-muted); font-size: 14px; }
.tracking-reply { margin: 20px 0; padding: 18px; border-radius: var(--radius-md); background: var(--color-brand-soft); }
.tracking-reply h2 { margin: 0 0 8px; font-size: 18px; }
.tracking-reply p { margin: 0 0 8px; white-space: pre-wrap; overflow-wrap: anywhere; }
.tracking-refresh { min-height: 44px; padding: 8px 15px; border: 1px solid var(--color-border-strong); border-radius: var(--radius-md); background: var(--color-surface); color: var(--color-text); font: inherit; cursor: pointer; }
</style>
