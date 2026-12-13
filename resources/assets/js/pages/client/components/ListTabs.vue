<template>
    <!-- Status filters over a list, each with its count; the chosen one is underlined in the portal colour.
         Filters, not tabs: plain buttons with aria-pressed. A tab with `to` is a real link
         (the profile sections), so Cmd/Ctrl-click and the URL work. -->
    <div class="flex items-center gap-3 border-0 border-b border-solid border-rule-soft">
        <component :is="tabs.some(t => t.to) ? 'nav' : 'div'" :role="tabs.some(t => t.to) ? undefined : 'group'" :aria-label="label"
                   class="flex min-w-0 flex-1 flex-wrap items-center gap-1">
            <template v-for="t in tabs" :key="t.id">
                <RouterLink v-if="t.to" :to="t.to" :class="[tabClass, t.id === active ? activeClass : idleClass]"
                            :aria-current="t.id === active ? 'page' : undefined">
                    {{ t.label }}
                </RouterLink>
                <button v-else type="button" :class="[tabClass, t.id === active ? activeClass : idleClass]"
                        :aria-pressed="t.id === active ? 'true' : 'false'" @click="$emit('select', t.id)">
                    {{ t.label }}
                    <span v-if="t.count !== undefined && t.count !== null"
                          class="rounded-full px-1.5 py-0.5 text-[11px] leading-4 font-semibold"
                          :class="t.id === active ? 'bg-portal-tint text-portal-header' : 'bg-hover text-ink-3'">{{ t.count }}</span>
                </button>
            </template>
        </component>
        <!-- "Filtered ×": shown while the filter panel narrows the list; one click clears it -->
        <button v-if="filtered" type="button" @click="$emit('clear')"
                class="mb-1.5 inline-flex shrink-0 cursor-pointer items-center gap-1.5 rounded-full border-0 bg-portal-chip px-2.5 py-1 text-xs font-medium text-ink-2 hover:text-ink-1">
            {{ __('message.filtered') }}<span class="sr-only"> – {{ __('message.clear_filters') }}</span>
            <i class="fas fa-xmark" aria-hidden="true"></i>
        </button>
    </div>
</template>

<script setup>
import { RouterLink } from 'vue-router'

defineProps({
    tabs:     { type: Array, required: true },   // [{ id, label, count?, to? }]
    active:   { type: String, default: '' },
    filtered: { type: Boolean, default: false },
    label:    { type: String, default: '' },
})
defineEmits(['select', 'clear'])

// Wraps instead of scrolling: a scroll box clips the selected tab's 2px line, which hangs 1px
// over the hairline below the row (-mb-px) so the two read as one edge.
const tabClass = '-mb-px inline-flex shrink-0 cursor-pointer items-center gap-2 whitespace-nowrap rounded-t-md border-0 border-b-2 border-solid bg-transparent px-3 py-2.5 text-[14px] no-underline transition-colors'
const activeClass = 'border-portal-header font-semibold text-portal-header'
const idleClass = 'border-transparent font-medium text-ink-2 hover:bg-hover hover:text-ink-1'
</script>
