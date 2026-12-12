<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { fetchRestaurantInfo } from '@/api/home'
import { contactTopics, submitContactForm, type ContactTopic } from '@/api/contact'

const props = withDefaults(defineProps<{ manager?: boolean }>(), { manager: false })

const email = ref('')
const emailLoading = ref(true)
const emailError = ref('')

const form = ref<{ name: string; email: string; phone: string; topic: ContactTopic; message: string }>({
    name: '', email: '', phone: '', topic: 'FEEDBACK', message: '',
})
const images = ref<{ file: File; url: string }[]>([])
const fileInput = ref<HTMLInputElement | null>(null)
const dragOver = ref(false)
const sending = ref(false)
const fieldErrors = ref<Partial<Record<'name' | 'email' | 'message' | 'images', string>>>({})
const submitError = ref('')
const sentPath = ref('')

const MAX_IMAGES = 3
const MAX_IMAGE_MB = 5
const imageError = computed(() => fieldErrors.value.images ?? '')

async function loadEmail() {
    emailLoading.value = true
    emailError.value = ''
    try {
        const restaurant = await fetchRestaurantInfo()
        email.value = restaurant.email?.trim() ?? ''
    } catch { emailError.value = 'Chưa tải được địa chỉ email của nhà hàng.' }
    finally { emailLoading.value = false }
}

function addFiles(list: FileList | File[] | null) {
    if (!list) return
    fieldErrors.value.images = ''
    for (const file of Array.from(list)) {
        if (images.value.length >= MAX_IMAGES) {
            fieldErrors.value.images = `Chỉ gửi được tối đa ${MAX_IMAGES} ảnh.`
            break
        }
        if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) {
            fieldErrors.value.images = `${file.name} không phải ảnh JPG, PNG hoặc WEBP.`
            continue
        }
        if (file.size > MAX_IMAGE_MB * 1024 * 1024) {
            fieldErrors.value.images = `${file.name} vượt quá ${MAX_IMAGE_MB}MB.`
            continue
        }
        images.value.push({ file, url: URL.createObjectURL(file) })
    }
    if (fileInput.value) fileInput.value.value = ''
}

function removeImage(index: number) {
    const image = images.value[index]
    if (!image) return
    URL.revokeObjectURL(image.url)
    images.value.splice(index, 1)
    fieldErrors.value.images = ''
}

function onDrop(event: DragEvent) {
    dragOver.value = false
    addFiles(event.dataTransfer?.files ?? null)
}

function validate(): boolean {
    const errors: typeof fieldErrors.value = {}
    if (!form.value.name.trim()) errors.name = 'Vui lòng nhập họ tên.'
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(form.value.email.trim())) errors.email = 'Email chưa hợp lệ.'
    if (form.value.message.trim().length < 10) errors.message = 'Lời nhắn cần ít nhất 10 ký tự.'
    fieldErrors.value = errors
    return Object.keys(errors).length === 0
}

async function submit() {
    submitError.value = ''
    if (!validate() || sending.value) return
    sending.value = true
    try {
        const result = await submitContactForm({
            ...form.value,
            address: '',
            images: images.value.map((image) => image.file),
        })
        sentPath.value = result.tracking_path ?? ''
        images.value.forEach((image) => URL.revokeObjectURL(image.url))
        images.value = []
        form.value = { name: '', email: '', phone: '', topic: 'FEEDBACK', message: '' }
    } catch (err) {
        const data = (err as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } }).response?.data
        const firstField = data?.errors ? Object.entries(data.errors)[0] : undefined
        submitError.value = firstField?.[1]?.[0] ?? data?.message ?? 'Chưa gửi được lời nhắn. Vui lòng thử lại.'
    } finally {
        sending.value = false
    }
}

onMounted(loadEmail)
onBeforeUnmount(() => images.value.forEach((image) => URL.revokeObjectURL(image.url)))
</script>

<template>
    <section v-if="manager" class="email-contact" aria-labelledby="email-contact-title">
        <h1 id="email-contact-title">Hộp thư khách hàng</h1>
        <p class="intro">Đọc lời nhắn của khách và phản hồi từ hộp thư liên hệ.</p>
        <div class="email-address">
            <span>Email nhà hàng</span>
            <strong v-if="emailLoading">Đang tải…</strong>
            <span v-else-if="emailError" role="alert">{{ emailError }}</span>
            <a v-else :href="`mailto:${email}`">{{ email || 'Đang cập nhật' }}</a>
        </div>
        <RouterLink class="submit" :to="{ name: 'manager-contacts' }">Mở hộp thư liên hệ</RouterLink>
    </section>

    <div v-else class="feedback-layout">
        <section class="feedback-card" aria-labelledby="email-contact-title">
            <header class="card-heading">
                <span class="eyebrow">Phản hồi · Góp ý</span>
                <h1 id="email-contact-title">Gửi ý kiến đến Kspicy</h1>
                <p>Món ăn, dịch vụ hay ý tưởng hợp tác — nhà hàng đọc từng lời nhắn và phản hồi qua email.</p>
            </header>

            <div v-if="sentPath" class="success" role="status">
                <strong>Đã gửi lời nhắn đến nhà hàng.</strong>
                <p>Kspicy sẽ phản hồi qua email bạn đã điền.</p>
                <RouterLink v-if="sentPath" :to="sentPath" class="link">Theo dõi phản hồi của nhà hàng →</RouterLink>
            </div>

            <form v-else class="feedback-form" novalidate @submit.prevent="submit">
                <div class="row">
                    <label>
                        <span>Họ và tên <em aria-hidden="true">*</em></span>
                        <input v-model="form.name" autocomplete="name" maxlength="100" :aria-invalid="!!fieldErrors.name" :disabled="sending" />
                        <small v-if="fieldErrors.name" class="field-error" role="alert">{{ fieldErrors.name }}</small>
                    </label>
                    <label>
                        <span>Email <em aria-hidden="true">*</em></span>
                        <input v-model="form.email" type="email" autocomplete="email" maxlength="150" placeholder="ban@vidu.com" :aria-invalid="!!fieldErrors.email" :disabled="sending" />
                        <small v-if="fieldErrors.email" class="field-error" role="alert">{{ fieldErrors.email }}</small>
                    </label>
                </div>
                <div class="row">
                    <label>
                        <span>Số điện thoại</span>
                        <input v-model="form.phone" type="tel" autocomplete="tel" maxlength="20" :disabled="sending" />
                    </label>
                    <label>
                        <span>Chủ đề</span>
                        <select v-model="form.topic" :disabled="sending">
                            <option v-for="(label, topic) in contactTopics" :key="topic" :value="topic">{{ label }}</option>
                        </select>
                    </label>
                </div>
                <label>
                    <span>Lời nhắn <em aria-hidden="true">*</em></span>
                    <textarea v-model="form.message" rows="5" maxlength="5000" placeholder="Bạn muốn nhà hàng biết điều gì?" :aria-invalid="!!fieldErrors.message" :disabled="sending" />
                    <small class="counter">{{ form.message.length }} / 5000</small>
                    <small v-if="fieldErrors.message" class="field-error" role="alert">{{ fieldErrors.message }}</small>
                </label>

                <div class="upload">
                    <span class="upload-label">Ảnh kèm theo <small>(tuỳ chọn, tối đa {{ MAX_IMAGES }} ảnh · {{ MAX_IMAGE_MB }}MB/ảnh)</small></span>
                    <label
                        class="dropzone"
                        :class="{ over: dragOver }"
                        @dragover.prevent="dragOver = true"
                        @dragleave="dragOver = false"
                        @drop.prevent="onDrop"
                    >
                        <input ref="fileInput" type="file" accept="image/jpeg,image/png,image/webp" multiple :disabled="sending || images.length >= MAX_IMAGES" @change="addFiles(($event.target as HTMLInputElement).files)" />
                        <svg viewBox="0 0 24 24" width="26" height="26" aria-hidden="true"><path d="M12 16V4m0 0L7 9m5-5 5 5M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" /></svg>
                        <span><strong>Chọn ảnh</strong> hoặc kéo thả vào đây</span>
                    </label>
                    <p v-if="imageError" class="field-error" role="alert">{{ imageError }}</p>
                    <ul v-if="images.length" class="thumbs">
                        <li v-for="(image, index) in images" :key="image.url">
                            <img :src="image.url" :alt="image.file.name" />
                            <button type="button" :aria-label="`Xoá ${image.file.name}`" :disabled="sending" @click="removeImage(index)">×</button>
                        </li>
                    </ul>
                </div>

                <p v-if="submitError" class="submit-error" role="alert">{{ submitError }}</p>

                <div class="form-foot">
                    <button type="submit" class="submit" :disabled="sending">{{ sending ? 'Đang gửi…' : 'Gửi phản hồi' }}</button>
                    
                </div>
            </form>
        </section>

        <aside class="feedback-aside" aria-label="Thông tin hỗ trợ">
            <h2>Cần trả lời nhanh?</h2>
            <ul>
                <li>Nhà hàng phản hồi qua email trong giờ mở cửa.</li>
                <li>Đơn hàng đang giao: gọi hotline ngay để được xử lý.</li>
                <li>Nhượng quyền: chọn chủ đề “Hợp tác / nhượng quyền”.</li>
            </ul>
        </aside>
    </div>
</template>

<style scoped>
.email-contact { max-width: 820px; margin: 0 auto; padding: clamp(24px, 5vw, 48px); border-radius: 20px; background: var(--color-surface); color: var(--color-text); box-shadow: var(--shadow-sm); }
.email-contact h1 { margin: 0 0 16px; font-size: clamp(26px, 4vw, 38px); line-height: 1.25; font-family: var(--font-display); }
.email-contact p { line-height: 1.7; }
.intro { margin: 0 0 28px; max-width: 65ch; }
.email-address { display: grid; gap: 8px; padding-block: 20px; border-block: 1px solid var(--color-border); }
.email-address span { color: var(--color-text-muted); }
.email-address a { color: var(--color-text); font-size: clamp(18px, 3vw, 24px); font-weight: 700; overflow-wrap: anywhere; }

.feedback-layout { display: grid; grid-template-columns: minmax(0, 1fr) 280px; align-items: start; gap: 24px; max-width: 1080px; margin: 0 auto; font-family: var(--font-display); color: var(--color-text); }
.feedback-card { padding: clamp(20px, 4vw, 40px); border-radius: 20px; background: var(--color-surface); box-shadow: var(--shadow-sm); }
.card-heading { padding-bottom: 20px; margin-bottom: 24px; border-bottom: 1px solid var(--color-border); }
.eyebrow { display: inline-block; margin-bottom: 10px; font-size: 13px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: var(--color-brand-action); }
.card-heading h1 { margin: 0 0 10px; font-size: clamp(26px, 4vw, 36px); line-height: 1.2; letter-spacing: -.03em; }
.card-heading p { margin: 0; max-width: 60ch; line-height: 1.6; color: var(--color-text-muted); }

.feedback-form { display: grid; gap: 18px; }
.row { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; }
label { display: grid; gap: 7px; font-weight: 600; }
label > span { font-size: 15px; }
em { color: var(--color-brand-action); font-style: normal; }
input, select, textarea { width: 100%; padding: 11px 13px; border: 1px solid var(--color-border-strong); border-radius: 10px; background: var(--color-surface); color: var(--color-text); font: inherit; font-weight: 400; }
input, select { min-height: 44px; }
textarea { resize: vertical; min-height: 120px; line-height: 1.55; }
input:hover:not(:disabled), select:hover:not(:disabled), textarea:hover:not(:disabled) { border-color: var(--color-brand-action); }
input[aria-invalid='true'], textarea[aria-invalid='true'] { border-color: #c0262d; }
input:disabled, select:disabled, textarea:disabled { opacity: .6; cursor: not-allowed; }
:is(input, select, textarea, button, a):focus-visible { outline: 3px solid var(--color-brand-action); outline-offset: 2px; }
.counter { justify-self: end; font-size: 12px; font-weight: 400; color: var(--color-text-muted); }
.field-error { margin: 0; font-size: 13px; font-weight: 500; color: #b3261e; }

.upload { display: grid; gap: 10px; }
.upload-label { font-weight: 600; font-size: 15px; }
.upload-label small { font-weight: 400; color: var(--color-text-muted); }
.dropzone { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 8px; padding: 22px 16px; border: 1.5px dashed var(--color-border-strong); border-radius: 12px; text-align: center; font-weight: 400; color: var(--color-text-muted); cursor: pointer; transition: border-color .18s ease, background-color .18s ease; }
.dropzone:hover, .dropzone.over { border-color: var(--color-brand-action); background: var(--color-brand-soft); }
.dropzone:focus-within { outline: 3px solid var(--color-brand-action); outline-offset: 2px; }
.dropzone input { position: absolute; width: 1px; height: 1px; opacity: 0; pointer-events: none; }
.dropzone strong { color: var(--color-text); }
.thumbs { display: flex; flex-wrap: wrap; gap: 10px; margin: 0; padding: 0; list-style: none; }
.thumbs li { position: relative; width: 84px; height: 84px; border-radius: 10px; overflow: hidden; background: var(--color-background); }
.thumbs img { width: 100%; height: 100%; object-fit: cover; display: block; }
.thumbs button { position: absolute; top: 4px; right: 4px; display: grid; place-items: center; width: 24px; height: 24px; border: 0; border-radius: 50%; background: rgb(0 0 0 / .65); color: #fff; font-size: 16px; line-height: 1; cursor: pointer; }
.thumbs button:hover { background: var(--color-brand-action); }

.form-foot { display: flex; flex-wrap: wrap; align-items: center; gap: 14px 20px; padding-top: 6px; }
.submit { display: inline-flex; align-items: center; justify-content: center; min-height: 46px; padding: 0 26px; border: 0; border-radius: 10px; background: var(--color-brand-action); color: var(--color-text-inverse); font: 700 16px/1 var(--font-display); text-decoration: none; cursor: pointer; transition: background-color .18s ease, transform .12s ease; }
.submit:hover:not(:disabled) { background: var(--color-brand-action-hover); }
.submit:active:not(:disabled) { transform: translateY(1px); }
.submit:disabled { opacity: .65; cursor: progress; }
.email-hint { font-size: 14px; color: var(--color-text-muted); }
.email-hint a { color: var(--color-text); }
.submit-error { margin: 0; padding: 10px 12px; border-radius: 10px; background: #fdecea; color: #b3261e; font-size: 14px; }

.success { display: grid; gap: 8px; padding: 22px; border-radius: 14px; background: var(--color-brand-soft); border-left: 0; }
.success p { margin: 0; color: var(--color-text-muted); }
.link { font-weight: 700; color: var(--color-brand-action); }

.feedback-aside { padding: 24px; border-radius: 16px; background: var(--color-brand-soft); }
.feedback-aside h2 { margin: 0 0 12px; font-size: 18px; letter-spacing: -.02em; }
.feedback-aside ul { margin: 0; padding-left: 18px; display: grid; gap: 10px; font-size: 15px; line-height: 1.55; color: var(--color-text); }

@media (prefers-reduced-motion: reduce) { .dropzone, .submit { transition: none; } }
@media (max-width: 900px) { .feedback-layout { grid-template-columns: minmax(0, 1fr); } .feedback-aside { order: -1; } }
@media (max-width: 560px) { .row { grid-template-columns: minmax(0, 1fr); } .form-foot { flex-direction: column; align-items: stretch; } .submit { width: 100%; } }
</style>
