<template>
    <!-- Every account page: one menu on the left, the page on the right (title/breadcrumb come from the theme band).
         Reuses the order page's look (.order-page tokens in client.css). -->
    <div class="order-page">
        <div class="row g-4 align-items-start">
            <aside class="col-lg-3">
                <nav class="order-menu account-menu" :aria-label="__('message.account_menu')">
                    <RouterLink v-for="item in items" :key="item.to" :to="item.to" class="order-menu-item" :class="{ active: item === current }"
                                :aria-current="item === current ? 'page' : undefined">
                        <i :class="item.icon" class="fa-fw" aria-hidden="true"></i>
                        <span class="flex-grow-1 text-start">{{ __(item.label) }}</span>
                        <span v-if="item.count" class="order-menu-count">{{ item.count }}</span>
                    </RouterLink>
                    <LogoutForm>
                        <button type="submit" class="order-menu-item w-100">
                            <i class="fas fa-right-from-bracket fa-fw" aria-hidden="true"></i>
                            <span class="flex-grow-1 text-start">{{ __('message.logout') }}</span>
                        </button>
                    </LogoutForm>
                </nav>
            </aside>
            <div class="col-lg-9 min-w-0">
                <slot />
            </div>
        </div>
    </div>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRoute } from 'vue-router'
import { ACCOUNT_LINKS } from '../../accountLinks.js'
import LogoutForm from './LogoutForm.vue'
import http from '@/plugins/axios'
import { __ } from '@/plugins/i18n'

const route   = useRoute()
const counts  = ref({})

const items = computed(() => ACCOUNT_LINKS.map(l => ({ ...l, count: counts.value[l.countKey] })))
const current = computed(() => items.value.find(i => (i.exact ? route.path === i.to : route.path.startsWith(i.to))))

// Menu counts; a failure just leaves them off.
onMounted(async () => {
    try {
        const res = await http.get('/client-dashboard-details')
        counts.value = res.data?.data ?? {}
    } catch { /* counts are optional */ }
})
</script>
