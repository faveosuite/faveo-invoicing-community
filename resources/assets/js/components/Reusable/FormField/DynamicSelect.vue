<template>
    <div :class="[{ 'mb-3': !/\bmb-\d/.test(classname ?? '') }, classname]">
        <!-- A margin class passed in (mb-0 or any mb-*) replaces the default bottom margin, as on the other fields -->
        <label v-if="label" :id="labelId" class="form-label fw-bold" :for="name">
            {{ label }}<span v-if="required && !hideRequiredMark" class="text-danger ms-1">*</span>
            <ToolTip v-if="tooltip" :message="tooltip" size="small" />
        </label>
        <!-- No visible label (e.g. in a table cell): still named for screen readers -->
        <label v-else-if="ariaLabel" class="visually-hidden" :for="name">{{ ariaLabel }}</label>
        <v-select
            ref="vsRef"
            :inputId="name"
            :options="listElements"
            v-model="selectedValue"
            :label="optionLabel"
            :multiple="multiple"
            :placeholder="placeholder"
            :disabled="disabled"
            :clearable="clearable && !disabled"
            :searchable="searchable"
            :selectable="selectable"
            :filterable="false"
            :closeOnSelect="closeOnSelect"
            :taggable="taggable"
            :pushTags="pushTags"
            :create-option="createOption || undefined"
            :noDrop="noDrop"
            :loading="isLoading"
            :dropdownShouldOpen="dropdownShouldOpen"
            :appendToBody="appendToBody"
            :class="['faveo-dynamic-select', { 'is-invalid': fieldError }]"
            @update:modelValue="onValueChange"
            @search="onSearch"
            @search:blur="clearSearchQuery"
            @open="onOpen"
            @close="onClose"
            @option:selected="onOptionSelected"
        >
            <template #option="option">
                <slot name="option" v-bind="option">
                    <span :title="option[optionLabel]">{{ subString(option[optionLabel]) }}</span><span v-if="option.markRequired" class="text-danger ms-1">*</span>
                </slot>
            </template>
            <template #selected-option="option">
                <slot name="selected-option" v-bind="option">
                    <span :title="option[optionLabel]">{{ subString(option[optionLabel]) }}</span><span v-if="option.markRequired" class="text-danger ms-1">*</span>
                </slot>
            </template>
            <template #list-footer>
                <ul style="list-style:none;margin:0;padding:0"><li v-show="hasNextPage" ref="loaderRef" class="vs__load-trigger" /></ul>
            </template>
            <template #spinner>
                <loader v-if="isLoading" class="loader-area" :duration="4000" :size="20" />
            </template>
            <template #no-options="{ search }">
                <!-- A slot whose branches are ALL false renders only Vue
                     comment placeholders, which Vue treats as "no content"
                     and silently swaps in vue-select's own hardcoded
                     "Sorry, no matching options." text instead — hence the
                     trailing v-else, so the loading state renders a real
                     (empty) node instead of falling through to that. -->
                <span v-if="search">{{ __('message.no_results') }} <em>{{ search }}</em></span>
                <span v-else-if="!isLoading">{{ __('message.select2_no_results') }}</span>
                <span v-else></span>
            </template>
        </v-select>
        <div v-if="fieldError" class="invalid-feedback d-block">{{ fieldError }}</div>
    </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount, nextTick, inject } from 'vue'

// Hidden where every field is required (auth pages, see AuthLayout).
const hideRequiredMark = inject('hideRequiredMark', false)
import vSelect from 'vue-select'
import 'vue-select/dist/vue-select.css'
import http from '@/plugins/axios'
import { debounce } from 'lodash'
import ToolTip from '@/components/Reusable/Tooltip.vue'
import { getSubStringValue } from '@/helpers/extraLogics'

const props = defineProps({
    name:          { type: String, required: true },
    classname:     { type: String, default: '' },
    label:         { type: String, default: '' },
    ariaLabel:     { type: String, default: '' },
    tooltip:       { type: String, default: '' },
    createOption:  { type: Function, default: null },
    apiEndpoint:   { type: String, default: null },
    elements:      { type: Array, default: () => [] },
    multiple:      { type: Boolean, default: false },
    value:         { type: [Object, Array, String, Number], default: null },
    onChange:      { type: Function, required: true },
    placeholder:   { type: String, default: () => __('message.search_or_select') },
    clearable:     { type: Boolean, default: true },
    searchable:    { type: Boolean, default: true },
    disabled:      { type: Boolean, default: false },
    closeOnSelect: { type: Boolean, default: true },
    taggable:      { type: Boolean, default: false },
    pushTags:      { type: Boolean, default: false },
    noDrop:        { type: Boolean, default: false },
    optionLabel:   { type: String, default: 'name' },
    apiParams:     { type: Object, default: () => ({}) },
    dataKey:       { type: String, default: null },
    required:      { type: Boolean, default: false },
    error:         { type: String, default: undefined },
    // Truncate the label text itself
    // (title attribute carries the full value on hover). This is a
    // defensive ceiling on the DOM text, not the real visual truncation —
    // the CSS ellipsis on .vs__selected handles clipping precisely to
    // whatever width the field actually has, so keep this generous.
    strlength:     { type: [Number, String], default: 60 },
    // vue-select's own: which options can be picked (the rest show greyed out).
    selectable:    { type: Function, default: () => true },
    // Open the list on top of the page, so a parent that scrolls (e.g. a table) can't cut it off.
    appendToBody:  { type: Boolean, default: false },
})

const fieldError = computed(() => props.error ?? '')

function subString(value) {
    return getSubStringValue(value, parseInt(props.strlength))
}

const vsRef         = ref(null)
const loaderRef     = ref(null)
const listElements  = ref([...props.elements])
const selectedValue = ref(props.value)
const isLoading     = ref(false)
const nextPageUrl   = ref(null)
const searchQuery   = ref('')
let   observer      = null
let   page          = 1
let   initialLoaded = false

const hasNextPage = computed(() => Boolean(nextPageUrl.value && props.apiEndpoint))
const labelId     = computed(() => `${props.name}-label`)

// vue-select names its combobox "Search for option" and points the search box's aria-labelledby
// at it, which hides the visible label from screen readers. Name both by the label instead.
function nameControlsByLabel() {
    const root = vsRef.value?.$el
    if (!props.label || !root?.querySelectorAll) return
    root.querySelectorAll('.vs__dropdown-toggle, .vs__search').forEach(el => el.setAttribute('aria-labelledby', labelId.value))
}

watch(() => props.label, () => nextTick(nameControlsByLabel))

onMounted(() => {
    nameControlsByLabel()
    vsRef.value?.$el?.addEventListener?.('keydown', reopenOnKey, true)
    vsRef.value?.$el?.addEventListener?.('click', keepFocusAfterClear, true)
    observer = new IntersectionObserver(([{ isIntersecting, target }]) => {
        if (!isIntersecting || isLoading.value || !hasNextPage.value) return

        const ul        = target.offsetParent
        const scrollTop = ul ? ul.scrollTop : 0
        page += 1

        loadPage(false)
            .then(() => nextTick())
            .then(() => { if (ul) ul.scrollTop = scrollTop })
    })
})

onBeforeUnmount(() => {
    vsRef.value?.$el?.removeEventListener?.('keydown', reopenOnKey, true)
    vsRef.value?.$el?.removeEventListener?.('click', keepFocusAfterClear, true)
    disconnectObserver()
    onSearch.cancel()
})

function dropdownShouldOpen({ noDrop, open }) {
    return !noDrop && open
}

// vue-select blurs its search box after a choice, which drops focus to the page (a keyboard user
// pressing Enter loses their place). Focus goes back to the box with the list closed, as a
// combobox should behave; typing or an arrow key opens the list again.
function focus() {
    const vs = vsRef.value
    const search = vs?.searchEl
    if (!search || props.disabled) return
    search.focus() // vue-select opens the list on focus...
    vs.open = false // ...so close it again before it renders.
}

function onOptionSelected() {
    const search = vsRef.value?.searchEl
    if (props.closeOnSelect && search && document.activeElement === search) nextTick(focus)
}

// "Clear Selected" (and a chip's "Deselect") disappears once pressed, which would drop focus to the
// page: focus goes back to the search box, after vue-select has redrawn without the button.
function keepFocusAfterClear(event) {
    if (!event.target?.closest?.('.vs__clear, .vs__deselect')) return
    Promise.resolve().then(() => nextTick(focus))
}

const PASSIVE_KEYS = ['Tab', 'Escape', 'Enter', 'Shift', 'Control', 'Alt', 'Meta']

function reopenOnKey(event) {
    const vs = vsRef.value
    if (vs && !vs.open && event.target === vs.searchEl && !PASSIVE_KEYS.includes(event.key)) vs.open = true
}

async function onOpen() {
    if (props.apiEndpoint && !initialLoaded) {
        initialLoaded = true
        await loadPage(true)
    }
    await nextTick()
    connectObserver()
}

function onClose() {
    disconnectObserver()
}

function connectObserver() {
    if (hasNextPage.value && loaderRef.value && observer) {
        observer.disconnect()
        observer.observe(loaderRef.value)
    }
}

function disconnectObserver() {
    if (observer) observer.disconnect()
}

// Each request gets a number; only the latest one may update the list. A refresh (new search
// or first open) never waits for a request in flight: otherwise a search typed while the first
// page was loading was dropped, and the unfiltered first page then replaced what was typed.
let requestSeq = 0

function loadPage(isRefresh = false) {
    if (!props.apiEndpoint || (isLoading.value && !isRefresh)) return Promise.resolve(false)
    const seq = ++requestSeq
    isLoading.value = true

    return http.get(props.apiEndpoint, {
        params: {
            ...props.apiParams,
            'search-query': searchQuery.value,
            page: page,
            paginate: 1,
        },
    })
    .then(res => {
        if (seq !== requestSeq) return false
        const resData     = res.data?.data ?? {}
        const key         = props.dataKey ?? 'data'
        const items       = resData[key] ?? resData.data ?? []
        nextPageUrl.value = resData.next_page_url ?? null
        if (isRefresh) listElements.value = items
        else           listElements.value.push(...items)
        return true
    })
    .catch(() => {
        if (seq === requestSeq) nextPageUrl.value = null
        return false
    })
    .finally(() => { if (seq === requestSeq) isLoading.value = false })
}

function onValueChange(val) {
    props.onChange(val, props.name)
}

function clearSearchQuery() {
    if (vsRef.value) vsRef.value.onEscape()
}

const onSearch = debounce((query) => {
    searchQuery.value = query
    page = 1
    if (props.apiEndpoint) loadPage(true)
    else listElements.value = props.elements.filter(e =>
        String(e[props.optionLabel] ?? '').toLowerCase().includes(query.toLowerCase())
    )
}, 350)

function reset() {
    disconnectObserver()
    listElements.value = [...props.elements]
    page               = 1
    nextPageUrl.value  = null
    searchQuery.value  = ''
    isLoading.value    = false
    initialLoaded      = false
    requestSeq++ // drop answers to requests made before the reset
}

defineExpose({ focus })

watch(() => props.value,    (val) => { selectedValue.value = val })
watch(() => props.elements, (val) => { if (!props.apiEndpoint) listElements.value = [...val] })
watch(() => props.apiEndpoint, (val) => { if (val) { reset(); loadPage(true) } })
watch(hasNextPage, async (val) => {
    if (!val) {
        disconnectObserver()
        return
    }

    if (val && vsRef.value?.open) {
        await nextTick()
        connectObserver()
    }
})
watch(
    () => props.apiParams,
    (newVal, oldVal) => {
        if (JSON.stringify(newVal) !== JSON.stringify(oldVal) && props.apiEndpoint) {
            reset()
            loadPage(true)
        }
    },
    { deep: true }
)
</script>

<style>
/* vue-select's own default renders placeholder text in the same solid
   color as a real selected value (--vs-search-input-color/-placeholder-color
   both default to "inherit", so the placeholder inherits ambient dark text).
   Match the app-wide placeholder grey from common.scss instead — fading with
   opacity alone left it far lighter than the plain inputs beside it.
   opacity: 1 is needed because Firefox dims ::placeholder by default. */
.faveo-dynamic-select input.vs__search::placeholder {
    color: #959494;
    opacity: 1;
}

.faveo-dynamic-select .vs__dropdown-toggle {
    width: 100%;
    line-height: 1.4;
    display: flex;
    padding: 0;
    border: 1px solid rgba(60, 60, 60, 0.26);
    overflow-y: auto;
    min-height: 35px;
    max-height: 85px;
    -ms-overflow-style: none;
    scrollbar-width: none;
}

.faveo-dynamic-select .vs__dropdown-toggle::-webkit-scrollbar {
    display: none;
}

.faveo-dynamic-select.is-invalid .vs__dropdown-toggle {
    border: 1px solid #dc3545 !important;
}

.faveo-dynamic-select .vs__selected {
    margin: 3px;
    /* The #selected-option slot truncates the label by character count
       (see subString() in the script) only as a defensive ceiling — the
       real, pixel-precise truncation is this ellipsis, which fills
       whatever width the chip actually gets and clips exactly at the
       edge. That's why the char cap (DynamicSelect's `strlength` prop)
       should stay generous: too tight and it cuts the text short of the
       clear icon before the ellipsis ever gets a chance to run.
       min-width:0 + flex-basis:0 (via `flex: ... 0%`) matter too: a flex
       item's default min-width:auto keeps it at its content width even
       with overflow:hidden set, and flex-wrap lines break using each
       item's *unshrunk* hypothetical size (content-width when
       flex-basis:auto) — so without both, the search input next to it still
       gets forced onto its own line, growing the field.
       flex-grow is deliberately lopsided (20 vs. the search input's
       default 1): without it the two split the row ~50/50, leaving the
       text stopping halfway across the field with empty space before the
       clear icon instead of running up to it. Pushing the ratio higher
       than ~20 buys almost nothing more — the remaining sliver is the
       search input's own padding/margin (its click target), not flex
       share left to claim. */
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    min-width: 0;
}

/* The flex-grow above is for the one value of a single select only — on a
   multi select every chip would stretch to fill the row, so chips there stay
   their own width and only shrink (with the ellipsis) when too long. */
.faveo-dynamic-select.vs--single .vs__selected {
    flex: 20 1 0%;
}

.faveo-dynamic-select.vs--multiple .vs__selected {
    max-width: 100%;
}

.faveo-dynamic-select .vs__selected span {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    display: block;
}

.faveo-dynamic-select .vs__dropdown-menu {
    max-height: 200px;
}

/* Same reasoning as .vs__selected above: subString()'s char-count cap is a
   defensive ceiling, not the real fit — this option row has no flex fight
   to win, but a generous strlength (needed so the *selected* chip isn't
   cut short) means an option's untruncated text can still be wider than
   this narrow menu, forcing back the horizontal scrollbar. Ellipsis clips
   it to the row's actual pixel width regardless of the char count. */
.faveo-dynamic-select .vs__dropdown-option {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.faveo-dynamic-select .vs__dropdown-menu::-webkit-scrollbar-track {
    background-color: #f1f1f1;
    border-radius: 10px;
}

.faveo-dynamic-select .vs__dropdown-menu::-webkit-scrollbar {
    width: 6px;
    background-color: #f1f1f1;
}

.faveo-dynamic-select .vs__dropdown-menu::-webkit-scrollbar-thumb {
    background-color: #c1c1c1;
    border-radius: 10px;
}

.faveo-dynamic-select .vs__selected-options {
    padding: 0;
    /* See .vs__selected above: flex items default to min-width:auto, so
       without this the chip's content width pushes this container — and
       the field — wider/taller than the toggle's border. */
    min-width: 0;
}

.faveo-dynamic-select .vs__actions {
    padding: 0 5px 0 3px;
}

.faveo-dynamic-select .vs__clear {
    position: relative;
}

.faveo-dynamic-select.vs--loading .vs__open-indicator {
    opacity: 1;
}

.faveo-dynamic-select .vs__actions .loader-area {
    order: -1;
    margin-right: 5px;
}

.faveo-dynamic-select .vs__load-trigger {
    height: 1px;
    padding: 0;
    overflow: hidden;
}

.faveo-dynamic-select .vs__search,
.faveo-dynamic-select .vs__search:focus {
    margin: 5px;
}
</style>
