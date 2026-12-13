<template>
    <!-- Logo lockup: 'bar' = 40px in the 64px top bar, 'auth' = the sign-in column's mark.
         Company name is the fallback when no logo is uploaded. -->
    <RouterLink :to="home" rel="home" class="flex min-w-0 shrink-0 items-center gap-2 no-underline" :aria-label="company || undefined">
        <img v-if="logoUrl" :src="logoUrl" :alt="company || __('message.logo')" fetchpriority="high"
             class="w-auto object-contain" :class="size === 'auth' ? 'h-20 max-w-[17rem] sm:h-24' : 'h-11 max-w-[12rem]'">
        <span v-else class="truncate font-bold text-portal-header" :class="size === 'auth' ? 'text-2xl sm:text-3xl' : 'text-base'"
              translate="no">{{ company }}</span>
    </RouterLink>
</template>

<script setup>
import { computed } from 'vue'
import { useAuthStore } from '@/core/stores/auth'

defineProps({
    size: { type: String, default: 'bar', validator: v => ['bar', 'auth'].includes(v) },
})

const el = document.getElementById('app-client')
const logoUrl = el?.dataset?.appLogo ?? ''
const company = el?.dataset?.company ?? ''
const authStore = useAuthStore()
const home = computed(() => (authStore.isAuthenticated ? '/client-dashboard' : '/'))
</script>
