<template>
  <div class="contact-page">
    <div v-if="loadingInfo" class="row justify-content-center py-3"><loader /></div>

    <template v-else>
      <!-- 1. Header -->
      <header class="contact-hero">
        <h1 class="contact-title">{{ __('message.contact_us') }}</h1>
        <p class="contact-lede">{{ __('message.feel_free') }}</p>
      </header>

      <div class="row g-4">
        <div class="col-lg-7">
          <!-- 3. Message form / 4. sent -->
          <section class="contact-card" aria-labelledby="contact-form-h">
            <div v-if="sent" class="contact-sent" role="status">
              <span class="contact-sent-icon" aria-hidden="true"><i class="fas fa-check"></i></span>
              <h2 id="contact-form-h" class="contact-card-title">{{ __('message.contact_sent_title') }}</h2>
              <p class="contact-sent-text">{{ sent }}</p>
              <button type="button" class="btn btn-light" @click="sent = ''">{{ __('message.contact_send_another') }}</button>
            </div>

            <template v-else>
              <h2 id="contact-form-h" class="contact-card-title">{{ __('message.contact_form_title') }}</h2>
              <Alert :componentName="COMPONENT" />
              <form novalidate @submit.prevent="submit">
                  <div class="row">
                    <ClientField class="col-lg-6" name="conName" :label="__('message.name')" required autocomplete="name" :spellcheck="false" maxlength="100"
                                 v-model="form.name" :error="errors.name" @update:modelValue="setFieldError('name', undefined)" />
                    <ClientField class="col-lg-6" name="email" type="email" :label="__('message.email_address')" required autocomplete="email" maxlength="100"
                                 v-model="form.email" :error="errors.email" @update:modelValue="setFieldError('email', undefined)" />
                  </div>

                  <div class="row">
                    <div class="form-group col">
                      <label class="form-label text-dark" for="Mobile">
                        {{ __('message.mobile') }} <span class="text-color-danger">*</span>
                      </label>
                      <PhoneField
                        name="Mobile"
                        :value="form.mobile"
                        :error="errors.mobile"
                        :onChange="onMobileInput"
                        @countryChange="onCountryChange"
                      />
                    </div>
                  </div>

                  <ClientField name="conmessage" type="textarea" :label="__('message.contact_message')" required rows="8" maxlength="5000"
                               v-model="form.message" :error="errors.message" @update:modelValue="setFieldError('message', undefined)" />

                  <div class="row">
                    <div class="form-group col">
                      <RecaptchaField ref="captchaRef" action="contact" />
                    </div>
                  </div>

                  <button type="submit" class="btn btn-primary btn-modern btn-px-4 contact-submit" :disabled="submitting">
                    <span v-if="submitting" class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>
                    <i v-else class="fas fa-paper-plane me-2" aria-hidden="true"></i>{{ __('message.contact_send_msg') }}
                  </button>
              </form>
            </template>
          </section>
        </div>
        <div class="col-lg-5">
          <!-- Other ways to reach us: one compact card, a row each -->
          <aside v-if="info" class="contact-card" aria-labelledby="contact-ways-h">
            <h2 id="contact-ways-h" class="contact-card-title">{{ __('message.contact_other_ways') }}</h2>
            <ul class="contact-ways list-unstyled mb-0">
              <li v-if="info.company_email">
                <span class="contact-way-icon" aria-hidden="true"><i class="fas fa-envelope"></i></span>
                <div class="contact-way-body">
                  <h3 class="contact-way-title">{{ __('message.email') }}</h3>
                  <a :href="`mailto:${info.company_email}`" class="contact-way-value text-break">{{ info.company_email }}</a>
                </div>
              </li>
              <li v-if="info.phone">
                <span class="contact-way-icon" aria-hidden="true"><i class="fas fa-phone"></i></span>
                <div class="contact-way-body">
                  <h3 class="contact-way-title">{{ __('message.phone') }}</h3>
                  <a :href="`tel:+${info.phone_code}${String(info.phone).replace(/\s/g, '')}`" class="contact-way-value">+{{ info.phone_code }} {{ info.phone }}</a>
                </div>
              </li>
              <li v-if="address">
                <span class="contact-way-icon" aria-hidden="true"><i class="fas fa-location-dot"></i></span>
                <div class="contact-way-body">
                  <h3 class="contact-way-title">{{ __('message.our_office') }}</h3>
                  <address class="contact-way-text">{{ address }}</address>
                  <a :href="`https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(address)}`" target="_blank" rel="noopener" class="co-link contact-way-link">
                    {{ __('message.contact_open_maps') }}<span class="visually-hidden"> ({{ __('message.opens_new_tab') }})</span>
                  </a>
                </div>
              </li>
            </ul>
          </aside>
        </div>
      </div>
    </template>
  </div>
</template>

<script setup>
import { reactive, ref, computed, onMounted } from 'vue'
import { useForm } from 'vee-validate'
import { validateForm } from '@/helpers/formUtils.js'
import { __ } from '@/plugins/i18n'
import { useAlertStore } from '@/core/stores/alert'
import { useAuthStore } from '@/core/stores/auth'
import { contactUsSchema } from '@/validations/client/contactUsValidations'
import http from '@/plugins/axios'
import Alert from '@/components/Reusable/Alert.vue'
import PhoneField from '@/components/Reusable/FormField/PhoneField.vue'
import ClientField from '@/themes/porto/components/forms/ClientField.vue'
import { RecaptchaField } from '@recaptcha'

const COMPONENT = 'contact-us-page'

const alertStore = useAlertStore()
const { errors, setErrors, setFieldError } = useForm()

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

<style scoped>
.contact-page { max-width: 1080px; margin: 0 auto; padding: 1.5rem 0 2.5rem; }
.contact-hero { text-align: center; margin-bottom: 2rem; }
.contact-title { margin: 0 0 .5rem; font-size: 2rem; font-weight: 700; color: var(--c-ink); }
.contact-lede { max-width: 52ch; margin: 0 auto; color: var(--c-text); text-wrap: pretty; }

.contact-ways > li { display: flex; gap: 1rem; padding: 1rem 0; }
.contact-ways > li + li { border-top: 1px solid var(--c-line); }
.contact-ways > li:first-child { padding-top: 0; }
.contact-ways > li:last-child { padding-bottom: 0; }
.contact-way-body { min-width: 0; }
.contact-way-icon { display: inline-flex; flex: none; align-items: center; justify-content: center; width: 40px; height: 40px; border-radius: 50%; background: var(--c-primary-soft); color: var(--c-primary); }
.contact-way-title { margin: 0 0 .125rem; text-transform: none; letter-spacing: normal; font-size: .8125rem; font-weight: 500; line-height: 1.4; color: var(--c-muted); }
.contact-way-value { font-weight: 600; color: var(--c-ink); text-decoration: none; }
.contact-way-value:hover { color: var(--c-primary); text-decoration: underline; }
.contact-way-text { margin: 0; font-style: normal; font-weight: 600; color: var(--c-ink); line-height: 1.5; }
.contact-way-link { display: inline-block; margin-top: .375rem; font-size: .875rem; }

.contact-card { padding: 1.75rem; background: #fff; border: 1px solid var(--c-line); border-radius: 14px; box-shadow: 0 1px 3px rgba(16, 24, 40, .06); }
.contact-card-title { margin: 0 0 1.25rem; font-size: 1.25rem; font-weight: 700; color: var(--c-ink); }
.contact-submit { margin-top: .5rem; }

.contact-sent { padding: 1.5rem 0; text-align: center; }
.contact-sent-icon { display: inline-flex; align-items: center; justify-content: center; width: 64px; height: 64px; margin-bottom: 1rem; border-radius: 50%; background: var(--c-success); color: #fff; font-size: 1.5rem; box-shadow: 0 0 0 8px var(--c-success-soft); }
.contact-sent .contact-card-title { margin-bottom: .5rem; }
.contact-sent-text { max-width: 44ch; margin: 0 auto 1.25rem; color: var(--c-text); }
@media (max-width: 575px) {
  .contact-card { padding: 1.25rem; }
}
</style>
