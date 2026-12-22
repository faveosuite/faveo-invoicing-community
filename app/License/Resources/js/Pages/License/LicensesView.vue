<template>
    <div>
        <AppAlert componentName="license-view" />

        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title">
                    {{ lang('license_details') }}
                    <span v-if="!loading" :class="status.class">{{ status.label }}</span>
                </h4>
                <div class="card-tools">
                    <router-link :to="'/licenses/' + license_id + '/edit'" v-tooltip="lang('edit')" class="btn btn-tool">
                        <i class="fas fa-edit"></i>
                    </router-link>
                    <button class="btn btn-tool" v-tooltip="lang('delete_btn')" @click="showDeleteModal()"><i class="fas fa-trash"></i></button>
                </div>
            </div>

            <inline-loader v-if="loading" context="card-body" />

            <template v-else>
                <div class="card-body">
                    <div class="row g-0">
                        <div class="col-md-6 col-xl-4 mb-3">
                            <div class="d-flex">
                                <span class="fw-bold me-2">{{ lang('license_code') }}:</span>
                                <span>{{ license_code ? license_code.match(/.{1,4}/g).join('-') : '—' }}</span>
                                <button v-if="license_code" type="button" class="btn btn-tool py-0" v-tooltip="lang('copy')" :aria-label="lang('copy')" @click="copyCommand()">
                                    <i :class="copied ? 'fas fa-check' : 'fas fa-clipboard'"></i>
                                </button>
                            </div>
                        </div>
                        <div class="col-md-6 col-xl-4 mb-3">
                            <div class="d-flex">
                                <span class="fw-bold me-2">{{ lang('product') }}:</span>
                                <router-link v-if="product_id" :to="'/products/' + product_id + '/edit'">{{ product_title }}</router-link>
                                <span v-else class="text-muted">—</span>
                            </div>
                        </div>
                        <div class="col-md-6 col-xl-4 mb-3">
                            <div class="d-flex">
                                <span class="fw-bold me-2">{{ lang('client_email') }}:</span>
                                <router-link v-if="client_email && client_id" :to="'/users/' + client_id">{{ client_email }}</router-link>
                                <span v-else class="text-muted">—</span>
                            </div>
                        </div>
                        <div class="col-md-6 col-xl-4 mb-3">
                            <div class="d-flex">
                                <span class="fw-bold me-2">{{ lang('order_number') }}:</span>
                                <router-link v-if="license_order_id" :to="'/orders/' + license_order_id">{{ license_order_number }}</router-link>
                                <span v-else class="text-muted">{{ license_order_number || '—' }}</span>
                            </div>
                        </div>
                        <div class="col-md-6 col-xl-4 mb-3">
                            <div class="d-flex">
                                <span class="fw-bold me-2">{{ lang('installs') }}:</span>
                                <span>{{ installsUsed(installation_counts, installation_limit) }}</span>
                            </div>
                        </div>
                        <div class="col-md-6 col-xl-4 mb-3">
                            <div class="d-flex">
                                <span class="fw-bold me-2">{{ lang('last_check_in') }} <Tooltip :message="lang('last_check_in_tip')" size="small" />:</span>
                                <span>{{ latest_call_backs ? formatDateTime(latest_call_backs) : '—' }}</span>
                            </div>
                        </div>
                        <div class="col-md-6 col-xl-4 mb-3">
                            <div class="d-flex">
                                <span class="fw-bold me-2">{{ lang('license_date') }}:</span>
                                <span>{{ formatDate(license_date) }}</span>
                            </div>
                        </div>
                        <div class="col-md-6 col-xl-4 mb-3">
                            <div class="d-flex">
                                <span class="fw-bold me-2">{{ lang('expires') }}:</span>
                                <span>{{ license_expire_date ? formatDate(license_expire_date) : lang('never') }}</span>
                            </div>
                        </div>
                        <!-- Rules few licenses have: shown only when set -->
                        <div v-if="license_ip" class="col-md-6 col-xl-4 mb-3">
                            <div class="d-flex">
                                <span class="fw-bold me-2">{{ lang('license_ip') }}:</span>
                                <span>{{ license_ip }}</span>
                            </div>
                        </div>
                        <div v-if="license_domain" class="col-md-6 col-xl-4 mb-3">
                            <div class="d-flex">
                                <span class="fw-bold me-2">{{ lang('license_domain') }}:</span>
                                <div>
                                    <div v-for="domain in licenseDomains(license_domain)" :key="domain">
                                        <a :href="'https://' + domain" target="_blank" rel="noopener noreferrer">{{ domain }}</a>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div v-if="license_machine_id" class="col-md-6 col-xl-4 mb-3">
                            <div class="d-flex">
                                <span class="fw-bold me-2">{{ lang('licensed_machine_id') }}:</span>
                                <span class="text-break">{{ license_machine_id }}</span>
                            </div>
                        </div>
                    </div>
                </div>
            </template>
        </div>

        <div class="card card-light">
            <div class="card-body px-0 pt-0">
                <ul class="nav nav-tabs px-3 pt-2">
                    <li v-for="(tip, name) in TABS" :key="name" class="nav-item">
                        <a class="nav-link" :class="{ active: activeTab === name }" href="#" @click.prevent="activeTab = name">
                            {{ lang(name) }} <Tooltip v-if="tip" :message="lang(tip)" size="small" />
                        </a>
                    </li>
                </ul>
                <div class="p-3">
                    <DataTable v-if="activeTab === 'installations'" key="installations" :url="'/api/admin/licenseInstallation/' + license_id" :dataColumns="installationColumns" :option="installationOptions">
                        <template #actions="props"><table-actions :data="props.row" /></template>
                    </DataTable>
                    <LicenseChecks v-else-if="activeTab === 'license_checks'" :url="'/api/admin/licenseChecks/' + license_id" showDomain />
                    <DataTable v-else key="past" :url="'/api/admin/licensePastInstallations/' + license_id" :dataColumns="pastColumns" :option="pastOptions" />
                </div>
            </div>
        </div>

        <transition name="modal">
            <DeleteModal v-if="showModal" :onClose="onClose" :showModal="showModal"
                :deleteUrl="`${baseUrl}/api/admin/license/delete`"
                :deleteData="{ id: license_id }"
                :message="deleteMessage(installation_counts)"
                componentName="license-view"
                @deleted="onDeleted" />
        </transition>
    </div>
</template>

<script setup>
import { computed, ref, h, onBeforeMount } from 'vue'
import { getIdFromUrl, lang } from '@/helpers/extraLogics'
import axios from '@/plugins/axios'
import DeleteModal from '@/components/Reusable/DeleteModal.vue'
import { useRouter } from 'vue-router'
import { useDateTime } from '@/core/composables/useDateTime'
import { useBaseUrl } from '@/core/composables/useBaseUrl'
import { errorHandler } from '@/helpers/responseHandler'
import { makeRequestAdapter } from '@/helpers/tableUtils'
import { activityBadge } from '../Installations/installationDisplay'
import Tooltip from '@/components/Reusable/Tooltip.vue'
import LicenseChecks from '../Logs/LicenseChecks.vue'
import { deleteMessage, installsUsed, licenseDomains, licenseStatus } from './licenseDisplay.js'

const router = useRouter()
const { formatDate, formatDateTime } = useDateTime()
const baseUrl = useBaseUrl()

const loading = ref(true)
const copied = ref(false)
const showModal = ref(false)
const activeTab = ref('installations')
const license_id = ref(null)
const client_email = ref('')
const client_id = ref('')
const installation_counts = ref(null)
const latest_call_backs = ref('')
const license_ip = ref('')
const installation_limit = ref(null)
const license_expire_date = ref('')
const license_code = ref('')
const product_title = ref('')
const license_order_number = ref('')
const license_order_id = ref(null)
const license_domain = ref('')
const license_machine_id = ref('')
const license_date = ref('')
const license_status = ref(null)
const license_expired = ref(false)
const status = computed(() => licenseStatus({ license_status: license_status.value, license_expired: license_expired.value }))
const product_id = ref('')
const inactive_days = ref(7)

function copyCommand() {
    navigator.clipboard.writeText(license_code.value)
    copied.value = true
    setTimeout(() => { copied.value = false }, 2000)
}

function onClose() {
    showModal.value = false
}

function onDeleted() {
    setTimeout(() => router.push('/licenses/list'), 2000)
}

function showDeleteModal() {
    showModal.value = !showModal.value
}

function updateStatesWithData(data) {
    product_title.value = data.product_title || ''
    client_email.value = data.client_email || ''
    client_id.value = data.client_id || ''
    if (data.license_limit >= 0) installation_limit.value = data.license_limit
    if (data.license_status !== undefined) license_status.value = data.license_status
    license_expired.value = !!data.license_expired
    license_order_id.value = data.license_order_id ?? null

    // Copied only when the response has a value; otherwise the current one stays.
    const keepUnlessEmpty = [
        ['latest_call_backs', latest_call_backs], ['license_date', license_date],
        ['license_expire_date', license_expire_date], ['license_ip', license_ip],
        ['license_domain', license_domain], ['license_machine_id', license_machine_id],
        ['license_code', license_code], ['installation_counts', installation_counts],
        ['license_order_number', license_order_number],
        ['product_id', product_id], ['id', license_id],
    ]
    for (const [key, target] of keepUnlessEmpty) {
        if (data[key]) target.value = data[key]
    }
    if (data.inactive_days) inactive_days.value = data.inactive_days
}

function getInitialValues(licId) {
    loading.value = true
    axios.get('/api/admin/licenseView/' + licId).then(res => {
        updateStatesWithData(res.data.data)
    }).catch(err => errorHandler(err, 'license-view')).finally(() => {
        loading.value = false
    })
}

// Each tab, and what its (?) says
const TABS = { installations: null, license_checks: 'license_checks_license_tip', past_installations: 'past_installations_tip' }

const domainLink = (f, row) => row.installation_domain
    ? h('a', { href: 'https://' + row.installation_domain, target: '_blank', rel: 'noopener noreferrer', class: 'text-break' }, row.installation_domain)
    : '—'

const installationColumns = ['installation_domain', 'installation_ip', 'version', 'plugins_count', 'last_check_in', 'activity', 'actions']
const installationOptions = {
    sortable: ['installation_domain', 'last_check_in'],
    filterable: true,
    requestAdapter: makeRequestAdapter('last_check_in'),
    responseAdapter({ data }) {
        return {
            data: data.data.data.map(row => ({
                ...row,
                edit_url: '/installations/' + row.id + '/edit',
                delete_url: baseUrl + '/api/admin/installations/delete',
                view_url: '/installations/' + row.id + '/view',
                alertComponentName: 'license-view',
                modalMessage: row.deletes_plugins ? 'installation_delete_confirm' : undefined,
                keyVal: 'id',
                idVal: row.id,
            })),
            count: data.data.total
        }
    },
    templates: {
        installation_domain: domainLink,
        installation_ip: (f, row) => row.installation_ip || '—',
        version: (f, row) => row.version || '—',
        plugins_count: (f, row) => row.plugins_count || '—',
        last_check_in: (f, row) => row.last_check_in ? formatDate(row.last_check_in) : '—',
        activity: (f, row) => activityBadge(row.activity),
    },
    headings: {
        installation_domain: lang('domain'),
        installation_ip: lang('ip'),
        version: lang('version'),
        plugins_count: __('message.plugins'),
        last_check_in: lang('last_check_in'),
        activity: () => h('span', [lang('status'), ' ', h(Tooltip, { message: lang('status_tip').replaceAll(':days', inactive_days.value), size: 'small' })]),
        actions: lang('actions'),
    },
}

const pastColumns = ['installation_domain', 'installation_ip', 'version_number', 'installation_last_active_date']
const pastOptions = {
    sortable: ['installation_domain', 'installation_last_active_date'],
    filterable: true,
    requestAdapter: makeRequestAdapter('installation_last_active_date'),
    texts: { noResults: lang('no_past_installations'), loading: __('message.loading') },
    templates: {
        installation_domain: domainLink,
        installation_ip: (f, row) => row.installation_ip || '—',
        version_number: (f, row) => row.version_number || '—',
        installation_last_active_date: (f, row) => row.installation_last_active_date ? formatDate(row.installation_last_active_date) : '—',
    },
    headings: {
        installation_domain: lang('domain'),
        installation_ip: lang('ip'),
        version_number: lang('version'),
        installation_last_active_date: lang('last_check_in'),
    },
}

onBeforeMount(() => {
    const licenseId = getIdFromUrl(globalThis.location.pathname)
    license_id.value = licenseId
    getInitialValues(licenseId)
})
</script>
