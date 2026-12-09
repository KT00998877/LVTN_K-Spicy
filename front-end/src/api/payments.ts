import api from './client'

export async function createVNPay(orderId: number) {
    const { data } = await api.post<{ payment_url: string; payment_code: string }>('/payments/vnpay/create', { order_id: orderId, platform: 'web' })
    return data
}

export async function createPayPal(orderId: number) {
    const { data } = await api.post<{ payment_url: string; payment_code: string }>('/payments/paypal/create', { order_id: orderId })
    return data
}

export interface PaymentStatus {
    status: 'paid' | 'pending' | 'failed' | 'cancelled' | 'expired' | 'refunded'
    order_id: number
    order_code?: string
    order_status?: string
    payment_status?: PaymentStatus['status']
    message?: string
    amount: number
    sandbox_amount?: string
    transaction_id: string | null
    paid_at: string | null
    can_retry: boolean
}

export async function paymentStatus(code: string) {
    return (await api.get<PaymentStatus>(`/payments/${encodeURIComponent(code)}/status`)).data
}

export async function resolvePayPal(code: string, token?: string, cancelled = false) {
    return (await api.post<PaymentStatus>(`/payments/paypal/${encodeURIComponent(code)}/resolve`, { token, cancelled })).data
}
