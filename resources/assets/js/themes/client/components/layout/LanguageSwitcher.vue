<template>
    <!-- Language picker: flag + locale code, or `plain` (flag + name, the strip's colour) for the utility strip.
         The list shows "Name (native)". -->
    <div v-if="languages.length" ref="wrap" class="relative shrink-0">
        <button type="button" :class="plain ? 'lang-plain' : 'lang-btn'" :aria-expanded="open ? 'true' : 'false'"
                :aria-label="__('message.change_language_current', { locale: currentLocale })"
                @click="open = !open">
            <span :class="`fi fi-${flagCodeFor(currentLocale)}`" class="shrink-0" aria-hidden="true"></span>
            <span v-if="plain">{{ currentName }}</span>
            <span v-else class="text-[13px] font-semibold uppercase">{{ currentLocale }}</span>
            <mat-icon icon="fa-solid fa-chevron-down" class="text-[10px]" :class="plain ? 'text-ink-3' : 'hidden text-ink-3 sm:inline'" />
        </button>
        <ul v-if="open"
            class="client-dropdown pretty-scroll end-0 max-h-[26rem] overflow-y-auto">
            <li v-for="item in languages" :key="item.locale">
                <button type="button" class="client-dropdown-item"
                        :aria-current="isCurrent(item) ? 'true' : undefined" @click="selectLang(item)">
                    <span :class="`fi fi-${flagCodeFor(item.locale)}`" class="shrink-0" aria-hidden="true"></span>
                    <span class="truncate">{{ item.name }}<template v-if="item.translation"> (<span translate="no" :lang="item.locale">{{ item.translation }}</span>)</template></span>
                </button>
            </li>
        </ul>
    </div>
</template>

<script setup>
import { useLanguages, flagCodeFor } from '@/themes/client/composables/useLanguages.js'
import { computed } from 'vue'
import { useMenu } from '../../composables/useMenu.js'

defineProps({ plain: { type: Boolean, default: false } })

const { currentLocale, languages, isCurrent, selectLang } = useLanguages()
const { open, wrap } = useMenu()
const currentName = computed(() => languages.value.find(isCurrent)?.name ?? currentLocale.value)
</script>

<style scoped>
.lang-btn {
    display: flex; align-items: center; gap: .375rem; height: 2.5rem; padding-inline: .5rem;
    border: 0; border-radius: 6px; background: transparent; color: var(--color-ink-2); cursor: pointer;
}
.lang-btn:hover { background: var(--color-hover); color: var(--color-ink-1); }
.lang-plain { display: flex; align-items: center; gap: .5rem; padding: 0; border: 0; background: transparent; color: inherit; font: inherit; cursor: pointer; }
.lang-plain:hover { color: var(--color-portal-header); }
.lang-plain .fi { width: 16px; height: 11px; line-height: 11px; }
.fi { width: 18px; height: 13px; line-height: 13px; background-size: cover; border-radius: 1px; }
.pretty-scroll::-webkit-scrollbar { width: 6px; }
.pretty-scroll::-webkit-scrollbar-thumb { background: var(--color-rule); border-radius: 10px; }
</style>
