<template>
    <div class="d-flex flex-column gap-4">
        <!-- Loading: the same stat cards and panel, as grey blocks -->
        <Skeleton v-if="loading" class="d-flex flex-column gap-4">
            <div class="account-stats">
                <div v-for="n in 3" :key="n" class="account-stat"><span class="skel" style="width: 45%"></span><span class="skel skel-xl my-2" style="width: 60%"></span><span class="skel" style="width: 35%"></span></div>
            </div>
            <section class="order-panel">
                <header class="order-panel-head"><span class="skel skel-lg" style="width: 30%"></span></header>
                <div class="order-panel-body">
                    <ul class="account-rows">
                        <li v-for="n in 3" :key="n"><span class="skel skel-circle" style="width: 2rem; height: 2rem"></span><span class="flex-grow-1"><span class="skel mb-2" style="width: 50%"></span><span class="skel" style="width: 30%"></span></span></li>
                    </ul>
                </div>
            </section>
        </Skeleton>
        <template v-else>
            <!-- Three numbers, each opening the list behind it -->
            <div class="account-stats">
                <RouterLink to="/my-invoices?status=unpaid" class="account-stat">
                    <span class="account-stat-label"><i class="fas fa-file-invoice-dollar" aria-hidden="true"></i>{{ __('message.account_amount_due') }}</span>
                    <span class="account-stat-value" :class="{ 'is-due': amountDue }">{{ amountDue || __('message.account_nothing_due') }}</span>
                    <span class="account-stat-hint">{{ __('message.account_unpaid_count', { count: data.unpaid_invoices_count ?? 0 }) }}</span>
                </RouterLink>
                <RouterLink to="/my-orders?state=active" class="account-stat">
                    <span class="account-stat-label"><i class="fas fa-box" aria-hidden="true"></i>{{ __('message.account_active_orders') }}</span>
                    <span class="account-stat-value">{{ data.active_orders_count ?? 0 }}</span>
                    <span class="account-stat-hint">{{ __('message.account_total_orders', { count: data.total_orders_count ?? 0 }) }}</span>
                </RouterLink>
                <RouterLink to="/my-orders?state=expired" class="account-stat">
                    <span class="account-stat-label"><i class="fas fa-rotate" aria-hidden="true"></i>{{ __('message.account_renewals_due') }}</span>
                    <span class="account-stat-value">{{ data.renewals_due_count ?? 0 }}</span>
                    <span class="account-stat-hint">{{ __('message.account_renewals_hint') }}</span>
                </RouterLink>
            </div>

            <!-- What to do next: unpaid invoices and orders to renew -->
            <section class="order-panel" aria-labelledby="attention-title">
                <header class="order-panel-head"><h2 id="attention-title"><i class="fas fa-bell" aria-hidden="true"></i>{{ __('message.account_attention') }}</h2></header>
                <div class="order-panel-body">
                    <p v-if="!attention.length" class="order-note mb-0"><i class="fas fa-circle-check text-success me-2" aria-hidden="true"></i>{{ __('message.account_all_clear') }}</p>
                    <ul v-else class="account-rows">
                        <li v-for="row in attention.slice(0, SHOWN)" :key="row.key">
                            <span class="account-row-icon" :class="row.tone"><i :class="row.icon" aria-hidden="true"></i></span>
                            <span class="flex-grow-1 min-w-0">
                                <RouterLink :to="row.to" class="account-row-title">{{ row.title }}</RouterLink>
                                <span class="account-row-hint">{{ row.hint }}</span>
                            </span>
                            <RouterLink v-if="row.actionTo" :to="row.actionTo" class="btn btn-link btn-sm account-row-action" :aria-label="row.actionAria">{{ row.actionLabel }}</RouterLink>
                            <button v-else-if="row.action" type="button" class="btn btn-link btn-sm account-row-action" :aria-label="row.actionAria" @click="row.action">{{ row.actionLabel }}</button>
                        </li>
                    </ul>
                    <!-- Only the most urgent rows here; the full lists live on their own pages -->
                    <div v-if="attention.length > SHOWN" class="account-more">
                        <RouterLink v-if="data.unpaid_invoices_count" to="/my-invoices?status=unpaid">{{ __('message.account_more_unpaid', { count: data.unpaid_invoices_count }) }}</RouterLink>
                        <RouterLink v-if="data.renewals_due_count" to="/my-orders?state=expired">{{ __('message.account_more_renewals', { count: data.renewals_due_count }) }}</RouterLink>
                    </div>
                </div>
            </section>
        </template>

        <RenewModal v-model:show="showRenew" :order="renewing" />
    </div>
</template>

<script setup>
import Skeleton from '@/pages/client/components/Skeleton.vue'
import { computed, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import http from '@/plugins/axios'
import { __ } from '@/plugins/i18n'
import { errorHandler } from '@/helpers/responseHandler.js'
import { useDateTime } from '@/core/composables/useDateTime'
import RenewModal from '@/pages/client/orders/components/RenewModal.vue'

const { formatDate } = useDateTime()
const loading = ref(true)
const data    = ref({})

const SHOWN = 3  // rows in "Needs attention"

const amountDue = computed(() => (data.value.amount_due ?? []).join(', '))

const showRenew = ref(false)
const renewing  = ref(null)
function renew(order) {
    renewing.value = order
    showRenew.value = true
}

// Unpaid invoices first (money owed), then orders to renew.
const attention = computed(() => [
    ...(data.value.unpaid_invoices ?? []).map(i => ({
        key: `i${i.id}`, to: `/my-invoice/${i.id}`, icon: 'fas fa-file-invoice-dollar', tone: 'is-warn',
        title: __('message.account_invoice_due', { number: i.number }),
        hint: __('message.account_balance_due', { amount: i.balance }),
        actionLabel: __('message.pay_now'), actionTo: { path: '/checkout', query: { invoice: i.id } },
        actionAria: `${__('message.pay_now')} – ${__('message.account_invoice_due', { number: i.number })}`,
    })),
    ...(data.value.renewals_due ?? []).map(o => ({
        key: `o${o.id}`, to: `/my-order/${o.id}`, icon: 'fas fa-rotate', tone: o.state === 'expired' ? 'is-bad' : 'is-warn',
        title: `${o.product_name} #${o.number}`,
        hint: __(o.state === 'expired' ? 'message.account_order_expired' : 'message.account_order_ending', { product: o.product_name, date: formatDate(o.ends_at) }),
        actionLabel: __('message.renew'), action: o.can_renew ? () => renew(o) : null,
        actionAria: `${__('message.renew')} – ${o.product_name} #${o.number}`,
    })),
])

onMounted(async () => {
    try {
        const res = await http.get('/client-dashboard-details')
        data.value = res.data?.data ?? {}
    } catch (e) {
        errorHandler(e, 'client-page')
    } finally {
        loading.value = false
    }
})
</script>

<style scoped>
/* Row action as blue text (Pay now / Renew), not a box */
.account-row-action { flex-shrink: 0; min-height: 0; padding: .25rem 0; font-weight: 700 !important; white-space: nowrap; }
.account-row-action:hover { text-decoration: none !important; color: var(--c-primary-hover) !important; }

.account-more {
    display: flex;
    flex-wrap: wrap;
    gap: .5rem 1.5rem;
    margin-top: .75rem;
    padding-top: .75rem;
    border-top: 1px solid var(--c-line);
    font-size: .875rem;
    font-weight: 500;
}
</style>
