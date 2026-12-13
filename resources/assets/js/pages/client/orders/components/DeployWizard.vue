<template>
    <div>

        <!-- Step 0: Server Type — one choice, so a radio group (arrow keys move between the cards) -->
        <div class="mb-3 grid gap-3 md:grid-cols-2" role="radiogroup" :aria-label="__('message.deploy')" :aria-describedby="modeError ? 'dw-mode-error' : undefined">
            <label v-for="mode in MODES" :key="mode.id"
                   class="flex h-full cursor-pointer flex-col items-center rounded-lg border border-solid p-5 text-center transition-colors has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-portal-header/40"
                   :class="form.deploy_mode === mode.id ? 'border-portal-header bg-portal-tint' : 'border-rule-soft bg-surface hover:border-rule'">
                <input type="radio" class="sr-only" name="deploy_mode" :value="mode.id" v-model="form.deploy_mode" @change="modeError = ''">
                <span class="flex size-11 items-center justify-center rounded-full bg-portal-tint text-lg text-portal-header" aria-hidden="true"><i :class="mode.icon"></i></span>
                <span class="mt-3 mb-1 block text-[16px] font-semibold text-ink-1">{{ mode.title }}</span>
                <span class="block text-[13px] text-ink-3">{{ mode.desc }}</span>
                <span v-if="mode.badge" class="mt-2 inline-flex rounded-full bg-amber-50 px-2.5 py-0.5 text-[12px] font-semibold text-amber-700">{{ mode.badge }}</span>
            </label>
        </div>
        <p v-if="modeError" id="dw-mode-error" class="m-0 text-[13px] text-state-bad-ink" role="alert">{{ modeError }}</p>

        <div class="mt-5 flex flex-wrap items-center gap-4 border-0 border-t border-solid border-rule-soft pt-5">
            <a v-if="manualGuideUrl" :href="manualGuideUrl" target="_blank" rel="noopener noreferrer" class="text-[14px] font-medium text-portal-header no-underline hover:underline">
                {{ __('message.deploy_manual_guide_link') }}<i class="fas fa-external-link-alt ms-2" aria-hidden="true"></i>
            </a>
            <button type="button" class="client-btn ms-auto" @click="onContinue">
                {{ __('message.continue') }}
            </button>
        </div>

        <modal v-if="showModal" :showModal="showModal" :onClose="closeModal" :showCloseBtn="false"
               :showControls="!(step === 3 && deploying)" classname="modal-lg">
            <template #title>
                <div>
                    <h2 class="m-0 text-lg font-semibold text-ink-1">
                        {{ form.deploy_mode === 'fresh_install' ? __('message.deploy_on_fresh_server') : __('message.deploy_on_existing_server') }}
                    </h2>
                    <p v-if="step <= 2" class="m-0 mt-0.5 text-[13px] text-ink-4">
                        {{ __('message.deploy_step_of', { current: step, total: 2, name: step === 1 ? __('message.connection') : __('message.installation_details') }) }}
                    </p>
                </div>
            </template>

            <template #fields>
                <alert v-if="step <= 2" :componentName="COMPONENT" />

                <!-- Step 1: Connection -->
                <template v-if="step === 1">
                    <div class="grid grid-cols-[2fr_1fr] gap-x-4 md:grid-cols-[3fr_1fr]">
                        <ClientField type="text" name="host" :label="__('message.deploy_host_address')" :required="true"
                                     v-model="form.host" placeholder="192.168.1.100 or example.com…" autocomplete="off" :spellcheck="false"
                                     :error="errors.host" @update:modelValue="setFieldError('host', undefined)" />
                        <ClientField type="text" name="port" :label="__('message.port')" :required="true"
                                     :model-value="String(form.port)" placeholder="22" inputmode="numeric" autocomplete="off"
                                     :error="errors.port"
                                     @update:modelValue="form.port = Number($event); setFieldError('port', undefined)" />
                    </div>
                    <ClientField type="text" name="username" :label="__('message.username')" :required="true"
                                 v-model="form.username" placeholder="root or ubuntu…" autocomplete="off" :spellcheck="false"
                                 :error="errors.username" @update:modelValue="setFieldError('username', undefined)" />

                    <div class="mb-4">
                        <span :id="`${COMPONENT}-auth`" class="client-auth-label">{{ __('message.deploy_auth_method') }}</span>
                        <div class="inline-flex overflow-hidden rounded-md border border-solid border-rule" role="radiogroup" :aria-labelledby="`${COMPONENT}-auth`">
                            <label v-for="opt in authOptions" :key="opt.id"
                                   class="min-w-32 cursor-pointer px-5 py-2 text-center text-[14px] transition-colors has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-portal-header/40 has-[:focus-visible]:ring-inset"
                                   :class="form.auth_method === opt.id ? 'bg-portal-header font-semibold text-white' : 'bg-white text-ink-1 hover:bg-hover'">
                                <input :id="`${COMPONENT}-auth-${opt.id}`" type="radio" class="sr-only"
                                       name="auth_method" :value="opt.id" v-model="form.auth_method" />{{ opt.name }}
                            </label>
                        </div>
                    </div>

                    <ClientField v-if="form.auth_method === 'password'" type="password" name="password"
                                 :label="__('message.deploy_ssh_password')" :required="true"
                                 v-model="form.password" autocomplete="new-password"
                                 :error="errors.password" @update:modelValue="setFieldError('password', undefined)" />
                    <ClientField v-else type="textarea" name="private_key" :label="__('message.deploy_ssh_private_key')" :required="true"
                                 v-model="form.private_key" :rows="4" :spellcheck="false"
                                 placeholder="-----BEGIN OPENSSH PRIVATE KEY-----"
                                 :error="errors.private_key" @update:modelValue="setFieldError('private_key', undefined)" />

                    <ClientField type="password" name="sudo_password"
                                 :label="`${__('message.deploy_sudo_password')} (${__('message.optional')})`"
                                 v-model="form.sudo_password" autocomplete="new-password" describedby="dw-sudo-hint"
                                 :error="errors.sudo_password" @update:modelValue="setFieldError('sudo_password', undefined)" />
                    <p id="dw-sudo-hint" class="-mt-3 mb-4 text-[13px] text-ink-4">{{ __('message.deploy_sudo_hint') }}</p>

                    <p class="m-0 text-[13px] text-ink-3">
                        <i class="fas fa-lock me-2 text-portal-header" aria-hidden="true"></i>{{ __('message.deploy_credentials_notice') }}
                    </p>
                </template>

                <!-- Step 2: Install details -->
                <template v-else-if="step === 2">
                    <template v-if="form.deploy_mode === 'extract_only'">
                        <ClientField type="text" name="deploy_path" :label="__('message.deploy_path_label')" :required="true"
                                     v-model="form.deploy_path" placeholder="/var/www/faveo…" autocomplete="off" :spellcheck="false"
                                     :error="errors.deploy_path" @update:modelValue="setFieldError('deploy_path', undefined)" />
                        <ClientField type="text" name="install_domain"
                                     :label="`${__('message.deploy_domain')} (${__('message.optional')})`"
                                     v-model="form.install_domain" placeholder="helpdesk.example.com…" autocomplete="off" :spellcheck="false" />
                    </template>

                    <div v-else class="grid gap-x-4 md:grid-cols-2">
                        <ClientField type="text" name="install_domain" :label="__('message.deploy_domain')" :required="true"
                                     v-model="form.install_domain" placeholder="helpdesk.example.com…" autocomplete="off" :spellcheck="false"
                                     :error="errors.install_domain" @update:modelValue="setFieldError('install_domain', undefined)" />
                        <ClientField type="email" name="install_email" :label="__('message.deploy_admin_email')" :required="true"
                                     v-model="form.install_email" placeholder="admin@example.com…" autocomplete="off"
                                     :error="errors.install_email" @update:modelValue="setFieldError('install_email', undefined)" />
                        <dynamic-select name="web_server" panel="client" :label="__('message.deploy_web_server')" :required="true"
                                        :elements="webServerOptions"
                                        :value="webServerOptions.find(o => o.id === form.web_server)"
                                        :onChange="(val) => form.web_server = val?.id ?? 1"
                                        :clearable="false" :searchable="false" />
                        <dynamic-select name="ssl_type" panel="client" :label="__('message.deploy_ssl_certificate')" :required="true"
                                        :elements="sslOptions"
                                        :value="sslOptions.find(o => o.id === form.ssl_type)"
                                        :onChange="(val) => form.ssl_type = val?.id ?? 'A'"
                                        :clearable="false" :searchable="false" />
                        <template v-if="form.ssl_type === 'C'">
                            <ClientField type="text" name="ssl_cert_path" :label="__('message.deploy_certificate_path')" :required="true"
                                         v-model="form.ssl_cert_path" placeholder="/etc/ssl/certs/cert.crt…" autocomplete="off" :spellcheck="false"
                                         :error="errors.ssl_cert_path" @update:modelValue="setFieldError('ssl_cert_path', undefined)" />
                            <ClientField type="text" name="ssl_key_path" :label="__('message.deploy_key_path')" :required="true"
                                         v-model="form.ssl_key_path" placeholder="/etc/ssl/private/cert.key…" autocomplete="off" :spellcheck="false"
                                         :error="errors.ssl_key_path" @update:modelValue="setFieldError('ssl_key_path', undefined)" />
                            <ClientField type="text" name="ssl_ca_path" :label="__('message.deploy_ca_path')" :required="true"
                                         v-model="form.ssl_ca_path" placeholder="/etc/ssl/certs/ca-bundle.crt…" autocomplete="off" :spellcheck="false"
                                         :error="errors.ssl_ca_path" @update:modelValue="setFieldError('ssl_ca_path', undefined)" />
                        </template>
                    </div>

                    <!-- Fresh install fetches its own release, so version and web user only apply to existing servers -->
                    <div v-if="form.deploy_mode === 'extract_only'" class="grid gap-x-4 md:grid-cols-2">
                        <dynamic-select name="version_id" panel="client" :label="__('message.version')" :required="true"
                                        :elements="versionOptions"
                                        :value="versionOptions.find(v => v.id === form.version_id) ?? versionOptions[0]"
                                        :onChange="(val) => form.version_id = val?.id ?? null"
                                        :disabled="loadingVersions" :clearable="false" />
                        <ClientField type="text" name="web_user"
                                     :label="`${__('message.deploy_web_user')} (${__('message.optional')})`"
                                     v-model="form.web_user" :placeholder="__('message.deploy_web_user_placeholder')" autocomplete="off" :spellcheck="false" />
                    </div>
                </template>

                <!-- Step 3: Deploy (live progress) -->
                <template v-else-if="step === 3">
                    <div class="mb-5 flex items-start justify-between gap-4 border-0 border-b border-solid border-rule-soft pb-4">
                        <div class="min-w-0">
                            <p class="m-0 mb-1 text-[16px] font-semibold" :class="errorMessage ? 'text-state-bad-ink' : 'text-ink-1'">{{ headTitle }}</p>
                            <p class="m-0 text-[13px] break-all text-ink-4">{{ form.install_domain || form.host }}</p>
                        </div>
                        <span class="text-[16px] font-semibold text-ink-2 tabular-nums">{{ totalTime }}</span>
                    </div>
                    <!-- A timeline: one item per step; once the install script runs, its own stages become items -->
                    <ol class="relative m-0 flex list-none flex-col gap-3 p-0 before:absolute before:start-[15px] before:top-0 before:bottom-3 before:w-0.5 before:rounded before:bg-rule-soft" aria-live="polite">
                        <li v-for="row in rows" :key="row.key" class="relative flex items-start gap-3">
                            <span class="relative flex size-8 shrink-0 items-center justify-center rounded-full text-[13px]" :class="ROW_TONES[row.state]" aria-hidden="true"><i :class="ROW_ICONS[row.state]"></i></span>
                            <div class="min-w-0 flex-1 rounded-lg border border-solid border-rule-soft bg-surface">
                                <div class="flex items-center gap-3 px-3 py-2">
                                    <h3 class="m-0 flex-1 text-[14px] font-normal break-words" :class="ROW_TEXT[row.state]">{{ row.label }}<span class="sr-only"> — {{ ROW_STATE_TEXT[row.state] }}</span></h3>
                                    <span v-if="row.time" class="shrink-0 text-xs text-ink-4 tabular-nums" aria-hidden="true"><i class="far fa-clock me-1" aria-hidden="true"></i>{{ row.time }}</span>
                                </div>
                                <div v-if="row.state === 'error'" class="border-0 border-t border-solid border-rule-soft px-3 py-2 text-[14px] text-state-bad-ink" role="alert">
                                    <strong class="block">{{ failure.reason || errorMessage }}</strong>
                                    <span v-if="failure.rolledBack" class="mt-1 block">{{ __('message.deploy_rolled_back') }}</span>
                                    <span v-if="errorDetails.exit_code != null" class="mt-1 block text-ink-4">{{ __('message.deploy_exit_code', { code: errorDetails.exit_code }) }}</span>
                                </div>
                            </div>
                        </li>
                    </ol>
                    <p v-if="deploying" class="m-0 mt-2 text-[13px] text-ink-4">{{ __('message.deploy_running_notice') }}</p>

                    <!-- Live script output: always there for a fresh install, open by default -->
                    <div v-if="form.deploy_mode === 'fresh_install' || logLines.length" class="mt-5 border-0 border-t border-solid border-rule-soft pt-4">
                        <div class="flex items-center gap-3">
                            <button type="button" :class="LINK_BTN" :aria-expanded="showLog" @click="showLog = !showLog">
                                <i :class="showLog ? 'fas fa-chevron-down' : 'fas fa-chevron-right'" class="me-1" aria-hidden="true"></i>{{ showLog ? __('message.deploy_hide_log') : __('message.deploy_show_log') }}
                            </button>
                            <button type="button" :class="[LINK_BTN, 'ms-auto disabled:cursor-not-allowed disabled:opacity-50']" :disabled="!logLines.length" @click="copyLog">
                                <i :class="copied ? 'fas fa-check' : 'far fa-copy'" class="me-1" aria-hidden="true"></i>{{ copied ? __('message.deploy_log_copied') : __('message.deploy_copy_log') }}
                            </button>
                            <span class="sr-only" aria-live="polite">{{ copied ? __('message.deploy_log_copied') : '' }}</span>
                        </div>
                        <!-- Focusable so keyboard users can scroll it; role=log but not live (screen readers would read every line) -->
                        <div v-if="showLog" ref="terminal" class="dw-terminal mt-2 rounded-md p-3 text-[13px]" tabindex="0" role="log" aria-live="off"
                             :aria-label="__('message.deploy_show_log')" @scroll="onTerminalScroll">
                            <p v-if="!logLines.length" class="dw-ansi-dim m-0">{{ __('message.deploy_log_waiting') }}</p>
                            <p v-if="logLines.length > MAX_LINES" class="dw-ansi-dim m-0 mb-2">{{ __('message.deploy_log_truncated', { count: MAX_LINES }) }}</p>
                            <div v-for="(line, i) in logLines.slice(-MAX_LINES)" :key="i" class="dw-line"><span
                                v-for="(seg, j) in line.segments" :key="j" :class="seg.color && `dw-ansi-${seg.color}`">{{ seg.text }}</span></div>
                        </div>
                    </div>
                </template>

                <!-- Step 4: Done -->
                <template v-else-if="step === 4">
                    <div class="py-2 text-center">
                        <i class="fas fa-check-circle text-5xl text-state-ok" aria-hidden="true"></i>
                        <h3 class="m-0 mt-3 mb-1 text-[16px] font-semibold text-ink-1">{{ __('message.deploy_setup_complete') }}</h3>
                        <p class="m-0 text-[14px] text-ink-3">{{ __('message.deploy_success_desc') }}</p>
                    </div>
                    <div v-if="result.setup_url" :class="DONE_BLOCK">
                        <p class="m-0 mb-1 font-semibold text-ink-1">{{ __('message.deploy_web_installer') }}</p>
                        <p class="m-0 mb-2 text-[13px] text-ink-3">{{ __('message.deploy_web_installer_desc') }}</p>
                        <a :href="result.setup_url" target="_blank" rel="noopener noreferrer" class="client-btn no-underline">
                            {{ __('message.deploy_visit_web_installer') }} <i class="fas fa-external-link-alt" aria-hidden="true"></i>
                        </a>
                    </div>
                    <div v-if="result.site_url" :class="DONE_BLOCK">
                        <p class="m-0 mb-1 font-semibold text-ink-1">{{ __('message.deploy_detected_site_url') }}</p>
                        <a :href="result.site_url" target="_blank" rel="noopener noreferrer" class="client-btn-alt max-w-full break-all no-underline">{{ result.site_url }}</a>
                    </div>
                    <div v-if="result.credentials" :class="DONE_BLOCK">
                        <p class="m-0 mb-1 font-semibold text-ink-1">{{ __('message.deploy_admin_credentials') }}</p>
                        <p class="m-0 mb-2 text-[13px] text-ink-3">{{ __('message.deploy_save_securely') }}</p>
                        <pre class="m-0 rounded-md bg-page p-3 text-[13px] leading-normal whitespace-pre-wrap">{{ result.credentials }}</pre>
                    </div>
                </template>
            </template>

            <template #controls>
                <template v-if="step === 1">
                    <button type="button" class="client-btn-alt" :disabled="checking" @click="closeModal">{{ __('message.cancel') }}</button>
                    <button type="button" class="client-btn" :disabled="checking" @click="nextStep">
                        <mat-icon :icon="checking ? 'fas fa-circle-notch fa-spin' : 'fas fa-arrow-right'" />{{ __('message.next') }}
                    </button>
                </template>
                <template v-else-if="step === 2">
                    <button type="button" class="client-btn-alt" @click="step = 1">{{ __('message.back') }}</button>
                    <button type="button" class="client-btn" :disabled="deploying" @click="startDeploy">
                        <mat-icon v-if="deploying" icon="fas fa-circle-notch fa-spin" />{{ __('message.deploy') }}
                    </button>
                </template>
                <template v-else-if="step === 3">
                    <button type="button" class="client-btn-alt" @click="step = 2">{{ __('message.back') }}</button>
                    <button v-if="errorMessage" type="button" class="client-btn" @click="startDeploy">
                        <mat-icon icon="fas fa-redo" />{{ __('message.retry') }}
                    </button>
                </template>
                <template v-else-if="step === 4">
                    <button type="button" class="client-btn" @click="resetWizard">{{ __('message.done') }}</button>
                </template>
            </template>
        </modal>

    </div>
</template>

<script setup>
import { ref, reactive, computed, watch, nextTick, onBeforeUnmount } from 'vue'
import { useForm } from 'vee-validate'
import http from '@/plugins/axios'
import { errorHandler } from '@/helpers/responseHandler.js'
import { validateForm } from '@/helpers/formUtils.js'
import ClientField from '@/themes/client/components/form/ClientField.vue'
import { deploySchema } from '@/validations/client/deployWizard.js'
import { parseLog, failureReason, stages } from '@/helpers/ansiLog.js'
import { __ } from '@/plugins/i18n'

const props = defineProps({
    orderId:        { type: Number, required: true },
    manualGuideUrl: { type: String, default: null },
})

const { errors, setErrors, setFieldError } = useForm()

const COMPONENT = 'deploy-wizard'

// 0 = closed, 1 = connection, 2 = install details, 3 = deploying, 4 = done
const step            = ref(0)
const showModal       = ref(false)
const deploying       = ref(false)
const checking        = ref(false)   // connection check on Next
const loadingVersions = ref(false)
const versions        = ref([])
const status          = ref({})   // server step key → 'running' | 'ok' | 'error'
const errorMessage    = ref('')
const errorDetails    = ref({})
const liveLog         = ref('')     // install script output (raw, with colour codes), streamed in by followInstall()
const terminal        = ref(null)
const showLog         = ref(false)
const copied          = ref(false)
const startedAt       = ref(0)
const endedAt         = ref(0)      // 0 while running
const now             = ref(Date.now())
const result          = ref({})

const MAX_LINES      = 2000         // rendered; Copy log still has everything
// Same icons and colours as the installer's timeline: check / spinner / cross
const ROW_ICONS      = { ok: 'fas fa-check', running: 'fas fa-spinner fa-spin', error: 'fas fa-times', pending: 'far fa-circle' }
const ROW_TONES      = { ok: 'bg-state-ok text-white', running: 'bg-sky-500 text-white', error: 'bg-state-bad text-white', pending: 'bg-rule-soft text-ink-4' }
const ROW_TEXT       = { ok: 'text-ink-3', running: 'font-semibold text-ink-1', error: 'font-semibold text-state-bad-ink', pending: 'text-ink-4' }
const LINK_BTN       = 'cursor-pointer border-0 bg-transparent p-0 text-[13px] font-medium text-portal-header hover:underline'
const DONE_BLOCK     = 'mt-4 border-0 border-t border-solid border-rule-soft pt-4 text-[14px]'
const MODES = [
    { id: 'extract_only', icon: 'fas fa-upload', title: __('message.deploy_on_existing_server'), desc: __('message.deploy_existing_server_desc') },
    { id: 'fresh_install', icon: 'fas fa-server', title: __('message.deploy_on_fresh_server'), desc: __('message.deploy_fresh_server_desc'), badge: __('message.deploy_time_estimate') },
]
const ROW_STATE_TEXT = { ok: __('message.done'), running: __('message.in_progress'), error: __('message.failed'), pending: __('message.pending') }

// ponytail: re-parses the whole log each poll (a few ms at 2000 lines); parse only the new tail if logs grow far bigger
const logLines  = computed(() => parseLog(liveLog.value))
const stageList = computed(() => stages(logLines.value))
const stageSeenAt = ref([])  // when each script stage first showed up — client clock, so ±1 poll

watch(stageList, list => {
    while (stageSeenAt.value.length < list.length) stageSeenAt.value.push(Date.now())
})
const failure   = computed(() => status.value.install === 'error' ? failureReason(logLines.value) : { reason: '', rolledBack: false })

const clock = (from, to) => {
    const s = Math.max(0, Math.round(((to || now.value) - from) / 1000))
    return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`
}
const totalTime = computed(() => clock(startedAt.value, endedAt.value))
const headTitle = computed(() => {
    if (errorMessage.value) return form.deploy_mode === 'fresh_install' ? __('message.deploy_install_failed') : __('message.deploy_failed_generic')
    return form.deploy_mode === 'fresh_install' ? __('message.deploy_installing_title') : __('message.deploy_deploying_title')
})

const rows = computed(() => {
    const base = plannedSteps.value.map(s => {
        const state = status.value[s.key] ?? 'pending'
        return { key: s.key, state, label: state === 'ok' && s.doneLabel ? s.doneLabel : s.label }
    })
    if (form.deploy_mode !== 'fresh_install' || !stageList.value.length) return base

    // Once the script talks, its own stages carry the progress; the last one is where it is now.
    const last    = stageList.value.length - 1
    const install = status.value.install
    return [
        ...base.map(r => r.key === 'install' ? { ...r, state: 'ok', label: __('message.deploy_installer_started') } : r),
        ...stageList.value.map((label, i) => ({
            key:   `stage-${i}`,
            label,
            state: i < last ? 'ok' : install,
            time:  clock(stageSeenAt.value[i], i < last ? stageSeenAt.value[i + 1] : endedAt.value),
        })),
    ]
})

const sslOptions = [
    { name: __('message.deploy_ssl_lets_encrypt'),     id: 'A' },
    { name: __('message.deploy_ssl_self_signed'),      id: 'B' },
    { name: __('message.deploy_ssl_paid_certificate'), id: 'C' },
]

const authOptions = [
    { name: __('message.password'),                  id: 'password' },
    { name: __('message.deploy_private_key_option'), id: 'private_key' },
]

const webServerOptions = [
    { name: 'Apache', id: 1 },
    { name: 'Nginx',  id: 2 },
]

const versionOptions = computed(() => [
    { id: null, name: __('message.latest') },
    ...versions.value.map(v => ({ id: v.id, name: `${v.version} — ${v.title}` })),
])

const form = reactive({
    deploy_mode:     '',
    host:            '',
    port:            22,
    username:        '',
    auth_method:     'password',
    password:        '',
    private_key:     '',
    sudo_password:   '',
    deploy_path:     '',
    install_domain:  '',
    install_email:   '',
    web_server:      1,
    ssl_type:        'A',
    ssl_cert_path:   '',
    ssl_key_path:    '',
    ssl_ca_path:     '',
    web_user:        '',
    version_id:      null,
})

// The server-side steps each mode runs, in order.
const plannedSteps = computed(() => form.deploy_mode === 'fresh_install'
    ? [
        { key: 'verify',  label: __('message.deploy_log_verifying_ssh'), doneLabel: __('message.deploy_connected') },
        { key: 'install', label: __('message.deploy_starting_installer') },
    ]
    : [
        { key: 'verify',  label: __('message.deploy_log_verifying_ssh'), doneLabel: __('message.deploy_connected') },
        { key: 'upload',  label: __('message.deploy_log_uploading_files') },
        { key: 'extract', label: __('message.deploy_log_extracting_files') },
    ])

// Step 1 only checks the connection fields; Deploy checks the whole form.
const connectSchema = deploySchema.pick(['host', 'port', 'username', 'password', 'private_key'])

// Continue stays clickable; with nothing picked it says what's missing instead
const modeError = ref('')
function onContinue() {
    if (!form.deploy_mode) { modeError.value = __('message.deploy_choose_mode'); return }
    openWizard()
}

async function openWizard() {
    step.value      = 1
    showModal.value = true
    if (versions.value.length === 0) {
        loadingVersions.value = true
        try {
            const res = await http.get(`/get-deploy-versions/${props.orderId}`)
            versions.value = res.data?.data ?? []
        } catch (e) {
            errorHandler(e, COMPONENT, { setErrors })
        } finally {
            loadingVersions.value = false
        }
    }
}

// Next = check the fields, then log in to the server once (no deploy path yet),
// so a wrong host/password shows up here instead of after the whole form.
async function nextStep() {
    if (!await validateForm(connectSchema, form, setErrors)) return
    checking.value = true
    try {
        await http.post(`/deploy-product-step`, {
            step:        'verify',
            order_id:    props.orderId,
            host:        form.host,
            port:        form.port,
            username:    form.username,
            auth_method: form.auth_method,
            password:    form.auth_method === 'password'    ? form.password    : undefined,
            private_key: form.auth_method === 'private_key' ? form.private_key : undefined,
            deploy_mode: form.deploy_mode,
        })
        step.value = 2
    } catch (e) {
        errorHandler(e, COMPONENT, { setErrors })
    } finally {
        checking.value = false
    }
}

function stepPayload(stepName) {
    return {
        step:            stepName,
        order_id:        props.orderId,
        host:            form.host,
        port:            form.port,
        username:        form.username,
        auth_method:     form.auth_method,
        password:        form.auth_method === 'password'    ? form.password    : undefined,
        private_key:     form.auth_method === 'private_key' ? form.private_key : undefined,
        deploy_mode:     form.deploy_mode,
        deploy_path:     form.deploy_path    || undefined,
        sudo_password:   form.sudo_password  || undefined,
        version_id:      form.version_id     || undefined,
        web_user:        form.web_user        || undefined,
        install_domain:  form.install_domain  || undefined,
        install_email:   form.install_email   || undefined,
        web_server:      form.web_server      || undefined,
        ssl_type:        form.ssl_type        || undefined,
        ssl_cert_path:   form.ssl_cert_path   || undefined,
        ssl_key_path:    form.ssl_key_path    || undefined,
        ssl_ca_path:     form.ssl_ca_path     || undefined,
    }
}

async function runStep(stepName) {
    status.value[stepName] = 'running'
    const res = await http.post(`/deploy-product-step`, stepPayload(stepName))
    status.value[stepName] = 'ok'
    return res.data?.data ?? {}
}

const POLL_MS     = 3000
const MAX_WAIT_MS = 60 * 60 * 1000
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms))
const fail  = (message, details = {}) => Object.assign(new Error(message), { details })

// The install runs detached on the server; poll its log into the terminal until it ends.
async function followInstall() {
    status.value.install = 'running'
    const startedAt = Date.now()
    let offset   = 0
    let failures = 0

    while (Date.now() - startedAt < MAX_WAIT_MS) {
        await sleep(POLL_MS)
        if (unmounted) throw fail(__('message.deploy_failed_generic'))

        let data
        try {
            data = (await http.post(`/deploy-product-step`, { ...stepPayload('status'), offset })).data?.data ?? {}
            failures = 0
        } catch (e) {
            // A network blip or busy server shouldn't kill a 10-minute install view; real errors (auth, 403) should.
            const transient = !e.response || e.response.status >= 500 || e.response.status === 429
            if (!transient || ++failures >= 5) throw e
            continue
        }

        offset = data.offset
        if (data.output) liveLog.value += data.output

        if (data.done) {
            if (data.exit_code !== 0) throw fail(__('message.deploy_install_script_errors'), { exit_code: data.exit_code })
            status.value.install = 'ok'
            return data
        }
    }

    throw fail(__('message.deploy_install_timed_out'))
}

// Follow new output — unless the user scrolled up to read, then leave them there.
let stickToBottom = true
function onTerminalScroll() {
    const el = terminal.value
    stickToBottom = el.scrollHeight - el.scrollTop - el.clientHeight < 24
}
function scrollToBottom() {
    nextTick(() => { if (terminal.value) terminal.value.scrollTop = terminal.value.scrollHeight })
}
watch(liveLog, () => { if (stickToBottom) scrollToBottom() })
watch(showLog, open => { if (open) { stickToBottom = true; scrollToBottom() } })

async function copyLog() {
    try {
        await navigator.clipboard.writeText(logLines.value.map(l => l.text).join('\n'))
        copied.value = true
        setTimeout(() => { copied.value = false }, 2000)
    } catch {
        // Clipboard needs HTTPS and permission; the log stays visible to select by hand.
        showLog.value = true
    }
}

let ticker = null
let unmounted = false
onBeforeUnmount(() => { unmounted = true; clearInterval(ticker) })

async function startDeploy() {
    if (! await validateForm(deploySchema, form, setErrors)) return

    deploying.value    = true
    errorMessage.value = ''
    errorDetails.value = {}
    liveLog.value      = ''
    showLog.value      = true
    stageSeenAt.value  = []
    status.value       = {}
    step.value         = 3

    startedAt.value = now.value = Date.now()
    endedAt.value   = 0
    clearInterval(ticker)
    ticker = setInterval(() => { now.value = Date.now() }, 1000)

    try {
        await runStep('verify')

        if (form.deploy_mode === 'fresh_install') {
            await runStep('install')
            result.value = { ...await followInstall() }
        } else {
            await runStep('upload')
            result.value = { ...await runStep('extract') }
        }

        step.value = 4
    } catch (err) {
        const running = Object.keys(status.value).find(k => status.value[k] === 'running')
        if (running) status.value[running] = 'error'
        errorMessage.value = err?.response?.data?.message ?? err?.message ?? __('message.deploy_failed_generic')
        errorDetails.value = err?.details ?? err?.response?.data?.data ?? {}
        // e.g. wget's error when the install script itself could not be downloaded
        if (errorDetails.value.output) liveLog.value += errorDetails.value.output
        if (liveLog.value) showLog.value = true
    } finally {
        deploying.value = false
        endedAt.value   = Date.now()
        clearInterval(ticker)
    }
}

function closeModal() {
    if (deploying.value || checking.value) return
    if (step.value === 4) return resetWizard()
    showModal.value = false
    step.value      = 0
}

function resetWizard() {
    showModal.value    = false
    step.value         = 0
    status.value       = {}
    errorMessage.value = ''
    errorDetails.value = {}
    liveLog.value      = ''
    showLog.value      = false
    stageSeenAt.value  = []
    result.value       = {}
    form.deploy_mode   = ''
}
</script>

<style scoped>
/* The live log is a dark terminal with ANSI colours */
.dw-terminal {
    overscroll-behavior: contain;
    background: #1e1e1e;
    color: #d4d4d4;
    max-height: 360px;
    overflow: auto;
    font-family: SFMono-Regular, Menlo, Consolas, monospace;
    line-height: 1.45;
}
/* Off-screen lines skip layout and paint: up to 2000 lines stay cheap without a virtual list */
.dw-line { white-space: pre-wrap; word-break: break-all; min-height: 1.45em; content-visibility: auto; contain-intrinsic-size: auto 1.45em; }
.dw-ansi-red    { color: #f48771; }
.dw-ansi-green  { color: #89d185; }
.dw-ansi-yellow { color: #e5c07b; }
.dw-ansi-blue   { color: #6cb6ff; }
.dw-ansi-cyan   { color: #56d4dd; }
.dw-ansi-dim    { color: #8b8b8b; }
</style>
