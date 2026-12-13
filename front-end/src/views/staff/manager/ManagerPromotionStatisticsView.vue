<template>
    <div class="promo-stats">
        <header class="promo-head">
            <div>
                <h1 class="promo-title">Hiệu quả khuyến mãi</h1>
                <p v-if="periodLabel" class="promo-period">{{ periodLabel }}</p>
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
            @update:period="onPeriod"
            @update:from="onFrom"
            @update:to="onTo"
            @apply="refresh"
        />

        <WidgetState
            class="promo-state"
            :loading="statsStore.loading.promotions"
            :error="statsStore.errors.promotions ?? null"
            :empty="!statsStore.promotions"
            empty-message="Chưa có dữ liệu khuyến mãi trong kỳ."
            @retry="statsStore.retry('promotions')"
        >
            <div v-if="promo" class="promo-report">
                <section class="promo-kpis" aria-label="Tổng quan khuyến mãi">
                    <div class="promo-kpi">
                        <span>Chương trình khuyến mãi</span>
                        <strong>{{ formatInt(promo.campaigns.length) }}</strong>
                        <small>Có chạy trong kỳ</small>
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
                </section>

                <section class="promo-detail" aria-labelledby="promo-campaigns-title">
                    <h2 id="promo-campaigns-title">Chương trình ưu đãi trong kỳ</h2>
                    <ul v-if="promo.campaigns.length" class="promo-campaigns">
                        <li v-for="campaign in promo.campaigns" :key="campaign.id">
                            <div>
                                <strong>{{ campaign.name }}</strong>
                                <code v-if="campaign.voucher_code">{{ campaign.voucher_code }}</code>
                            </div>
                            <span>{{ campaign.is_live ? 'Đang chạy' : 'Đã kết thúc' }}</span>
                        </li>
                    </ul>
                    <p v-else class="promo-chart__empty">Không có chương trình chạy trong kỳ này.</p>
                </section>

                <div class="promo-charts">
                    <figure class="promo-chart">
                        <figcaption>Ưu đãi được sử dụng nhiều nhất</figcaption>
                        <ol v-if="rankedPrograms.length" class="promo-ranking">
                            <li v-for="program in rankedPrograms" :key="program.type + '-' + program.id">
                                <div class="promo-ranking__label">
                                    <code v-if="program.code" class="promo-voucher-code">{{ program.code }}</code>
                                    <span v-else>{{ program.name }}</span>
                                    <strong>{{ formatInt(program.usage_count) }} lượt</strong>
                                </div>
                                <div class="promo-ranking__track" aria-hidden="true">
                                    <span :style="{ width: (program.usage_count / maxProgramUses * 100) + '%' }"></span>
                                </div>
                            </li>
                        </ol>
                        <p v-else class="promo-chart__empty">Chưa có lượt sử dụng ưu đãi trong kỳ.</p>
                    </figure>

                    <figure class="promo-chart">
                        <figcaption>Tỷ lệ đơn hàng sử dụng ưu đãi</figcaption>
                        <template v-if="promo.completed_orders > 0">
                            <div class="promo-doughnut">
                                <StatsDoughnutChart
                                    :labels="['Có ưu đãi', 'Không ưu đãi']"
                                    :data="[promo.discounted_orders, promo.undiscounted_orders]"
                                        :ariaLabel="'Tỷ lệ đơn có ưu đãi ' + promo.discount_order_rate.toFixed(0) + '%'"
                                    :colors="['#ad2634', '#cbd5e1']"
                                    :center-label="promo.discount_order_rate.toFixed(0) + '%'"
                                    :height="220"
                                    :show-legend="false"
                                />
                            </div>
                            <dl class="promo-legend">
                                <div><dt><span class="promo-legend__dot is-discounted"></span>Có ưu đãi</dt><dd>{{ formatInt(promo.discounted_orders) }} đơn</dd></div>
                                <div><dt><span class="promo-legend__dot"></span>Không ưu đãi</dt><dd>{{ formatInt(promo.undiscounted_orders) }} đơn</dd></div>
                            </dl>
                        </template>
                        <p v-else class="promo-chart__empty">Chưa có đơn hoàn tất trong kỳ.</p>
                    </figure>
                </div>

                <section class="promo-detail" aria-labelledby="promo-detail-title">
                    <h2 id="promo-detail-title">Chi tiết khuyến mãi và voucher</h2>
                    <div v-if="promo.programs.length" class="promo-table-wrap" role="region" aria-labelledby="promo-detail-title" tabindex="0">
                        <table class="promo-table">
                            <thead>
                                <tr>
                                    <th scope="col">Mã / Tên ưu đãi</th>
                                    <th scope="col">Chi tiết</th>
                                    <th scope="col">Loại</th>
                                    <th scope="col" class="ar">Lượt dùng</th>
                                    <th scope="col" class="ar">Tiền giảm</th>
                                    <th scope="col" class="ar">Doanh thu sau giảm</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="p in promo.programs" :key="p.type + '-' + p.id">
                                    <td>
                                        <code v-if="p.code" class="promo-voucher-code">{{ p.code }}</code>
                                        <strong v-else>{{ p.name }}</strong>
                                    </td>
                                    <td>{{ p.code ? p.name : '—' }}</td>
                                    <td>{{ p.type === 'voucher' ? 'Voucher' : 'Khuyến mãi' }}</td>
                                    <td class="ar">{{ formatInt(p.usage_count) }}</td>
                                    <td class="ar">{{ formatVND(p.discount) }}</td>
                                    <td class="ar"><strong>{{ formatVND(p.revenue_after_discount) }}</strong></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p v-else class="promo-chart__empty">Chưa có chương trình nào được sử dụng trong kỳ.</p>
                </section>

                <div class="promo-extra">
                    <div>
                        <span>Ưu đãi dùng nhiều nhất</span>
                        <code v-if="rankedPrograms[0]?.code" class="promo-voucher-code">{{ rankedPrograms[0].code }}</code>
                        <strong v-else>{{ rankedPrograms[0]?.name ?? 'Chưa có lượt sử dụng trong kỳ' }}</strong>
                    </div>
                    <div><span>Giá trị đơn hàng trung bình</span><strong>{{ formatVND(promo.avg_order_value) }}</strong></div>
                </div>
            </div>
        </WidgetState>

        <p class="promo-footnote">
            Lượt sử dụng tính theo lần áp dụng khuyến mãi hoặc voucher. Doanh thu và tỷ lệ đơn có ưu đãi tính trên các đơn hoàn tất trong kỳ.
        </p>
    </div>
</template>

<script setup lang="ts">
import { computed, onMounted } from 'vue'

import { useManagerStatisticsStore } from '@/stores/managerStatistics'
import type { StatisticsPeriod } from '@/api/statistics'
import { formatVND } from '@/composables/useStaffUtils'

import PeriodFilter from '@/components/staff/PeriodFilter.vue'
import StatsDoughnutChart from '@/components/staff/StatsDoughnutChart.vue'
import WidgetState from '@/components/staff/WidgetState.vue'

const statsStore = useManagerStatisticsStore()
const promo = computed(() => statsStore.promotions)
const rankedPrograms = computed(() => promo.value?.programs.slice(0, 5) ?? [])
const maxProgramUses = computed(() => Math.max(1, ...rankedPrograms.value.map(program => program.usage_count)))
const periodLabel = computed(() => {
    const range = promo.value?.period
    if (!range) return ''
    return `${range.from.split('-').reverse().join('/')} – ${range.to.split('-').reverse().join('/')}`
})

function formatInt(n: number): string { return Math.round(n).toLocaleString('vi-VN') }
function onPeriod(p: StatisticsPeriod): void { statsStore.setPeriod(p) }
function onFrom(v: string): void { statsStore.fromDate = v }
function onTo(v: string): void { statsStore.toDate = v }

function refresh(): void {
    void statsStore.fetchPromotions(false)
}

onMounted(refresh)
</script>

<style scoped>
.promo-stats {
    --promo-border: var(--mgr-gray-200, #ecdcd6);
    --promo-muted: var(--mgr-gray-600, #695956);
    --promo-accent: #ad2634;
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 20px;
    min-inline-size: 0;
    color: var(--mgr-charcoal-black, #261b1b);
    container-type: inline-size;
}

.promo-head {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 14px 24px;
}
.promo-title { margin: 0; font-size: clamp(23px, 3vw, 30px); line-height: 1.2; font-weight: 800; }
.promo-period { margin: 6px 0 0; color: var(--promo-muted); font-size: 13px; font-variant-numeric: tabular-nums; }
.promo-btn { min-height: 44px; padding: 8px 18px; border: 1px solid var(--promo-border); border-radius: 10px; background: #fff; color: inherit; font: inherit; font-size: 14px; font-weight: 650; cursor: pointer; }
.promo-btn:hover:not(:disabled) { border-color: var(--promo-accent); color: var(--promo-accent); }
.promo-btn:disabled { opacity: .6; cursor: not-allowed; }
.promo-btn:focus-visible, .promo-table-wrap:focus-visible { outline: 2px solid var(--promo-accent); outline-offset: 3px; }

.promo-state, .promo-report { min-inline-size: 0; }
.promo-state :deep(.widget-state__msg) { min-inline-size: 0; overflow-wrap: anywhere; }
.promo-report { display: grid; gap: 20px; width: 100%; }
.promo-kpis, .promo-charts, .promo-extra { display: grid; gap: 16px; min-inline-size: 0; }
.promo-kpis { grid-template-columns: repeat(4, minmax(0, 1fr)); }
.promo-charts { grid-template-columns: minmax(0, 1.5fr) minmax(0, 1fr); }
.promo-extra { grid-template-columns: repeat(2, minmax(0, 1fr)); }

.promo-kpi, .promo-chart, .promo-detail, .promo-extra > div {
    min-inline-size: 0;
    padding: clamp(14px, 2cqi, 22px);
    border: 1px solid var(--promo-border);
    border-radius: 14px;
    background: #fff;
}
.promo-kpi, .promo-extra > div { display: flex; flex-direction: column; align-items: flex-start; gap: 8px; }
.promo-kpi span, .promo-extra span { font-size: 13px; font-weight: 650; line-height: 1.4; }
.promo-kpi strong { font-size: clamp(21px, 2.6cqi, 30px); font-weight: 800; line-height: 1.2; font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
.promo-kpi small, .promo-chart__empty { color: var(--promo-muted); font-size: 13px; line-height: 1.5; }
.promo-kpi .is-discount { color: var(--promo-accent); }
.promo-kpi .is-revenue { color: #12683c; }
.promo-chart { display: flex; flex-direction: column; gap: 16px; margin: 0; }
.promo-chart figcaption, .promo-detail h2 { margin: 0; font-size: 16px; font-weight: 750; line-height: 1.4; }
.promo-chart__empty { margin: 0; padding: 16px; background: var(--mgr-gray-50, #faf7f6); border-radius: 8px; }

.promo-ranking { display: grid; gap: 16px; margin: 0; padding: 0; list-style: none; }
.promo-ranking__label { display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: baseline; gap: 12px; margin-bottom: 7px; font-size: 14px; }
.promo-ranking__label span { overflow-wrap: anywhere; }
.promo-ranking__label strong { font-size: 13px; font-variant-numeric: tabular-nums; white-space: nowrap; }
.promo-ranking__track { height: 8px; border-radius: 999px; overflow: hidden; background: #f3e8e6; }
.promo-ranking__track span { display: block; height: 100%; border-radius: inherit; background: var(--promo-accent); }
.promo-doughnut { width: 100%; max-width: 240px; margin-inline: auto; }
.promo-legend { display: grid; gap: 10px; margin: 0; padding-top: 12px; border-top: 1px solid var(--promo-border); }
.promo-legend > div { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 8px 12px; align-items: baseline; }
.promo-legend dt { display: flex; align-items: center; gap: 8px; font-size: 13px; }
.promo-legend dd { margin: 0; font-size: 13px; font-weight: 700; font-variant-numeric: tabular-nums; white-space: nowrap; }
.promo-legend__dot { flex: 0 0 9px; height: 9px; border-radius: 50%; background: #cbd5e1; }
.promo-legend__dot.is-discounted { background: var(--promo-accent); }

.promo-detail { display: grid; gap: 16px; }
.promo-voucher-code { padding: 2px 6px; border-radius: 4px; background: var(--mgr-gray-50, #faf7f6); color: var(--promo-accent); font-size: .875rem; font-weight: 750; overflow-wrap: anywhere; }
.promo-campaigns { display: grid; gap: 8px; margin: 0; padding: 0; list-style: none; }
.promo-campaigns li { display: flex; align-items: baseline; justify-content: space-between; flex-wrap: wrap; gap: 8px 16px; padding: 10px 12px; border: 1px solid var(--promo-border); border-radius: 8px; overflow-wrap: anywhere; }
.promo-campaigns li > div { display: flex; flex-wrap: wrap; gap: 4px 12px; min-width: 0; }
.promo-campaigns span, .promo-campaigns code { color: var(--promo-muted); font-size: 13px; }
.promo-table-wrap { min-inline-size: 0; overflow-x: auto; border: 1px solid var(--promo-border); border-radius: 10px; }
.promo-table { width: 100%; min-width: 620px; border-collapse: collapse; font-size: 14px; }
.promo-table th, .promo-table td { padding: 12px 14px; border-bottom: 1px solid var(--promo-border); text-align: left; }
.promo-table thead th { background: var(--mgr-gray-50, #faf7f6); color: var(--promo-muted); font-size: 12px; font-weight: 700; }
.promo-table td:first-child { min-width: 160px; overflow-wrap: anywhere; }
.promo-table tbody tr:last-child td { border-bottom: 0; }
.promo-table .ar { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
.promo-extra > div { background: var(--mgr-gray-50, #faf7f6); }
.promo-extra strong { font-size: 17px; font-weight: 750; overflow-wrap: anywhere; }
.promo-footnote { margin: 0; color: var(--promo-muted); font-size: 12px; line-height: 1.6; }

@container (max-width: 920px) {
    .promo-kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@container (max-width: 680px) {
    .promo-charts, .promo-extra { grid-template-columns: minmax(0, 1fr); }
    .promo-stats :deep(.period-filter__custom) { min-inline-size: 0; }
    .promo-stats :deep(.period-filter__custom input) { flex: 1 1 0; min-inline-size: 0; }
}
@container (max-width: 380px) {
    .promo-kpis { grid-template-columns: minmax(0, 1fr); }
}
@container (max-width: 285px) {
    .promo-stats :deep(.period-filter__custom) { display: grid; grid-template-columns: minmax(0, 1fr); }
    .promo-stats :deep(.period-filter__custom input) { width: 100%; box-sizing: border-box; }
    .promo-stats :deep(.period-filter__sep) { justify-self: center; transform: rotate(90deg); }
}
</style>
