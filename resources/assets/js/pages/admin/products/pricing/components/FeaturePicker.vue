<template>
    <!-- Tick features, then add them as included or as add-ons (prices are set on the page) -->
    <AppModal :showModal="true" :onClose="() => emit('close')" :containerStyle="{ maxWidth: '640px' }">
        <template #title><h4>{{ forAddons ? __('message.pricing_add_addons') : __('message.plan_add_features') }}</h4></template>
        <template #fields>
            <input v-model="search" type="search" class="form-control mb-3" name="pick_search" :placeholder="__('message.plan_find_feature')"
                   :aria-label="__('message.entitlement_search')" autocomplete="off" spellcheck="false" />
            <div class="overflow-auto" style="max-height: 50vh">
                <div v-for="group in groups" :key="group.name" class="mb-3">
                    <div class="d-flex justify-content-between border-bottom pb-1 mb-2">
                        <span class="text-uppercase small fw-bold">{{ group.name }}</span>
                        <button type="button" class="btn btn-link btn-sm p-0" :aria-label="`${__('message.select_all')}: ${group.name}`" @click="tickAll(group)">{{ __('message.select_all') }}</button>
                    </div>
                    <div v-for="item in group.items" :key="item.id" class="form-check">
                        <input :id="`pick_${item.id}`" v-model="picked" class="form-check-input" type="checkbox" :value="item.id" />
                        <label class="form-check-label" :for="`pick_${item.id}`">
                            {{ item.label }} <small class="text-muted" translate="no">{{ item.code }}</small>
                        </label>
                    </div>
                </div>
                <p v-if="!groups.length" class="text-muted text-center py-3 mb-0">{{ __('message.no_records_found') }}</p>
            </div>
        </template>
        <template #controls>
            <span class="me-auto small text-muted">{{ __('message.plan_selected', { count: picked.length }) }}</span>
            <!-- Opened from Add-ons it adds add-ons; from Included, either -->
            <action-button :variant="forAddons ? 'primary' : 'secondary'" icon="fas fa-tag" :label="__('message.pricing_add_as_addon')" :disabled="!picked.length" @click="add(true)" />
            <action-button v-if="!forAddons" icon="fas fa-check" :label="__('message.pricing_add_as_included')" :disabled="!picked.length" @click="add(false)" />
        </template>
    </AppModal>
</template>

<script setup>
import { ref, computed } from 'vue'
import { categoryOf, canBeAddon } from '../../plans/planFeatures'

const props = defineProps({
    addable:   { type: Array, required: true },
    forAddons: { type: Boolean, default: false }, // only what can be sold as an add-on
})
const emit = defineEmits(['add', 'close'])

const search = ref('')
const picked = ref([])

const groups = computed(() => {
    const q = search.value.trim().toLowerCase()
    const byName = new Map()
    for (const item of props.addable) {
        if (props.forAddons && !canBeAddon(item)) continue
        if (q && !item.label.toLowerCase().includes(q) && !String(item.code).includes(q)) continue
        const name = categoryOf(item)
        byName.set(name, [...(byName.get(name) ?? []), item])
    }
    return [...byName].map(([name, items]) => ({ name, items }))
})

const tickAll = group => { picked.value = [...new Set([...picked.value, ...group.items.map(i => i.id)])] }
const add = asAddon => emit('add', { ids: picked.value, asAddon })
</script>
