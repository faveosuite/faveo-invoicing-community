<template>
    <modal v-if="show" :showModal="show" :onClose="close" :showCloseBtn="false">
        <template #title>
            <h2 class="m-0 text-lg font-semibold text-ink-1">{{ __('message.change_mobile_number') }}</h2>
        </template>

        <template #fields>
            <alert componentName="mobile-change" />

            <form @submit.prevent="onSubmit" novalidate>
            <!-- Step 1: enter the new mobile -->
            <template v-if="step === 'enter'">
                <phone-with-country-code name="newMobile" labelName="enter_new_mobile_no" :required="true"
                                         :value="newMobile" :countryIso="(currentIso || '').toLowerCase()" :countryCode="currentCode || null"
                                         :onChange="onMobileInput" @countCode="dc => (dialCode = String(dc))"
                                         @countIso="iso => (countryIso = String(iso).toUpperCase())"
                                         @validPhoneNumber="(_, ok) => (phoneValid = ok)" />
            </template>

            <template v-else-if="step === 'verify_mobile' || step === 'verify_mobile_email'">
                <p class="m-0 mb-3 text-[13px] text-ink-3">
                    {{ step === 'verify_mobile' ? __('message.otp_description') : __('message.confirm_with_email') }}
                </p>
                <text-field id="change_otp" name="otp" :label="__('message.enter_code')" :required="true" :value="otp"
                            autocomplete="one-time-code" :spellcheck="false" :max="6" :placehold="__('message.otp_placeholder')"
                            :onChange="v => (otp = v ?? '')" />
                <div class="-mt-1 flex items-center gap-2">
                    <button type="button" class="inline-flex cursor-pointer items-center gap-1.5 border-0 bg-transparent p-0 text-[13px] font-semibold text-portal-header hover:underline disabled:cursor-not-allowed disabled:opacity-50"
                            :disabled="cooldown > 0 || locked" @click="resend">
                        <mat-icon icon="fas fa-sync-alt" />{{ __('message.resend_otp') }}
                    </button>
                    <span v-if="cooldown > 0" class="text-[13px] font-semibold text-ink-4 tabular-nums">{{ String(cooldown).padStart(2, '0') }}s</span>
                </div>
            </template>

            <div v-else-if="step === 'done'" class="py-4 text-center">
                <mat-icon icon="fas fa-check-circle text-5xl text-state-ok" />
                <p class="m-0 mt-3 text-[16px] font-bold text-ink-1">{{ doneMessage }}</p>
            </div>
            </form>
        </template>

        <template #controls>
            <button v-if="step !== 'done'" type="button" class="client-btn-alt" @click="close">{{ __('message.cancel') }}</button>
            <button v-if="step === 'enter'" type="button" class="client-btn" :disabled="busy || locked" @click="submitMobile">
                <mat-icon v-if="busy" icon="fas fa-circle-notch fa-spin" />{{ __('message.send_otp') }}
            </button>
            <button v-else-if="step === 'done'" type="button" class="client-btn" @click="close">{{ __('message.done') }}</button>
            <button v-else type="button" class="client-btn" :disabled="busy || locked" @click="submitOtp">
                <mat-icon v-if="busy" icon="fas fa-circle-notch fa-spin" />{{ __('message.verify') }}
            </button>
        </template>
    </modal>
</template>

<script setup>
import { nextTick, ref, watch, onBeforeUnmount } from 'vue'
import { store } from '@/themes/client/store.js'
import http from '@/plugins/axios'
import { __ } from '@/plugins/i18n'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import { useForm } from 'vee-validate'
import { useCooldown } from '@/core/composables/useCooldown'
import { otpSchema } from '@/validations/client/authSchemas.js'

const props = defineProps({
    show:         { type: Boolean, default: false },
    currentEmail: { type: String,  default: '' },
    currentCode:  { type: String,  default: '' },
    currentIso:   { type: String,  default: '' },
})
const emit = defineEmits(['update:show', 'updated'])
const COMPONENT = 'mobile-change'
const COOLDOWN  = 120

const step        = ref('enter')   // 'enter' | 'verify_mobile' | 'verify_mobile_email' | 'done'
const newMobile   = ref('')
const dialCode    = ref('')
const countryIso  = ref('')
const otp         = ref('')
// The phone field checks the number itself (libphonenumber) and reports it here
const phoneValid  = ref(true)
const mobileError = ref(undefined)
const otpError    = ref('')
// The OTP field shows its error through this popup's own form (separate from the profile form under it)
const { setFieldError } = useForm()
watch(otpError, v => setFieldError('otp', v || undefined))
// The phone field shows its error from the theme store
watch(mobileError, msg => store.dispatch('setValidationError', msg ? { newMobile: msg } : {}))
onBeforeUnmount(() => store.dispatch('unsetValidationError'))
const busy        = ref(false)
const locked      = ref(false)
const doneMessage = ref('')
const { cooldown, start: startCooldown, stop: stopCooldown } = useCooldown(COOLDOWN)

watch(() => props.show, (open) => {
    if (open) reset()
    else stopCooldown()
})

watch(otp, (v) => {
    const clean = String(v).replace(/\D/g, '').slice(0, 6)
    if (clean !== v) otp.value = clean
    otpError.value = ''
})

function reset() {
    step.value = 'enter'
    newMobile.value = ''
    dialCode.value = props.currentCode || ''
    countryIso.value = (props.currentIso || '').toUpperCase()
    otp.value = ''
    mobileError.value = undefined
    phoneValid.value = true
    otpError.value = ''
    doneMessage.value = ''
    locked.value = false
    stopCooldown()
}

// 429 = max attempts reached: show the server's message, lock the popup, then close it.
function onError(e) {
    errorHandler(e, COMPONENT)
    if (e?.response?.status === 429 && !locked.value) {
        locked.value = true
        stopCooldown()
        setTimeout(close, 5000)
    }
}

function close() {
    stopCooldown()
    emit('update:show', false)
}

function onMobileInput(value) {
    newMobile.value = String(value).replace(/\D/g, '')
    mobileError.value = undefined
}


const cleanMobile = () => newMobile.value.replace(/\D/g, '')
const fullMobile  = () => (dialCode.value + newMobile.value).replace(/\D/g, '')

async function submitMobile() {
    mobileError.value = undefined
    if (!cleanMobile()) {
        mobileError.value = __('message.mobile_required')
        return
    }
    // Same libphonenumber check the registration form runs (the field shows the message).
    if (!phoneValid.value) return
    busy.value = true
    try {
        const res = await http.post(`/profile/mobile/send-otp`, {
            mobile_to_verify: cleanMobile(),
            dial_code: dialCode.value,
            country_iso: countryIso.value,
        })
        const data = res.data?.data ?? {}
        if (data.mobile_updated) {
            finish(res, data)
        } else {
            // Mobile verification enabled — OTP sent via SMS.
            step.value = 'verify_mobile'
            otp.value = ''
            startCooldown()
        }
    } catch (e) {
        onError(e)
    } finally {
        busy.value = false
    }
}

// Each step swaps the form: move focus to its field so keyboard users aren't stranded
watch(step, () => nextTick(() => {
    document.querySelector('.modal-content input:not([type=hidden]):not([tabindex="-1"])')?.focus()
}))

// Enter key submits the current step (same guards as the footer buttons).
function onSubmit() {
    if (busy.value || locked.value) return
    if (step.value === 'enter') submitMobile() // it shows an error when the field is empty
    else if (step.value !== 'done') submitOtp()
}

async function submitOtp() {
    if (busy.value) return // a repeat click would re-send the used code and show "OTP not valid"
    // Same OTP rule as the Verify page: show the error under the field instead of disabling the button.
    try { otpSchema.validateSync({ otp: otp.value }) } catch (e) { otpError.value = e.message; return }
    busy.value = true
    try {
        if (step.value === 'verify_mobile') {
            const res = await http.post(`/profile/mobile/verify-otp`, {
                mobile_to_verify: fullMobile(),
                otp: otp.value,
                new_mobile: cleanMobile(),
                dial_code: dialCode.value,
                country_iso: countryIso.value,
            })
            const data = res.data?.data ?? {}
            if (data.mobile_updated) {
                finish(res, data)
            } else {
                // Mobile verified, but an email confirmation is also required.
                await http.post(`/profile/email/send-otp`, {
                    email_to_verify: props.currentEmail,
                    is_mobile: 1,
                })
                step.value = 'verify_mobile_email'
                otp.value = ''
                startCooldown()
            }
        } else {
            // Confirm via the registered email; the server applies the mobile from session.
            const res = await http.post(`/profile/email/verify-otp`, {
                email_to_verify: props.currentEmail,
                otp: otp.value,
                verify_type: 'mobile_email',
            })
            finish(res, res.data?.data ?? {})
        }
    } catch (e) {
        // A rejected code belongs under the OTP field, not in the page alert.
        const msg = e?.response?.data?.message
        if (msg && e.response.status < 500 && e.response.status !== 429 && e.config?.url?.includes('verify-otp')) otpError.value = msg
        else onError(e)
    } finally {
        busy.value = false
    }
}

async function resend() {
    if (cooldown.value > 0) return
    try {
        const payload = step.value === 'verify_mobile'
            ? { type: 'mobile', mobile_to_verify: cleanMobile(), dial_code: dialCode.value, country_iso: countryIso.value, retry_type: 'text' }
            : { type: 'email', email_to_verify: props.currentEmail, is_mobile: 1 }
        const res = await http.post(`/profile/resend-otp`, payload)
        successHandler(res, COMPONENT)
        startCooldown()
    } catch (e) {
        onError(e)
    }
}

function finish(res, data) {
    emit('updated', {
        mobile: data.mobile ?? cleanMobile(),
        mobile_code: data.mobile_code ?? dialCode.value,
        mobile_country_iso: countryIso.value,
    })
    // Stay open on a "done" step so the success message is actually seen —
    // the modal (and its own <Alert>) would otherwise unmount immediately.
    doneMessage.value = res?.data?.message ?? ''
    step.value = 'done'
}
</script>
