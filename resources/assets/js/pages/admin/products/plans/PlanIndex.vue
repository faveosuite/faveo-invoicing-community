<template>
    <div>
        <AppAlert componentName="plans-index" />
        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title">
                    {{ __('message.plans') }}
                    <ToolTip :message="__('message.pricing_list_help')" size="small" />
                </h4>
            </div>
            <div class="card-body">
                <DataTable :url="apiUrl" :dataColumns="columns" :option="tableOptions" />
            </div>
        </div>
    </div>
</template>

<script setup>
import { h, reactive } from 'vue'
import { RouterLink } from 'vue-router'
import ToolTip from '@/components/Reusable/Tooltip.vue'
import { makeRequestAdapter } from '@/helpers/tableUtils'

// One row per product: what it sells (its billing options), in which currencies, and what needs fixing.
const apiUrl = '/pricing/products'
const columns = ['name', 'group', 'terms', 'currencies', 'warnings', 'action']

const badge = t => h('span', {
    class: ['badge me-1', t.status ? (t.is_trial ? 'bg-info' : 'bg-success') : 'bg-light text-muted border'],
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
        group:      (f, row) => row.group_id && row.group ? h(RouterLink, { to: `/products/groups/${row.group_id}/pricing`, title: __('message.pricing_compare') }, () => row.group) : '—',
        terms:      (f, row) => row.terms.length ? h('span', row.terms.map(badge)) : h('span', { class: 'text-muted' }, __('message.pricing_no_options')),
        currencies: (f, row) => row.currencies.join(', ') || '—',
        warnings:   (f, row) => row.warnings
            ? h('span', { class: 'badge bg-warning text-dark' }, [h('i', { class: 'fas fa-triangle-exclamation me-1', 'aria-hidden': 'true' }), String(row.warnings)])
            : h('span', { class: 'text-success' }, h('i', { class: 'fas fa-check', 'aria-label': __('message.pricing_no_issues') })),
        action:     (f, row) => h(RouterLink, { to: `/products/${row.id}/pricing`, class: 'btn btn-light table_btn', title: __('message.pricing_edit') }, () => h('i', { class: 'fas fa-edit' })),
    },
    sortable: [],
    filterable: true,
    requestAdapter: makeRequestAdapter('name'),
})
</script>
