<template>
    <div>
        <AppAlert :componentName="COMPONENT" />

        <div class="card card-light">
            <div class="card-header">
                <h3 class="card-title">{{ __('message.cron-setting') }}</h3>
            </div>

            <div v-if="loading" class="row justify-content-center py-3"><loader /></div>

            <template v-else>
                <div class="card-body">

                    <!-- The crontab line to copy -->
                    <div class="d-flex align-items-center gap-2 mb-2">
                        <span class="fw-bold">{{ __('message.copy-cron-command-description') }}</span>
                        <Tooltip :message="__('message.cron_command_hint')" size="small" />
                    </div>

                    <div class="card p-3 bg-light mb-4">
                        <div class="row align-items-center g-2">
                            <div class="col-sm-2">
                                <span class="fs-5 text-muted fw-bold">* &nbsp;* &nbsp;* &nbsp;* &nbsp;*</span>
                            </div>
                            <div class="col-sm-4">
                                <DynamicSelect
                                    v-if="phpPath !== 'other'"
                                    name="php_path"
                                    :elements="phpPathOptions"
                                    :value="phpPathOptions.find(o => o.id === phpPath) ?? null"
                                    :onChange="(o) => phpPath = o?.id ?? ''"
                                />
                                <div v-else class="input-group">
                                    <input type="text" class="form-control" v-model="customPhpPath"
                                           :placeholder="__('message.specify_php_executable')" />
                                    <button class="btn btn-outline-secondary" type="button" @click="clearPhpPath">
                                        <i class="fas fa-times"></i>
                                    </button>
                                </div>
                            </div>
                            <div class="col-sm-5">
                                <code class="text-break code-inherit">{{ cronCommand }}</code>
                            </div>
                            <div class="col-sm-1 text-center">
                                <span v-if="!copying" class="clickable"
                                      :title="__('message.verify_and_copy_command')"
                                      @click="copyCommand">
                                    <i class="far fa-clipboard fa-2x text-secondary"></i>
                                </span>
                                <span v-else>
                                    <i class="fas fa-circle-notch fa-spin fa-2x text-secondary"></i>
                                </span>
                            </div>
                        </div>
                        <small v-if="!execEnabled" class="text-warning mt-2 d-block">
                            <i class="fas fa-exclamation-triangle"></i>
                            {{ __('message.please_enable_php_exec_for_cronjob_check') }}
                        </small>
                    </div>

                    <!-- Each clean-up as a card: on/off, how often, and how long to keep. Cards in a row match in height. -->
                        <div class="row">
                            <div v-for="job in jobs" :key="job.key" class="col-md-6 mb-3 d-flex" :data-job="job.key">
                                <div class="info-box w-100 mb-0">
                                    <span class="info-box-icon bg-info">
                                        <i :class="job.icon"></i>
                                    </span>

                                    <div class="info-box-content">
                                        <div class="d-flex align-items-center gap-2 mb-2">
                                            <Checkbox :name="job.key" :value="!!statuses[job.key]" :label="job.label" :onChange="(val) => statuses[job.key] = val" />
                                            <Tooltip :message="job.info" size="small" />
                                        </div>

                                        <div class="row g-2 align-items-center">
                                            <div class="col-sm-6">
                                                <div class="d-flex gap-2">
                                                    <div class="flex-grow-1">
                                                        <DynamicSelect
                                                            :name="'schedule_' + job.key"
                                                            classname="mb-0"
                                                            :ariaLabel="job.label + ': ' + __('message.cron_how_often')"
                                                            :elements="commandOptions"
                                                            :value="commandOptions.find(o => o.id === conditionForms[job.key].condition) ?? null"
                                                            :onChange="(o) => onScheduleChange(job.key, o?.id ?? '')"
                                                            :clearable="false"
                                                            :disabled="!statuses[job.key]"
                                                        />
                                                    </div>
                                                    <input v-if="conditionForms[job.key].condition === 'dailyAt'" v-model="conditionForms[job.key].at"
                                                           type="time" class="form-control cron-time" :disabled="!statuses[job.key]" :aria-label="__('message.daily_at')">
                                                </div>
                                            </div>
                                            <div class="col-sm-6">
                                                <DynamicSelect
                                                    data-task-days
                                                    :name="'days_' + job.key"
                                                    classname="mb-0"
                                                    :ariaLabel="dayFieldOf[job.key].label"
                                                    :elements="dayFieldOf[job.key].elements"
                                                    :value="dayFieldOf[job.key].elements.find(o => o.id === days[job.key]) ?? null"
                                                    :onChange="(val) => days[job.key] = val?.id ?? ''"
                                                    :clearable="false"
                                                    :disabled="!statuses[job.key]"
                                                />
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                </div>

                <div class="card-footer">
                    <action-button action="save" type="button" :loading="saving" @click="save" />
                </div>
            </template>
        </div>

    </div>
</template>

<script setup>
import { reactive, ref, computed, onMounted } from 'vue'
import Tooltip from '@/components/Reusable/Tooltip.vue'
import Checkbox from '@/components/Reusable/FormField/Checkbox.vue'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import { __ } from '@/plugins/i18n'

const COMPONENT = 'cron-settings'

const loading         = ref(true)
const saving          = ref(false)
const copying         = ref(false)
const cronPath        = ref('')
const phpPath         = ref('')
const phpPaths        = ref([])
const customPhpPath   = ref('')
const execEnabled     = ref(false)

const phpPathOptions = computed(() => [
    ...phpPaths.value.map(p => ({ id: p, name: p })),
    { id: 'other', name: __('message.other') },
])

const cronCommand = computed(() => {
    const path = phpPath.value === 'other' ? customPhpPath.value : phpPath.value
    return path
        ? `${path} -q ${cronPath.value} schedule:run 2>&1`
        : `${cronPath.value} schedule:run 2>&1`
})

const commandOptions = [
    { id: 'everyMinute',        name: __('message.every_minute') },
    { id: 'everyFiveMinutes',   name: __('message.every_five_minutes') },
    { id: 'everyTenMinutes',    name: __('message.every_ten_minutes') },
    { id: 'everyThirtyMinutes', name: __('message.every_thirty_minutes') },
    { id: 'hourly',             name: __('message.hourly') },
    { id: 'daily',              name: __('message.daily') },
    { id: 'dailyAt',            name: __('message.daily_at') },
    { id: 'weekly',             name: __('message.weekly') },
    { id: 'monthly',            name: __('message.monthly') },
    { id: 'yearly',             name: __('message.yearly') },
]

const jobs = [
    // Clean-ups only: the customer billing tasks (reminders, deleting what ended) run daily and are set in Billing → Renewals & reminders
    { key: 'deleteLogs',                  label: __('message.delete_activity'),                          icon: 'fas fa-trash-alt',     info: __('message.cron_trigger_deletion_activity_logs') },
    { key: 'msg91Reports',                label: __('message.msg91_reports_deletion'),                   icon: 'fas fa-comments',      info: __('message.cron_trigger_deletion_msg91_reports') },
    { key: 'reoon',                       label: __('message.reoon_logs_deletion'),                      icon: 'fas fa-shield-alt',    info: __('message.cron_trigger_deletion_reoon_logs') },
    { key: 'systemLogs',                  label: __('message.system_logs_deletion'),                     icon: 'fas fa-cog',           info: __('message.cron_trigger_deletion_system_logs') },
    { key: 'installationLogs',            label: __('message.installation_logs_cleanup'),                icon: 'fas fa-download',      info: __('message.cron_trigger_deletion_installation_logs') },
    { key: 'licenseReportsCleanup',       label: __('message.license_reports_cleanup'),                  icon: 'fas fa-key',           info: __('message.cron_trigger_deletion_license_reports') },
    { key: 'licenseCallbacksCleanup',     label: __('message.license_callbacks_cleanup'),                icon: 'fas fa-exchange-alt',  info: __('message.cron_trigger_deletion_license_callbacks') },
    { key: 'licenseCrackReportsCleanup',  label: __('message.license_crack_reports_cleanup'),            icon: 'fas fa-bug',           info: __('message.cron_trigger_deletion_license_crack') },
    { key: 'licenseSystemReportsCleanup', label: __('message.license_system_reports_cleanup'),           icon: 'fas fa-server',        info: __('message.cron_trigger_deletion_license_system') },
    { key: 'licenseVersionsCleanup',      label: __('message.license_versions_cleanup'),                 icon: 'fas fa-code-branch',   info: __('message.cron_trigger_deletion_license_versions') },
]

const statuses       = reactive({})
const conditionForms = reactive({})
// Each clean-up's days, keyed by job: one number (0 = delete all).
const days = reactive({
    msg91Reports: 30, reoon: 30,
    systemLogs: 30, installationLogs: 30, licenseReportsCleanup: 30,
    licenseCallbacksCleanup: 30, licenseCrackReportsCleanup: 30, licenseSystemReportsCleanup: 30,
    licenseVersionsCleanup: 30, deleteLogs: 30,
})

// Each option says what it does: "Keep 180 days", or "Inactive after 30 days" for installations.
function makeOptions(values, deleteLabel = '', wording = 'cron_keep_days') {
    return values.map(v => ({
        id: v,
        name: v === 0 && deleteLabel ? deleteLabel : __('message.' + wording, { days: v }),
    }))
}

const licenseElements = makeOptions([720, 365, 180, 90, 30, 15, 7, 1])

const dayFields = [
    { key: 'msg91Reports',                label: __('message.msg91_report_days'),      tooltip: __('message.msg91_report_days_tooltip'),      elements: makeOptions([720, 365, 180, 150, 60, 30, 15, 5, 2, 0], __('message.delete_all_reports')) },
    { key: 'reoon',                       label: __('message.reoon_log_days'),         tooltip: __('message.reoon_log_days_tooltip'),         elements: makeOptions([30, 15, 10, 5, 1]) },
    { key: 'systemLogs',                  label: __('message.system_log_days'),        tooltip: __('message.system_log_days_tooltip'),        elements: makeOptions([720, 365, 180, 150, 60, 30, 15, 5, 2, 0], __('message.delete_all_logs')) },
    { key: 'installationLogs',            label: __('message.installation_log_days'),  tooltip: __('message.installation_log_days_tooltip'),  elements: makeOptions([720, 365, 180, 90, 30, 15, 7, 1], '', 'cron_inactive_after') },
    { key: 'licenseReportsCleanup',       label: __('message.license_reports_days'),   tooltip: __('message.license_reports_days_tooltip'),   elements: licenseElements },
    { key: 'licenseCallbacksCleanup',     label: __('message.license_callbacks_days'), tooltip: __('message.license_callbacks_days_tooltip'), elements: licenseElements },
    { key: 'licenseCrackReportsCleanup',  label: __('message.license_crack_days'),     tooltip: __('message.license_crack_days_tooltip'),     elements: licenseElements },
    { key: 'licenseSystemReportsCleanup', label: __('message.license_system_days'),    tooltip: __('message.license_system_days_tooltip'),    elements: licenseElements },
    { key: 'licenseVersionsCleanup',      label: __('message.license_versions_days'),  tooltip: __('message.license_versions_days_tooltip'),  elements: licenseElements },
    { key: 'deleteLogs',                  label: __('message.activity_log_days'),      tooltip: __('message.activity_log_days_tooltip'),      elements: makeOptions([720, 365, 180, 150, 60, 30, 15, 5, 2, 0], __('message.delete_all_logs')) },
]

const dayFieldOf = Object.fromEntries(dayFields.map(f => [f.key, f]))

jobs.forEach(job => {
    statuses[job.key]       = false
    conditionForms[job.key] = { condition: 'daily', at: '' }
})

function onScheduleChange(jobKey, val) {
    conditionForms[jobKey].condition = val || 'daily'
}

onMounted(load)

async function load() {
    loading.value = true
    try {
        const res  = await http.get(`/settings/cron-data`)
        const data = res.data?.data ?? {}

        cronPath.value    = data.cron_path ?? ''
        phpPaths.value    = data.php_paths ?? []
        phpPath.value     = phpPaths.value[0] ?? ''
        execEnabled.value = Boolean(data.exec_enabled)

        Object.entries(data.tasks ?? {}).forEach(([job, task]) => {
            if (!conditionForms[job]) return
            statuses[job]                 = Boolean(task.active)
            conditionForms[job].condition = task.condition || 'daily'
            conditionForms[job].at        = task.at || ''
            if (job in days && task.days !== null && task.days !== undefined) days[job] = task.days
        })
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        loading.value = false
    }
}

function clearPhpPath() {
    phpPath.value       = ''
    customPhpPath.value = ''
}

async function copyCommand() {
    const path = phpPath.value === 'other' ? customPhpPath.value : phpPath.value
    copying.value = true
    try {
        const res = await http.post(`/verify-php-path`, { path })
        await navigator.clipboard.writeText(`* * * * * ${cronCommand.value}`)
        successHandler(res, COMPONENT)
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        copying.value = false
    }
}

function tasksPayload() {
    return jobs.reduce((payload, job) => {
        const form = conditionForms[job.key]
        payload[job.key] = {
            active: Boolean(statuses[job.key]),
            value:  form.condition === 'dailyAt' ? `dailyAt,${form.at || '00:00'}` : form.condition,
        }
        return payload
    }, {})
}

// One Save: when each task runs, then the clean-ups' days.
async function save() {
    saving.value = true
    try {
        await http.patch(`/settings/cron-data`, { tasks: tasksPayload() })
        const res = await http.patch(`/settings/cron-days`, { days })
        successHandler(res, COMPONENT)
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        saving.value = false
    }
}
</script>

<style scoped>
.info-box-icon { color: #ffffff !important; }
.code-inherit { color: inherit; }
.clickable { cursor: pointer; }
.cron-time { width: 7rem; }
</style>
