<template>
    <div>
        <AppAlert componentName="installations-view" />

        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title">
                    {{ installation_domain || installation_ip || product_title }}
                    <component :is="activityBadge(activity)" v-if="activity" v-tooltip="statusTip" class="ms-1" />
                </h4>
                <div class="card-tools">
                    <router-link :to="'/installations/' + id + '/edit'" v-tooltip="lang('edit')" class="btn btn-tool">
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
                                <span class="fw-bold me-2">{{ lang('product') }}:</span>
                                <router-link v-if="product_id" :to="'/products/' + product_id + '/edit'">{{ product_title }}</router-link>
                                <span v-else class="text-muted">—</span>
                            </div>
                        </div>
                        <div v-if="installed_with" class="col-md-6 col-xl-4 mb-3">
                            <div class="d-flex">
                                <span class="fw-bold me-2">{{ lang('installed_with') }}:</span>
                                <!-- A plain link: this page reads its installation once, when it opens -->
                                <a :href="`${baseUrl}/admin/installations/${installed_with.id}/view`">{{ installed_with.name }}</a>
                            </div>
                        </div>
                        <div class="col-md-6 col-xl-4 mb-3">
                            <div class="d-flex">
                                <span class="fw-bold me-2">{{ lang('license_code') }}:</span>
                                <router-link v-if="license_code" :to="'/licenses/' + license_id + '/view'">
                                    {{ license_code.match(/.{1,4}/g).join('-') }}
                                </router-link>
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
                                <span class="fw-bold me-2">{{ lang('installation_date') }}:</span>
                                <span>{{ formatDate(installation_date) }}</span>
                            </div>
                        </div>
                        <div class="col-md-6 col-xl-4 mb-3">
                            <div class="d-flex">
                                <span class="fw-bold me-2">{{ lang('last_check_in') }} <Tooltip :message="lang('last_check_in_tip')" size="small" />:</span>
                                <span>{{ date(last_check_in) }}</span>
                            </div>
                        </div>
                        <div class="col-md-6 col-xl-4 mb-3">
                            <div class="d-flex">
                                <span class="fw-bold me-2">{{ lang('version') }}:</span>
                                <span>{{ version || '—' }}</span>
                            </div>
                        </div>
                        <div class="col-md-6 col-xl-4 mb-3">
                            <div class="d-flex">
                                <span class="fw-bold me-2">{{ lang('installation_ip') }}:</span>
                                <span>{{ installation_ip || '—' }}</span>
                            </div>
                        </div>
                        <div class="col-md-6 col-xl-4 mb-3">
                            <div class="d-flex align-items-center">
                                <span class="fw-bold me-2">{{ lang('ip_address_verification') }}:</span>
                                <span :class="installation_disable_ip_verification ? 'badge bg-danger' : 'badge bg-success'">
                                    {{ installation_disable_ip_verification ? lang('disabled') : lang('enabled') }}
                                </span>
                            </div>
                        </div>
                    </div>
                </div>
            </template>
        </div>

        <div v-if="!loading" class="card card-light">
            <div class="card-body px-0 pt-0">
                <ul class="nav nav-tabs px-3 pt-2">
                    <li v-if="!is_plugin" class="nav-item">
                        <a class="nav-link" :class="{ active: tab === 'plugins' }" href="#" @click.prevent="tab = 'plugins'">
                            {{ lang('installation_plugins') }} <Tooltip :message="lang('installation_plugins_tip')" size="small" />
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" :class="{ active: tab === 'checks' }" href="#" @click.prevent="tab = 'checks'">
                            {{ lang('license_checks') }} <Tooltip :message="lang('license_checks_tip')" size="small" />
                        </a>
                    </li>
                </ul>
                <div class="p-3">
                    <DataTable v-if="tab === 'plugins'" key="plugins" :url="'/api/admin/installationPlugins/' + id" :dataColumns="columns" :option="options" />
                    <LicenseChecks v-else :url="'/api/admin/installationChecks/' + id" :onlyOneProduct="is_plugin" />
                </div>
            </div>
        </div>

        <transition name="modal">
            <DeleteModal v-if="showModal" :onClose="onClose" :showModal="showModal"
                :deleteUrl="`${baseUrl}/api/admin/installations/delete`"
                :deleteData="{ id: id }"
                :message="lang(deletes_plugins ? 'installation_delete_confirm' : 'are_you_sure')"
                componentName="installations-view"
                @deleted="onDeleted" />
        </transition>
    </div>
</template>

<script setup>
import { computed, ref, h, onBeforeMount } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import { getIdFromUrl, lang } from '@/helpers/extraLogics'
import axios from '@/plugins/axios'
import Tooltip from '@/components/Reusable/Tooltip.vue'
import DeleteModal from '@/components/Reusable/DeleteModal.vue'
import { useDateTime } from '@/core/composables/useDateTime'
import { useBaseUrl } from '@/core/composables/useBaseUrl'
import { errorHandler } from '@/helpers/responseHandler'
import LicenseChecks from '../Logs/LicenseChecks.vue'
import { activityBadge } from './installationDisplay'

const router = useRouter()
const { formatDate, formatDateTime } = useDateTime()
const baseUrl = useBaseUrl()

const loading = ref(true)
const showModal = ref(false)
const product_title = ref('')
const license_code = ref('')
const license_id = ref('')
const license_order_number = ref('')
const license_order_id = ref(null)
const client_email = ref('')
const client_id = ref('')
const installation_date = ref('')
const installation_domain = ref('')
const installation_ip = ref('')
const installation_disable_ip_verification = ref(null)
const activity = ref(null)
const product_id = ref(null)
const inactive_days = ref(7)
const deletes_plugins = ref(false)
const is_plugin = ref(false)
const installed_with = ref(null)
const id = ref('')
const version = ref('')
const last_check_in = ref('')

function showDeleteModal() {
    showModal.value = !showModal.value
}

function onClose() {
    showModal.value = false
}

function onDeleted() {
    setTimeout(() => router.push('/installations/list'), 2000)
}

function updateStatesWithData(data) {
    product_title.value = data.product_title || ''
    installation_date.value = data.installation_date || ''
    license_code.value = data.license_code || ''
    license_id.value = data.license_id || ''
    license_order_number.value = data.license_order_number || ''
    license_order_id.value = data.license_order_id ?? null
    client_email.value = data.client_email || ''
    version.value = data.version || ''
    last_check_in.value = data.last_check_in || ''
    client_id.value = data.client_id || ''
    if (data.installation_domain) installation_domain.value = data.installation_domain
    if (data.installation_ip) installation_ip.value = data.installation_ip
    if (data.installation_disable_ip_verification !== undefined) installation_disable_ip_verification.value = data.installation_disable_ip_verification
    if (data.activity !== undefined) activity.value = data.activity
    product_id.value = data.product_id ?? null
    inactive_days.value = data.inactive_days ?? 7
    deletes_plugins.value = !!data.deletes_plugins
    is_plugin.value = !!data.is_plugin
    if (is_plugin.value) tab.value = 'checks'
    installed_with.value = data.installed_with ?? null
    if (data.id) id.value = data.id
}

function getInitialValues(instId) {
    loading.value = true
    axios.get('/api/admin/installationView/' + instId).then(res => {
        updateStatesWithData(res.data.data)
    }).catch(err => errorHandler(err, 'installations-view')).finally(() => {
        loading.value = false
    })
}

const tab = ref('plugins')

const date = (value) => value ? formatDateTime(value) : '—'

const statusTip = computed(() => lang('status_tip').replaceAll(':days', inactive_days.value))

const columns = ['name', 'license_used', 'version', 'last_check_in', 'activity']
const options = {
    filterable: true,
    texts: { noResults: lang('installation_no_plugins'), loading: __('message.loading') },
    templates: {
        // A plain link: this page reads its installation once, when it opens
        name: (f, row) => h('a', { href: `${baseUrl}/admin/installations/${row.id}/view` }, row.name),
        license_used: (f, row) => row.own_license
            ? h(RouterLink, { to: '/licenses/' + row.own_license.id + '/view' }, () => row.own_license.code.match(/.{1,4}/g).join('-'))
            : lang('same_as_product'),
        version: (f, row) => row.version || '—',
        last_check_in: (f, row) => date(row.last_check_in),
        activity: (f, row) => activityBadge(row.activity),
    },
    headings: {
        name: lang('plugin'),
        license_used: lang('license_used'),
        version: lang('version'),
        last_check_in: lang('last_check_in'),
        activity: () => h('span', [lang('status'), ' ', h(Tooltip, { message: statusTip.value, size: 'small' })]),
    },
}

onBeforeMount(() => {
    const path = globalThis.location.pathname
    const installationId = getIdFromUrl(path)
    id.value = installationId
    getInitialValues(installationId)
})
</script>
