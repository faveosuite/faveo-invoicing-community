<template>
    <div class="home-page">
        <!-- Hero: what this site is for -->
        <section class="home-hero">
            <div class="container home-hero-inner">
                <h1 class="home-hero-title">{{ __('message.home_title') }}</h1>
                <p class="home-hero-text">{{ __('message.home_subtitle') }}</p>
            </div>
        </section>

        <!-- The three things a visitor comes here to do -->
        <section class="container home-cards" :class="{ 'is-two': !canTry }">
            <RouterLink to="/store" class="home-card">
                <span class="home-card-icon tone-blue" aria-hidden="true"><i class="fas fa-tags"></i></span>
                <span>
                    <strong class="home-card-title">{{ __('message.home_plans_title') }}</strong>
                    <span class="home-card-text">{{ __('message.home_plans_text') }}</span>
                </span>
            </RouterLink>

            <button v-if="canTry" type="button" class="home-card" @click="openTry">
                <span class="home-card-icon tone-violet" aria-hidden="true"><i class="fas fa-rocket"></i></span>
                <span>
                    <strong class="home-card-title">{{ __('message.home_try_title') }}</strong>
                    <span class="home-card-text">{{ cloudEnabled ? __('message.home_try_text') : __('message.home_try_demo_text') }}</span>
                </span>
            </button>

            <RouterLink to="/login" class="home-card">
                <span class="home-card-icon tone-amber" aria-hidden="true"><i class="fas fa-user-lock"></i></span>
                <span>
                    <strong class="home-card-title">{{ __('message.home_account_title') }}</strong>
                    <span class="home-card-text">{{ __('message.home_account_text') }}</span>
                </span>
            </RouterLink>
        </section>

        <CloudTrialModal :show="showTrial" @close="showTrial = false" />
        <BookDemoModal :show="showDemo" @close="showDemo = false" />
    </div>
</template>

<script setup>
import { ref } from 'vue'
import { RouterLink } from 'vue-router'
import { __ } from '@/plugins/i18n'
import CloudTrialModal from '@/themes/porto/components/store/CloudTrialModal.vue'
import BookDemoModal from '@/themes/porto/components/store/BookDemoModal.vue'

const el           = document.getElementById('app-client')
const cloudEnabled = el?.dataset?.cloud === 'true'
const demoEnabled  = el?.dataset?.demo === 'true'
const canTry       = cloudEnabled || demoEnabled

const showTrial = ref(false)
const showDemo  = ref(false)

// Free trial when cloud is on, otherwise the demo form.
const openTry = () => { cloudEnabled ? (showTrial.value = true) : (showDemo.value = true) }

</script>

<style scoped>
.home-page {
    --home-accent: var(--c-primary);
    background: var(--c-page);
    padding-bottom: 4rem;
}

.home-hero {
    position: relative;
    overflow: hidden;
    color: #fff;
    background:
        radial-gradient(circle at 1px 1px, rgba(255, 255, 255, .18) 1px, transparent 0) 0 0 / 22px 22px,
        linear-gradient(160deg, var(--home-accent), color-mix(in srgb, var(--home-accent) 70%, #000));
}

.home-hero-inner {
    padding: 4.5rem 1rem 7rem;
    text-align: center;
}

.home-hero-title {
    margin: 0 auto .75rem;
    max-width: 24ch;
    text-wrap: balance;
    color: #fff;
    font-size: clamp(1.9rem, 4.2vw, 3.1rem);
    font-weight: 700;
    line-height: 1.15;
    letter-spacing: -.02em;
}

.home-hero-text {
    margin: 0 auto;
    max-width: 48ch;
    text-wrap: balance;
    color: rgba(255, 255, 255, .88);
    font-size: 1.0625rem;
}

/* Cards overlap the bottom of the hero */
.home-cards {
    position: relative;
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 1.25rem;
    margin-top: -3.5rem;
}

.home-cards.is-two { grid-template-columns: repeat(2, minmax(0, 1fr)); max-width: 880px; }

.home-card {
    display: flex;
    align-items: flex-start;
    gap: 1rem;
    width: 100%;
    padding: 1.5rem;
    border: 1px solid var(--c-line);
    border-radius: var(--c-radius);
    background: #fff;
    box-shadow: var(--c-shadow-sm);
    color: inherit;
    text-align: left;
    text-decoration: none !important;
    transition: border-color .15s ease, box-shadow .15s ease;
}

.home-card:hover,
.home-card:focus-visible {
    border-color: color-mix(in srgb, var(--home-accent) 45%, #fff);
    box-shadow: var(--c-shadow);
}

.home-card:focus-visible { outline: 2px solid var(--home-accent); outline-offset: 2px; }

.home-card-icon {
    display: inline-flex;
    flex-shrink: 0;
    align-items: center;
    justify-content: center;
    width: 48px;
    height: 48px;
    border-radius: var(--c-radius);
    font-size: 1.15rem;
}

.tone-blue   { background: var(--c-primary-soft); color: var(--c-primary); }
.tone-violet { background: var(--c-info-soft); color: var(--c-info); }
.tone-amber  { background: var(--c-warning-soft); color: var(--c-warning); }

.home-card-title {
    display: block;
    margin-bottom: .3rem;
    color: var(--c-ink);
    font-size: 1.125rem;
    font-weight: 700;
}

.home-card-text {
    display: block;
    color: var(--c-muted);
    font-size: .9375rem;
    line-height: 1.5;
}

@media (max-width: 991.98px) {
    .home-cards,
    .home-cards.is-two { grid-template-columns: 1fr; max-width: 560px; }
}

@media (max-width: 575.98px) {
    .home-hero-inner { padding: 3rem 1rem 5.5rem; }
}

@media (prefers-reduced-motion: reduce) {
    .home-card { transition: none; }
}
</style>
