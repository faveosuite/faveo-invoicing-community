<template>
    <!-- Tick several things to add at once: billing options, or features. With choices, first how they're
         added (each explained); then the list, grouped and searchable; one button adds them. -->
    <AppModal :showModal="true" :onClose="() => emit('close')" :containerStyle="{ maxWidth: '640px' }">
        <template #title><h4>{{ title }}</h4></template>
        <template #fields>
            <p v-if="intro" class="text-muted mb-3">{{ intro }}</p>
            <template v-if="choices.length">
                <!-- The theme's radios; what the chosen one does, said under them -->
                <RadioButton name="pick_how" :label="choiceTitle" :value="choice" :options="choices.map(c => ({ name: c.label, value: c.id }))"
                             :onChange="v => (choice = v)" classname="mb-1" />
                <p class="small text-muted mb-3">{{ choices.find(c => c.id === choice)?.help }}</p>
                <p class="fw-bold mb-2">{{ listTitle }}</p>
            </template>

            <div v-if="items.length > 6" class="input-group mb-3">
                <span class="input-group-text bg-white"><i class="fas fa-search text-muted" aria-hidden="true"></i></span>
                <input v-model="search" type="search" class="form-control" name="pick_search" :placeholder="searchText" :aria-label="searchText" autocomplete="off" spellcheck="false">
            </div>
            <!-- Keeps its height while searching, so the pop-up doesn't jump -->
            <div class="overflow-auto" :style="{ [items.length > 6 ? 'height' : 'maxHeight']: '45vh', overscrollBehavior: 'contain' }">
                <div v-for="group in groups" :key="group.name" class="mb-3">
                    <div class="d-flex justify-content-between align-items-center border-bottom pb-1 mb-2">
                        <span class="text-uppercase small fw-bold">{{ group.name }}</span>
                        <button type="button" class="btn btn-link btn-sm p-0" :aria-label="`${__('message.select_all')}: ${group.name}`" @click="tickAll(group)">{{ __('message.select_all') }}</button>
                    </div>
                    <div v-for="item in group.items" :key="item.id" class="d-flex align-items-center justify-content-between gap-2">
                        <Checkbox :name="`pick_${item.id}`" :label="item.name" :value="picked.includes(item.id)" :onChange="on => tick(item.id, on)" />
                        <small class="text-muted text-end">{{ noteOf(item) }}</small>
                    </div>
                </div>
                <p v-if="!groups.length" class="text-muted text-center py-3 mb-0">{{ __('message.no_records_found') }}</p>
            </div>
        </template>
        <template #controls>
            <span class="me-auto small text-muted" aria-live="polite">{{ __('message.plan_selected', { count: picked.length }) }}</span>
            <action-button action="add" :label="addLabel(picked.length)" :disabled="!picked.length" @click="emit('pick', picked, choice)" />
        </template>
    </AppModal>
</template>

<script setup>
import { ref, computed } from 'vue'
import Checkbox from '@/components/Reusable/FormField/Checkbox.vue'
import RadioButton from '@/components/Reusable/FormField/RadioButton.vue'

const props = defineProps({
    title:       { type: String, required: true },
    intro:       { type: String, default: '' },     // what adding them does, said first
    items:       { type: Array, required: true },   // { id, name, meta?, group? }
    addLabel:    { type: Function, required: true }, // count => the button's words
    // How they're added: { id, label, help }; the first is picked to start
    choices:     { type: Array, default: () => [] },
    choiceTitle: { type: String, default: '' },
    listTitle:   { type: String, default: '' },
    // (item, choice) => a note beside it, when the choice changes what it does; else its meta
    note:        { type: Function, default: null },
    searchText:  { type: String, default: () => __('message.pricing_menu_search') },
})
const emit = defineEmits(['pick', 'close'])

const search = ref('')
const picked = ref([])
const choice = ref(props.choices[0]?.id ?? null)
const noteOf = item => props.note?.(item, choice.value) || item.meta || ''

// What matches the search, by group (one unnamed group when the items have none)
const groups = computed(() => {
    const q = search.value.trim().toLowerCase()
    const byName = new Map()
    for (const item of props.items) {
        if (q && !`${item.name} ${item.meta ?? ''}`.toLowerCase().includes(q)) continue
        const name = item.group ?? ''
        byName.set(name, [...(byName.get(name) ?? []), item])
    }
    return [...byName].map(([name, items]) => ({ name, items }))
})

const tick = (id, on) => { picked.value = on ? [...new Set([...picked.value, id])] : picked.value.filter(x => x !== id) }
const tickAll = group => { picked.value = [...new Set([...picked.value, ...group.items.map(i => i.id)])] }
</script>
