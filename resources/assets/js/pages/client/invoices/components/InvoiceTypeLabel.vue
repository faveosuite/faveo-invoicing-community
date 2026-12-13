<template>
    <!-- A category, not a state: a neutral chip whose ICON carries the colour. The status pill beside it
         owns the coloured fills (green / amber / red), so the two never read alike. -->
    <span class="inline-flex items-center gap-1.5 rounded-md border border-solid border-rule-soft bg-page px-2 py-0.5 text-[12px] font-medium whitespace-nowrap text-ink-2">
        <mat-icon :icon="(TYPE[type] ?? FALLBACK).icon" :class="['text-[12px]', (TYPE[type] ?? FALLBACK).tone]" />{{ __(`message.invoice_type_${type}`) }}
    </span>
</template>

<script setup>
defineProps({ type: { type: String, required: true } })
const TYPE = {
    purchase:             { icon: 'fas fa-cart-plus', tone: 'text-blue-500' },
    renewal:              { icon: 'fas fa-rotate', tone: 'text-cyan-600' },
    upgrade_downgrade:    { icon: 'fas fa-circle-up', tone: 'text-violet-500' },
    agent_alteration:     { icon: 'fas fa-user-group', tone: 'text-indigo-500' },
    entitlement_purchase: { icon: 'fas fa-puzzle-piece', tone: 'text-fuchsia-500' },
}
const FALLBACK = { icon: 'fas fa-file-lines', tone: 'text-ink-4' }
</script>
