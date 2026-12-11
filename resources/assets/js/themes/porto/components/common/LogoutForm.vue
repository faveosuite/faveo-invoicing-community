<template>
    <!-- Logging out changes state, so it is a POST form (a link could be prefetched or crawled).
         The caller writes its own <button type="submit"> in the slot, so the caller's scoped
         styles reach it (they would not reach a button written here). -->
    <form method="post" :action="`${baseUrl}/auth/logout`" class="m-0">
        <input type="hidden" name="_token" :value="csrf">
        <slot />
    </form>
</template>

<script setup>
import { useBaseUrl } from '@/core/composables/useBaseUrl'

const baseUrl = useBaseUrl()
const csrf = document.querySelector('meta[name="csrf-token"]')?.content ?? ''
</script>
