<template>
    <div class="pb-16">
        <!-- Hero: what this site is for, edge to edge (it pulls up over the page's top padding) -->
        <!-- Title, subtitle and image come from Portal branding; empty = the defaults below and the built-in art -->
        <section class="client-hero relative -mt-8 overflow-hidden bg-cover bg-center px-4 pt-16 pb-24 text-center text-white sm:pt-[4.5rem] sm:pb-28"
                 :style="home.image ? { backgroundImage: `linear-gradient(rgba(0, 0, 0, .45), rgba(0, 0, 0, .45)), url(${home.image})` } : null">
            <div v-if="!home.image" class="client-hero-art" aria-hidden="true"><span class="client-hero-ring"></span><span class="client-hero-bar"></span></div>
            <h1 class="relative m-0 mx-auto mb-3 max-w-[24ch] text-[clamp(1.9rem,4.2vw,3.1rem)] leading-tight font-bold text-balance text-white">{{ home.title || __('message.home_title') }}</h1>
            <p class="relative m-0 mx-auto max-w-[48ch] text-[17px] text-balance text-white">{{ home.subtitle || __('message.home_subtitle') }}</p>
        </section>

        <!-- The three things a visitor comes here to do; the cards overlap the bottom of the hero -->
        <section v-if="cards.length" class="relative mx-auto -mt-14 grid max-w-[560px] gap-5 px-4 lg:max-w-[1140px]" :class="GRID[cards.length]">
            <!-- An outside address opens as a plain link, a page on this site through the router, the trial/demo card as a button -->
            <component :is="card.href ? 'a' : card.to ? RouterLink : 'button'" v-for="card in cards" :key="card.key"
                       v-bind="card.href ? { href: card.href } : card.to ? { to: card.to } : { type: 'button' }"
                       class="client-panel-card flex w-full cursor-pointer items-start gap-4 text-start text-inherit no-underline shadow-sm transition-[border-color,box-shadow] hover:border-portal-header hover:shadow-md focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-portal-header motion-reduce:transition-none"
                       @click="card.onClick?.()">
                <span class="flex size-12 shrink-0 items-center justify-center rounded-lg text-lg" :class="card.tone" aria-hidden="true"><mat-icon :icon="card.icon" /></span>
                <span class="min-w-0 [overflow-wrap:anywhere]">
                    <strong class="mb-1 block text-lg font-bold text-ink-1">{{ card.title }}</strong>
                    <span class="block text-[16px] leading-normal text-ink-3">{{ card.text }}</span>
                </span>
            </component>
        </section>
    </div>
</template>

<script setup>
import { RouterLink } from 'vue-router'
import { __ } from '@/plugins/i18n'

// Home page settings from Portal branding, rendered into the page by the server
let home = { title: '', subtitle: '', image: null }  // plus <card>_title, <card>_text, <card>_show
try {
    home = { ...home, ...JSON.parse(document.getElementById('app-client')?.dataset?.homePage || '{}') }
} catch { /* keep defaults */ }
const GRID = { 1: 'lg:max-w-[440px]', 2: 'lg:max-w-[880px] lg:grid-cols-2', 3: 'lg:grid-cols-3' }

// Card words, link, icon and on/off come from Portal branding; empty = the default
// A link set in Portal branding replaces the card's default page (the store, the contact page, login)
function card(key, rest, defaults) {
    const url = home[key + '_url']
    let action = rest
    if (url) action = /^https?:\/\//i.test(url) ? { href: url } : { to: url }
    return { ...rest, to: undefined, ...action, key, icon: home[key + '_icon'] || rest.icon,
             title: home[key + '_title'] || defaults.title, text: home[key + '_text'] || defaults.text }
}
const cards = [
    card('plans', { to: '/store', icon: 'fas fa-tags', tone: 'bg-brand-soft text-portal-header' },
        { title: __('message.home_plans_title'), text: __('message.home_plans_text') }),
    // Free trial when a product offers one, otherwise the demo form; both modals are rendered once by the layout
    // Bigger buyers who want a person: a tailored price through the contact page (the free trial stays in the header)
    card('quote', { to: '/contact-us', icon: 'fas fa-handshake', tone: 'bg-state-ok-bg text-state-ok' },
        { title: __('message.home_quote_title'), text: __('message.home_quote_text') }),
    card('account', { to: '/login', icon: 'fas fa-user-lock', tone: 'bg-state-warn-bg text-state-warn' },
        { title: __('message.home_account_title'), text: __('message.home_account_text') }),
].filter(c => home[c.key + '_show'] !== false)
</script>
