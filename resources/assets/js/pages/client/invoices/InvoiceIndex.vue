<template>
  <div class="flex min-h-0 flex-1 flex-col">
    <alert componentName="my-invoices" />

    <PageHeader :title="__('message.my_invoices')" heading-id="invoices" />

    <!-- What's owed and what credit can pay it -->
    <div class="mb-4 grid shrink-0 gap-3 sm:grid-cols-2">
      <StatCard :to="{ query: { status: 'unpaid' } }" icon="fas fa-credit-card" :label="__('message.account_amount_due')"
                :value="amountDue || __('message.account_nothing_due')" :due="!!amountDue" :loading="summaryLoading"
                :hint="__('message.account_unpaid_count', { count: unpaidCount })" />
      <StatCard icon="fas fa-tag" :label="__('message.credits')" :value="creditBalance || '—'" :loading="creditLoading"
                :hint="__('message.credit_balance_history')" @click="showCreditModal = true" />
    </div>



    <!-- One card: status tabs on top, then the table: one toolbar, the filter box under it
         (search, Sort By, Filter | per page, pager) -->
    <div class="flex min-h-0 min-w-0 flex-1 flex-col overflow-hidden rounded-lg border border-solid border-rule-soft bg-surface">
        <div class="shrink-0 border-0 border-b border-solid border-rule-soft px-6 pt-4">
            <ListTabs class="!border-0" :tabs="tabs" :active="statusFilter" :label="__('message.status')"
                      :filtered="filters.activeCount.value > 0" @select="setStatus" @clear="filters.clear" />
        </div>
        <div id="my_invoices_table" class="dt-sticky-shell min-w-0 flex-1">
            <data-table :key="apiUrl" :url="apiUrl" :dataColumns="columns" :option="tableOptions"
                        scroll_to="invoices" alertComponentName="my-invoices" :top-pager="true"
                        @row-click="openInvoice">
                <template #afterSearch>
                    <FilterButton controls="invoices-filter" :open="filters.open.value" :count="filters.activeCount.value"
                              @click="filters.open.value = !filters.open.value" />
                </template>
                <template v-if="filters.open.value" #belowToolbar>
                    <FilterPanel id="invoices-filter" :open="filters.open.value" @apply="filters.apply" @reset="filters.reset">
                      <dynamic-select name="type" :label="__('message.type')" :elements="typeOptions" panel="client" multiple :searchable="false"
                                      :placeholder="__('message.account_all_types')"
                                      :value="pickMany(typeOptions, filters.draft.type)" :onChange="o => (filters.draft.type = joinIds(o))" />
                      <dynamic-select name="product" :label="__('message.product')" :elements="products" panel="client" multiple
                                      :placeholder="__('message.all_products')"
                                      :value="pickMany(products, filters.draft.product)" :onChange="o => (filters.draft.product = joinIds(o))" />
                      <dynamic-select name="order" :label="__('message.order')" :elements="orders" panel="client"
                                      :placeholder="__('message.all_orders')"
                                      :value="pick(orders, filters.draft.order)" :onChange="o => (filters.draft.order = o ? String(o.id) : '')" />
                      <date-time-picker name="invoice_date" :label="__('message.invoice_date_between')" type="date" range :required="false" clearable
                                        :value="dateRange(filters.draft.date_from, filters.draft.date_to)" outputFormat="YYYY-MM-DD"
                                        :onChange="v => ([filters.draft.date_from, filters.draft.date_to] = v?.[0] ? v : ['', ''])" />
                      <text-field name="amount_min" type="number" :label="__('message.amount_from')" from="filter"
                                  :value="filters.draft.amount_min" :onChange="v => (filters.draft.amount_min = v ?? '')" />
                      <text-field name="amount_max" type="number" :label="__('message.amount_to')" from="filter"
                                  :value="filters.draft.amount_max" :onChange="v => (filters.draft.amount_max = v ?? '')" />
                    </FilterPanel>
                </template>
            </data-table>
        </div>
    </div>

    <modal v-if="deleteTarget" :showModal="!!deleteTarget" :onClose="() => (deleteTarget = null)" :showCloseBtn="false">
      <template #title><h2 class="m-0 text-lg font-semibold text-ink-1">{{ __('message.delete_invoice') }}</h2></template>
      <template #fields>
        <alert componentName="my-invoices-delete" />
        <p class="m-0 text-sm text-ink-2">{{ __('message.delete_invoice_confirm', { number: deleteTarget?.number }) }}</p>
      </template>
      <template #controls>
        <button type="button" class="client-btn-alt" @click="deleteTarget = null">{{ __('message.cancel') }}</button>
        <button type="button" class="client-btn bg-state-bad border-state-bad" :disabled="deleteLoading" @click="doDelete">
          <mat-icon v-if="deleteLoading" icon="fas fa-circle-notch fa-spin" />{{ __('message.delete') }}
        </button>
      </template>
    </modal>

    <modal v-if="showCreditModal" :showModal="showCreditModal" :onClose="() => (showCreditModal = false)" :showCloseBtn="false">
      <template #title><h2 class="m-0 text-lg font-semibold text-ink-1">{{ __('message.credit_balance') }} {{ creditBalance }}</h2></template>
      <template #fields>
        <h3 class="m-0 mb-2 text-sm font-semibold text-ink-2">{{ __('message.credit_balance_history') }}</h3>
        <ul class="m-0 list-none divide-y divide-rule-soft rounded-lg border border-solid border-rule-soft p-0">
          <li v-if="!creditActivity.length" class="px-4 py-3 text-center text-sm text-ink-3">{{ __('message.no_records_found') }}</li>
          <li v-for="(item, i) in creditActivity" :key="i" class="px-4 py-3">
            <div class="text-xs text-ink-4">{{ formatDateTime(item.created_at) }}</div>
            <div class="text-sm text-ink-1">{{ item.text }}</div>
          </li>
        </ul>
      </template>
      <template #controls>
        <button type="button" class="client-btn-alt" @click="showCreditModal = false">{{ __('message.close') }}</button>
      </template>
    </modal>
  </div>
</template>

<script setup>
import StatCard from '@/pages/client/components/StatCard.vue'
import Skeleton from '@/pages/client/components/Skeleton.vue'
import { h, ref, computed, onMounted, onBeforeUnmount } from 'vue'
import InvoiceTypeLabel from './components/InvoiceTypeLabel.vue'
import RowActions from '@/themes/client/components/table/RowActions.vue'
import { Dropdown as VDropdown } from 'floating-vue'
import { openRow, clickableRow } from '@/themes/client/components/table/rowClick'
import PageHeader from '@/pages/client/components/PageHeader.vue'
import { RouterLink, useRouter, useRoute } from 'vue-router'
import { __ } from '@/plugins/i18n'
import { lang } from '@/themes/client/helpers/common.js'
import { useDateTime } from '@/core/composables/useDateTime'
import ListTabs from '@/pages/client/components/ListTabs.vue'
import FilterPanel from '@/pages/client/components/FilterPanel.vue'
import FilterButton from '@/pages/client/components/FilterButton.vue'
import { useListFilters, dateRange, pick } from '@/pages/client/components/useListFilters'
import { makeRequestAdapter } from '@/helpers/tableUtils'
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import { useDownload } from '@/core/composables/useDownload'
import { useBaseUrl } from '@/core/composables/useBaseUrl'

const COMPONENT = 'my-invoices'
const { formatDate, formatDateTime } = useDateTime()

const showCreditModal = ref(false)
const creditBalance   = ref('')
const creditActivity  = ref([])
const amountDue   = ref('')
const unpaidCount = ref(0)
const summaryLoading = ref(true)
const creditLoading  = ref(true)

onMounted(async () => {
  http.get('/client-dashboard-details').then((res) => {
    const d = res.data?.data ?? {}
    amountDue.value   = (d.amount_due ?? []).join(', ')
    unpaidCount.value = d.unpaid_invoices_count ?? 0
  }).catch(() => { /* the summary is optional */ }).finally(() => { summaryLoading.value = false })
  try {
    const res = await http.get('/get-credit-balance')
    const data = res.data?.data ?? res.data
    creditBalance.value  = data?.balance ?? ''
    creditActivity.value = data?.activity ?? []
  } catch (e) { errorHandler(e, COMPONENT) } finally { creditLoading.value = false }
})


const router = useRouter()
const route = useRoute()
const filters = useListFilters(['type', 'product', 'order', 'date_from', 'date_to', 'amount_min', 'amount_max'])
// Multi-select filters: comma-joined in the address (?type=purchase,renewal), sent to the API as type[]=…
const MULTI = ['type', 'product']
const pickMany = (options, ids) => (ids ? ids.split(',') : []).map(id => options.find(o => String(o.id) === id)).filter(Boolean)
const joinIds = selected => (selected ?? []).map(o => o.id).join(',')
// The panel's product and order lists come back with each page (only the client's own)
const products = ref([])
const orders   = ref([])
const counts   = ref({})
const typeOptions = ['purchase', 'renewal', 'upgrade_downgrade', 'agent_alteration', 'entitlement_purchase']
  .map(t => ({ id: t, name: __(`message.invoice_type_${t}`) }))
const tabs = computed(() => [
  { id: '', label: __('message.account_filter_all'), count: counts.value.all },
  { id: 'unpaid', label: __('message.account_filter_unpaid'), count: counts.value.unpaid },
  { id: 'partly', label: __('message.invoice_partly_paid'), count: counts.value.partly },
  { id: 'paid', label: __('message.account_filter_paid'), count: counts.value.paid },
])
// ?status= from the tabs; the dashboard's older ?status=pending link still works.
const statusFilter = computed(() => route.query.status || '')
function setStatus(id) {
  router.replace({ query: { ...route.query, status: id || undefined, page: undefined } })
}
const apiUrl = computed(() => {
  const q = new URLSearchParams()
  if (statusFilter.value) q.set('status', statusFilter.value)
  for (const [k, v] of Object.entries(filters.applied.value)) {
    if (!v) continue
    if (MULTI.includes(k)) v.split(',').forEach(id => q.append(`${k}[]`, id))
    else q.set(k, v)
  }
  const qs = q.toString()
  return qs ? `get-my-invoices?${qs}` : 'get-my-invoices'
})

const columns = ['number', 'product', 'type', 'date', 'grand_total', 'status', 'action']

const baseUrl = useBaseUrl()
const { downloadFile } = useDownload(COMPONENT)

const STATUS = {
  paid:   ['bg-green-700 text-white', 'account_filter_paid'],
  partly: ['bg-amber-50 text-amber-700', 'invoice_partly_paid'],
  unpaid: ['bg-red-50 text-red-700', 'account_filter_unpaid'],
  cancelled: ['bg-page text-ink-2', 'invoice_cancelled'],
  refunded: ['bg-page text-ink-2', 'invoice_refunded'],
  'partially refunded': ['bg-page text-ink-2', 'invoice_partly_refunded'],
}

// The order page for a product on the hover card (matched by order number)
const orderLink = (row, item) => {
  const order = row.orders?.find(o => String(o.number) === String(item.order))
  return order ? '/my-order/' + order.id : '/my-orders'
}
const payLink = invoiceId => ({ path: '/checkout', query: { invoice: invoiceId } })
const link = 'text-portal-header font-medium no-underline hover:underline'

// Row actions: Pay now as a labelled button when owed, the rest behind "⋯"; the row opens the invoice
const openInvoice = openRow(row => router.push('/my-invoice/' + row.id))
function actions(row) {
  return h(RowActions, {
    name: `${__('message.invoice')} #${row.number ?? ''}`,
    primary: row.show_pay ? { label: __('message.pay_now'), to: payLink(row.id) } : null,
    items: [
      { label: __('message.view'), icon: 'far fa-eye', to: '/my-invoice/' + row.id },
      { label: __('message.download_pdf'), icon: 'fas fa-download',
        onClick: () => downloadFile(`${baseUrl}/pdf?invoiceid=${row.id}`, `${__('message.invoice')} #${row.number ?? ''}`) },
      row.show_delete && { label: __('message.delete'), icon: 'fas fa-trash', danger: true, onClick: () => (deleteTarget.value = row) },
    ],
  })
}

// Product cell: the first product (+N); hover/tap opens a card with every product and its order
function productCell(row) {
  if (!row.items?.length) return '—'
  return h(VDropdown, { triggers: ['hover', 'click'], popperTriggers: ['hover'], delay: { show: 200, hide: 150 }, placement: 'right-start', distance: 8 }, {
    default: () => h('span', { class: 'line-clamp-2 cursor-default' }, [
      row.items[0].name,
      row.items.length > 1 && h('span', { class: 'text-ink-4' }, ` +${row.items.length - 1}`),
    ]),
    popper: () => h('div', { class: 'w-72 p-1' }, [
      h('div', { class: 'border-0 border-b border-solid border-rule-soft px-3 py-2 text-xs font-semibold text-ink-3' },
        __('message.invoice_products_on', { number: row.number })),
      h('ul', { class: 'm-0 list-none p-0' }, row.items.map((item, n) => h('li', { key: n, class: 'flex items-start gap-2.5 px-3 py-2' }, [
        h('span', { class: 'mt-0.5 text-ink-4', 'aria-hidden': 'true' }, h('i', { class: 'fas fa-box' })),
        h('span', { class: 'flex min-w-0 flex-col' }, [
          h('span', { class: 'text-sm text-ink-1' }, item.name),
          item.order
            ? h(RouterLink, { to: orderLink(row, item), class: 'text-xs ' + link, translate: 'no' }, () => `${__('message.order')} #${item.order}`)
            : h('span', { class: 'text-xs text-ink-4' }, __('message.invoice_no_order_yet')),
        ]),
      ]))),
      h(RouterLink, { to: '/my-invoice/' + row.id, class: 'block border-0 border-t border-solid border-rule-soft px-3 py-2 text-xs ' + link },
        () => __('message.view_invoice')),
    ]),
  })
}

const tableOptions = {
  headings: {
    number: __('message.invoice_no'),
    product: __('message.product'),
    type: __('message.type'),
    date: __('message.date'),
    grand_total: __('message.amount'),
    status: __('message.status'),
    action: __('message.actions'),
  },
  templates: {
    number: (_, row) => h(RouterLink, { to: '/my-invoice/' + row.id, class: link, translate: 'no' }, () => row.number || '—'),
    product: (_, row) => productCell(row),
    type: (_, row) => row.type
      ? h(InvoiceTypeLabel, { type: row.type })
      : '—',
    date: (_, row) => formatDate(row.date),
    status: (_, row) => {
      const [cls, key] = STATUS[row.refund_status ?? (row.status === 'Paid' ? 'paid' : row.status === 'Cancelled' ? 'cancelled' : (row.is_partly_paid ? 'partly' : 'unpaid'))]
      return h('span', { class: 'inline-flex items-center rounded-full px-2.5 py-1 text-[12px] font-semibold ' + cls }, __('message.' + key))
    },
    action: (_, row) => actions(row),
  },
  columnsClasses: { action: 'whitespace-nowrap' },
  rowClassCallback: clickableRow,
  sortable: ['number', 'date', 'grand_total'],
  filterable: true,
  texts: { filter: '', limit: '' },
  pagination: { chunk: 5, nav: 'fixed', edge: true },
  requestAdapter: makeRequestAdapter('date'),
  responseAdapter({ data }) {
    const res = data.data
    counts.value   = res.counts ?? {}
    products.value = res.products ?? []
    orders.value   = res.orders ?? []
    return { data: res.data, count: res.total }
  },
  orderBy: { column: 'date', ascending: false },
}

const deleteTarget  = ref(null)
const deleteLoading = ref(false)

async function doDelete() {
  if (!deleteTarget.value) return
  deleteLoading.value = true
  try {
    const res = await http.delete(`/my-invoice/${deleteTarget.value.id}`)
    successHandler(res, COMPONENT)
    deleteTarget.value = null
    globalThis.emitter.emit('refreshData')
  } catch (e) { errorHandler(e, 'my-invoices-delete') }
  finally { deleteLoading.value = false }
}
</script>
