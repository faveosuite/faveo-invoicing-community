<template>
    <div>
        <!-- One card: template sets and the one email layout every template is sent in -->
        <div class="card card-light">
            <div class="card-header"><h4 class="card-title">{{ __('message.email_templates') }}</h4></div>
            <div class="card-body">
        <ul class="nav nav-tabs mb-4">
            <li v-for="t in TABS" :key="t.key" class="nav-item">
                <a class="nav-link" :class="{ active: tab === t.key }" href="#" @click.prevent="openTab(t.key)">
                    <i :class="t.icon + ' me-1'"></i>{{ t.label }}
                </a>
            </li>
        </ul>

        <!-- The layout stays mounted once opened, so unsaved changes survive switching tabs -->
        <EmailLayout v-if="layoutOpened" v-show="tab === 'layout'" />

        <div v-show="tab === 'sets'">
        <AppAlert :componentName="COMPONENT" />
        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title">{{ __('message.template_sets') }}</h4>
                <div class="card-tools">
                    <button type="button" class="btn btn-tool" @click="openCreate">
                        <i class="fas fa-plus me-1"></i>{{ __('message.create_template_set') }}
                    </button>
                </div>
            </div>

            <div class="card-body">
                <DataTable ref="dtRef" url="/notify/template-sets" :dataColumns="columns" :option="tableOptions" />
            </div>
        </div>

        </div>
            </div>
        </div>

        <AppModal :showModal="creating" :onClose="() => creating = false" :showCloseBtn="false">
            <template #title><h4>{{ __('message.create_template_set') }}</h4></template>
            <template #alert><AppAlert :componentName="MODAL" /></template>
            <template #fields>
                <TextField name="name" :label="__('message.name')" :required="true" :value="form.name"
                           :onChange="val => form.name = val" :error="errors.name" />
                <DynamicSelect name="template_language" :label="__('message.language')" :required="true" :searchable="true"
                               :elements="options.languages" :value="form.language" :onChange="val => form.language = val"
                               :error="errors.template_language" />
                <DynamicSelect name="parent_template_set" :label="__('message.clone_from')" :required="true"
                               :elements="options.sets" :value="form.parent" :onChange="val => form.parent = val"
                               :error="errors.parent_template_set" />
            </template>
            <template #controls>
                <action-button action="cancel" @click="creating = false" />
                <action-button action="save" :loading="saving" @click="createSet" />
            </template>
        </AppModal>

        <DeleteModal
            v-if="deleting"
            :showModal="true"
            :onClose="() => deleting = null"
            :deleteUrl="`/notify/template-sets/${deleting.id}`"
            :message="__('message.delete_template_set_confirm')"
            :componentName="COMPONENT"
            @deleted="() => { deleting = null; dtRef?.refresh() }"
        />
    </div>
</template>

<script setup>
import { h, ref, reactive, computed } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import EmailLayout from './EmailLayout.vue'
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import { makeRequestAdapter } from '@/helpers/tableUtils'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'
import DeleteModal from '@/components/Reusable/DeleteModal.vue'

// Tabs: ?tab=layout opens the layout (old /settings/email/layout links land there too)
const TABS = [
    { key: 'sets',   icon: 'fas fa-file-lines', label: __('message.template_sets') },
    { key: 'layout', icon: 'fas fa-palette',    label: __('message.email_layout') },
]
const route = useRoute()
const router = useRouter()
const tab = computed(() => (route.query.tab === 'layout' ? 'layout' : 'sets'))
const layoutOpened = ref(tab.value === 'layout')
function openTab(key) {
    if (key === 'layout') layoutOpened.value = true
    router.replace({ query: { ...route.query, tab: key === 'sets' ? undefined : key } })
}

const COMPONENT = 'email-template-sets'
const MODAL = 'email-template-set-create'

const dtRef = ref(null)
const creating = ref(false)
const saving = ref(false)
const deleting = ref(null)
const errors = ref({})
const form = reactive({ name: '', language: null, parent: null })
const options = reactive({ languages: [], sets: [] })

const columns = ['name', 'template_language', 'active', 'action']

const button = (icon, title, onClick, cls = 'btn-light') =>
    h('button', { type: 'button', class: `btn ${cls} table_btn ms-1`, title, onClick }, h('i', { class: icon }))

const tableOptions = reactive({
    headings: {
        name: __('message.name'),
        template_language: __('message.language'),
        active: __('message.status'),
        action: __('message.action'),
    },
    columnsClasses: { action: 'dt-action' },
    templates: {
        name: (_, row) => h('span', [
            row.name,
            row.is_default ? h('span', { class: 'badge bg-secondary ms-2' }, __('message.default')) : null,
        ]),
        template_language: (_, row) => `${row.language_name} (${row.template_language})`,
        active: (_, row) => h('span', { class: `badge ${row.active ? 'bg-success' : 'bg-danger'}` },
            row.active ? __('message.active') : __('message.inactive')),
        action: (_, row) => h('div', { class: 'text-nowrap' }, [
            h(RouterLink, { class: 'btn btn-light table_btn', title: __('message.view_templates'), to: `/settings/email/template-sets/${row.id}/templates` },
                () => h('i', { class: 'fas fa-eye' })),
            button(row.active ? 'fas fa-toggle-on' : 'fas fa-toggle-off', row.active ? __('message.deactivate') : __('message.activate'), () => toggle(row)),
            !row.is_default && !row.active ? button('fas fa-trash', __('message.delete'), () => deleting.value = row) : null,
        ]),
    },
    sortable: ['name', 'template_language', 'active'],
    filterable: true,
    requestAdapter: makeRequestAdapter('name'),
    orderBy: { column: 'name', ascending: true },
})

async function toggle(row) {
    try {
        const res = await http.patch(`/notify/template-sets/${row.id}/change-status`)
        successHandler(res, COMPONENT)
        dtRef.value?.refresh()
    } catch (e) {
        errorHandler(e, COMPONENT)
    }
}

async function openCreate() {
    Object.assign(form, { name: '', language: null, parent: null })
    errors.value = {}
    creating.value = true
    try {
        const res = await http.get('/notify/template-sets/options')
        options.languages = res.data.data.languages.map(l => ({ id: l.locale, name: `${l.name.trim()} (${l.locale})` }))
        options.sets = res.data.data.sets.map(s => ({ id: s.id, name: `${s.name} (${s.template_language})` }))
        form.parent = options.sets[0] ?? null
    } catch (e) {
        errorHandler(e, MODAL)
    }
}

async function createSet() {
    saving.value = true
    errors.value = {}
    try {
        const res = await http.post('/notify/template-sets', {
            name: form.name,
            template_language: form.language?.id,
            parent_template_set: form.parent?.id,
        })
        successHandler(res, COMPONENT)
        creating.value = false
        dtRef.value?.refresh()
    } catch (e) {
        errorHandler(e, MODAL, { setErrors: errs => errors.value = errs })
    } finally {
        saving.value = false
    }
}
</script>
