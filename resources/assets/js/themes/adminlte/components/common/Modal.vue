<template>
    <transition name="modal">
        <div v-if="showModal" class="modal-mask" @keydown.esc.stop="onClose" @keydown.tab="trapTab">
            <div class="modal-wrapper" :class="classname">
                <dialog ref="dialogEl" open class="modal-content common-modal" :style="containerStyle"
                        aria-modal="true" tabindex="-1" :aria-labelledby="titleId">

                    <div class="modal-header">
                        <div :id="titleId" class="flex-grow-1"><slot name="title"></slot></div>
                        <button type="button" @click="onClose" :aria-label="__('message.close')"
                                class="btn-close ms-auto">
                        </button>
                    </div>

                    <div class="modal-body" :class="modalBodyClass">
                        <slot name="alert"></slot>
                        <slot name="fields"></slot>
                    </div>

                    <div v-if="showControls" class="modal-footer"
                         :class="[showCloseBtn ? 'justify-content-between' : '', footerClass]">
                        <button v-if="showCloseBtn" type="button" class="btn btn-light" @click="onClose">
                            <i class="fas fa-times"></i>&nbsp;
                            <span v-if="showbuttonName">{{ showbuttonName }}</span>
                            <span v-else>{{ __('message.close') }}</span>
                        </button>
                        <slot name="controls"></slot>
                    </div>

                </dialog>
            </div>
        </div>
    </transition>
</template>

<script setup>
import { watch, ref, nextTick, onBeforeUnmount, useId } from 'vue'

const props = defineProps({
    showModal:      { type: Boolean,  default: false },
    onClose:        { type: Function, default: () => {} },
    containerStyle: { type: Object,   default: () => ({}) },
    classname:      { type: String,   default: 'modal-md' },
    modalBodyClass: { type: String,   default: '' },
    showbuttonName: { type: String,   default: '' },
    showCloseBtn:   { type: Boolean,  default: true },
    showControls:   { type: Boolean,  default: true },
    footerClass:    { type: String,   default: '' },
})

const titleId = `app-modal-title-${useId()}`
const dialogEl = ref(null)
let lastFocused = null

const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
// Hidden controls (e.g. a select's clear button with display:none) can't take focus; counting one as the
// last control would let Tab slip out of the dialog.
const isShown = (el) => (typeof el.checkVisibility === 'function'
    ? el.checkVisibility({ visibilityProperty: true })
    : !el.closest('[hidden], [style*="display: none"]'))
const focusables = () => [...(dialogEl.value?.querySelectorAll(FOCUSABLE) ?? [])].filter(isShown)

// Keyboard users: focus moves into the dialog when it opens, Tab stays inside it,
// Escape closes it, and focus goes back to the control that opened it.
watch(() => props.showModal, async (val) => {
    document.body.style.overflow = val ? 'hidden' : 'auto'
    if (val) {
        lastFocused = document.activeElement instanceof HTMLElement ? document.activeElement : null
        await nextTick()
        // The dialog itself, not its first field: focusing a select pops its list open.
        dialogEl.value?.focus()
    } else {
        restoreFocus()
    }
}, { immediate: true })

onBeforeUnmount(() => {
    if (props.showModal) {
        document.body.style.overflow = 'auto'
        restoreFocus()
    }
})

function restoreFocus() {
    if (lastFocused?.isConnected) lastFocused.focus()
    lastFocused = null
}

function trapTab(e) {
    const els = focusables()
    if (!els.length) {
        e.preventDefault()
        return
    }
    const first = els[0]
    const last = els[els.length - 1]
    const active = document.activeElement
    const outside = !dialogEl.value?.contains(active) || active === dialogEl.value
    if (e.shiftKey && (active === first || outside)) {
        e.preventDefault()
        last.focus()
    } else if (!e.shiftKey && (active === last || (outside && active !== dialogEl.value))) {
        e.preventDefault()
        first.focus()
    }
}
</script>

<style>
.modal-mask {
    position: fixed;
    z-index: 1050;
    top: 0;
    left: 0;
    width: 100%;
    height: 100%;
    background-color: rgba(0, 0, 0, 0.5);
    display: table;
    font-weight: 400;
    font-size: 14px;
}

.modal-wrapper {
    display: table-cell;
    vertical-align: middle;
    padding: 0 15px;
}

.modal-content.common-modal:focus { outline: none; }

.modal-content.common-modal {
    /* Native <dialog> user-agent defaults (absolute position, padding, fit-content size) reset so
       the panel sits in the wrapper exactly like a plain block. */
    position: relative;
    width: 100%;
    max-height: none;
    padding: 0;
    max-width: 600px;
    margin: 0 auto;
    background-color: #fff;
    border-radius: 0.25rem;
    box-shadow: 0 2px 8px rgba(0, 0, 0, 0.33);
    transition: all 0.5s ease !important;
    color: #444 !important;
}

.modal-header {
    display: flex;
    flex-shrink: 0;
    align-items: center;
    padding: 0.7rem;
    border-bottom: 1px solid #e9ecef;
    border-top-left-radius: calc(0.3rem - 1px);
    border-top-right-radius: calc(0.3rem - 1px);
}

.modal-header h4 {
    margin-top: 0 !important;
    margin-bottom: 0 !important;
    font-size: 1.2rem;
}

.modal-header .btn-close {
    padding: 0.5rem;
    cursor: pointer;
    background-color: transparent;
    border: 0;
    font-size: x-small;
    font-weight: bolder;
}

.modal-body {
    padding: 0.9rem;
}

.modal-footer {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    padding: 0.9rem;
    border-top: 1px solid #e9ecef;
    border-bottom-left-radius: calc(0.3rem - 1px);
    border-bottom-right-radius: calc(0.3rem - 1px);
}

.modal-enter-active,
.modal-leave-active { transition: opacity 0.3s ease; }
.modal-enter-from,
.modal-leave-to     { opacity: 0; }

@media (max-width: 600px) {
    .modal-content.common-modal { width: auto !important; margin: 10px !important; }
}
</style>
