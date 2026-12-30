<template>
    <div>
        <AppAlert componentName="product-build-apply" />

        <div class="card card-light mb-0">
            <div class="card-header">
                <h4 class="card-title">{{ __('message.apply_build_to_products') || 'Shared Build Release' }}</h4>
            </div>

            <div class="card-body">
                <div class="alert alert-info d-flex gap-2 align-items-start mb-3">
                    <i class="fas fa-info-circle mt-1 flex-shrink-0"></i>
                    <div>{{ __('message.apply_build_hint') }}</div>
                </div>

                <div class="row g-3">
                    <div class="col-md-6">
                        <DynamicSelect name="release_type" :label="__('message.release_type')" :required="true"
                            :elements="releaseTypes" :value="selectedReleaseType"
                            :onChange="(v) => form.release_type = v?.value ?? ''" :clearable="false" :searchable="false" />
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-bold d-block" for="release-file">{{ __('message.file') }}<span class="text-danger ms-1">*</span></label>
                        <input id="release-file" type="file" class="form-control" :class="{ 'is-invalid': fileError }" accept=".zip" :disabled="uploading" @change="onFile" />
                        <UploadStatus :uploading="uploading" :progress="uploadProgress" :error="fileError" :uploadedName="uploadedName" />
                    </div>

                    <div class="col-md-3">
                        <span id="is-private-label-apply" class="form-label fw-bold d-block">{{ __('message.private_release') }}</span>
                        <Switch name="is_private" labelledby="is-private-label-apply" :value="form.is_private" :onChange="(v) => form.is_private = v" />
                    </div>
                    <div class="col-md-3">
                        <span id="is-restricted-label-apply" class="form-label fw-bold d-block">{{ __('message.restrict_update') }}</span>
                        <Switch name="is_restricted" labelledby="is-restricted-label-apply" :value="form.is_restricted" :onChange="(v) => form.is_restricted = v" />
                    </div>

                    <div class="col-md-12">
                        <TinyMCE name="description" id="editor-apply-build-description" :label="__('message.description')"
                            :value="form.description" :onChange="(v) => { form.description = v; setFieldError('description', undefined) }"
                            :error="errors.description" />
                    </div>

                    <div class="col-md-12">
                        <TextArea name="dependencies" type="textarea" :rows="6" :length="100000" :label="__('message.dependencies')" :required="true"
                            :hint="__('message.enter_json_format')" placeholder="{}" :value="form.dependencies"
                            :onChange="(v) => { form.dependencies = v; setFieldError('dependencies', undefined) }" :error="errors.dependencies" />
                    </div>
                </div>

                <hr class="my-4" />

                <div class="row g-3">
                    <div class="col-md-4">
                        <TextField name="main_version" :label="__('message.main_version')" :value="mainVersion"
                            :hint="__('message.build_main_version_hint')" :onChange="onMainVersionChange" />
                    </div>
                </div>

                <div class="card card-light mb-0">
                    <div class="card-header d-flex flex-wrap align-items-center gap-2">
                        <h4 class="card-title mb-0">{{ __('message.products') }}<span class="text-danger ms-1">*</span></h4>
                        <span :class="['badge', selectedCount ? 'bg-primary' : 'bg-secondary']">{{ __('message.build_selected_count', { count: selectedCount }) }}</span>
                        <span v-if="selectedCount && missingCount" class="badge bg-warning text-dark">{{ __('message.build_missing_count', { count: missingCount }) }}</span>
                        <button v-if="selectedCount" type="button" class="btn btn-link btn-sm p-0" @click="clearAll">{{ __('message.build_clear_selection') }}</button>
                        <input v-model="productSearch" type="search" class="form-control build-search ms-auto"
                            :placeholder="__('message.search')" :aria-label="__('message.search')" />
                    </div>

                    <div v-if="loadingProducts" class="text-center py-4"><loader /></div>

                    <div v-else class="card-body p-0">
                        <div v-if="errors.products" class="invalid-feedback d-block px-3 py-2 mt-0 border-bottom" role="alert">{{ errors.products }}</div>
                        <div class="row g-0">
                            <!-- What to browse: across every group, or one group -->
                            <div class="col-md-3 border-end build-groups">
                                <template v-for="section in viewSections" :key="section.key">
                                    <div v-if="section.title" class="px-3 pt-3 pb-2 small fw-bold text-muted bg-light border-top border-bottom">{{ section.title }}</div>
                                    <div class="list-group list-group-flush">
                                        <button v-for="v in section.views" :key="v.key" type="button"
                                            :class="['list-group-item list-group-item-action d-flex align-items-center justify-content-between gap-2', { active: v.active }]"
                                            :aria-current="v.active ? 'true' : undefined" @click="selectView(v.key)">
                                            <span class="text-truncate" :title="v.name"><i v-if="v.icon" :class="[v.icon, 'fa-fw me-2']" aria-hidden="true"></i>{{ v.name }}</span>
                                            <span :class="['badge', v.active ? 'bg-light text-dark' : v.count ? 'bg-primary' : 'bg-secondary']">{{ v.badge }}</span>
                                        </button>
                                    </div>
                                </template>
                            </div>

                            <div class="col-md-9 d-flex flex-column build-products">
                                <div class="d-flex flex-wrap align-items-center gap-2 px-3 py-2 border-bottom">
                                    <span class="fw-bold">{{ viewTitle }}</span>
                                    <span class="small text-muted">{{ __('message.build_selected_of', { count: visibleSelected.length, total: visibleProducts.length }) }}</span>
                                    <div class="input-group build-bulk ms-auto">
                                        <input v-model="bulkVersion" type="text" class="form-control" :disabled="!visibleSelected.length"
                                            :placeholder="__('message.build_set_version')" :aria-label="__('message.build_set_version')" @keydown.enter.prevent="applyBulkVersion" />
                                        <button type="button" class="btn btn-primary" :disabled="!canApplyBulk" @click="applyBulkVersion">
                                            {{ visibleSelected.length ? __('message.build_apply_to', { count: visibleSelected.length }) : __('message.apply') }}
                                        </button>
                                    </div>
                                </div>

                                <p v-if="!visibleProducts.length" class="text-muted text-center py-5 mb-0">
                                    {{ activeView === SELECTED && !productSearch.trim() ? __('message.nothing_selected_yet') : __('message.no_matching_records') }}
                                </p>
                                <div v-else class="overflow-auto">
                                    <table class="table table-hover align-middle mb-0">
                                        <thead class="sticky-top">
                                            <tr>
                                                <th class="build-check">
                                                    <input type="checkbox" class="form-check-input" :checked="allVisibleSelected"
                                                        :indeterminate="!allVisibleSelected && visibleSelected.length > 0"
                                                        :aria-label="__('message.select_all')" @change="toggleAllVisible" />
                                                </th>
                                                <th>{{ __('message.product') }}</th>
                                                <th class="build-version">{{ __('message.version') }}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <tr v-for="p in visibleProducts" :key="p.id">
                                                <td class="align-middle"><input :id="`product-${p.id}`" type="checkbox" class="form-check-input" :checked="isSelected(p.id)" @change="toggleProduct(p.id)" /></td>
                                                <td class="align-middle">
                                                    <label :class="['d-block mb-0', isSelected(p.id) ? 'fw-bold' : 'fw-normal']" :for="`product-${p.id}`">
                                                        {{ p.name }}
                                                        <small v-if="showGroupName" class="text-muted fw-normal d-block">{{ p.groupName }}</small>
                                                    </label>
                                                </td>
                                                <td class="align-middle">
                                                    <div class="input-group input-group-sm">
                                                        <input v-model="productVersions[p.id]" type="text" :disabled="!isSelected(p.id)"
                                                            :class="['form-control', { 'fw-bold': isCustom(p.id), 'is-invalid': errors.products && isSelected(p.id) && !versionOf(p.id) }]"
                                                            :placeholder="mainVersion.trim() ? __('message.build_default_version', { version: mainVersion.trim() }) : __('message.version')"
                                                            :aria-label="`${__('message.version')}: ${p.name}`"
                                                            @input="setFieldError('products', undefined)" @change="dropBlankVersion(p.id)" />
                                                        <button v-if="isSelected(p.id) && isCustom(p.id)" type="button" class="btn btn-outline-secondary"
                                                            v-tooltip="__('message.build_use_main_version')" :aria-label="__('message.build_use_main_version')" @click="resetVersion(p.id)">
                                                            <i class="fas fa-undo" aria-hidden="true"></i>
                                                        </button>
                                                    </div>
                                                </td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card-footer">
                <AppButton>
                    <button type="button" class="btn btn-primary" :disabled="saving || uploading" @click="submit">
                        <i class="fas fa-circle-notch fa-spin me-1" v-if="saving"></i>
                        <i class="fas fa-save me-1" v-else></i>
                        {{ saving ? __('message.please_wait') : __('message.save') }}
                    </button>
                </AppButton>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue'
import { useRouter } from 'vue-router'
import { useForm } from 'vee-validate'
import http from '@/plugins/axios'
import TextArea from '@/components/Reusable/FormField/TextField.vue'
import Switch from '@/components/Reusable/FormField/Switch.vue'
import UploadStatus from '@/components/Reusable/UploadStatus.vue'
import { useChunkedFileUpload } from '@/core/composables/useChunkedFileUpload'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'

const router = useRouter()
const { errors, setErrors, setFieldError } = useForm()

const saving = ref(false)
const { file, uploading, uploadProgress, fileError, uploadedName, uploadedForFile, onFile } = useChunkedFileUpload()

const ALL = '__all__'
const SELECTED = '__selected__'
const CUSTOM = '__custom__'

const loadingProducts = ref(true)
const rawGroups = ref([]) // [{ groupName, products: [{id, name}] }] — pre-grouped + permission-filtered server-side
const activeView = ref(ALL) // ALL, SELECTED, CUSTOM or a group's name; a search looks through every group instead
const productSearch = ref('')
const selectedProductIds = ref([])
const mainVersion = ref('') // used by every selected product without its own version
const productVersions = ref({}) // { [productId]: version } — only the versions typed for one product
const bulkVersion = ref('')

onMounted(async () => {
    try {
        const res = await http.get('/dependency/products', { params: { downloadable: 1 } })
        const groups = res.data?.data?.products ?? []
        rawGroups.value = groups.map(g => ({ groupName: g.name, products: g.children ?? [] }))
        activeView.value = rawGroups.value[0]?.groupName ?? ALL
    } finally {
        loadingProducts.value = false
    }
})

const allProducts = computed(() =>
    rawGroups.value.flatMap(g => g.products.map(p => ({ id: p.id, name: p.name, groupName: g.groupName })))
)

const isSelected = id => selectedProductIds.value.includes(id)
const isCustom = id => !!productVersions.value[id]?.trim()
const versionOf = id => productVersions.value[id]?.trim() || mainVersion.value.trim()

const selectedCount = computed(() => selectedProductIds.value.length)
const customCount = computed(() => selectedProductIds.value.filter(isCustom).length)
const missingCount = computed(() => selectedProductIds.value.filter(id => !versionOf(id)).length)

// The products of the open view, or of the search.
const visibleProducts = computed(() => {
    const q = productSearch.value.trim().toLowerCase()
    if (q) return allProducts.value.filter(p => p.name.toLowerCase().includes(q) || p.groupName.toLowerCase().includes(q))
    if (activeView.value === ALL) return allProducts.value
    if (activeView.value === SELECTED) return allProducts.value.filter(p => isSelected(p.id))
    // A key, not a value: a row must not vanish while its version is being retyped
    if (activeView.value === CUSTOM) return allProducts.value.filter(p => isSelected(p.id) && p.id in productVersions.value)
    return allProducts.value.filter(p => p.groupName === activeView.value)
})
const visibleSelected = computed(() => visibleProducts.value.filter(p => isSelected(p.id)))
const allVisibleSelected = computed(() => visibleProducts.value.length > 0 && visibleSelected.value.length === visibleProducts.value.length)

const showGroupName = computed(() => !!productSearch.value.trim() || [ALL, SELECTED, CUSTOM].includes(activeView.value))

const viewSections = computed(() => {
    const searching = !!productSearch.value.trim()
    const view = (key, name, count, badge, icon = '') => ({ key, name, count, badge, icon, active: !searching && activeView.value === key })
    return [
        { key: 'across', views: [
            view(ALL, __('message.all_products'), selectedCount.value, `${selectedCount.value}/${allProducts.value.length}`, 'fas fa-boxes-stacked'),
            view(SELECTED, __('message.build_all_selected'), selectedCount.value, selectedCount.value, 'fas fa-check-square'),
            view(CUSTOM, __('message.build_own_version'), customCount.value, customCount.value, 'fas fa-pen'),
        ] },
        { key: 'groups', title: __('message.groups'), views: rawGroups.value.map(g => {
            const count = g.products.filter(p => isSelected(p.id)).length
            return view(g.groupName, g.groupName, count, `${count}/${g.products.length}`)
        }) },
    ]
})
const viewTitle = computed(() => (productSearch.value.trim()
    ? __('message.build_search_results')
    : viewSections.value.flatMap(s => s.views).find(v => v.active)?.name))

function selectView(key) {
    activeView.value = key
    productSearch.value = ''
}

function toggleProduct(id) {
    selectedProductIds.value = isSelected(id) ? selectedProductIds.value.filter(x => x !== id) : [...selectedProductIds.value, id]
    setFieldError('products', undefined)
}

function toggleAllVisible() {
    const ids = visibleProducts.value.map(p => p.id)
    selectedProductIds.value = allVisibleSelected.value
        ? selectedProductIds.value.filter(id => !ids.includes(id))
        : [...new Set([...selectedProductIds.value, ...ids])]
    setFieldError('products', undefined)
}

function onMainVersionChange(value) {
    mainVersion.value = value ?? ''
    setFieldError('products', undefined)
}

const canApplyBulk = computed(() => !!bulkVersion.value.trim() && visibleSelected.value.length > 0)
function applyBulkVersion() {
    if (!canApplyBulk.value) return
    visibleSelected.value.forEach(p => { productVersions.value[p.id] = bulkVersion.value.trim() })
    bulkVersion.value = ''
    setFieldError('products', undefined)
}

function resetVersion(id) {
    delete productVersions.value[id]
}

function dropBlankVersion(id) {
    if (!isCustom(id)) resetVersion(id)
}

function clearAll() {
    selectedProductIds.value = []
    productVersions.value = {}
    setFieldError('products', undefined)
}

const releaseTypes = [
    { name: __('message.official') || 'Official', value: 'official' },
    { name: __('message.pre_release') || 'Pre Release', value: 'pre_release' },
    { name: __('message.beta') || 'Beta', value: 'beta' },
]
const selectedReleaseType = computed(() => releaseTypes.find(r => r.value === form.value.release_type) ?? releaseTypes[0])

const form = ref({
    description: '', release_type: 'official',
    is_private: false, is_restricted: false, dependencies: '',
})

function parseDependencies() {
    const raw = (form.value.dependencies || '').trim()
    if (!raw) return { error: 'required' }
    try {
        const data = JSON.parse(raw)

        // Must be a non-empty JSON object/array - the installed product reads this to check
        // PHP/extension requirements before updating.
        if (typeof data !== 'object' || data === null) return { error: 'invalid_json' }

        return Object.keys(data).length ? { data } : { error: 'required' }
    } catch {
        return { error: 'invalid_json' }
    }
}

// The upload has its own independent upload step (useChunkedFileUpload) —
// this just checks it actually succeeded.
function validateSlot() {
    if (!file.value) {
        fileError.value = __('message.file_required')
    } else if (uploading.value) {
        fileError.value = __('message.please_wait')
    } else if (uploadedForFile.value !== file.value && !fileError.value) {
        fileError.value = __('message.something_wrong')
    }
}

async function submit() {
    validateSlot()

    const errs = {}
    if (!selectedProductIds.value.length) {
        errs.products = __('message.select_at_least_one_product') || 'Select at least one product.'
    } else if (missingCount.value) {
        errs.products = __('message.version_required_per_product') || 'Every selected product needs a version.'
    }
    const deps = parseDependencies()
    if (deps.error) errs.dependencies = deps.error === 'required'
        ? __('validation.product_validate.dependencies_required')
        : __('message.enter_json_format') || 'Enter valid JSON format.'
    setErrors(errs)
    if (Object.keys(errs).length || fileError.value) return

    saving.value = true
    try {
        const res = await http.post(`/product/upload-build/apply`, {
            filename: uploadedName.value,
            description: form.value.description,
            release_type: form.value.release_type,
            is_private: form.value.is_private,
            is_restricted: form.value.is_restricted,
            dependencies: deps.data,
            products: selectedProductIds.value.map(id => ({ id, version: versionOf(id) })),
        })

        successHandler(res, 'product-build-apply')
        setTimeout(() => router.push('/products'), 2000)
    } catch (err) {
        errorHandler(err, 'product-build-apply', { setErrors })
    } finally {
        saving.value = false
    }
}
</script>

<style scoped>
/* Sizes, and the theme's blue on the open group (!important: the app's global list style has it too) */
.build-groups .list-group-item.active { background-color: #3c8dbc !important; border-color: #3c8dbc !important; }
.build-search { width: 220px; }
.build-bulk { width: 300px; }
.build-check { width: 44px; }
.build-version { width: 260px; }
.build-groups { max-height: 220px; overflow-y: auto; }
.build-products { max-height: 580px; }

@media (min-width: 768px) {
    .build-groups { max-height: 580px; }
}
</style>
