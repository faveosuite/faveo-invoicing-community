<template>
    <div>
        <AppAlert componentName="license" />

        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title">{{ lang(title) }}</h4>
            </div>

            <inline-loader v-if="loading" context="card-body" />

            <template v-else>
                <div class="card-body">
                    <!-- One grid of three: a field that does not apply is greyed out, so nothing moves -->
                    <div class="row">
                        <div class="col-md-4">
                            <TreeSelect name="product" :label="lang('product')" :required="true"
                                        :apiEndpoint="`${baseUrl}/dependency/products`" dataKey="products"
                                        :apiParams="{ include_hidden: 1, licensed: 1 }"
                                        :value="product_obj" :onChange="onChange" :error="errors.product" :disabled="isEdit" />
                        </div>
                        <div class="col-md-4">
                            <dynamic-select name="client" apiEndpoint="/api/admin/viewClients/0" :multiple="false" :label="lang('client')"
                                            optionLabel="full_name" :value="client_name" :onChange="onChange" :error="errors.client" :disabled="isEdit" />
                        </div>
                        <div class="col-md-4">
                            <number-field name="license_order_number" :label="lang('order_number')" :value="license_order_number" :onChange="onChange"
                                          :error="errors.license_order_number" :hint="isEdit ? '' : lang('order_number_tip')"
                                          :placeholder="lang('enter_license_order_number')" />
                        </div>
                        <div class="col-md-4">
                            <text-field name="license_code" :label="lang('license_code')" :value="license_code" :onChange="onChange"
                                        :error="errors.license_code" :disabled="isEdit" :hint="isEdit ? '' : lang('license_code_tip')"
                                        :placeholder="lang(fromOrder ? 'taken_from_order' : 'license_code_placeholder')" />
                        </div>
                        <div class="col-md-4">
                            <!-- Chosen only for a new code: a typed code, or the order's, already carries its agents -->
                            <number-field name="agents" :label="lang('agents')" :value="agentsField.value" :onChange="onChange" :error="errors.agents"
                                          :hint="lang('agents_tip')" :disabled="agentsField.disabled" :placeholder="agentsField.placeholder" />
                        </div>
                        <div class="col-md-4">
                            <date-picker name="license_expire_date" :label="lang('license_expire_date')" :value="license_expire_date" type="date"
                                         format="DD-MM-YYYY" :onChange="onChange" :clearable="true" :confirm="false"
                                         :placeholder="lang(fromOrder ? 'taken_from_order' : 'never_expires')" :error="errors.license_expire_date" />
                        </div>
                        <div class="col-md-4">
                            <text-field name="license_domain" :label="lang('licensed_domain')" :value="license_domain" :onChange="onChange"
                                        :error="errors.license_domain" :hint="lang('domain_tip')" :placeholder="lang('enter_license_domain')" />
                        </div>
                        <div class="col-md-4">
                            <text-field name="license_ip" :label="lang('licensed_ip')" :value="license_ip" :onChange="onChange"
                                        :error="errors.license_ip" :hint="lang('licensed_ip_tip')" :placeholder="lang('enter_license_ip')" />
                        </div>
                        <div class="col-md-4">
                            <text-field name="license_machine_id" :label="lang('licensed_machine_id')" :value="license_machine_id" :onChange="onChange"
                                        :error="errors.license_machine_id" :hint="lang('machine_id_tip')" :placeholder="lang('enter_license_machine_id')" />
                        </div>
                        <div class="col-md-4">
                            <radio-button name="license_status" :label="lang('license_status')" :options="radioOptions"
                                          :value="license_status ? license_status : 0" :onChange="onChange" />
                            <div v-if="emailsCustomer" class="text-danger mb-3">{{ lang('suspend_email_warning') }}</div>
                        </div>
                        <div class="col-md-4">
                            <radio-button name="license_require_domain" :label="lang('license_require_domain')" hint="require_domain_tip" :options="domainOptions"
                                          :value="license_require_domain ? license_require_domain : 0" :onChange="onChange" />
                        </div>
                        <div class="col-md-4">
                            <radio-button name="has_limit" :label="lang('limit_installations')" :options="domainOptions" :value="has_limit" :onChange="onChange" />
                        </div>
                        <div class="col-md-8">
                            <text-field name="license_comments" type="textarea" :label="lang('comments')" :value="license_comments" :onChange="onChange"
                                        :placeholder="lang('enter_license_comments')" />
                        </div>
                        <div class="col-md-4">
                            <number-field name="license_limit" :label="lang('installations_limit')" :value="has_limit ? license_limit : ''" :onChange="onChange"
                                          :required="!!has_limit" :disabled="!has_limit" :error="errors.license_limit"
                                          :placeholder="has_limit ? '' : lang('unlimited')" />
                        </div>
                    </div>
                </div>

                <div class="card-footer">
                    <action-button :action="isEdit ? 'update' : 'save'" :loading="saving" @click="onSubmit" />
                </div>
            </template>
        </div>
    </div>
</template>

<script setup>
import { computed, ref, onBeforeMount } from 'vue'
import { useRouter } from 'vue-router'
import { useForm } from 'vee-validate'
import axios from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler'
import { getIdFromUrl, lang } from '@/helpers/extraLogics'
import { licenseSchema } from '@/validations/admin/licenseValidations'
import { validateForm } from '@/helpers/formUtils.js'
import { DateTime } from 'luxon'
import TextField from '@/components/Reusable/FormField/TextField.vue'
import NumberField from '@/components/Reusable/FormField/NumberField.vue'
import RadioButton from '@/components/Reusable/FormField/RadioButton.vue'
import TreeSelect from '@/components/Reusable/FormField/TreeSelect.vue'
import { useBaseUrl } from '@/core/composables/useBaseUrl'

const baseUrl = useBaseUrl()
const router = useRouter()

const { errors, setErrors, setFieldError } = useForm()

const title = ref('create_new_license')
const isEdit = ref(false)
const loading = ref(false)
const saving = ref(false)
const license_status = ref(1)
const radioOptions = [{ name: 'active', value: 1 }, { name: 'inactive', value: 0 }]
const license_require_domain = ref(0) // as orders do: only a license with a domain needs one
const domainOptions = [{ name: 'yes', value: 1 }, { name: 'no', value: 0 }]
const apiEndpoint = ref('')
const license_id = ref('')
const product_id = ref('')
const product_obj = ref(null)
const client_id = ref('')
const client_name = ref('')
const license_code = ref('')
const agents = ref('') // empty = unlimited
const license_order_number = ref('')
const api_key_secret = ref('')
const license_ip = ref('')
const license_domain = ref('')
const license_machine_id = ref('')
const license_limit = ref(1)
const has_limit = ref(1) // 0 = unlimited, saved as a limit of 0
const saved_status = ref(null)
// What is left empty on a new license comes from its order
const fromOrder = computed(() => !isEdit.value && !!license_order_number.value)
const agentsField = computed(() => {
    const digits = license_code.value.replace(/[\s-]/g, '').match(/^.{12}(\d{4})$/)?.[1]
    if (license_code.value) return { value: Number(digits) || '', disabled: true, placeholder: lang(digits ? 'agents_placeholder' : 'agents_from_code') }
    if (fromOrder.value) return { value: '', disabled: true, placeholder: lang('taken_from_order') }
    return { value: agents.value, disabled: false, placeholder: lang('agents_placeholder') }
})
const emailsCustomer = computed(() => isEdit.value && !!saved_status.value && !license_status.value && !!license_order_number.value)
const license_expire_date = ref('')
const license_comments = ref('')

function onChange(value, name) {
    setFieldError(name, undefined)
    if (name === 'product') {
        product_id.value = value ?? ''
        product_obj.value = value
        setFieldError('product', undefined)
    } else if (name === 'client') {
        client_id.value = value ? value.client_id : ''
        client_name.value = value ? value.full_name : ''
        setFieldError('client', undefined)
    } else {
        const map = {
            license_code, agents, license_order_number, license_ip, license_domain, license_machine_id, license_limit,
            license_expire_date, license_comments,
            license_status, license_require_domain, has_limit
        }
        if (map[name] !== undefined) {
            map[name].value = value !== undefined && value !== null ? value : ''
        }
    }
}

async function isValid() {
    return await validateForm(licenseSchema, {
        product:              product_id.value,
        has_limit:            has_limit.value,
        license_limit:        license_limit.value,
    }, setErrors)
}

function getInitialValues(id) {
    loading.value = true
    axios.get('/api/admin/license/' + id).then(res => {
        let resData = res.data.data
        let licenseData = res.data.data.license
        licenseData['api_key_secret'] = licenseData.api_key_secret ? licenseData.api_key_secret.split(',') : ''
        licenseData['license_expire_date'] = licenseData.license_expire_date ? DateTime.fromSQL(licenseData.license_expire_date).toFormat('dd-MM-yyyy') : ''

        product_id.value = resData.product_name[0].product_id
        product_obj.value = { id: resData.product_name[0].product_id, name: resData.product_name[0].product_title }
        client_id.value = resData.client_name[0].client_id
        client_name.value = resData.client_name[0].full_name
        license_id.value = licenseData.id
        api_key_secret.value = licenseData.api_key_secret
        license_code.value = licenseData.license_code
        license_order_number.value = licenseData.license_order_number
        has_limit.value = licenseData.license_limit === 0 ? 0 : 1
        license_limit.value = licenseData.license_limit || 1
        saved_status.value = licenseData.license_status
        license_ip.value = licenseData.license_ip
        license_comments.value = licenseData.license_comments
        // The model casts this to true/false; the radio options are 1/0, so true matched
        // neither and the saved "Yes" looked unselected (and unsaved) on every reload.
        license_require_domain.value = licenseData.license_require_domain ? 1 : 0
        license_status.value = licenseData.license_status
        license_domain.value = licenseData.license_domain
        license_machine_id.value = licenseData.license_machine_id
        license_expire_date.value = licenseData.license_expire_date
    }).catch(err => errorHandler(err, 'license')).finally(() => {
        loading.value = false
    })
}

async function onSubmit() {
    if (!await isValid()) return
    saving.value = true
    const data = {}
    if (license_id.value) data['id'] = license_id.value
    data['product_id'] = product_id.value ? product_id.value : ''
    data['license_status'] = license_status.value ? 1 : 0
    data['license_require_domain'] = license_require_domain.value ? 1 : 0
    if (client_id.value) data['client_id'] = client_id.value
    if (client_name.value) data['client_name'] = client_name.value
    if (license_order_number.value) data['license_order_number'] = license_order_number.value
    data['license_ip'] = license_ip.value
    data['license_domain'] = license_domain.value
    data['license_machine_id'] = license_machine_id.value
    data['license_limit'] = has_limit.value ? license_limit.value : 0
    data['license_comments'] = license_comments.value
    if (license_expire_date.value) data['license_expire_date'] = DateTime.fromFormat(String(license_expire_date.value), 'dd-MM-yyyy').toFormat('yyyy-MM-dd')
    data['license_code'] = license_code.value
    if (!isEdit.value && !agentsField.value.disabled && agents.value) data['agents'] = agents.value

    axios.post(apiEndpoint.value, data).then(res => {
        successHandler(res, 'license')
        if (license_id.value) {
            getInitialValues(license_id.value)
            saving.value = false
        } else {
            // The button stays busy until the list opens: a second click would create a second license.
            setTimeout(() => { router.push('/licenses/list') }, 2000)
        }
    }).catch(err => {
        errorHandler(err, 'license', { setErrors })
        saving.value = false
    })
}

onBeforeMount(() => {
    const path = globalThis.location.pathname
    const licId = getIdFromUrl(path)
    if (path.indexOf('edit') >= 0) {
        title.value = 'edit_license'
        isEdit.value = true
        getInitialValues(licId)
        license_id.value = licId
        apiEndpoint.value = '/api/admin/license/edit'
    } else {
        apiEndpoint.value = '/api/admin/license/add'
    }
})
</script>
