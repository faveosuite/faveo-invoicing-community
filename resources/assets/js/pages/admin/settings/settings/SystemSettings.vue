<template>
    <div>
        <AppAlert :componentName="COMPONENT" />
        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title">{{ __('message.system-settings') }}</h4>
            </div>

            <div v-if="loading" class="row justify-content-center py-3"><loader /></div>

            <template v-else>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-6">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <label class="form-label fw-bold mb-0" for="date_format">{{ __('message.date_format') }}<span class="text-danger ms-1">*</span></label>
                                <small v-if="datePreview" class="text-muted fst-italic">{{ __('message.eg') }}{{ datePreview }})</small>
                            </div>
                            <DynamicSelect
                                name="date_format"
                                label=""
                                :required="false"
                                :elements="dateFormatOptions"
                                :value="form.date_format"
                                :onChange="onChange"
                                :error="errors.date_format"
                            />
                        </div>
                        <div class="col-md-6">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <label class="form-label fw-bold mb-0" for="time_format">{{ __('message.time_format') }}<span class="text-danger ms-1">*</span></label>
                                <small v-if="timePreview" class="text-muted fst-italic">{{ __('message.eg') }}{{ timePreview }})</small>
                            </div>
                            <DynamicSelect
                                name="time_format"
                                label=""
                                :required="false"
                                :elements="timeFormatOptions"
                                :value="form.time_format"
                                :onChange="onChange"
                                :error="errors.time_format"
                            />
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6">
                            <DynamicSelect
                                name="timezone_id"
                                :label="__('message.timezone')"
                                :required="true"
                                :elements="timezoneOptions"
                                :value="form.timezone_id"
                                :onChange="onChange"
                                :searchable="true"
                                :error="errors.timezone_id"
                            />
                        </div>
                        <div class="col-md-6">
                            <DynamicSelect
                                name="default_currency"
                                :label="__('message.default-currency')"
                                :required="true"
                                :elements="currencyOptions"
                                :value="form.default_currency"
                                :onChange="onChange"
                                :searchable="true"
                                :error="errors.default_currency"
                            />
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6">
                            <DynamicSelect
                                name="language"
                                :label="__('message.language')"
                                :required="true"
                                :elements="languageOptions"
                                :value="form.language"
                                :onChange="onChange"
                                :searchable="true"
                                :error="errors.language"
                            />
                        </div>
                        <div class="col-md-6">
                            <TextField
                                name="installation_inactive_days"
                                type="number"
                                :label="__('message.installation_inactive_days')"
                                :hint="__('message.installation_inactive_days_tooltip')"
                                :required="true"
                                :value="form.installation_inactive_days"
                                :onChange="onChange"
                                :error="errors.installation_inactive_days"
                            />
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
import { DateTime } from 'luxon'
import { phpToLuxon } from '@/helpers/luxonHelpers'
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'
import TextField from '@/components/Reusable/FormField/TextField.vue'

const COMPONENT = 'system-settings'

const { errors, setFieldError } = useForm()

const loading = ref(true)
const saving  = ref(false)

const timezoneOptions   = ref([])
const dateFormatOptions = ref([])
const timeFormatOptions = ref([])
const languageOptions   = ref([])
const currencyOptions   = ref([])

const form = reactive({
    timezone_id:  null,
    date_format:  null,
    time_format:  null,
    language:     null,
    default_currency: null,
    installation_inactive_days: 7,
})

const datePreview = computed(() => {
    if (!form.date_format?.id) return ''
    try { return DateTime.now().toFormat(phpToLuxon(form.date_format.id)) } catch { return '' }
})

const timePreview = computed(() => {
    if (!form.time_format?.id) return ''
    try { return DateTime.now().toFormat(phpToLuxon(form.time_format.id)) } catch { return '' }
})


onMounted(async () => {
    try {
        const res  = await http.get(`/settings/system-data`)
        const data = res.data?.data ?? {}
        const s    = data.settings ?? {}

        timezoneOptions.value   = (data.timezones    ?? []).map(t => ({ id: t.id,    name: t.location || t.name }))
        dateFormatOptions.value = (data.date_formats ?? []).map(f => ({ id: f.value, name: f.label }))
        timeFormatOptions.value = (data.time_formats ?? []).map(f => ({ id: f.value, name: f.label }))
        // Same "Name (native name)" label as the navbar picker — zh-hans and zh-hant are both named
        // "Chinese", only the translation tells Simplified from Traditional.
        currencyOptions.value   = (data.currencies   ?? []).map(c => ({ id: c.code,    name: `${c.name} (${c.code})` }))
        languageOptions.value   = (data.languages    ?? []).map(l => ({
            id: l.locale,
            name: l.translation ? `${l.name || l.locale} (${l.translation})` : (l.name || l.locale),
        }))

        form.timezone_id = timezoneOptions.value.find(t => t.id === s.timezone_id)   ?? null
        form.date_format = dateFormatOptions.value.find(f => f.id === s.date_format) ?? null
        form.time_format = timeFormatOptions.value.find(f => f.id === s.time_format) ?? null
        form.language    = languageOptions.value.find(l => l.id === s.language)      ?? null
        form.default_currency = currencyOptions.value.find(c => c.id === s.default_currency) ?? null
        form.installation_inactive_days = s.installation_inactive_days ?? 7
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        loading.value = false
    }
})

function onChange(val, name) {
    setFieldError(name, undefined)
    form[name] = val
}

async function save() {
    const days = Number(form.installation_inactive_days)
    if (!Number.isInteger(days) || days < 2 || days > 365) {
        setFieldError('installation_inactive_days', __('message.installation_inactive_days_range'))
        return
    }
    if (!form.timezone_id || !form.date_format || !form.time_format || !form.language || !form.default_currency) {
        if (!form.timezone_id) setFieldError('timezone_id', __('message.timezone_required'))
        if (!form.date_format) setFieldError('date_format', __('message.date_format_required'))
        if (!form.time_format) setFieldError('time_format', __('message.time_format_required'))
        if (!form.language) setFieldError('language', __('message.language_required'))
        if (!form.default_currency) setFieldError('default_currency', __('message.field_required'))
        return
    }

    saving.value = true
    try {
        const fd = new FormData()
        fd.append('timezone_id',  form.timezone_id?.id ?? '')
        fd.append('date_format',  form.date_format?.id ?? '')
        fd.append('time_format',  form.time_format?.id ?? '')
        fd.append('language',     form.language?.id    ?? '')
        fd.append('default_currency', form.default_currency?.id ?? '')
        fd.append('installation_inactive_days', String(days))
        fd.append('_method', 'PATCH')

        const res = await http.post(`/settings/datetime-data`, fd, {
            headers: { 'Content-Type': 'multipart/form-data' },
        })
        successHandler(res, COMPONENT)
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        saving.value = false
    }
}
</script>
