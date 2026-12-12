<template>
    <div class="reconciliation-page">
        <header class="page-heading">
            <div>
                <h2>Đối soát giao dịch</h2>
                <p>Thống kê số hoá đơn và số tiền tiền mặt / chuyển khoản theo từng khoảng thời gian.</p>
            </div>
        </header>

        <PaymentReconciliationPanel />
    </div>
</template>

<script setup lang="ts">
import PaymentReconciliationPanel from '@/components/staff/PaymentReconciliationPanel.vue'
</script>

<style scoped>
.reconciliation-page { display: flex; flex-direction: column; gap: 20px; padding: 24px; background: var(--color-cream); min-height: 100vh; font-family: var(--font-family-base); color: var(--color-charcoal-black); }
.page-heading h2 { margin: 0; font-size: 22px; font-weight: 700; color: var(--color-charcoal-black); }
.page-heading p { margin: 6px 0 0; font-size: 13px; color: var(--color-gray-500); }
@media (max-width: 700px) { .reconciliation-page { padding: 12px; } }
</style>
