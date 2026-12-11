<template>
    <!-- Account settings: a full-width page (no account menu) with one card and a tab
         per section. Each tab is its own route, so old links still open the right one. -->
    <div class="order-page profile-page">
        <header class="profile-head">
            <h1 class="profile-title">{{ __('message.my_profile') }}</h1>
            <p class="profile-lede">{{ __('message.profile_page_description') }}</p>
        </header>
        <section class="order-panel">
            <ListTabs :tabs="tabs" :active="active" :label="__('message.my_profile')" />
            <div class="profile-body">
                <RouterView />
            </div>
        </section>
    </div>
</template>

<script setup>
import { computed } from 'vue'
import { RouterView, useRoute } from 'vue-router'
import { __ } from '@/plugins/i18n'
import ListTabs from '@/pages/client/components/ListTabs.vue'

const route  = useRoute()

const tabs = computed(() => [
    { id: '/my-profile', to: '/my-profile', label: __('message.profile_information') },
    { id: '/my-profile/change-password', to: '/my-profile/change-password', label: __('message.change_password') },
    { id: '/my-profile/2fa', to: '/my-profile/2fa', label: __('message.two_step_verification') },
])
const active = computed(() => route.path.replace(/\/$/, ''))
</script>
