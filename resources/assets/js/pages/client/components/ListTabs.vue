<template>
    <!-- Status filters over a list, each with its count; the chosen one is underlined in brand.
         Filters, not tabs: plain buttons with aria-pressed. A tab with `to` is a real link
         (the profile sections), so Cmd/Ctrl-click and the URL work. -->
    <div class="list-tabs">
        <nav v-if="tabs.some(t => t.to)" class="list-tabs-row" :aria-label="label">
            <RouterLink v-for="t in tabs" :key="t.id" :to="t.to" class="list-tab"
                        :class="{ active: t.id === active }" :aria-current="t.id === active ? 'page' : undefined">
                {{ t.label }}
            </RouterLink>
        </nav>
        <div v-else class="list-tabs-row" role="group" :aria-label="label">
            <button v-for="t in tabs" :key="t.id" type="button" class="list-tab"
                    :class="{ active: t.id === active }" :aria-pressed="t.id === active ? 'true' : 'false'"
                    @click="$emit('select', t.id)">
                {{ t.label }}
                <span v-if="t.count !== undefined && t.count !== null" class="list-tab-count">{{ t.count }}</span>
            </button>
        </div>
        <!-- "Filtered ×": shown while the filter panel narrows the list; one click clears it -->
        <button v-if="filtered" type="button" class="list-filtered-chip" @click="$emit('clear')">
            {{ __('message.filtered') }}<span class="visually-hidden"> – {{ __('message.clear_filters') }}</span>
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
</script>
