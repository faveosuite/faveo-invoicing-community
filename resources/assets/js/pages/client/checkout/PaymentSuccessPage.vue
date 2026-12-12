<template>
  <div class="main shop pb-4">
    <div class="container pt-4 pb-5">
      <div v-if="loading" class="row justify-content-center py-3"><loader /></div>
      <div v-else-if="error" class="text-center py-6">
        <i class="fas fa-triangle-exclamation fa-3x text-color-grey-lighten mb-3 d-block" aria-hidden="true"></i>
        <p class="text-color-grey mb-0">{{ error }}</p>
        <RouterLink to="/my-invoices" class="btn btn-light mt-3">{{ __('message.back_to_invoices') }}</RouterLink>
      </div>

      <div v-else class="ok-page">
        <!-- 1. Confirmation -->
        <header class="ok-hero">
          <span class="ok-tick" aria-hidden="true">
            <svg viewBox="0 0 24 24" width="32" height="32" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5" /></svg>
          </span>
          <h1 class="ok-title">{{ __('message.co_paid_title') }}</h1>
          <p class="ok-lede" role="status">
            {{ paymentMethod
              ? __('message.co_paid_line', { amount: symbol + invoice.grand_total, method: paymentMethod, date: formatDate(invoice.date) })
              : __('message.co_paid_line_plain', { amount: symbol + invoice.grand_total, date: formatDate(invoice.date) }) }}
          </p>
        </header>

        <Alert componentName="payment-success-download" />

        <!-- 2. What's next: one card per product, the order page holds the licence + installs -->
        <section aria-labelledby="next-h">
          <h2 id="next-h" class="ok-h2">{{ __('message.co_whats_next') }}</h2>
          <ul class="list-unstyled mb-0">
            <li v-for="o in orders" :key="o.number" class="ok-card ok-order">
              <span class="co-thumb ok-thumb" aria-hidden="true">
                <img v-if="o.image" :src="o.image" alt="" width="56" height="56" />
                <i v-else class="fas fa-box"></i>
              </span>
              <div class="flex-grow-1 min-w-0">
                <div class="fw-semibold text-color-dark text-break">{{ o.product_name }}<template v-if="o.qty > 1"> × {{ o.qty }}</template></div>
                <div class="co-note">{{ __('message.order_number') }} {{ o.number }}</div>
                <div class="co-note">{{ __('message.co_next_hint') }}</div>
              </div>
              <div class="ok-order-actions">
                <button v-if="o.downloadable" type="button" class="btn btn-outline-primary text-nowrap"
                        :disabled="downloadingUrl === o.download_url" @click="downloadFile(o.download_url, o.product_name)">
                  <i :class="downloadingUrl === o.download_url ? 'fas fa-circle-notch fa-spin' : 'fa fa-download'" class="me-1" aria-hidden="true"></i>{{ __('message.download') }}
                  <span class="visually-hidden"> {{ o.product_name }}</span>
                </button>
                <RouterLink :to="`/my-order/${o.id}`" class="btn btn-primary text-nowrap">
                  {{ __('message.co_view_order') }}<span class="visually-hidden"> {{ o.product_name }}</span>
                </RouterLink>
              </div>
            </li>
          </ul>
        </section>

        <!-- 3. Receipt -->
        <section class="ok-card" aria-labelledby="rec-h">
          <div class="ok-card-head">
            <h2 id="rec-h" class="ok-h2 mb-0">{{ __('message.co_receipt') }}</h2>
            <button type="button" class="btn btn-light text-nowrap" :disabled="downloadingUrl === pdfUrl"
                    @click="downloadFile(pdfUrl, `${__('message.invoice')} #${invoice.number}`)">
              <i :class="downloadingUrl === pdfUrl ? 'fas fa-spinner fa-spin' : 'fas fa-file-arrow-down'" class="me-2" aria-hidden="true"></i>{{ __('message.co_download_invoice') }}
            </button>
          </div>
          <dl class="ok-facts">
            <div>
              <dt>{{ __('message.invoice_number') }}</dt>
              <dd class="d-flex align-items-center gap-2">
                <RouterLink :to="`/my-invoice/${invoice.id}`" class="co-link">{{ invoice.number }}</RouterLink>
                <button type="button" class="btn btn-sm border-0 p-0 text-color-grey" :aria-label="copied ? __('message.copied') : __('message.copy')"
                        v-tooltip="copied ? __('message.copied') : __('message.copy')" @click="copyNumber">
                  <i :class="copied ? 'fas fa-check text-success' : 'far fa-copy'" aria-hidden="true"></i>
                </button>
                <span class="visually-hidden" aria-live="polite">{{ copied ? __('message.copied') : '' }}</span>
              </dd>
            </div>
            <div><dt>{{ __('message.date') }}</dt><dd>{{ formatDate(invoice.date) }}</dd></div>
            <div v-if="paymentMethod"><dt>{{ __('message.payment-method') }}</dt><dd>{{ paymentMethod }}</dd></div>
          </dl>
          <div class="ok-totals">
            <div v-if="summary.subtotal_ex_tax !== undefined" class="co-row">
              <span>{{ __('message.subtotal') }} <span v-if="toNumber(summary.tax_total) > 0 && summary.tax_label" class="co-note">(ex. {{ summary.tax_label }})</span></span>
              <span class="co-amt">{{ symbol }}{{ summary.subtotal_ex_tax }}</span>
            </div>
            <div v-if="toNumber(summary.discount) > 0" class="co-row is-discount">
              <span>{{ summary.coupon_code ? __('message.coupon') + ':' : __('message.discount') }} <strong v-if="summary.coupon_code">{{ summary.coupon_code }}</strong></span>
              <span class="co-amt">−{{ symbol }}{{ summary.discount }}</span>
            </div>
            <div v-for="(t, i) in (summary.taxes || [])" :key="i" class="co-row">
              <span>{{ t.rate ? `${t.label} ${t.rate}%` : t.label }}</span>
              <span class="co-amt">{{ symbol }}{{ t.amount }}</span>
            </div>
            <div v-if="summary.processing_fee_rate" class="co-row">
              <span>{{ __('message.processing_fee') }} ({{ summary.processing_fee_rate }})</span>
              <span class="co-amt">{{ symbol }}{{ summary.processing_fee }}</span>
            </div>
            <div class="co-row is-total">
              <span>{{ __('message.co_total_paid') }}</span>
              <span class="co-amt">{{ symbol }}{{ invoice.grand_total }}</span>
            </div>
          </div>
        </section>

        <!-- 4. Links -->
        <nav class="ok-links" :aria-label="__('message.co_more_links')">
          <RouterLink to="/my-orders" class="co-link">{{ __('message.my_orders') }}</RouterLink>
          <RouterLink to="/my-invoices" class="co-link">{{ __('message.my_invoices') }}</RouterLink>
          <RouterLink to="/store" class="co-link">{{ __('message.co_continue_shopping') }}</RouterLink>
        </nav>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, onMounted } from 'vue'
import { useRoute } from 'vue-router'
import http, { parseErrorMessage } from '@/plugins/axios'
import { __ } from '@/plugins/i18n'
import { useDateTime } from '@/core/composables/useDateTime'
import { useDownload } from '@/core/composables/useDownload'
import { useBaseUrl } from '@/core/composables/useBaseUrl'
import Alert from '@/components/Reusable/Alert.vue'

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
const toNumber = v => parseFloat(String(v).replace(/,/g, '')) || 0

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
.min-w-0 { min-width: 0; }
.ok-page { max-width: 760px; margin: 0 auto; }

.ok-hero { text-align: center; margin-bottom: 2.5rem; }
.ok-tick { display: inline-flex; align-items: center; justify-content: center; width: 72px; height: 72px; border-radius: 50%;
  background: var(--c-success); color: #fff; box-shadow: 0 0 0 10px var(--c-success-soft); }
/* One short pop + the tick drawing itself, once */
@media (prefers-reduced-motion: no-preference) {
  .ok-tick { animation: ok-pop .45s cubic-bezier(.2, .9, .3, 1.3) both; }
  .ok-tick path { stroke-dasharray: 24; stroke-dashoffset: 24; animation: ok-draw .35s .3s ease-out forwards; }
}
@keyframes ok-pop { from { transform: scale(.5); opacity: 0; } to { transform: scale(1); opacity: 1; } }
@keyframes ok-draw { to { stroke-dashoffset: 0; } }
.ok-title { margin: 1.5rem 0 .5rem; font-size: 1.75rem; font-weight: 700; line-height: 1.25; color: var(--c-ink); text-wrap: balance; }
.ok-lede { margin: 0; font-size: 1rem; color: var(--c-text); text-wrap: pretty; }

.ok-h2 { margin: 0 0 1rem; font-size: 1.125rem; font-weight: 700; color: var(--c-ink); }
.ok-card { background: #fff; border: 1px solid var(--c-line); border-radius: 14px; padding: 1.25rem 1.5rem; box-shadow: 0 1px 3px rgba(16, 24, 40, .06); }
.ok-card + .ok-card, ul + .ok-card, section + section { margin-top: 1.5rem; }
.ok-order { display: flex; align-items: center; gap: 1rem; }
.ok-order + .ok-order { margin-top: .75rem; }
.ok-thumb { border-radius: 10px; }
.ok-order-actions { display: flex; gap: .5rem; flex: none; }

.ok-card-head { display: flex; align-items: center; justify-content: space-between; gap: 1rem; flex-wrap: wrap; }
.ok-facts { display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 1rem; margin: 1.25rem 0; padding: 1rem 0; border-top: 1px solid var(--c-line); border-bottom: 1px solid var(--c-line); }
.ok-facts dt { font-size: .8125rem; font-weight: 400; color: var(--c-muted); }
.ok-facts dd { margin: .25rem 0 0; font-weight: 600; color: var(--c-ink); }

.ok-links { display: flex; justify-content: center; flex-wrap: wrap; gap: .5rem 2rem; margin-top: 2rem; }

@media (max-width: 575px) {
  .ok-order { flex-wrap: wrap; }
  .ok-order > .min-w-0 { flex-basis: 0; }
  .ok-order-actions { flex-basis: 100%; }
  .ok-order-actions > * { flex: 1; }
}
</style>
