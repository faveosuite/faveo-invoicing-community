<template>

    <!-- prototype #toast-close recipe (ticket-inbox.html): fixed top-center toast
         card with a colored top border per type. DUAL-CLASS: the Bootstrap
         `alert alert-*` classes stay alive for the client panel (no Tailwind
         there); the utilities drive agent/admin. left-1/2 -translate-x-1/2 is
         PHYSICAL on purpose — transform centering breaks if converted to
         logical start-1/2. pt-0!/mt-0! neutralize the unlayered .alert-container
         scroll-offset hack (kept below for the client panel's inline alerts). -->
    <div v-if="shallDisplay()" class="alert-container fixed top-4 left-1/2 z-[9999] -translate-x-1/2 pt-0! mt-0!" id="alert">
        <div :class="['alert', classname, variant.border]" role="alert" aria-live="polite"
            class="flex min-w-[340px] max-w-[520px] items-center gap-3 rounded-[10px] border-t-[3px] bg-white px-5 py-2.5 shadow-[0_5px_24px_rgba(18,52,77,0.14)]">

          <!-- button first in DOM (classic order): float-end places it right in the
               client panel, order-last does the same in the agent flex layout -->
          <button type="button" v-on:click="dismiss" id="alert_close" aria-label="Dismiss notification"
            class="order-last flex shrink-0 cursor-pointer items-center justify-center border-none bg-transparent text-[#9ca3af] transition-colors hover:text-[#4a5565]">
            <mat-icon icon="fa-solid fa-xmark text-xs" />
          </button>

          <mat-icon icon="fa-solid text-base shrink-0" :class="variant.icon" />

          <div id="alert-message" class="max-h-[40vh] min-w-0 flex-1 overflow-y-auto text-sm font-semibold text-[#4a5565] [overflow-wrap:anywhere]">

            <alert-parser :data="getData(message)"></alert-parser>
          </div>
        </div>
    </div>

</template>

<script>
import { shallowReactive } from "vue";

/** Several forms mount an <alert> with the SAME componentName at the same time
 *  (e.g. the inline properties-panel form + an open drawer/modal form both use
 *  "form") — without dedupe one store event renders N stacked toasts.
 *  The registry tracks mount order (reactive so display ownership re-evaluates
 *  when an owner unmounts): only the newest-mounted matching instance shows. */
const mountedAlerts = shallowReactive([]); // { name } in mount order

const newestAlert = (name) => mountedAlerts.findLast(alert => name === null || alert.name === name);

/** toast variants (prototype #toast-close = the success recipe; warning/danger
 *  follow the same pattern — border + icon in the type color) */
const ALERT_VARIANTS = {
    success: { border: 'border-[#54a900]', icon: 'fa-circle-check text-[#54a900]' },
    warning: { border: 'border-[#f59e0b]', icon: 'fa-triangle-exclamation text-[#f59e0b]' },
    danger:  { border: 'border-red-500', icon: 'fa-circle-xmark text-red-500' },
    error:   { border: 'border-red-500', icon: 'fa-circle-xmark text-red-500' },
    info:    { border: 'border-[#3da6d7]', icon: 'fa-circle-info text-[#3da6d7]' },
};
</script>

<script setup>
import { computed, onBeforeUnmount, watch } from "vue";
import { store } from "../../store.js";
import AlertParser from "./AlertMessage.vue";
import { sanitizeAlertHtml } from "../../helpers/sanitizeAlertHtml";

/** The alert bar that comes into view as soon as there is a message in the alert store */
defineOptions({ name: "alert" })

const props = defineProps({
    componentName: { type: String, default: "" }
})

const { getters } = store

const type = computed(() => getters.getAlertType)

const message = computed(() => getters.getAlertMessage)

const classname = computed(() => "alert-" + type.value)

const variant = computed(() => ALERT_VARIANTS[type.value] || ALERT_VARIANTS.info)

const self = { name: props.componentName }

let dismissTimer = null

function dismiss() {
    store.dispatch("unsetAlert");
}

function shallDisplay() {
    const isRootBroadcast = getters.getAlertComponentName === 'root-alert-container';

    const matches = (type.value !== "" && getters.getAlertComponentName === props.componentName) || isRootBroadcast;

    if (!matches) return false;

    // A toast with no text says only "something is wrong" in the most useless way
    // possible -- a red border, an icon and a close button. Any backend that returns
    // `message: ""` (Socialite's InvalidStateException did) produced exactly that.
    // Fixed at the source too; this stops the next one reaching the screen.
    if (!String(message.value ?? '').trim()) return false;

    // one toast only: the newest-mounted instance of this name owns the display
    // (root broadcasts are owned by the newest-mounted alert overall)
    return self === newestAlert(isRootBroadcast ? null : props.componentName);
}

// the message can echo request data or a url parameter, so it is cleaned before it reaches the parser's v-html
const getData = (value) => `<span>${sanitizeAlertHtml(value)}</span>`

// immediate: an alert set just before moving to this page gets its timer here
watch(message, () => {
    clearTimeout(dismissTimer);

    if (!message.value) return;

    dismissTimer = setTimeout(dismiss, getters.getAlertDuration || 7000);

    setTimeout(() => {
        document.getElementsByClassName("alert-container")[0]?.scrollIntoView?.({ behavior: "smooth", block: 'start' });
    }, 50)
}, { immediate: true })

mountedAlerts.push(self);

onBeforeUnmount(() => {
    clearTimeout(dismissTimer);
    mountedAlerts.splice(mountedAlerts.indexOf(self), 1);
})
</script>

<style type="text/css">
.alertHide {
  display: none;
}
#ban {
  float: left !important;
  margin-left: 4px;
}

.alert-container {
  padding-top: 60px;
  margin-top: -60px;
}

#alert-message{ display: flex; }

.alert-icon { margin-top: 4px; }

</style>
