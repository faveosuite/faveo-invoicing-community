<template>
    <!-- A category, not a state: a neutral chip whose ICON carries the colour. The status pill beside it
         owns the coloured fills (green / amber / red), so the two never read alike. -->
    <span class="inline-flex items-center gap-1.5 rounded-md border border-solid border-rule-soft bg-page px-2 py-0.5 text-[12px] font-medium whitespace-nowrap text-ink-2">
        <mat-icon :icon="(KIND[kind] ?? KIND.self_hosted).icon" :class="['text-[12px]', (KIND[kind] ?? KIND.self_hosted).tone]" />{{ __(`message.order_type_${kind}`) }}
    </span>
</template>

<script setup>
defineProps({ kind: { type: String, required: true } })
const KIND = {
    self_hosted: { icon: 'fas fa-server', tone: 'text-indigo-500' },
    cloud:       { icon: 'fas fa-cloud', tone: 'text-sky-500' },
    service:     { icon: 'fas fa-headset', tone: 'text-violet-500' },
}
</script>
