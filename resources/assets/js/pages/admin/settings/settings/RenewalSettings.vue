<template>
    <div>
        <AppAlert :componentName="COMPONENT" />
        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title">{{ __('message.renewal_settings') }}</h4>
            </div>

            <div v-if="loading" class="row justify-content-center py-3"><loader /></div>

            <!-- Not after a failed load: saving the blank defaults would switch everything off -->
            <template v-else-if="loaded">
                <div class="card-body">
                    <!-- Master switch, right by its label -->
                    <div class="d-flex align-items-center gap-3 mb-4">
                        <span class="d-flex align-items-center gap-2">
                            <span id="renewals-auto-label" class="fw-bold">{{ __('message.renewal_auto_label') }}</span>
                            <Tooltip :message="__('message.renewal_settings_auto_hint')" size="small" />
                        </span>
                        <Switch name="autorenewal_status" labelledby="renewals-auto-label" :value="form.autorenewal_status" :onChange="val => form.autorenewal_status = val" />
                    </div>

                    <!-- When a subscription renews: reminded, charged, retried, suspended, cancelled -->
                    <div class="card card-light mb-3" data-section="renewal">
                        <div class="card-header"><h4 class="card-title">{{ __('message.renewal_section_renewal') }}</h4></div>
                        <div class="card-body pb-0">
                            <div class="row">
                                <div v-for="f in SCHEDULE" :key="f.name" class="col-md-4" :data-field="f.name">
                                    <DynamicSelect
                                        :name="'renewals-' + f.name"
                                        :label="__('message.' + f.label)"
                                        :tooltip="__('message.' + f.label + '_hint')"
                                        :elements="optionsFor(f, form[f.name]).filter(o => !f.multiple || !form[f.name].includes(o.id))"
                                        :value="f.multiple ? optionsFor(f, form[f.name]).filter(o => form[f.name].includes(o.id)) : (optionsFor(f, form[f.name]).find(o => o.id === form[f.name]) ?? null)"
                                        :onChange="val => form[f.name] = f.multiple ? (val || []).map(o => o.id).sort((a, b) => a - b) : (val?.id ?? null)"
                                        :multiple="!!f.multiple"
                                        :closeOnSelect="!f.multiple"
                                        :clearable="false"
                                        :error="errors[f.name]"
                                    />
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Other emails and automatic deletions: run daily; switch each on and pick its days -->
                    <div v-for="section in TASK_SECTIONS" :key="section.title" class="card card-light mb-3" :data-section="section.title">
                        <div class="card-header"><h4 class="card-title">{{ __('message.' + section.title) }}</h4></div>
                        <div class="card-body">
                            <div class="row">
                                <div v-for="t in section.tasks" :key="t.job" class="col-md-4" :data-task="t.job">
                                    <div class="d-flex align-items-center gap-2 mb-2">
                                        <span :id="'task-label-' + t.job" class="fw-bold">{{ __('message.' + t.label) }}</span>
                                        <Tooltip :message="__('message.' + t.label + '_hint')" size="small" />
                                        <Switch :name="'task_' + t.job" :labelledby="'task-label-' + t.job" :value="!!tasks[t.job]?.active"
                                                :onChange="val => tasks[t.job].active = val" />
                                    </div>
                                    <DynamicSelect
                                        :name="'task-days-' + t.job"
                                        classname="mb-0"
                                        :ariaLabel="__('message.' + t.label)"
                                        :elements="optionsFor(t, tasks[t.job].days).filter(o => !t.multiple || !tasks[t.job].days.includes(o.id))"
                                        :value="t.multiple ? optionsFor(t, tasks[t.job].days).filter(o => tasks[t.job].days.includes(o.id)) : (optionsFor(t, tasks[t.job].days).find(o => o.id === tasks[t.job].days) ?? null)"
                                        :onChange="val => tasks[t.job].days = t.multiple ? (val || []).map(o => o.id).sort((a, b) => a - b) : (val?.id ?? null)"
                                        :multiple="t.multiple"
                                        :closeOnSelect="!t.multiple"
                                        :clearable="false"
                                        :disabled="!tasks[t.job]?.active"
                                    />
                                </div>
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
import { reactive, ref, onMounted } from 'vue'
import { useForm } from 'vee-validate'
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import Switch from '@/components/Reusable/FormField/Switch.vue'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'
import Tooltip from '@/components/Reusable/Tooltip.vue'

const COMPONENT = 'renewal-settings'

// Each option says what it means: "7 days before", "3 days after", "8 attempts"
const dayOptions = (values, wording) => values.map(v => ({ id: v, name: __('message.' + wording + (v === 1 ? '_one' : ''), { days: v }) }))

// One list of days for every field; each field shows only the part its limits allow.
const DAYS = [1, 2, 3, 5, 7, 10, 14, 15, 21, 30, 45, 60, 90, 120]
const last = list => Math.max(0, ...(list ?? []))

// The settings depend on each other, so each one's limits follow the others' current values
// and a clashing combination can't be picked from either side:
//   retries happen before suspension, and there are fewer of them than attempts;
//   suspension comes after the last retry and before cancelling;
//   unpaid-invoice reminders go out before unpaid invoices are deleted.
const SCHEDULE = [
    { name: 'billing_reminder_days', label: 'billing_reminder_days', wording: 'renewal_days_before',
      limits: () => [1, 60] },
    { name: 'billing_retry_days', label: 'billing_retry_days', wording: 'renewal_days_after', multiple: true,
      limits: () => [1, Math.min(99, (form.auto_renewal_grace_days ?? 100) - 1)],
      full: () => form.billing_retry_days.length >= (form.billing_max_attempts ?? 8) - 1 },
    { name: 'billing_max_attempts', label: 'billing_max_attempts', wording: 'renewal_n_attempts', values: [1, 2, 3, 4, 5, 6, 7, 8],
      limits: () => [form.billing_retry_days.length + 1, 8] },
    { name: 'auto_renewal_grace_days', label: 'billing_grace_days', wording: 'renewal_days_after_due',
      limits: () => [Math.max(8, last(form.billing_retry_days) + 1), Math.min(60, (form.billing_cancel_days ?? 121) - 1)] },
    { name: 'billing_cancel_days', label: 'billing_cancel_days', wording: 'renewal_days_after_due',
      limits: () => [Math.max(9, (form.auto_renewal_grace_days ?? 0) + 1), 120] },
]

// Run daily by the system (they look for what falls on one exact day): on/off and days only.
const TASK_SECTIONS = [
    { title: 'renewal_reminders', tasks: [
        { job: 'expiryMail',      label: 'renewal_task_feature_ending',   multiple: true, wording: 'renewal_days_before' },
        { job: 'postExpirymail',  label: 'renewal_task_feature_ended',    multiple: true, wording: 'renewal_days_after' },
        { job: 'invoiceReminder', label: 'renewal_task_invoice_reminder', multiple: true, wording: 'renewal_days_after_invoice',
          limits: () => [1, tasks.invoice.active && tasks.invoice.days ? tasks.invoice.days - 1 : 120] },
    ] },
    { title: 'renewal_after_end', tasks: [
        { job: 'cloud',   label: 'renewal_task_cloud_deletion',   multiple: false, wording: 'renewal_days_after_expiry' },
        { job: 'invoice', label: 'renewal_task_invoice_deletion', multiple: false, wording: 'renewal_days_after_invoice',
          limits: () => [tasks.invoiceReminder.active ? last(tasks.invoiceReminder.days) + 1 : 1, 120] },
    ] },
]

const { errors, setErrors } = useForm()
const loading = ref(true)
const loaded  = ref(false)
const saving  = ref(false)
const form = reactive({
    autorenewal_status: false, billing_reminder_days: null, billing_retry_days: [], billing_max_attempts: null,
    auto_renewal_grace_days: null, billing_cancel_days: null,
})
const tasks = reactive(Object.fromEntries(TASK_SECTIONS.flatMap(s => s.tasks).map(t => [t.job, { active: false, days: t.multiple ? [] : null }])))

// What a field offers: the shared days within its limits, plus whatever is saved (never hidden).
// A multi-select that has reached its count offers nothing more until one is removed.
function optionsFor(f, saved) {
    const [min, max] = f.limits ? f.limits() : [1, 120]
    const picked = (Array.isArray(saved) ? saved : [saved]).filter(v => v !== null && v !== undefined)
    const free = f.full?.() ? [] : (f.values ?? DAYS).filter(v => v >= min && v <= max)
    return dayOptions([...new Set([...free, ...picked])].sort((a, b) => a - b), f.wording)
}

onMounted(async () => {
    try {
        const { data } = await http.get('/settings/renewals-data')
        const { tasks: saved = {}, billing_retry_days: retry = '', ...settings } = data.data ?? {}
        Object.assign(form, settings)
        form.autorenewal_status = !!form.autorenewal_status
        form.billing_retry_days = String(retry).split(',').map(d => Number.parseInt(d, 10)).filter(d => !Number.isNaN(d))
        Object.entries(saved).forEach(([job, t]) => { if (tasks[job]) tasks[job] = { active: !!t.active, days: t.days ?? tasks[job].days } })
        loaded.value = true
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        loading.value = false
    }
})

async function save() {
    saving.value = true
    try {
        const res = await http.patch('/settings/renewals-data', {
            ...form,
            autorenewal_status: form.autorenewal_status ? 1 : 0,
            billing_retry_days: form.billing_retry_days.join(','),
            tasks: { ...tasks },
        })
        successHandler(res, COMPONENT)
    } catch (e) {
        errorHandler(e, COMPONENT, { setErrors })
    } finally {
        saving.value = false
    }
}

defineExpose({ form, tasks, optionsFor })
</script>
