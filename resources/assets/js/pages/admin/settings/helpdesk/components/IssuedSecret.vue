<template>
    <!-- Shown only once: focus moves to the secret and the message is read with it. -->
    <output class="d-block alert alert-success" :data-test="name">
        <div class="d-flex justify-content-between align-items-start gap-2">
            <p :id="`${name}-message`" class="mb-2"><slot /></p>
            <button v-if="closable" type="button" class="btn-close" :aria-label="__('message.close')" @click="$emit('close')"></button>
        </div>
        <div class="input-group">
            <input ref="inputEl" class="form-control font-monospace" readonly :value="value" :aria-label="label" :aria-describedby="`${name}-message`" :data-test="`${name}-value`">
            <button class="btn btn-outline-secondary" type="button" :data-test="`${name}-copy`" @click="copy">
                {{ copied ? __('helpdesk.copied') : __('helpdesk.copy') }}
            </button>
        </div>
    </output>
</template>

<script setup>
import { ref, watch } from 'vue'

const props = defineProps({
    // Prefix of the ids and data-test hooks, e.g. "issued-token".
    name: { type: String, required: true },
    value: { type: String, required: true },
    label: { type: String, required: true },
    closable: { type: Boolean, default: false },
})
defineEmits(['close'])

const inputEl = ref(null)
const copied = ref(false)

// A newly issued secret has not been copied yet.
watch(() => props.value, () => { copied.value = false })

async function copy() {
    try {
        await navigator.clipboard.writeText(props.value)
        copied.value = true
    } catch { /* clipboard blocked: the field stays selectable */ }
}

function focus() {
    inputEl.value?.focus()
    inputEl.value?.select()
}

defineExpose({ focus })
</script>
