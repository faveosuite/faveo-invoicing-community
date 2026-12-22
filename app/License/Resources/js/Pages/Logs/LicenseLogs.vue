<template>
    <div>
        <AppAlert componentName="license-logs" />
        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title">{{ __('message.license_logs') }}</h4>
                <div class="card-tools">
                    <button type="button" class="btn btn-tool" v-tooltip="__('message.filter')" :aria-label="__('message.filter')" @click="showFilter = !showFilter">
                        <i class="fas fa-filter"></i>
                    </button>
                </div>
            </div>

            <div class="card-body">
                <ul class="nav nav-tabs mb-4">
                    <li v-for="name in Object.keys(TABS)" :key="name" class="nav-item">
                        <a href="#" class="nav-link" :class="{ active: tab === name }" @click.prevent="openTab(name)">
                            {{ __(`message.license_logs_${name}`) }}
                            <Tooltip :message="__(`message.license_logs_${name}_hint`)" size="small" />
                        </a>
                    </li>
                </ul>

                <div v-if="showFilter" class="card card-light mb-3">
                    <div class="card-body pb-0">
                        <div class="row">
                            <div class="col-md-3">
                                <DatePicker name="from" :label="__('message.from_date')" :value="form.from" :onChange="(v) => form.from = v" :placeholder="__('message.select_date')" />
                            </div>
                            <div class="col-md-3">
                                <DatePicker name="till" :label="__('message.till_date')" :value="form.till" :onChange="(v) => form.till = v" :placeholder="__('message.select_date')" />
                            </div>
                            <div class="col-md-3">
                                <TreeSelect name="product_id" :label="__('message.product')" apiEndpoint="/dependency/products" dataKey="products" :value="form.product_id" :onChange="(v) => form.product_id = v" />
                            </div>
                            <div v-for="(choices, key) in TABS[tab].choices" :key="`${tab}-${key}`" class="col-md-3">
                                <DynamicSelect :name="key" :label="__(key === 'reason' ? 'message.license_logs_reason' : `message.${key}`)" :elements="choices ?? undefined" :apiEndpoint="choices ? undefined : `/api/admin/license-logs/${key}s`" :dataKey="`${key}s`" :value="form[key]" :onChange="(v) => form[key] = v" />
                            </div>
                        </div>
                    </div>
                    <div class="card-footer d-flex gap-2">
                        <action-button action="apply" type="button" @click="apply" />
                        <action-button action="reset" type="button" @click="reset" />
                    </div>
                </div>

                <DataTable :key="tab" ref="table" :url="`/api/admin/license-logs/${TABS[tab].url}`" :dataColumns="TABS[tab].columns" :option="options" />
            </div>
        </div>

        <AppModal :showModal="!!openRow" :onClose="() => openRow = null" :showControls="false">
            <template #title><h4>{{ openRow?.explanation.title }}</h4></template>
            <template #fields><RefusalDetails v-if="openRow" :row="openRow" @close="openRow = null" /></template>
        </AppModal>
    </div>
</template>

<script setup>
import { computed, h, reactive, ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { useDateTime } from '@/core/composables/useDateTime'
import { makeRequestAdapter } from '@/helpers/tableUtils'
import Tooltip from '@/components/Reusable/Tooltip.vue'
import DatePicker from '@/components/Reusable/FormField/DatePicker.vue'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'
import TreeSelect from '@/components/Reusable/FormField/TreeSelect.vue'
import RefusalDetails from './RefusalDetails.vue'

const { formatDateTime } = useDateTime()
const route = useRoute()
const router = useRouter()

const OWNER = ['customer', 'order_number', 'license_code', 'product']
const TABS = {
    check_ins: { url: 'check-ins', columns: ['date', ...OWNER, 'domain', 'ip'], choices: {} },
    refused: {
        url: 'refused',
        columns: ['date', 'reason', ...OWNER, 'domain', 'ip'],
        choices: { reason: null }, // read from the server
    },
    downloads: {
        url: 'downloads',
        columns: ['date', 'type', 'product', 'version', 'path', 'ip', 'customer', 'order_number', 'license_code'],
        choices: { type: ['check', 'download'].map(id => ({ id, name: __(`message.license_logs_type_${id}`) })) },
    },
}

// The tab and the search live in the URL, so a link can open e.g. one license's refusals.
const tab = computed(() => Object.hasOwn(TABS, route.query.tab) ? route.query.tab : 'check_ins')
const table = ref(null)
const openRow = ref(null)

const showFilter = ref(false)
const empty = () => ({ from: null, till: null, product_id: null, reason: null, type: null })
const form = reactive(empty())
const filters = ref({})

function apply() {
    filters.value = Object.fromEntries(Object.entries(form)
        .filter(([key]) => ['from', 'till', 'product_id'].includes(key) || key in TABS[tab.value].choices)
        .map(([key, value]) => [key, value?.id ?? value])
        .filter(([, value]) => value))
    table.value?.refresh()
}

function reset() {
    Object.assign(form, empty())
    apply()
}

function openTab(name) {
    if (name === tab.value) return
    // A type or reason belongs to its tab; dates, product and search stay.
    Object.assign(form, { reason: null, type: null })
    filters.value = Object.fromEntries(Object.entries(filters.value).filter(([key]) => ['from', 'till', 'product_id'].includes(key)))
    router.replace({ query: { tab: name, q: route.query.q } })
}

const link = (to, text) => h(RouterLink, { to }, () => text)
const codeText = (code) => code.match(/.{1,4}/g).join('-')

const options = {
    sortable: ['date'],
    filterable: true,
    syncUrl: true,
    searchPlaceholder: __('message.license_logs_search'),
    requestAdapter: makeRequestAdapter('date', filters),
    columnsClasses: {
        date: 'dt-date', reason: 'dt-text', customer: 'dt-email', order_number: 'dt-number', license_code: 'dt-license',
        product: 'dt-name', domain: 'dt-text', path: 'dt-text', ip: 'dt-code', version: 'dt-code', type: 'dt-status',
    },
    headings: {
        date: __('message.date'), reason: __('message.license_logs_reason'), customer: __('message.customer'), order_number: __('message.order_no'),
        license_code: __('message.license_logs_field_license_code'), product: __('message.product'), domain: __('message.license_logs_domain'),
        path: __('message.license_logs_path'), ip: __('message.license_logs_field_ip'), version: __('message.version'),
        type: __('message.type'),
    },
    templates: {
        date: (f, row) => formatDateTime(row.date),
        customer: (f, row) => row.customer ? link('/users/' + row.customer_id, row.customer) : '—',
        order_number: (f, row) => row.order_id ? link('/orders/' + row.order_id, row.order_number) : '—',
        // A code we don't know is shown too, without a link: it is what the customer typed.
        license_code: (f, row) => {
            if (!row.license_code) return '—'
            return row.license_id ? link('/licenses/' + row.license_id + '/view', codeText(row.license_code)) : codeText(row.license_code)
        },
        product: (f, row) => row.product || '—',
        domain: (f, row) => row.domain ? h('a', { href: 'https://' + row.domain, target: '_blank', rel: 'noopener noreferrer', class: 'text-break' }, row.domain) : '—',
        path: (f, row) => h('span', { class: 'text-break' }, row.path || '—'),
        ip: (f, row) => row.ip || '—',
        version: (f, row) => row.version ? link('/versions/' + row.version_id + '/view', row.version) : '—',
        type: (f, row) => __(`message.license_logs_type_${row.type}`),
        // Opens what happened and the solution
        reason: (f, row) => h('div', [
            h('button', { type: 'button', class: 'btn btn-link p-0 text-start text-decoration-none', onClick: () => { openRow.value = row } }, row.explanation.title),
            row.attempts > 1 ? h('div', { class: 'small text-muted' }, __('message.license_logs_attempts', { count: row.attempts })) : null,
        ]),
    },
}
</script>
