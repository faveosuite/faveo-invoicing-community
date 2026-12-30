<template>
    <teleport to="body">
        <!-- v-if here (not just relying on the caller mounting/unmounting the
             whole component) matters for callers that keep DeleteModal always
             mounted and toggle `showModal` instead of v-if'ing the component
             itself - see ProductEdit.vue's versions-tab delete modal. -->
        <template v-if="showModal">
            <div class="modal-backdrop fade show"></div>
            <dialog
                ref="dialogEl"
                open
                class="modal d-block delete-modal-dialog"
                tabindex="-1"
                aria-modal="true"
                :aria-labelledby="titleId"
                @mousedown.self="onClose"
                @keydown.esc.stop.prevent="close"
                @keydown.tab="trapFocus"
            >
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content">

                        <div class="modal-header">
                            <h5 :id="titleId" class="modal-title">{{ title }}</h5>
                            <button type="button" class="btn-close" :aria-label="__('message.close')" @click="onClose" />
                        </div>

                        <div class="modal-body">
                            <AppAlert :componentName="modalAlertName" />
                            <p class="mb-0">{{ message }}</p>
                            <slot />
                        </div>

                        <div class="modal-footer">
                            <button ref="cancelEl" type="button" class="btn btn-secondary" :disabled="loading" @click="onClose">
                                {{ __('message.cancel') }}
                            </button>
                            <ActionButton
                                type="button"
                                :variant="btnVariant"
                                :icon="`fas ${btnIcon}`"
                                :label="btnLabel"
                                :loading="loading"
                                @click="onSubmit"
                            />
                        </div>

                    </div>
                </div>
            </dialog>
        </template>
    </teleport>
</template>

<script>
// Shared by every DeleteModal on the page (even across separate Vue apps), so each title id is unique.
let modalCount = 0
function nextModalNumber() {
    modalCount += 1
    return modalCount
}
</script>

<script setup>
import { ref, computed, watch, nextTick, onBeforeUnmount } from 'vue'
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import ActionButton from './ActionButton.vue'

const props = defineProps({
    showModal:     { type: Boolean, default: false },
    onClose:       { type: Function, required: true },
    deleteUrl:     { type: String, required: true },
    deleteData:    { type: Object, default: () => ({}) },
    title:         { type: String, default: () => __('message.delete') },
    message:       { type: String, default: () => __('message.confirm_delete_record') },
    componentName: { type: String, default: 'users-index' },
    btnLabel:      { type: String, default: () => __('message.delete') },
    btnVariant:    { type: String, default: 'danger' },
    btnIcon:       { type: String, default: 'fa-trash' },
    method:        { type: String, default: 'delete' },
})

const emit = defineEmits(['deleted'])

const loading = ref(false)
const dialogEl = ref(null)
const cancelEl = ref(null)
const titleId = `delete-modal-title-${nextModalNumber()}`

// Keyboard users: focus moves into the dialog when it opens (Cancel, the safe choice), Tab stays
// inside it, Escape closes it, and focus goes back to the button that opened it.
let opener = null

function close() {
    if (!loading.value) props.onClose()
}

function focusables() {
    return Array.from(dialogEl.value?.querySelectorAll('button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])') ?? [])
}

function trapFocus(event) {
    const items = focusables()
    if (!items.length) return
    const first = items[0]
    const last = items[items.length - 1]
    if (event.shiftKey && document.activeElement === first) {
        event.preventDefault()
        last.focus()
    } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault()
        first.focus()
    }
}

watch(() => props.showModal, async (open) => {
    if (open) {
        opener = document.activeElement instanceof HTMLElement ? document.activeElement : null
        await nextTick()
        ;(cancelEl.value ?? dialogEl.value)?.focus()
    } else if (opener) {
        if (opener.isConnected) opener.focus()
        opener = null
    }
}, { immediate: true })

onBeforeUnmount(() => {
    if (opener?.isConnected) opener.focus()
    opener = null
})

// Callers pass their own page's AppAlert name as componentName, expecting
// the *success* message to surface there once the modal closes. Showing
// errors under that same name would make them appear twice at once — once
// here (this modal has its own AppAlert so a failure is visible without
// having to close the modal first) and once behind it on the page, since
// both AppAlerts watch the same store entry. A distinct name keeps errors
// modal-only, while success still goes to the page as before.
const modalAlertName = computed(() => `${props.componentName}-delete-modal`)

async function onSubmit() {
    loading.value = true
    try {
        const res = props.method === 'post'
            ? await http.post(props.deleteUrl, props.deleteData)
            : await http.delete(props.deleteUrl, { data: props.deleteData })
        successHandler(res, props.componentName)
        emit('deleted')
        props.onClose()
        // Best-effort: tells every mounted DataTable to refresh (a page can
        // have more than one, e.g. tabs). Must run after onClose — a
        // throwing listener here must never be able to keep the modal open.
        try { globalThis.emitter?.emit('refreshData') } catch { /* non-fatal */ }
    } catch (e) {
        errorHandler(e, modalAlertName.value)
    } finally {
        loading.value = false
    }
}
</script>

<style scoped>
/* A native <dialog> brings user-agent box styles (border, padding, a fit-content size, its own
   background); reset them so the Bootstrap .modal overlay lays out exactly as the old div did. */
.delete-modal-dialog {
    max-width: none;
    max-height: none;
    margin: 0;
    padding: 0;
    border: 0;
    background: transparent;
    color: inherit;
}
</style>
