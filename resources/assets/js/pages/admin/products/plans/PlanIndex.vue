<template>
    <div>
        <AppAlert componentName="plans-index" />
        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title">
                    {{ __('message.plans') }}
                    <ToolTip :message="__('message.pricing_list_help')" size="small" />
                </h4>
                <div class="card-tools">
                    <button type="button" class="btn btn-tool" v-tooltip="__('message.filter')" :aria-label="__('message.filter')" @click="showFilter = !showFilter">
                        <i class="fas fa-filter"></i>
                    </button>
                </div>
            </div>
            <div class="card-body">
                <TableFilter v-if="showFilter" @apply="applyFilters" @reset="resetFilters">
                    <div class="col-md-4">
                        <DynamicSelect name="group" :label="__('message.group')" apiEndpoint="/dependency/product-groups" dataKey="product_groups" :value="form.group" :onChange="v => form.group = v" />
                    </div>
                    <div class="col-md-4">
                        <DynamicSelect name="sale" :label="__('message.pricing_billing_options')" :elements="SALE" :searchable="false" :value="form.sale" :onChange="v => form.sale = v" />
                    </div>
                    <div class="col-md-4">
                        <DynamicSelect name="currency" :label="__('message.currency')" apiEndpoint="/dependency/currencies" dataKey="currencies" :value="form.currency" :onChange="v => form.currency = v" />
                    </div>
                </TableFilter>

                <DataTable ref="dtRef" :url="apiUrl" :dataColumns="columns" :option="tableOptions">
                    <template #table-tools>
                        <ColumnSelector entityType="plans" :pinStart="[]" :labels="tableOptions.headings" componentName="plans-index" @change="onColumnsChange" />
                    </template>
                </DataTable>
            </div>
        </div>
    </div>
</template>

<script setup>
import { h, reactive, ref } from 'vue'
import { RouterLink } from 'vue-router'
import ToolTip from '@/components/Reusable/Tooltip.vue'
import ColumnSelector from '@/components/Reusable/ColumnSelector.vue'
import TableFilter from '@/components/Reusable/TableFilter.vue'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'
import { useTableFilters } from '@/core/composables/useTableFilters'
import { makeRequestAdapter } from '@/helpers/tableUtils'

// One row per product: what it sells (its billing options), in which currencies, and what needs fixing.
const apiUrl = '/pricing/products'
const dtRef = ref(null)
const SALE = [{ id: 'on', name: __('message.pricing_on_sale') }, { id: 'off', name: __('message.pricing_off_sale_state') }]
const { showFilter, form, filters, applyFilters, resetFilters } = useTableFilters(dtRef, ['group', 'sale', 'currency'])

// Same names as this list's report_columns, so the column picker's choice is used as is
const DEFAULT_COLUMNS = ['name', 'group', 'terms', 'currencies', 'warnings', 'action']
const columns = ref([...DEFAULT_COLUMNS])

function onColumnsChange(keys) {
    columns.value = keys.length ? keys : [...DEFAULT_COLUMNS]
}

function badgeColour(t) {
    if (!t.status) return 'bg-light text-muted border'
    return t.is_trial ? 'bg-info' : 'bg-success'
}

const badge = t => h('span', {
    class: ['badge me-1', badgeColour(t)],
    title: t.status ? __('message.pricing_on_sale') : __('message.pricing_off'),
}, t.name)

const tableOptions = reactive({
    headings: {
        name:       __('message.product'),
        group:      __('message.group'),
        terms:      __('message.pricing_billing_options'),
        currencies: __('message.currency'),
        warnings:   __('message.pricing_issues'),
        action:     __('message.actions'),
    },
    columnsClasses: { name: 'dt-name', group: 'dt-name', terms: 'dt-text', currencies: 'dt-code', warnings: 'dt-code', action: 'dt-action' },
    templates: {
        name:       (f, row) => h('span', [row.name, row.hidden ? h('span', { class: 'badge bg-light text-dark border ms-1' }, __('message.hidden')) : null]),
        group:      (f, row) => row.group_id && row.group ? h(RouterLink, { to: `/products/groups/${row.group_id}/edit` }, () => row.group) : '—',
        terms:      (f, row) => row.terms.length ? h('span', row.terms.map(badge)) : h('span', { class: 'text-muted' }, __('message.pricing_no_options')),
        currencies: (f, row) => row.currencies.join(', ') || '—',
        warnings:   (f, row) => row.warnings
            ? h('span', { class: 'badge bg-warning text-dark' }, [h('i', { class: 'fas fa-triangle-exclamation me-1', 'aria-hidden': 'true' }), String(row.warnings)])
            : h('span', { class: 'text-success' }, h('i', { class: 'fas fa-check', 'aria-label': __('message.pricing_no_issues') })),
        action:     (f, row) => h(RouterLink, { to: `/products/${row.id}/pricing`, class: 'btn btn-light table_btn', title: __('message.pricing_edit') }, () => h('i', { class: 'fas fa-edit' })),
    },
    sortable: [],
    filterable: true,
    requestAdapter: makeRequestAdapter('name', filters),
})
</script>
