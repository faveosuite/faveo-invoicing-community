<template>
  <div class="pb-10">
    <!-- loading: centred title, then the form card and the contact card, in grey -->
    <Skeleton v-if="loadingInfo">
      <div class="mb-6 flex flex-col items-center gap-3"><span class="skel skel-xl" style="width: 220px"></span><span class="skel" style="width: 360px"></span></div>
      <div class="grid items-start gap-6 lg:grid-cols-12">
        <div class="client-panel-card grid gap-4 lg:col-span-7"><span class="skel skel-lg" style="width: 40%"></span><span v-for="n in 3" :key="n" class="skel skel-box !min-h-10"></span><span class="skel skel-box !min-h-32"></span></div>
        <Skeleton card title :lines="6" class="lg:col-span-5" />
      </div>
    </Skeleton>

    <template v-else>
      <header class="mb-6 text-center">
        <h1 class="client-page-title mb-2">{{ __('message.contact_us') }}</h1>
        <p class="m-0 mx-auto max-w-[52ch] text-ink-2 text-pretty">{{ __('message.feel_free') }}</p>
      </header>

      <div class="grid items-start gap-6 lg:grid-cols-12">
        <!-- Message form, or the "sent" note in its place -->
        <section class="client-panel-card lg:col-span-7" :aria-labelledby="sent ? 'contact-sent-h' : 'contact-form-h'">
          <div v-if="sent" class="contact-sent py-6 text-center" role="status">
            <span class="mb-4 inline-flex size-16 items-center justify-center rounded-full bg-state-ok text-2xl text-white ring-8 ring-state-ok-bg" aria-hidden="true">
              <mat-icon icon="fa-solid fa-check" />
            </span>
            <h2 id="contact-sent-h" class="client-card-title">{{ __('message.contact_sent_title') }}</h2>
            <p class="m-0 mx-auto mb-5 max-w-[44ch] text-ink-2">{{ sent }}</p>
            <button type="button" class="client-btn-alt" @click="sent = ''">{{ __('message.contact_send_another') }}</button>
          </div>

          <template v-else>
            <h2 id="contact-form-h" class="client-card-title">{{ __('message.contact_form_title') }}</h2>
            <alert :componentName="COMPONENT" />
            <form novalidate @submit.prevent="submit">
              <div class="grid gap-x-4 sm:grid-cols-2">
                <ClientField name="conName" :label="__('message.name')" required autocomplete="name" :spellcheck="false" maxlength="100"
                             v-model="form.name" :error="errors.name" @update:modelValue="setFieldError('name', undefined)" />
                <ClientField name="email" type="email" :label="__('message.email_address')" required autocomplete="email" maxlength="100"
                             v-model="form.email" :error="errors.email" @update:modelValue="setFieldError('email', undefined)" />
              </div>

              <phone-with-country-code name="Mobile" labelName="mobile" required
                                       :value="form.mobile" :countryCode="form.country_code"
                                       :onChange="onMobileInput"
                                       @countCode="dialCode => onCountryChange({ dialCode })" />

              <ClientField name="conmessage" type="textarea" :label="__('message.contact_message')" required rows="8" maxlength="5000"
                           v-model="form.message" :error="errors.message" @update:modelValue="setFieldError('message', undefined)" />

              <div class="mb-4">
                <RecaptchaField ref="captchaRef" action="contact" />
              </div>

              <button type="submit" class="client-btn mt-2" :disabled="submitting">
                <mat-icon :icon="submitting ? 'fa-solid fa-circle-notch fa-spin' : 'fa-solid fa-paper-plane'" class="icon-flip" />{{ __('message.contact_send_msg') }}
              </button>
            </form>
          </template>
        </section>

        <!-- Other ways to reach us: one compact card, a row each -->
        <aside v-if="info" class="client-panel-card lg:col-span-5" aria-labelledby="contact-ways-h">
          <h2 id="contact-ways-h" class="client-card-title">{{ __('message.contact_other_ways') }}</h2>
          <ul class="m-0 list-none divide-y divide-rule-soft p-0 [&>li]:flex [&>li]:gap-4 [&>li]:py-4 [&>li:first-child]:pt-0 [&>li:last-child]:pb-0">
            <li v-if="info.company_email">
              <span :class="WAY_ICON" aria-hidden="true"><mat-icon icon="fa-solid fa-envelope" /></span>
              <div class="min-w-0">
                <h3 :class="WAY_TITLE">{{ __('message.email') }}</h3>
                <a :href="`mailto:${info.company_email}`" :class="WAY_VALUE" class="break-words">{{ info.company_email }}</a>
              </div>
            </li>
            <li v-if="info.phone">
              <span :class="WAY_ICON" aria-hidden="true"><mat-icon icon="fa-solid fa-phone" /></span>
              <div class="min-w-0">
                <h3 :class="WAY_TITLE">{{ __('message.phone') }}</h3>
                <a :href="`tel:+${info.phone_code}${String(info.phone).replace(/\s/g, '')}`" :class="WAY_VALUE" dir="ltr">+{{ info.phone_code }} {{ info.phone }}</a>
              </div>
            </li>
            <li v-if="address">
              <span :class="WAY_ICON" aria-hidden="true"><mat-icon icon="fa-solid fa-location-dot" /></span>
              <div class="min-w-0">
                <h3 :class="WAY_TITLE">{{ __('message.our_office') }}</h3>
                <address class="m-0 font-semibold not-italic leading-normal text-ink-1">{{ address }}</address>
                <a :href="`https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(address)}`" target="_blank" rel="noopener"
                   class="mt-1.5 inline-block text-sm text-portal-header no-underline hover:underline">
                  {{ __('message.contact_open_maps') }}<span class="sr-only"> ({{ __('message.opens_new_tab') }})</span>
                </a>
              </div>
            </li>
          </ul>
        </aside>
      </div>
    </template>
  </div>
</template>

<script setup>
import Skeleton from '@/pages/client/components/Skeleton.vue'
import { reactive, ref, computed, onMounted, watch, onBeforeUnmount } from 'vue'
import { useForm } from 'vee-validate'
import { validateForm } from '@/helpers/formUtils.js'
import { __ } from '@/plugins/i18n'
import { useAlertStore } from '@/core/stores/alert'
import { useAuthStore } from '@/core/stores/auth'
import { contactUsSchema } from '@/validations/client/contactUsValidations'
import http from '@/plugins/axios'
import ClientField from '@/themes/client/components/form/ClientField.vue'
import { store } from '@/themes/client/store.js'
import { RecaptchaField } from '@recaptcha'

const COMPONENT = 'contact-us-page'

// Repeated classes of the "other ways to reach us" rows
const WAY_ICON  = 'inline-flex size-10 flex-none items-center justify-center rounded-full bg-brand-soft text-portal-header'
const WAY_TITLE = 'm-0 mb-0.5 text-[13px] font-medium leading-snug text-ink-3'
const WAY_VALUE = 'font-semibold text-ink-1 no-underline hover:text-portal-header hover:underline'

const alertStore = useAlertStore()
const { errors, setErrors, setFieldError } = useForm()

// The phone field shows its error from the theme store
watch(() => errors.value.mobile, msg => store.dispatch('setValidationError', msg ? { Mobile: msg } : {}))
onBeforeUnmount(() => store.dispatch('unsetValidationError'))

const captchaRef  = ref(null)
const submitting  = ref(false)
const loadingInfo = ref(true)
const info        = ref(null)
const honeypot    = ref(null)

// Logged in: who's writing is already known, so start with it filled in
const authUser = useAuthStore().user
const signedInName  = () => [authUser?.first_name, authUser?.last_name].filter(Boolean).join(' ')
const signedInEmail = () => authUser?.email ?? ''
const sent = ref('') // the server's "message sent" text, shown in place of the form

const address = computed(() => info.value
  ? [info.value.address, info.value.city, info.value.state, info.value.country, info.value.zip].filter(Boolean).join(', ')
  : '')

const form = reactive({
  name:         signedInName(),
  email:        signedInEmail(),
  mobile:       '',
  country_code: '',
  message:      '',
})

onMounted(async () => {
  try {
    const [infoRes, hpRes] = await Promise.all([
      http.get('contact-us-info'),
      http.get('honeypot').catch(() => ({ data: null })),
    ])
    info.value     = infoRes.data?.data ?? null
    honeypot.value = hpRes.data?.data ?? null
  } catch {
    // best-effort
  } finally {
    loadingInfo.value = false
  }
})

function onMobileInput(value) {
  form.mobile = String(value).replace(/[^\d]/g, '')
  setFieldError('mobile', undefined)
}

function onCountryChange({ dialCode }) {
  form.country_code = '+' + dialCode
}

async function submit() {
  if (!await validateForm(contactUsSchema, { name: form.name, email: form.email, mobile: form.mobile, message: form.message }, setErrors)) return

  submitting.value = true
  alertStore.unsetAlert()
  try {
    const captchaPayload = await captchaRef.value?.getPayload()
    if (!captchaRef.value?.disabled && !captchaPayload?.['g-recaptcha-response']) {
      return
    }
    const payload = {
      conName:      form.name,
      email:        form.email,
      Mobile:       form.mobile,
      country_code: form.country_code,
      conmessage:   form.message,
      ...captchaPayload,
    }
    if (honeypot.value) {
      payload.contact = {
        [honeypot.value.pot]:  '',
        [honeypot.value.time]: honeypot.value.token,
      }
    }
    const res = await http.post('contact-us', payload)
    form.name         = signedInName()
    form.email        = signedInEmail()
    form.mobile       = ''
    form.country_code = ''
    form.message      = ''
    setErrors({})
    captchaRef.value?.reset()
    sent.value = res?.data?.message ?? __('message.message_sent_successfully_400')
  } catch (e) {
    if (e?.response?.data?.data?.show_v2_recaptcha) {
      captchaRef.value?.triggerFallback()
      return
    }
    captchaRef.value?.reset()
    alertStore.setAlert({
      message:        e?.response?.data?.message ?? __('message.something_went_wrong'),
      type:           'danger',
      component_name: COMPONENT,
    })
  } finally {
    submitting.value = false
  }
}
</script>
