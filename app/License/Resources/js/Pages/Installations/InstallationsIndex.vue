<template>
    <div>
        <AppAlert componentName="dataTableModal" />
        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title">{{ lang('all_installations') }}</h4>
                <div class="card-tools">
                    <button type="button" class="btn btn-tool" v-tooltip="__('message.filter')" :aria-label="__('message.filter')" @click="showFilter = !showFilter">
                        <i class="fas fa-filter"></i>
                    </button>
                </div>
            </div>
            <div class="card-body">
                <div v-if="showFilter" class="card card-light mb-3">
                    <div class="card-body pb-0">
                        <div class="row">
                            <div class="col-md-3">
                                <DynamicSelect name="activity" :label="lang('status')" :elements="STATUSES" :searchable="false" :value="form.activity" :onChange="(v) => form.activity = v" />
                            </div>
                            <div class="col-md-3">
                                <TreeSelect name="product_id" :label="lang('product')" apiEndpoint="/dependency/products?include_hidden=1" dataKey="products" :value="form.product_id" :onChange="onProduct" />
                            </div>
                            <div class="col-md-3">
                                <!-- Version numbers belong to a product: a new product loads its own -->
                                <DynamicSelect :key="`version-${productId}`" name="version" :label="lang('version')" :apiEndpoint="`/dependency/order-versions${productId ? `?product_id=${productId}` : ''}`" dataKey="versions" :value="form.version" :onChange="(v) => form.version = v" />
                            </div>
                            <div class="col-md-3">
                                <DynamicSelect name="plugins" :label="lang('show_plugins')" :tooltip="lang('show_plugins_tip')" :elements="YES_NO" :searchable="false" :clearable="false" :value="form.plugins" :onChange="(v) => form.plugins = v" />
                            </div>
                            <div class="col-md-3">
                                <DatePicker name="from" :label="lang('check_in_from')" :value="form.from" :onChange="(v) => form.from = v" :placeholder="__('message.select_date')" />
                            </div>
                            <div class="col-md-3">
                                <DatePicker name="till" :label="lang('check_in_till')" :value="form.till" :onChange="(v) => form.till = v" :placeholder="__('message.select_date')" />
                            </div>
                        </div>
                    </div>
                    <div class="card-footer d-flex gap-2">
                        <action-button action="apply" type="button" @click="apply" />
                        <action-button action="reset" type="button" @click="reset" />
                    </div>
                </div>

                <DataTable ref="table" :url="endPoint" :dataColumns="columns" :option="options">
                    <template #table-tools>
                        <ColumnSelector entityType="installations" :pinStart="[]" :pinEnd="['actions']" :labels="options.headings" componentName="dataTableModal" @change="onColumnsChange" />
                    </template>
                    <template #actions="props"><table-actions :data="props.row" /></template>
                </DataTable>
            </div>
        </div>
    </div>
</template>

<script setup>
import { computed, reactive, ref, h } from 'vue'
import { RouterLink } from 'vue-router'
import { lang } from '@/helpers/extraLogics'
import { useDateTime } from '@/core/composables/useDateTime'
import { useBaseUrl } from '@/core/composables/useBaseUrl'
import { makeRequestAdapter } from '@/helpers/tableUtils'
import ColumnSelector from '@/components/Reusable/ColumnSelector.vue'
import DatePicker from '@/components/Reusable/FormField/DatePicker.vue'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'
import TreeSelect from '@/components/Reusable/FormField/TreeSelect.vue'
import { activityBadge } from './installationDisplay'

const { formatDate } = useDateTime()

const baseUrl = useBaseUrl()

const endPoint = '/api/admin/viewInstallations'

const DEFAULT_COLUMNS = ['installation_domain', 'product_title', 'order_number', 'client_email', 'version', 'last_check_in', 'activity', 'actions']
const columns = ref([...DEFAULT_COLUMNS])

function onColumnsChange(keys) {
    columns.value = keys.length ? [...keys] : [...DEFAULT_COLUMNS]
}

const STATUSES = ['active', 'inactive', 'blocked'].map(id => ({ id, name: lang(id) }))
const YES_NO = [{ id: 0, name: lang('no') }, { id: 1, name: lang('yes') }]

const table = ref(null)
const showFilter = ref(false)
const empty = () => ({ activity: null, product_id: null, version: null, plugins: YES_NO[0], from: null, till: null })
const form = reactive(empty())
const filters = ref({})
const productId = computed(() => form.product_id?.id ?? form.product_id)

function onProduct(value) {
    form.product_id = value
    form.version = null
}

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

const pluginsText = (count) => count === 1 ? lang('installation_plugins_one') : lang('installation_plugins_count').replace(':count', count)

const options = reactive({
    sortable: ['installation_domain', 'product_title', 'version', 'installation_date', 'last_check_in'],
    filterable: ['product_title'],
    requestAdapter: makeRequestAdapter('last_check_in', filters),
    responseAdapter({ data }) {
        return {
            data: data.data.data.map(data => {
                data.edit_url = '/installations/' + data.id + '/edit'
                data.delete_url = baseUrl + '/api/admin/installations/delete'
                data.view_url = '/installations/' + data.id + '/view'
                data.keyVal = 'id'
                data.idVal = data.id
                if (data.deletes_plugins) data.modalMessage = 'installation_delete_confirm'
                return data
            }),
            count: data.data.total
        }
    },
    columnsClasses: {
        product_title: 'dt-name',
        order_number: 'dt-code',
        client_email: 'dt-name',
        installation_ip: 'dt-code',
        version: 'dt-code',
        license: 'dt-license',
        installation_domain: 'dt-name',
        installation_date: 'dt-date',
        last_check_in: 'dt-number',
        activity: 'dt-badge',
        actions: 'dt-action',
    },
    templates: {
        installation_date: (f, row) => formatDate(row.installation_date),
        product_title: (f, row) => {
            if (!row.product_title || !row.product_id) return '—'
            const product = h(RouterLink, { to: '/products/' + row.product_id + '/edit' }, () => [row.product_title])
            if (!row.plugins_count) return product
            // The plugins are listed on the installation's own page
            return h('div', [product, h(RouterLink, { to: '/installations/' + row.id + '/view', class: 'd-block small text-muted' }, () => pluginsText(row.plugins_count))])
        },
        order_number: (f, row) => row.order_id ? h(RouterLink, { to: '/orders/' + row.order_id }, () => row.order_number) : row.order_number || '—',
        client_email: (f, row) => row.client_email ? h(RouterLink, { to: '/users/' + row.client_id, class: 'text-break' }, () => row.client_email) : '—',
        installation_ip: (f, row) => row.installation_ip || '—',
        version: (f, row) => row.version || '—',
        license: (f, row) => {
            if (row.license_code && row.license_id) {
                return h(RouterLink, { to: '/licenses/' + row.license_id + '/view' },
                    () => [row.license_code.match(/.{1,4}/g).join('-')])
            }
            return '—'
        },
        installation_domain: (f, row) => row.installation_domain
            ? h('a', { href: 'https://' + row.installation_domain, target: '_blank', rel: 'noopener noreferrer', class: 'text-break' }, row.installation_domain)
            : '—',
        last_check_in: (f, row) => row.last_check_in ? formatDate(row.last_check_in) : '—',
        activity: (f, row) => activityBadge(row.activity),
    },
    headings: {
        product_title: lang('product'),
        order_number: lang('order_number'),
        version: lang('version'),
        license: lang('license_code'),
        installation_domain: lang('domain'),
        installation_ip: lang('ip'),
        client_email: lang('email'),
        installation_date: lang('installation_date'),
        last_check_in: lang('last_check_in'),
        activity: lang('status'),
        actions: lang('actions')
    },
})
</script>
