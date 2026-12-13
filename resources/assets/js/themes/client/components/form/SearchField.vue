<template>
    <!-- Compact search box for filtering a list in place (32px, the table-toolbar size), magnifier inside -->
    <span class="relative inline-flex w-48 max-w-full">
        <mat-icon icon="fas fa-magnifying-glass" class="pointer-events-none absolute start-2.5 top-1/2 -translate-y-1/2 text-[12px] text-ink-4" />
        <input type="search" :name="name" :value="modelValue" :placeholder="placeholder" :aria-label="placeholder"
               autocomplete="off" spellcheck="false"
               class="h-8 w-full rounded-[4px] border border-solid border-[#d1d5dc] bg-white ps-8 pe-2 text-[13px] font-normal text-[#0a0a0a] outline-none transition-colors placeholder:text-[#6b7280] focus:border-sky-400"
               @input="$emit('update:modelValue', $event.target.value)">
    </span>
</template>

<script setup>
defineProps({
    name:        { type: String, required: true },
    modelValue:  { type: String, default: '' },
    placeholder: { type: String, default: '' },
})
defineEmits(['update:modelValue'])
</script>
