<template>
  <Modal
    :showModal="show"
    :onClose="closeModal"
    :showCloseBtn="false"
    :closeOnBackdrop="true"
  >
    <template #title>
      <h2 class="modal-title h5 fw-bold">{{ __('message.book_a_demo') }}</h2>
    </template>

    <template #fields>
      <Alert componentName="BookDemoModal" />

      <div class="row">
        <div class="col-md-6">
          <ClientField
            name="demoname"
            :label="__('message.name')"
            :modelValue="form.name"
            :error="errors.name"
            :required="true"
            autocomplete="name"
            :spellcheck="false"
            @update:modelValue="form.name = $event; setFieldError('name', undefined)"
          />
        </div>
        <div class="col-md-6">
          <ClientField
            name="demoemail"
            type="email"
            :label="__('message.email_address')"
            :modelValue="form.email"
            :error="errors.email"
            :required="true"
            autocomplete="email"
            :spellcheck="false"
            @update:modelValue="form.email = $event; setFieldError('email', undefined)"
          />
        </div>
      </div>

      <PhoneField
        name="Mobile"
        :label="__('message.mobile')"
        :required="true"
        :value="form.mobile"
        :error="errors.mobile"
        :onChange="onMobileInput"
        @countryChange="onCountryChange"
      />

      <ClientField
        name="demomessage"
        type="textarea"
        :label="__('message.contact_message')"
        :modelValue="form.message"
        :error="errors.message"
        :required="true"
        :rows="4"
        @update:modelValue="form.message = $event; setFieldError('message', undefined)"
      />

      <RecaptchaField ref="captchaRef" action="demo" class="mt-2" />

      <Honeypot ref="honeypotRef" name="demo" v-model="honeypotPayload" />
    </template>

    <template #controls>
      <action-button action="cancel" @click="closeModal" />
      <action-button action="submit" icon="fa fa-book" :label="__('message.book_a_demo')" :loading="submitting" @click="submit" />
    </template>
  </Modal>
</template>

<script setup>
import { reactive, ref, watch } from 'vue'
import { useForm } from 'vee-validate'
import { __ } from '@/plugins/i18n'
import { useAlertStore } from '@/core/stores/alert'
import { demoSchema } from '@/validations/client/demoValidations'
import http from '@/plugins/axios'
import { scrollToFirstError } from '@/helpers/formUtils.js'
import { errorHandler } from '@/helpers/responseHandler.js'
import Modal from '../common/Modal.vue'
import Alert from '@/components/Reusable/Alert.vue'
// ClientField/PhoneField/Honeypot resolve via global registration (themes/porto/index.js).
// A local static import here would skip Vite's dynamic-import CSS preload for
// this eagerly-loaded modal, leaving the component unstyled on some pages.
import { RecaptchaField } from '@recaptcha'

const props = defineProps({
  show: { type: Boolean, default: false },
})

const emit = defineEmits(['close'])

const alertStore = useAlertStore()
const { errors, setErrors, setFieldError } = useForm()

const captchaRef = ref(null)
const submitting = ref(false)
const honeypotRef = ref(null)
const honeypotPayload = ref({})

const form = reactive({
  name: '',
  email: '',
  mobile: '',
  country_code: '',
  message: '',
})

watch(() => props.show, async (val) => {
  if (val) {
    form.name = ''
    form.email = ''
    form.mobile = ''
    form.country_code = ''
    form.message = ''
    setErrors({})
    captchaRef.value?.reset()
    honeypotRef.value?.reload()
  }
})

function onMobileInput(value) {
  form.mobile = String(value).replace(/[^\d]/g, '')
  setFieldError('mobile', undefined)
}

function onCountryChange({ dialCode }) {
  form.country_code = '+' + dialCode
}

function closeModal() {
  alertStore.unsetAlert()
  emit('close')
}

async function submit() {
  try {
    demoSchema.validateSync(
      { name: form.name, email: form.email, mobile: form.mobile, message: form.message },
      { abortEarly: false },
    )
  } catch (err) {
    const map = {}
    err.inner?.forEach(e => { if (e.path && !map[e.path]) map[e.path] = e.message })
    setErrors(map)
    scrollToFirstError()
    return
  }

  submitting.value = true
  try {
    const captchaPayload = await captchaRef.value?.getPayload()
    if (!captchaRef.value?.disabled && !captchaPayload?.['g-recaptcha-response']) {
      return
    }
    const payload = {
      demoname:     form.name,
      demoemail:    form.email,
      Mobile:       form.mobile,
      country_code: form.country_code,
      demomessage:  form.message,
      ...captchaPayload,
    }
    if (Object.keys(honeypotPayload.value).length) {
      payload.demo = honeypotPayload.value
    }
    const res = await http.post('demo-request', payload)
    form.name = ''
    form.email = ''
    form.mobile = ''
    form.country_code = ''
    form.message = ''
    setErrors({})
    captchaRef.value?.reset()
    alertStore.setAlert({
      message: res?.data?.message ?? __('message.message_sent_successfully_400'),
      type: 'success',
      component_name: 'BookDemoModal',
    })
  } catch (e) {
    if (e?.response?.data?.data?.show_v2_recaptcha) {
      captchaRef.value?.triggerFallback()
      return
    }
    captchaRef.value?.reset()
    // 412s arrive as { field: msg } (incl. the hidden `demo` honeypot) — errorHandler flattens them.
    errorHandler(e, 'BookDemoModal')
  } finally {
    submitting.value = false
  }
}
</script>
