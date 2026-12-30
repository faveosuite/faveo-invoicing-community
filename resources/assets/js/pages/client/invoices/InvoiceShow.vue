<template>
    <div>
        <alert componentName="client-page" />

        <!-- loading: title, then the invoice document, in grey -->
        <Skeleton v-if="loading">
            <span class="skel skel-xl mb-3" style="width: 220px"></span><span class="skel mb-6" style="width: 120px"></span>
            <div class="client-panel-card flex flex-col gap-8">
                <div class="flex justify-between gap-6"><span class="skel skel-box !min-h-14" style="width: 160px"></span><div class="flex w-48 flex-col items-end gap-2"><span class="skel skel-xl"></span><span v-for="n in 3" :key="n" class="skel"></span></div></div>
                <div class="grid gap-6 sm:grid-cols-2"><div v-for="n in 2" :key="n" class="flex flex-col gap-2"><span class="skel" style="width: 30%"></span><span v-for="l in 4" :key="l" class="skel" style="width: 70%"></span></div></div>
                <span class="skel skel-box !min-h-40"></span>
            </div>
        </Skeleton>

        <div v-else-if="!invoice" class="client-panel-card flex flex-col items-center gap-3 py-12 text-center">
            <p class="m-0 text-sm text-ink-3">{{ __('message.invoice_not_found') }}</p>
            <RouterLink to="/my-invoices" class="client-btn-alt client-btn-sm">{{ __('message.back_to_invoices') }}</RouterLink>
        </div>

        <template v-else>
            <PageHeader>
                <template #title>{{ __('message.invoice') }} <span class="text-ink-3" translate="no">#{{ invoice.number }}</span></template>
                <RouterLink v-if="payable" :to="{ path: '/checkout', query: { invoice: invoiceId } }" class="client-btn client-btn-sm">
                    <mat-icon icon="fas fa-credit-card" /> {{ __('message.pay_now') }}
                </RouterLink>
                <!-- Fetched (not a plain link) so a failed PDF shows as an alert instead of raw JSON -->
                <button type="button" class="client-btn-alt client-btn-sm" :disabled="!!downloadingUrl" :aria-busy="downloadingUrl ? 'true' : 'false'"
                        @click="downloadFile(pdfUrl, `${__('message.invoice')} #${invoice.number ?? ''}`)">
                    <mat-icon :icon="downloadingUrl ? 'fas fa-circle-notch fa-spin' : 'far fa-file-pdf'" /> {{ __('message.download_pdf') }}
                </button>
            </PageHeader>

            <!-- One plain document: header, parties, lines, payments beside totals, footer.
                 Amounts all come formatted from the server. -->
            <article class="client-panel-card !p-5 sm:!p-12">
                <header class="flex items-start justify-between gap-6 border-0 border-b border-solid border-rule-soft pb-7">
                    <img v-if="from?.logo" :src="from.logo" :alt="from.company || __('message.invoice')" width="180" height="70"
                         class="block h-auto max-h-[52px] w-auto max-w-[160px]">
                    <p v-else class="m-0 text-xl font-bold text-ink-1" translate="no">{{ from?.company }}</p>
                    <div class="text-end">
                        <h2 class="m-0 text-2xl font-semibold tracking-tight text-ink-1 sm:text-3xl">{{ __('message.invoice') }}</h2>
                        <p class="m-0 mt-1 font-medium text-ink-1" translate="no">#{{ invoice.number }}</p>
                        <p class="m-0 mt-2 flex flex-col items-end gap-1 text-[12px] sm:flex-row sm:items-center sm:gap-3">
                            <span class="text-ink-3">{{ __('message.invoice_issued_on', { date: formatDate(invoice.date) }) }}</span>
                            <span v-if="invoice.refund_status" class="inline-flex items-center gap-1 rounded-full bg-page px-2 py-0.5 font-semibold text-ink-2">
                                <mat-icon icon="fa-solid fa-rotate-left" class="text-[10px]" />{{ refundLabel }}
                            </span>
                            <span v-else-if="!invoice.has_balance" class="inline-flex items-center gap-1 rounded-full bg-green-50 px-2 py-0.5 font-semibold text-green-700">
                                <mat-icon icon="fa-solid fa-check" class="text-[10px]" />{{ __('message.invoice_paid_in_full') }}
                            </span>
                            <span v-else class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 font-semibold" :class="status.badge">
                                <mat-icon :icon="status.icon" class="text-[10px]" />{{ invoice.status?.toLowerCase() === 'void' ? __('message.invoice_cancelled') : capitalize(invoice.status) }}
                            </span>
                        </p>
                    </div>
                </header>

                <section class="mt-7 mb-9 grid gap-x-8 gap-y-6 text-[13px] text-ink-3 sm:grid-cols-2">
                    <div class="min-w-0">
                        <h3 class="m-0 mb-2 text-[11px] font-bold tracking-[0.14em] text-ink-3 uppercase">{{ __('message.from') }}</h3>
                        <address v-if="fromParty" class="m-0 leading-[1.7] break-words not-italic">
                        <strong class="block text-[14px] text-ink-1">{{ fromParty.name }}</strong>
                        <template v-for="(line, n) in fromParty.lines" :key="n"><span v-if="line" class="block">{{ line }}</span></template>
                        <span v-if="fromParty.email" class="block">{{ fromParty.email }}</span>
                        <span v-if="fromParty.phone" class="block">{{ fromParty.phone }}</span>
                        <template v-for="(line, n) in fromParty.ids" :key="'id' + n"><span v-if="line" class="block">{{ line }}</span></template>
                    </address>
                    </div>
                    <div class="min-w-0">
                        <h3 class="m-0 mb-2 text-[11px] font-bold tracking-[0.14em] text-ink-3 uppercase">{{ __('message.billed_to') }}</h3>
                        <address v-if="toParty" class="m-0 leading-[1.7] break-words not-italic">
                        <strong class="block text-[14px] text-ink-1">{{ toParty.name }}</strong>
                        <template v-for="(line, n) in toParty.lines" :key="n"><span v-if="line" class="block">{{ line }}</span></template>
                        <span v-if="toParty.email" class="block">{{ toParty.email }}</span>
                        <span v-if="toParty.phone" class="block">{{ toParty.phone }}</span>
                        <template v-for="(line, n) in toParty.ids" :key="'id' + n"><span v-if="line" class="block">{{ line }}</span></template>
                    </address>
                    </div>
                </section>

                <!-- Lines. Fixed column widths; on phones only item and amount stay, with the plan and "qty × price" under the item. -->
                <table class="w-full table-fixed border-separate border-spacing-0 text-start text-[13px]" :aria-label="__('message.invoice')">
                    <thead class="text-ink-3">
                        <tr>
                            <th :class="[th, 'w-[6%] rounded-s-md text-start max-sm:hidden']">#</th>
                            <th :class="[th, 'w-[29%] text-start max-sm:w-auto max-sm:rounded-s-md']">{{ __('message.item') }}</th>
                            <th :class="[th, 'w-[23%] text-start max-sm:hidden']">{{ __('message.plan') }}</th>
                            <th :class="[th, 'w-[8%] text-center max-sm:hidden']">{{ __('message.qty') }}</th>
                            <th :class="[th, 'w-[17%] text-end max-sm:hidden']">{{ __('message.unit_price') }}</th>
                            <th :class="[th, 'w-[17%] rounded-e-md text-end max-sm:w-[35%]']">{{ __('message.amount') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(item, n) in items" :key="item.id">
                            <td :class="[td, 'max-sm:hidden']">{{ n + 1 }}</td>
                            <td :class="[td, 'break-words']">
                                <strong class="text-ink-1">{{ item.product_name }}</strong>
                                <span v-if="item.plan?.name" class="mt-0.5 block text-[12px] text-ink-3 sm:hidden">{{ item.plan.name }}</span>
                                <!-- Add-ons charged on this line -->
                                <span v-for="e in (item.extras || [])" :key="e.entitlement_id" class="mt-0.5 block text-[12px] text-ink-3">+ {{ e.label }}<template v-if="e.quantity > 1"> × {{ e.quantity }}</template></span>
                                <RouterLink v-if="item.order" :to="`/my-order/${item.order.id}`" class="mt-1 block text-[12px] text-portal-header no-underline hover:underline" translate="no">{{ __('message.order_no') }} #{{ item.order.number }}</RouterLink>
                                <span class="mt-1 block text-ink-3 sm:hidden">{{ item.quantity }} × {{ item.regular_price_formatted }}</span>
                            </td>
                            <td :class="[td, 'break-words max-sm:hidden']">{{ item.plan?.name || '—' }}</td>
                            <td :class="[td, 'text-center max-sm:hidden']">{{ item.quantity }}</td>
                            <td :class="[td, 'text-end max-sm:hidden']">{{ item.regular_price_formatted }}</td>
                            <td :class="[td, 'text-end font-semibold whitespace-nowrap text-ink-1']">{{ item.subtotal_formatted }}</td>
                        </tr>
                        <tr v-if="!items?.length">
                            <td colspan="6" class="px-3 py-6 text-center text-ink-4">{{ __('message.no_items_found') }}</td>
                        </tr>
                    </tbody>
                </table>

                <!-- Totals on the right half -->
                <section class="mt-6 grid gap-x-8 sm:grid-cols-2">
                    <div class="max-sm:hidden"></div>
                    <dl class="m-0 flex flex-col gap-3 pt-2 text-[13px] text-ink-2 tabular-nums">
                        <div v-for="(row, n) in totalRows" :key="n" class="flex justify-between gap-4 px-3.5">
                            <dt>{{ row.label }}</dt><dd class="m-0">{{ row.value }}</dd>
                        </div>
                        <div class="flex justify-between gap-4 border-0 border-t border-solid border-rule-soft px-3.5 pt-3 font-bold text-ink-1">
                            <dt>{{ __('message.total') }}</dt><dd class="m-0">{{ totals?.total }}</dd>
                        </div>
                        <div v-if="payments?.length" class="flex justify-between gap-4 px-3.5">
                            <dt>{{ __('message.invoice_payment_received') }}</dt><dd class="m-0">− {{ invoice.paid_formatted }}</dd>
                        </div>
                        <div v-if="invoice.refund_status" class="flex justify-between gap-4 px-3.5">
                            <dt>{{ __('message.invoice_refunded_amount') }}</dt><dd class="m-0">{{ invoice.refunded_formatted }}</dd>
                        </div>
                        <div class="flex justify-between gap-4 rounded-lg bg-page px-3.5 py-3 text-[15px] font-bold text-ink-1">
                            <dt>{{ __('message.account_amount_due') }}</dt><dd class="m-0">{{ invoice.balance_formatted }}</dd>
                        </div>
                    </dl>
                </section>

                <!-- Payments made against this invoice -->
                <section v-if="payments?.length" class="mt-10">
                    <h3 class="m-0 mb-3 text-[11px] font-bold tracking-[0.14em] text-ink-3 uppercase">{{ __('message.invoice_payment_details') }}</h3>
                    <table class="w-full table-fixed border-separate border-spacing-0 text-[13px]">
                        <thead class="text-ink-3">
                            <tr>
                                <th :class="[th, 'rounded-s-md text-start']">{{ __('message.transaction_date') }}</th>
                                <th :class="[th, 'text-start']">{{ __('message.method') }}</th>
                                <th :class="[th, 'text-start max-sm:hidden']">{{ __('message.status') }}</th>
                                <th :class="[th, 'w-[19%] rounded-e-md text-end']">{{ __('message.amount') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="pay in payments" :key="pay.id">
                                <td :class="[td, '!py-3']">{{ formatDate(pay.created_at) }}</td>
                                <td :class="[td, '!py-3']">{{ capitalize(pay.payment_method) }}</td>
                                <td :class="[td, '!py-3 max-sm:hidden']">{{ capitalize(pay.payment_status) }}</td>
                                <td :class="[td, '!py-3 text-end font-semibold whitespace-nowrap text-ink-1']">{{ pay.amount_formatted }}</td>
                            </tr>
                        </tbody>
                    </table>
                </section>

                <footer class="mt-10 flex flex-wrap justify-between gap-2 border-0 border-t border-solid border-rule-soft pt-5 text-[12px] text-ink-3">
                    <span>{{ __('message.invoice_questions') }} <RouterLink to="/contact-us" class="font-medium text-portal-header no-underline hover:underline">{{ __('message.contact_us') }}</RouterLink></span>
                    <span v-if="invoice.currency">{{ __('message.invoice_amounts_in', { currency: invoice.currency }) }}</span>
                </footer>
            </article>
        </template>
    </div>
</template>

<script setup>
import Skeleton from '@/pages/client/components/Skeleton.vue'
import { ref, computed, onMounted } from 'vue'
import PageHeader from '@/pages/client/components/PageHeader.vue'
import { useRoute, RouterLink } from 'vue-router'
import http from '@/plugins/axios'
import { __ } from '@/plugins/i18n'
import { errorHandler } from '@/helpers/responseHandler.js'
import { useDateTime } from '@/core/composables/useDateTime'
import { useBaseUrl } from '@/core/composables/useBaseUrl'
import { useDownload } from '@/core/composables/useDownload'

const { formatDate } = useDateTime()

const COMPONENT = 'client-page'
const baseUrl = useBaseUrl()

const route = useRoute()
const invoiceId = route.params.id
const pdfUrl = `${baseUrl}/pdf?invoiceid=${invoiceId}`
const { downloadFile, downloadingUrl } = useDownload(COMPONENT)

const loading = ref(true)
const invoice = ref(null)
const from = ref(null)
const to = ref(null)
const items = ref([])
const totals = ref(null)
const payments = ref([])


// table cells: light header band, rows split by a hairline
const th = 'bg-page px-3.5 py-2.5 text-[12px] font-semibold'
const td = 'border-0 border-b border-solid border-rule-soft px-3.5 py-5 align-top text-ink-2 tabular-nums'

const payable = computed(() => ['pending', 'partially paid'].includes(invoice.value?.status?.toLowerCase()))

const STATUS = {
    paid:      { badge: 'bg-green-700 text-white', icon: 'fa-solid fa-check' },
    pending:   { badge: 'bg-red-50 text-red-700', icon: 'fa-solid fa-clock' },
    partly:    { badge: 'bg-amber-50 text-amber-700', icon: 'fa-solid fa-clock' },
    cancelled: { badge: 'bg-red-50 text-red-700', icon: 'fa-solid fa-xmark' },
    other:     { badge: 'bg-page text-ink-3', icon: 'fa-solid fa-circle-info' },
}
const refundLabel = computed(() => __(invoice.value?.refund_status === 'refunded' ? 'message.invoice_refunded' : 'message.invoice_partly_refunded'))
const status = computed(() => {
    const s = invoice.value?.status?.toLowerCase()
    if (s === 'success' || s === 'paid') return STATUS.paid
    if (s === 'pending') return STATUS.pending
    if (s === 'partially paid') return STATUS.partly
    if (s === 'cancelled' || s === 'overdue') return STATUS.cancelled
    return STATUS.other
})

// Subtotal, then each deduction / tax / fee the invoice carries
const totalRows = computed(() => {
    const t = totals.value ?? {}
    return [
        { label: t.subtotal_label, value: t.subtotal },
        t.credits && { label: `${__('message.discount')} (${__('message.credits')})`, value: t.credits },
        t.discount && { label: `${__('message.discount')} (${invoice.value?.coupon_code})`, value: t.discount },
        ...Object.entries(t.tax ?? {}).map(([label, value]) => ({ label, value })),
        t.processing_fee && invoice.value?.processing_fee_label && { label: `${__('message.processing_fee')} (${invoice.value.processing_fee_label})`, value: t.processing_fee },
    ].filter(Boolean)
})

const parties = computed(() => [
    from.value && {
        key: 'from', title: __('message.from'), data: from.value, name: from.value.company,
        lines: [from.value.address, [from.value.city, [from.value.state, from.value.zip].filter(Boolean).join(' ')].filter(Boolean).join(', '), from.value.country],
        phone: from.value.phone && `+${from.value.phone_code} ${from.value.phone}`, email: from.value.company_email,
        ids: [from.value.gstin && `${__('message.gstin')}: ${from.value.gstin}`, from.value.cin_no && `${__('message.cin')}: ${from.value.cin_no}`],
    },
    to.value && {
        key: 'to', title: __('message.billed_to'), data: to.value, name: `${to.value.first_name ?? ''} ${to.value.last_name ?? ''}`.trim(),
        lines: [to.value.address, [to.value.town, [to.value.state, to.value.zip].filter(Boolean).join(' ')].filter(Boolean).join(', '), to.value.country],
        phone: to.value.mobile && `+${to.value.mobile_code} ${to.value.mobile}`, email: to.value.email,
        ids: [to.value.gstin && `${__('message.gstin')}: ${to.value.gstin}`],
    },
].filter(Boolean))

const fromParty = computed(() => parties.value.find(p => p.key === 'from'))
const toParty = computed(() => parties.value.find(p => p.key === 'to'))

function capitalize(str) {
    return str ? String(str).charAt(0).toUpperCase() + String(str).slice(1) : '—'
}


async function fetchInvoice() {
    try {
        const res = await http.get(`/invoice/${invoiceId}`)
        const data = res.data?.data ?? res.data

        invoice.value = data.invoice
        from.value = data.from
        to.value = data.to
        items.value = data.items ?? []
        totals.value = data.totals
        payments.value = data.payments ?? []
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        loading.value = false
    }
}

onMounted(fetchInvoice)
</script>
