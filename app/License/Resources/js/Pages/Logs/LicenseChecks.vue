<template>
    <!-- A new choice starts the table again, on its first page -->
    <DataTable :key="`${filters.by}-${filters.result}`" :url="url" :dataColumns="columns" :option="options">
        <template #table-tools>
            <select v-if="!onlyOneProduct" v-model="filters.by" class="form-select w-auto" :aria-label="lang('checked_by')">
                <option value="">{{ lang('checked_by_all') }}</option>
                <option value="product">{{ lang('checked_by_product') }}</option>
                <option value="plugins">{{ lang('checked_by_plugins') }}</option>
            </select>
            <select v-model="filters.result" class="form-select w-auto" :aria-label="lang('result')">
                <option value="">{{ lang('result_all') }}</option>
                <option value="approved">{{ lang('result_approved') }}</option>
                <option value="refused">{{ lang('result_refused') }}</option>
            </select>
        </template>
    </DataTable>

    <AppModal :showModal="!!refusal" :onClose="() => refusal = null" :showControls="false">
        <template #title><h4>{{ refusal?.explanation.title }}</h4></template>
        <template #fields><RefusalDetails v-if="refusal" :row="refusal" @close="refusal = null" /></template>
    </AppModal>
</template>

<script setup>
import { h, ref } from 'vue'
import { lang } from '@/helpers/extraLogics'
import { useDateTime } from '@/core/composables/useDateTime'
import { makeRequestAdapter } from '@/helpers/tableUtils'
import RefusalDetails from './RefusalDetails.vue'

const props = defineProps({
    url: { type: String, required: true },
    showDomain: { type: Boolean, default: false },
    onlyOneProduct: { type: Boolean, default: false },
})

const { formatDateTime } = useDateTime()

const filters = ref({ by: '', result: '' })
const refusal = ref(null) // the refused check whose reason is open

const columns = ['date', 'product', 'approved', 'reason', ...(props.showDomain ? ['domain'] : []), 'ip']
const options = {
    sortable: ['date'],
    requestAdapter: makeRequestAdapter('date', filters),
    texts: { noResults: lang('no_license_checks'), loading: __('message.loading') },
    templates: {
        date: (f, row) => row.date ? formatDateTime(row.date) : '—',
        product: (f, row) => row.product || '—',
        approved: (f, row) => h('span', { class: row.approved ? 'badge bg-success' : 'badge bg-danger' }, lang(row.approved ? 'result_approved' : 'result_refused')),
        // Opens what happened and the solution
        reason: (f, row) => {
            if (!row.explanation) return '—'
            const { title } = row.explanation
            return h('button', { type: 'button', class: 'btn btn-link p-0 text-start text-decoration-none', onClick: () => { refusal.value = row } },
                row.attempts > 1 ? `${title} (${__('message.license_logs_attempts', { count: row.attempts })})` : title)
        },
        domain: (f, row) => h('span', { class: 'text-break' }, row.domain || '—'),
        ip: (f, row) => row.ip || '—',
    },
    headings: { date: lang('date'), product: lang('checked_by'), approved: lang('result'), reason: lang('refused_why'), domain: lang('domain'), ip: lang('ip') },
}
</script>
