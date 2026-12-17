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
                        <p class="m-0 max-w-[46ch] text-[15px] text-ink-2">{{ brand.description || __('message.auth_brand_description') }}</p>
                    </div>
                    <!-- The admin's own image, or the built-in pictures as a slideshow: both stacked in one box and
                         crossfaded (only opacity changes), so nothing reloads mid-fade. -->
                    <div class="relative min-h-0 w-full shrink aspect-[761/450]">
                        <img v-for="(src, i) in pictures" :key="src" :src="src" alt="" aria-hidden="true" width="560" height="380"
                             :loading="i === 0 ? 'eager' : 'lazy'"
                             class="absolute inset-0 h-full w-full object-contain p-8 transition-opacity duration-700 motion-reduce:transition-none"
                             :class="i === slide ? 'opacity-100' : 'opacity-0'">
                    </div>
                    <!-- Dots to pick a picture; picking one stops the slideshow -->
                    <div v-if="pictures.length > 1" class="flex shrink-0 justify-center gap-2">
                        <button v-for="(src, i) in pictures" :key="src" type="button" :aria-current="i === slide ? 'true' : undefined"
                                class="h-2 cursor-pointer rounded-full border-0 p-0 transition-all"
                                :class="i === slide ? 'w-6 bg-portal-header' : 'w-2 bg-rule hover:bg-ink-4'" @click="showSlide(i)">
                            <span class="sr-only">{{ i + 1 }}</span>
                        </button>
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
                            <h1 class="m-0 text-[20px] font-bold leading-tight text-ink-1">{{ __(route.meta.titleKey, { app: appTitle }) }}</h1>
                            <p v-if="route.meta?.subtitleKey" class="m-0 mt-1 text-[14px] text-ink-3">{{ __(route.meta.subtitleKey, { app: appTitle }) }}</p>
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
import { nextTick, onMounted, onBeforeUnmount, provide, ref } from 'vue'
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
// Headings name the site ("Log in to :app"): the application title from Portal branding, else the company
const appTitle = el?.dataset?.appTitle || company

let brand = { show: true, form_position: 'left', title: '', description: '', tagline: '', image: null }
try {
    brand = { ...brand, ...JSON.parse(el?.dataset?.authBrand || '{}') }
} catch { /* keep defaults */ }

// The admin's banner image, or the two built-in pictures taking turns every 6 seconds
const pictures = brand.image ? [brand.image] : [`${baseUrl}/images/auth-brand.svg`, `${baseUrl}/images/auth-brand-2.svg`]
const slide = ref(0)
let timer = null
function showSlide(i) {
    slide.value = i
    clearInterval(timer) // a deliberate pick wins over the slideshow
    timer = null
}

onMounted(() => {
    nextTick(restoreStashedForm) // after a language switch, put back what the user had typed (the page reloaded)
    if (pictures.length < 2 || globalThis.matchMedia?.('(prefers-reduced-motion: reduce)').matches) return
    timer = setInterval(() => { slide.value = (slide.value + 1) % pictures.length }, 6000)
})
onBeforeUnmount(() => clearInterval(timer))
</script>
