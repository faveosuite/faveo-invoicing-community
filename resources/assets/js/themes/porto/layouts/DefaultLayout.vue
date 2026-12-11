<template>
    <RecaptchaProvider>
    <!-- Guest auth pages use their own full-screen layout -->
    <AuthLayout v-if="route.meta?.layout === 'auth'" />
    <!-- Standalone pages (e.g. open-payment) bypass the full shell -->
    <RouterView v-else-if="isStandalone" />
    <div v-else class="body">
        <a href="#main-content" class="visually-hidden-focusable skip-link" @click.prevent="focusMain">{{ __('message.skip_to_content') }}</a>

        <header id="header" class="header-effect-reveal"
                data-plugin-options="{'stickyEnabled': true, 'stickyEffect': 'reveal', 'stickyEnableOnBoxed': true, 'stickyEnableOnMobile': false, 'stickyChangeLogo': false, 'stickyStartAt': 200, 'stickySetTop': '-44px'}">
            <Navbar />
        </header>

        <main id="main-content" ref="mainEl" class="main" tabindex="-1">

            <!-- Page header with title + breadcrumb -->

            <!-- Notification toast -->
            <div v-if="notification.visible" class="container mt-3">
                <div :class="`alert alert-${notification.type} alert-dismissible`" role="alert">
                    {{ notification.message }}
                    <button type="button" class="btn-close" :aria-label="__('message.close')"
                            @click="notification.dismiss" />
                </div>
            </div>

            <!-- Full-width pages (meta.bare, e.g. the guest home page) draw their own layout -->
            <template v-if="route.meta?.bare">
                <div class="container"><AppAlert componentName="client-page" /></div>
                <RouterView />
            </template>

            <!-- Account pages get the account shell (header strip + menu); the rest render as before -->
            <div v-else class="container pt-3 pb-2">
                <component :is="showSidebar ? AccountShell : 'div'" :class="showSidebar ? 'pt-2 pb-3' : 'row pt-2'" >
                    <div :class="{ 'col-12': !showSidebar }">
                        <!-- Page title sits with the content (no grey band). Detail pages bring their
                             own heading (meta.ownTitle) and get a back link to their list (meta.back). -->
                        <RouterLink v-if="route.meta?.back" :to="route.meta.back.to" class="page-back-link">
                            <i class="fas fa-arrow-left" aria-hidden="true"></i>{{ __(route.meta.back.titleKey) }}
                        </RouterLink>
                        <h1 v-if="pageTitle && !route.meta?.ownTitle" class="page-title" :class="{ 'text-center': route.meta?.centerTitle }">{{ pageTitle }}</h1>
                        <AppAlert componentName="client-page" />
                        <RouterView v-slot="{ Component }">
                            <Suspense>
                                <template #default>
                                    <component :is="Component" />
                                </template>
                                <template #fallback>
                                    <div class="row justify-content-center py-3"><loader /></div>
                                </template>
                            </Suspense>
                        </RouterView>
                    </div>
                </component>
            </div>

        </main>

        <AppFooter />

    </div>
    <DownloadTray />
    </RecaptchaProvider>
</template>

<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { useRoute }       from 'vue-router'
import { useNotification }           from '@/core/composables/useNotification.js'
import { useAlertStore }             from '@/core/stores/alert.js'
import { useCartStore }              from '@/core/stores/cart.js'
import DownloadTray                  from '@/components/Reusable/DownloadTray.vue'
import { __ }                        from '@/plugins/i18n'
import { useBreadcrumb }             from '@/core/composables/useBreadcrumb.js'
import { useStickyHeader }           from '../composables/useStickyHeader.js'
import { useAnalyticsScripts }       from '@/core/composables/useAnalyticsScripts.js'
import { RecaptchaProvider }         from '@recaptcha'
import AuthLayout                    from './AuthLayout.vue'
import AccountShell                  from '../components/common/AccountShell.vue'

useStickyHeader()
useAnalyticsScripts()

const route        = useRoute()
const alertStore   = useAlertStore()
const notification = reactive(useNotification())
const { pageTitle } = useBreadcrumb()

const showSidebar  = computed(() => route.meta?.sidebar !== false)
const isStandalone = computed(() => route.meta?.standalone === true)

watch(() => route.path, () => alertStore.unsetAlert())

// The server drops cart lines whose product/plan/price is gone; whichever cart request
// (navbar, cart page, checkout) sees that first tells the customer here.
const cartStore = useCartStore()
watch(() => cartStore.cart?.items_removed, (removed) => {
    if (removed) {
        alertStore.setAlert({ message: __('message.cart_items_unavailable_removed'), type: 'warning', component_name: 'client-page' })
    }
})

const mainEl = ref(null)
// Router owns the URL hash, so move focus manually instead of following #main-content.
const focusMain = () => mainEl.value?.focus()
</script>

<style scoped>
/* Page title in the content area */
.page-title {
    margin: .75rem 0 1.25rem;
    font-size: 1.75rem;
    font-weight: 700;
    line-height: 1.25;
    letter-spacing: -.01em;
    color: var(--c-ink);
}
.page-back-link {
    margin-top: .75rem;
    display: inline-flex;
    align-items: center;
    gap: .5rem;
    margin-bottom: 1rem;
    font-size: .875rem;
    font-weight: 600;
    color: var(--c-muted);
    text-decoration: none !important;
}
.page-back-link:hover, .page-back-link:focus { color: var(--c-primary); }
@media (max-width: 575.98px) {
    .page-title { font-size: 1.375rem; margin-bottom: 1rem; }
}

.skip-link {
    position: absolute;
    top: 0.5rem;
    left: 0.5rem;
    z-index: 10000;
    padding: 0.5rem 1rem;
    background: #fff;
    color: var(--c-ink);
    border-radius: 4px;
    box-shadow: 0 2px 8px rgba(0, 0, 0, 0.2);
}
#main-content:focus { outline: none; }
</style>
