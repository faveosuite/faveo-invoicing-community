<template>
    <div>
        <AppAlert :componentName="COMPONENT" />
        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title">{{ __('message.edit_product') }}</h4>
                <!-- Billing options, prices, the trial and features all live on the pricing page -->
                <div class="card-tools">
                    <router-link :to="`/products/${route.params.id}/pricing`" class="btn btn-tool"><i class="fas fa-tags me-1" aria-hidden="true"></i>{{ __('message.pricing_edit') }}</router-link>
                </div>
            </div>

            <div v-if="loading" class="row justify-content-center py-3"><loader /></div>

            <template v-else>
                <div class="card-body px-0 pt-0">
                    <ul class="nav nav-tabs px-3 pt-2" role="tablist">
                        <li class="nav-item">
                            <a class="nav-link" :class="{ active: tab === 'details' }" href="#" @click.prevent="tab = 'details'">
                                <i class="fas fa-circle-info me-1"></i>{{ __('message.details') }}
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link" :class="{ active: tab === 'versions' }" href="#" @click.prevent="tab = 'versions'">
                                <i class="fas fa-code-branch me-1"></i>{{ __('message.versions') }}
                            </a>
                        </li>
                        <li class="nav-item" v-if="!isPluginProduct">
                            <a class="nav-link" :class="{ active: tab === 'plugins' }" href="#" @click.prevent="tab = 'plugins'">
                                <i class="fas fa-puzzle-piece me-1"></i>{{ __('message.plugins') }}
                            </a>
                        </li>
                    </ul>

                    <div class="p-3">
                        <!-- Details Tab -->
                        <div v-show="tab === 'details'">
                            <div class="row">
                                <!-- Left Column (Primary Editorial Content) -->
                                <div class="col-lg-7">
                                    <!-- Basic Information & Content -->
                                    <div class="card card-light mb-4">
                                        <div class="card-header">
                                            <h4 class="card-title">
                                                <i class="fas fa-circle-info text-muted me-2"></i>{{ __('message.basic_information_content') }}
                                            </h4>
                                        </div>
                                        <div class="card-body">
                                            <!-- Basic Information fields -->
                                            <div class="row">
                                                <div class="col-md-6">
                                                    <TextField name="name" :label="__('message.name')" :required="true" :value="form.name" :onChange="onChange" :error="errors.name" />
                                                </div>
                                                <div class="col-md-6">
                                                    <TextField name="product_sku" :label="__('message.product_sku')" :required="true" :value="form.product_sku" :onChange="onChange" :error="errors.product_sku" />
                                                </div>
                                            </div>
                                            <div class="row">
                                                <div class="col-md-6">
                                                    <DynamicSelect
                                                        name="group"
                                                        :label="__('message.group')"
                                                        :required="true"
                                                        :apiEndpoint="`${baseUrl}/dependency/product-groups`"
                                                        dataKey="product_groups"
                                                        :value="form.groupObj"
                                                        :onChange="onChange"
                                                        :error="errors.group"
                                                    />
                                                </div>
                                                <div class="col-md-6">
                                                    <DynamicSelect
                                                        name="parent"
                                                        :label="__('message.parent')"
                                                        :apiEndpoint="`${baseUrl}/dependency/all-products`"
                                                        dataKey="products"
                                                        :value="form.parentObj"
                                                        :onChange="onChange"
                                                    />
                                                </div>
                                            </div>
                                            <!-- Content fields -->
                                            <TinyMCE name="description" :height="280" :label="__('message.description')" :required="true" id="editor-description" :value="form.description" :onChange="onChange" :error="errors.description" />
                                            <TinyMCE name="short_description" :height="150" :label="__('message.short_description')" :required="true" id="editor-short-description" :value="form.short_description" :onChange="onChange" :error="errors.short_description" />
                                            <TinyMCE name="product_description" :height="170" :label="__('message.product_description')" :required="true" id="editor-product-description" :value="form.product_description" :onChange="onChange" :error="errors.product_description" />
                                        </div>
                                    </div>
                                </div>

                                <!-- Right Column (Secondary Settings/Media) -->
                                <div class="col-lg-5">
                                    <!-- Product image -->
                                    <div class="card card-light mb-4">
                                        <div class="card-header">
                                            <h4 class="card-title">
                                                <i class="fas fa-image text-muted me-2" aria-hidden="true"></i>{{ __('message.product_image') }}
                                            </h4>
                                        </div>
                                        <div class="card-body">
                                            <ImageField
                                                name="image"
                                                :label="__('message.product_image')"
                                                :value="form.currentImage"
                                                :componentName="COMPONENT"
                                                :onChange="onImageChange"
                                            />
                                        </div>
                                    </div>

                                    <!-- What customers get: license, files, downloads -->
                                    <DeliveryCard :form="form" :errors="errors" :onChange="onChange" :githubEnabled="githubEnabled" :dateFeatures="dateFeatures" />

                                    <!-- Tax -->
                                    <div class="card card-light mb-4">
                                        <div class="card-header">
                                            <h4 class="card-title">
                                                <i class="fas fa-receipt text-muted me-2"></i>{{ __('message.tax') }}
                                            </h4>
                                        </div>
                                        <div class="card-body">
                                            <div class="row">
                                                <div class="col-md-6 mb-2">
                                                    <DynamicSelect
                                                        name="tax_status"
                                                        :label="__('message.tax_status')"
                                                        :elements="taxStatusOptions"
                                                        :value="taxStatusOptions.find(o => o.id === form.tax_status) ?? taxStatusOptions[0]"
                                                        :onChange="(val) => form.tax_status = val?.id ?? 0"
                                                        :clearable="false"
                                                        :searchable="false"
                                                    />
                                                </div>
                                                <div class="col-md-6 mb-2" v-if="form.tax_status === 1">
                                                    <DynamicSelect
                                                        name="tax_class_id"
                                                        :label="__('message.tax_class')"
                                                        :elements="taxClasses"
                                                        :value="taxClasses.find(c => c.id === form.tax_class_id) ?? null"
                                                        :onChange="(val) => form.tax_class_id = val?.id ?? ''"
                                                        :clearable="false"
                                                        :searchable="false"
                                                    />
                                                </div>
                                            </div>
                                            <div v-if="!taxClasses.length" class="text-muted mt-2">
                                                <small>{{ __('message.no_tax_classes') }}</small>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Where it's sold and how it's bought -->
                                    <StoreCard :form="form" />
                                </div>
                            </div>
                        </div>

                        <!-- Versions Tab -->
                        <div v-show="tab === 'versions'">
                            <div class="card card-light">
                                <div class="card-header">
                                    <h4 class="card-title">{{ __('message.versions') }}</h4>
                                    <div class="card-tools">
                                        <router-link
                                            :to="`/products/${route.params.id}/versions/create`"
                                            class="btn btn-tool"
                                            v-tooltip="__('message.add_version')"
                                        >
                                            <i class="fas fa-plus"></i>
                                        </router-link>
                                    </div>
                                </div>
                                <div class="card-body">
                                    <DataTable
                                        ref="dtVersionRef"
                                        :url="versionsApiUrl"
                                        :dataColumns="versionColumns"
                                        :option="versionTableOptions"
                                    >
                                        <template #bulk-actions>
                                            <BulkActionIcons v-if="selectedVersions.length > 0" :actions="[{ icon: 'fas fa-trash', label: __('message.Delete'), onClick: confirmBulkDeleteVersions }]" />
                                        </template>
                                    </DataTable>
                                </div>
                            </div>
                        </div>
                        <!-- Plugins Tab -->
                        <div v-if="!isPluginProduct" v-show="tab === 'plugins'">
                            <ProductPluginMapping :productId="route.params.id" :baseUrl="baseUrl" />
                        </div>
                    </div>
                </div>

                <div class="card-footer" v-if="tab === 'details'">
                    <action-button action="update" :loading="saving" @click="submit" />
                </div>
            </template>
        </div>

        <DeleteModal
            v-if="pendingDeleteVersions"
            :showModal="true"
            :onClose="() => pendingDeleteVersions = null"
            :deleteUrl="versionDeleteUrl"
            :deleteData="pendingDeleteVersions"
            :title="__('message.Delete')"
            :message="__('message.delete_selected_versions_confirm', { count: pendingDeleteVersions.select.length })"
            componentName="products-edit"
            @deleted="() => { pendingDeleteVersions = null; selectedVersions = []; dtVersionRef?.refresh() }"
        />
    </div>
</template>

<script setup>
import { h, reactive, ref, computed, onMounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useForm } from 'vee-validate'
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import { validateForm } from '@/helpers/formUtils.js'
import { productSchema } from '@/validations/admin/productValidations'
import ImageField from '@/components/Reusable/FormField/ImageField.vue'
import VersionTableActions from './components/VersionTableActions.vue'
import ProductPluginMapping from './components/ProductPluginMapping.vue'
import DeliveryCard from './components/DeliveryCard.vue'
import StoreCard from './components/StoreCard.vue'
import DeleteModal from '@/components/Reusable/DeleteModal.vue'
import BulkActionIcons from '@/components/Reusable/BulkActionIcons.vue'
import { useBaseUrl } from '@/core/composables/useBaseUrl'
import { makeRequestAdapter } from '@/helpers/tableUtils'
import { useDateTime } from '@/core/composables/useDateTime'

const COMPONENT = 'products-edit'
const baseUrl = useBaseUrl()
const route = useRoute()
const router = useRouter()
const { formatDateTime } = useDateTime()

const { errors, setErrors, setFieldError } = useForm()

const loading = ref(true)
const saving = ref(false)
const selectedImage = ref(null)
const taxClasses = ref([])
const dateFeatures = ref([])
const tab = ref(route.query.tab === 'versions' ? 'versions' : 'details')
const githubEnabled = ref(false)

const isPluginProduct = computed(() => form.product_type === 'addon')

// ── Versions (product uploads) ─────────────────────────────────────────────
const versionsApiUrl = `/product/uploads/${route.params.id}`
const dtVersionRef = ref(null)
const selectedVersions = ref([])
const pendingDeleteVersions = ref(null)
const versionDeleteUrl = `/product/upload`

const allVersionsSelected = computed(() => {
    const data = dtVersionRef.value?.tableData ?? []
    return data.length > 0 && data.every(r => selectedVersions.value.includes(r.id))
})

function toggleVersion(id) {
    const idx = selectedVersions.value.indexOf(id)
    if (idx === -1) selectedVersions.value.push(id)
    else selectedVersions.value.splice(idx, 1)
}

function toggleAllVersions(e) {
    const data = dtVersionRef.value?.tableData ?? []
    if (e.target.checked) {
        const ids = data.map(r => r.id).filter(id => !selectedVersions.value.includes(id))
        selectedVersions.value.push(...ids)
    } else {
        const ids = new Set(data.map(r => r.id))
        selectedVersions.value = selectedVersions.value.filter(id => !ids.has(id))
    }
}

function confirmBulkDeleteVersions() {
    if (!selectedVersions.value.length) return
    pendingDeleteVersions.value = { select: [...selectedVersions.value] }
}

const releaseTypeBadges = {
    official:     { label: __('message.official'),    class: 'badge bg-success' },
    pre_release:  { label: __('message.pre_release'),  class: 'badge bg-warning text-dark' },
    beta:         { label: __('message.beta'),         class: 'badge bg-info text-dark' },
}

const versionColumns = ['select', 'title', 'version', 'description', 'release_type', 'file', 'created_at', 'updated_at', 'action']
const versionTableOptions = reactive({
    headings: {
        select:       () => h('div',{}, [h('input', { type: 'checkbox', checked: allVersionsSelected.value, onChange: toggleAllVersions })]),
        title:        __('message.title'),
        version:      __('message.version'),
        description:  __('message.description'),
        release_type: __('message.release_type'),
        file:         __('message.file'),
        created_at:   __('message.created_at'),
        updated_at:   __('message.updated_at'),
        action:       __('message.actions'),
    },
    columnsClasses: {
        select: 'dt-select', title: 'dt-name', version: 'dt-code', description: 'dt-name',
        release_type: 'dt-name', file: 'dt-name', created_at: 'dt-date', updated_at: 'dt-date', action: 'dt-action',
    },
    templates: {
        select:       (f, row) => h('div', {}, [h('input', { type: 'checkbox', checked: selectedVersions.value.includes(row.id), onChange: () => toggleVersion(row.id) })]),
        title:        (f, row) => row.title || '—',
        version:      (f, row) => row.version || '—',
        description:  (f, row) => h('span', { innerHTML: row.description || '—' }),
        release_type: (f, row) => row.release_type
            ? h('span', { class: releaseTypeBadges[row.release_type]?.class ?? 'badge bg-secondary' }, releaseTypeBadges[row.release_type]?.label ?? row.release_type)
            : '—',
        file:         (f, row) => row.file || '—',
        created_at:   (f, row) => row.created_at ? formatDateTime(row.created_at) : '—',
        updated_at:   (f, row) => row.updated_at ? formatDateTime(row.updated_at) : '—',
        action:       (f, row) => h(VersionTableActions, { productId: route.params.id, versionId: row.id, baseUrl, onDeleted: () => dtVersionRef.value?.refresh() }),
    },
    sortable: ['title', 'version', 'release_type', 'created_at', 'updated_at'],
    filterable: true,
    requestAdapter: makeRequestAdapter('id'),
    responseAdapter({ data }) {
        const res = data?.data
        return { data: res?.data ?? [], count: res?.total ?? 0 }
    },
    orderBy: { column: 'id', ascending: false },
})

const taxStatusOptions = [
    { id: 1, name: __('message.taxable') },
    { id: 0, name: __('message.none') },
]

const form = reactive({
    name: '',
    product_type: 'independent',
    config_file_path: '',
    license_file_path: '',
    product_path: '',
    group: null,
    groupObj: null,
    parent: null,
    parentObj: null,
    description: '',
    short_description: '',
    product_description: '',
    product_sku: '',
    currentImage: null,
    highlight: false,
    add_to_contact: false,
    can_modify_quantity: false,
    require_domain: false,
    hidden: false,
    invoice_hidden: false,
    downloadable: true,
    keep_old_downloads: true,
    issues_license: true,
    whatsapp_integration: false,
    tax_status: 1,
    tax_class_id: '',
    file_source: 'filesystem',
    github_owner: '',
    downloads_limited_by: '',
    github_repository: '',
})

function onChange(val, name) {
    setFieldError(name, undefined)
    if (name === 'group') {
        form.groupObj = val
        form.group = val?.id ?? null
    } else if (name === 'parent') {
        form.parentObj = val
        form.parent = val?.id ?? null
    } else {
        form[name] = val
    }
}

function onImageChange(value) {
    selectedImage.value = value ?? null
    if (value?.image) form.currentImage = value.image
}

onMounted(async () => {
    try {
        // The date features list only fills the Downloads dropdown: its failure mustn't block the page.
        http.get('/entitlements')
            .then(res => { dateFeatures.value = (res.data?.data?.entitlements ?? []).filter(f => f.type === 'date' && f.is_active) })
            .catch(() => {})
        const [taxRes, productRes] = await Promise.all([
            http.get(`/dependency/tax-classes`, { params: { limit: 'all' } }),
            http.get(`/product/${route.params.id}`),
        ])
        taxClasses.value = taxRes.data?.data?.tax_classes ?? []

        const resData = productRes.data?.data ?? productRes.data
        const p = resData?.product ?? resData
        githubEnabled.value = resData?.github_status ?? false

        form.name                 = p.name ?? ''
        form.config_file_path     = p.config_file_path ?? ''
        form.license_file_path    = p.license_file_path ?? ''
        form.product_path         = p.product_path ?? ''
        form.product_sku          = p.product_sku ?? ''
        form.description          = p.description ?? ''
        form.short_description    = p.short_description ?? ''
        form.product_description  = p.product_description ?? ''
        form.currentImage         = p.image ?? null
        // highlight/add_to_contact/whatsapp_integration are string columns
        // ("0"/"1") — Boolean("0") is true in JS, so these three need an
        // actual value check rather than a truthy check like the others.
        form.highlight            = String(p.highlight) === '1'
        form.add_to_contact       = String(p.add_to_contact) === '1'
        form.can_modify_quantity  = Boolean(p.can_modify_quantity)
        form.require_domain       = Boolean(p.require_domain)
        form.hidden               = Boolean(p.hidden)
        form.downloadable         = p.downloadable ?? true
        form.keep_old_downloads   = p.keep_old_downloads ?? true
        form.issues_license       = p.issues_license ?? true
        form.invoice_hidden       = Boolean(p.invoice_hidden)
        form.whatsapp_integration = String(p.whatsapp_integration) === '1'
        // type/group stay null if the linked record was deleted, so the empty
        // dropdown fails validation instead of silently resubmitting a dead id.
        form.product_type         = p.product_type ?? 'independent'
        form.group                = (p.group_relation ?? p.groupRelation) ? p.group : null
        form.parent               = p.parent || null // 0 = no parent
        // Tax status is driven by whether the product has a tax class assigned.
        const assigned = (p.taxes ?? [])
        form.tax_status   = assigned.length ? 1 : 0
        const standard    = taxClasses.value.find(c => c.name === 'Standard') ?? taxClasses.value[0]
        form.tax_class_id = assigned[0]?.id ?? standard?.id ?? ''
        form.github_owner         = p.github_owner ?? ''
        form.downloads_limited_by = p.downloads_limited_by ?? ''
        form.github_repository    = p.github_repository ?? ''
        form.file_source          = p.github_owner ? 'github' : 'filesystem'

        const gr = p.group_relation ?? p.groupRelation
        if (gr) form.groupObj = { id: p.group, name: gr.name }

        const pr = p.parent_relation ?? p.parentRelation
        if (pr) form.parentObj = { id: p.parent, name: pr.name }
    } catch (e) {
        errorHandler(e, COMPONENT, { setErrors })
    } finally {
        loading.value = false
    }
})

// On/off fields, sent as '1' / '0'.
const SWITCH_FIELDS = [
    'highlight', 'add_to_contact', 'can_modify_quantity',
    'require_domain', 'hidden', 'invoice_hidden', 'whatsapp_integration', 'tax_status',
    'downloadable', 'keep_old_downloads', 'issues_license',
]

async function submit() {
    if (!await validateForm(productSchema, form, setErrors)) return

    saving.value = true
    try {
        const fd = new FormData()
        fd.append('name', form.name)
        fd.append('product_type', form.product_type)
        fd.append('downloads_limited_by', form.downloads_limited_by ?? '')
        fd.append('config_file_path', form.config_file_path ?? '')
        fd.append('license_file_path', form.license_file_path ?? '')
        fd.append('product_path', form.product_type === 'addon' ? (form.product_path ?? '') : '')
        fd.append('group', form.group ?? '')
        fd.append('parent', form.parent ?? '')
        fd.append('description', form.description)
        fd.append('short_description', form.short_description)
        fd.append('product_description', form.product_description)
        fd.append('product_sku', form.product_sku)
        for (const key of SWITCH_FIELDS) fd.append(key, form[key] ? '1' : '0')
        if (form.tax_status === 1 && form.tax_class_id) fd.append('tax_class_id', form.tax_class_id)
        if (selectedImage.value?.file) fd.append('image', selectedImage.value.file, selectedImage.value.name || 'image.jpg')
        if (form.file_source === 'github') {
            fd.append('github_owner', form.github_owner)
            fd.append('github_repository', form.github_repository)
        } else {
            fd.append('github_owner', '')
            fd.append('github_repository', '')
        }

        fd.append('_method', 'PATCH')
        const res = await http.post(`/product/${route.params.id}`, fd, {
            headers: { 'Content-Type': 'multipart/form-data' },
        })
        successHandler(res, COMPONENT)
        setTimeout(() => router.push('/products'), 2000)
    } catch (e) {
        errorHandler(e, COMPONENT, { setErrors })
    } finally {
        saving.value = false
    }
}
</script>

