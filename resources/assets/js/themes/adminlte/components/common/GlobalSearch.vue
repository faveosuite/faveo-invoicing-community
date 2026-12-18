<template>
    <div class="global-search position-relative" :class="{ 'is-open': mobileOpen }" data-test="global-search">
        <!-- Phones: an icon opens the box -->
        <button type="button" class="nav-link btn btn-link d-md-none" :aria-label="__('organizations.search_label')" :aria-expanded="mobileOpen ? 'true' : 'false'" data-test="global-search-toggle" @click="toggleMobile">
            <i class="fas fa-search" aria-hidden="true"></i>
        </button>

        <form class="global-search-form" :class="{ 'd-none d-md-block': !mobileOpen }" role="search" :aria-label="__('organizations.search_label')" @submit.prevent="openActive">
            <div class="input-group input-group-sm">
                <span class="input-group-text bg-body"><i class="fas fa-search text-muted" aria-hidden="true"></i></span>
                <input
                    ref="inputRef"
                    v-model="query"
                    type="search"
                    class="form-control"
                    role="combobox"
                    autocomplete="off"
                    :placeholder="__('organizations.search_everything')"
                    :aria-label="__('organizations.search_label')"
                    aria-autocomplete="list"
                    :aria-expanded="showList ? 'true' : 'false'"
                    aria-controls="global-search-results"
                    :aria-activedescendant="showList && active >= 0 ? `global-search-option-${active}` : undefined"
                    data-test="global-search-input"
                    @input="onInput"
                    @keydown.down.prevent="move(1)"
                    @keydown.up.prevent="move(-1)"
                    @keydown.esc="close"
                    @focus="open = query.trim().length >= MIN"
                    @blur="onBlur"
                >
            </div>
        </form>

        <div v-show="showList" class="dropdown-menu show global-search-menu shadow" data-test="global-search-menu">
            <div v-if="loading" class="px-3 py-2 text-muted small">…</div>
            <ul v-else-if="results.length" id="global-search-results" class="list-unstyled mb-0" role="listbox" :aria-label="__('organizations.search_label')">
                <li
                    v-for="(item, i) in results"
                    :id="`global-search-option-${i}`"
                    :key="`${item.type}-${item.id}`"
                    role="option"
                    :aria-selected="i === active ? 'true' : 'false'"
                    class="dropdown-item d-flex align-items-center gap-2"
                    :class="{ active: i === active }"
                    :data-test="`global-search-result-${item.type}-${item.id}`"
                    @mousedown.prevent="go(item)"
                    @mouseenter="active = i"
                >
                    <i :class="iconFor(item.type)" class="fa-fw" aria-hidden="true"></i>
                    <span class="text-truncate">{{ item.label }}</span>
                    <!-- A suspended client opens the suspended list, not a profile: say so before Enter. -->
                    <span v-if="item.suspended" class="badge text-bg-warning ms-auto flex-shrink-0" data-test="global-search-suspended">{{ __('organizations.result_suspended') }}</span>
                    <span class="badge text-bg-light border flex-shrink-0" :class="{ 'ms-auto': !item.suspended }">{{ typeLabel(item.type) }}</span>
                </li>
            </ul>
            <div v-else id="global-search-results" class="px-3 py-2 text-muted small" data-test="global-search-empty">
                {{ searched ? __('organizations.search_no_results', { q: searched }) : __('organizations.search_hint') }}
            </div>
        </div>
        <!-- Always in the page so screen readers hear each change: how many results, or none. -->
        <div class="visually-hidden" role="status" aria-live="polite" aria-atomic="true" data-test="global-search-announce">{{ announcement }}</div>
    </div>
</template>

<script setup>
import { computed, nextTick, ref } from 'vue'
import { useRouter } from 'vue-router'
import { debounce } from 'lodash'
import http from '@/plugins/axios'

/**
 * The admin "find anything" box: clients, organisations (by name or domain), orders, invoices and
 * licences. Arrow keys move through the results, Enter opens one, Escape closes the list.
 */
const MIN = 2
const ICONS = {
    client: 'fas fa-user',
    organization: 'fas fa-building',
    order: 'fas fa-shopping-cart',
    licence: 'fas fa-key',
    invoice: 'fas fa-file-invoice',
}

const router = useRouter()
const inputRef = ref(null)
const query = ref('')
const results = ref([])
const searched = ref('')
const loading = ref(false)
const open = ref(false)
const active = ref(-1)
const mobileOpen = ref(false)
let seq = 0

const showList = computed(() => open.value && query.value.trim().length >= MIN)

const announcement = computed(() => {
    if (!showList.value || loading.value) return ''
    const count = results.value.length
    if (count === 1) return __('organizations.search_results_one')
    if (count > 1) return __('organizations.search_results_many', { count })
    return searched.value ? __('organizations.search_no_results', { q: searched.value }) : __('organizations.search_hint')
})

function iconFor(type) {
    return ICONS[type] ?? 'fas fa-circle'
}

function typeLabel(type) {
    const key = `organizations.result_types.${type}`
    const label = __(key)
    return label === key ? type : label
}

const search = debounce(async (q) => {
    const mine = ++seq
    try {
        const res = await http.get('/admin-search', { params: { q } })
        if (mine !== seq) return
        results.value = res.data?.data?.results ?? []
        searched.value = q
        active.value = results.value.length ? 0 : -1
    } catch {
        if (mine !== seq) return
        results.value = []
        searched.value = q
    } finally {
        if (mine === seq) loading.value = false
    }
}, 250)

function onInput() {
    const q = query.value.trim()
    open.value = q.length >= MIN
    if (q.length < MIN) {
        results.value = []
        searched.value = ''
        return
    }
    loading.value = true
    search(q)
}

function move(step) {
    if (!showList.value || !results.value.length) return
    active.value = (active.value + step + results.value.length) % results.value.length
}

function go(item) {
    if (!item?.path) return
    router.push(item.path)
    close()
    query.value = ''
    results.value = []
    searched.value = ''
    mobileOpen.value = false
}

function openActive() {
    if (active.value >= 0) go(results.value[active.value])
}

function close() {
    open.value = false
    active.value = -1
}

function onBlur() {
    // Let a click on a result land before the list closes.
    setTimeout(close, 150)
}

function toggleMobile() {
    mobileOpen.value = !mobileOpen.value
    if (mobileOpen.value) nextTick(() => inputRef.value?.focus())
}

defineExpose({ query, results, active, announcement, go, onInput, move, openActive })
</script>

<style scoped>
.global-search-form {
    width: 22rem;
    max-width: 40vw;
    padding: 0.35rem 0;
}
.global-search-menu {
    position: absolute;
    top: 100%;
    left: 0;
    width: 28rem;
    max-width: calc(100vw - 2rem);
    max-height: 60vh;
    overflow-y: auto;
    z-index: 1060;
}
.global-search-menu .dropdown-item {
    cursor: pointer;
    white-space: normal;
}
@media (max-width: 767.98px) {
    .global-search.is-open {
        position: static !important;
    }
    .global-search.is-open .global-search-form {
        position: absolute;
        left: 0;
        right: 0;
        top: 100%;
        width: auto;
        max-width: none;
        padding: 0.5rem 1rem;
        background: var(--bs-body-bg);
        border-bottom: 1px solid var(--bs-border-color);
        z-index: 1061;
    }
    .global-search.is-open .global-search-menu {
        left: 1rem;
        right: 1rem;
        width: auto;
        top: calc(100% + 3rem);
    }
}
</style>
