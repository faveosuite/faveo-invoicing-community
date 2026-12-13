<template>
    <div class="mx-auto max-w-xl px-4 py-16 text-center">
        <!-- Each "0" in the code is drawn as a frown; screen readers get the plain number -->
        <h1 class="m-0 text-[clamp(5rem,22vw,9rem)] font-bold leading-none text-ink-1">
            <span aria-hidden="true">
                <template v-for="(ch, i) in code" :key="i">
                    <mat-icon v-if="ch === '0'" icon="fa-regular fa-frown" class="text-portal-header" />
                    <template v-else>{{ ch }}</template>
                </template>
            </span>
            <span class="sr-only">{{ code }}</span>
        </h1>

        <h2 class="m-0 mt-6 text-lg font-semibold text-ink-2">{{ title }}</h2>

        <div class="mt-8 flex flex-wrap justify-center gap-2">
            <!-- Server errors: go back to the page that failed (reloading /500 would just show this again). -->
            <button v-if="retry" type="button" class="client-btn" @click="goBack">
                <mat-icon icon="fa-solid fa-rotate-right" />{{ __('message.retry') }}
            </button>
            <router-link :to="backTo" :class="retry ? 'client-btn-alt' : 'client-btn'">
                <mat-icon icon="fa-solid fa-house" />{{ __('message.go_to_home') }}
            </router-link>
        </div>

        <p v-if="retry" class="m-0 mt-6 text-sm text-ink-2">
            {{ __('message.need_help') }}
            <router-link to="/contact-us" class="font-semibold text-portal-header no-underline hover:underline">{{ __('message.contact_support') }}</router-link>
        </p>
    </div>
</template>

<script setup>
defineProps({
    // The HTTP status shown big, e.g. "404"
    code:   { type: String, required: true },
    title:  { type: String, required: true },
    backTo: { type: String, default: '/client-dashboard' },
    // Show "Retry" + a support link (server errors).
    retry:  { type: Boolean, default: false },
})

const goBack = () => globalThis.history.back()
</script>
