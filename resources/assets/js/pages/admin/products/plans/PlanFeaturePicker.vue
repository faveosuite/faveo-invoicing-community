<template>
    <!-- Add several features at once, laid out like the feature editor: the choices and what's ticked on
         top, the list below. Explanations sit in tooltips. -->
    <AppModal :showModal="true" :onClose="() => emit('close')" :containerStyle="{ maxWidth: '760px' }" modalBodyClass="plan-feature-body">
        <template #title><h4>{{ __('message.plan_add_features') }}</h4></template>
        <template #fields>
            <!-- What's ticked, removable, so the choice is visible without scrolling the list -->
            <div class="bg-light border rounded p-3 mb-3" role="status" aria-live="polite">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <h6 class="text-uppercase text-muted small fw-bold mb-0">{{ __('message.plan_selected', { count: picked.length }) }}</h6>
                    <button v-if="picked.length" type="button" class="btn btn-link btn-sm p-0" @click="picked = []">{{ __('message.clear') }}</button>
                </div>
                <div v-if="picked.length" class="d-flex flex-wrap gap-1">
                    <span v-for="i in pickedItems.slice(0, 12)" :key="i.id" class="badge text-bg-light border fw-normal d-inline-flex align-items-center gap-1">
                        {{ i.label }}
                        <button type="button" class="btn btn-link btn-sm p-0 lh-1 text-muted" :aria-label="`${__('message.remove')} ${i.label}`" @click="togglePick(i.id, false)">
                            <i class="fas fa-xmark" aria-hidden="true"></i>
                        </button>
                    </span>
                    <span v-if="pickedItems.length > 12" class="badge text-bg-light border fw-normal">+{{ pickedItems.length - 12 }}</span>
                </div>
                <p v-else class="small text-muted mb-0">{{ __('message.plan_add_none_ticked') }}</p>
            </div>

            <!-- 1. How they're added -->
            <section class="mb-3">
                <h6 class="text-uppercase text-muted small fw-bold mb-2">
                    {{ __('message.plan_section_availability') }} <ToolTip :message="__('message.plan_add_as_help')" size="small" />
                </h6>
                <div class="btn-group w-100" role="radiogroup" :aria-label="__('message.plan_add_as')">
                    <template v-for="m in ADD_AS" :key="m.id">
                        <input :id="`add-as-${m.id}`" v-model="addAs" type="radio" class="btn-check" name="add_as" :value="m.id" autocomplete="off" />
                        <label class="btn" :class="addAs === m.id ? 'btn-primary' : 'btn-light border'" :for="`add-as-${m.id}`" v-tooltip="m.desc">{{ m.name }}</label>
                    </template>
                </div>
            </section>

            <!-- 2. The add-ons' price, typed once for all of them -->
            <section v-if="addAs === 'optional'" class="border-top pt-3 mb-3">
                <h6 class="text-uppercase text-muted small fw-bold mb-2">
                    {{ __('message.plan_add_price') }} <ToolTip :message="__('message.plan_add_price_help')" size="small" />
                </h6>
                <p v-if="!currencies.length" class="text-muted mb-0">{{ __('message.plan_no_currencies') }}</p>
                <div v-else class="row g-2">
                    <div v-for="cur in currencies" :key="cur" class="col-sm-6 col-md-4">
                        <div class="input-group">
                            <span class="input-group-text" translate="no">{{ cur }}</span>
                            <input :id="`batch_${cur}`" v-model="batchPrices[cur]" :name="`batch_${cur}`" type="number" min="0" step="any" inputmode="decimal"
                                   autocomplete="off" class="form-control" :placeholder="__('message.entitlement_not_sold')" :aria-label="`${__('message.plan_add_price')} (${cur})`" />
                        </div>
                    </div>
                </div>
            </section>

            <!-- 3. The features: search, then one folding section per category -->
            <section class="border-top pt-3">
                <input v-model="pickSearch" type="text" class="form-control mb-3" name="add_features_search" :placeholder="__('message.plan_find_feature')"
                       :aria-label="__('message.entitlement_search')" autocomplete="off" spellcheck="false" />

                <div v-for="group in pickGroups" :key="group.name" class="mb-3">
                    <div class="d-flex justify-content-between align-items-center border-bottom pb-1 mb-2">
                        <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none text-reset" :aria-expanded="groupOpen(group)"
                                @click="toggleGroup(group)">
                            <i :class="groupOpen(group) ? 'fas fa-chevron-down' : 'fas fa-chevron-right'" class="fa-fw me-1 text-muted" aria-hidden="true"></i>
                            <span class="text-uppercase small fw-bold">{{ group.name }}</span>
                            <span class="text-muted small ms-1">{{ group.items.filter(i => picked.includes(i.id)).length }}/{{ group.items.length }}</span>
                        </button>
                        <button type="button" class="btn btn-link btn-sm p-0" @click="pickAll(group, !allPicked(group))"
                                :aria-label="`${allPicked(group) ? __('message.clear') : __('message.select_all')}: ${group.name}`">
                            {{ allPicked(group) ? __('message.clear') : __('message.select_all') }}
                        </button>
                    </div>
                    <div v-if="groupOpen(group)" class="row">
                        <div v-for="i in group.items" :key="i.id" class="col-md-6">
                            <div class="form-check">
                                <input :id="`pick_${i.id}`" class="form-check-input" type="checkbox" :name="`pick_${i.id}`" :checked="picked.includes(i.id)"
                                       @change="togglePick(i.id, $event.target.checked)" />
                                <label class="form-check-label fw-normal" :for="`pick_${i.id}`" :title="i.code">
                                    {{ i.label }}
                                    <!-- On/off is the usual kind; only the others are named -->
                                    <span v-if="i.type !== 'boolean'" class="badge text-bg-light border fw-normal ms-1">{{ __(`message.entitlement_type_${i.type}`) }}</span>
                                    <small v-if="sameName(i)" class="text-muted ms-1" translate="no">{{ i.code }}</small>
                                </label>
                            </div>
                        </div>
                    </div>
                </div>
                <p v-if="!pickGroups.length" class="text-muted mb-0">{{ __('message.entitlement_no_match') }}</p>
            </section>
            <div v-if="pickError" class="text-danger small mt-2" role="alert">{{ pickError }}</div>
        </template>
        <template #controls>
            <action-button action="add" :label="`${__('message.add')} (${picked.length})`" @click="addPicked" />
        </template>
    </AppModal>
</template>
<script setup>
import { ref, computed } from 'vue'
import ToolTip from '@/components/Reusable/Tooltip.vue'
import { validateForm } from '@/helpers/formUtils.js'
import { planBatchPriceSchema } from '@/validations/admin/planValidations'
import { categoryOf } from './planFeatures'

/** A checklist of the features not on the plan yet, by category; emits the ticked ones with how to add them. */
const props = defineProps({
    addable:    { type: Array, required: true }, // features not on the plan yet
    currencies: { type: Array, default: () => [] },
})
const emit = defineEmits(['add', 'close'])

const ADD_AS = [
    { id: 'included', name: __('message.plan_mode_included'), desc: __('message.plan_feature_included_desc') },
    { id: 'optional', name: __('message.plan_mode_addon'), desc: __('message.plan_feature_addon_desc') },
]

const pickSearch  = ref('')
const picked      = ref([])
const addAs       = ref('included')
const batchPrices = ref({})
const pickError   = ref('')

// The addable features matching the search, grouped as the table groups them.
const pickGroups = computed(() => {
    const q = pickSearch.value.trim().toLowerCase()
    const groups = new Map()
    for (const i of props.addable) {
        if (q && !i.label.toLowerCase().includes(q) && !String(i.code ?? '').includes(q)) continue
        const name = categoryOf(i)
        groups.set(name, [...(groups.get(name) ?? []), i])
    }
    return [...groups].map(([name, list]) => ({ name, items: list }))
})

const pickedItems = computed(() => picked.value.map(id => props.addable.find(i => i.id === id)).filter(Boolean))
// Two features with the same name (e.g. a plugin and its Pro edition named alike) show their code to tell them apart.
const sameName = item => props.addable.some(o => o.id !== item.id && o.label === item.label)
// Long categories (the ~100 plugins) start folded; a search opens everything that matches.
const groupOpenState = ref({})
const groupOpen = group => pickSearch.value.trim() !== '' || (groupOpenState.value[group.name] ?? group.items.length <= 25)
const toggleGroup = group => { groupOpenState.value = { ...groupOpenState.value, [group.name]: !groupOpen(group) } }

const allPicked = group => group.items.every(i => picked.value.includes(i.id))
const pickAll = (group, on) => {
    const ids = group.items.map(i => i.id)
    picked.value = on ? [...new Set([...picked.value, ...ids])] : picked.value.filter(id => !ids.includes(id))
}
const togglePick = (id, on) => {
    if (on !== picked.value.includes(id)) picked.value = on ? [...picked.value, id] : picked.value.filter(x => x !== id)
}

async function addPicked() {
    const optional = addAs.value === 'optional'
    const ok = await validateForm(planBatchPriceSchema,
        { picked: picked.value, prices: batchPrices.value, currencies: props.currencies, required: optional },
        errs => { pickError.value = errs.picked ?? errs.prices ?? '' })
    if (ok) emit('add', { ids: picked.value, optional, prices: batchPrices.value })
}

defineExpose({ pickSearch, picked, addAs, batchPrices, pickError, pickGroups, groupOpen, sameName, pickAll, togglePick, addPicked })
</script>
