<template>
    <!-- Storefront header on every page, two tiers:
         1. utility strip (lg+, hidden once the page scrolls): contact | demo link, language
         2. navigation row: logo and menu | cart, the free-trial button for everyone (or the demo when trials
            are off), then the account slot, always last: a visitor's "Log in" or the profile menu
         Phones: logo, language, cart, account and the drawer toggle; the menu and the offers live in the drawer.
         z-[60] keeps the drawer toggle above the drawer it opens. -->
    <header class="relative z-[60] shrink-0 border-0 border-b border-solid border-rule-soft bg-surface">
        <TopStrip v-show="!scrolled" :demo="offer?.key === 'trial' ? demo : null" />
        <div class="client-container flex h-16 items-center gap-1 sm:gap-2">
            <Logo class="shrink-0 lg:me-6" />

            <div class="flex min-w-0 grow items-center">
                <SiteMenu />
            </div>

            <LanguageSwitcher class="lg:hidden" />
            <CartMenu />

            <button v-if="offer" type="button" class="client-btn-dark ms-1 hidden lg:inline-flex" @click="offer.action">
                {{ offer.label }}
            </button>
            <RouterLink v-if="!authStore.isAuthenticated" :to="loginLink" class="bar-icon-btn ms-1 shrink-0 gap-2 !text-ink-1 no-underline sm:!w-auto sm:px-3 lg:-me-3"
                        :aria-label="__('message.log_in')">
                <mat-icon icon="fa-solid fa-right-to-bracket" class="sm:hidden" /><span class="hidden text-[15px] sm:inline">{{ __('message.log_in') }}</span>
            </RouterLink>
            <ProfileMenu v-if="authStore.isAuthenticated" class="ms-2" />

            <button type="button" class="bar-icon-btn lg:hidden" :aria-label="__('message.toggle_navigation')"
                    :aria-expanded="drawerOpen ? 'true' : 'false'" aria-controls="client_drawer" @click="$emit('toggle-drawer')">
                <mat-icon icon="fa-solid fa-bars text-[20px]" />
            </button>
        </div>
    </header>
</template>

<script setup>
import { computed } from 'vue'
import { useAuthStore } from '@/core/stores/auth'
import Logo from './Logo.vue'
import SiteMenu from './SiteMenu.vue'
import CartMenu from './CartMenu.vue'
import LanguageSwitcher from './LanguageSwitcher.vue'
import ProfileMenu from './ProfileMenu.vue'
import TopStrip from './TopStrip.vue'
import { useNavigation } from '../../composables/useNavigation.js'

defineProps({
    drawerOpen: { type: Boolean, default: false },
    scrolled: { type: Boolean, default: false },   // the page has scrolled: drop the utility strip
})
defineEmits(['toggle-drawer'])

const authStore = useAuthStore()
const { siteLinks, loginLink } = useNavigation()
// The one offer button (everyone): the free trial, else the demo. When it is the trial, the demo goes in the strip.
const demo = computed(() => siteLinks.value.find(i => i.key === 'demo'))
const offer = computed(() => siteLinks.value.find(i => i.key === 'trial') ?? demo.value)
</script>
