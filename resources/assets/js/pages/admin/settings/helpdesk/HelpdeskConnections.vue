<template>
    <div>
        <AppAlert :componentName="COMPONENT" />
        <div class="card card-light">
            <div class="card-header">
                <h4 ref="titleEl" class="card-title focus-target" tabindex="-1" data-test="connections-title">{{ __('helpdesk.helpdesk_connections') }}</h4>
                <div class="card-tools">
                    <button type="button" class="btn btn-tool" data-test="new-connection" :aria-label="__('helpdesk.new_connection')" v-tooltip="__('helpdesk.new_connection')" @click="openCreate">
                        <i class="fas fa-plus fw-bold" aria-hidden="true"></i>
                    </button>
                </div>
            </div>

            <div class="card-body">
                <p class="text-muted">{{ __('helpdesk.helpdesk_connections_intro') }}</p>
                <p v-if="baseUrl" class="mb-3">
                    <strong>{{ __('helpdesk.base_url') }}:</strong> <code data-test="base-url">{{ baseUrl }}</code>
                </p>

                <!-- Shown only once: focus moves to the token and the message is read with it. -->
                <output v-if="issued" class="d-block alert alert-success" data-test="issued-token">
                    <p id="issued-token-message" class="mb-2">{{ __('helpdesk.token_created') }}</p>
                    <div class="input-group">
                        <input ref="issuedInput" class="form-control font-monospace" readonly :value="issued.token" :aria-label="__('helpdesk.token')" aria-describedby="issued-token-message" data-test="issued-token-value">
                        <button class="btn btn-outline-secondary" type="button" @click="copyToken">
                            {{ copied ? __('helpdesk.copied') : __('helpdesk.copy') }}
                        </button>
                    </div>
                </output>

                <spinner-loader v-if="loading" />
                <p v-else-if="!tokens.length" class="text-muted" data-test="empty">{{ __('helpdesk.no_connections') }}</p>
                <div v-else class="table-responsive">
                    <table class="table table-striped align-middle" data-test="tokens">
                        <thead>
                            <tr>
                                <th>{{ __('helpdesk.connection_name') }}</th>
                                <th>{{ __('helpdesk.scopes') }}</th>
                                <th>{{ __('helpdesk.owner') }}</th>
                                <th>{{ __('helpdesk.created') }}</th>
                                <th>{{ __('helpdesk.expires') }}</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="token in tokens" :key="token.id">
                                <td>{{ token.name }}</td>
                                <td>
                                    <ul class="list-unstyled small mb-0" data-test="token-scopes">
                                        <li v-for="scope in token.scopes" :key="scope" :title="scope">{{ scopeLabel(scope) }}</li>
                                    </ul>
                                </td>
                                <td>{{ token.owner?.name || '—' }}</td>
                                <td>{{ formatDate(token.created_at) }}</td>
                                <td>{{ formatDate(token.expires_at) }}</td>
                                <td class="text-end">
                                    <button type="button" class="btn btn-light table_btn" :title="__('helpdesk.revoke_named', { name: revokeTargets[token.id] })" :aria-label="__('helpdesk.revoke_named', { name: revokeTargets[token.id] })" data-test="revoke" @click="revokeId = token.id">
                                        <i class="fas fa-ban" aria-hidden="true"></i>
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <AppModal :showModal="showCreate" :onClose="closeCreate" :showCloseBtn="false">
            <template #title>
                <h4>{{ __('helpdesk.new_connection') }}</h4>
            </template>
            <template #fields>
                <TextField
                    name="name"
                    :label="__('helpdesk.connection_name')"
                    :value="form.name"
                    :onChange="(val) => { errors.name = undefined; form.name = val }"
                    :placeholder="'Faveo Helpdesk'"
                    :error="errors.name"
                />
                <fieldset ref="scopesFieldset" class="mt-3" :aria-describedby="errors.scopes ? 'scopes-error' : undefined">
                    <legend class="form-label fs-6">{{ __('helpdesk.scopes') }}</legend>
                    <div v-for="item in scopes" :key="item.scope" class="form-check">
                        <input
                            :id="`scope-${item.scope}`"
                            v-model="form.scopes"
                            class="form-check-input"
                            type="checkbox"
                            :value="item.scope"
                        >
                        <label class="form-check-label" :for="`scope-${item.scope}`">
                            <code>{{ item.scope }}</code> — {{ item.description }}
                        </label>
                    </div>
                    <div v-if="errors.scopes" id="scopes-error" class="text-danger small mt-1" role="alert">{{ errors.scopes }}</div>
                </fieldset>
            </template>
            <template #controls>
                <action-button action="save" type="button" :loading="saving" @click="createToken" />
            </template>
        </AppModal>

        <DeleteModal
            v-if="revokeId !== null"
            :showModal="revokeId !== null"
            :onClose="() => revokeId = null"
            :deleteUrl="`/settings/helpdesk-tokens/${revokeId}`"
            :title="__('helpdesk.revoke')"
            :btnLabel="__('helpdesk.revoke')"
            btnIcon="fa-ban"
            :message="__('helpdesk.revoke_confirm')"
            :componentName="COMPONENT"
            @deleted="onRevoked"
        />
    </div>
</template>

<script setup>
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue'
import http from '@/plugins/axios'
import { errorHandler } from '@/helpers/responseHandler.js'
import { useDateTime } from '@/core/composables/useDateTime'

const COMPONENT = 'helpdesk-connections'
const API = '/settings/helpdesk-tokens'

const loading  = ref(true)
const saving   = ref(false)
const tokens   = ref([])
const scopes   = ref([])
const baseUrl  = ref('')
const issued   = ref(null)
const issuedInput = ref(null)
const scopesFieldset = ref(null)
const copied   = ref(false)
const revokeId = ref(null)
const titleEl  = ref(null)

const showCreate = ref(false)
const form   = reactive({ name: '', scopes: [] })
const errors = reactive({ name: undefined, scopes: undefined })

// Ticking a scope answers "Pick at least one scope": the message must not linger until the next Save.
watch(() => form.scopes.length, (count) => { if (count) errors.scopes = undefined })

async function load() {
    loading.value = true
    try {
        const res = await http.get(API)
        const data = res.data?.data ?? {}
        tokens.value = data.tokens ?? []
        scopes.value = data.scopes ?? []
        baseUrl.value = data.base_url ?? ''
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        loading.value = false
    }
}

// The table shows what each scope allows, in the words of the New connection dialog; the raw
// key stays in the tooltip.
function scopeLabel(scope) {
    return scopes.value.find(item => item.scope === scope)?.description ?? scope
}

function openCreate() {
    Object.assign(form, { name: '', scopes: ['helpdesk.read'] })
    Object.assign(errors, { name: undefined, scopes: undefined })
    showCreate.value = true
}

function closeCreate() {
    showCreate.value = false
}

async function createToken() {
    errors.name = form.name.trim() ? undefined : __('helpdesk.name_required')
    errors.scopes = form.scopes.length ? undefined : __('helpdesk.select_scopes')
    if (errors.name || errors.scopes) {
        await focusFirstError()
        return
    }

    saving.value = true
    try {
        const res = await http.post(API, { name: form.name.trim(), scopes: form.scopes })
        // The issued-token box carries the "created, copy it now" message: no second alert.
        issued.value = res.data?.data ?? null
        copied.value = false
        closeCreate()
        await focusIssued()
        await load()
    } catch (e) {
        errorHandler(e, COMPONENT, { setErrors: (errs) => Object.assign(errors, errs) })
        await focusFirstError()
    } finally {
        saving.value = false
    }
}

// Keyboard and screen-reader users land on the field that needs fixing.
async function focusFirstError() {
    await nextTick()
    if (errors.name) document.getElementById('text-field-name')?.focus()
    else if (errors.scopes) scopesFieldset.value?.querySelector('input')?.focus()
}

// The dialog hands focus back to "+ New connection" as it closes; the token, shown only once, is
// what the user needs next, so focus moves there (after the dialog has closed).
async function focusIssued() {
    await nextTick()
    issuedInput.value?.focus()
    issuedInput.value?.select()
}

async function copyToken() {
    try {
        await navigator.clipboard.writeText(issued.value?.token ?? '')
        copied.value = true
    } catch { /* clipboard blocked: the field stays selectable */ }
}

// The revoked row, and the Revoke button the dialog would hand focus back to, are gone: focus
// moves to the list's heading instead of falling to the page (once the list has reloaded).
async function onRevoked() {
    revokeId.value = null
    issued.value = null
    await load()
    await nextTick()
    titleEl.value?.focus()
}

// Each Revoke button names its own token. Two connections can share a name, so those also say
// when they were created, and a number if even that is the same.
const revokeTargets = computed(() => {
    const byName = {}
    tokens.value.forEach(token => {
        if (!byName[token.name]) byName[token.name] = []
        byName[token.name].push(token)
    })
    const labels = {}
    Object.values(byName).forEach(group => {
        const seen = {}
        group.forEach(token => {
            let target = token.name
            if (group.length > 1) target = `${token.name} (${__('helpdesk.created')} ${formatDate(token.created_at)})`
            seen[target] = (seen[target] ?? 0) + 1
            labels[token.id] = target
        })
        group.forEach((token, i) => {
            if (seen[labels[token.id]] > 1) labels[token.id] = `${labels[token.id]} #${i + 1}`
        })
    })
    return labels
})

// The admin's configured date format and timezone, as on every other admin page.
const { formatDate: formatConfiguredDate } = useDateTime()

function formatDate(value) {
    return value ? formatConfiguredDate(value) : '—'
}

onMounted(load)

</script>

<style scoped>
/* Focus is moved to the heading by script only (tabindex -1): no outline box around it. */
.focus-target:focus { outline: none; }
</style>
