<template>
  <div class="pb-6">
    <Skeleton v-if="loading" class="mx-auto flex max-w-[760px] flex-col items-center gap-4">
      <span class="skel skel-circle size-[72px]"></span><span class="skel skel-xl" style="width: 50%"></span>
      <Skeleton card title :lines="4" class="w-full" />
    </Skeleton>
    <StatusCard v-else-if="error" icon="fas fa-triangle-exclamation" :text="error" alert
                to="/my-invoices" :linkLabel="__('message.back_to_invoices')" alt />

    <div v-else class="mx-auto flex max-w-[760px] flex-col gap-6">
      <!-- 1. Confirmation -->
      <header class="text-center">
        <span class="ok-tick inline-flex size-[72px] items-center justify-center rounded-full bg-state-ok text-white ring-[10px] ring-state-ok-bg" aria-hidden="true">
          <svg viewBox="0 0 24 24" width="32" height="32" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5" /></svg>
        </span>
        <h1 class="m-0 mt-6 mb-2 text-[26px] leading-8 font-bold text-balance text-ink-1">{{ __('message.co_paid_title') }}</h1>
        <output class="m-0 block text-[16px] text-pretty text-ink-2">
          {{ paymentMethod
            ? __('message.co_paid_line', { amount: symbol + invoice.grand_total, method: paymentMethod, date: formatDate(invoice.date) })
            : __('message.co_paid_line_plain', { amount: symbol + invoice.grand_total, date: formatDate(invoice.date) }) }}
        </output>
      </header>

      <alert componentName="payment-success-download" />

      <!-- 2. What's next: one card per product, the order page holds the licence + installs -->
      <section aria-labelledby="next-h">
        <h2 id="next-h" :class="h2">{{ __('message.co_whats_next') }}</h2>
        <ul class="m-0 flex flex-col gap-3 p-0">
          <li v-for="o in orders" :key="o.number" class="client-panel-card flex list-none flex-wrap items-center gap-4 sm:flex-nowrap">
            <ProductThumb :src="o.image" />
            <div class="min-w-0 flex-1">
              <div class="text-sm font-semibold break-words text-ink-1">{{ o.product_name }}<template v-if="o.qty > 1"> × {{ o.qty }}</template></div>
              <div class="text-xs text-ink-3">{{ __('message.order_number') }} {{ o.number }}</div>
              <div class="text-xs text-ink-3">{{ __('message.co_next_hint') }}</div>
            </div>
            <div data-order-actions class="flex w-full gap-2 sm:w-auto [&>*]:flex-1 sm:[&>*]:flex-none">
              <button v-if="o.downloadable" type="button" class="client-btn-alt"
                      :disabled="downloadingUrl === o.download_url" @click="downloadFile(o.download_url, o.product_name)">
                <mat-icon :icon="downloadingUrl === o.download_url ? 'fas fa-circle-notch fa-spin' : 'fa fa-download'" />{{ __('message.download') }}
                <span class="sr-only"> {{ o.product_name }}</span>
              </button>
              <RouterLink :to="`/my-order/${o.id}`" data-view-order class="client-btn">
                {{ __('message.co_view_order') }}<span class="sr-only"> {{ o.product_name }}</span>
              </RouterLink>
            </div>
          </li>
        </ul>
      </section>

      <!-- 3. Receipt -->
      <section class="client-panel-card" aria-labelledby="rec-h">
        <div class="flex flex-wrap items-center justify-between gap-3">
          <h2 id="rec-h" :class="[h2, '!mb-0']">{{ __('message.co_receipt') }}</h2>
          <button type="button" class="client-btn-alt client-btn-sm" :disabled="downloadingUrl === pdfUrl"
                  @click="downloadFile(pdfUrl, `${__('message.invoice')} #${invoice.number}`)">
            <mat-icon :icon="downloadingUrl === pdfUrl ? 'fas fa-circle-notch fa-spin' : 'fas fa-file-arrow-down'" />{{ __('message.co_download_invoice') }}
          </button>
        </div>
        <dl class="m-0 my-4 grid grid-cols-[repeat(auto-fit,minmax(130px,1fr))] gap-4 border-0 border-y border-solid border-rule-soft py-4">
          <div>
            <dt class="text-xs text-ink-3">{{ __('message.invoice_number') }}</dt>
            <dd class="m-0 mt-1 flex items-center gap-2 font-semibold text-ink-1">
              <RouterLink :to="`/my-invoice/${invoice.id}`" class="text-portal-header no-underline hover:underline">{{ invoice.number }}</RouterLink>
              <button type="button" class="flex size-6 cursor-pointer items-center justify-center rounded border-0 bg-transparent p-0 text-ink-3 hover:text-ink-1"
                      :aria-label="copied ? __('message.copied') : __('message.copy')"
                      v-tooltip="copied ? __('message.copied') : __('message.copy')" @click="copyNumber">
                <mat-icon :icon="copied ? 'fas fa-check text-state-ok' : 'far fa-copy'" />
              </button>
              <span class="sr-only" aria-live="polite">{{ copied ? __('message.copied') : '' }}</span>
            </dd>
          </div>
          <div><dt class="text-xs text-ink-3">{{ __('message.date') }}</dt><dd class="m-0 mt-1 font-semibold text-ink-1">{{ formatDate(invoice.date) }}</dd></div>
          <div v-if="paymentMethod"><dt class="text-xs text-ink-3">{{ __('message.payment-method') }}</dt><dd class="m-0 mt-1 font-semibold text-ink-1">{{ paymentMethod }}</dd></div>
        </dl>
        <div>
          <SummaryRow v-if="summary.subtotal_ex_tax !== undefined" :amount="symbol + summary.subtotal_ex_tax">
            {{ __('message.subtotal') }} <span v-if="toNumber(summary.tax_total) > 0 && summary.tax_label" class="text-xs text-ink-3">(ex. {{ summary.tax_label }})</span>
          </SummaryRow>
          <SummaryRow v-if="toNumber(summary.discount) > 0" kind="discount" :amount="`−${symbol}${summary.discount}`">
            {{ summary.coupon_code ? __('message.coupon') + ':' : __('message.discount') }} <strong v-if="summary.coupon_code">{{ summary.coupon_code }}</strong>
          </SummaryRow>
          <SummaryRow v-for="(t, i) in (summary.taxes || [])" :key="i" :amount="symbol + t.amount">{{ t.rate ? `${t.label} ${t.rate}%` : t.label }}</SummaryRow>
          <SummaryRow v-if="summary.processing_fee_rate" :amount="symbol + summary.processing_fee">{{ __('message.processing_fee') }} ({{ summary.processing_fee_rate }})</SummaryRow>
          <SummaryRow kind="total" :amount="symbol + invoice.grand_total">{{ __('message.co_total_paid') }}</SummaryRow>
        </div>
      </section>

      <!-- 4. Links -->
      <nav class="flex flex-wrap justify-center gap-x-8 gap-y-2" :aria-label="__('message.co_more_links')">
        <RouterLink v-for="l in LINKS" :key="l.to" :to="l.to" class="text-[13px] font-medium text-portal-header no-underline hover:underline">{{ __(l.label) }}</RouterLink>
      </nav>
    </div>
  </div>
</template>

<script setup>
import Skeleton from '@/pages/client/components/Skeleton.vue'
import { ref, onMounted } from 'vue'
import { useRoute } from 'vue-router'
import http, { parseErrorMessage } from '@/plugins/axios'
import { __ } from '@/plugins/i18n'
import { useDateTime } from '@/core/composables/useDateTime'
import { useDownload } from '@/core/composables/useDownload'
import { useBaseUrl } from '@/core/composables/useBaseUrl'
import ProductThumb from '../cart/components/ProductThumb.vue'
import SummaryRow from '../cart/components/SummaryRow.vue'
import StatusCard from '../cart/components/StatusCard.vue'

const { formatDate } = useDateTime()
const { downloadFile, downloadingUrl } = useDownload('payment-success-download')

const route = useRoute()
const invoiceId = route.query.invoice
const baseUrl = useBaseUrl()
const pdfUrl = `${baseUrl}/pdf?invoiceid=${invoiceId}`

const loading = ref(true)
const error = ref('')

const invoice = ref({})
const orders = ref([])
const paymentMethod = ref('')
const symbol = ref('')
const summary = ref({})

// Money comes formatted ("1,000.00"): strip separators before comparing.
const toNumber = v => Number.parseFloat(String(v).replaceAll(',', '')) || 0

const h2 = 'client-card-title'
const LINKS = [
  { to: '/my-orders', label: 'message.my_orders' },
  { to: '/my-invoices', label: 'message.my_invoices' },
  { to: '/store', label: 'message.co_continue_shopping' },
]

// Copy the invoice number (for support emails, accounts); the icon turns into a tick for 2s.
const copied = ref(false)
async function copyNumber() {
  try {
    await navigator.clipboard.writeText(String(invoice.value.number))
    copied.value = true
    setTimeout(() => { copied.value = false }, 2000)
  } catch {
    // Clipboard blocked (insecure origin / permissions): nothing to copy into, leave the icon as is.
  }
}

onMounted(async () => {
  if (!invoiceId) { loading.value = false; error.value = __('message.err_msg'); return }
  try {
    const { data } = await http.get(`/invoice/${invoiceId}/pay-success`)
    invoice.value = data.data.invoice
    orders.value = data.data.orders
    paymentMethod.value = data.data.payment_method
    symbol.value = data.data.invoice.currency_symbol
    summary.value = data.data.summary ?? {}
  } catch (e) {
    error.value = parseErrorMessage(e)
  } finally {
    loading.value = false
  }
})
</script>

<style scoped>
/* One short pop + the tick drawing itself, once */
@media (prefers-reduced-motion: no-preference) {
  .ok-tick { animation: ok-pop .45s cubic-bezier(.2, .9, .3, 1.3) both; }
  .ok-tick path { stroke-dasharray: 24; stroke-dashoffset: 24; animation: ok-draw .35s .3s ease-out forwards; }
}
@keyframes ok-pop { from { transform: scale(.5); opacity: 0; } to { transform: scale(1); opacity: 1; } }
@keyframes ok-draw { to { stroke-dashoffset: 0; } }
</style>
