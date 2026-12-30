<template>
  <div ref="rootEl" class="datatable">

    <!-- Top toolbar: perpage at start + search/tools at end on the same line -->
    <div
        v-if="showPerPage || isFilterable || $slots['table-tools'] || $slots['bulk-actions'] || toolbarPager"
        class="datatable-header d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3"
    >
      <div v-if="showPerPage" class="d-flex align-items-center gap-2">
        <div class="VueTables__limit-field">
          <select
              class="form-control"
              name="per_page"
              :aria-label="__('message.rows_per_page')"
              :value="perPage"
              @change="onPerPageChange"
          >
            <option v-for="val in perPageValues" :key="val" :value="val">
              {{ val }}
            </option>
          </select>
        </div>
      </div>

      <div
          v-if="isFilterable || $slots['table-tools'] || $slots['bulk-actions'] || toolbarPager"
          class="d-flex flex-wrap align-items-center gap-2 ms-auto"
          :class="{ 'flex-grow-1': toolbarPager }"
      >
        <slot name="bulk-actions" />
        <!-- option.liveSearch: searches as you type, with a search icon and a clear button -->
        <div v-if="isFilterable && liveSearch" class="datatable-search">
          <i class="fas fa-magnifying-glass" aria-hidden="true"></i>
          <input
              ref="searchInput"
              type="search"
              name="table_search"
              autocomplete="off"
              spellcheck="false"
              class="form-control globe-search"
              v-model="searchStr"
              @keyup.enter="onSearch"
              :placeholder="option.searchPlaceholder || __('message.search_placeholder')"
              :aria-label="option.searchPlaceholder || __('message.search_placeholder')"
          />
          <button v-if="searchStr" type="button" class="datatable-search-clear" :aria-label="__('message.clear')" @click="clearSearch">
            <i class="fas fa-xmark" aria-hidden="true"></i>
          </button>
        </div>
        <input
            v-else-if="isFilterable"
            type="search"
            name="table_search"
            autocomplete="off"
            spellcheck="false"
            :aria-label="option.searchPlaceholder || __('message.search_placeholder')"
            class="form-control globe-search"
            v-model="searchStr"
            @keyup.enter="onSearch"
            :placeholder="option.searchPlaceholder || __('message.search_placeholder')"
        />
        <!-- option.toolbarPager: the page's tools, then "11 - 20 of 34" and ‹ ›, pushed to the far end -->
        <div v-if="toolbarPager" class="d-flex align-items-center gap-2 ms-auto">
          <slot name="table-tools" />
          <template v-if="total > 0">
            <span class="dt-range" aria-live="polite">{{ __('message.range_of_total', { start: from, end: to, count: total }) }}</span>
            <Pagination compact :currentPage="currentPage" :totalPages="lastPage" @change="onPageChange" />
          </template>
        </div>
        <slot v-else name="table-tools" />
      </div>
    </div>

    <!-- Room under the toolbar for a page's own panel (e.g. a filter panel) -->
    <slot name="below-toolbar" />

    <v-server-table
        :url="url"
        :columns="dataColumns"
        :options="computedOptions"
        ref="tableRef"
        @loaded="onLoaded"
        @sorted="onSorted"
    >
      <template v-for="(_, slotName) in $slots" :key="slotName" v-slot:[slotName]="slotData">
        <slot :name="slotName" v-bind="slotData ?? {}" />
      </template>
    </v-server-table>

    <div v-if="!toolbarPager" class="pagination-container d-flex justify-content-between align-items-center flex-wrap gap-2">
      <div v-if="!isLoading" aria-live="polite">
        <template v-if="total === 1">{{ __('message.one_record') }}</template>
        <template v-else-if="total !== null && total <= perPage">{{ __('message.x_records', { count: total }) }}</template>
        <template v-else-if="total !== null">{{ __('message.datatable_info').replace('_START_', from).replace('_END_', to).replace('_TOTAL_', total) }}</template>
      </div>
      <Pagination
          v-if="!isLoading"
          :currentPage="currentPage"
          :totalPages="lastPage"
          @change="onPageChange"
      />
    </div>
  </div>
</template>

<script setup>
import { computed, ref, watch, onMounted, onBeforeUnmount, nextTick } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import http from '@/plugins/axios'
import { __ } from '@/plugins/i18n'
import Pagination from '@/components/Reusable/Pagination.vue'
import { makeRequestAdapter } from '@/helpers/tableUtils'

// 'data': the page's response body after each load, for pages that send extras (e.g. tab counts)
const emit = defineEmits(['data'])

const props = defineProps({
  url: { type: String, required: true },
  dataColumns: { type: Array, required: true },
  option: { type: Object, default: () => ({}) },
})

const tableRef     = ref(null)
const isLoading    = ref(true)
const searchStr    = ref('')
const currentPage  = ref(1)
const lastPage     = ref(1)
const total        = ref(null)
const from         = ref(null)
const to           = ref(null)
const perPage      = ref(props.option?.perPage ?? 10)

// option.syncUrl: the search (?q=) and page (?page=) live in the URL, so a reload or a shared
// link opens the same view. Opt-in, so pages with their own query params aren't affected.
const syncUrl     = !!props.option?.syncUrl
const route       = syncUrl ? useRoute() : null
const router      = syncUrl ? useRouter() : null
const appliedText = ref(syncUrl ? String(route?.query?.q ?? '') : '')
if (syncUrl) searchStr.value = appliedText.value

const perPageValues = computed(() => props.option?.perPageValues ?? [10, 25, 50, 100])
// Only worth showing when a bigger page would show more rows: with total ≤ the smallest
// option every choice renders the same. Hidden until the first load reports a total —
// appearing late on big tables beats flashing then vanishing on every small one.
const showPerPage   = computed(() =>
  (perPageValues.value.length > 1 || (props.option?.alwaysShowPerPageSelect ?? false))
  && !props.option?.pagination?.virtual
  && total.value !== null && total.value > Math.min(...perPageValues.value)
)

const isFilterable = computed(() => props.option.filterable ?? false)
const liveSearch   = !!props.option?.liveSearch
const toolbarPager = !!props.option?.toolbarPager

let searchTimer = null
if (liveSearch) {
  watch(searchStr, (q) => {
    clearTimeout(searchTimer)
    if (q.trim() !== appliedText.value.trim()) searchTimer = setTimeout(onSearch, 350)
  })
}

function onPerPageChange(event) {
  const newLimit = parseInt(event.target.value)
  perPage.value = newLimit
  tableRef.value?.setLimit(newLimit)
}

const searchInput = ref(null)
// Clearing removes the × button, so put focus back in the box instead of losing it
function clearSearch() {
  searchStr.value = ''
  onSearch()
  searchInput.value?.focus()
}

function onSearch() {
  clearTimeout(searchTimer)
  appliedText.value = searchStr.value
  tableRef.value?.setFilter(searchStr.value)
}

// Sort lives in the URL too (?sort=column&dir=asc|desc) when syncUrl is on
const sortState = ref(syncUrl && route?.query?.sort
  ? { column: String(route.query.sort), ascending: route.query.dir !== 'desc' }
  : null)

if (syncUrl) {
  watch([appliedText, currentPage, sortState], ([q, page, sort]) => {
    let dir
    if (sort) dir = sort.ascending ? 'asc' : 'desc'
    router?.replace({ query: {
      ...route?.query,
      q: q.trim() || undefined,
      page: page > 1 ? page : undefined,
      sort: sort?.column || undefined,
      dir,
    } })
  })
}

function onSorted(order) {
  sortState.value = order?.column ? { column: order.column, ascending: !!order.ascending } : null
  nextTick(markSortableHeadings)
}

// Cells aren't Tab stops (tabbable: false). Sortable headings stay reachable by keyboard
// (Enter sorts) and say how they're sorted. The table re-renders its headings with
// tabindex=-1, so a watcher puts the 0 back whenever that happens.
const rootEl = ref(null)
let headingObserver = null
function markSortableHeadings() {
  const el = rootEl.value
  if (!el) return
  const sortedDirection = tableRef.value?.orderBy?.ascending ? 'ascending' : 'descending'
  el.querySelectorAll('th.VueTables__sortable').forEach((th) => {
    if (th.tabIndex !== 0) th.tabIndex = 0
    const sorted = th.className.includes('-sorted-')
    const sort = sorted ? sortedDirection : 'none'
    if (th.getAttribute('aria-sort') !== sort) th.setAttribute('aria-sort', sort)
  })
  if (!headingObserver && typeof MutationObserver !== 'undefined') {
    headingObserver = new MutationObserver(markSortableHeadings)
    headingObserver.observe(el, { subtree: true, attributes: true, attributeFilter: ['tabindex', 'class'] })
  }
}

function onLoaded() {
  isLoading.value = false
  nextTick(markSortableHeadings)
}

function onPageChange(page) {
  tableRef.value?.setPage(page)
}

function defaultResponseAdapter(response) {
  // requestFunction's catch returns undefined on HTTP errors — handle that
  // safely so pagination doesn't end up with NaN (→ "Invalid array length").
  const res          = response?.data?.data
  const pp           = parseInt(res?.per_page) || 10
  perPage.value      = pp
  total.value        = res?.total        ?? null
  from.value         = res?.from         ?? null
  to.value           = res?.to           ?? 0
  currentPage.value  = res?.current_page ?? 1
  lastPage.value     = res?.last_page    ?? 1
  isLoading.value    = false
  if (res) emit('data', res)
  return {
    data: res?.data ?? [],
    count: res?.total ?? 0,
  }
}

const tableData = computed(() => tableRef.value?.data ?? [])

onMounted(() => {
  if (globalThis.emitter) globalThis.emitter.on('refreshData', () => tableRef.value?.refresh())
  // Open on the search from the URL (the page comes in through initialPage)
  if (syncUrl && appliedText.value) {
    tableRef.value?.setFilter(appliedText.value) // goes back to page 1, so restore the page after
    if (Number(route?.query?.page) > 1) tableRef.value?.setPage(Number(route.query.page))
  }
})
onBeforeUnmount(() => {
  headingObserver?.disconnect()
  if (globalThis.emitter) globalThis.emitter.off('refreshData')
})
defineExpose({
  currentPage,
  lastPage,
  paginate: onPageChange,
  total,
  from,
  to,
  perPage,
  isLoading,
  tableData,
  refresh: () => tableRef.value?.refresh(),
  onPerPageChange,
  // Pre-fills the search box and filters the table (e.g. from a link's ?search=).
  search: (text) => {
    searchStr.value = String(text ?? '')
    onSearch()
  },
  setLimit: (limit) => {
    perPage.value = limit
    tableRef.value?.setLimit(limit)
  },
})

const computedOptions = computed(() => ({
  perPage: props.option?.perPage ?? 10,
  perPageValues: perPageValues.value,
  skin: 'table table-hover table-striped table-bordered',
  sortable: [],
  filterable: false,
  tabbable: false,
  texts: { noResults: __('message.no_records_found'), loading: __('message.loading') },
  sortIcon: {
    base: 'fas',
    is:   'fa-up-down',
    up:   'fa-chevron-down',
    down: 'fa-chevron-up',
  },
  requestAdapter: makeRequestAdapter('created_at'),
  requestFunction(data) {
    return http.get(props.url, { params: data }).catch(e => {
      console.error('[DataTable] request error:', e)
    })
  },
  ...props.option,
  ...(syncUrl && Number(route?.query?.page) > 1 ? { initialPage: Number(route.query.page) } : {}),
  ...(sortState.value ? { orderBy: sortState.value } : {}),
  pagination: { chunk: 10, edge: false },
  responseAdapter: (response) => {
    const callerAdapter = props.option.responseAdapter
    const result = callerAdapter ? callerAdapter(response) : defaultResponseAdapter(response)
    if (callerAdapter) {
      const res = response?.data?.data
      if (res) {
        const pp          = parseInt(res.per_page) || 10
        perPage.value     = pp
        total.value       = res.total        ?? null
        from.value        = res.from         ?? null
        to.value          = res.to           ?? null
        currentPage.value = res.current_page ?? 1
        lastPage.value    = res.last_page    ?? 1
        isLoading.value   = false
      }
    }
    return result
  },
}))
</script>

<style>
.datatable                        { padding-top: 10px !important; padding-bottom: 10px !important; }
table                             { border-collapse: collapse; }
.VueTables .table-responsive      { width: 100% !important; }
.VueTables__table                 { font-size: 14px !important; }
.VueTables__table th,
.VueTables__table td              { padding: 0.75rem; vertical-align: middle; }

.dt-select{width:40px!important;min-width:40px;max-width:40px;}
.dt-action{min-width:200px;max-width:200px;}
.dt-email{min-width:220px;max-width:220px;}
.dt-name{min-width:180px;max-width:180px;}
.dt-mobile{min-width:170px;max-width:170px;}
.dt-country{min-width:120px;max-width:120px;}
.dt-status{min-width:130px;max-width:130px;}
.dt-date{min-width:160px;max-width:160px;}
.dt-amount{min-width:130px;max-width:130px;}
.dt-number{min-width:130px;max-width:130px;}
.dt-code{min-width:120px;max-width:120px;}
.dt-license{min-width:220px;max-width:220px;} /* XXXX-XXXX-XXXX-XXXX on one line */
.dt-text{min-width:250px;max-width:250px;}
.dt-badge{min-width:90px;max-width:90px;}

.datatable .VueTables__search            { display: none !important; }
.datatable .VuePagination                { display: none !important; }
.datatable .VueTables__limit             { display: none !important; }
.datatable .VueTables > .row:first-child { display: none !important; }

.datatable .VueTables__limit-field       { display: flex; align-items: center; margin-bottom: 0; }
.datatable .VueTables__limit-field label { display: none !important; }
.VueTables__limit-field .form-control    { cursor: pointer !important; appearance: auto !important; width: auto !important; min-width: 70px; }

.VueTables__search-field input,
.globe-search                     { width: 300px !important; }

.datatable .btn                   { margin-right: 4px !important; }

.VueTables__row a                 { text-decoration: none !important; }
.VueTables__sort-icon             { float: right !important; cursor: pointer !important; font-size: 0.85em !important; font-weight: 900 !important; transform: translateY(25%) !important; }
.VueTables__sortable              { cursor: pointer !important; }

.pagination-container {
  display: flex;
  justify-content: space-between;
  align-items: center;
}

.table_btn {
  background: #dcdcdc !important;
  color: #333 !important;
  border-color: #c6c7c8 !important;
}
.user-table-actions .btn { margin-right: 4px; }
.dt-success { color: #017701 !important; }
.dt-danger { color: red !important; }
</style>
