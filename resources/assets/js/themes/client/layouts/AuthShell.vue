<template>
    <!-- Sign-in shell: pitch panel (60%, never scrolls, hidden below lg) beside the form column,
         whose header stays put while only the form scrolls. Panel text/image/side are admin settings
         (Settings › Widgets › Login page); empty text = translated default. -->
    <div class="flex h-screen h-[100svh] min-h-0 flex-col overflow-hidden bg-surface font-sans text-ink-1">
        <div class="flex min-h-0 flex-1 flex-col overflow-hidden lg:flex-row">
            <aside v-if="brand.show" :aria-label="company || undefined"
                   class="hidden bg-portal-tint lg:flex lg:min-h-0 lg:w-[60%] lg:shrink-0 lg:flex-col lg:items-center lg:justify-center lg:overflow-hidden lg:px-12 xl:px-16"
                   :class="{ 'lg:order-last': brand.form_position !== 'right' }">
                <div class="flex min-h-0 w-full max-w-[48rem] flex-col gap-8">
                    <div class="flex shrink-0 flex-col gap-3">
                        <!-- a styled <p>: it comes before the form's h1 in the page -->
                        <p class="m-0 text-[2rem] font-bold leading-tight tracking-tight text-ink-1 xl:text-[2.35rem]">
                            {{ brand.title || __('message.auth_brand_title') }}
                        </p>
                        <p class="m-0 max-w-[46ch] text-[16px] text-ink-2">{{ brand.description || __('message.auth_brand_description') }}</p>
                    </div>
                    <div class="flex min-h-0 shrink justify-center">
                        <img :src="brand.image || `${baseUrl}/images/auth-brand.svg`" alt="" width="560" height="380"
                             class="h-auto max-h-full max-w-full object-contain">
                    </div>
                    <p class="m-0 shrink-0 text-center text-[17px] font-medium text-ink-1">{{ brand.tagline || __('message.auth_brand_tagline') }}</p>
                </div>
            </aside>

            <main id="main-content" class="flex min-h-0 grow flex-col bg-surface lg:shrink-0" :class="brand.show ? 'lg:w-[40%]' : 'lg:w-full'">
                <div class="shrink-0 px-5 pt-4 sm:px-8">
                    <div class="flex justify-end">
                        <LanguageSwitcher />
                    </div>
                    <div class="flex justify-center">
                        <Logo size="auth" />
                    </div>
                </div>

                <div id="content-col" class="min-h-0 flex-1 overflow-y-auto px-5 pb-6 sm:px-8">
                    <div class="mx-auto flex w-full max-w-[27.5rem] flex-col gap-6 py-6">
                        <div v-if="route.meta?.titleKey">
                            <h1 class="m-0 text-2xl font-bold leading-tight text-ink-1">{{ __(route.meta.titleKey) }}</h1>
                            <p v-if="route.meta?.subtitleKey" class="m-0 mt-1 text-[16px] text-ink-3">{{ __(route.meta.subtitleKey) }}</p>
                        </div>
                        <div>
                            <slot />
                        </div>
                    </div>
                </div>
            </main>
        </div>
        <FooterBar />
    </div>
</template>

<script setup>
import { nextTick, onMounted, provide } from 'vue'
import { useRoute } from 'vue-router'
import { useBaseUrl } from '@/core/composables/useBaseUrl'
import { restoreStashedForm } from '@/themes/client/composables/useLanguages.js'
import Logo from '../components/layout/Logo.vue'
import FooterBar from '../components/layout/FooterBar.vue'
import LanguageSwitcher from '../components/layout/LanguageSwitcher.vue'

// Every auth field is required, so the red * is noise; optional ones say "(optional)".
provide('hideRequiredMark', true)

const route = useRoute()
const baseUrl = useBaseUrl()
const el = document.getElementById('app-client')
const company = el?.dataset?.company ?? ''

let brand = { show: true, form_position: 'left', title: '', description: '', tagline: '', image: null }
try {
    brand = { ...brand, ...JSON.parse(el?.dataset?.authBrand || '{}') }
} catch { /* keep defaults */ }

// After a language switch, put back what the user had typed (the page reloaded).
onMounted(() => nextTick(restoreStashedForm))
</script>
