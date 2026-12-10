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
                        <p v-if="org.domains.length" class="text-muted text-center mb-3">{{ org.domains.join(', ') }}</p>

                        <ul class="list-group list-group-unbordered mb-3">
                            <li class="list-group-item d-flex justify-content-between">
                                <strong>{{ __('organizations.members_count') }}</strong><span>{{ org.members_count }}</span>
                            </li>
                            <li class="list-group-item d-flex justify-content-between">
                                <strong>{{ __('organizations.account_manager') }}</strong><span>{{ org.account_manager?.name || '—' }}</span>
                            </li>
                            <li class="list-group-item d-flex justify-content-between">
                                <strong>{{ __('organizations.source') }}</strong><span data-test="org-source">{{ sourceLabel(org.source) }}</span>
                            </li>
                            <li class="list-group-item d-flex justify-content-between">
                                <strong>{{ __('message.created_at') }}</strong><span>{{ formatDate(org.created_at) }}</span>
                            </li>
                        </ul>

                        <p v-if="org.notes" class="small text-pre-wrap">{{ org.notes }}</p>

                        <h6 class="fw-bold mt-3">{{ __('organizations.external_refs') }}</h6>
                        <p v-if="!org.external_refs.length" class="text-muted small mb-0">{{ __('organizations.not_linked') }}</p>
                        <ul v-else class="list-unstyled small mb-0" data-test="external-refs">
                            <li v-for="ref in org.external_refs" :key="ref.system" class="d-flex justify-content-between align-items-center mb-1">
                                <span>
                                    <a v-if="safeUrl(ref.external_url)" class="badge bg-success text-decoration-none" :href="ref.external_url" target="_blank" rel="noopener noreferrer">{{ externalRefLabel(ref) }}</a>
                                    <span v-else class="badge bg-success">{{ externalRefLabel(ref) }}</span>
                                </span>
                                <button class="btn btn-xs btn-light" type="button" @click="unlinkRef = ref">{{ __('organizations.unlink') }}</button>
                            </li>
                        </ul>
                    </div>
                    <div class="card-footer d-flex gap-2">
                        <RouterLink :to="`/organizations/${id}/edit`" class="btn btn-xs btn-light"><i class="fas fa-edit me-1"></i>{{ __('message.edit') }}</RouterLink>
                        <button class="btn btn-xs btn-light" type="button" @click="showDelete = true"><i class="fas fa-trash me-1"></i>{{ __('message.delete') }}</button>
                    </div>
                </div>
            </div>

            <!-- Right: tabs -->
            <div class="col-md-8">
                <div class="card card-light card-outline">
                    <div class="card-body">
                        <ul class="nav nav-tabs" role="tablist">
                            <li v-for="tab in tabs" :key="tab.key" class="nav-item">
                                <a class="nav-link" :class="{ active: activeTab === tab.key }" href="javascript:;" role="tab" :data-test="`tab-${tab.key}`" @click="activate(tab.key)">
                                    {{ tab.label }}
                                    <span v-if="tab.count != null" class="badge bg-primary">{{ tab.count }}</span>
                                </a>
                            </li>
                        </ul>

                        <div class="mt-3">
                            <!-- Overview -->
                            <div v-show="activeTab === 'overview'" data-test="overview">
                                <div v-if="!summary" class="row justify-content-center py-3"><loader /></div>
                                <template v-else>
                                    <div class="row g-2 mb-3">
                                        <div class="col-6 col-lg-3"><div class="border rounded p-2 text-center"><div class="small text-muted">{{ __('organizations.active_orders') }}</div><div class="fw-bold">{{ summary.active_order_count }} / {{ summary.order_count }}</div></div></div>
                                        <div class="col-6 col-lg-3"><div class="border rounded p-2 text-center"><div class="small text-muted">{{ __('organizations.invoices') }}</div><div class="fw-bold">{{ summary.invoice_count }}</div></div></div>
                                        <div class="col-6 col-lg-3"><div class="border rounded p-2 text-center"><div class="small text-muted">{{ __('organizations.overdue_invoices') }}</div><div class="fw-bold" :class="{ 'text-danger': summary.overdue_invoice_count }">{{ summary.overdue_invoice_count }}</div></div></div>
                                        <div class="col-6 col-lg-3"><div class="border rounded p-2 text-center"><div class="small text-muted">{{ __('organizations.next_expiry') }}</div><div class="fw-bold">{{ summary.next_expiry ? formatDate(summary.next_expiry) : '—' }}</div></div></div>
                                    </div>
                                    <table v-if="summary.currencies.length" class="table table-sm" data-test="currency-totals">
                                        <thead><tr><th></th><th class="text-end">{{ __('organizations.invoice_total') }}</th><th class="text-end">{{ __('organizations.amount_paid') }}</th><th class="text-end">{{ __('organizations.balance') }}</th></tr></thead>
                                        <tbody>
                                            <tr v-for="row in summary.currencies" :key="row.currency">
                                                <td>{{ row.currency }}</td>
                                                <td class="text-end">{{ row.invoice_total }}</td>
                                                <td class="text-end text-success">{{ row.amount_paid }}</td>
                                                <td class="text-end" :class="{ 'text-danger': Number(row.balance) > 0 }">{{ row.balance }}</td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </template>
                            </div>

                            <!-- Members -->
                            <div v-show="activeTab === 'members'">
                                <OrganizationMembers v-if="mounted.members" :organizationId="Number(id)" :componentName="COMPONENT" @changed="reload" />
                            </div>

                            <!-- Orders / invoices / payments -->
                            <div v-show="activeTab === 'orders'">
                                <DataTable v-if="mounted.orders" :url="`/organizations/${id}/orders`" :dataColumns="['number', 'client', 'product', 'status', 'expiry']" :option="ordersOptions" />
                            </div>
                            <div v-show="activeTab === 'invoices'">
                                <DataTable v-if="mounted.invoices" :url="`/organizations/${id}/invoices`" :dataColumns="['number', 'client', 'date', 'status', 'grand_total', 'balance']" :option="invoicesOptions" />
                            </div>
                            <div v-show="activeTab === 'payments'">
                                <DataTable v-if="mounted.payments" :url="`/organizations/${id}/payments`" :dataColumns="['date', 'client', 'method', 'status', 'amount']" :option="paymentsOptions" />
                            </div>

                            <!-- Activity -->
                            <div v-show="activeTab === 'activity'">
                                <div v-if="loadingActivity" class="row justify-content-center py-3"><loader /></div>
                                <ul v-else class="list-unstyled small" data-test="activity">
                                    <li v-for="item in activity" :key="item.id" class="border-bottom py-1">
                                        <strong>{{ item.summary || item.description }}</strong>
                                        <span class="text-muted"> — {{ item.causer || 'API' }}, {{ formatDate(item.created_at) }}</span>
                                    </li>
                                    <li v-if="!activity.length" class="text-muted">—</li>
                                </ul>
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
            :message="__('organizations.unlink_confirm', { system: unlinkRef.system_label || unlinkRef.system })"
            :componentName="COMPONENT"
            @deleted="() => { unlinkRef = null; reload() }"
        />
    </div>
</template>

<script setup>
import { computed, h, onMounted, reactive, ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import http from '@/plugins/axios'
import { errorHandler } from '@/helpers/responseHandler.js'
import { useDateTime } from '@/core/composables/useDateTime'
import DeleteModal from '@/components/Reusable/DeleteModal.vue'
import OrganizationMembers from './components/OrganizationMembers.vue'
import { externalRefLabel, formatAmount, sourceLabel, statusBadgeClass, statusLabel } from './organizationUtils.js'

const COMPONENT = 'organization-show'
const route = useRoute()
const router = useRouter()
const id = route.params.id
const { formatDate } = useDateTime()

const loading = ref(true)
const org = ref(null)
const summary = ref(null)
const activity = ref([])
const loadingActivity = ref(false)
const showDelete = ref(false)
const unlinkRef = ref(null)
const activeTab = ref('overview')
const mounted = reactive({ members: false, orders: false, invoices: false, payments: false })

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

function safeUrl(url) {
    return typeof url === 'string' && /^https?:\/\//i.test(url)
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
    headings: { number: __('message.invoice_number'), client: __('message.user'), date: __('message.date'), status: __('message.status'), grand_total: __('message.total'), balance: __('organizations.balance') },
    templates: {
        number: (f, row) => h(RouterLink, { to: `/invoices/${row.id}` }, () => row.number),
        client: (f, row) => clientLink(row),
        date: (f, row) => row.date ? formatDate(row.date) : '—',
        status: statusCell,
        grand_total: (f, row) => formatAmount(row.grand_total, row.currency),
        balance: (f, row) => formatAmount(row.balance, row.currency),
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
        amount: (f, row) => formatAmount(row.amount, row.currency),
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
    try {
        const res = await http.get(`/organizations/${id}/summary`)
        summary.value = res.data?.data ?? null
    } catch (e) {
        errorHandler(e, COMPONENT)
    }
}

async function loadActivity() {
    loadingActivity.value = true
    try {
        const res = await http.get(`/organizations/${id}/activity`)
        activity.value = res.data?.data?.data ?? []
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        loadingActivity.value = false
    }
}

function reload() {
    load()
    loadSummary()
}

onMounted(() => {
    load()
    loadSummary()
    const tab = route.query.tab
    if (typeof tab === 'string' && tabs.value.some(t => t.key === tab)) activate(tab)
})
</script>
