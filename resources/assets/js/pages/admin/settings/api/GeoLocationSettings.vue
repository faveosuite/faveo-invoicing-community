<template>
    <div>
        <AppAlert :componentName="COMPONENT" />

        <div v-if="loading" class="row justify-content-center py-3"><loader /></div>

        <template v-else>
            <!-- Licence key -->
            <div class="card card-light">
                <div class="card-header">
                    <h4 class="card-title">
                        {{ __('message.maxmind') }}
                        <Tooltip :message="__('message.maxmind_key_tooltip')" />
                    </h4>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-6">
                            <TextField
                                name="license_key"
                                type="password"
                                :label="__('message.maxmind_license_key')"
                                :value="form.license_key"
                                :placeholder="__('message.maxmind_key_placeholder')"
                                :required="true"
                                :error="errors.license_key"
                                :onChange="(val, key) => { setFieldError(key, undefined); form[key] = val }"
                            />
                            <p v-if="state.has_key" class="text-muted small mb-0 mt-1">
                                {{ __('message.maxmind_key_saved_hint', { hint: state.key_hint }) }}
                            </p>
                        </div>
                    </div>
                </div>
                <div class="card-footer">
                    <action-button action="save" :loading="saving" @click="save" />
                    <action-button v-if="state.has_key" variant="secondary" icon="fas fa-trash" class="ms-2"
                        :label="__('message.remove')" @click="showRemove = true" />
                </div>
            </div>

            <!-- Country database -->
            <div class="card card-light">
                <div class="card-header">
                    <h4 class="card-title">
                        {{ __('message.geo_database') }}
                        <Tooltip :message="__('message.geo_database_tooltip')" />
                    </h4>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-3 mb-3">
                            <span class="form-label fw-bold d-block">{{ __('message.status') }}</span>
                            <span :class="['badge', dbBadge.class]">{{ dbBadge.label }}</span>
                        </div>
                        <div class="col-md-3 mb-3">
                            <span class="form-label fw-bold d-block">{{ __('message.geo_database_built') }}</span>
                            {{ state.database.built_at ? formatDate(state.database.built_at) : '—' }}
                        </div>
                        <div class="col-md-3 mb-3">
                            <span class="form-label fw-bold d-block">{{ __('message.geo_database_size') }}</span>
                            {{ state.database.size ? megabytes(state.database.size) : '—' }}
                        </div>
                        <div class="col-md-3 mb-3">
                            <span class="form-label fw-bold d-block">{{ __('message.geo_database_last_update') }}</span>
                            {{ state.last_update_at ? formatDate(state.last_update_at) : __('message.geo_database_never') }}
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-12">
                            <span class="form-label fw-bold d-block">{{ __('message.geo_database_source') }}</span>
                            {{ state.database.fresh ? __('message.geo_source_database') : __('message.geo_source_services') }}
                        </div>
                    </div>
                    <div v-if="state.last_update_error" class="alert alert-danger mt-3 mb-0">
                        {{ state.last_update_error }}
                    </div>
                </div>
                <div v-if="state.has_key" class="card-footer">
                    <action-button variant="primary" icon="fas fa-download" :label="__('message.geo_database_update_now')"
                        :loading="updating" @click="updateNow" />
                </div>
            </div>
        </template>

        <DeleteModal
            v-if="showRemove"
            :showModal="true"
            :onClose="() => showRemove = false"
            deleteUrl="/settings/geolocation"
            :title="__('message.remove')"
            :message="__('message.maxmind_key_remove_confirm')"
            :btnLabel="__('message.remove')"
            :componentName="COMPONENT"
            @deleted="load"
        />
    </div>
</template>

<script setup>
import { computed, reactive, ref, onMounted } from 'vue'
import { useForm } from 'vee-validate'
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import { validateForm } from '@/helpers/formUtils.js'
import { formatDateTime as formatDate } from '@/helpers/extraLogics.js'
import TextField from '@/components/Reusable/FormField/TextField.vue'
import Tooltip from '@/components/Reusable/Tooltip.vue'
import DeleteModal from '@/components/Reusable/DeleteModal.vue'
import { maxmindKeySchema } from '@/validations/admin/geoLocationValidations'

const COMPONENT = 'geolocation-settings'

const { errors, setErrors, setFieldError } = useForm()

const loading    = ref(true)
const saving     = ref(false)
const updating   = ref(false)
const showRemove = ref(false)

const form  = reactive({ license_key: '' })
const state = reactive({ has_key: false, key_hint: '', database: {}, last_update_at: null, last_update_error: null })

const dbBadge = computed(() => {
    if (state.database.fresh)  return { class: 'bg-success', label: __('message.geo_database_in_use') }
    if (state.database.exists) return { class: 'bg-warning', label: __('message.geo_database_outdated') }
    return { class: 'bg-secondary', label: __('message.geo_database_missing') }
})

const megabytes = (bytes) => `${Math.round(bytes / 1048576)} MB`

const apply = (data) => Object.assign(state, data ?? {})

async function load() {
    try {
        apply((await http.get('/settings/geolocation')).data?.data)
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        loading.value = false
    }
}

async function save() {
    if (!await validateForm(maxmindKeySchema, form, setErrors)) return

    saving.value = true
    try {
        const res = await http.post('/settings/geolocation', { license_key: form.license_key })
        apply(res.data?.data)
        form.license_key = ''
        successHandler(res, COMPONENT)
    } catch (e) {
        errorHandler(e, COMPONENT, { setErrors })
    } finally {
        saving.value = false
    }
}

async function updateNow() {
    updating.value = true
    try {
        const res = await http.post('/settings/geolocation/update')
        apply(res.data?.data)
        successHandler(res, COMPONENT)
    } catch (e) {
        apply(e.response?.data?.data) // the error is also shown on the card
        errorHandler(e, COMPONENT)
    } finally {
        updating.value = false
    }
}

onMounted(load)
</script>
