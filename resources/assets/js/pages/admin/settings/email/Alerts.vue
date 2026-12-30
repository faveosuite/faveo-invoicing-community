<template>
    <div>
        <AppAlert :componentName="COMPONENT" />
        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title">{{ __('message.notification_alerts') }}</h4>
            </div>

            <div class="card-body">
                <div v-if="loading" class="row justify-content-center py-3"><loader /></div>
                <p v-else-if="!categories.length" class="text-muted mb-0">{{ __('message.no_data_available') }}</p>

                <!-- One row per email: who receives it is the badge, the Email column says whether it is
                     sent. A group's switch turns all its emails on or off. -->
                <div v-else class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead>
                            <tr>
                                <th class="text-muted fw-normal">{{ __('message.notification_type') }}</th>
                                <th class="text-muted fw-normal text-center" style="width: 8rem">
                                    <i class="fas fa-envelope me-1"></i>{{ __('message.email') }}
                                </th>
                            </tr>
                        </thead>
                        <tbody v-for="cat in categories" :key="cat.category">
                            <tr class="table-light">
                                <td colspan="2">
                                    <div class="d-flex align-items-center gap-2">
                                        <button type="button" class="btn btn-link btn-sm p-0 text-muted text-uppercase fw-bold text-decoration-none small"
                                                :aria-expanded="String(!collapsed[cat.category])" @click="collapsed[cat.category] = !collapsed[cat.category]">
                                            {{ __(cat.lang_key) }}
                                            <i class="fas ms-1" :class="collapsed[cat.category] ? 'fa-chevron-down' : 'fa-chevron-up'"></i>
                                        </button>
                                        <Switch :name="cat.category" :value="groupOn(cat)" :onChange="val => setGroup(cat, val)" />
                                    </div>
                                </td>
                            </tr>
                            <template v-if="!collapsed[cat.category]">
                                <tr v-for="alert in cat.alerts" :key="alert.id">
                                    <td>
                                        <div>
                                            {{ alertName(alert) }}
                                            <span class="badge ms-1" :class="alert.audience === 'admin' ? 'text-bg-warning' : 'text-bg-primary'">{{ recipientName(alert.audience) }}</span>
                                            <span v-if="alert.required" class="badge text-bg-secondary ms-1" :title="__('message.email_required_help')">{{ __('message.email_required') }}</span>
                                        </div>
                                        <div class="text-muted small">{{ __(alert.desc_lang_key) }}</div>
                                    </td>
                                    <td class="text-center">
                                        <input class="form-check-input m-0 align-middle" type="checkbox" :checked="alert.active || alert.required"
                                               :disabled="alert.required" :aria-label="`${alertName(alert)}: ${__('message.email')}`" @change="alert.active = $event.target.checked">
                                    </td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
            </div>

            <div v-if="!loading && categories.length" class="card-footer">
                <action-button action="save" :loading="saving" @click="save" />
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, reactive, onMounted } from 'vue'
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import Switch from '@/components/Reusable/FormField/Switch.vue'

const COMPONENT = 'notification-alerts'

const loading = ref(true)
const saving = ref(false)
const categories = ref([])
const collapsed = reactive({})

// A plugin's email may have no name string: show its subject instead.
function alertName(alert) {
    const key = `message.template_name_${alert.template}`
    const name = __(key)
    return name === key ? alert.subject : name
}

const recipientName = audience => audience === 'admin' ? __('message.audience_admin') : __('message.alert_client')

const groupOn = cat => cat.alerts.some(a => a.active && !a.required)

// Required emails stay on whatever the group switch says.
function setGroup(cat, active) {
    if (groupOn(cat) !== active) cat.alerts.forEach(a => { a.active = active || !!a.required })
}

async function save() {
    saving.value = true
    try {
        const alerts = categories.value.flatMap(c => c.alerts.map(a => ({ id: a.id, active: a.active })))
        const res = await http.patch('/notify/alerts', { alerts })
        successHandler(res, COMPONENT)
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        saving.value = false
    }
}

onMounted(async () => {
    try {
        const res = await http.get('/notify/alerts')
        categories.value = res.data.data
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        loading.value = false
    }
})
</script>
