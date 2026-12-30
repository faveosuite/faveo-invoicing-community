<template>
    <!-- Account pages' own menu: a column on lg+, a scrolling strip above the page below that. -->
    <nav ref="navEl" class="client-side-nav" :aria-label="__('message.account_menu')">
        <NavLink v-for="item in accountLinks" :key="item.key" :item="item" class="client-side-row" :class="{ 'is-active': item.active() }">
            <mat-icon :icon="item.icon" class="client-side-icon" />
            <span class="grow truncate">{{ item.label }}</span>
            <span v-if="counts[item.countKey]" class="client-side-count">{{ counts[item.countKey] }}</span>
        </NavLink>
        <LogoutForm class="hidden lg:block">
            <button type="submit" class="client-side-row logout-row w-full">
                <mat-icon icon="fa-solid fa-right-from-bracket" class="client-side-icon" />
                <span class="grow truncate text-start">{{ __('message.logout') }}</span>
            </button>
        </LogoutForm>
    </nav>
</template>

<script setup>
import { nextTick, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import http from '@/plugins/axios'
import LogoutForm from './LogoutForm.vue'
import { NavLink, useNavigation } from '../../composables/useNavigation.js'

const { accountLinks } = useNavigation()

// On small screens the strip scrolls sideways: keep the current page's link in view
const navEl = ref(null)
const route = useRoute()
const showCurrent = () => nextTick(() => navEl.value?.querySelector('[aria-current="page"]')?.scrollIntoView?.({ block: 'nearest', inline: 'nearest' }))
watch(() => route.path, showCurrent)
onMounted(showCurrent)

// Order / unpaid-invoice counts; a failure just leaves them off
const counts = ref({})
onMounted(async () => {
    try { counts.value = (await http.get('/client-dashboard-details')).data?.data ?? {} } catch { /* optional */ }
})
</script>

<style scoped>
.logout-row, .logout-row:hover { color: #c0362c; }
</style>
