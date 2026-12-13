<template>
    <!-- The .client-check box with its label beside it -->
    <div class="mb-4">
        <div class="flex items-start gap-2">
            <input :id="fieldId" type="checkbox" class="client-check mt-[3px]!"
                   :class="{ 'field-danger': error }"
                   :name="name || undefined" :checked="modelValue" :disabled="disabled"
                   :aria-invalid="error ? 'true' : undefined" :aria-describedby="error ? errorId : undefined"
                   @change="$emit('update:modelValue', $event.target.checked)">
            <label class="cursor-pointer text-[13px] leading-5 text-ink-2" :for="fieldId">
                <slot>{{ label }}</slot>
            </label>
        </div>
        <span v-if="error" :id="errorId" class="mt-1 block text-xs text-[#b91c1c]" role="alert">{{ error }}</span>
    </div>
</template>

<script setup>
import { computed, useId } from 'vue'

defineProps({
    modelValue: { type: Boolean, default: false },
    label:      { type: String,  default: '' },
    error:      { type: String,  default: undefined },
    disabled:   { type: Boolean, default: false },
    name:       { type: String,  default: '' },
})

defineEmits(['update:modelValue'])

const uid = useId()
const fieldId = computed(() => `check-${uid}`)
const errorId = computed(() => `${fieldId.value}-error`)
</script>
