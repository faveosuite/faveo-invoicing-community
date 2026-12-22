<template>
    <div>
        <AppAlert :componentName="COMPONENT" />
        <div class="card card-light">
            <div class="card-header">
                <h4 ref="titleEl" class="card-title focus-target" tabindex="-1" data-test="webhooks-title">{{ __('helpdesk.webhooks') }}</h4>
                <div class="card-tools">
                    <button type="button" class="btn btn-tool" data-test="new-webhook" :aria-label="__('helpdesk.new_webhook')" v-tooltip="__('helpdesk.new_webhook')" @click="openCreate">
                        <i class="fas fa-plus fw-bold" aria-hidden="true"></i>
                    </button>
                </div>
            </div>

            <div class="card-body">
                <p class="text-muted">{{ __('helpdesk.webhooks_intro') }}</p>

                <IssuedSecret v-if="issued" ref="issuedEl" name="issued-secret" :value="issued.secret" :label="__('helpdesk.webhook_secret')" closable @close="issued = null">
                    {{ __('helpdesk.webhook_secret_once') }}
                    <br><strong data-test="issued-secret-endpoint">{{ __('helpdesk.webhook_secret_for', { url: issued.url }) }}</strong>
                </IssuedSecret>

                <spinner-loader v-if="loading" />
                <p v-else-if="!endpoints.length" class="text-muted" data-test="empty">{{ __('helpdesk.webhook_no_endpoints') }}</p>
                <div v-else class="table-responsive">
                    <table class="table table-striped align-middle" data-test="endpoints">
                        <thead>
                            <tr>
                                <th>{{ __('helpdesk.webhook_url') }}</th>
                                <th>{{ __('helpdesk.webhook_events') }}</th>
                                <th>{{ __('helpdesk.webhook_status') }}</th>
                                <th>{{ __('helpdesk.webhook_failures') }}</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="endpoint in endpoints" :key="endpoint.id" :data-test="`endpoint-${endpoint.id}`">
                                <td class="text-break">
                                    <code>{{ endpoint.url }}</code>
                                    <div v-if="endpoint.description" class="small text-muted">{{ endpoint.description }}</div>
                                </td>
                                <td>
                                    <span v-if="endpoint.events.includes('*')" class="badge bg-info">{{ __('helpdesk.webhook_all_events') }}</span>
                                    <ul v-else class="list-unstyled small mb-0" data-test="endpoint-events">
                                        <li v-for="event in endpoint.events" :key="event" :title="event">{{ eventLabel(event) }}</li>
                                    </ul>
                                </td>
                                <td data-test="endpoint-status">
                                    <span class="badge" :class="statusBadge(endpoint).class">{{ statusBadge(endpoint).label }}</span>
                                    <!-- Switched off by Faveo Invoicing after repeated failures, not by a person. -->
                                    <div v-if="!endpoint.active && endpoint.disabled_at" class="small text-danger mt-1" data-test="auto-disabled">
                                        {{ __('helpdesk.webhook_auto_disabled', { time: formatDateTime(endpoint.disabled_at), count: endpoint.failure_count }) }}
                                    </div>
                                    <!-- An endpoint that keeps failing is not healthy, even while it is switched on. -->
                                    <div v-if="endpoint.failing_since" class="small text-danger mt-1" data-test="failing-since">
                                        {{ __('helpdesk.webhook_failing_since', { time: formatDateTime(endpoint.failing_since) }) }}
                                    </div>
                                    <div class="small text-muted" data-test="last-success">
                                        {{ endpoint.last_success_at ? __('helpdesk.webhook_last_success', { time: formatDateTime(endpoint.last_success_at) }) : __('helpdesk.webhook_never_delivered') }}
                                    </div>
                                </td>
                                <td>{{ endpoint.failure_count }}</td>
                                <td class="text-end text-nowrap">
                                    <button class="btn btn-light table_btn me-1" :title="__('helpdesk.webhook_test')" :aria-label="rowLabel('helpdesk.webhook_test', endpoint)" :aria-disabled="busy.has(`test-${endpoint.id}`) ? 'true' : 'false'" :aria-busy="busy.has(`test-${endpoint.id}`) ? 'true' : 'false'" data-test="test" @click="sendTest(endpoint)">
                                        <i class="fas fa-paper-plane" aria-hidden="true"></i>
                                    </button>
                                    <button class="btn btn-light table_btn me-1" :title="__('helpdesk.webhook_deliveries')" :aria-label="rowLabel('helpdesk.webhook_deliveries', endpoint)" data-test="deliveries" aria-controls="webhook-delivery-log" :aria-expanded="selected?.id === endpoint.id ? 'true' : 'false'" @click="showDeliveries(endpoint)">
                                        <i class="fas fa-list" aria-hidden="true"></i>
                                    </button>
                                    <button class="btn btn-light table_btn me-1" :title="endpoint.active ? __('helpdesk.webhook_turn_off') : __('helpdesk.webhook_turn_on')" :aria-label="rowLabel(endpoint.active ? 'helpdesk.webhook_turn_off' : 'helpdesk.webhook_turn_on', endpoint)" :aria-disabled="busy.has(`toggle-${endpoint.id}`) ? 'true' : 'false'" :aria-busy="busy.has(`toggle-${endpoint.id}`) ? 'true' : 'false'" data-test="toggle" @click="toggle(endpoint)">
                                        <i class="fas" :class="endpoint.active ? 'fa-pause' : 'fa-play'" aria-hidden="true"></i>
                                    </button>
                                    <button type="button" class="btn btn-light table_btn me-1" :title="__('helpdesk.webhook_rotate')" :aria-label="rowLabel('helpdesk.webhook_rotate', endpoint)" data-test="rotate" @click="rotateTarget = endpoint">
                                        <i class="fas fa-key" aria-hidden="true"></i>
                                    </button>
                                    <button class="btn btn-light table_btn" :title="__('message.delete')" :aria-label="rowLabel('message.delete', endpoint)" data-test="delete" @click="deleteId = endpoint.id">
                                        <i class="fas fa-trash" aria-hidden="true"></i>
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div v-if="selected" id="webhook-delivery-log" class="card card-light" data-test="delivery-log">
            <div class="card-header">
                <h4 ref="deliveriesTitleEl" class="card-title focus-target" tabindex="-1" data-test="deliveries-title">{{ __('helpdesk.webhook_deliveries') }}: <code>{{ selected.url }}</code></h4>
                <div class="card-tools">
                    <select v-model="statusFilter" class="form-select form-select-sm" :aria-label="__('helpdesk.webhook_status')" data-test="status-filter" @change="loadDeliveries">
                        <option value="">{{ __('helpdesk.webhook_status_all') }}</option>
                        <option value="pending">{{ __('helpdesk.webhook_status_pending') }}</option>
                        <option value="success">{{ __('helpdesk.webhook_status_success') }}</option>
                        <option value="failed">{{ __('helpdesk.webhook_status_failed') }}</option>
                    </select>
                </div>
            </div>
            <div class="card-body">
                <spinner-loader v-if="loadingDeliveries" />
                <LoadFailed v-else-if="deliveriesFailed" :message="__('helpdesk.webhook_deliveries_load_failed')" @retry="loadDeliveries" />
                <p v-else-if="!deliveries.length" class="text-muted">{{ __('helpdesk.webhook_no_deliveries') }}</p>
                <div v-else class="table-responsive">
                    <table class="table table-sm align-middle">
                        <thead>
                            <tr>
                                <th>{{ __('helpdesk.webhook_events') }}</th>
                                <th>{{ __('helpdesk.webhook_status') }}</th>
                                <th>{{ __('helpdesk.webhook_attempts') }}</th>
                                <th>{{ __('helpdesk.webhook_response') }}</th>
                                <th>{{ __('helpdesk.webhook_next_attempt') }}</th>
                                <th>{{ __('helpdesk.created') }}</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="delivery in deliveries" :key="delivery.id" :data-test="`delivery-${delivery.id}`">
                                <td><code>{{ delivery.event }}</code></td>
                                <td>
                                    <span class="badge" :class="{ 'bg-success': delivery.status === 'success', 'bg-danger': delivery.status === 'failed', 'bg-warning text-dark': delivery.status === 'pending' }">{{ __(`helpdesk.webhook_status_${delivery.status}`) }}</span>
                                </td>
                                <td>{{ delivery.attempt }}</td>
                                <td>{{ delivery.response_code || delivery.error_message || '—' }}</td>
                                <td>{{ formatDateTime(delivery.next_attempt_at) }}</td>
                                <td>{{ formatDateTime(delivery.created_at) }}</td>
                                <td class="text-end">
                                    <!-- A pending delivery is still on its way: sending it again would deliver the event twice. -->
                                    <button v-if="delivery.event !== 'ping' && delivery.status !== 'pending'" type="button" class="btn btn-light table_btn" :title="__('helpdesk.webhook_redeliver')" :aria-label="__('helpdesk.webhook_redeliver_named', { event: delivery.event, time: formatDateTime(delivery.created_at) })" :aria-disabled="busy.has(`redeliver-${delivery.id}`) ? 'true' : 'false'" :aria-busy="busy.has(`redeliver-${delivery.id}`) ? 'true' : 'false'" data-test="redeliver" @click="redeliver(delivery)">
                                        <i class="fas fa-redo" aria-hidden="true"></i>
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
                <h4>{{ __('helpdesk.new_webhook') }}</h4>
            </template>
            <template #fields>
                <TextField
                    name="url"
                    :label="__('helpdesk.webhook_url')"
                    :value="form.url"
                    :onChange="(val) => { errors.url = undefined; form.url = val }"
                    placeholder="https://helpdesk.example.com/webhooks/invoicing"
                    :error="errors.url"
                />
                <TextField
                    name="description"
                    :label="__('helpdesk.webhook_description')"
                    :value="form.description"
                    :onChange="(val) => { errors.description = undefined; form.description = val }"
                    :error="errors.description"
                />
                <fieldset ref="eventsFieldset" class="mt-3" :aria-describedby="errors.events ? 'events-error' : undefined">
                    <legend class="form-label fs-6">{{ __('helpdesk.webhook_events') }}</legend>
                    <div class="form-check">
                        <input id="event-all" v-model="form.events" class="form-check-input" type="checkbox" value="*">
                        <label class="form-check-label" for="event-all">{{ __('helpdesk.webhook_all_events') }}</label>
                    </div>
                    <div v-for="item in catalogue" :key="item.event" class="form-check">
                        <input
                            :id="`event-${item.event}`"
                            v-model="form.events"
                            class="form-check-input"
                            type="checkbox"
                            :value="item.event"
                            :disabled="form.events.includes('*')"
                        >
                        <label class="form-check-label" :for="`event-${item.event}`">
                            <code>{{ item.event }}</code> — {{ item.description }}
                        </label>
                    </div>
                    <div v-if="errors.events" id="events-error" class="text-danger small mt-1" role="alert">{{ errors.events }}</div>
                </fieldset>
            </template>
            <template #controls>
                <action-button action="save" type="button" :loading="saving" @click="createEndpoint" />
            </template>
        </AppModal>

        <AppModal :showModal="rotateTarget !== null" :onClose="() => rotateTarget = null" :showCloseBtn="false" data-test="rotate-modal">
            <template #title>
                <h4>{{ __('helpdesk.webhook_rotate') }}</h4>
            </template>
            <template #fields>
                <p class="mb-0">{{ __('helpdesk.webhook_rotate_confirm') }}</p>
            </template>
            <template #controls>
                <action-button action="confirm" :label="__('helpdesk.webhook_rotate')" type="button" :loading="rotating" data-test="rotate-confirm" @click="rotate(rotateTarget)" />
            </template>
        </AppModal>

        <DeleteModal
            v-if="deleteId !== null"
            :showModal="deleteId !== null"
            :onClose="() => deleteId = null"
            :deleteUrl="`${API}/${deleteId}`"
            :message="__('helpdesk.webhook_delete_confirm')"
            :componentName="COMPONENT"
            @deleted="onDeleted"
        />
    </div>
</template>

<script setup>
import { nextTick, onMounted, reactive, ref, watch } from 'vue'
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import { useDateTime } from '@/core/composables/useDateTime'
import { useAlertStore } from '@/core/stores/alert.js'
import LoadFailed from '@/components/Reusable/LoadFailed.vue'
import IssuedSecret from './components/IssuedSecret.vue'

const COMPONENT = 'helpdesk-webhooks'
const API = '/helpdesk/webhooks'
const DELIVERIES_LIMIT = 50

const loading = ref(true)
const loaded = ref(false)
const titleEl = ref(null)
const deliveriesTitleEl = ref(null)
const saving = ref(false)
const endpoints = ref([])
const catalogue = ref([])
// The secret shown once, with the endpoint it belongs to ({ id, url, secret }).
const issued = ref(null)
const issuedEl = ref(null)
const eventsFieldset = ref(null)
const deleteId = ref(null)

const selected = ref(null)
const deliveries = ref([])
const statusFilter = ref('')
const rotateTarget = ref(null)
const rotating = ref(false)
const loadingDeliveries = ref(false)
const deliveriesFailed = ref(false)
let latestDeliveries = 0
// The row actions still running ("test-5"), so a double click does not send twice.
const busy = reactive(new Set())

const showCreate = ref(false)
const form = reactive({ url: '', description: '', events: [] })
const errors = reactive({ url: undefined, description: undefined, events: undefined })

// Ticking an event answers "Pick at least one event": the message must not linger until the next Save.
watch(() => form.events.length, (count) => { if (count) errors.events = undefined })

// Every POST under helpdesk/* needs an Idempotency-Key (one per click). It only has to be unique,
// not secret: prefer the browser's crypto UUID, then crypto random bytes, and finally (very old
// browsers, test environments) a timestamp plus a per-page counter.
let idempotencyCounter = 0
function idempotencyKey() {
    const webCrypto = globalThis.crypto
    if (typeof webCrypto?.randomUUID === 'function') return webCrypto.randomUUID()
    if (typeof webCrypto?.getRandomValues === 'function') {
        return Array.from(webCrypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('')
    }
    idempotencyCounter += 1
    return `${Date.now()}-${idempotencyCounter}`
}

function idempotent() {
    return { headers: { 'Idempotency-Key': idempotencyKey() } }
}

// The spinner stands in for the table only until it has loaded once. Later reloads (after Send
// test, Turn on/off, Delete, ...) update the rows in place, so the button that was pressed keeps
// focus instead of being swapped out for a spinner and dropping focus to the page.
async function load() {
    loading.value = !loaded.value
    try {
        const [list, events] = await Promise.all([http.get(API), http.get(`${API}/events`)])
        endpoints.value = list.data?.data?.endpoints ?? []
        catalogue.value = events.data?.data?.events ?? []
        loaded.value = true
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        loading.value = false
    }
}

// The table lists events in the words of the Add endpoint dialog; the raw key stays in the tooltip.
function eventLabel(event) {
    return catalogue.value.find(item => item.event === event)?.description ?? event
}

// Icon buttons are named after the endpoint they act on, so each row's buttons are distinct.
function rowLabel(key, endpoint) {
    return __('helpdesk.row_action', { action: __(key), target: endpoint.url })
}

// Off (red), on but failing (amber), or on and healthy (green).
function statusBadge(endpoint) {
    if (!endpoint.active) return { class: 'bg-danger', label: __('helpdesk.webhook_inactive') }
    if (endpoint.failing_since) return { class: 'bg-warning text-dark', label: __('helpdesk.webhook_failing') }
    return { class: 'bg-success', label: __('helpdesk.webhook_active') }
}

function openCreate() {
    Object.assign(form, { url: '', description: '', events: ['*'] })
    Object.assign(errors, { url: undefined, description: undefined, events: undefined })
    showCreate.value = true
}

function closeCreate() {
    showCreate.value = false
}

async function createEndpoint() {
    errors.url = form.url.trim() ? undefined : __('helpdesk.webhook_url_required')
    errors.events = form.events.length ? undefined : __('helpdesk.webhook_event_required')
    if (errors.url || errors.events) {
        await focusFirstError()
        return
    }

    const events = form.events.includes('*') ? ['*'] : form.events
    saving.value = true
    try {
        const res = await http.post(API, { url: form.url.trim(), description: form.description || null, events }, idempotent())
        showIssued(res.data?.data)
        successHandler(res, COMPONENT)
        closeCreate()
        await focusIssued()
        await load()
    } catch (e) {
        const message = e?.response?.data?.code === 'url_not_allowed' ? e.response.data.message : undefined
        if (message) {
            errors.url = message
            await focusFirstError()
        } else {
            errorHandler(e, COMPONENT, { setErrors: (errs) => Object.assign(errors, errs) })
            await focusFirstError()
        }
    } finally {
        saving.value = false
    }
}

// Runs a row action unless the same one is still running. The button is marked busy, not disabled:
// a disabled button drops keyboard focus to the page.
async function once(key, action) {
    if (busy.has(key)) return
    busy.add(key)
    try {
        await action()
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        busy.delete(key)
    }
}

// A failed test still answers 200 (delivered: false); it is shown as an error, with the reason the
// server gives in plain words; the row is reloaded either way (a delivered test clears Failing).
function sendTest(endpoint) {
    return once(`test-${endpoint.id}`, async () => {
        const res = await http.post(`${API}/${endpoint.id}/test`, {}, idempotent())
        if (res.data?.data?.delivered === false) {
            useAlertStore().setAlert({ type: 'danger', message: res.data?.message || __('helpdesk.webhook_test_failed_because', { reason: __('helpdesk.webhook_error_connection_failed') }), component_name: COMPONENT })
        } else {
            successHandler(res, COMPONENT)
        }
        await load()
        if (selected.value?.id === endpoint.id) await loadDeliveries()
    })
}

function toggle(endpoint) {
    return once(`toggle-${endpoint.id}`, async () => {
        const res = await http.patch(`${API}/${endpoint.id}`, { active: !endpoint.active })
        successHandler(res, COMPONENT)
        await load()
    })
}

// Asked in the app's own modal (rotateTarget), like every other confirmation in the admin panel.
async function rotate(endpoint) {
    if (!endpoint || rotating.value) return
    rotating.value = true
    let rotated = false
    try {
        const res = await http.post(`${API}/${endpoint.id}/rotate-secret`, {}, idempotent())
        showIssued({ ...endpoint, ...res.data?.data })
        successHandler(res, COMPONENT)
        rotated = Boolean(issued.value)
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        rotating.value = false
        rotateTarget.value = null
    }
    if (rotated) await focusIssued()
}

// The log opens below the list, often out of view: focus moves to its heading (which scrolls it
// into view and is read out with the endpoint's URL), as after Redeliver.
async function showDeliveries(endpoint) {
    selected.value = endpoint
    deliveries.value = []
    statusFilter.value = ''
    await nextTick()
    deliveriesTitleEl.value?.focus()
    await loadDeliveries()
}

async function loadDeliveries() {
    if (!selected.value) return
    const request = ++latestDeliveries
    loadingDeliveries.value = true
    try {
        const res = await http.get(`${API}/${selected.value.id}/deliveries`, {
            params: { status: statusFilter.value || undefined, limit: DELIVERIES_LIMIT },
        })
        // Another endpoint or status was picked meanwhile: this answer is not for what is on show.
        if (request !== latestDeliveries) return
        deliveries.value = res.data?.data?.data ?? []
        deliveriesFailed.value = false
    } catch (e) {
        if (request !== latestDeliveries) return
        deliveriesFailed.value = true
        errorHandler(e, COMPONENT)
    } finally {
        if (request === latestDeliveries) loadingDeliveries.value = false
    }
}

function redeliver(delivery) {
    return once(`redeliver-${delivery.id}`, async () => {
        const res = await http.post(`${API}/deliveries/${delivery.id}/redeliver`, {}, idempotent())
        successHandler(res, COMPONENT)
        await loadDeliveries()
        // The log reloads (and a pending delivery has no Redeliver button), so the pressed button is
        // gone: focus moves to the log's heading instead of falling to the page.
        await nextTick()
        deliveriesTitleEl.value?.focus()
    })
}

function showIssued(data) {
    issued.value = data?.secret ? { id: data.id ?? null, url: data.url ?? '', secret: data.secret } : null
}

// Keyboard and screen-reader users land on the field that needs fixing.
async function focusFirstError() {
    await nextTick()
    if (errors.url) document.getElementById('text-field-url')?.focus()
    else if (errors.description) document.getElementById('text-field-description')?.focus()
    else if (errors.events) eventsFieldset.value?.querySelector('input:not([disabled])')?.focus()
}

// The dialog hands focus back to the button that opened it as it closes; the secret, shown only
// once, is what the user needs next, so focus moves there (after the dialog has closed).
async function focusIssued() {
    await nextTick()
    issuedEl.value?.focus()
}

async function onDeleted() {
    if (selected.value?.id === deleteId.value) selected.value = null
    // A deleted endpoint's secret is useless: stop showing it.
    if (issued.value?.id === deleteId.value) issued.value = null
    deleteId.value = null
    // The deleted row, and the Delete button the dialog would hand focus back to, are gone: focus
    // moves to the list's heading instead of falling to the page (once the list has reloaded).
    await load()
    await nextTick()
    titleEl.value?.focus()
}

// The admin's configured date/time format and timezone, as on every other admin page.
const { formatDateTime: formatConfiguredDateTime } = useDateTime()

function formatDateTime(value) {
    return value ? formatConfiguredDateTime(value) : '—'
}

onMounted(load)
</script>

<style scoped>
/* Focus is moved to the headings by script only (tabindex -1): no outline box around them. */
.focus-target:focus { outline: none; }
</style>
