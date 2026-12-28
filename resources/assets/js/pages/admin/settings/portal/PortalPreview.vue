<template>
    <!-- The page drawn at real size (1280 px desktop, 390 px phone) and shrunk to fit, so proportions match the real one.
         Built from the unsaved settings: a picture of the page, not the page itself. -->
    <div ref="stage" class="p-3" style="background: #eef2f7">
        <div class="mx-auto bg-white border rounded-3 overflow-hidden shadow-sm" :style="{ width: frameWidth + 'px', maxWidth: '100%' }" data-preview>
            <!-- browser tab: favicon and application title -->
            <div class="d-flex align-items-center gap-2 px-2 py-1 border-bottom bg-light text-muted text-nowrap overflow-hidden small">
                <span v-for="i in 3" :key="i" class="rounded-circle d-inline-block" style="width: 8px; height: 8px; background: #ccd5e2"></span>
                <img :src="images.favicon" alt="" class="ms-2" style="width: 16px; height: 16px; object-fit: contain">
                <span>{{ brand.title || '—' }}</span>
            </div>

            <div :style="{ height: pageHeight * scale + 'px', overflow: 'hidden' }">
                <div ref="page" class="d-flex flex-column" :style="{ width: pageWidth + 'px', minHeight: minHeight + 'px', transform: `scale(${scale})`, transformOrigin: 'top left', font: '16px/1.5 system-ui, -apple-system, Segoe UI, Roboto, Arial, sans-serif', color: INK }">

                    <!-- Sign-in pages: banner beside the form; phones show only the form, like the real page -->
                    <div v-if="view === 'login'" class="d-flex flex-grow-1" :style="{ flexDirection: login.form_position === 'left' ? 'row-reverse' : 'row' }" data-view="login">
                        <div v-if="login.show && !mobile" class="d-flex flex-column" :style="{ width: '60%', padding: '40px 64px', background: tint }">
                            <div style="font-size: 36px; font-weight: 700; line-height: 1.15; letter-spacing: -.02em">{{ login.title || __('message.auth_brand_title') }}</div>
                            <div class="mt-2" :style="{ fontSize: '17px', color: MUTED }">{{ login.description || __('message.auth_brand_description') }}</div>
                            <div class="flex-grow-1 d-flex align-items-center justify-content-center my-3 overflow-hidden">
                                <img :src="images.banner" alt="" style="max-width: 100%; max-height: 380px; object-fit: contain">
                            </div>
                            <div class="text-center" style="font-size: 17px">{{ login.tagline || __('message.auth_brand_tagline') }}</div>
                        </div>
                        <div class="d-flex flex-column justify-content-center flex-grow-1" :style="{ padding: mobile ? '32px 24px' : '40px' }">
                            <div class="mx-auto w-100" style="max-width: 440px">
                                <div class="text-center mb-4"><img :src="images.clientLogo" alt="" style="max-width: 240px; height: 90px; object-fit: contain"></div>
                                <div style="font-size: 26px; font-weight: 700">{{ __('message.welcome_back') }}</div>
                                <div class="mb-4" :style="{ color: MUTED }">{{ __('message.login_heading', { app: brand.title || '—' }) }}</div>
                                <div style="font-size: 14px" class="mb-1">{{ __('message.email_or_username') }}</div>
                                <div class="mb-3" :style="FIELD"></div>
                                <div style="font-size: 14px" class="mb-1">{{ __('message.password') }}</div>
                                <div class="mb-3" :style="FIELD"></div>
                                <div class="d-flex justify-content-between mb-3" style="font-size: 14px">
                                    <span>☐ {{ __('message.remember_me') }}</span>
                                    <span :style="{ color: colour }">{{ __('message.forgot_password_link') }}</span>
                                </div>
                                <div class="text-center rounded-2" :style="{ background: colour, color: onColour, padding: '10px', fontWeight: 600 }">{{ __('message.log_in') }}</div>
                                <div class="text-center mt-3" :style="{ fontSize: '14px', color: MUTED }">{{ __('message.or_continue_with') }}</div>
                            </div>
                        </div>
                    </div>

                    <!-- Home page: header, banner (brand colour fading darker, or the image under a dark tint), the three cards -->
                    <div v-else class="flex-grow-1" style="background: #f3f4f6; padding-bottom: 24px" data-view="home">
                        <div class="d-flex align-items-center bg-white border-bottom" :style="{ height: '64px', padding: mobile ? '0 16px' : '0 96px', gap: '28px' }">
                            <img :src="images.clientLogo" alt="" style="height: 44px; max-width: 150px; object-fit: contain">
                            <span v-if="!mobile">{{ __('message.store') }}</span>
                            <span class="ms-auto rounded-2 text-white" :style="{ background: '#13304d', padding: '8px 18px', fontSize: '15px' }">{{ __('message.start_free_trial') }}</span>
                            <span v-if="!mobile">{{ __('message.log_in') }}</span>
                        </div>
                        <template v-if="home.show">
                            <div class="text-center text-white" :style="{ ...heroStyle, padding: mobile ? '48px 20px 90px' : '72px 20px 110px' }">
                                <div class="mx-auto" :style="{ maxWidth: '24ch', fontSize: mobile ? '30px' : '48px', fontWeight: 700, lineHeight: 1.15 }">{{ home.title || __('message.home_title') }}</div>
                                <div class="mx-auto mt-3" style="max-width: 48ch; font-size: 17px">{{ home.subtitle || __('message.home_subtitle') }}</div>
                            </div>
                            <!-- Equal columns whatever the text: a long word wraps instead of widening its card -->
                            <div class="d-grid mx-auto" :style="{ gridTemplateColumns: mobile ? '1fr' : `repeat(${shownCards.length}, minmax(0, 1fr))`, gap: '20px', maxWidth: '1140px', padding: '0 16px', marginTop: '-56px' }">
                                <div v-for="c in shownCards" :key="c.key" class="bg-white border rounded-3 d-flex shadow-sm" style="padding: 24px; gap: 16px; min-width: 0; overflow-wrap: anywhere">
                                    <span class="rounded-2 flex-shrink-0 d-flex align-items-center justify-content-center" :style="{ width: '48px', height: '48px', background: c.bg, color: c.fg, fontSize: '20px' }">
                                        <i :class="home[c.key + '_icon'] || c.icon" aria-hidden="true"></i>
                                    </span>
                                    <span>
                                        <span class="d-block" style="font-size: 18px; font-weight: 700">{{ home[c.key + '_title'] || __('message.home_' + c.key + '_title') }}</span>
                                        <span class="d-block" :style="{ color: MUTED }">{{ home[c.key + '_text'] || __('message.home_' + c.key + '_text') }}</span>
                                    </span>
                                </div>
                            </div>
                        </template>
                        <div v-else class="text-center" :style="{ padding: '120px 40px', fontSize: '20px', color: MUTED }">{{ __('message.portal_preview_home_off') }}</div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue'
import { __ } from '@/plugins/i18n'

const props = defineProps({
    view:   { type: String, required: true },   // 'login' | 'home'
    mobile: { type: Boolean, default: false },
    brand:  { type: Object, required: true },   // the portal's title and brand colour
    login:  { type: Object, required: true },
    home:   { type: Object, required: true },
    images: { type: Object, required: true },   // { favicon, clientLogo, banner, homeBg } urls
})

const INK = '#0f2a44'
const MUTED = '#5b6b80'
const FIELD = { height: '42px', border: '1px solid #cfd8e3', borderRadius: '8px' }
const CARDS = [
    { key: 'plans',   bg: '#e3f0fb', fg: '#2b7bb9', icon: 'fas fa-tags' },
    { key: 'quote',   bg: '#e6f6ee', fg: '#198754', icon: 'fas fa-handshake' },
    { key: 'account', bg: '#fdf3dc', fg: '#b7791f', icon: 'fas fa-user-lock' },
]
const DEFAULT_COLOUR = '#3da6d7'
const shownCards = computed(() => CARDS.filter(c => props.home[c.key + '_show'] !== false))

const colour = computed(() => (/^#[0-9a-fA-F]{6}$/.test(props.brand.client_brand_color) ? props.brand.client_brand_color : DEFAULT_COLOUR))
// Dark text on light brand colours, white on dark ones (perceived brightness)
const onColour = computed(() => {
    const [r, g, b] = colour.value.slice(1).match(/../g).map(x => Number.parseInt(x, 16))
    return 0.21 * r + 0.72 * g + 0.07 * b > 160 ? INK : '#fff'
})
const tint = computed(() => `color-mix(in srgb, ${colour.value} 9%, #fff)`)
const heroStyle = computed(() => props.images.homeBg
    ? { backgroundImage: `linear-gradient(rgba(0, 0, 0, .45), rgba(0, 0, 0, .45)), url(${props.images.homeBg})`, backgroundSize: 'cover', backgroundPosition: 'center' }
    : { backgroundImage: `linear-gradient(${colour.value}, color-mix(in srgb, ${colour.value} 77%, #000))` })

// Real page size, and how much it is shrunk to fit the card
const pageWidth = computed(() => (props.mobile ? 390 : 1280))
// At least the usual page height; taller when the content needs it (long card text), so nothing is cut off
const minHeight = computed(() => ({ login: props.mobile ? 640 : 680, home: props.mobile ? 780 : 520 })[props.view])
const page = ref(null)
const contentHeight = ref(0)
const pageHeight = computed(() => Math.max(minHeight.value, contentHeight.value))
const stage = ref(null)
const stageWidth = ref(600)
const frameWidth = computed(() => (props.mobile ? 300 : stageWidth.value))
const scale = computed(() => Math.min(1, (frameWidth.value - 2) / pageWidth.value)) // 2 = the frame's border
let observer, pageObserver
onMounted(() => {
    // the card's inner width minus its padding
    if (typeof ResizeObserver === 'undefined') return
    observer = new ResizeObserver(([entry]) => { stageWidth.value = Math.max(240, entry.contentRect.width) })
    if (stage.value) observer.observe(stage.value)
    pageObserver = new ResizeObserver(([entry]) => { contentHeight.value = entry.target.offsetHeight })
    if (page.value) pageObserver.observe(page.value)
})
onBeforeUnmount(() => { observer?.disconnect(); pageObserver?.disconnect() })
</script>
