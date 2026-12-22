<template>
    <div>
        <alert componentName="client-page" />

        <PageHeader :title="__('message.dashboard')" />

        <!-- loading: the same three number cards and the attention card, in grey -->
        <Skeleton v-if="loading" class="flex flex-col gap-5">
            <div class="grid gap-3 sm:grid-cols-3">
                <div v-for="n in 3" :key="n" class="client-panel-card flex flex-col gap-2">
                    <span class="skel" style="width: 45%"></span><span class="skel skel-xl" style="width: 35%"></span><span class="skel" style="width: 60%"></span>
                </div>
            </div>
            <Skeleton card title :lines="3" />
        </Skeleton>

        <div v-else class="flex flex-col gap-5">
            <!-- Three numbers, each opening the list behind it -->
            <div class="grid gap-3 sm:grid-cols-3">
                <StatCard v-for="stat in stats" :key="stat.label" v-bind="stat" />
            </div>

            <!-- What to do next: unpaid invoices and orders to renew -->
            <section class="client-panel-card" aria-labelledby="attention-title">
                <div class="mb-4 flex items-center gap-2">
                    <h2 id="attention-title" class="client-card-title !mb-0">{{ __('message.account_attention') }}</h2>
                    <span v-if="attentionCount" class="rounded-full bg-amber-50 px-2 py-0.5 text-[12px] leading-4 font-semibold text-amber-700">{{ attentionCount }}</span>
                </div>

                <!-- nothing to do -->
                <div v-if="!attention.length" class="flex items-center gap-3 rounded-[14px] border border-solid border-rule-soft p-4">
                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-[10px] bg-green-500/15 text-[16px] text-green-600" aria-hidden="true">
                        <mat-icon icon="fas fa-circle-check" />
                    </span>
                    <p class="m-0 text-[13px] text-ink-2">{{ __('message.account_all_clear') }}</p>
                </div>

                <!-- one box, a row per item: what it is, its status, the amount, and the one thing to do -->
                <ul v-else class="m-0 list-none divide-y divide-rule-soft overflow-hidden rounded-[14px] border border-solid border-rule-soft p-0">
                    <li v-for="row in attention.slice(0, SHOWN)" :key="row.key" class="flex items-center gap-3.5 px-4 py-3.5">
                        <span class="hidden h-9 w-9 shrink-0 items-center justify-center rounded-[10px] text-[16px] sm:flex" :class="row.tone.icon" aria-hidden="true">
                            <mat-icon :icon="row.icon" />
                        </span>
                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <RouterLink :to="row.to" class="truncate text-[14px] font-semibold text-ink-1 no-underline hover:text-portal-header">{{ row.title }}</RouterLink>
                                <span class="inline-flex shrink-0 items-center rounded-full px-2 py-0.5 text-[11.5px] leading-4 font-medium" :class="row.tone.badge">{{ row.badge }}</span>
                            </div>
                            <div class="mt-0.5 text-[12.5px] text-ink-4">
                                <span v-if="row.amount" class="font-semibold whitespace-nowrap text-ink-2 sm:hidden">{{ row.amount }} · </span><span class="whitespace-nowrap">{{ row.hint }}</span>
                            </div>
                        </div>
                        <span v-if="row.amount" class="hidden shrink-0 text-[14px] font-semibold text-ink-1 sm:block">{{ row.amount }}</span>
                        <!-- the action as a text link in a fixed slot, so amounts line up in one column -->
                        <span class="w-20 shrink-0 text-end">
                            <RouterLink v-if="row.actionTo" :to="row.actionTo" :class="actionClass" :aria-label="row.actionAria">{{ row.actionLabel }}</RouterLink>
                            <button v-else-if="row.action" type="button" :class="actionClass" :aria-label="row.actionAria" @click="row.action">{{ row.actionLabel }}</button>
                        </span>
                    </li>
                </ul>

                <!-- Only the most urgent rows here; the full lists live on their own pages -->
                <div v-if="attention.length > SHOWN" class="mt-3 flex flex-wrap gap-x-6 gap-y-2 text-[13px] font-medium">
                    <RouterLink v-if="data.unpaid_invoices_count" to="/my-invoices?status=unpaid" class="inline-flex items-center gap-1 text-portal-header no-underline hover:underline">
                        {{ __('message.account_more_unpaid', { count: data.unpaid_invoices_count }) }}<mat-icon icon="fas fa-arrow-right" class="text-[12px]" />
                    </RouterLink>
                    <RouterLink v-if="data.renewals_due_count" :to="renewalsLink" class="inline-flex items-center gap-1 text-portal-header no-underline hover:underline">
                        {{ __('message.account_more_renewals', { count: data.renewals_due_count }) }}<mat-icon icon="fas fa-arrow-right" class="text-[12px]" />
                    </RouterLink>
                </div>
            </section>
        </div>

        <RenewModal v-model:show="showRenew" :order="renewing" />
    </div>
</template>

<script setup>
import Skeleton from '@/pages/client/components/Skeleton.vue'
import { computed, onMounted, ref } from 'vue'
import PageHeader from '@/pages/client/components/PageHeader.vue'
import { RouterLink } from 'vue-router'
import { DateTime } from 'luxon'
import http from '@/plugins/axios'
import { __ } from '@/plugins/i18n'
import { errorHandler } from '@/helpers/responseHandler.js'
import { useDateTime } from '@/core/composables/useDateTime'
import StatCard from '@/pages/client/components/StatCard.vue'
import RenewModal from '@/pages/client/orders/components/RenewModal.vue'

const { formatDate } = useDateTime()
const loading = ref(true)
const data    = ref({})

const SHOWN = 3  // rows in "Needs attention"

const actionClass = 'cursor-pointer whitespace-nowrap border-0 bg-transparent p-0 text-[13px] font-semibold text-portal-header no-underline hover:underline'

const amountDue = computed(() => (data.value.amount_due ?? []).join(', '))

// Renewals due = already ended, or ending within 30 days: every state, ending by then
const renewalsLink = `/my-orders?state=all&ends_to=${DateTime.now().plus({ days: 30 }).toISODate()}`

const stats = computed(() => [
    { to: '/my-invoices?status=unpaid', icon: 'fas fa-credit-card', label: __('message.account_amount_due'), due: !!amountDue.value,
      value: amountDue.value || __('message.account_nothing_due'), hint: __('message.account_unpaid_count', { count: data.value.unpaid_invoices_count ?? 0 }) },
    { to: '/my-orders?state=active', icon: 'fas fa-layer-group', label: __('message.account_active_orders'),
      value: data.value.active_orders_count ?? 0, hint: __('message.account_total_orders', { count: data.value.total_orders_count ?? 0 }) },
    { to: renewalsLink, icon: 'fas fa-rotate', label: __('message.account_renewals_due'),
      value: data.value.renewals_due_count ?? 0, hint: __('message.account_renewals_hint') },
])

const showRenew = ref(false)
const renewing  = ref(null)
function renew(order) {
    renewing.value = order
    showRenew.value = true
}

// Tones: the icon square and the status badge
const WARN = { icon: 'bg-amber-500/15 text-amber-600', badge: 'bg-amber-50 text-amber-700' }
const BAD  = { icon: 'bg-red-500/10 text-red-600', badge: 'bg-red-50 text-red-700' }

const attentionCount = computed(() => (data.value.unpaid_invoices_count ?? 0) + (data.value.renewals_due_count ?? 0))

// Unpaid invoices first (money owed), then orders to renew.
const attention = computed(() => [
    ...(data.value.unpaid_invoices ?? []).map(i => ({
        key: `i${i.id}`, to: `/my-invoice/${i.id}`, icon: 'fas fa-file-lines', tone: WARN,
        title: __('message.account_invoice_title', { number: i.number }), badge: __('message.unpaid'),
        hint: i.date ? __('message.account_issued_on', { date: formatDate(i.date) }) : '', amount: i.balance,
        actionLabel: __('message.pay_now'), actionTo: { path: '/checkout', query: { invoice: i.id } },
        actionAria: `${__('message.pay_now')} – ${__('message.account_invoice_title', { number: i.number })}`,
    })),
    ...(data.value.renewals_due ?? []).map(o => ({
        key: `o${o.id}`, to: `/my-order/${o.id}`, icon: 'fas fa-rotate', tone: o.state === 'expired' ? BAD : WARN,
        title: `${o.product_name} #${o.number}`, badge: __(o.state === 'expired' ? 'message.expired' : 'message.account_ends_soon'),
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
