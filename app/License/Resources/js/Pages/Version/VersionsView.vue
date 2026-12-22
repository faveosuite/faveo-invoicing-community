<template>
    <div>
        <AppAlert componentName="version-view" />

        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title">
                    {{ lang('version_details') }}
                    <template v-if="version">
                        <span v-if="!version.active" class="badge bg-secondary" v-tooltip="lang('version_inactive_tip')">{{ lang('inactive') }}</span>
                        <span v-if="!version.has_file" class="badge bg-warning text-dark" v-tooltip="lang('no_file_tip')">{{ lang('no_file') }}</span>
                    </template>
                </h4>
                <div v-if="version" class="card-tools">
                    <router-link :to="`/products/${version.product_id}/versions/${id}/edit`" v-tooltip="lang('edit')" class="btn btn-tool">
                        <i class="fas fa-edit"></i>
                    </router-link>
                    <button type="button" class="btn btn-tool" v-tooltip="__('message.Delete')" :aria-label="__('message.Delete')" @click="deleting = true">
                        <i class="fas fa-trash"></i>
                    </button>
                </div>
            </div>

            <inline-loader v-if="loading" context="card-body" />

            <div v-else-if="version" class="card-body">
                <div class="row">
                    <div class="col-md-6 col-xl-4 mb-3">
                        <span class="fw-bold me-2">{{ lang('product') }}:</span>
                        <router-link :to="'/products/' + version.product_id + '/edit'">{{ version.product_title }}</router-link>
                    </div>
                    <div class="col-md-6 col-xl-4 mb-3">
                        <span class="fw-bold me-2">{{ lang('version') }}:</span>
                        {{ version.version_number }}
                    </div>
                    <div class="col-md-6 col-xl-4 mb-3">
                        <span class="fw-bold me-2">{{ lang('release_date') }}:</span>
                        {{ formatDateTime(version.version_date) }}
                    </div>
                    <div class="col-md-6 col-xl-4 mb-3">
                        <span class="fw-bold me-2">{{ __('message.release_type') }}:</span>
                        {{ releaseType(version.release_type) }}
                    </div>
                    <div class="col-md-6 col-xl-4 mb-3">
                        <span class="fw-bold me-2">{{ lang('visibility') }} <Tooltip :message="lang('visibility_tip')" size="small" />:</span>
                        {{ visibility(version.private) }}
                    </div>
                    <div class="col-md-6 col-xl-4 mb-3">
                        <span class="fw-bold me-2">{{ __('message.restrict_update') }} <Tooltip :message="__('message.update_restricted')" size="small" />:</span>
                        {{ lang(version.restricted ? 'yes' : 'no') }}
                    </div>
                    <div class="col-md-6 col-xl-4 mb-3">
                        <span class="fw-bold me-2">{{ lang('installed_on') }} <Tooltip :message="lang('installed_on_tip')" size="small" />:</span>
                        {{ sites(version.installed_on) }}
                    </div>
                    <div class="col-md-6 col-xl-4 mb-3">
                        <span class="fw-bold me-2">{{ lang('version_downloads') }} <Tooltip :message="lang('version_downloads_tip')" size="small" />:</span>
                        {{ version.downloads }}
                    </div>
                </div>
            </div>
        </div>

        <div class="card card-light">
            <ul class="nav nav-tabs px-3 pt-2">
                <li v-for="(tip, name) in TABS" :key="name" class="nav-item">
                    <a class="nav-link" :class="{ active: activeTab === name }" href="#" @click.prevent="activeTab = name">
                        {{ lang(name) }} <Tooltip :message="lang(tip)" size="small" />
                    </a>
                </li>
            </ul>
            <div class="p-3">
                <DataTable v-if="activeTab === 'installed_on'" key="sites" :url="'/api/admin/versionInstallations/' + id" :dataColumns="siteColumns" :option="siteOptions" />
                <!-- A new choice starts the table again, on its first page -->
                <DataTable v-else :key="'log-' + filters.type" url="/api/admin/license-logs/downloads" :dataColumns="logColumns" :option="logOptions">
                    <template #table-tools>
                        <select v-model="filters.type" class="form-select w-auto" :aria-label="lang('type')">
                            <option value="">{{ lang('checks_and_downloads') }}</option>
                            <option value="check">{{ __('message.license_logs_type_check') }}</option>
                            <option value="download">{{ __('message.license_logs_type_download') }}</option>
                        </select>
                    </template>
                </DataTable>
            </div>
        </div>

        <VersionDeleteModal v-if="deleting" :ids="[id]" :onClose="() => deleting = false" componentName="dataTableModal" @deleted="router.push('/versions/list')" />
    </div>
</template>

<script setup>
import { h, onBeforeMount, ref } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import axios from '@/plugins/axios'
import { getIdFromUrl, lang } from '@/helpers/extraLogics'
import { errorHandler } from '@/helpers/responseHandler'
import { useDateTime } from '@/core/composables/useDateTime'
import { makeRequestAdapter } from '@/helpers/tableUtils'
import Tooltip from '@/components/Reusable/Tooltip.vue'
import VersionDeleteModal from '@/components/Reusable/VersionDeleteModal.vue'
import { activityBadge } from '../Installations/installationDisplay.js'
import { headingWithTip, releaseType, sites, visibility } from './versionDisplay.js'

const { formatDate, formatDateTime } = useDateTime()

const id = getIdFromUrl(globalThis.location.pathname)
const loading = ref(true)
const version = ref(null)
const router = useRouter()
const deleting = ref(false)

// Each tab, and what its (?) says
const TABS = { installed_on: 'installed_on_tip', checks_and_downloads: 'checks_and_downloads_tip' }
const activeTab = ref('installed_on')
const filters = ref({ type: '', version_id: id })

const link = (to, text) => h(RouterLink, { to }, () => text)
const license = (f, row) => {
    if (!row.license_code) return '—'
    const code = row.license_code.match(/.{1,4}/g).join('-')
    return row.license_id ? link('/licenses/' + row.license_id + '/view', code) : code
}

const siteColumns = ['installation_domain', 'installation_ip', 'client_email', 'license_code', 'last_check_in', 'activity']
const siteOptions = {
    sortable: ['installation_domain', 'last_check_in'],
    filterable: true,
    requestAdapter: makeRequestAdapter('last_check_in'),
    texts: { noResults: lang('no_sites_on_version'), loading: __('message.loading') },
    templates: {
        installation_domain: (f, row) => row.installation_domain ? link('/installations/' + row.id + '/view', row.installation_domain) : '—',
        installation_ip: (f, row) => row.installation_ip || '—',
        client_email: (f, row) => row.client_email ? link('/users/' + row.client_id, row.client_email) : '—',
        license_code: license,
        last_check_in: (f, row) => row.last_check_in ? formatDate(row.last_check_in) : '—',
        activity: (f, row) => activityBadge(row.activity),
    },
    headings: {
        installation_domain: lang('domain'),
        installation_ip: lang('ip'),
        client_email: lang('client_email'),
        license_code: lang('license_code'),
        last_check_in: lang('last_check_in'),
        activity: () => headingWithTip(lang('status'), lang('status_tip').replaceAll(':days', version.value?.inactive_days ?? 7))(),
    },
}

const logColumns = ['date', 'type', 'customer', 'license_code', 'ip', 'path']
const logOptions = {
    sortable: ['date'],
    filterable: true,
    requestAdapter: makeRequestAdapter('date', filters),
    texts: { noResults: lang('no_checks_or_downloads'), loading: __('message.loading') },
    templates: {
        date: (f, row) => formatDateTime(row.date),
        type: (f, row) => __('message.license_logs_type_' + row.type),
        customer: (f, row) => row.customer ? link('/users/' + row.customer_id, row.customer) : '—',
        license_code: license,
        ip: (f, row) => row.ip || '—',
        path: (f, row) => h('span', { class: 'text-break' }, row.path || '—'),
    },
    headings: {
        date: lang('date'), type: lang('type'), customer: lang('client_email'), license_code: lang('license_code'),
        ip: lang('ip'), path: __('message.license_logs_path'),
    },
}

onBeforeMount(() => {
    axios.get('/api/admin/versionView/' + id)
        .then(res => { version.value = res.data.data })
        .catch(err => errorHandler(err, 'version-view'))
        .finally(() => { loading.value = false })
})
</script>
