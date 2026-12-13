<template>
    <span class="inline-flex items-center gap-1.5 whitespace-nowrap tabular-nums" :class="TONES[tone] ?? 'text-ink-1'" :data-tone="tone || 'plain'">
        <i v-if="tone === 'never'" class="fas fa-infinity" aria-hidden="true"></i>{{ date ? formatDate(date) : neverLabel }}
    </span>
</template>

<script setup>
// An end date, coloured by what it means: never ends (green ∞), ends within 30 days (amber),
// already ended (red), otherwise plain. Colour only adds to the words, it never replaces them.
import { computed } from 'vue'
import { __ } from '@/plugins/i18n'
import { useDateTime } from '@/core/composables/useDateTime'

const props = defineProps({
    date:       { type: String, default: null },
    neverLabel: { type: String, default: () => __('message.order_date_never') },
})
const { formatDate } = useDateTime()

const SOON_DAYS = 30
const TONES = { never: 'text-state-ok-ink', soon: 'text-state-warn-ink font-medium', ended: 'text-state-bad-ink font-medium' }
const tone = computed(() => {
    if (!props.date) return 'never'
    const days = (new Date(props.date) - Date.now()) / 86400000
    if (Number.isNaN(days)) return ''
    if (days < 0) return 'ended'
    return days <= SOON_DAYS ? 'soon' : ''
})
</script>
