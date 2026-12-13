<template>
    <!-- A number card: tinted icon square, then label, the number and a hint. A link with `to`, else a button (click). -->
    <component :is="to ? RouterLink : 'button'" v-bind="to ? { to } : { type: 'button' }"
               class="flex w-full cursor-pointer items-start gap-3.5 rounded-lg border border-solid border-rule-soft bg-surface p-4 text-start no-underline transition-colors hover:border-portal-header">
        <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-[10px] text-[16px]"
              :class="due ? 'bg-red-500/10 text-red-600' : 'bg-portal-tint text-portal-header'" aria-hidden="true">
            <mat-icon :icon="icon" />
        </span>
        <span class="flex min-w-0 flex-1 flex-col gap-0.5">
            <span class="text-[13px] font-medium text-ink-3">{{ label }}</span>
            <!-- grey until the numbers arrive, so a placeholder never shows before the real value -->
            <Skeleton v-if="loading" class="flex flex-col gap-2 py-1"><span class="skel skel-xl" style="width: 40%"></span><span class="skel" style="width: 55%"></span></Skeleton>
            <template v-else>
                <span class="truncate text-xl leading-7 font-bold" :class="due ? 'text-state-bad-ink' : 'text-ink-1'">{{ value }}</span>
                <span v-if="hint" class="text-xs text-ink-4">{{ hint }}</span>
            </template>
        </span>
    </component>
</template>

<script setup>
import { RouterLink } from 'vue-router'
import Skeleton from '@/pages/client/components/Skeleton.vue'

defineProps({
    icon:    { type: String, required: true },
    label:   { type: String, required: true },
    value:   { type: [String, Number], default: '' },
    hint:    { type: String, default: '' },
    to:      { type: [String, Object], default: null },
    due:     { type: Boolean, default: false },  // money owed: red number and icon
    loading: { type: Boolean, default: false },
})
</script>
