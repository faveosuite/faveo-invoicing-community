<template>
    <div>
        <AppAlert :componentName="COMPONENT" />
        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title">{{ __('message.create_product') }}</h4>
            </div>

            <div class="card-body px-0 pt-0">
                <div class="p-3">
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
                                    <TinyMCE name="description" :height="280" :label="__('message.description')" :required="true" id="editor-description" :value="form.description" :onChange="onChange" :error="errors.description" />
                                    <TinyMCE name="short_description" :height="150" :label="__('message.short_description')" :required="true" id="editor-short-description" :value="form.short_description" :onChange="onChange" :error="errors.short_description" />
                                    <TinyMCE name="product_description" :height="170" :label="__('message.product_description')" :required="true" id="editor-product-description" :value="form.product_description" :onChange="onChange" :error="errors.product_description" />
                                </div>
                            </div>
                        </div>

                        <!-- Right Column (Secondary Settings/Media) -->
                        <div class="col-lg-5">
                            <!-- Product Image -->
                            <div class="card card-light mb-4">
                                <div class="card-header">
                                    <h4 class="card-title">
                                        <i class="fas fa-image text-muted me-2"></i>{{ __('message.product_image') }}
                                    </h4>
                                </div>
                                <div class="card-body">
                                    <ImageField
                                        name="image"
                                        :label="__('message.product_image')"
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
                                    <div v-if="loadingTax" class="row justify-content-center py-3"><loader /></div>
                                    <template v-else>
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
                                    </template>
                                </div>
                            </div>

                            <!-- Where it's sold and how it's bought -->
                            <StoreCard :form="form" />
                        </div>
                    </div>
                </div>
            </div>

            <div class="card-footer">
                <action-button action="save" :loading="saving" @click="submit" />
            </div>
        </div>
    </div>
</template>

<script setup>
import { reactive, ref, onMounted } from 'vue'
import { useRouter } from 'vue-router'
import { useForm } from 'vee-validate'
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import { validateForm } from '@/helpers/formUtils.js'
import { productSchema } from '@/validations/admin/productValidations'
import DeliveryCard from './components/DeliveryCard.vue'
import StoreCard from './components/StoreCard.vue'
import ImageField from '@/components/Reusable/FormField/ImageField.vue'
import { useBaseUrl } from '@/core/composables/useBaseUrl'

const COMPONENT = 'products-create'
const baseUrl = useBaseUrl()
const router = useRouter()

const { errors, setErrors, setFieldError } = useForm()

const saving = ref(false)
const selectedImage = ref(null)
const loadingTax = ref(true)
const taxClasses = ref([])
const dateFeatures = ref([])
const githubEnabled = ref(false)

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
    highlight: false,
    add_to_contact: false,
    can_modify_quantity: false,
    require_domain: false,
    hidden: false,
    invoice_hidden: false,
    whatsapp_integration: false,
    tax_status: 1,
    tax_class_id: '',
    // What customers get: a new product starts as software they download, with a license
    issues_license: true,
    downloadable: true,
    keep_old_downloads: true,
    downloads_limited_by: '',
    file_source: 'filesystem',
    github_owner: '',
    github_repository: '',
})

const taxStatusOptions = [
    { id: 1, name: __('message.taxable') },
    { id: 0, name: __('message.none') },
]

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
}

onMounted(async () => {
    // Neither may block the page: they only fill the Delivery card's choices
    http.get('/entitlements')
        .then(res => { dateFeatures.value = (res.data?.data?.entitlements ?? []).filter(f => f.type === 'date' && f.is_active) })
        .catch(() => {})
    http.get('/product/create-options')
        .then(res => { githubEnabled.value = !!res.data?.data?.github_status })
        .catch(() => {})
    try {
        const res = await http.get(`/dependency/tax-classes`, { params: { limit: 'all' } })
        taxClasses.value = res.data?.data?.tax_classes ?? []
        const standard = taxClasses.value.find(c => c.name === 'Standard') ?? taxClasses.value[0]
        if (standard && !form.tax_class_id) form.tax_class_id = standard.id
    } catch (e) {
        errorHandler(e, COMPONENT, { setErrors })
    } finally {
        loadingTax.value = false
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
        // Files from GitHub: its owner and repository; else none
        const github = form.downloadable && form.file_source === 'github'
        fd.append('github_owner', github ? form.github_owner : '')
        fd.append('github_repository', github ? form.github_repository : '')

        const res = await http.post(`/product`, fd, {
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
