<template>
    <!-- Page title row: heading (and optional subtitle), actions at the end; always 24px above the content -->
    <div class="mb-6 flex shrink-0 flex-wrap items-center gap-x-3 gap-y-2">
        <div class="min-w-0">
            <h1 :id="headingId" class="client-page-title break-words"><slot name="title">{{ title }}</slot></h1>
            <p v-if="subtitle || $slots.subtitle" class="m-0 mt-1 text-[13px] leading-5 text-ink-3"><slot name="subtitle">{{ subtitle }}</slot></p>
        </div>
        <div class="min-w-0 flex-1"></div>
        <slot />
    </div>
</template>

<script setup>
defineProps({
    title: { type: String, default: '' },
    subtitle: { type: String, default: '' },
    headingId: { type: String, default: undefined },
})
</script>
