<template>
    <RecaptchaProvider>
        <!-- Sign-in pages: the split-screen auth shell -->
        <AuthShell v-if="route.meta?.layout === 'auth'">
            <alert componentName="client-page" />
            <PageView />
        </AuthShell>

        <!-- Standalone pages (open-payment) draw everything themselves -->
        <RouterView v-else-if="route.meta?.standalone === true" />

        <!-- Everything else: the storefront shell; account pages add their menu beside the page -->
        <StoreShell v-else>
            <div v-if="notification.visible" role="alert"
                 class="mb-4 flex items-start gap-3 rounded-lg border border-solid px-4 py-3 text-sm" :class="toneClass">
                <span class="grow">{{ notification.message }}</span>
                <button type="button" class="cursor-pointer border-0 bg-transparent p-0 text-current" :aria-label="__('message.close')"
                        @click="notification.dismiss"><mat-icon icon="fa-solid fa-xmark" /></button>
            </div>

            <!-- Full-width pages (meta.bare, e.g. the guest home page) draw their own layout -->
            <template v-if="route.meta?.bare">
                <alert componentName="client-page" />
                <PageView />
            </template>

            <div v-else class="client-container"
                 :class="{ 'flex flex-col gap-4 lg:grid lg:grid-cols-[240px_minmax(0,1fr)] lg:items-start lg:gap-6': showAccountNav }">
                <AccountNav v-if="showAccountNav" @click.capture="onMenuClick" class="lg:sticky lg:top-0" />
                <div class="min-w-0">
                <RouterLink v-if="route.meta?.back" :to="route.meta.back.to"
                            class="mb-3 inline-flex items-center gap-2 text-sm font-semibold text-ink-3 no-underline hover:text-portal-header">
                    <mat-icon icon="fa-solid fa-arrow-left icon-flip" />{{ __(route.meta.back.titleKey) }}
                </RouterLink>
                <h1 v-if="pageTitle && !route.meta?.ownTitle" class="client-page-title mb-6"
                    :class="{ 'text-center': route.meta?.centerTitle }">{{ pageTitle }}</h1>
                <alert componentName="client-page" />
                <PageView />
                </div>
            </div>
        </StoreShell>

        <TrialModal :show="showTrial" :productId="trialProductId" @close="showTrial = false" />
        <BookDemoModal :show="showDemo" @close="showDemo = false" />
    </RecaptchaProvider>
    <DownloadTray />
</template>

<script setup>
import { computed, defineComponent, h, onMounted, reactive, Suspense, watch } from 'vue'
import { RouterView, useRoute } from 'vue-router'
import { __ } from '@/plugins/i18n'
import { useNotification } from '@/core/composables/useNotification.js'
import { useAlertStore } from '@/core/stores/alert.js'
import { useCartStore } from '@/core/stores/cart.js'
import { useAuthStore } from '@/core/stores/auth.js'
import { usePageReload } from '@/core/composables/usePageReload.js'
import { useBreadcrumb } from '@/core/composables/useBreadcrumb.js'
import { useAnalyticsScripts } from '@/core/composables/useAnalyticsScripts.js'
import DownloadTray from '../components/ui/DownloadTray.vue'
import ReuseLoader from '../components/ui/Spinner.vue'
import { RecaptchaProvider } from '@recaptcha'
import TrialModal, { PENDING_TRIAL_KEY } from '../components/offers/TrialModal.vue'
import BookDemoModal from '../components/offers/BookDemoModal.vue'
import StoreShell from './StoreShell.vue'
import AccountNav from '../components/layout/AccountNav.vue'
import AuthShell from './AuthShell.vue'
import { useNavigation, useOffers } from '../composables/useNavigation.js'

useAnalyticsScripts()

const route = useRoute()
const alertStore = useAlertStore()
const authStore = useAuthStore()
const notification = reactive(useNotification())
const { pageTitle } = useBreadcrumb()
const { reloadKey, onMenuClick } = usePageReload()
const { showTrial, showDemo, trialProductId, trialEnabled } = useOffers()

const { isAccountPage } = useNavigation()
// Account menu beside account pages, except detail pages marked `sidebar: false` (order, invoice, profile), which get the full width
const showAccountNav = computed(() => isAccountPage.value && route.meta?.sidebar !== false)
const toneClass = computed(() => ({
    success: 'border-state-ok-rule bg-state-ok-bg text-state-ok-ink',
    warning: 'border-state-warn-rule bg-state-warn-bg text-state-warn-ink',
    danger: 'border-state-bad-rule bg-state-bad-bg text-state-bad-ink',
}[notification.type] ?? 'border-brand-soft-rule bg-brand-soft text-ink-1'))

// The routed page, with a loader while an async setup() resolves
const PageView = defineComponent(() => () => h(RouterView, null, {
    default: ({ Component }) => h(Suspense, null, {
        default: () => (Component ? h(Component, { key: reloadKey.value }) : null),
        fallback: () => h('div', { class: 'flex justify-center py-3' }, [h(ReuseLoader, { size: 40, color: 'var(--color-portal-header)' })]),
    }),
}))

watch([() => route.path, reloadKey], () => alertStore.unsetAlert())

// The server drops cart lines whose product/plan/price is gone; tell the customer.
const cartStore = useCartStore()
watch(() => cartStore.cart?.items_removed, (removed) => {
    if (removed) alertStore.setAlert({ message: __('message.cart_items_unavailable_removed'), type: 'warning', component_name: 'client-page' })
})

// Guest started a trial, then logged in: reopen it with what they typed.
onMounted(() => {
    if (trialEnabled && authStore.isAuthenticated && sessionStorage.getItem(PENDING_TRIAL_KEY)) showTrial.value = true
})
</script>
