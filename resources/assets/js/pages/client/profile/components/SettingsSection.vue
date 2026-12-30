<template>
    <!-- One settings section: heading and a short line on the left, the fields on the right (stacked on small screens) -->
    <section class="grid gap-x-10 gap-y-4 lg:grid-cols-[minmax(0,2fr)_minmax(0,5fr)]" :aria-labelledby="id">
        <div>
            <h2 :id="id" class="client-card-title !mb-1">{{ title }}</h2>
            <p v-if="description" class="m-0 text-[13px] leading-5 text-ink-3">{{ description }}</p>
        </div>
        <div class="min-w-0"><slot /></div>
    </section>
</template>

<script setup>
defineProps({
    id:          { type: String, required: true },
    title:       { type: String, required: true },
    description: { type: String, default: '' },
})
</script>
