<template>
    <div>
        <alert componentName="whatsapp-panel" />

        <!-- Add new number -->
        <div v-if="order.whatsapp_signup_enabled && order.whatsapp_app_id && order.whatsapp_config_id"
             class="mb-3 flex justify-end">
            <button type="button" class="client-btn client-btn-sm" @click="openAddNumber">
                <i class="fab fa-whatsapp" aria-hidden="true"></i>{{ __('message.add_new_number') }}
            </button>
        </div>

        <div class="dt-sticky-shell dt-tab-shell">
            <data-table v-if="active" :key="tableKey" :url="numbersUrl" :dataColumns="columns" :option="options"
                        scroll_to="whatsapp_numbers" alertComponentName="whatsapp-panel" :top-pager="true" />
        </div>

        <!-- Add: webhook URL modal (before launching Facebook signup) -->
        <modal v-if="showWebhookModal" :showModal="showWebhookModal" :onClose="closeWebhookModal" :showCloseBtn="false">
            <template #title>
                <h2 class="m-0 text-lg font-semibold text-ink-1">{{ __('message.whatsapp_product_heading') }}</h2>
            </template>
            <template #fields>
                <ClientField type="url" name="webhookUrl" required autocomplete="off" :spellcheck="false"
                             :label="__('message.callback_url')"
                             v-model="webhookUrl"
                             placeholder="https://example.com…"
                             :error="webhookError" />
            </template>
            <template #controls>
                <button type="button" class="client-btn-alt" @click="closeWebhookModal">{{ __('message.cancel') }}</button>
                <button type="button" class="client-btn" :disabled="webhookBusy" @click="submitWebhook">
                    <mat-icon v-if="webhookBusy" icon="fas fa-circle-notch fa-spin" />{{ __('message.save') }}
                </button>
            </template>
        </modal>

        <!-- Edit webhook URL modal -->
        <modal v-if="showEditModal" :showModal="showEditModal" :onClose="closeEditModal" :showCloseBtn="false">
            <template #title>
                <h2 class="m-0 text-lg font-semibold text-ink-1">{{ __('message.edit_webhook_url') }}</h2>
            </template>
            <template #fields>
                <ClientField type="url" name="editWebhookUrl" required autocomplete="off" :spellcheck="false"
                             :label="__('message.callback_url')"
                             v-model="editUrl"
                             placeholder="https://example.com…"
                             :error="editError" />
            </template>
            <template #controls>
                <button type="button" class="client-btn-alt" @click="closeEditModal">{{ __('message.cancel') }}</button>
                <button type="button" class="client-btn" :disabled="editBusy" @click="submitEdit">
                    <mat-icon v-if="editBusy" icon="fas fa-circle-notch fa-spin" />{{ __('message.save') }}
                </button>
            </template>
        </modal>

        <!-- Delete confirmation -->
        <modal v-if="showDeleteModal" :showModal="showDeleteModal" :onClose="closeDeleteModal" :showCloseBtn="false">
            <template #title>
                <h2 class="m-0 text-lg font-semibold text-ink-1">{{ __('message.are_you_sure') }}</h2>
            </template>
            <template #fields>
                <p class="m-0 text-sm text-ink-2">{{ __('message.delete_whatsapp_user_confirm') }} {{ deleteRow?.phone_number || '' }}?</p>
            </template>
            <template #controls>
                <button type="button" class="client-btn-alt" @click="closeDeleteModal">{{ __('message.cancel') }}</button>
                <button type="button" class="client-btn border-state-bad bg-state-bad" :disabled="deleteBusy" @click="submitDelete">
                    <mat-icon :icon="deleteBusy ? 'fas fa-circle-notch fa-spin' : 'fas fa-trash'" />{{ __('message.remove_number') }}
                </button>
            </template>
        </modal>
    </div>
</template>

<script setup>
import { h, ref, computed, onMounted, onBeforeUnmount } from 'vue'
import http from '@/plugins/axios'
import { __ } from '@/plugins/i18n'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import ClientField from '@/themes/client/components/form/ClientField.vue'
import { makeRequestAdapter, paginatedResponse } from '@/helpers/tableUtils'
import { useBaseUrl } from '@/core/composables/useBaseUrl'
import { useDateTime } from '@/core/composables/useDateTime'
import RowActions from '@/themes/client/components/table/RowActions.vue'

const props = defineProps({
    order:  { type: Object, default: null },
    active: { type: Boolean, default: false },
})

const baseUrl = useBaseUrl()
const { formatDateTime } = useDateTime()
const COMPONENT  = 'whatsapp-panel'

const copiedId   = ref(null)
const copyFailed = ref(false)
const copyText   = id => {
    if (copiedId.value !== id) return __('message.copy')
    return __(copyFailed.value ? 'message.copy_failed' : 'message.copied')
}
const copyIcon   = id => {
    if (copiedId.value !== id) return 'fas fa-copy'
    return copyFailed.value ? 'fas fa-xmark text-state-bad' : 'fas fa-check text-state-ok'
}

// DataTable: lazy-mounted when the tab is active (v-if="active"); bump tableKey to refresh.
const tableKey   = ref(0)
const numbersUrl = computed(() => `${baseUrl}/whatsapp-client-numbers/${props.order.id}`)
const columns    = ['phone_number', 'waba_id', 'phone_number_id', 'business_id', 'created_at', 'action']
const icon       = cls => h('i', { class: cls, 'aria-hidden': 'true' })
const options    = {
    headings: {
        phone_number:    __('message.phone_number'),
        waba_id:         __('message.waba_id'),
        phone_number_id: __('message.phone_number_id'),
        business_id:     __('message.business_id'),
        created_at:      __('message.create_at'),
        action:          __('message.action'),
    },
    templates: {
        // The id stays hidden on screen; the button copies it
        phone_number_id: (_, row) => h('div', { class: 'flex items-center gap-2' }, [
            h('span', { 'aria-hidden': 'true' }, '••••'),
            h('span', { class: 'sr-only' }, __('message.hidden_for_privacy')),
            h('button', { type: 'button', class: 'table_btn', title: copyText(row.id),
                'aria-label': `${__('message.copy_phone_number_id')} – ${row.phone_number}`,
                onClick: () => copyValue(row.id, row.phone_number_id) },
            [icon(copyIcon(row.id))]),
            h('span', { class: 'sr-only', 'aria-live': 'polite' }, copiedId.value === row.id ? copyText(row.id) : ''),
        ]),
        created_at: (_, row) => formatDateTime(row.created_at),
        action: (_, row) => h(RowActions, {
            name: row.phone_number,
            items: [
                { label: __('message.edit_webhook_url'), icon: 'fas fa-edit', onClick: () => openEdit(row) },
                { label: __('message.remove_number'), icon: 'fas fa-trash', danger: true, onClick: () => confirmDelete(row) },
            ],
        }),
    },
    columnsClasses: { action: 'whitespace-nowrap' },
    sortable:   ['phone_number', 'waba_id', 'business_id', 'created_at'],
    filterable: true,
    texts: { filter: '', limit: '' },
    orderBy: { column: 'created_at', ascending: false },
    requestAdapter: makeRequestAdapter('created_at'),
    responseAdapter: paginatedResponse,
}

function refreshTable() {
    tableKey.value++
}

async function copyValue(id, text) {
    if (!text) return
    // Only say "Copied" when it was; otherwise tell the user to copy by hand
    try { await navigator.clipboard.writeText(text); copyFailed.value = false } catch { copyFailed.value = true }
    copiedId.value = id
    setTimeout(() => { copiedId.value = null }, 2000)
}

/* ── Add new number: webhook URL → Facebook embedded signup ── */
const showWebhookModal = ref(false)
const webhookUrl       = ref('')
const webhookError     = ref('')
const webhookBusy      = ref(false)

function isValidUrl(value) {
    try { new URL(value); return true } catch { return false }
}

function openAddNumber() {
    webhookUrl.value   = ''
    webhookError.value = ''
    showWebhookModal.value = true
}
function closeWebhookModal() { showWebhookModal.value = false }

async function submitWebhook() {
    webhookError.value = ''
    if (!isValidUrl(webhookUrl.value)) {
        webhookError.value = __('message.enter_valid_url')
        return
    }
    webhookBusy.value = true
    try {
        // Store the webhook URL server-side (session) before the FB signup flow.
        await http.post(`/url-save`, { url: webhookUrl.value })
        closeWebhookModal()
        await launchWhatsAppSignup()
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        webhookBusy.value = false
    }
}

/* ── Facebook SDK + embedded signup ─────────────────────────── */
let fbData  = null
let fbToken = null

function loadFbSdk(appId) {
    return new Promise((resolve) => {
        if (globalThis.FB) { resolve(); return }
        globalThis.fbAsyncInit = function () {
            globalThis.FB.init({ appId, autoLogAppEvents: true, xfbml: true, version: 'v24.0' })
            resolve()
        }
        if (document.getElementById('facebook-jssdk')) { resolve(); return }
        const s = document.createElement('script')
        s.id = 'facebook-jssdk'
        s.async = true
        s.defer = true
        s.crossOrigin = 'anonymous'
        s.src = 'https://connect.facebook.net/en_US/sdk.js'
        document.head.appendChild(s)
    })
}

const FB_ORIGINS = new Set(['https://www.facebook.com', 'https://web.facebook.com'])

function onFbMessage(event) {
    // Exact match: endsWith('facebook.com') would also accept e.g. evilfacebook.com
    if (!FB_ORIGINS.has(event.origin)) return
    try {
        const data = JSON.parse(event.data)
        if (data.type === 'WA_EMBEDDED_SIGNUP') {
            fbData = data
            saveWaba()
        }
    } catch { /* non-JSON message from FB iframe — ignore */ }
}

function fbLoginCallback(response) {
    if (response.authResponse) {
        fbToken = response.authResponse.code
        saveWaba()
    }
}

async function launchWhatsAppSignup() {
    fbData = null
    fbToken = null
    await loadFbSdk(props.order.whatsapp_app_id)
    globalThis.FB.login(fbLoginCallback, {
        config_id: props.order.whatsapp_config_id,
        response_type: 'code',
        override_default_response_type: true,
        extras: { setup: {} },
    })
}

async function saveWaba() {
    // Fires from two async sources (FB.login callback + window message);
    // only proceed once both the signup payload and the auth code arrived.
    if (!fbData || !fbToken) return
    const payload = {
        waba_id:         fbData.data?.waba_id,
        phone_number_id: fbData.data?.phone_number_id,
        business_id:     fbData.data?.business_id,
        code:            fbToken,
        order_id:        props.order.id,
    }
    fbData = null
    fbToken = null
    try {
        const res = await http.post(`/save-waba-id`, payload)
        successHandler(res, COMPONENT)
        refreshTable()
    } catch (e) {
        errorHandler(e, COMPONENT)
    }
}

onMounted(() => window.addEventListener('message', onFbMessage))
onBeforeUnmount(() => window.removeEventListener('message', onFbMessage))

/* ── Edit webhook URL ───────────────────────────────────────── */
const showEditModal = ref(false)
const editId        = ref(null)
const editUrl       = ref('')
const editError     = ref('')
const editBusy      = ref(false)

async function openEdit(row) {
    editError.value = ''
    editId.value    = row.id
    editUrl.value   = row.callback_url ?? ''
    showEditModal.value = true
    // Pull the freshest stored URL.
    try {
        const res = await http.get(`/get-webhook-url`, { params: { id: row.id } })
        editUrl.value = res.data?.data?.url ?? editUrl.value
    } catch { /* keep the row value */ }
}
function closeEditModal() { showEditModal.value = false }

async function submitEdit() {
    editError.value = ''
    if (!isValidUrl(editUrl.value)) {
        editError.value = __('message.enter_valid_url')
        return
    }
    editBusy.value = true
    try {
        const res = await http.post(`/webhook-url-edit`, { id: editId.value, url: editUrl.value })
        successHandler(res, COMPONENT)
        closeEditModal()
        refreshTable()
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        editBusy.value = false
    }
}

/* ── Delete / deregister ────────────────────────────────────── */
const showDeleteModal = ref(false)
const deleteRow       = ref(null)
const deleteBusy      = ref(false)

function confirmDelete(row) {
    deleteRow.value = row
    showDeleteModal.value = true
}
function closeDeleteModal() { showDeleteModal.value = false }

async function submitDelete() {
    deleteBusy.value = true
    try {
        const res = await http.post(`/whatsapp-deregister`, { id: deleteRow.value?.id })
        successHandler(res, COMPONENT)
        closeDeleteModal()
        refreshTable()
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        deleteBusy.value = false
    }
}
</script>
