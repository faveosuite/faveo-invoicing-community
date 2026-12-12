<template>
    <!-- The one language switcher: the site header and the sign-in pages both use it -->
    <div v-if="languages.length" class="dropdown lang-switcher" :class="{ 'header-nav-feature d-inline-flex m-0 p-0': inHeader }">
        <button type="button" class="d-flex align-items-center lang-btn"
                :class="{ 'header-nav-features-toggle text-decoration-none navbar-feature-toggle': inHeader }"
                data-bs-toggle="dropdown" :data-bs-display="inHeader ? 'static' : undefined" aria-expanded="false"
                :aria-label="__('message.change_language_current', { locale: currentLocale })">
            <span :class="`fi fi-${flagCodeFor(currentLocale)}`" aria-hidden="true"></span>
            <span class="lang-code">{{ currentLocale.toUpperCase() }}</span>
            <i class="fas fa-chevron-down lang-caret" aria-hidden="true"></i>
        </button>
        <div class="dropdown-menu dropdown-menu-end lang-dropdown" :class="{ 'header-nav-features-dropdown': inHeader }">
            <ul class="list-unstyled m-0">
                <li v-for="lang in languages" :key="lang.locale">
                    <button type="button" class="lang-item" :class="{ active: isCurrent(lang) }"
                            :aria-current="isCurrent(lang) ? 'true' : undefined" @click="selectLang(lang)">
                        <span :class="`fi fi-${flagCodeFor(lang.locale)}`" aria-hidden="true"></span>
                        <span class="flex-grow-1 text-truncate">{{ lang.name }}<template v-if="lang.translation"> (<span translate="no" :lang="lang.locale">{{ lang.translation }}</span>)</template></span>
                    </button>
                </li>
            </ul>
        </div>
    </div>
</template>

<script setup>
import { useLanguages } from '../../composables/useLanguages.js'

// inHeader: inside the site header, which drives its dropdowns with Porto's header classes
defineProps({ inHeader: { type: Boolean, default: false } })

const { currentLocale, languages, isCurrent, selectLang, flagCodeFor } = useLanguages()
</script>

<style scoped>
/* Button: the header's 40px outlined control, the same on the sign-in pages */
.lang-btn {
    display: inline-flex; align-items: center; justify-content: center; gap: .5rem;
    height: 40px; min-height: 40px; padding: 0 .75rem !important;
    border: 1px solid var(--c-line-strong) !important; border-radius: var(--c-btn-radius) !important;
    background: var(--c-surface, #fff); color: var(--c-ink);
    font-size: .875rem; font-weight: 600; line-height: 1.25; text-decoration: none;
    transition: background-color .15s, color .15s;
}
.lang-btn:hover, .lang-btn[aria-expanded="true"] { background: var(--c-bg) !important; color: var(--c-brand) !important; }
.lang-btn:focus-visible { outline: 2px solid var(--c-primary) !important; outline-offset: 2px; }
.lang-code { font-size: 13px; font-weight: 600; letter-spacing: .03em; }
.lang-caret { font-size: .7rem; color: var(--c-subtle); }

/* List: compact rows, flag + "Name (native)", the current one tinted in brand, scrolls past ~26rem */
.lang-dropdown { width: max-content; min-width: 11rem; max-width: calc(100vw - 1.5rem); max-height: 26rem; overflow-y: auto; padding: .375rem; border-radius: var(--c-radius-lg); }
.lang-item {
    display: flex; align-items: center; gap: .625rem; width: 100%; margin: 0; padding: .5rem .625rem;
    border: 0; border-radius: var(--c-btn-radius); background: transparent;
    color: var(--c-text); font-size: 13.5px; text-align: start; white-space: nowrap;
}
.lang-item:hover { background-color: var(--c-bg); color: var(--c-brand); }
.lang-item.active { background-color: color-mix(in srgb, var(--c-brand) 10%, #fff); color: var(--c-brand); font-weight: 500; }
.lang-item:focus-visible { outline: 2px solid var(--c-primary); outline-offset: -2px; }
.lang-dropdown .fi { flex-shrink: 0; width: 16px; height: 11px; line-height: 11px; background-size: cover; border-radius: 1px; }
.lang-dropdown::-webkit-scrollbar { width: 6px; }
.lang-dropdown::-webkit-scrollbar-thumb { background: var(--c-line-strong); border-radius: 10px; }
</style>
