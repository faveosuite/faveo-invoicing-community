<template>
    <!-- Every non-auth page: top bar, the scrolling page, the footer bar.
         Below lg the menu is an off-canvas drawer. -->
    <div class="flex h-screen h-[100svh] min-h-0 flex-col overflow-hidden bg-page font-sans text-ink-1">
        <a href="#main-content" class="sr-only focus:not-sr-only focus:absolute focus:start-2 focus:top-2 focus:z-[100] focus:rounded focus:bg-surface focus:px-4 focus:py-2 focus:shadow-lg"
           @click.prevent="mainEl?.focus()">{{ __('message.skip_to_content') }}</a>

        <TopBar :drawer-open="drawerOpen" :scrolled="scrolled" @toggle-drawer="drawerOpen = !drawerOpen" @click.capture="onMenuClick" />

        <div v-if="drawerOpen" class="fixed inset-0 z-40 bg-black/40 lg:hidden" aria-hidden="true" @click="drawerOpen = false"></div>
        <aside id="client_drawer" :inert="drawerOpen ? null : true"
               class="fixed inset-y-0 start-0 z-50 w-[295px] max-w-[85vw] overflow-y-auto border-0 border-e border-solid border-rule-soft bg-surface pt-16 transition-transform duration-200 lg:hidden"
               :class="drawerOpen ? 'translate-x-0 shadow-xl' : '-translate-x-full rtl:translate-x-full'">
            <NavDrawer @click.capture="onMenuClick" />
        </aside>

        <main id="main-content" ref="mainEl" tabindex="-1" class="relative flex min-h-0 flex-1 flex-col overflow-y-auto outline-none"
              @scroll.passive="scrolled = mainEl.scrollTop > 8">
            <div class="min-w-0 shrink-0 grow py-8">
                <slot />
            </div>
            <FooterWidgets class="shrink-0" />
            <FooterBar />
        </main>
    </div>
</template>

<script setup>
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { usePageReload } from '@/core/composables/usePageReload.js'
import TopBar from '../components/layout/TopBar.vue'
import NavDrawer from '../components/layout/NavDrawer.vue'
import FooterBar from '../components/layout/FooterBar.vue'
import FooterWidgets from '../components/layout/FooterWidgets.vue'

const route = useRoute()
const { reloadKey, onMenuClick } = usePageReload()
const mainEl = ref(null)
const scrolled = ref(false)
const drawerOpen = ref(false)

watch([() => route.fullPath, reloadKey], () => { drawerOpen.value = false; scrolled.value = false })
const onKey = (e) => { if (e.key === 'Escape') drawerOpen.value = false }
onMounted(() => document.addEventListener('keydown', onKey))
onBeforeUnmount(() => document.removeEventListener('keydown', onKey))
</script>
