<template>
    <!-- One choice of a radio group drawn as a card: radio, the option's content, and an optional
         `below` area inside the same border (e.g. card fields once chosen). The chosen card is tinted.
         The radio is drawn (a ring that thickens when chosen): the native one tinted with the brand
         colour rendered dark grey. -->
    <div class="rounded-lg border border-solid transition-colors"
         :class="checked ? 'border-portal-header bg-portal-tint' : 'border-rule-soft bg-surface hover:border-rule'">
        <label class="flex cursor-pointer items-center gap-3 p-4 has-[:focus-visible]:rounded-lg has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-portal-header/40">
            <input type="radio" class="m-0 size-4 shrink-0 cursor-pointer appearance-none rounded-full border border-solid border-rule bg-surface transition-[border] checked:border-[5px] checked:border-portal-header" :name="name" :value="value" :checked="checked"
                   @change="$emit('update:modelValue', value)" />
            <slot />
        </label>
        <slot name="below" />
    </div>
</template>

<script setup>
import { computed } from 'vue'
const props = defineProps({
    name:       { type: String, required: true },
    value:      { type: [String, Number], required: true },
    modelValue: { type: [String, Number], default: '' },
})
defineEmits(['update:modelValue'])
const checked = computed(() => props.modelValue === props.value)
</script>
