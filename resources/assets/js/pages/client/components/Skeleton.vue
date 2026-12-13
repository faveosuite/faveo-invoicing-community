<template>
    <!-- Grey placeholders shaped like the page that is loading. A page puts its own .skel blocks in
         the slot; without one it gets a heading bar and `lines` text lines. `card` draws the
         standard card around it. Screen readers hear only "Loading…". -->
    <div class="skeleton" :class="{ 'client-panel-card': card }" aria-busy="true">
        <span class="sr-only" role="status">{{ __('message.loading') }}</span>
        <slot>
            <span v-if="title" class="skel skel-lg mb-5" style="width: 35%"></span>
            <span v-for="n in lines" :key="n" class="skel" :class="{ 'mb-3': n < lines }" :style="{ width: WIDTHS[n % WIDTHS.length] }"></span>
        </slot>
    </div>
</template>

<script setup>
defineProps({
    lines: { type: Number, default: 3 },
    title: { type: Boolean, default: false },
    card:  { type: Boolean, default: false },
})
const WIDTHS = ['92%', '78%', '85%', '64%']
</script>
