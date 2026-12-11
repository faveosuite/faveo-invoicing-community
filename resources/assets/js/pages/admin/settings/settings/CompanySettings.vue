<template>
    <div>
        <AppAlert :componentName="COMPONENT" />
        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title">{{ __('message.company-settings') }}</h4>
            </div>

            <div v-if="loading" class="row justify-content-center py-3"><loader /></div>

            <template v-else>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-4">
                            <TextField name="company" :label="__('message.company')" :required="true" :value="form.company" :onChange="onChange" :error="errors.company" />
                        </div>
                        <div class="col-md-4">
                            <TextField name="company_email" type="email" :label="__('message.company-email')" :required="true" :value="form.company_email" :onChange="onChange" :error="errors.company_email" />
                        </div>
                        <div class="col-md-4">
                            <PhoneField name="phone" :label="__('message.phone')" :required="true" :value="form.phone" :onChange="onChange" :initialCountry="form.phone_country_iso ? form.phone_country_iso.toLowerCase() : 'auto'" :error="errors.phone" @countryChange="onPhoneCountryChange" />
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-4">
                            <TextField name="website" :label="__('message.website')" :required="true" :value="form.website" :onChange="onChange" placeholder="https://example.com" :error="errors.website" />
                        </div>
                        <div class="col-md-4">
                            <TextField name="city" :label="__('message.city')" :value="form.city" :onChange="onChange" />
                        </div>
                        <div class="col-md-4">
                            <TextField name="zip" :label="__('message.zip')" :value="form.zip" :onChange="onChange" />
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-12">
                            <TextField name="address" :label="__('message.address')" :required="true" type="textarea" :value="form.address" :rows="3" :onChange="onChange" :error="errors.address" />
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-4">
                            <DynamicSelect name="state" :label="__('message.state')" :required="true" :elements="stateOptions" :value="form.state" :onChange="onChange" :searchable="true" :error="errors.state" />
                        </div>
                        <div class="col-md-4">
                            <DynamicSelect name="country" :label="__('message.country')" :required="true" :elements="countryOptions" :value="form.country" :onChange="onCountryChange" :searchable="true" :error="errors.country" />
                        </div>
                        <div v-if="isIndia" class="col-md-4">
                            <TextField name="gstin" :label="__('message.gstin')" :value="form.gstin" :onChange="onChange" :error="errors.gstin" />
                        </div>
                        <div v-if="isIndia" class="col-md-4">
                            <TextField name="cin_no" :label="__('message.cin')" :value="form.cin_no" :onChange="onChange" />
                        </div>
                    </div>

                    <div class="card card-light mt-2">
                        <div class="card-header">
                            <h5 class="card-title mb-0">{{ __('message.application_details') }}</h5>
                        </div>
                        <div class="card-body">
                            <div class="row">
                                <div class="col-md-4">
                                    <TextField name="title" :label="__('message.application_title')" :value="form.title" :onChange="onChange" />
                                </div>
                                <div class="col-md-4">
                                    <TextField name="knowledge_base_url" :label="__('message.knowledge_base_url')" :value="form.knowledge_base_url" :onChange="onChange" />
                                </div>
                                <div class="col-md-4">
                                    <div class="d-flex align-items-start gap-2">
                                        <TextField name="client_brand_color" :label="__('message.client_brand_color')" :hint="__('message.client_brand_color_help')"
                                                   :value="form.client_brand_color" :onChange="onChange" :error="errors.client_brand_color"
                                                   :max="7" :spellcheck="false" autocomplete="off" :inputStyle="{ maxWidth: '130px' }" />
                                        <div>
                                            <span class="form-label d-block invisible" aria-hidden="true">&nbsp;</span>
                                            <input type="color" class="form-control form-control-color" :value="brandPicker"
                                                   :aria-label="__('message.client_brand_color')" @input="onChange($event.target.value, 'client_brand_color')">
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="card card-light">
                        <div class="card-header">
                            <h5 class="card-title mb-0">{{ __('message.logos_and_images') }}</h5>
                        </div>
                        <div class="card-body">
                            <div class="row mb-2">
                                <div class="col-md-4 text-center">
                                    <div class="d-inline-flex align-items-center gap-2">
                                        <Switch name="defaulticon" :value="defaulticon" :onChange="(val) => defaulticon = val" />
                                        <span class="fw-normal">{{ __('message.use_default') }}</span>
                                    </div>
                                </div>
                                <div class="col-md-4 text-center">
                                    <div class="d-inline-flex align-items-center gap-2">
                                        <Switch name="defaultlogo" :value="defaultlogo" :onChange="(val) => defaultlogo = val" />
                                        <span class="fw-normal">{{ __('message.use_default') }}</span>
                                    </div>
                                </div>
                                <div class="col-md-4 text-center">
                                    <div class="d-inline-flex align-items-center gap-2">
                                        <Switch name="defaultclientlogo" :value="defaultclientlogo" :onChange="(val) => defaultclientlogo = val" />
                                        <span class="fw-normal">{{ __('message.use_default') }}</span>
                                    </div>
                                </div>
                            </div>
                            <div class="row">
                                <ImageUpload :label="__('message.fav-icon')" :labelStyle="{ visibility: 'hidden' }" :value="icon" name="icon" :onChange="onImageChange" btnName="change_icon" classname="col-sm-4 text-center" :is_default="defaulticon" :componentName="COMPONENT" />
                                <ImageUpload :label="__('message.admin-logo')" :labelStyle="{ visibility: 'hidden' }" :value="logo_admin_agent" name="logo_admin_agent" :onChange="onImageChange" classname="col-sm-4 text-center" :is_default="defaultlogo" :componentName="COMPONENT" />
                                <ImageUpload :label="__('message.client-logo')" :labelStyle="{ visibility: 'hidden' }" :value="logo" name="logo" :onChange="onImageChange" classname="col-sm-4 text-center" :is_default="defaultclientlogo" :componentName="COMPONENT" />
                            </div>
                        </div>
                    </div>
                </div>

                <div class="card-footer">
                    <action-button action="save" :loading="saving" @click="save" />
                </div>
            </template>
        </div>
    </div>
</template>

<script setup>
import { reactive, ref, computed, onMounted } from 'vue'
import { useForm } from 'vee-validate'
import { validateForm } from '@/helpers/formUtils.js'
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import ImageUpload from '@/components/Reusable/FormField/ImageUpload.vue'
import TextField from '@/components/Reusable/FormField/TextField.vue'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'
import PhoneField from '@/components/Reusable/FormField/PhoneField.vue'
import Switch from '@/components/Reusable/FormField/Switch.vue'
import { systemSettingsSchema } from '@/validations/admin/systemSettingsValidations'

const COMPONENT = 'company-settings'

const { errors, setErrors, setFieldError } = useForm()

const loading = ref(true)
const saving  = ref(false)

const countryOptions  = ref([])
const stateOptions    = ref([])

const icon             = ref('')
const logo_admin_agent = ref('')
const logo             = ref('')

const selectedIcon            = ref(null)
const selectedLogoAdminAgent  = ref(null)
const selectedLogo            = ref(null)

const selectedIconName            = ref('')
const selectedLogoAdminAgentName  = ref('')
const selectedLogoName            = ref('')

const defaulticon      = ref(false)
const defaultlogo      = ref(false)
const defaultclientlogo = ref(false)

const form = reactive({
    company: '',
    company_email: '',
    title: '',
    website: '',
    phone: '',
    phone_code: '',
    phone_country_iso: '',
    address: '',
    city: '',
    state: null,
    country: null,
    zip: '',
    cin_no: '',
    gstin: '',
    knowledge_base_url: '',
    client_brand_color: '#3da6d7',
})

// the native picker only takes a full #rrggbb: keep the last good colour while one is typed
const brandPicker = computed(() => /^#[0-9a-fA-F]{6}$/.test(form.client_brand_color) ? form.client_brand_color : '#3da6d7')

// GSTIN and CIN are Indian registrations — only relevant when the company is in India.
const isIndia = computed(() => form.country?.id === 'IN')

onMounted(async () => {
    try {
        const res  = await http.get(`/settings/system-data`)
        const data = res.data?.data ?? {}
        const s    = data.settings ?? {}

        form.company              = s.company              ?? ''
        form.company_email        = s.company_email        ?? ''
        form.title                = s.title                ?? ''
        form.website              = s.website              ?? ''
        form.phone                = s.phone                ?? ''
        form.phone_code           = s.phone_code           ?? ''
        form.phone_country_iso    = s.phone_country_iso    ?? ''
        form.address              = s.address              ?? ''
        form.city                 = s.city                 ?? ''
        form.zip                  = s.zip                  ?? ''
        form.cin_no               = s.cin_no               ?? ''
        form.gstin                = s.gstin                ?? ''
        form.knowledge_base_url   = s.knowledge_base_url   ?? ''
        form.client_brand_color   = s.client_brand_color   ?? '#3da6d7'

        countryOptions.value  = (data.countries  ?? []).map(c  => ({ id: c.country_code_char2, name: c.country_name }))
        stateOptions.value    = (data.states      ?? []).map(st => ({ id: stateValue(st),       name: stateLabel(st) }))

        form.country          = countryOptions.value.find(c  => c.id  === s.country)          ?? null
        form.state            = stateOptions.value.find(st   => st.id === s.state)             ?? null

        icon.value             = s.fav_icon    ?? ''
        logo_admin_agent.value = s.admin_logo  ?? ''
        logo.value             = s.logo        ?? ''
    } catch (e) {
        errorHandler(e, COMPONENT, { setErrors })
    } finally {
        loading.value = false
    }
})

function stateValue(s) { return s.state_subdivision_code ?? s.iso2 ?? String(s.id) }
function stateLabel(s)  { return s.state_subdivision_name ?? s.primary_level_name ?? s.name }

function onChange(val, name) {
    setFieldError(name, undefined)
    form[name] = val
}

function onCountryChange(val) {
    setFieldError('country', undefined)
    form.country = val
    loadStates()
}

function onPhoneCountryChange({ iso, dialCode }) {
    form.phone_country_iso = iso
    form.phone_code        = dialCode
}

async function loadStates() {
    form.state = null
    const code = form.country?.id
    if (!code) { stateOptions.value = []; return }
    try {
        const res = await http.get(`/get-state/${code}`)
        stateOptions.value = (res.data?.data?.states ?? []).map(st => ({ id: stateValue(st), name: stateLabel(st) }))
    } catch (e) {
        errorHandler(e, COMPONENT, { setErrors })
    }
}

function onImageChange(value, name) {
    switch (name) {
        case 'icon':
            icon.value = value.image; selectedIcon.value = value.file; selectedIconName.value = value.name; break
        case 'logo_admin_agent':
            logo_admin_agent.value = value.image; selectedLogoAdminAgent.value = value.file; selectedLogoAdminAgentName.value = value.name; break
        case 'logo':
            logo.value = value.image; selectedLogo.value = value.file; selectedLogoName.value = value.name; break
    }
}

async function save() {
    // Hidden fields must not keep stale values (GSTIN prints on invoices) or block validation.
    if (!isIndia.value) {
        form.gstin  = ''
        form.cin_no = ''
    }
    if (!await validateForm(systemSettingsSchema, form, setErrors)) return

    saving.value = true
    try {
        const fd = new FormData()
        fd.append('company',              form.company              ?? '')
        fd.append('company_email',        form.company_email        ?? '')
        fd.append('title',                form.title                ?? '')
        fd.append('website',              form.website              ?? '')
        fd.append('phone',                form.phone                ?? '')
        fd.append('phone_code',           form.phone_code           ?? '')
        fd.append('phone_country_iso',    form.phone_country_iso    ?? '')
        fd.append('address',              form.address              ?? '')
        fd.append('city',                 form.city                 ?? '')
        fd.append('zip',                  form.zip                  ?? '')
        fd.append('cin_no',               form.cin_no               ?? '')
        fd.append('gstin',                form.gstin                ?? '')
        fd.append('knowledge_base_url',   form.knowledge_base_url   ?? '')
        fd.append('client_brand_color',   form.client_brand_color   ?? '')
        fd.append('country',              form.country?.id          ?? '')
        fd.append('state',                form.state?.id            ?? '')
        fd.append('defaulticon',          defaulticon.value      ? 1 : 0)
        fd.append('defaultlogo',          defaultlogo.value      ? 1 : 0)
        fd.append('defaultclientlogo',    defaultclientlogo.value ? 1 : 0)

        if (!defaulticon.value && selectedIcon.value)
            fd.append('fav-icon',   selectedIcon.value,        selectedIconName.value)
        if (!defaultlogo.value && selectedLogoAdminAgent.value)
            fd.append('admin-logo', selectedLogoAdminAgent.value, selectedLogoAdminAgentName.value)
        if (!defaultclientlogo.value && selectedLogo.value)
            fd.append('logo',       selectedLogo.value,        selectedLogoName.value)

        fd.append('_method', 'PATCH')

        const res = await http.post(`/settings/system-data`, fd, {
            headers: { 'Content-Type': 'multipart/form-data' },
        })
        successHandler(res, COMPONENT)
    } catch (e) {
        errorHandler(e, COMPONENT, { setErrors, excludeFields: ['fav-icon', 'admin-logo', 'logo'] })
    } finally {
        saving.value = false
    }
}
</script>
