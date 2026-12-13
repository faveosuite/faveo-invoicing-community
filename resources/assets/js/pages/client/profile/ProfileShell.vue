<template>
    <!-- Account settings: one card with a tab per section. Each tab is its own route,
         so old links still open the right one. -->
    <div class="flex flex-1 flex-col">
        <PageHeader :title="__('message.account_settings')" :subtitle="__('message.profile_page_description')" />
        <div class="flex min-w-0 flex-1 flex-col overflow-hidden rounded-lg border border-solid border-rule-soft bg-surface">
            <!-- tabs across the card's full width (same header as the order and invoice lists) -->
            <div class="shrink-0 border-0 border-b border-solid border-rule-soft px-6 pt-4">
                <ListTabs class="!border-0" :tabs="tabs" :active="active" :label="__('message.account_settings')" />
            </div>
            <!-- the sections fill the card, starting on the tabs' left edge (24px) -->
            <div class="flex w-full flex-1 flex-col p-6 lg:py-8">
                <RouterView />
            </div>
        </div>
    </div>
</template>

<script setup>
import { computed } from 'vue'
import PageHeader from '@/pages/client/components/PageHeader.vue'
import { RouterView } from 'vue-router'
import ListTabs from '@/pages/client/components/ListTabs.vue'
import { useNavigation } from '@/themes/client/composables/useNavigation.js'

// Same links as the account menus
const { profileLinks } = useNavigation()
const tabs = profileLinks.map(l => ({ id: l.key, to: l.link.to, label: l.label }))
const active = computed(() => profileLinks.find(l => l.active())?.key ?? '')
</script>
