<template>
    <!-- Storefront menu in the header (lg+). Below lg the drawer shows the same list. -->
    <nav ref="wrap" class="hidden min-w-0 items-center gap-1 lg:flex" :aria-label="__('message.primary_navigation')">
        <div v-for="item in menu" :key="item.key" class="relative">
            <template v-if="item.children?.length">
                <button type="button" class="menu-link" :class="{ 'is-active': item.active() }"
                        :aria-expanded="open === item.key ? 'true' : 'false'" @click="open = open === item.key ? null : item.key">
                    {{ item.label }}<mat-icon icon="fa-solid fa-chevron-down" class="text-[12px] text-ink-3" />
                </button>
                <ul v-if="open === item.key" class="client-dropdown start-0 min-w-52">
                    <li v-for="child in item.children" :key="child.key">
                        <NavLink :item="child" class="client-dropdown-item">{{ child.label }}</NavLink>
                    </li>
                </ul>
            </template>
            <NavLink v-else :item="item" class="menu-link" :class="{ 'is-active': item.active?.() }">{{ item.label }}</NavLink>
        </div>
    </nav>
</template>

<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { usePageReload } from '@/core/composables/usePageReload.js'
import { NavLink, useNavigation } from '../../composables/useNavigation.js'

const { siteLinks } = useNavigation()
// Trial / demo are buttons in the contact strip above, not menu links
const menu = computed(() => siteLinks.value.filter(i => !i.action))

// One dropdown open at a time; closes on an outside click, Escape and navigation
const open = ref(null)
const wrap = ref(null)
const route = useRoute()
const { reloadKey } = usePageReload()
const onDocClick = (e) => { if (wrap.value && !e.composedPath().includes(wrap.value)) open.value = null }
const onKey = (e) => { if (e.key === 'Escape') open.value = null }
watch([() => route.fullPath, reloadKey], () => { open.value = null })
onMounted(() => { document.addEventListener('click', onDocClick); document.addEventListener('keydown', onKey) })
onUnmounted(() => { document.removeEventListener('click', onDocClick); document.removeEventListener('keydown', onKey) })
</script>

<style scoped>
.menu-link {
    display: flex; align-items: center; gap: .375rem; height: 2.5rem; padding-inline: .875rem; border: 0; border-radius: 6px;
    background: transparent; color: var(--color-ink-2); font-size: 15px; font-weight: 500; white-space: nowrap;
    text-decoration: none; cursor: pointer;
}
.menu-link:hover { background: var(--color-hover); color: var(--color-ink-1); }
.menu-link.is-active { color: var(--color-portal-header); }
</style>
