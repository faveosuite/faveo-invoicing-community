<template>
    <div>
        <AppAlert :componentName="COMPONENT" />
        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title">{{ __('message.email_settings') }}</h4>
            </div>

            <div v-if="loading" class="row justify-content-center py-3"><loader /></div>

            <template v-else>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-4">
                            <DynamicSelect
                                name="driver"
                                :label="__('message.mail_driver')"
                                :elements="driverOptions"
                                :value="form.driver"
                                :onChange="onDriverChange"
                            />
                        </div>
                        <div class="col-md-4">
                            <TextField name="email" :label="__('message.from_email')" :value="form.email" :onChange="onChange" />
                        </div>
                        <div class="col-md-4">
                            <TextField name="from_name" :label="__('message.from_name')" :value="form.from_name" :onChange="onChange" />
                        </div>
                    </div>

                    <template v-if="form.driver?.id === 'smtp'">
                        <div class="row">
                            <div class="col-md-4">
                                <TextField name="host" :label="__('message.smtp_host')" :required="true" :value="form.host" :onChange="onChange" :error="errors.host" />
                            </div>
                            <div class="col-md-4">
                                <TextField name="port" :label="__('message.smtp_port')" :required="true" :value="form.port" :onChange="onChange" :error="errors.port" />
                            </div>
                            <div class="col-md-4">
                                <DynamicSelect
                                    name="encryption"
                                    :label="__('message.encryption')"
                                    :elements="encryptionOptions"
                                    :value="form.encryption"
                                    :onChange="(val) => form.encryption = val"
                                />
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-4">
                                <TextField name="password" :label="__('message.password')" type="password" :value="form.password" :onChange="onChange" />
                            </div>
                        </div>
                    </template>

                    <template v-if="['mailgun', 'ses'].includes(form.driver?.id)">
                        <div class="row">
                            <div class="col-md-4">
                                <TextField name="secret" :label="__('message.secret')" :required="true" :value="form.secret" :onChange="onChange" :error="errors.secret" />
                            </div>
                            <div v-if="form.driver?.id === 'mailgun'" class="col-md-4">
                                <TextField name="domain" :label="__('message.admin_domain')" :required="true" :value="form.domain" :onChange="onChange" :error="errors.domain" />
                            </div>
                            <div v-if="form.driver?.id === 'ses'" class="col-md-4">
                                <TextField name="key" :label="__('message.db_key')" :required="true" :value="form.key" :onChange="onChange" :error="errors.key" />
                            </div>
                            <div v-if="form.driver?.id === 'ses'" class="col-md-4">
                                <TextField name="region" :label="__('message.region')" :required="true" :value="form.region" :onChange="onChange" :error="errors.region" />
                            </div>
                        </div>
                    </template>
                </div>

                <div class="card-footer">
                    <action-button action="save" :loading="saving" @click="submit" />
                    <action-button variant="secondary" icon="fas fa-paper-plane" :label="__('message.send_test_email')" class="ms-2" @click="openTest" />
                </div>
            </template>
        </div>

        <AppModal :showModal="testing" :onClose="() => testing = false" :showCloseBtn="false">
            <template #title><h4>{{ __('message.send_test_email') }}</h4></template>
            <template #alert><AppAlert :componentName="TEST_MODAL" /></template>
            <template #fields>
                <TextField name="from" :label="__('message.from')" :value="savedEmail" :disabled="true" />
                <TextField name="to" type="email" :label="__('message.to')" :required="true" :value="test.to"
                           :onChange="val => test.to = val" :error="testErrors.to" />
                <TextField name="subject" :label="__('message.template_subject')" :required="true" :value="test.subject"
                           :onChange="val => test.subject = val" :error="testErrors.subject" />
                <TextField name="message" type="textarea" rows="4" :label="__('message.test_email_message')" :required="true" :value="test.message"
                           :onChange="val => test.message = val" :error="testErrors.message" />
            </template>
            <template #controls>
                <action-button action="cancel" @click="testing = false" />
                <action-button action="submit" :label="__('message.send')" :loading="sending" @click="sendTest" />
            </template>
        </AppModal>
    </div>
</template>

<script setup>
import { reactive, ref, onMounted } from 'vue'
import { useForm } from 'vee-validate'
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import { validateForm } from '@/helpers/formUtils.js'
import { buildEmailSettingsSchema } from '@/validations/admin/emailValidations'

const COMPONENT = 'email-settings'

const { errors, setErrors, setFieldError, resetForm } = useForm()
const loading = ref(true)
const saving  = ref(false)
const TEST_MODAL = 'email-test-send'
const savedEmail = ref('') // the test is sent with the saved settings, not unsaved edits
const testing = ref(false)
const sending = ref(false)
const test = reactive({ to: '', subject: '', message: '' })
const testErrors = ref({})

const driverOptions = [
    { id: 'smtp',      name: 'SMTP'       },
    { id: 'mail',      name: 'PHP Mail'   },
    { id: 'mailgun',   name: 'Mailgun'    },
    { id: 'ses',       name: 'Amazon SES' },
]

const encryptionOptions = [
    { id: 'ssl',      name: 'SSL'      },
    { id: 'tls',      name: 'TLS'      },
    { id: 'starttls', name: 'STARTTLS' },
]

const form = reactive({
    driver: null, email: '', from_name: '', host: '', port: '',
    encryption: null, password: '', secret: '', domain: '', key: '', region: '',
})

function onDriverChange(val) {
    resetForm()
    form.driver = val
}

function onChange(val, name) {
    setFieldError(name, undefined)
    form[name] = val
}

onMounted(async () => {
    try {
        const res = await http.get(`/settings/email`)
        const d = res.data?.data ?? {}
        savedEmail.value = d.email ?? ''
        Object.assign(form, {
            driver:     driverOptions.find(o => o.id === d.driver) ?? null,
            email:      d.email      ?? '',
            from_name:  d.from_name  ?? '',
            host:       d.host       ?? '',
            port:       d.port       ?? '',
            encryption: encryptionOptions.find(o => o.id === d.encryption) ?? null,
            password:   '',
            secret:     d.secret     ?? '',
            domain:     d.domain     ?? '',
            key:        d.key        ?? '',
            region:     d.region     ?? '',
        })
    } catch (e) { errorHandler(e, COMPONENT, { setErrors }) }
    finally { loading.value = false }
})

function openTest() {
    Object.assign(test, { to: '', subject: __('message.test_email_subject'), message: __('message.test_email_body') })
    testErrors.value = {}
    testing.value = true
}

async function sendTest() {
    sending.value = true
    testErrors.value = {}
    try {
        const res = await http.post('/settings/email/test', { ...test })
        successHandler(res, COMPONENT)
        testing.value = false
    } catch (e) {
        errorHandler(e, TEST_MODAL, { setErrors: errs => testErrors.value = errs })
    } finally {
        sending.value = false
    }
}

async function submit() {
    const driverId = form.driver?.id
    if (!await validateForm(buildEmailSettingsSchema(driverId), form, setErrors)) return

    saving.value = true
    try {
        const payload = {
            ...form,
            driver:     form.driver?.id     ?? '',
            encryption: form.encryption?.id ?? '',
        }
        const res = await http.patch(`/settings/email`, payload)
        successHandler(res, COMPONENT)
        savedEmail.value = form.email
    } catch (e) { errorHandler(e, COMPONENT, { setErrors }) }
    finally { saving.value = false }
}
</script>
