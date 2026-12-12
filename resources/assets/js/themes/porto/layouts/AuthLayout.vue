<template>
    <!-- One screen, nothing scrolls but the form: the brand panel, the logo and the language
         switcher stay put, so on a long form (Register) the panel isn't scrolled away. -->
    <div class="auth-shell">
        <div class="auth-row">

            <!-- Brand panel (desktop only), tinted with the admin's brand colour.
                 Admin: Settings › Widgets › Login page; empty text = translated default.
                 Admin picks the form's side (form_position); the panel takes the other. -->
            <aside v-if="brand.show" class="auth-brand d-none d-lg-flex"
                   :class="{ 'order-lg-last': brand.form_position !== 'right' }" :aria-label="appCompany || undefined">
                <!-- One column, centred in the panel: heading, picture and caption share its centre line -->
                <div class="auth-brand-col">
                    <div>
                        <!-- A styled <p>, not a heading: it comes before the form's h1 in the page -->
                        <p class="auth-brand-title">{{ brand.title || __('message.auth_brand_title') }}</p>
                        <p class="auth-brand-text">{{ brand.description || __('message.auth_brand_description') }}</p>
                    </div>
                    <!-- Shrinks on a short screen instead of being cut off; never grows past its own size -->
                    <div class="auth-brand-art">
                        <img :src="brand.image || `${baseUrl}/images/auth-brand.svg`" alt="" width="560" height="380">
                    </div>
                    <p class="auth-brand-tagline">{{ brand.tagline || __('message.auth_brand_tagline') }}</p>
                </div>
            </aside>

            <!-- Form side (the whole width, form centred, when the brand panel is off) -->
            <main id="main-content" class="auth-form" :class="{ 'is-wide': !brand.show }">
                <!-- Stays put: language switcher in the corner, logo centred -->
                <div class="auth-top">
                    <LanguageSwitcher class="auth-lang" />
                    <RouterLink to="/" class="d-inline-flex text-decoration-none">
                        <img v-if="logoUrl" :src="logoUrl" :alt="appCompany || __('message.logo')" width="200" height="56"
                             style="width: auto; max-width: 100%" fetchpriority="high">
                        <span v-else class="fw-bold text-body-emphasis fs-5" translate="no">{{ appCompany }}</span>
                    </RouterLink>
                </div>

                <!-- The one part that scrolls; a short form sits centred in it -->
                <div class="auth-scroll">
                    <div class="auth-form-inner">
                        <!-- Pinned while the form scrolls under it -->
                        <div v-if="route.meta?.titleKey" class="auth-heading">
                            <h1 class="fw-bold text-body-emphasis fs-3 lh-sm mb-1">{{ __(route.meta.titleKey) }}</h1>
                            <p v-if="route.meta?.subtitleKey" class="text-body-secondary mb-0">{{ __(route.meta.subtitleKey) }}</p>
                        </div>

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
                </div>
            </main>
        </div>

        <footer class="auth-footer bg-color-grey border-top px-4 py-3 small text-center text-lg-start">
            {{ __('message.copyright') }} © {{ currentYear }}
            <a v-if="website" :href="website" class="text-color-primary text-decoration-none" target="_blank" rel="noopener">{{ appCompany }}</a>
            <span v-else>{{ appCompany }}</span>.
            {{ __('message.all_rights') }}
            <span class="fw-medium" translate="no">Faveo</span>
        </footer>
    </div>
</template>

<script setup>
import { nextTick, onMounted, provide } from 'vue'
import { useRoute } from 'vue-router'
import { useBaseUrl } from '@/core/composables/useBaseUrl'
import { restoreStashedForm } from '../composables/useLanguages.js'
import LanguageSwitcher from '../components/common/LanguageSwitcher.vue'

// Every auth field is required, so the red * is noise; optional ones say "(optional)".
provide('hideRequiredMark', true)

const route = useRoute()
const baseUrl = useBaseUrl()
const el = document.getElementById('app-client')
const logoUrl = el?.dataset?.appLogo ?? ''
const appCompany = el?.dataset?.company ?? ''
const website = el?.dataset?.website ?? ''
const currentYear = new Date().getFullYear()

// Brand panel settings from the server; any missing/broken value falls back to the defaults.
let brand = { show: true, form_position: 'left', title: '', description: '', tagline: '', image: null }
try {
    brand = { ...brand, ...JSON.parse(el?.dataset?.authBrand || '{}') }
} catch { /* keep defaults */ }

// After a language switch, put back what the user had typed (the page reloaded).
onMounted(() => nextTick(restoreStashedForm))
</script>

<style scoped>
/* The screen is the shell: it never scrolls itself (svh: a phone's URL bar doesn't push the footer off) */
.auth-shell { display: flex; flex-direction: column; height: 100vh; height: 100svh; overflow: hidden; background: #fff; }
.auth-row { display: flex; flex: 1; min-height: 0; overflow: hidden; }

/* Brand panel: 60% wide, the admin's brand colour at 8% */
.auth-brand { flex: 0 0 60%; min-height: 0; flex-direction: column; justify-content: center; align-items: center; overflow: hidden; padding: 3rem; background: color-mix(in srgb, var(--c-brand, #0088cc) 8%, #fff); }
.auth-brand-col { display: flex; flex-direction: column; gap: 2rem; width: 100%; max-width: 48rem; min-height: 0; text-align: center; }
.auth-brand-title { margin: 0 0 .75rem; font-size: clamp(2rem, 2.6vw, 2.5rem); font-weight: 700; line-height: 1.15; letter-spacing: -.01em; color: var(--c-ink); text-wrap: balance; }
.auth-brand-text { max-width: 46ch; margin: 0 auto; font-size: 1.0625rem; color: var(--c-text); }
.auth-brand-art { display: flex; justify-content: center; min-height: 0; flex-shrink: 1; }
.auth-brand-art img { max-width: 100%; max-height: 100%; height: auto; object-fit: contain; }
.auth-brand-tagline { margin: 0; text-align: center; font-size: 1.0625rem; font-weight: 500; color: var(--c-ink); }

/* Form side: 40%, its top fixed and only the form scrolling */
.auth-form { display: flex; flex: 1 1 40%; flex-direction: column; min-width: 0; min-height: 0; background: #fff; }
.auth-top { position: relative; display: flex; justify-content: center; align-items: center; flex-shrink: 0; padding: 1.25rem 1.5rem .5rem; }
.auth-lang { position: absolute; top: 1.25rem; right: 1.5rem; }
.auth-scroll { display: flex; flex: 1; min-height: 0; overflow-y: auto; padding: 0 1.5rem 1.5rem; }
.auth-form-inner { width: 100%; max-width: 30rem; margin: auto; padding: 1.5rem 0; }
.is-wide .auth-form-inner { max-width: 28rem; }
.auth-heading { position: sticky; top: 0; z-index: 2; margin-bottom: 1.5rem; padding: .5rem 0; background: #fff; }
.auth-footer { flex-shrink: 0; }

@media (max-width: 991.98px) {
    /* The panel is hidden; the logo row and a long form still fit with the same single scroller */
    .auth-top { padding-top: 1rem; }
    .auth-lang { top: 1rem; right: 1rem; }
}
</style>
