<template>
    <div class="pb-16">
        <!-- Hero: what this site is for, edge to edge (it pulls up over the page's top padding) -->
        <section class="client-hero relative -mt-8 overflow-hidden px-4 pt-16 pb-24 text-center text-white sm:pt-[4.5rem] sm:pb-28">
            <div class="client-hero-art" aria-hidden="true"><span class="client-hero-ring"></span><span class="client-hero-bar"></span></div>
            <h1 class="relative m-0 mx-auto mb-3 max-w-[24ch] text-[clamp(1.9rem,4.2vw,3.1rem)] leading-tight font-bold text-balance text-white">{{ __('message.home_title') }}</h1>
            <p class="relative m-0 mx-auto max-w-[48ch] text-[17px] text-balance text-white">{{ __('message.home_subtitle') }}</p>
        </section>

        <!-- The three things a visitor comes here to do; the cards overlap the bottom of the hero -->
        <section class="relative mx-auto -mt-14 grid max-w-[560px] gap-5 px-4 lg:max-w-[1140px]" :class="canTry ? 'lg:grid-cols-3' : 'lg:max-w-[880px] lg:grid-cols-2'">
            <component :is="card.to ? RouterLink : 'button'" v-for="card in cards" :key="card.key" v-bind="card.to ? { to: card.to } : { type: 'button' }"
                       class="client-panel-card flex w-full cursor-pointer items-start gap-4 text-start text-inherit no-underline shadow-sm transition-[border-color,box-shadow] hover:border-portal-header hover:shadow-md focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-portal-header motion-reduce:transition-none"
                       @click="card.onClick?.()">
                <span class="flex size-12 shrink-0 items-center justify-center rounded-lg text-lg" :class="card.tone" aria-hidden="true"><mat-icon :icon="card.icon" /></span>
                <span>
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
import { useOffers } from '@/themes/client/composables/useNavigation.js'

const { showTrial, showDemo, cloudEnabled, demoEnabled } = useOffers()
const canTry = cloudEnabled || demoEnabled

const cards = [
    { key: 'plans', to: '/store', icon: 'fas fa-tags', tone: 'bg-brand-soft text-portal-header',
      title: __('message.home_plans_title'), text: __('message.home_plans_text') },
    // Free trial when cloud is on, otherwise the demo form; both modals are rendered once by the layout
    ...(canTry ? [{ key: 'try', icon: 'fas fa-rocket', tone: 'bg-state-ok-bg text-state-ok',
      title: __('message.home_try_title'), text: cloudEnabled ? __('message.home_try_text') : __('message.home_try_demo_text'),
      onClick: () => { cloudEnabled ? (showTrial.value = true) : (showDemo.value = true) } }] : []),
    { key: 'account', to: '/login', icon: 'fas fa-user-lock', tone: 'bg-state-warn-bg text-state-warn',
      title: __('message.home_account_title'), text: __('message.home_account_text') },
]
</script>
