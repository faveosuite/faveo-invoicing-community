<template>
    <div>
        <AppAlert :componentName="COMPONENT" />
        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title">{{ __('message.renewal_settings') }}</h4>
            </div>

            <div v-if="loading" class="row justify-content-center py-3"><loader /></div>

            <template v-else>
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-start gap-3 mb-4">
                        <div>
                            <span id="renewals-auto-label" class="form-label fw-bold d-block mb-1">{{ __('message.auto_renewal') }}</span>
                            <div class="text-muted small">{{ __('message.renewal_settings_auto_hint') }}</div>
                        </div>
                        <Switch name="autorenewal_status" labelledby="renewals-auto-label" :value="form.autorenewal_status" :onChange="val => form.autorenewal_status = val" />
                    </div>

                    <h5 class="mb-3">{{ __('message.billing_settings') }}</h5>
                    <div class="row">
                        <div v-for="f in FIELDS" :key="f.name" class="col-md-4 mb-3">
                            <label :for="`renewals-${f.name}`" class="form-label fw-bold">{{ __('message.' + f.label) }}</label>
                            <input :id="`renewals-${f.name}`" v-model="form[f.name]" :type="f.type" class="form-control" :class="{ 'is-invalid': errors[f.name] }"
                                   :min="f.min" :aria-describedby="`renewals-${f.name}-hint`">
                            <div v-if="errors[f.name]" class="invalid-feedback">{{ errors[f.name] }}</div>
                            <div :id="`renewals-${f.name}-hint`" class="form-text">{{ __('message.' + f.label + '_hint') }}</div>
                        </div>
                    </div>

                    <!-- What a customer goes through, from the numbers above -->
                    <div class="border rounded p-3 bg-light" data-timeline>
                        <span class="fw-bold d-block mb-2">{{ __('message.renewal_timeline') }}</span>
                        <ol class="mb-0 ps-3">
                            <li v-for="step in timeline" :key="step">{{ step }}</li>
                        </ol>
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
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import Switch from '@/components/Reusable/FormField/Switch.vue'

const COMPONENT = 'renewal-settings'

// The billing engine's schedule: reminder, card retries, suspend and end for non-payment.
const FIELDS = [
    { name: 'billing_reminder_days',   label: 'billing_reminder_days', type: 'number', min: 0 },
    { name: 'billing_retry_days',      label: 'billing_retry_days',    type: 'text' },
    { name: 'billing_max_attempts',    label: 'billing_max_attempts',  type: 'number', min: 1 },
    { name: 'auto_renewal_grace_days', label: 'billing_grace_days',    type: 'number', min: 8 },
    { name: 'billing_cancel_days',     label: 'billing_cancel_days',   type: 'number', min: 9 },
]

const { errors, setErrors } = useForm()
const loading = ref(true)
const saving  = ref(false)
const form = reactive({ autorenewal_status: false, ...Object.fromEntries(FIELDS.map(f => [f.name, ''])) })

const timeline = computed(() => {
    const retries = String(form.billing_retry_days ?? '').split(',').map(d => d.trim()).filter(Boolean).join(', ')
    return [
        __('message.renewal_timeline_reminder', { days: form.billing_reminder_days }),
        __('message.renewal_timeline_charge'),
        retries ? __('message.renewal_timeline_retries', { days: retries }) : null,
        __('message.renewal_timeline_suspend', { days: form.auto_renewal_grace_days }),
        __('message.renewal_timeline_end', { days: form.billing_cancel_days }),
    ].filter(Boolean)
})

onMounted(async () => {
    try {
        const { data } = await http.get('/settings/renewals-data')
        Object.assign(form, data.data ?? {})
        form.autorenewal_status = !!form.autorenewal_status
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        loading.value = false
    }
})

async function save() {
    saving.value = true
    try {
        const res = await http.patch('/settings/renewals-data', { ...form, autorenewal_status: form.autorenewal_status ? 1 : 0 })
        successHandler(res, COMPONENT)
    } catch (e) {
        errorHandler(e, COMPONENT, { setErrors })
    } finally {
        saving.value = false
    }
}

defineExpose({ form, timeline })
</script>
