<template>
    <div class="promo-stats">
        <header class="promo-head">
            <div>
                <span class="promo-eyebrow">BÁO CÁO THỐNG KÊ · KHUYẾN MÃI</span>
                <h1 class="promo-title">Thống kê khuyến mãi</h1>
                <p class="promo-sub">
                    Hiệu quả chương trình khuyến mãi và voucher: lượt sử dụng, tiền giảm,
                    doanh thu sau giảm giá và tỷ lệ đơn có ưu đãi theo kỳ đã chọn.
                </p>
            </div>
            <button class="promo-btn" :disabled="statsStore.isAnyLoading" @click="refresh">
                {{ statsStore.isAnyLoading ? 'Đang tải…' : 'Làm mới' }}
            </button>
        </header>

        <PeriodFilter
            :period="statsStore.period"
            :from="statsStore.fromDate"
            :to="statsStore.toDate"
            :loading="statsStore.isAnyLoading"
            :period-label="periodLabel"
            @update:period="onPeriod"
            @update:from="onFrom"
            @update:to="onTo"
            @apply="refresh"
        />

        <section class="promo-card" aria-labelledby="promo-kpi-title">
            <div class="promo-card__head">
                <h2 id="promo-kpi-title">Thống kê khuyến mãi</h2>
                <span>{{ periodLabel || 'Theo kỳ đã chọn' }}</span>
            </div>
            <WidgetState
                :loading="statsStore.loading.promotions"
                :error="statsStore.errors.promotions ?? null"
                :empty="!statsStore.promotions"
                empty-message="Chưa có dữ liệu khuyến mãi trong kỳ."
                @retry="statsStore.retry('promotions')"
            >
                <template v-if="promo">
                    <div class="promo-kpis">
                        <div class="promo-kpi">
                            <span>Chương trình khuyến mãi</span>
                            <strong>{{ formatInt(promo.total_programs) }}</strong>
                            <small>Đang chạy trong kỳ</small>
                        </div>
                        <div class="promo-kpi">
                            <span>Tổng lượt sử dụng</span>
                            <strong>{{ formatInt(promo.usage_count) }}</strong>
                            <small>{{ formatInt(promo.promotion_usage_count) }} khuyến mãi · {{ formatInt(promo.voucher_usage_count) }} voucher</small>
                        </div>
                        <div class="promo-kpi">
                            <span>Tổng tiền giảm giá</span>
                            <strong class="is-discount">{{ formatVND(promo.total_discount) }}</strong>
                            <small>Trên {{ formatInt(promo.discounted_orders) }} đơn</small>
                        </div>
                        <div class="promo-kpi">
                            <span>Doanh thu sau giảm giá</span>
                            <strong class="is-revenue">{{ formatVND(promo.revenue_after_discount) }}</strong>
                            <small>Trước giảm: {{ formatVND(promo.revenue_before_discount) }}</small>
                        </div>
                    </div>

                    <div class="promo-charts">
                        <figure class="promo-chart">
                            <figcaption>Số lượt sử dụng theo chương trình</figcaption>
                            <StatsBarChart
                                v-if="promo.programs.length"
                                :labels="promo.programs.map((p) => p.name)"
                                :data="promo.programs.map((p) => p.usage_count)"
                                label="Lượt sử dụng"
                                :ariaLabel="'Biểu đồ lượt sử dụng theo chương trình khuyến mãi'"
                                color="#2f5bb7"
                                :height="Math.max(220, promo.programs.length * 44)"
                            />
                            <p v-else class="promo-chart__empty">Chưa có lượt sử dụng khuyến mãi trong kỳ.</p>
                        </figure>

                        <figure class="promo-chart">
                            <figcaption>Tỷ lệ đơn hàng sử dụng khuyến mãi</figcaption>
                            <StatsDoughnutChart
                                :labels="['Có khuyến mãi', 'Không khuyến mãi']"
                                :data="[promo.discounted_orders, promo.undiscounted_orders]"
                                :ariaLabel="'Biểu đồ tỷ lệ đơn hàng sử dụng khuyến mãi'"
                                :colors="['#2f5bb7', '#9aa5b5']"
                                :center-label="promo.discount_order_rate.toFixed(0) + '%'"
                                :height="260"
                            />
                            <p class="promo-chart__note">
                                {{ formatInt(promo.discounted_orders) }} đơn có khuyến mãi ·
                                {{ formatInt(promo.undiscounted_orders) }} đơn không khuyến mãi
                            </p>
                        </figure>
                    </div>

                    <div class="promo-table-wrap">
                        <h3>Chi tiết từng chương trình</h3>
                        <table v-if="promo.programs.length" class="promo-table">
                            <thead>
                                <tr>
                                    <th>Khuyến mãi</th>
                                    <th>Loại</th>
                                    <th class="ar">Lượt dùng</th>
                                    <th class="ar">Tiền giảm</th>
                                    <th class="ar">Doanh thu sau giảm</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="p in promo.programs" :key="p.type + '-' + p.id">
                                    <td><strong>{{ p.name }}</strong></td>
                                    <td>{{ p.type === 'voucher' ? 'Voucher' : 'Khuyến mãi' }}</td>
                                    <td class="ar">{{ formatInt(p.usage_count) }}</td>
                                    <td class="ar">{{ formatVND(p.discount) }}</td>
                                    <td class="ar"><strong>{{ formatVND(p.revenue_after_discount) }}</strong></td>
                                </tr>
                            </tbody>
                        </table>
                        <p v-else class="promo-chart__empty">Chưa có chương trình nào được sử dụng trong kỳ.</p>
                    </div>

                    <div class="promo-extra">
                        <div><span>Khuyến mãi phổ biến nhất</span><strong>{{ promo.top_promotion?.name ?? 'Chưa có lượt dùng' }}</strong></div>
                        <div><span>Giá trị đơn hàng trung bình</span><strong>{{ formatVND(promo.avg_order_value) }}</strong></div>
                    </div>
                </template>
            </WidgetState>
        </section>

        <p class="promo-footnote">
            Lượt sử dụng tính theo lần áp dụng khuyến mãi/voucher. Doanh thu lấy từ đơn hoàn tất;
            tỷ lệ đơn khuyến mãi = số đơn có giảm giá / tổng đơn hoàn tất trong kỳ.
        </p>
    </div>
</template>

<script setup lang="ts">
import { computed, onMounted } from 'vue'

import { useManagerStatisticsStore } from '@/stores/managerStatistics'
import type { StatisticsPeriod } from '@/api/statistics'
import { formatVND } from '@/composables/useStaffUtils'

import PeriodFilter from '@/components/staff/PeriodFilter.vue'
import StatsBarChart from '@/components/staff/StatsBarChart.vue'
import StatsDoughnutChart from '@/components/staff/StatsDoughnutChart.vue'
import WidgetState from '@/components/staff/WidgetState.vue'

const statsStore = useManagerStatisticsStore()
const promo = computed(() => statsStore.promotions)
const periodLabel = computed(() => statsStore.overview?.period?.label ?? '')

function formatInt(n: number): string { return Math.round(n).toLocaleString('vi-VN') }
function onPeriod(p: StatisticsPeriod): void { statsStore.setPeriod(p) }
function onFrom(v: string): void { statsStore.fromDate = v }
function onTo(v: string): void { statsStore.toDate = v }

function refresh(): void {
    void statsStore.fetchPromotions(false)
    if (!statsStore.overview) void statsStore.fetchOverview(false)
}

onMounted(() => {
    if (!statsStore.promotions) refresh()
})
</script>

<style scoped>
.promo-stats { display: flex; flex-direction: column; gap: 22px; color: var(--mgr-charcoal-black, #111); }
.promo-head { display: flex; justify-content: space-between; align-items: flex-end; gap: 24px; flex-wrap: wrap; }
.promo-eyebrow { color: var(--mgr-chili-red, #d71920); font-size: 11px; font-weight: 800; letter-spacing: 2px; }
.promo-title { font-size: clamp(24px, 3vw, 30px); font-weight: 800; margin: 6px 0; letter-spacing: -0.5px; line-height: 1.2; }
.promo-sub { font-size: 14px; color: var(--mgr-gray-500, #6b7280); line-height: 1.6; margin: 0; max-width: 720px; }
.promo-btn { padding: 10px 18px; border-radius: 9999px; border: 1.5px solid var(--mgr-gray-200, #e5e7eb); background: #fff; font: inherit; font-size: 14px; font-weight: 600; cursor: pointer; }
.promo-btn:hover:not(:disabled) { border-color: var(--mgr-chili-red, #d71920); color: var(--mgr-chili-red, #d71920); }
.promo-btn:disabled { opacity: .6; cursor: not-allowed; }

.promo-card { background: #fff; border: 1px solid var(--mgr-gray-200, #e5e7eb); border-radius: 16px; padding: 20px 22px; display: flex; flex-direction: column; gap: 18px; }
.promo-card__head { display: flex; justify-content: space-between; align-items: baseline; flex-wrap: wrap; gap: 12px; }
.promo-card__head h2 { margin: 0; font-size: 15px; font-weight: 800; text-transform: uppercase; letter-spacing: .5px; }
.promo-card__head span { font-size: 12px; color: var(--mgr-gray-500, #6b7280); }

.promo-kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 12px; }
.promo-kpi { display: flex; flex-direction: column; gap: 6px; padding: 16px 18px; border: 1px solid var(--mgr-gray-200, #e5e7eb); border-radius: 12px; background: var(--mgr-gray-50, #f9fafb); }
.promo-kpi span { font-size: 12px; color: var(--mgr-gray-500, #6b7280); }
.promo-kpi strong { font-size: clamp(18px, 2vw, 24px); font-weight: 800; font-variant-numeric: tabular-nums; }
.promo-kpi small { font-size: 11px; color: var(--mgr-gray-500, #6b7280); }
.promo-kpi .is-discount { color: var(--mgr-chili-red, #d71920); }
.promo-kpi .is-revenue { color: #15803d; }

.promo-charts { display: grid; grid-template-columns: minmax(0, 1.15fr) minmax(0, 1fr); gap: 16px; }
.promo-chart { margin: 0; padding: 16px; border: 1px solid var(--mgr-gray-200, #e5e7eb); border-radius: 12px; display: flex; flex-direction: column; gap: 12px; min-width: 0; }
.promo-chart figcaption { font-size: 13px; font-weight: 700; }
.promo-chart__note,
.promo-chart__empty { margin: 0; font-size: 12px; color: var(--mgr-gray-500, #6b7280); }

.promo-table-wrap { display: flex; flex-direction: column; gap: 10px; overflow-x: auto; }
.promo-table-wrap h3 { margin: 0; font-size: 14px; font-weight: 700; }
.promo-table { width: 100%; min-width: 640px; border-collapse: collapse; font-size: 13px; }
.promo-table th { background: var(--mgr-gray-50, #f9fafb); color: var(--mgr-gray-500, #6b7280); font-size: 11px; text-transform: uppercase; letter-spacing: .5px; text-align: left; padding: 10px 12px; border-bottom: 1px solid var(--mgr-gray-200, #e5e7eb); }
.promo-table td { padding: 10px 12px; border-bottom: 1px solid var(--mgr-gray-100, #f3f4f6); }
.promo-table .ar { text-align: right; font-variant-numeric: tabular-nums; }

.promo-extra { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 12px; padding-top: 4px; }
.promo-extra > div { display: flex; flex-direction: column; gap: 4px; padding: 14px 16px; border-radius: 12px; background: var(--mgr-cream-dark, #fff5e6); }
.promo-extra span { font-size: 12px; color: var(--mgr-gray-500, #6b7280); }
.promo-extra strong { font-size: 16px; font-weight: 800; overflow-wrap: anywhere; }

.promo-footnote { font-size: 12px; color: var(--mgr-gray-500, #6b7280); line-height: 1.6; margin: 0; border-top: 1px dashed var(--mgr-gray-200, #e5e7eb); padding-top: 16px; }

@media (max-width: 960px) { .promo-charts { grid-template-columns: 1fr; } }
</style>
