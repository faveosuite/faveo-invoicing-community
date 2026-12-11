<template>
  <div class="d-flex flex-column gap-4">
    <!-- What's owed and what credit can pay it -->
    <div class="account-stats account-stats-2">
      <RouterLink :to="{ query: { status: 'unpaid' } }" class="account-stat">
        <span class="account-stat-label"><i class="fas fa-file-invoice-dollar" aria-hidden="true"></i>{{ __('message.account_amount_due') }}</span>
        <span class="account-stat-value" :class="{ 'is-due': amountDue }">{{ amountDue || __('message.account_nothing_due') }}</span>
        <span class="account-stat-hint">{{ __('message.account_unpaid_count', { count: unpaidCount }) }}</span>
      </RouterLink>
      <button type="button" class="account-stat text-start" @click="showCreditModal = true">
        <span class="account-stat-label"><i class="fas fa-wallet" aria-hidden="true"></i>{{ __('message.credits') }}</span>
        <span class="account-stat-value">{{ creditBalance || '—' }}</span>
        <span class="account-stat-hint">{{ __('message.credit_balance_history') }}</span>
      </button>
    </div>

    <section class="order-panel">
      <!-- Status tabs, with counts -->
      <ListTabs :tabs="tabs" :active="statusFilter" :label="__('message.status')" :filtered="filters.activeCount.value > 0"
                @select="setStatus" @clear="filters.clear" />
      <div class="order-panel-body">
        <DataTable :key="apiUrl" :url="apiUrl" :dataColumns="columns" :option="tableOptions" @data="onData">
          <template #table-tools>
            <FilterButton controls="invoices-filter" :open="filters.open.value" :count="filters.activeCount.value" @click="filters.open.value = !filters.open.value" />
          </template>
          <template #below-toolbar>
            <FilterPanel id="invoices-filter" :open="filters.open.value" @apply="filters.apply" @reset="filters.reset">
              <DynamicSelect name="type" :label="__('message.type')" :elements="typeOptions" :searchable="false"
                             :placeholder="__('message.account_all_types')"
                             :value="pick(typeOptions, filters.draft.type)" :onChange="o => (filters.draft.type = o?.id ?? '')" />
              <DynamicSelect name="product" :label="__('message.product')" :elements="products"
                             :placeholder="__('message.all_products')"
                             :value="pick(products, filters.draft.product)" :onChange="o => (filters.draft.product = o ? String(o.id) : '')" />
              <DynamicSelect name="order" :label="__('message.order')" :elements="orders"
                             :placeholder="__('message.all_orders')"
                             :value="pick(orders, filters.draft.order)" :onChange="o => (filters.draft.order = o ? String(o.id) : '')" />
              <DatePicker name="invoice_date" :label="__('message.invoice_date_between')" range
                          :value="dateRange(filters.draft.date_from, filters.draft.date_to)"
                          :onChange="v => ([filters.draft.date_from, filters.draft.date_to] = v?.[0] ? v : ['', ''])" />
              <TextField name="amount_min" type="number" inputmode="decimal" :label="__('message.amount_from')"
                         :value="filters.draft.amount_min" :onChange="v => (filters.draft.amount_min = v ?? '')" />
              <TextField name="amount_max" type="number" inputmode="decimal" :label="__('message.amount_to')"
                         :value="filters.draft.amount_max" :onChange="v => (filters.draft.amount_max = v ?? '')" />
            </FilterPanel>
          </template>
          <!-- One fact per column, all stored data: the number (the link), the product names as
               saved on the invoice, and its type label (the same one the admin list shows) -->
          <template #number="{ row }">
            <RouterLink :to="'/my-invoice/' + row.id" class="account-row-title" translate="no">{{ row.number || '—' }}</RouterLink>
          </template>
          <template #product="{ row }">
            <!-- Hover (tap on touch) opens a card: every product with its order -->
            <VDropdown v-if="row.items?.length" :triggers="['hover', 'click']" :popper-triggers="['hover']" :delay="{ show: 200, hide: 150 }" placement="right-start" :distance="8">
              <span class="line-clamp-2 inv-items-trigger">{{ row.items[0].name }}<span v-if="row.items.length > 1" class="text-muted"> +{{ row.items.length - 1 }}</span></span>
              <template #popper>
                <div class="inv-card">
                  <div class="inv-card-head">{{ __('message.invoice_products_on', { number: row.number }) }}</div>
                  <ul class="inv-card-list">
                    <li v-for="(item, n) in row.items" :key="n">
                      <span class="inv-card-icon" aria-hidden="true"><i class="fas fa-box"></i></span>
                      <span class="min-w-0">
                        <span class="inv-card-name">{{ item.name }}</span>
                        <RouterLink v-if="item.order" :to="orderLink(row, item)" class="inv-card-meta" translate="no">{{ __('message.order') }} #{{ item.order }}</RouterLink>
                        <span v-else class="inv-card-meta text-muted">{{ __('message.invoice_no_order_yet') }}</span>
                      </span>
                    </li>
                  </ul>
                  <RouterLink :to="'/my-invoice/' + row.id" class="inv-card-foot">{{ __('message.view_invoice') }}<i class="fas fa-arrow-right ms-2" aria-hidden="true"></i></RouterLink>
                </div>
              </template>
            </VDropdown>
            <template v-else>—</template>
          </template>
          <template #type="{ row }"><span v-if="row.type" class="order-type" :class="`order-type-${row.type}`">{{ __(`message.invoice_type_${row.type}`) }}</span></template>
          <template #date="{ row }">{{ formatDate(row.date) }}</template>
          <template #status="{ row }">
            <span class="order-pill" :class="row.status === 'Paid' ? 'order-pill-good' : 'order-pill-warn'"><span class="order-dot"></span>{{ row.status === 'Paid' ? __('message.account_filter_paid') : (row.is_partly_paid ? __('message.invoice_partly_paid') : __('message.account_filter_unpaid')) }}</span>
          </template>
          <template #action="{ row }">
            <!-- Every action, Pay now first, in ⋯ (frees the width the Product column needs) -->
            <div class="account-actions">
              <RowMenu :items="menuItems(row)" :label="`${__('message.actions')}: ${row.number}`" />
            </div>
          </template>
        </DataTable>
      </div>
    </section>

    <AppModal
        :showModal="!!deleteTarget"
        :onClose="() => deleteTarget = null"
        :showCloseBtn="false"
    >
        <template #title>
            <h2 class="modal-title h5 fw-bold">{{ __('message.delete_invoice') }}</h2>
        </template>
        <template #fields>
            <AppAlert componentName="my-invoices" />
            <p class="mb-0">{{ __('message.delete_invoice_confirm', { number: deleteTarget?.number }) }}</p>
        </template>
        <template #controls>
            <action-button action="cancel" @click="deleteTarget = null" />
            <action-button action="delete" :loading="deleteLoading" @click="doDelete" />
        </template>
    </AppModal>

    <AppModal
        :showModal="showCreditModal"
        :onClose="() => showCreditModal = false"
        :showCloseBtn="false"
    >
        <template #title>
            <h2 class="modal-title h5 fw-bold">{{ __('message.credit_balance') }} {{ creditBalance }}</h2>
        </template>
        <template #fields>
            <h3 class="h6">{{ __('message.credit_balance_history') }}</h3>
            <ul class="list-group mt-2">
                <li v-if="!creditActivity.length" class="list-group-item text-center">
                    {{ __('message.no_records_found') }}
                </li>
                <li v-for="(item, i) in creditActivity" :key="i" class="list-group-item">
                    <div class="text-muted small">{{ formatDateTime(item.created_at) }}</div>
                    <div>{{ item.text }}</div>
                </li>
            </ul>
        </template>
        <template #controls>
            <action-button action="close" @click="showCreditModal = false" />
        </template>
    </AppModal>

  </div>
</template>

<script setup>
import { reactive, ref, computed, onMounted } from 'vue'
import { RouterLink, useRouter, useRoute } from 'vue-router'
import { __ } from '@/plugins/i18n'
import { useDateTime } from '@/core/composables/useDateTime'
import RowMenu from '@/pages/client/orders/components/RowMenu.vue'
import ListTabs from '@/pages/client/components/ListTabs.vue'
import FilterPanel from '@/pages/client/components/FilterPanel.vue'
import FilterButton from '@/pages/client/components/FilterButton.vue'
import { useListFilters, dateRange, pick } from '@/pages/client/components/useListFilters'
import TextField from '@/components/Reusable/FormField/TextField.vue'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'
import DatePicker from '@/components/Reusable/FormField/DatePicker.vue'
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import { useDownload } from '@/core/composables/useDownload'
import { useBaseUrl } from '@/core/composables/useBaseUrl'

const { formatDate, formatDateTime } = useDateTime()

const showCreditModal = ref(false)
const creditBalance    = ref('')
const creditActivity   = ref([])

const amountDue   = ref('')
const unpaidCount = ref(0)
onMounted(async () => {
  http.get('/client-dashboard-details').then((res) => {
    const d = res.data?.data ?? {}
    amountDue.value   = (d.amount_due ?? []).join(', ')
    unpaidCount.value = d.unpaid_invoices_count ?? 0
  }).catch(() => { /* the summary is optional */ })
  try {
    const res = await http.get('/get-credit-balance')
    const data = res.data?.data ?? res.data
    creditBalance.value  = data?.balance ?? ''
    creditActivity.value = data?.activity ?? []
  } catch (e) { errorHandler(e, 'my-invoices') }
})

const router = useRouter()
const route = useRoute()
const filters = useListFilters(['type', 'product', 'order', 'date_from', 'date_to', 'amount_min', 'amount_max'])
// The panel's product and order lists come back with each page (only the client's own)
const products = ref([])
const orders   = ref([])
function onData(res) {
  counts.value   = res.counts ?? {}
  products.value = res.products ?? []
  orders.value   = res.orders ?? []
}
const typeOptions = ['purchase', 'renewal', 'upgrade_downgrade', 'agent_alteration', 'entitlement_purchase']
  .map(t => ({ id: t, name: __(`message.invoice_type_${t}`) }))
const counts  = ref({})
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
  for (const [k, v] of Object.entries(filters.applied.value)) if (v) q.set(k, v)
  return q.size ? `/get-my-invoices?${q}` : '/get-my-invoices'
})

const columns = ['number', 'product', 'type', 'date', 'grand_total', 'status', 'action']

// The order page for a product on the hover card (matched by order number)
const orderLink = (row, item) => {
  const order = row.orders?.find(o => String(o.number) === String(item.order))
  return order ? '/my-order/' + order.id : '/my-orders'
}

const tableOptions = reactive({
  headings: {
    number: () => __('message.invoice_no'),
    product: () => __('message.product'),
    type: () => __('message.type'),
    date: () => __('message.date'),
    grand_total: () => __('message.amount'),
    status: () => __('message.status'),
    action: () => '',
  },
  columnsClasses: { number: 'col-number', type: 'col-type', date: 'col-date', grand_total: 'col-amount', status: 'col-status', action: 'col-menu' },
  sortable: ['number', 'date', 'grand_total'],
  perPageValues: [10],
  filterable: true,
  liveSearch: true,
  toolbarPager: true,
  syncUrl: true,
  searchPlaceholder: __('message.search_invoices'),
  skin: 'table',
})


const baseUrl = useBaseUrl()
const { downloadFile } = useDownload('my-invoices')

// Every action the row allows, for its ⋯ menu.
function menuItems(row) {
  return [
    row.show_pay && { label: __('message.pay_now'), icon: 'fas fa-credit-card', to: payLink(row.id) },
    { label: __('message.view'), icon: 'far fa-eye', to: '/my-invoice/' + row.id },
    { label: __('message.download_pdf'), icon: 'fas fa-download',
      action: () => downloadFile(`${baseUrl}/pdf?invoiceid=${row.id}`, `${__('message.invoice')} #${row.number ?? ''}`) },
    row.show_delete && { label: __('message.delete'), icon: 'fas fa-trash', action: () => confirmDelete(row), danger: true },
  ].filter(Boolean)
}

const payLink = invoiceId => ({ path: '/checkout', query: { invoice: invoiceId } })

const deleteTarget   = ref(null)
const deleteLoading  = ref(false)
const COMPONENT      = 'my-invoices'

function confirmDelete(row) {
  deleteTarget.value = row
}

async function doDelete() {
  if (!deleteTarget.value) return
  deleteLoading.value = true
  try {
    const res = await http.delete(`/my-invoice/${deleteTarget.value.id}`)
    successHandler(res, COMPONENT)
    deleteTarget.value = null
    globalThis.emitter?.emit('refreshData')
  } catch (e) { errorHandler(e, COMPONENT) }
  finally { deleteLoading.value = false }
}
</script>
