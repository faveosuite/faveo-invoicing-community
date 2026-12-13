<template>
    <div>
        <alert componentName="client-page" />
        <Skeleton v-if="loading" class="flex flex-col gap-10">
            <div v-for="n in 1" :key="n" class="grid gap-x-10 gap-y-4 lg:grid-cols-[minmax(0,2fr)_minmax(0,5fr)]">
                <div><span class="skel skel-lg mb-2" style="width: 50%"></span><span class="skel" style="width: 85%"></span></div>
                <div class="grid gap-4 md:grid-cols-2"><span v-for="f in 1" :key="f" class="skel skel-box !min-h-10" :class="{ 'md:col-span-2': 1 === 1 }"></span></div>
            </div>
        </Skeleton>

        <SettingsSection v-else id="tf-title" :title="__('message.two_step_verification')" :description="__('message.two_factor_authentication_description')">

            <!-- Status first: is the account protected by more than a password? -->
            <div class="mb-3 flex items-start gap-3 rounded-[14px] border border-solid border-rule-soft bg-surface p-4" role="status">
                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-[10px] text-[15px]"
                      :class="is2faEnabled ? 'bg-green-500/15 text-green-600' : 'bg-amber-500/15 text-amber-600'">
                    <mat-icon :icon="is2faEnabled ? 'fas fa-shield-alt' : 'fas fa-exclamation-triangle'" />
                </span>
                <div class="min-w-0">
                    <p class="m-0 text-[14px] font-bold text-ink-1">
                        {{ is2faEnabled ? __('message.two_fa_status_on') : __('message.two_fa_status_off') }}
                    </p>
                    <p class="m-0 mt-1 text-[13px] leading-5 text-ink-2">
                        {{ is2faEnabled ? __('message.two_fa_status_on_hint') : __('message.two_fa_status_off_hint') }}
                    </p>
                </div>
            </div>

            <!-- The method: what it is, whether it's on, and one quiet on/off button -->
            <div class="flex flex-col gap-3 rounded-[14px] border border-solid border-rule-soft bg-surface p-4 md:flex-row md:items-center">
                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-[10px] bg-sky-500/10 text-[15px] text-sky-600">
                    <mat-icon icon="fas fa-qrcode" />
                </span>
                <div class="min-w-0 flex-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <h3 class="m-0 text-[14px] font-bold normal-case text-ink-1">{{ __('message.authenticator_app') }}</h3>
                        <span class="inline-flex items-center gap-1.5 rounded-full border border-solid border-[#9dd8b7] bg-[#f0fdf4] px-2.5 py-0.5 text-[11.5px] leading-[18px] font-medium text-[#166534]">
                            <mat-icon icon="fas fa-check text-[9px]" />{{ __('message.recommended') }}
                        </span>
                        <span class="inline-flex items-center gap-1.5 rounded-full border border-solid px-2.5 py-0.5 text-[11.5px] leading-[18px] font-medium"
                              :class="is2faEnabled ? 'border-[#9dd8b7] bg-[#f0fdf4] text-[#166534]' : 'border-[#e5e7eb] bg-[#f7f9fb] text-[#4a5565]'">
                            <mat-icon icon="fas fa-circle" class="text-[7px]" :class="is2faEnabled ? 'text-[#16a34a]' : 'text-ink-4'" />
                            {{ is2faEnabled ? __('message.on') : __('message.off') }}
                        </span>
                    </div>
                    <p class="m-0 mt-1 text-[13px] leading-5 text-ink-2">
                        <template v-if="is2faEnabled && dateSinceEnabled">{{ __('message.2_step_verification') }} {{ dateSinceEnabled }}</template>
                        <template v-else>{{ __('message.two_factor_off_hint') }}</template>
                    </p>
                </div>
                <button type="button" class="client-btn-alt client-btn-sm shrink-0 whitespace-nowrap" @click="onTwoFactorToggleClick">
                    <mat-icon icon="fas fa-power-off" />
                    {{ is2faEnabled ? __('message.turn_off') : __('message.turn_on') }}
                </button>
            </div>
        </SettingsSection>

        <!-- Enable 2FA -->
        <modal v-if="showEnableModal" :showModal="showEnableModal" :onClose="closeEnableModal" :showCloseBtn="false">
            <template #title>
                <h2 class="m-0 text-lg font-semibold text-ink-1">{{ __('message.setup_authenticator') }}</h2>
            </template>
            <template #fields>
                <Skeleton v-if="twoFaLoading" :lines="4" />
                <template v-else>
                    <div v-if="modalError" class="mb-3 rounded-lg border border-solid border-red-200 bg-red-50 px-3 py-2 text-[13px] text-red-700" role="alert">{{ modalError }}</div>

                    <!-- Step: Password -->
                    <form v-if="twoFaStep === 'password'" @submit.prevent="validatePassword">
                        <p class="m-0 mb-3 text-[13px] text-ink-3">{{ __('message.to_continue_first_verify') }}</p>
                        <text-field id="twofa_user_password" type="password" name="user_password" :label="__('message.password')"
                                    autocomplete="current-password" placehold="" :value="userPassword" :onChange="v => (userPassword = v)" />
                    </form>

                    <!-- Step: Recovery Codes -->
                    <template v-if="twoFaStep === 'recovery'">
                        <p class="m-0 mb-3 text-[13px] text-ink-3">{{ __('message.recovery_codes_are_used') }}</p>
                        <div class="mb-2 overflow-hidden rounded-lg border border-solid border-rule-soft">
                            <div class="flex items-center justify-between border-0 border-b border-solid border-rule-soft bg-page px-3 py-2">
                                <span class="text-[13px] font-semibold text-ink-1">{{ __('message.recovery_codes') }}</span>
                                <button type="button" class="client-btn-alt client-btn-sm" @click="copyRecovery" :aria-label="__('message.copy_to_clipboard')">
                                    <mat-icon :icon="recoveryCopied ? 'fas fa-check' : 'fas fa-clipboard'" />
                                </button>
                                <span class="sr-only" aria-live="polite">{{ recoveryCopied ? __('message.copied') : '' }}</span>
                            </div>
                            <div ref="codesEl" class="grid grid-cols-2 gap-y-1 px-3 py-2 text-center">
                                <span v-for="code in recoveryCodes" :key="code" class="font-mono text-sm text-ink-1">{{ code }}</span>
                            </div>
                        </div>
                        <p class="m-0 mt-2 text-[13px] text-ink-3">{{ __('message.treat_recovery_codes') }}</p>
                    </template>

                    <!-- Step: QR Code -->
                    <template v-if="twoFaStep === 'qr'">
                        <template v-if="!showSecretKey">
                            <ul class="m-0 mb-3 list-none p-0 text-center text-[13px] text-ink-2">
                                <li>{{ __('message.get_authenticator_app') }}</li>
                                <li>{{ __('message.scan_qr_in_app') }}</li>
                            </ul>
                            <div class="mb-3 flex justify-center" role="img" :aria-label="__('message.qr_code_for_app')" v-html="qrImage"></div> <!-- nosemgrep: javascript.vue.security.audit.xss.templates.avoid-v-html.avoid-v-html -->
                            <div class="text-center">
                                <button type="button" class="cursor-pointer border-0 bg-transparent p-0 text-[13px] font-medium text-portal-header hover:underline"
                                        @click="showSecretKey = true">{{ __('message.cant_scan') }}</button>
                            </div>
                        </template>
                        <template v-else>
                            <ClientField name="twofa_secret_key" :label="__('message.secret_key_label')" :modelValue="qrSecret" readonly :spellcheck="false" translate="no" />
                            <div class="text-center">
                                <button type="button" class="cursor-pointer border-0 bg-transparent p-0 text-[13px] font-medium text-portal-header hover:underline"
                                        @click="showSecretKey = false">{{ __('message.scan_barcode') }}</button>
                            </div>
                        </template>
                    </template>

                    <!-- Step: TOTP -->
                    <template v-if="twoFaStep === 'totp'">
                        <p class="m-0 mb-3 text-[13px] text-ink-2">{{ __('message.enter_the_code_you_see_in_the_app') }}</p>
                        <text-field id="twofa_totp_code" name="totp_code" :label="__('message.authentication_code')" :value="totp"
                                    autocomplete="one-time-code" :spellcheck="false" :max="6" :placehold="__('message.enter_passcode')"
                                    :onChange="v => (totp = String(v ?? '').replace(/\D/g, '').slice(0, 6))"
                                    :keydownListener="e => e.key === 'Enter' && verify2fa()" />
                        <Honeypot name="honeypot" v-model="totp2faCode" @ready="totpHpReady = $event" />
                    </template>

                    <!-- Step: Done -->
                    <div v-if="twoFaStep === 'done'" class="py-4 text-center">
                        <mat-icon icon="fas fa-check-circle text-5xl text-state-ok" />
                        <p class="m-0 mt-3 text-[16px] font-bold text-ink-1">{{ __('message.you_are_all_set') }}</p>
                    </div>
                </template>
            </template>
            <template #controls>
                <template v-if="twoFaStep === 'password'">
                    <button type="button" class="client-btn-alt" @click="closeEnableModal">{{ __('message.cancel') }}</button>
                    <button type="button" class="client-btn" :disabled="verifyingPassword" @click="validatePassword">
                        <mat-icon v-if="verifyingPassword" icon="fas fa-circle-notch fa-spin" />{{ __('message.continue') }}
                    </button>
                </template>
                <template v-if="twoFaStep === 'recovery'">
                    <button type="button" class="client-btn-alt" @click="closeEnableModal">{{ __('message.cancel') }}</button>
                    <button type="button" class="client-btn" :disabled="enabling2fa" @click="goToQr">
                        <mat-icon :icon="enabling2fa ? 'fas fa-circle-notch fa-spin' : 'fas fa-arrow-right'" />{{ __('message.next') }}
                    </button>
                </template>
                <template v-if="twoFaStep === 'qr'">
                    <button type="button" class="client-btn-alt" @click="twoFaStep = 'recovery'; modalError = ''">{{ __('message.previous') }}</button>
                    <button type="button" class="client-btn" @click="twoFaStep = 'totp'; modalError = ''; totp = ''">
                        <mat-icon icon="fas fa-arrow-right" />{{ __('message.next') }}
                    </button>
                </template>
                <template v-if="twoFaStep === 'totp'">
                    <button type="button" class="client-btn-alt" @click="twoFaStep = 'qr'; modalError = ''; showSecretKey = false">{{ __('message.previous') }}</button>
                    <button type="button" class="client-btn" :disabled="verifying2fa || !totpHpReady" @click="verify2fa">
                        <mat-icon v-if="verifying2fa" icon="fas fa-circle-notch fa-spin" />{{ __('message.verify') }}
                    </button>
                </template>
                <button v-if="twoFaStep === 'done'" type="button" class="client-btn" @click="onEnableDone">{{ __('message.done') }}</button>
            </template>
        </modal>

        <!-- Disable 2FA -->
        <modal v-if="showDisableModal" :showModal="showDisableModal" :onClose="closeDisableModal" :showCloseBtn="false">
            <template #title>
                <h2 class="m-0 text-lg font-semibold text-ink-1">{{ __('message.turn_off_authenticator') }}</h2>
            </template>
            <template #fields>
                <div v-if="disableError" class="mb-3 rounded-lg border border-solid border-red-200 bg-red-50 px-3 py-2 text-[13px] text-red-700" role="alert">{{ disableError }}</div>
                <p class="m-0 mb-3 text-[13px] text-ink-2">{{ __('message.turn_off_authenticator_setup') }}</p>
                <form @submit.prevent="disable2fa">
                    <text-field id="twofa_disable_password" type="password" name="disable_password" :label="__('message.password')"
                                autocomplete="current-password" placehold="" :value="disablePassword" :onChange="v => (disablePassword = v)" />
                </form>
            </template>
            <template #controls>
                <button type="button" class="client-btn-alt" @click="closeDisableModal">{{ __('message.cancel') }}</button>
                <button type="button" class="client-btn border-state-bad bg-state-bad" :disabled="disabling2fa" @click="disable2fa">
                    <mat-icon :icon="disabling2fa ? 'fas fa-circle-notch fa-spin' : 'fas fa-power-off'" />{{ __('message.turn_off') }}
                </button>
            </template>
        </modal>
    </div>
</template>

<script setup>
import Skeleton from '@/pages/client/components/Skeleton.vue'
import SettingsSection from './components/SettingsSection.vue'
import { ref, onMounted, watch, nextTick } from 'vue'
import http from '@/plugins/axios'
import { __ } from '@/plugins/i18n'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
const el      = document.getElementById('app-client')
const userId  = el?.dataset?.userId ?? ''

const COMPONENT = 'client-page'

const loading        = ref(true)
const is2faEnabled   = ref(false)
const dateSinceEnabled = ref(null)

// Enable modal state
const showEnableModal   = ref(false)
const twoFaStep         = ref('password')
const twoFaLoading      = ref(false)
const modalError        = ref('')
const userPassword      = ref('')
const verifyingPassword = ref(false)
const recoveryCodes     = ref([])
const recoveryCopied    = ref(false) // transient "copied" icon state
const codesEl           = ref(null)
const enabling2fa       = ref(false)
const qrImage           = ref('')
const qrSecret          = ref('')
const showSecretKey     = ref(false)
const totp              = ref('')
// Digits only, max 6 — same as every other code box.
watch(totp, (v) => { const clean = String(v).replace(/\D/g, '').slice(0, 6); if (clean !== v) totp.value = clean })
const totp2faCode       = ref({})
const totpHpReady       = ref(false)
const verifying2fa      = ref(false)

// Disable modal state
const showDisableModal = ref(false)
const disabling2fa     = ref(false)
const disablePassword  = ref('')
const disableError     = ref('')

// The click is prevented so the native checkbox never flips on its own —
// enabling needs the setup wizard, disabling needs confirmation, so the
// switch only visually moves once is2faEnabled itself changes (on modal
// success), not just because it was clicked.
function onTwoFactorToggleClick() {
    is2faEnabled.value ? openDisableModal() : openEnableModal()
}

onMounted(async () => {
    try {
        const res  = await http.get(`/get-my-profile`)
        const user = res.data?.data?.user ?? {}
        is2faEnabled.value   = Boolean(user.is_2fa_enabled)
        dateSinceEnabled.value = user.google2fa_activation_date ?? null
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        loading.value = false
    }
})

// Each step swaps the modal's content: move focus to its first field (or the dialog)
// so keyboard and screen-reader users aren't left on a button that no longer exists
watch(twoFaStep, () => nextTick(() => {
    const body = document.querySelector('.modal-content')
    const target = body?.querySelector('input:not([type=hidden]):not([tabindex="-1"]):not([readonly]), button')
    ;(target ?? document.querySelector('.modal-content'))?.focus?.()
}))

function setModalError(e) {
    modalError.value = e?.response?.data?.message ?? e?.message ?? __('message.something_went_wrong')
}

// ── Enable modal ──────────────────────────────────────────────────────────────

async function openEnableModal() {
    twoFaStep.value        = 'password'
    userPassword.value     = ''
    recoveryCopied.value   = false
    recoveryCodes.value    = []
    totp.value             = ''
    qrImage.value          = ''
    qrSecret.value         = ''
    showSecretKey.value    = false
    modalError.value       = ''
    twoFaLoading.value     = true
    showEnableModal.value  = true

    try {
        await http.get(`/show/verify-password`)
        // Password already confirmed this session — skip to recovery
        twoFaStep.value    = 'recovery'
        const res = await http.post(`/2fa-recovery-code`)
        recoveryCodes.value = res.data?.data?.code ?? []
    } catch {
        // Not confirmed — show password step
    } finally {
        twoFaLoading.value = false
    }
}

function closeEnableModal() {
    showEnableModal.value = false
    twoFaStep.value       = 'password'
    userPassword.value    = ''
    recoveryCopied.value  = false
    recoveryCodes.value   = []
    totp.value            = ''
    qrImage.value         = ''
    qrSecret.value        = ''
    showSecretKey.value   = false
}

async function validatePassword() {
    if (verifyingPassword.value) return
    if (!userPassword.value) { modalError.value = __('message.please_enter_password'); return }
    modalError.value        = ''
    verifyingPassword.value = true
    try {
        await http.post(`/verify-password`, { user_password: userPassword.value })
        twoFaLoading.value = true
        twoFaStep.value    = 'recovery'
        const res = await http.post(`/2fa-recovery-code`)
        recoveryCodes.value = res.data?.data?.code ?? []
    } catch (e) {
        setModalError(e)
    } finally {
        verifyingPassword.value = false
        twoFaLoading.value      = false
    }
}

async function copyRecovery() {
    try {
        await navigator.clipboard.writeText(recoveryCodes.value.join('\n'))
        modalError.value     = ''
        recoveryCopied.value = true
        setTimeout(() => { recoveryCopied.value = false }, 5000)
    } catch {
        // No clipboard access (e.g. non-HTTPS) — select the codes for a manual copy.
        if (codesEl.value) globalThis.getSelection()?.selectAllChildren(codesEl.value)
        modalError.value = __('message.recovery_codes_copy_failed')
    }
}

async function goToQr() {
    if (enabling2fa.value) return
    enabling2fa.value = true
    try {
        const res      = await http.post(`/2fa/enable`)
        qrImage.value  = res.data?.data?.image  ?? ''
        qrSecret.value = res.data?.data?.secret ?? ''
        twoFaStep.value = 'qr'
        modalError.value = ''
    } catch (e) {
        setModalError(e)
    } finally {
        enabling2fa.value = false
    }
}

async function verify2fa() {
    if (verifying2fa.value) return // Enter pressed again while the first check runs
    if (!totp.value) { modalError.value = __('message.otp_required'); return }
    modalError.value   = ''
    verifying2fa.value = true
    try {
        const res = await http.post(`/2fa/setupValidate`, { code: totp.value, honeypot: totp2faCode.value })
        successHandler(res, COMPONENT)
        twoFaStep.value = 'done'
    } catch (e) {
        setModalError(e)
    } finally {
        verifying2fa.value = false
    }
}

function onEnableDone() {
    is2faEnabled.value = true
    closeEnableModal()
}

// ── Disable modal ─────────────────────────────────────────────────────────────

function openDisableModal() {
    disablePassword.value  = ''
    disableError.value     = ''
    showDisableModal.value = true
}
function closeDisableModal() { showDisableModal.value = false }

async function disable2fa() {
    if (disabling2fa.value) return
    if (!disablePassword.value) { disableError.value = __('message.please_enter_password'); return }
    disableError.value = ''
    disabling2fa.value = true
    try {
        const res = await http.post(`/2fa/disable/${userId}`, { user_password: disablePassword.value })
        successHandler(res, COMPONENT)
        is2faEnabled.value     = false
        dateSinceEnabled.value = null
        closeDisableModal()
    } catch (e) {
        // Shown inside the modal — a wrong password should not close it.
        disableError.value = e?.response?.data?.message ?? e?.message ?? __('message.something_went_wrong')
    } finally {
        disabling2fa.value = false
    }
}
</script>

<style scoped>
.bg-light-grey { background-color: var(--c-bg); }
.icon-3rem { font-size: 3rem; }
.two-factor-icon {
    width: 40px;
    height: 40px;
    flex-shrink: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: 50%;
    background-color: var(--c-primary-soft);
    color: var(--c-primary);
    font-size: 16px;
}
.form-switch .form-check-input {
    width: 2.5em;
    height: 1.4em;
    cursor: pointer;
}
.badge-soft-success { background-color: var(--c-success-soft); color: var(--c-success); }
.badge-soft-secondary { background-color: var(--c-line); color: var(--c-muted); }
</style>
