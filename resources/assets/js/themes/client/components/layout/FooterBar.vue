<template>
    <!-- Copyright line under the footer -->
    <footer class="w-full shrink-0 border-0 border-t border-solid border-rule-soft bg-page">
        <p class="client-container m-0 py-6 text-center text-[13px] text-ink-2">
            {{ __('message.copyright') }} © {{ year }}
            <a v-if="website" :href="website" target="_blank" rel="noopener" translate="no"
               class="text-portal-header no-underline hover:underline">{{ company }}</a>
            <span v-else translate="no">{{ company }}</span>.
            {{ __('message.all_rights') }} <span class="font-semibold text-ink-1" translate="no">Faveo</span>
        </p>
    </footer>
</template>

<script setup>
import { siteData } from '../../composables/siteData.js'

const { company, website } = siteData
const year = new Date().getFullYear()
</script>
