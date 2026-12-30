<template>
    <div>
        <AppAlert componentName="dataTableModal" />
        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title">{{ lang('all_versions') }}</h4>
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
                            <div class="col-md-4">
                                <TreeSelect name="product_id" :label="lang('product')" apiEndpoint="/dependency/products?include_hidden=1" dataKey="products" :value="form.product_id" :onChange="(v) => form.product_id = v" />
                            </div>
                            <div class="col-md-4">
                                <DynamicSelect name="release_type" :label="__('message.release_type')" :elements="TYPES" :searchable="false" :value="form.release_type" :onChange="(v) => form.release_type = v" />
                            </div>
                            <div class="col-md-4">
                                <DynamicSelect name="visibility" :label="lang('visibility')" :elements="VISIBILITIES" :searchable="false" :value="form.visibility" :onChange="(v) => form.visibility = v" />
                            </div>
                            <div class="col-md-4">
                                <DatePicker name="from" :label="lang('released_from')" :value="form.from" :onChange="(v) => form.from = v" :placeholder="__('message.select_date')" />
                            </div>
                            <div class="col-md-4">
                                <DatePicker name="till" :label="lang('released_till')" :value="form.till" :onChange="(v) => form.till = v" :placeholder="__('message.select_date')" />
                            </div>
                        </div>
                    </div>
                    <div class="card-footer d-flex gap-2">
                        <action-button action="apply" type="button" @click="apply" />
                        <action-button action="reset" type="button" @click="reset" />
                    </div>
                </div>

                <DataTable ref="table" url="/api/admin/viewVersions" :dataColumns="columns" :option="options">
                    <template #bulk-actions>
                        <BulkActionIcons v-if="selected.length > 0" :actions="[{ icon: 'fas fa-trash', label: __('message.Delete'), onClick: () => deleting = [...selected] }]" />
                    </template>
                    <template #actions="props">
                        <div class="d-flex align-items-center gap-1 text-nowrap">
                            <table-actions :data="props.row" />
                            <button type="button" class="btn btn-light table_btn" v-tooltip="__('message.Delete')" :aria-label="__('message.Delete') + ' ' + props.row.version_number" @click="deleting = [props.row.id]">
                                <i class="fas fa-trash"></i>
                            </button>
                        </div>
                    </template>
                </DataTable>
            </div>
        </div>

        <VersionDeleteModal v-if="deleting" :ids="deleting" :onClose="() => deleting = null" componentName="dataTableModal"
                            @deleted="() => { selected = []; table?.refresh() }" />
    </div>
</template>

<script setup>
import { h, reactive, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { lang } from '@/helpers/extraLogics'
import { useDateTime } from '@/core/composables/useDateTime'
import { makeRequestAdapter } from '@/helpers/tableUtils'
import { useTableSelection } from '@/core/composables/useTableSelection'
import BulkActionIcons from '@/components/Reusable/BulkActionIcons.vue'
import VersionDeleteModal from '@/components/Reusable/VersionDeleteModal.vue'
import DatePicker from '@/components/Reusable/FormField/DatePicker.vue'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'
import TreeSelect from '@/components/Reusable/FormField/TreeSelect.vue'
import { RELEASE_TYPES, headingWithTip, releaseType, sites, visibility } from './versionDisplay.js'

const { formatDate } = useDateTime()

const TYPES = RELEASE_TYPES.map(id => ({ id, name: releaseType(id) }))
const VISIBILITIES = ['public', 'private'].map(id => ({ id, name: visibility(id === 'private') }))

const table = ref(null)
const { selected, allSelected, toggleRow, toggleAll } = useTableSelection(table)
const deleting = ref(null)
const showFilter = ref(false)
const empty = () => ({ product_id: null, release_type: null, visibility: null, from: null, till: null })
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

const columns = ['select', 'version_number', 'product_title', 'release_type', 'private', 'installed_on', 'downloads', 'version_date', 'actions']

const options = {
    sortable: ['product_title', 'release_type', 'downloads', 'version_date'],
    filterable: true,
    requestAdapter: makeRequestAdapter('id', filters),
    responseAdapter({ data }) {
        return {
            data: data.data.data.map(row => ({
                ...row,
                view_url: '/versions/' + row.id + '/view',
                edit_url: '/products/' + row.product_id + '/versions/' + row.id + '/edit',
                keyVal: 'id',
                idVal: row.id,
            })),
            count: data.data.total
        }
    },
    columnsClasses: {
        select: 'dt-select',
        version_number: 'dt-date', product_title: 'dt-name', release_type: 'dt-status', private: 'dt-country',
        installed_on: 'dt-number', downloads: 'dt-number', version_date: 'dt-country', actions: 'dt-mobile',
    },
    templates: {
        select: (f, row) => h('input', { type: 'checkbox', 'aria-label': row.version_number, checked: selected.value.includes(row.id), onChange: () => toggleRow(row.id) }),
        // The badges appear only on a version something is wrong with
        version_number: (f, row) => h('span', [
            h(RouterLink, { to: '/versions/' + row.id + '/view' }, () => row.version_number || '—'),
            row.active ? null : h('span', { class: 'badge bg-secondary ms-2', title: lang('version_inactive_tip') }, lang('inactive')),
            row.has_file ? null : h('span', { class: 'badge bg-warning text-dark ms-2', title: lang('no_file_tip') }, lang('no_file')),
        ]),
        product_title: (f, row) => row.product_title
            ? h(RouterLink, { to: '/products/' + row.product_id + '/edit' }, () => row.product_title)
            : '—',
        release_type: (f, row) => releaseType(row.release_type),
        private: (f, row) => visibility(row.private),
        installed_on: (f, row) => row.installed_on ? sites(row.installed_on) : '—',
        downloads: (f, row) => row.downloads || '—',
        version_date: (f, row) => formatDate(row.version_date),
    },
    headings: {
        select: () => h('input', { type: 'checkbox', 'aria-label': __('message.select_all'), checked: allSelected.value, onChange: toggleAll }),
        version_number: lang('version'),
        product_title: lang('product'),
        release_type: __('message.release_type'),
        private: headingWithTip(lang('visibility'), lang('visibility_tip')),
        installed_on: headingWithTip(lang('installed_on'), lang('installed_on_tip')),
        downloads: headingWithTip(lang('version_downloads'), lang('version_downloads_tip')),
        version_date: lang('release_date'),
        actions: lang('actions'),
    },
}
</script>
