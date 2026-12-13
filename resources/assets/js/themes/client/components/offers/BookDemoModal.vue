<template>
  <modal :showModal="show" :onClose="closeModal" :showCloseBtn="false">
    <template #title>
      <h2 class="m-0 text-lg font-semibold text-ink-1">{{ __('message.book_a_demo') }}</h2>
    </template>

    <template #fields>
      <alert componentName="BookDemoModal" />

      <div class="grid gap-x-4 sm:grid-cols-2">
        <ClientField name="demoname" :label="__('message.name')" :modelValue="form.name" :error="errors.name"
                     :required="true" autocomplete="name" :spellcheck="false"
                     @update:modelValue="form.name = $event; setFieldError('name', undefined)" />
        <ClientField name="demoemail" type="email" :label="__('message.email_address')" :modelValue="form.email" :error="errors.email"
                     :required="true" autocomplete="email" :spellcheck="false"
                     @update:modelValue="form.email = $event; setFieldError('email', undefined)" />
      </div>

      <phone-with-country-code name="mobile" labelName="mobile" :required="true"
                               :value="form.mobile" countryCode="" :onChange="onMobileInput"
                               @countCode="dialCode => form.country_code = '+' + dialCode" />

      <ClientField name="demomessage" type="textarea" :label="__('message.contact_message')" :modelValue="form.message" :error="errors.message"
                   :required="true" :rows="4"
                   @update:modelValue="form.message = $event; setFieldError('message', undefined)" />

      <RecaptchaField ref="captchaRef" action="demo" class="mt-2" />

      <Honeypot ref="honeypotRef" name="demo" v-model="honeypotPayload" />
    </template>

    <template #controls>
      <button type="button" class="client-btn-alt" @click="closeModal">{{ __('message.cancel') }}</button>
      <button type="button" class="client-btn" :disabled="submitting" @click="submit">
        <mat-icon :icon="submitting ? 'fas fa-circle-notch fa-spin' : 'fas fa-book'" />{{ __('message.book_a_demo') }}
      </button>
    </template>
  </modal>
</template>

<script setup>
import { onBeforeUnmount, reactive, ref, watch } from 'vue'
import { useForm } from 'vee-validate'
import { __ } from '@/plugins/i18n'
import { useAlertStore } from '@/core/stores/alert'
import { store } from '@/themes/client/store.js'
import { demoSchema } from '@/validations/client/demoValidations'
import http from '@/plugins/axios'
import { scrollToFirstError } from '@/helpers/formUtils.js'
import { errorHandler } from '@/helpers/responseHandler.js'
import { RecaptchaField } from '@recaptcha'

const props = defineProps({
  show: { type: Boolean, default: false },
})

const emit = defineEmits(['close'])

const alertStore = useAlertStore()
const { errors, setErrors, setFieldError } = useForm()
// The phone field reads its error from the theme store
watch(() => errors.value.mobile, msg => store.dispatch('setValidationError', msg ? { mobile: msg } : {}))
onBeforeUnmount(() => store.dispatch('unsetValidationError'))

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

function resetForm() {
  Object.assign(form, { name: '', email: '', mobile: '', country_code: '', message: '' })
  setErrors({})
  captchaRef.value?.reset()
}

watch(() => props.show, (val) => {
  if (val) {
    resetForm()
    honeypotRef.value?.reload()
  }
})

function onMobileInput(value) {
  form.mobile = String(value).replace(/[^\d]/g, '')
  setFieldError('mobile', undefined)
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
    resetForm()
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
