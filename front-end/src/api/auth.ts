import apiClient from './client'
import type {
    AuthResponse,
    ChangePasswordPayload,
    ForgotPasswordPayload,
    LoginPayload,
    RegisterPayload,
    ResetPasswordPayload,
    AuthUser,
    LoginResponse,
} from '@/types/auth'

const ENDPOINTS = {
    register:         '/auth/register',
    login:            '/auth/login',
    logout:           '/auth/logout',
    logoutAll:        '/auth/logout-all',
    me:               '/auth/me',
    changePassword:   '/auth/change-password',
    forgotPassword:   '/auth/forgot-password',
    resetPassword:    '/auth/reset-password',
    twoFactorChallenge: '/auth/two-factor-challenge',
} as const

/** Chuẩn hóa response Laravel validation → object error dễ dùng */
function extractValidationError(err: unknown): Record<string, string[]> {
    const anyErr = err as { response?: { data?: { errors?: Record<string, string[]> } } }
    return anyErr.response?.data?.errors ?? {}
}

export async function register(payload: RegisterPayload): Promise<AuthResponse> {
    try {
        const { data } = await apiClient.post<{ success: boolean; data: AuthResponse }>(
            ENDPOINTS.register,
            payload,
        )
        return data.data
    } catch (err) {
        throw Object.assign(err as Error, { validationErrors: extractValidationError(err) })
    }
}

export async function sendRegistrationCode(email: string): Promise<string> {
    const { data } = await apiClient.post<{ message: string }>('/auth/register/email-code', { email })
    return data.message
}

export async function login(payload: LoginPayload): Promise<LoginResponse> {
    try {
        const { data } = await apiClient.post<{ success: boolean; data: LoginResponse }>(
            ENDPOINTS.login,
            payload,
        )
        return data.data
    } catch (err) {
        throw Object.assign(err as Error, { validationErrors: extractValidationError(err) })
    }
}

export function googleStartUrl(nonce: string): string {
    const base = apiClient.defaults.baseURL || '/api'
    const url = new URL(base.replace(/\/$/, '') + '/auth/google/start', window.location.origin)
    url.searchParams.set('nonce', nonce)
    return url.toString()
}

export async function exchangeGoogleTicket(ticket: string, nonce: string): Promise<AuthResponse> {
    const { data } = await apiClient.post<{ data: AuthResponse }>('/auth/google/exchange', { ticket, nonce })
    return data.data
}

export async function verifyTwoFactor(challengeToken: string, code: string): Promise<AuthResponse> {
    try {
        const { data } = await apiClient.post<{ success: boolean; data: AuthResponse }>(
            ENDPOINTS.twoFactorChallenge,
            { challenge_token: challengeToken, code },
        )
        return data.data
    } catch (err) {
        throw Object.assign(err as Error, { validationErrors: extractValidationError(err) })
    }
}

export async function logout(token?: string): Promise<void> {
    await apiClient.post(ENDPOINTS.logout, undefined, token
        ? { headers: { Authorization: `Bearer ${token}` } } : undefined)
}

export async function logoutAll(): Promise<void> {
    await apiClient.post(ENDPOINTS.logoutAll)
}

export async function fetchMe(): Promise<AuthUser> {
    const { data } = await apiClient.get<{ success: boolean; data: AuthUser }>(ENDPOINTS.me)
    return data.data
}

/**
 * POST /api/auth/me/avatar — upload ảnh đại diện (multipart/form-data).
 * Trả về user đã cập nhật để store có thể đồng bộ ngay.
 */
export async function uploadAvatar(file: File): Promise<AuthUser> {
    try {
        const body = new FormData()
        body.append('avatar', file)
        const { data } = await apiClient.post<{ success: boolean; message: string; data: AuthUser }>(
            `${ENDPOINTS.me}/avatar`,
            body,
            { headers: { 'Content-Type': 'multipart/form-data' } },
        )
        return data.data
    } catch (err) {
        throw Object.assign(err as Error, { validationErrors: extractValidationError(err) })
    }
}

/** DELETE /api/auth/me/avatar — xoá ảnh đại diện, quay về chữ cái đầu. */
export async function deleteAvatar(): Promise<AuthUser> {
    try {
        const { data } = await apiClient.delete<{ success: boolean; message: string; data: AuthUser }>(
            `${ENDPOINTS.me}/avatar`,
        )
        return data.data
    } catch (err) {
        throw Object.assign(err as Error, { validationErrors: extractValidationError(err) })
    }
}

/**
 * PUT /api/auth/me — cập nhật thông tin cá nhân (name, full_name, phone).
 */
export async function updateProfile(payload: {
    name?: string
    full_name?: string | null
    phone?: string | null
}): Promise<AuthUser> {
    try {
        const { data } = await apiClient.put<{ success: boolean; message: string; data: AuthUser }>(
            ENDPOINTS.me,
            payload,
        )
        return data.data
    } catch (err) {
        throw Object.assign(err as Error, { validationErrors: extractValidationError(err) })
    }
}

export async function changePassword(payload: ChangePasswordPayload): Promise<void> {
    try {
        await apiClient.post(ENDPOINTS.changePassword, payload)
    } catch (err) {
        throw Object.assign(err as Error, { validationErrors: extractValidationError(err) })
    }
}

export async function forgotPassword(payload: ForgotPasswordPayload): Promise<string> {
    try {
        const { data } = await apiClient.post<{ success: boolean; message: string }>(
            ENDPOINTS.forgotPassword,
            payload,
        )
        return data.message
    } catch (err) {
        throw Object.assign(err as Error, { validationErrors: extractValidationError(err) })
    }
}

export async function resetPassword(payload: ResetPasswordPayload): Promise<string> {
    try {
        const { data } = await apiClient.post<{ success: boolean; message: string }>(
            ENDPOINTS.resetPassword,
            payload,
        )
        return data.message
    } catch (err) {
        throw Object.assign(err as Error, { validationErrors: extractValidationError(err) })
    }
}
