import api from './client'

export const contactTopics = {
    FEEDBACK: 'Góp ý dịch vụ',
    FRANCHISE: 'Hợp tác / nhượng quyền',
    OTHER: 'Khác',
} as const

type ContactTopic = keyof typeof contactTopics
export type { ContactTopic }

export interface ContactDraft {
    name: string
    email: string
    phone: string
    address: string
    topic: ContactTopic
    message: string
}

export interface ContactSummary {
    id: number
    name: string
    topic: ContactTopic
    created_at: string
    replied_at: string | null
}

export interface ContactDetail extends ContactSummary {
    email: string
    phone: string | null
    address: string | null
    message: string
    images: string[] | null
    reply: string | null
    reply_emailed_at: string | null
    has_customer_account: boolean
}

type TrackedContact = Pick<ContactDetail, 'topic' | 'created_at' | 'replied_at' | 'reply'>
export type CustomerContact = TrackedContact & Pick<ContactDetail, 'id' | 'message'>

export async function sendContact(draft: ContactDraft): Promise<CustomerContact> {
    const { data } = await api.post<{ data: CustomerContact }>('/contact/me', draft)
    return data.data
}

/** Gửi lời nhắn kèm ảnh (multipart) cho cả khách chưa đăng nhập. */
export async function submitContactForm(draft: ContactDraft & { images: File[] }): Promise<{ tracking_path?: string }> {
    const { name, email, phone, address, topic, message, images } = draft
    const body = new FormData()
    body.append('name', name)
    body.append('email', email)
    if (phone.trim()) body.append('phone', phone)
    if (address.trim()) body.append('address', address)
    body.append('topic', topic)
    body.append('message', message)
    images.forEach((file) => body.append('images[]', file))
    const { data } = await api.post<{ data: { tracking_path?: string } }>('/contact', body)
    return data.data
}

export async function listMyContacts(page: number, signal: AbortSignal) {
    const { data } = await api.get<{ data: CustomerContact[]; last_page: number }>('/contact/me', {
        params: { page },
        signal,
    })
    return data
}

export async function getMyContact(id: string, signal: AbortSignal) {
    const { data } = await api.get<{ data: CustomerContact }>(`/contact/me/${id}`, { signal })
    return data.data
}

export async function trackContact(id: string, key: string, signal: AbortSignal): Promise<TrackedContact> {
    const { data } = await api.get<{ data: TrackedContact }>(`/contact/${encodeURIComponent(id)}`, {
        headers: { 'X-Contact-Key': key },
        signal,
    })
    return data.data
}

const managerContacts = '/staff/manager/contacts'

export async function listContacts(page: number, status: '' | 'pending' | 'replied', signal: AbortSignal) {
    const { data } = await api.get<{ data: ContactSummary[]; current_page: number; last_page: number }>(managerContacts, {
        params: { page, status: status || undefined },
        signal,
    })
    return data
}

export async function getContact(id: number, signal: AbortSignal): Promise<ContactDetail> {
    const { data } = await api.get<{ data: ContactDetail }>(`${managerContacts}/${id}`, { signal })
    return data.data
}

export async function replyToContact(id: number, reply: string): Promise<ContactDetail> {
    const { data } = await api.post<{ data: ContactDetail }>(`${managerContacts}/${id}/reply`, { reply })
    return data.data
}
