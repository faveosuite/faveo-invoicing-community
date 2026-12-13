<script setup>
/**
 * Sort-by dropdown shown beside the datatable per-page select (upstream
 * v9.4.3.9). The Bootstrap data-bs-toggle mechanism is dead in the agent
 * panel (Bootstrap JS/CSS removed) — open state is Vue-managed instead, with
 * outside-click/Escape close. DUAL-CLASS: Bootstrap classes stay live for the
 * admin/client panels, the added Tailwind utilities style the agent panel
 * (static `show` keeps Bootstrap's .dropdown-menu visible while rendered).
 */
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue';

const props = defineProps({
    columns:   { type: Array, default: () => [] },
    modelValue: { type: Object, default: () => ({ field: '', direction: 'asc', label: '' }) },
});

const emit = defineEmits(['update:modelValue']);

const search = ref('');

const open = ref(false);

const rootEl = ref(null);

const toggleEl = ref(null);

// The menu is `position: fixed`, placed under the button when it opens. Absolutely positioned it was CLIPPED by the
// datatable shell's `overflow: hidden` whenever the table had no rows (the shell is then only as tall as the toolbar),
// so the menu showed as a cut-off sliver. A fixed box is not clipped by an ancestor's overflow.
const menuStyle = ref({});

const placeMenu = () => {
    const button = toggleEl.value;
    if (!button) return;
    const rect = button.getBoundingClientRect();
    const rtl = document.documentElement.dir === 'rtl' || getComputedStyle(button).direction === 'rtl';
    menuStyle.value = rtl
        ? { top: (rect.bottom + 4) + 'px', right: Math.max(8, window.innerWidth - rect.right) + 'px' }
        : { top: (rect.bottom + 4) + 'px', left: Math.max(8, rect.left) + 'px' };
};

watch(open, (isOpen) => { if (isOpen) placeMenu(); });

const filteredColumns = computed(() =>
    props.columns.filter(c => c.label.toLowerCase().includes(search.value.toLowerCase()))
);

const selectedField    = computed(() => props.modelValue.field);
const selectedLabel    = computed(() => props.modelValue.label || '');
const direction        = computed(() => props.modelValue.direction || 'asc');

const closeDropdown = () => {
    open.value = false;
};

const onDocumentClick = (event) => {
    if (rootEl.value && !rootEl.value.contains(event.target)) closeDropdown();
};

// a fixed menu does not travel with the page, so any scroll OUTSIDE it closes it (scrolling its own list must not)
const onWindowScroll = (event) => {
    if (rootEl.value && event.target instanceof Node && rootEl.value.contains(event.target)) return;
    closeDropdown();
};

const onDocumentKeydown = (event) => {
    if (event.key === 'Escape') closeDropdown();
};

onMounted(() => {
    document.addEventListener('click', onDocumentClick);
    document.addEventListener('keydown', onDocumentKeydown);
    window.addEventListener('resize', closeDropdown);
    window.addEventListener('scroll', onWindowScroll, true);
});

onBeforeUnmount(() => {
    document.removeEventListener('click', onDocumentClick);
    document.removeEventListener('keydown', onDocumentKeydown);
    window.removeEventListener('resize', closeDropdown);
    window.removeEventListener('scroll', onWindowScroll, true);
});

const selectField = (field, label) => {
    emit('update:modelValue', { field, label, direction: direction.value });
    closeDropdown();
};

const selectDirection = (dir) => {
    emit('update:modelValue', { field: selectedField.value, label: selectedLabel.value, direction: dir });
    closeDropdown();
};
</script>

<template>
    <div class="dropdown relative inline-block" ref="rootEl">
        <!-- Trigger radius is 6px, not 4px (sheet "UI Feedback After Beta 1" #9: "not sure
             rounded corner radius of both the button is same?"). It sat beside Create Contact
             and the rest of the client toolbar at 6px and read as a different control.

             4px was the odd one out three ways over: .client-btn / .client-btn-alt /
             .client-table-action / .client-pager button are all 6px (components.css),
             Extra/DataTable.vue's own toolbar controls -- the strip this renders in -- are 6px,
             and this component's OWN menu search input below is 6px. 6px is also the most
             common radius in the agent panel by a wide margin, and this control renders in
             both panels. The MENU keeps its 8px: menus are surfaces, not controls. -->
        <button id="sort-by-toggle" ref="toggleEl"
                class="inline-flex h-8 cursor-pointer items-center gap-1.5 whitespace-nowrap rounded-[6px] border border-[#d1d5dc] bg-white px-2.5 text-[13px] leading-4 font-medium text-[#525252] transition-colors hover:bg-[#f1f5f9]"
                type="button"
                aria-haspopup="menu"
                :aria-expanded="open ? 'true' : 'false'"
                aria-controls="sort-by-menu"
                @click="open = !open">
            {{ trans('sort_by') }}<template v-if="selectedLabel || !columns.length">:</template>
            <strong v-if="selectedLabel">{{ selectedLabel }}</strong>
            <!-- direction-only mode (no columns): the button names the DIRECTION, since
                 a field name would advertise something this dropdown does not offer -->
            <strong v-else-if="!columns.length">{{ direction === 'asc' ? trans('ascending') : trans('descending') }}</strong>
            <!-- QA 371: there used to be a hardcoded `<strong v-else>Id</strong>` here, so a
                 table that had not been sorted yet opened claiming "Sort By: Id" — and Id is
                 neither a column of those tables nor an entry in this menu. The same objection
                 the comment above already makes about the direction-only mode applied here and
                 was simply not followed through. With no sort to report the button now names
                 none: it reads "Sort by" and the menu is where you choose one. Saying
                 "Ascending" instead would be a different lie, since a host that declares no
                 orderBy leaves the server to order the rows and the direction is unknown too. -->
            <!-- the arrow says "this opens a menu" (same as the per-page picker beside it); the direction lives in the menu and the column headers -->
            <mat-icon icon="fa-xs ms-1 fas fa-chevron-down transition-transform" :class="{ 'rotate-180': open }" />
        </button>

        <div v-if="open" id="sort-by-menu" :style="menuStyle" class="show p-2 sort-by-menu fixed z-50 rounded-[8px] border border-[#e5e7eb] bg-white shadow-[0_5px_24px_rgba(18,52,77,0.14)]" @click.stop>

            <!-- the field picker (search + list + divider) only exists when the host
                 actually has sortable columns; without it the menu is just the two
                 direction rows -->
            <input :aria-label="trans('search_fields')" v-if="columns.length" type="text"
                   class="form-control-sm mb-2 w-full rounded-[6px] border border-[#d1d5dc] px-2.5 py-1.5 text-[13px] outline-none focus:border-sky-400"
                   :placeholder="trans('search_fields')"
                   v-model="search">

            <div v-if="columns.length" class="sort-by-list">
                <div role="button" tabindex="0" @keydown.enter="selectField(col.key, col.label)" @keydown.space.prevent="selectField(col.key, col.label)" v-for="col in filteredColumns" :key="col.key"
                     class="sort-by-item px-2 py-2 rounded flex items-center justify-between text-[13px]"
                     :class="{ 'sort-by-item--active': selectedField === col.key }"
                     @click="selectField(col.key, col.label)">
                    <span>{{ col.label }}</span>
                    <mat-icon icon="fas fa-check fa-xs text-primary text-[#3da6d7]" v-if="selectedField === col.key" />
                </div>

                <p v-if="filteredColumns.length === 0" class="text-center small py-2 mb-0 text-[13px] text-[#6a7282]">
                    {{ trans('no_results_found') }}
                </p>
            </div>

            <hr v-if="columns.length" class="my-2 border-t border-[#e5e7eb]">

            <div role="button" tabindex="0" @keydown.enter="selectDirection('asc')" @keydown.space.prevent="selectDirection('asc')" class="sort-by-item px-2 py-2 rounded flex items-center justify-between text-[13px]"
                 :class="{ 'sort-by-item--active': direction === 'asc' }"
                 @click="selectDirection('asc')">
                <span>{{ trans('ascending') }}</span>
                <mat-icon icon="fas fa-check fa-xs text-primary text-[#3da6d7]" v-if="direction === 'asc'" />
            </div>

            <div role="button" tabindex="0" @keydown.enter="selectDirection('desc')" @keydown.space.prevent="selectDirection('desc')" class="sort-by-item px-2 py-2 rounded flex items-center justify-between text-[13px]"
                 :class="{ 'sort-by-item--active': direction === 'desc' }"
                 @click="selectDirection('desc')">
                <span>{{ trans('descending') }}</span>
                <mat-icon icon="fas fa-check fa-xs text-primary text-[#3da6d7]" v-if="direction === 'desc'" />
            </div>
        </div>
    </div>
</template>

<style scoped>
.sort-by-menu {
    min-width: 220px;
}

.sort-by-list {
    max-height: 200px;
    overflow-y: auto;
}

.sort-by-list::-webkit-scrollbar { width: 4px; }
.sort-by-list::-webkit-scrollbar-track { background: transparent; }
.sort-by-list::-webkit-scrollbar-thumb { background-color: #cbd5e1; border-radius: 4px; }

.sort-by-item {
    cursor: pointer;
    transition: background .15s;
}

.sort-by-item:hover {
    background: rgba(0, 0, 0, 0.04);
}

.sort-by-item--active {
    background: rgba(13, 110, 253, 0.08);
    font-weight: 600;
}

#sort-by-toggle { margin-right: 0px !important; }
</style>
