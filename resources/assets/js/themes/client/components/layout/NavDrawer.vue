<template>
    <!-- The small-screen menu (below lg): account links, then the storefront menu, then sign in. -->
    <nav id="client_nav" class="flex min-h-full flex-col gap-1 px-2.5 py-5" :aria-label="__('message.primary_navigation')">
        <template v-for="(section, s) in sections" :key="s">
            <hr v-if="s > 0" class="nav-rule">
            <template v-for="item in section" :key="item.key">
                <template v-if="item.children?.length">
                    <button type="button" class="nav-row w-full" :class="{ 'is-active': item.active?.() }"
                            :aria-expanded="isOpen(item) ? 'true' : 'false'" :aria-controls="`client_nav_${item.key}`" @click="toggle(item)">
                        <mat-icon :icon="item.icon" class="nav-ico" />
                        <span class="grow truncate">{{ item.label }}</span>
                        <mat-icon icon="fa-solid fa-chevron-down" class="nav-caret" :class="{ 'rotate-180': isOpen(item) }" />
                    </button>
                    <div v-show="isOpen(item)" :id="`client_nav_${item.key}`" class="flex flex-col gap-1 pb-2 pt-1">
                        <NavLink v-for="child in item.children" :key="child.key" :item="child" class="nav-row nav-sub-row"
                                 :class="{ 'is-active': child.active?.() }">
                            <span class="truncate">{{ child.label }}</span>
                        </NavLink>
                    </div>
                </template>
                <NavLink v-else :item="item" class="nav-row w-full" :class="{ 'is-active': item.active?.() }">
                    <mat-icon :icon="item.icon" class="nav-ico" />
                    <span class="truncate">{{ item.label }}</span>
                </NavLink>
            </template>
        </template>
    </nav>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { __ } from '@/plugins/i18n'
import { useAuthStore } from '@/core/stores/auth'
import { NavLink, useNavigation } from '../../composables/useNavigation.js'

const route = useRoute()
const authStore = useAuthStore()
const { accountLinks, siteLinks } = useNavigation()

const guestLinks = [
    { key: 'login', label: __('message.log_in'), icon: 'fa-solid fa-right-to-bracket', link: { is: RouterLink, to: '/login' }, active: () => route.path === '/login' },
    { key: 'register', label: __('message.create_account'), icon: 'fa-solid fa-user-plus', link: { is: RouterLink, to: '/register' }, active: () => route.path === '/register' },
]
const sections = computed(() => [accountLinks.value, siteLinks.value, authStore.isAuthenticated ? [] : guestLinks].filter(s => s.length))

// The group holding the current page starts open; a manual toggle stands until the next navigation
const openKeys = ref(new Set())
watch(() => route.path, () => {
    openKeys.value = new Set(sections.value.flat().filter(i => i.children?.some(c => c.active?.())).map(i => i.key))
}, { immediate: true })
const isOpen = (item) => openKeys.value.has(item.key)
function toggle(item) {
    const next = new Set(openKeys.value)
    next.has(item.key) ? next.delete(item.key) : next.add(item.key)
    openKeys.value = next
}
</script>

<style scoped>
.nav-row {
    display: flex; align-items: center; height: 40px; padding-inline: 4px 12px; border: 0; border-radius: 10px;
    background-color: transparent; color: var(--color-ink-2); font-size: 14px; line-height: 20px;
    text-align: start; text-decoration: none; cursor: pointer;
}
.nav-row:hover { background-color: var(--color-hover); color: var(--color-ink-1); }
.nav-row.is-active { background-color: color-mix(in srgb, var(--color-portal-header) 10%, transparent); color: var(--color-portal-header); }
.nav-sub-row { padding-inline-start: 50px; }
.nav-ico { flex: none; width: 41px; margin-inline-end: 5px; font-size: 15px; text-align: center; }
.nav-caret { flex: none; font-size: 13px; color: var(--color-ink-4); transition: transform .15s; }
.nav-rule { margin: 10px 8px; border: 0; border-top: 1px solid var(--color-rule-soft); }
</style>
