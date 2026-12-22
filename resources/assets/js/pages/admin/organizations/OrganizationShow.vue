<template>
    <div>
        <AppAlert :componentName="COMPONENT" />
        <div v-if="loading" class="row justify-content-center py-3"><loader /></div>

        <div v-else-if="org" class="row">
            <!-- Left: details -->
            <div class="col-md-4">
                <div class="card card-light card-outline">
                    <div class="card-body">
                        <h3 class="profile-username text-center" data-test="org-name">{{ org.name }}</h3>

                        <ul class="list-group list-group-unbordered mb-3">
                            <li class="list-group-item d-flex justify-content-between">
                                <strong>{{ __('organizations.members_count') }}</strong><span>{{ org.members_count }}</span>
                            </li>
                            <li class="list-group-item d-flex justify-content-between">
                                <strong>{{ __('organizations.account_manager') }}</strong><span>{{ org.account_manager?.name || '—' }}</span>
                            </li>
                            <li class="list-group-item d-flex justify-content-between">
                                <strong>{{ __('organizations.sales_manager') }}</strong><span data-test="org-sales-manager">{{ org.sales_manager?.name || '—' }}</span>
                            </li>
                            <li class="list-group-item d-flex justify-content-between">
                                <strong>{{ __('organizations.source') }}</strong><span data-test="org-source">{{ sourceLabel(org.source) }}</span>
                            </li>
                            <li class="list-group-item d-flex justify-content-between">
                                <strong>{{ __('message.created_at') }}</strong><span>{{ formatDate(org.created_at) }}</span>
                            </li>
                        </ul>

                        <p v-if="org.notes" class="small text-pre-wrap">{{ org.notes }}</p>

                        <!-- Domains, with what they are for -->
                        <h6 id="org-domains-title" class="fw-bold mt-3 mb-1">{{ __('organizations.domains') }}</h6>
                        <template v-if="org.domains.length">
                            <ul class="list-unstyled d-flex flex-wrap gap-1 mb-1" aria-labelledby="org-domains-title" data-test="org-domains">
                                <li v-for="domain in org.domains" :key="domain"><span class="badge text-bg-light border fw-normal"><i class="fas fa-at me-1 text-muted" aria-hidden="true"></i>{{ domain }}</span></li>
                            </ul>
                            <p class="text-muted small mb-0" data-test="domains-explained">{{ __('organizations.domains_explained') }}</p>
                        </template>
                        <p v-else class="text-muted small mb-0" data-test="no-domains">
                            {{ __('organizations.no_domains') }}
                            <RouterLink :to="`/organizations/${id}/edit`">{{ __('organizations.add_domain') }}</RouterLink>
                        </p>

                        <!-- Helpdesk link, in words rather than system keys -->
                        <h6 ref="helpdeskLinkTitle" class="fw-bold mt-3 mb-1 focus-target" tabindex="-1" data-test="helpdesk-link-title">{{ __('organizations.helpdesk_link') }}</h6>
                        <p v-if="!org.external_refs.length" class="text-muted small mb-0" data-test="not-linked">{{ __('organizations.not_linked_explained') }}</p>
                        <ul v-else class="list-unstyled small mb-0" data-test="external-refs">
                            <li v-for="ref in org.external_refs" :key="ref.system" class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
                                <span>
                                    <i class="fas fa-link text-success me-1" aria-hidden="true"></i>
                                    <span data-test="external-ref-label">{{ linkedLabel(ref) }}</span>
                                    <span v-if="ref.linked_at" class="d-block text-muted">{{ __('organizations.linked_on', { date: formatDate(ref.linked_at) }) }}</span>
                                    <a v-if="isHttpUrl(ref.external_url)" class="d-block" :href="ref.external_url" target="_blank" rel="noopener noreferrer">
                                        {{ __('organizations.open_in_system', { system: systemName(ref) }) }}<i class="fas fa-external-link-alt ms-1" aria-hidden="true"></i>
                                    </a>
                                </span>
                                <button class="btn btn-xs btn-light" type="button" :aria-label="__('organizations.unlink_named', { system: systemName(ref), id: ref.external_id })" data-test="unlink" @click="unlinkRef = ref">
                                    <i class="fas fa-unlink me-1" aria-hidden="true"></i>{{ __('organizations.unlink') }}
                                </button>
                            </li>
                        </ul>
                    </div>
                    <div class="card-footer d-flex flex-wrap gap-2">
                        <RouterLink :to="`/organizations/${id}/edit`" class="btn btn-xs btn-light"><i class="fas fa-edit me-1" aria-hidden="true"></i>{{ __('message.edit') }}</RouterLink>
                        <RouterLink v-if="org.members_count" :to="{ path: '/users', query: { organization_id: id } }" class="btn btn-xs btn-light" data-test="members-in-client-list"><i class="fas fa-users me-1" aria-hidden="true"></i>{{ __('organizations.show_in_client_list') }}</RouterLink>
                        <button class="btn btn-xs btn-light" type="button" @click="showDelete = true"><i class="fas fa-trash me-1" aria-hidden="true"></i>{{ __('message.delete') }}</button>
                    </div>
                </div>
            </div>

            <!-- Right: tabs -->
            <div class="col-md-8">
                <div class="card card-light card-outline">
                    <div class="card-body">
                        <!-- Tab pattern: the tabs are real buttons (one in the Tab order, arrow keys move between them). -->
                        <div class="nav nav-tabs" role="tablist" :aria-label="org.name" @keydown="onTabKey">
                            <button
                                v-for="tab in tabs"
                                :id="`org-tab-${tab.key}`"
                                :key="tab.key"
                                type="button"
                                class="nav-link"
                                :class="{ active: activeTab === tab.key }"
                                role="tab"
                                :aria-selected="activeTab === tab.key ? 'true' : 'false'"
                                :aria-controls="`org-panel-${tab.key}`"
                                :tabindex="activeTab === tab.key ? 0 : -1"
                                :data-test="`tab-${tab.key}`"
                                @click="activate(tab.key)"
                            >
                                {{ tab.label }}
                                <span v-if="tab.count != null" class="badge bg-primary">{{ tab.count }}</span>
                            </button>
                        </div>

                        <div class="mt-3">
                            <!-- Overview -->
                            <div v-show="activeTab === 'overview'" id="org-panel-overview" role="tabpanel" aria-labelledby="org-tab-overview" data-test="overview">
                                <LoadFailed v-if="summaryFailed" :message="__('organizations.summary_load_failed')" @retry="loadSummary" />
                                <div v-else-if="!summary" class="row justify-content-center py-3"><loader /></div>
                                <template v-else>
                                    <div v-if="!org.members_count" class="alert alert-light border" data-test="overview-no-members">
                                        <i class="fas fa-info-circle me-1" aria-hidden="true"></i>{{ __('organizations.no_members_hint') }}
                                        <button type="button" class="btn btn-link btn-sm p-0 align-baseline" @click="activate('members')">{{ __('organizations.add_members') }}</button>
                                    </div>
                                    <div class="row g-2 mb-3">
                                        <div class="col-6 col-lg-3"><div class="border rounded p-2 text-center"><div class="small text-muted">{{ __('organizations.active_orders') }}</div><div class="fw-bold">{{ summary.active_order_count }} / {{ summary.order_count }}</div></div></div>
                                        <div class="col-6 col-lg-3"><div class="border rounded p-2 text-center"><div class="small text-muted">{{ __('organizations.invoices') }}</div><div class="fw-bold">{{ summary.invoice_count }}</div></div></div>
                                        <div class="col-6 col-lg-3"><div class="border rounded p-2 text-center"><div class="small text-muted">{{ __('organizations.overdue_invoices') }}</div><div class="fw-bold" :class="{ 'text-danger': summary.overdue_invoice_count }">{{ summary.overdue_invoice_count }}</div></div></div>
                                        <div class="col-6 col-lg-3"><div class="border rounded p-2 text-center"><div class="small text-muted">{{ __('organizations.next_expiry') }}</div><div class="fw-bold">{{ summary.next_expiry ? formatDate(summary.next_expiry) : '—' }}</div></div></div>
                                    </div>
                                    <p v-if="summary.currencies.length" class="text-muted small mb-1">{{ __('organizations.rollup_explained') }}</p>
                                    <div v-if="summary.currencies.length" class="table-responsive" data-test="currency-totals-wrap">
                                        <table class="table table-sm" data-test="currency-totals">
                                            <thead><tr><th scope="col">{{ __('message.currency') }}</th><th scope="col" class="text-end">{{ __('organizations.invoice_total') }}</th><th scope="col" class="text-end">{{ __('organizations.payments_received') }}</th><th scope="col" class="text-end">{{ __('organizations.amount_settled') }}</th><th scope="col" class="text-end">{{ __('organizations.outstanding') }}</th></tr></thead>
                                            <tbody>
                                                <tr v-for="row in summary.currencies" :key="row.currency">
                                                    <td>{{ row.currency }}</td>
                                                    <td class="text-end">{{ formatMoney(row.invoice_total, row.currency) }}</td>
                                                    <td class="text-end" data-test="payments-received">{{ formatMoney(row.payments_received, row.currency) }}</td>
                                                    <td class="text-end text-success">{{ formatMoney(row.amount_paid, row.currency) }}</td>
                                                    <td class="text-end" :class="{ 'text-danger': Number(row.balance) > 0 }">{{ formatMoney(row.balance, row.currency) }}</td>
                                                </tr>
                                            </tbody>
                                        </table>
                                    </div>
                                </template>
                            </div>

                            <!-- Members -->
                            <div v-show="activeTab === 'members'" id="org-panel-members" role="tabpanel" aria-labelledby="org-tab-members">
                                <OrganizationMembers v-if="mounted.members" :organizationId="Number(id)" :componentName="COMPONENT" @changed="reload" />
                            </div>

                            <!-- Orders / invoices / payments -->
                            <div v-show="activeTab === 'orders'" id="org-panel-orders" role="tabpanel" aria-labelledby="org-tab-orders">
                                <p v-if="summary && !summary.order_count" class="text-muted" data-test="no-orders">{{ __('organizations.no_orders') }}</p>
                                <DataTable v-else-if="mounted.orders" :url="`/organizations/${id}/orders`" :dataColumns="['number', 'client', 'product', 'status', 'expiry']" :option="ordersOptions" />
                            </div>
                            <div v-show="activeTab === 'invoices'" id="org-panel-invoices" role="tabpanel" aria-labelledby="org-tab-invoices">
                                <p v-if="summary && !summary.invoice_count" class="text-muted" data-test="no-invoices">{{ __('organizations.no_invoices') }}</p>
                                <DataTable v-else-if="mounted.invoices" :url="`/organizations/${id}/invoices`" :dataColumns="['number', 'client', 'date', 'status', 'grand_total', 'balance']" :option="invoicesOptions" />
                            </div>
                            <div v-show="activeTab === 'payments'" id="org-panel-payments" role="tabpanel" aria-labelledby="org-tab-payments">
                                <p v-if="summary && !summary.payment_count" class="text-muted" data-test="no-payments">{{ __('organizations.no_payments') }}</p>
                                <DataTable v-else-if="mounted.payments" :url="`/organizations/${id}/payments`" :dataColumns="['date', 'client', 'method', 'status', 'amount']" :option="paymentsOptions" />
                            </div>

                            <!-- Activity -->
                            <div v-show="activeTab === 'activity'" id="org-panel-activity" role="tabpanel" aria-labelledby="org-tab-activity">
                                <div v-if="loadingActivity && !activity.length" class="row justify-content-center py-3"><loader /></div>
                                <template v-else>
                                    <ul class="list-unstyled small" data-test="activity">
                                        <li v-for="item in activity" :key="item.id" :ref="el => { if (el) activityItems[item.id] = el }" class="border-bottom py-1" tabindex="-1">
                                            <strong>{{ item.summary || item.description }}</strong>
                                            <span class="text-muted"> — {{ item.causer || 'API' }}, {{ formatDate(item.created_at) }}</span>
                                        </li>
                                        <li v-if="!activity.length" class="text-muted">—</li>
                                    </ul>
                                    <!-- Older entries, a page at a time; the button stays enabled (and focused) while they load. -->
                                    <div v-if="activityPage < activityLastPage" class="d-flex align-items-center gap-2">
                                        <button type="button" class="btn btn-xs btn-light" :aria-busy="loadingActivity ? 'true' : 'false'" data-test="activity-more" @click="loadMoreActivity">
                                            <i class="fas me-1" :class="loadingActivity ? 'fa-spinner fa-spin' : 'fa-history'" aria-hidden="true"></i>{{ __('organizations.activity_show_older') }}
                                        </button>
                                        <span class="small text-muted" data-test="activity-count">{{ __('organizations.activity_shown', { shown: activity.length, total: activityTotal }) }}</span>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <DeleteModal
            v-if="showDelete"
            :showModal="true"
            :onClose="() => showDelete = false"
            :deleteUrl="`/organizations/${id}`"
            :message="__('organizations.delete_confirm')"
            :componentName="'organizations-index'"
            @deleted="() => router.push('/organizations')"
        />
        <DeleteModal
            v-if="unlinkRef"
            :showModal="true"
            :onClose="() => unlinkRef = null"
            :deleteUrl="`/organizations/${id}/external-refs/${unlinkRef.system}`"
            :title="__('organizations.unlink')"
            :btnLabel="__('organizations.unlink')"
            btnIcon="fa-unlink"
            :message="__('organizations.unlink_explained', { system: systemName(unlinkRef), id: unlinkRef.external_id })"
            :componentName="COMPONENT"
            @deleted="onUnlinked"
        />
    </div>
</template>

<script setup>
import { computed, h, nextTick, onMounted, reactive, ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import http from '@/plugins/axios'
import { errorHandler } from '@/helpers/responseHandler.js'
import { isHttpUrl } from '@/helpers/extraLogics.js'
import { formatMoney } from '@/helpers/money.js'
import { useDateTime } from '@/core/composables/useDateTime'
import DeleteModal from '@/components/Reusable/DeleteModal.vue'
import LoadFailed from '@/components/Reusable/LoadFailed.vue'
import OrganizationMembers from './components/OrganizationMembers.vue'
import { linkedLabel, sourceLabel, statusBadgeClass, statusLabel, systemName } from './organizationUtils.js'

const COMPONENT = 'organization-show'
const route = useRoute()
const router = useRouter()
const id = route.params.id
const { formatDate } = useDateTime()

const loading = ref(true)
const org = ref(null)
const summary = ref(null)
const summaryFailed = ref(false)
const activity = ref([])
const activityItems = {}
const activityPage = ref(0)
const activityLastPage = ref(0)
const activityTotal = ref(0)
const loadingActivity = ref(false)
const showDelete = ref(false)
const unlinkRef = ref(null)
const helpdeskLinkTitle = ref(null)
const activeTab = ref('overview')
const mounted = reactive({ members: false, orders: false, invoices: false, payments: false })
// The tables whose rows come from the members, so they change when the members do.
const RECORD_TABS = ['orders', 'invoices', 'payments']

const tabs = computed(() => [
    { key: 'overview', label: __('organizations.overview') },
    { key: 'members', label: __('organizations.members'), count: org.value?.members_count },
    { key: 'orders', label: __('organizations.orders'), count: summary.value?.order_count },
    { key: 'invoices', label: __('organizations.invoices'), count: summary.value?.invoice_count },
    { key: 'payments', label: __('organizations.payments'), count: summary.value?.payment_count },
    { key: 'activity', label: __('organizations.activity') },
])

function activate(key) {
    activeTab.value = key
    if (key in mounted) mounted[key] = true
    if (key === 'activity') loadActivity()
}

// Tab pattern: arrow keys (and Home / End) move between the tabs and show the focused one.
function onTabKey(event) {
    const keys = tabs.value.map(tab => tab.key)
    const current = keys.indexOf(activeTab.value)
    const next = {
        ArrowRight: (current + 1) % keys.length,
        ArrowLeft: (current - 1 + keys.length) % keys.length,
        Home: 0,
        End: keys.length - 1,
    }[event.key]
    if (next === undefined) return
    event.preventDefault()
    activate(keys[next])
    nextTick(() => document.getElementById(`org-tab-${keys[next]}`)?.focus())
}

const statusCell = (f, row) => row.status ? h('span', { class: statusBadgeClass(row.status) }, statusLabel(row.status)) : '—'

const clientLink = (row) => row.client ? h(RouterLink, { to: `/users/${row.client.id}` }, () => row.client.name || row.client.email) : '—'

const ordersOptions = {
    headings: { number: __('message.order_no'), client: __('message.user'), product: __('message.product'), status: __('message.status'), expiry: __('organizations.next_expiry') },
    templates: {
        number: (f, row) => h(RouterLink, { to: `/orders/${row.id}` }, () => `#${row.number}`),
        client: (f, row) => clientLink(row),
        product: (f, row) => row.product || '—',
        status: statusCell,
        expiry: (f, row) => row.subscription?.ends_at ? formatDate(row.subscription.ends_at) : '—',
    },
    sortable: [],
    filterable: false,
}

const invoicesOptions = {
    headings: { number: __('message.invoice_number'), client: __('message.user'), date: __('message.date'), status: __('message.status'), grand_total: __('message.total'), balance: __('organizations.outstanding') },
    templates: {
        number: (f, row) => h(RouterLink, { to: `/invoices/${row.id}` }, () => row.number),
        client: (f, row) => clientLink(row),
        date: (f, row) => row.date ? formatDate(row.date) : '—',
        status: statusCell,
        grand_total: (f, row) => formatMoney(row.grand_total, row.currency),
        balance: (f, row) => formatMoney(row.balance, row.currency),
    },
    sortable: [],
    filterable: false,
}

const paymentsOptions = {
    headings: { date: __('message.date'), client: __('message.user'), method: __('message.payment-method'), status: __('message.status'), amount: __('message.amount') },
    templates: {
        date: (f, row) => row.date ? formatDate(row.date) : '—',
        client: (f, row) => clientLink(row),
        status: statusCell,
        amount: (f, row) => formatMoney(row.amount, row.currency),
    },
    sortable: [],
    filterable: false,
}

async function load() {
    try {
        const res = await http.get(`/organizations/${id}`)
        org.value = res.data?.data ?? null
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        loading.value = false
    }
}

async function loadSummary() {
    summaryFailed.value = false
    try {
        const res = await http.get(`/organizations/${id}/summary`)
        summary.value = res.data?.data ?? null
        summaryFailed.value = !summary.value
    } catch (e) {
        summaryFailed.value = true
        errorHandler(e, COMPONENT)
    }
}

// Newest first, a page at a time: opening the tab shows the first page again, "Show older
// entries" appends the next one.
async function loadActivity(page = 1) {
    if (loadingActivity.value) return false
    loadingActivity.value = true
    try {
        const res = await http.get(`/organizations/${id}/activity`, { params: { page } })
        const data = res.data?.data ?? {}
        const items = data.data ?? []
        const known = page === 1 ? [] : activity.value
        const seen = new Set(known.map(item => item.id))
        activity.value = [...known, ...items.filter(item => !seen.has(item.id))]
        activityPage.value = data.current_page ?? page
        activityLastPage.value = data.last_page ?? page
        activityTotal.value = data.total ?? activity.value.length
        return items.length > 0
    } catch (e) {
        errorHandler(e, COMPONENT)
        return false
    } finally {
        loadingActivity.value = false
    }
}

// Focus moves to the first of the entries just added, so keyboard and screen-reader users carry on
// reading where the list grew (the button itself goes away after the last page).
async function loadMoreActivity() {
    const before = activity.value.length
    if (!await loadActivity(activityPage.value + 1)) return
    await nextTick()
    activityItems[activity.value[before]?.id]?.focus()
}

// The members changed: record tables opened earlier are dropped, so they load again when shown
// (at once for the one that is open).
async function reload() {
    load()
    loadSummary()
    RECORD_TABS.forEach(key => { mounted[key] = false })
    await nextTick()
    if (RECORD_TABS.includes(activeTab.value)) mounted[activeTab.value] = true
}

// The Unlink button the dialog would hand focus back to is gone once the link is: focus moves to
// the "Helpdesk link" heading instead of falling to the page (once the organisation has reloaded).
async function onUnlinked() {
    unlinkRef.value = null
    await Promise.all([load(), loadSummary()])
    await nextTick()
    helpdeskLinkTitle.value?.focus()
}

onMounted(() => {
    load()
    loadSummary()
    const tab = route.query.tab
    if (typeof tab === 'string' && tabs.value.some(t => t.key === tab)) activate(tab)
})
</script>

<style scoped>
/* Focus is moved to the heading by script only (tabindex -1): no outline box around it. */
.focus-target:focus { outline: none; }
</style>
