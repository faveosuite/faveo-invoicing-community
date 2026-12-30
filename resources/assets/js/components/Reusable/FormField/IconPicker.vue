<template>
    <!-- Pick a Font Awesome icon. Value = the icon's class ("fas fa-star"); '' = the default icon.
         A select-style field opening a panel: search, style filter, icon grid, name of the icon under the pointer. -->
    <FormFieldTemplate :label="label" :name="name" :hint="hint" :error="error" :classname="classname" :inputId="id">
        <button :id="id" ref="field" type="button" class="form-select text-start d-flex align-items-center gap-2" :disabled="disabled"
                aria-haspopup="dialog" :aria-expanded="open" :aria-describedby="error ? id + '-error' : undefined" @click="open ? close() : show()">
            <i :class="value || defaultIcon" class="fa-fw" aria-hidden="true"></i>
            <span class="text-truncate">{{ value ? nameOf(value) : __('message.default') }}</span>
        </button>

        <!-- On the page body so a card can't clip it; fixed beside the field -->
        <Teleport to="body">
            <div v-if="open" ref="panel" class="bg-white border rounded-3 shadow d-flex flex-column" role="dialog" :aria-label="label"
                 :style="{ position: 'fixed', zIndex: 1070, width: PANEL_WIDTH + 'px', ...place }" @keydown.esc.stop="close(true)">
                <div class="p-2 border-bottom">
                    <div class="input-group input-group-sm mb-2">
                        <span class="input-group-text bg-white"><i class="fas fa-magnifying-glass text-muted" aria-hidden="true"></i></span>
                        <input ref="search" v-model="query" type="search" class="form-control" :placeholder="__('message.icon_picker_search')"
                               :aria-label="__('message.icon_picker_search')">
                    </div>
                    <div class="d-flex align-items-center gap-1">
                        <button v-for="s in STYLES" :key="s.key" type="button" class="btn btn-sm py-0" :aria-pressed="style === s.key"
                                :class="style === s.key ? 'btn-primary' : 'btn-light border'" @click="style = s.key">{{ s.label }}</button>
                        <button type="button" class="btn btn-sm py-0 ms-auto text-nowrap" :class="!value ? 'btn-primary' : 'btn-light border'" :aria-pressed="!value"
                                @click="choose('')">
                            <i :class="defaultIcon" class="fa-fw me-1" aria-hidden="true"></i>{{ __('message.default') }}
                        </button>
                    </div>
                </div>

                <div class="p-2 overflow-auto" style="max-height: 260px" @scroll="onScroll">
                    <div v-if="!icons" class="text-center text-muted py-4"><i class="fas fa-spinner fa-spin" aria-hidden="true"></i></div>
                    <div v-else-if="!matches.length" class="text-center text-muted py-4 small">{{ __('message.icon_picker_none') }}</div>
                    <div v-else class="d-grid gap-1" style="grid-template-columns: repeat(8, 1fr)">
                        <button v-for="icon in matches.slice(0, limit)" :key="icon" type="button" class="btn btn-sm p-0 d-flex align-items-center justify-content-center"
                                :class="value === icon ? 'btn-primary' : 'btn-light'" style="aspect-ratio: 1" :title="nameOf(icon)" :aria-label="nameOf(icon)"
                                :aria-pressed="value === icon" @click="choose(icon)" @mouseenter="hovered = icon" @focus="hovered = icon">
                            <i :class="icon" class="fa-fw fs-6" aria-hidden="true"></i>
                        </button>
                    </div>
                </div>

                <div class="px-2 py-1 border-top small text-muted d-flex justify-content-between">
                    <span class="text-truncate">{{ hovered ? nameOf(hovered) : (value ? nameOf(value) : __('message.default')) }}</span>
                    <span v-if="icons">{{ __('message.icon_picker_count', { count: matches.length }) }}</span>
                </div>
            </div>
        </Teleport>
    </FormFieldTemplate>
</template>

<script setup>
import { ref, computed, nextTick, onBeforeUnmount } from 'vue'
import { __ } from '@/plugins/i18n'
import FormFieldTemplate from './FormFieldTemplate.vue'

const props = defineProps({
    label:       { type: String, required: true },
    name:        { type: String, required: true },
    value:       { type: String, default: '' },
    onChange:    { type: Function, required: true },          // (iconClass, name)
    defaultIcon: { type: String, default: 'fas fa-circle' },   // shown when no icon is chosen
    hint:        { type: String, default: '' },
    error:       { type: String, default: undefined },
    classname:   { type: String, default: '' },
    disabled:    { type: Boolean, default: false },
})

const PANEL_WIDTH = 340
const PAGE = 160 // icons drawn at a time; more as the grid is scrolled
const STYLES = [
    { key: 'all', label: __('message.all') },
    { key: 'fas', label: __('message.icon_picker_solid') },
    { key: 'far', label: __('message.icon_picker_regular') },
    { key: 'fab', label: __('message.icon_picker_brands') },
]

const id = computed(() => 'icon-picker-' + props.name)
const open = ref(false)
const query = ref('')
const style = ref('all')
const limit = ref(PAGE)
const hovered = ref('')
const field = ref(null)
const panel = ref(null)
const search = ref(null)
const place = ref({})

// Every free Font Awesome icon as [class, search words]; loaded the first time a picker opens
const icons = ref(null)
let words = {}
async function loadIcons() {
    if (icons.value) return
    const list = (await import('./fontawesome-icons.json')).default
    words = Object.fromEntries(list)
    // Common icons first (in their own order), then the rest A–Z, with the plain digits and letters last
    const rank = icon => {
        if (COMMON.has(icon)) return 0
        return /^fa[srb] fa-[a-z0-9]$/.test(icon) ? 2 : 1
    }
    icons.value = list.map(([icon]) => icon).sort((a, b) => rank(a) - rank(b) || (COMMON.has(a) ? COMMON_ORDER.indexOf(a) - COMMON_ORDER.indexOf(b) : 0))
}

// "fas fa-cart-shopping" → "cart shopping"
const nameOf = icon => icon.replace(/^fa[srb]? fa-/, '').replaceAll('-', ' ')
const matches = computed(() => {
    const q = query.value.trim().toLowerCase()
    return (icons.value ?? []).filter(i => (style.value === 'all' || i.startsWith(style.value + ' ')) && (!q || words[i].includes(q)))
})

// Below the field, or above it when the screen has no room below
function position() {
    const box = field.value?.getBoundingClientRect()
    if (!box) return
    const height = panel.value?.offsetHeight ?? 380
    const left = Math.max(8, Math.min(box.left, window.innerWidth - PANEL_WIDTH - 8))
    const below = window.innerHeight - box.bottom > height + 8 || box.top < height + 8
    place.value = below ? { left: left + 'px', top: box.bottom + 4 + 'px' } : { left: left + 'px', top: box.top - height - 4 + 'px' }
}
const onOutside = e => { if (!panel.value?.contains(e.target) && !field.value?.contains(e.target)) close() }
const onMove = () => position()

async function show() {
    query.value = ''
    style.value = 'all'
    limit.value = PAGE
    hovered.value = ''
    open.value = true
    document.addEventListener('mousedown', onOutside)
    window.addEventListener('scroll', onMove, true)
    window.addEventListener('resize', onMove)
    await nextTick()
    position()
    search.value?.focus()
    await loadIcons()
    await nextTick()
    position()
}
function close(refocus = false) {
    open.value = false
    document.removeEventListener('mousedown', onOutside)
    window.removeEventListener('scroll', onMove, true)
    window.removeEventListener('resize', onMove)
    if (refocus) field.value?.focus()
}
function choose(icon) {
    props.onChange(icon, props.name)
    close(true)
}
// Draw more icons as the grid nears its end
function onScroll(e) {
    const el = e.target
    if (el.scrollTop + el.clientHeight > el.scrollHeight - 60) limit.value += PAGE
}
onBeforeUnmount(() => close())
</script>

<script>
// Shown first: the icons most often wanted for cards, menus and buttons
const COMMON_ORDER = [
    'tags', 'cart-shopping', 'bag-shopping', 'store', 'box', 'gift', 'credit-card', 'wallet', 'file-invoice', 'receipt', 'percent',
    'rocket', 'bolt', 'star', 'heart', 'thumbs-up', 'trophy', 'crown', 'gem', 'award', 'user', 'users', 'user-lock', 'user-shield',
    'id-card', 'key', 'lock', 'shield-halved', 'cloud', 'server', 'database', 'laptop', 'mobile-screen', 'code', 'gear', 'wrench',
    'plug', 'headset', 'life-ring', 'circle-question', 'circle-info', 'comments', 'envelope', 'phone', 'paper-plane', 'bell', 'book',
    'book-open', 'graduation-cap', 'lightbulb', 'newspaper', 'file-lines', 'folder', 'download', 'upload', 'calendar-days', 'clock',
    'chart-line', 'chart-pie', 'globe', 'location-dot', 'house', 'building', 'handshake', 'circle-check', 'list-check', 'magnifying-glass',
    'play', 'video', 'image', 'link', 'arrow-right',
].map(name => 'fas fa-' + name)
const COMMON = new Set(COMMON_ORDER)
</script>
