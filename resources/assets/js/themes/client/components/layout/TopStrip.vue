<template>
    <!-- Utility strip above the header (lg+; hidden once the page scrolls): contact details on the left,
         the demo link (when the main button is the free trial) and the language on the right. -->
    <div class="hidden border-0 border-b border-solid border-rule-soft bg-page text-[13px] text-ink-2 lg:block">
        <div class="client-container flex h-10 items-center gap-5">
            <a v-if="phone" :href="`tel:${phoneCode ? '+' + phoneCode : ''}${phone}`" class="strip-link">
                <mat-icon icon="fa-solid fa-phone" class="text-[11px] opacity-60" />{{ phoneCode ? `+${phoneCode} ` : '' }}{{ phone }}
            </a>
            <a v-if="companyEmail" :href="`mailto:${companyEmail}`" class="strip-link min-w-0">
                <mat-icon icon="fa-solid fa-envelope" class="text-[11px] opacity-60" /><span class="truncate">{{ companyEmail }}</span>
            </a>

            <div class="ms-auto flex items-center gap-5">
                <button v-if="demo" type="button" class="strip-link cursor-pointer border-0 bg-transparent p-0 font-[inherit] font-medium text-ink-1" @click="demo.action">
                    <mat-icon :icon="demo.icon" class="text-[16px] text-portal-header" />{{ demo.label }}
                </button>
                <LanguageSwitcher plain />
            </div>
        </div>
    </div>
</template>

<script setup>
import { siteData } from '../../composables/siteData.js'
import LanguageSwitcher from './LanguageSwitcher.vue'

defineProps({ demo: { type: Object, default: null } })   // the demo entry, when it is not already the main button

const { phone, phoneCode, companyEmail } = siteData
</script>

<style scoped>
.strip-link { display: inline-flex; align-items: center; gap: .5rem; color: inherit; text-decoration: none; white-space: nowrap; }
.strip-link:hover { color: var(--color-portal-header); }
</style>
