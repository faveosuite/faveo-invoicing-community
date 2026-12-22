<template>
    <div>
        <AppAlert componentName="dataTableModal" />
        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title">{{ lang('all_licenses') }}</h4>
                <div class="card-tools">
                    <button type="button" class="btn btn-tool" v-tooltip="__('message.filter')" :aria-label="__('message.filter')" @click="showFilter = !showFilter">
                        <i class="fas fa-filter"></i>
                    </button>
                    <router-link to="/licenses/create" class="btn btn-tool" v-tooltip="lang('create_license')">
                        <i class="fas fa-plus"></i>
                    </router-link>
                </div>
            </div>
            <div class="card-body">
                <div v-if="showFilter" class="card card-light mb-3">
                    <div class="card-body pb-0">
                        <div class="row">
                            <div class="col-md-4">
                                <DynamicSelect name="status" :label="lang('status')" :elements="STATUSES" :searchable="false" :value="form.status" :onChange="(v) => form.status = v" />
                            </div>
                            <div class="col-md-4">
                                <TreeSelect name="product_id" :label="lang('product')" apiEndpoint="/dependency/products?include_hidden=1" dataKey="products" :value="form.product_id" :onChange="(v) => form.product_id = v" />
                            </div>
                            <div class="col-md-4">
                                <DynamicSelect name="installs" :label="lang('installs')" :elements="INSTALLS" :searchable="false" :value="form.installs" :onChange="(v) => form.installs = v" />
                            </div>
                            <div class="col-md-4">
                                <DatePicker name="from" :label="lang('expires_from')" :value="form.from" :onChange="(v) => form.from = v" :placeholder="__('message.select_date')" />
                            </div>
                            <div class="col-md-4">
                                <DatePicker name="till" :label="lang('expires_till')" :value="form.till" :onChange="(v) => form.till = v" :placeholder="__('message.select_date')" />
                            </div>
                        </div>
                    </div>
                    <div class="card-footer d-flex gap-2">
                        <action-button action="apply" type="button" @click="apply" />
                        <action-button action="reset" type="button" @click="reset" />
                    </div>
                </div>

                <DataTable ref="table" :url="endPoint" :dataColumns="dataColumns" :option="options">
                    <template #table-tools>
                        <ColumnSelector
                            :entityType="'licenses'"
                            :pinStart="[]"
                            :pinEnd="['actions']"
                            :labels="options.headings"
                            componentName="dataTableModal"
                            @change="onColumnsChange"
                        />
                    </template>
                    <template #actions="props"><table-actions :data="props.row" /></template>
                </DataTable>
            </div>
        </div>
    </div>
</template>

<script setup>
import { reactive, ref, h } from 'vue'
import { RouterLink } from 'vue-router'
import { lang } from '@/helpers/extraLogics'
import { useDateTime } from '@/core/composables/useDateTime'
import ColumnSelector from '@/components/Reusable/ColumnSelector.vue'
import { useBaseUrl } from '@/core/composables/useBaseUrl'
import { makeRequestAdapter } from '@/helpers/tableUtils'
import DatePicker from '@/components/Reusable/FormField/DatePicker.vue'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'
import TreeSelect from '@/components/Reusable/FormField/TreeSelect.vue'
import { deleteMessage, domainLinks, installsUsed, licenseStatus } from './licenseDisplay.js'

const { formatDate } = useDateTime()

const baseUrl = useBaseUrl()

const endPoint = '/api/admin/viewLicenses'

// report_columns keys (type 'licenses') equal these column names 1:1, so no
// key map is needed — the ColumnSelector emits the names this table uses.
const DEFAULT_COLUMNS = [
    'license_code', 'client_email', 'product_title', 'license_order_number', 'installation_counts',
    'latest_call_backs', 'license_expire_date', 'license_status', 'actions'
]
const dataColumns = ref([...DEFAULT_COLUMNS])

function onColumnsChange(reportKeys) {
    dataColumns.value = reportKeys.length ? [...reportKeys] : [...DEFAULT_COLUMNS]
}

const STATUSES = ['active', 'expired', 'inactive'].map(id => ({ id, name: lang(id) }))
const INSTALLS = ['none', 'free', 'full'].map(id => ({ id, name: lang('installs_' + id) }))

const table = ref(null)
const showFilter = ref(false)
const empty = () => ({ status: null, product_id: null, installs: null, from: null, till: null })
const form = reactive(empty())
const filters = ref({})

function apply() {
    filters.value = Object.fromEntries(Object.entries(form)
        .map(([key, value]) => [key, value?.id ?? value])
        .filter(([, value]) => value))
    table.value?.refresh()
}

function reset() {
    Object.assign(form, empty())
    apply()
}

const options = reactive({
    sortable: ['product_title', 'client_email', 'license_code', 'license_order_number', 'license_expire_date', 'license_status'],
    filterable: ['product_title'],
    requestAdapter: makeRequestAdapter('id', filters),
    responseAdapter({ data }) {
        return {
            data: data.data.data.map(data => {
                data.edit_url = '/licenses/' + data.id + '/edit'
                data.delete_url = baseUrl + '/api/admin/license/delete'
                data.view_url = '/licenses/' + data.id + '/view'
                data.keyVal = 'id'
                data.idVal = data.id
                data.modalMessage = deleteMessage(data.installation_counts)
                return data
            }),
            count: data.data.total
        }
    },
    columnsClasses: {
        license_code: 'lic-code', client_email: 'lic-name', product_title: 'lic-name', license_order_number: 'lic-short',
        installation_counts: 'lic-mid', latest_call_backs: 'lic-mid', license_expire_date: 'lic-short', license_status: 'lic-short',
        license_domain: 'lic-name', license_ip: 'lic-mid', license_date: 'lic-short', call_backs_count: 'lic-short', actions: 'lic-actions',
    },
    templates: {
        license_ip: (f, row) => row.license_ip || '—',
        installation_counts: (f, row) => installsUsed(row.installation_counts, row.license_limit),
        latest_call_backs: (f, row) => row.latest_call_backs ? formatDate(row.latest_call_backs) : '—',
        license_date: (f, row) => formatDate(row.license_date),
        license_expire_date: (f, row) => row.license_expire_date ? formatDate(row.license_expire_date) : lang('never'),
        license_code: (f, row) => {
            if (row.license_code && row.id) {
                return h(RouterLink, { to: '/licenses/' + row.id + '/view' },
                    [row.license_code.match(/.{1,4}/g).join('-')])
            }
            return '—'
        },
        product_title: (f, row) => {
            if (row.product_title && row.product_id) {
                return h(RouterLink, { to: '/products/' + row.product_id + '/edit' }, () => [row.product_title])
            }
            return '—'
        },
        client_email: (f, row) => {
            if (row.client_email) {
                return h(RouterLink, { to: '/users/' + row.client_id }, () => [row.client_email])
            }
            return '—'
        },
        license_domain: (f, row) => {
            return row.license_domain ? h('div', domainLinks(row.license_domain)) : '—'
        },
        license_status: (f, row) => {
            const status = licenseStatus(row)
            return h('span', { class: status.class }, status.label)
        },
        license_order_number: (f, row) => {
            if (!row.license_order_number) return '—'
            if (!row.license_order_id) return row.license_order_number
            return h(RouterLink, { to: '/orders/' + row.license_order_id }, () => row.license_order_number)
        }
    },
    headings: {
        license_code: lang('license_code'),
        client_email: lang('email'),
        product_title: lang('product'),
        license_order_number: lang('order_number'),
        installation_counts: lang('installs'),
        latest_call_backs: lang('last_check_in'),
        license_expire_date: lang('expires'),
        license_status: lang('status'),
        license_domain: lang('license_domain'),
        license_ip: lang('license_ip'),
        license_date: lang('license_date'),
        call_backs_count: lang('license_checks'),
        actions: lang('actions'),
    },
})
</script>

<style scoped>
/* Fixed widths, so the nine default columns fit a laptop screen without scrolling sideways */
:deep(.VueTables__table) { table-layout: fixed; }
:deep(td) { overflow-wrap: anywhere; }
:deep(.lic-code)    { width: 175px; }
:deep(.lic-name)    { width: 150px; }
:deep(.lic-mid)     { width: 119px; }
:deep(.lic-short)   { width: 112px; }
:deep(.lic-actions) { width: 171px; }
</style>
