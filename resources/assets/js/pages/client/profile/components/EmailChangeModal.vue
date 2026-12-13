<template>
    <modal v-if="show" :showModal="show" :onClose="close" :showCloseBtn="false">
        <template #title>
            <h2 class="m-0 text-lg font-semibold text-ink-1">{{ __('message.change_email') }}</h2>
        </template>

        <template #fields>
            <alert componentName="email-change" />

            <form @submit.prevent="onSubmit" novalidate>
            <!-- Step 1: enter the new email -->
            <template v-if="step === 'enter'">
                <text-field id="change_new_email" type="email" name="newEmail" :label="__('message.enter_new_email')" :required="true"
                            :value="newEmail" autocomplete="email" :spellcheck="false" placehold="name@example.com…"
                            :onChange="v => { newEmail = v ?? ''; emailError = '' }" />
            </template>

            <template v-else-if="step === 'verify_old' || step === 'verify_new'">
                <p class="m-0 mb-3 text-[13px] text-ink-3">
                    {{ step === 'verify_old' ? __('message.otp_sent_old_email') : __('message.otp_sent_new_email') }}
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
            <button v-if="step === 'enter'" type="button" class="client-btn" :disabled="busy || locked" @click="submitEmail">
                <mat-icon v-if="busy" icon="fas fa-circle-notch fa-spin" />{{ __('message.save') }}
            </button>
            <button v-else-if="step === 'done'" type="button" class="client-btn" @click="close">{{ __('message.done') }}</button>
            <button v-else type="button" class="client-btn" :disabled="busy || locked" @click="submitOtp">
                <mat-icon v-if="busy" icon="fas fa-circle-notch fa-spin" />{{ __('message.verify') }}
            </button>
        </template>
    </modal>
</template>

<script setup>
import { nextTick, ref, watch } from 'vue'
import http from '@/plugins/axios'
import { __ } from '@/plugins/i18n'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import { useForm } from 'vee-validate'
import { useCooldown } from '@/core/composables/useCooldown'
import { EMAIL_RE, otpSchema } from '@/validations/client/authSchemas.js'

const props = defineProps({
    show:         { type: Boolean, default: false },
    currentEmail: { type: String,  default: '' },
})
const emit = defineEmits(['update:show', 'updated'])
const COMPONENT = 'email-change'
const COOLDOWN  = 120

const step        = ref('enter')   // 'enter' | 'verify_old' | 'verify_new' | 'done'
const newEmail    = ref('')
const otp         = ref('')
const emailError  = ref('')
const otpError    = ref('')
// The fields show errors through this popup's own form (separate from the profile form under it)
const { setFieldError } = useForm()
watch(emailError, v => setFieldError('newEmail', v || undefined))
watch(otpError, v => setFieldError('otp', v || undefined))
const busy        = ref(false)
const locked      = ref(false)
const doneMessage = ref('')
const { cooldown, start: startCooldown, stop: stopCooldown } = useCooldown(COOLDOWN)

watch(() => props.show, (open) => {
    if (open) reset()
    else stopCooldown()
})

// Keep OTP numeric / 6 digits.
watch(otp, (v) => {
    const clean = String(v).replace(/\D/g, '').slice(0, 6)
    if (clean !== v) otp.value = clean
    otpError.value = ''
})

function reset() {
    step.value = 'enter'
    newEmail.value = ''
    otp.value = ''
    emailError.value = ''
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


async function submitEmail() {
    emailError.value = ''
    newEmail.value = newEmail.value.trim()
    // Same rule as the registration form.
    if (!EMAIL_RE.test(newEmail.value)) {
        emailError.value = __('message.contact_error_email')
        return
    }
    if (newEmail.value.toLowerCase() === props.currentEmail.toLowerCase()) {
        emailError.value = __('message.email_already_used')
        return
    }
    busy.value = true
    try {
        const res = await http.post(`/profile/email/send-otp`, {
            email_to_verify: newEmail.value,
            new_email: newEmail.value,
        })
        const data = res.data?.data ?? {}
        if (data.email_updated) {
            finish(res, data.email ?? newEmail.value)
        } else {
            // Verification enabled — OTP sent to the current (old) email first.
            step.value = 'verify_old'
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
    if (step.value === 'enter') submitEmail() // it shows an error when the field is empty
    else if (step.value !== 'done') submitOtp()
}

async function submitOtp() {
    if (busy.value) return
    // Same OTP rule as the Verify page: show the error under the field instead of disabling the button.
    try { otpSchema.validateSync({ otp: otp.value }) } catch (e) { otpError.value = e.message; return }
    busy.value = true
    try {
        if (step.value === 'verify_old') {
            await http.post(`/profile/email/verify-otp`, {
                email_to_verify: props.currentEmail,
                otp: otp.value,
                verify_type: 'old_email',
            })
            // Old email confirmed → now send + verify the new email.
            await http.post(`/profile/email/send-otp`, { email_to_verify: newEmail.value })
            step.value = 'verify_new'
            otp.value = ''
            startCooldown()
        } else {
            const res = await http.post(`/profile/email/verify-otp`, {
                email_to_verify: newEmail.value,
                otp: otp.value,
                verify_type: 'new_email',
            })
            finish(res, res.data?.data?.email ?? newEmail.value)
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
        const res = await http.post(`/profile/resend-otp`, {
            type: 'email',
            email_to_verify: step.value === 'verify_old' ? props.currentEmail : newEmail.value,
        })
        successHandler(res, COMPONENT)
        startCooldown()
    } catch (e) {
        onError(e)
    }
}

function finish(res, email) {
    emit('updated', email)
    // Stay open on a "done" step so the success message is actually seen —
    // the modal (and its own <Alert>) would otherwise unmount immediately.
    doneMessage.value = res?.data?.message ?? ''
    step.value = 'done'
}
</script>
