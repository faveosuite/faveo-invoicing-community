<template>
    <div>
        <!-- Sent: same wording whether or not the account exists (the server never says). -->
        <div v-if="sentTo" class="text-center" role="status">
            <i class="fas fa-envelope-open-text mb-4 text-5xl text-portal-header" aria-hidden="true"></i>
            <h1 ref="sentHeading" tabindex="-1" class="m-0 mb-2 text-xl font-bold text-ink-1">{{ __('message.check_your_email') }}</h1>
            <p class="m-0 mb-1 text-[16px] text-ink-2">{{ __('message.reset_link_sent_to', { email: sentTo }) }}</p>
            <p class="m-0 mb-6 text-[13px] text-ink-3">{{ __('message.otp_check_spam') }}</p>
            <button type="button" class="client-auth-btn" @click="sendAgain">
                {{ __('message.resend_link') }}
            </button>
        </div>

        <template v-else>
            <!-- Own heading (not the route titleKey) so it goes away with the form once the link is sent. -->
            <h1 class="m-0 text-2xl font-bold leading-tight text-ink-1">{{ __('message.forgot_password_title') }}</h1>
            <p class="m-0 mb-6 mt-1 text-[16px] text-ink-3">{{ __('message.forgot_password_subtitle') }}</p>

            <form @submit.prevent="submit" novalidate>
                <ClientField name="email" type="email" :label="__('message.email_address')" required
                             autocomplete="email" :spellcheck="false"
                             v-model="form.email" :error="errors.email"
                             @update:modelValue="setFieldError('email', undefined)" />

                <Honeypot name="honeypot" v-model="form.honeypot" @ready="hpReady = $event" />

                <RecaptchaField ref="captchaRef" action="forgot" class="mb-4" />

                <button type="submit"
                        class="client-auth-btn"
                        :disabled="saving || !hpReady">
                    <i v-if="saving" class="fas fa-circle-notch fa-spin" aria-hidden="true"></i>
                    {{ saving ? __('message.sending') : __('message.send_reset_link') }}
                </button>
            </form>
        </template>

        <p class="m-0 mt-6 text-center text-[13px] text-ink-2">
            {{ __('message.remember_password') }}
            <RouterLink to="/login" class="font-medium text-portal-header no-underline hover:underline">{{ __('message.log_in') }}</RouterLink>
        </p>
    </div>
</template>

<script setup>
import { nextTick, reactive, ref } from 'vue'
import { useForm } from 'vee-validate'
import { validateForm } from '@/helpers/formUtils.js'
import http from '@/plugins/axios'
import { __ } from '@/plugins/i18n'
import { errorHandler } from '@/helpers/responseHandler.js'
import { forgotSchema } from '@/validations/client/authSchemas.js'
import Honeypot from '@/components/Reusable/Honeypot.vue'
import { RecaptchaField } from '@recaptcha'

const COMPONENT = 'client-page'

const { errors, setErrors, setFieldError } = useForm()
const captchaRef = ref(null)
const form   = reactive({ email: '', honeypot: {} })
const saving = ref(false)
const hpReady = ref(false)
// Email the link was requested for; set = show the "Check your email" state.
const sentTo = ref('')
const sentHeading = ref(null)
// Back to the form with focus in the email field (the button that had focus is gone)
function sendAgain() {
    sentTo.value = ''
    nextTick(() => document.querySelector('input[name="email"]')?.focus())
}

async function submit() {
    if (!await validateForm(forgotSchema, form, setErrors)) return

    saving.value = true
    try {
        const captchaPayload = await captchaRef.value?.getPayload()
        if (!captchaRef.value?.disabled && !captchaPayload?.['g-recaptcha-response']) {
            return
        }
        await http.post(`/password/email`, {
            email: form.email,
            honeypot: form.honeypot,
            ...captchaPayload,
        })
        // Keep form.email so "Resend link" goes back to a prefilled form.
        sentTo.value = form.email
        nextTick(() => sentHeading.value?.focus()) // the form is gone; keep focus on the page
    } catch (e) {
        if (e?.response?.data?.data?.show_v2_recaptcha) {
            captchaRef.value?.triggerFallback()
            return
        }
        captchaRef.value?.reset()
        const serverErrors = e?.response?.data?.errors
        if (serverErrors?.email) {
            setErrors({ email: Array.isArray(serverErrors.email) ? serverErrors.email[0] : serverErrors.email })
        } else {
            errorHandler(e, COMPONENT, { setErrors, excludeFields: ['honeypot'] })
        }
    } finally {
        saving.value = false
    }
}
</script>
