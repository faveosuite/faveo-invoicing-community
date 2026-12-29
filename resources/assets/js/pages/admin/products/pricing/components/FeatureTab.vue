<template>
    <!-- Features down, the free trial and each billing option across; dates are the last group. With
         `trialOnly`, the trial's column alone. -->
    <section class="pp-section">
        <div v-if="groups.length" class="pp-row pp-section-head">
            <h2 :id="headingId">{{ __(trialOnly ? 'message.pricing_trial_features' : 'message.pricing_matrix_title') }} <Tooltip :message="__('message.pricing_features_help')" size="small" /></h2>
            <div class="pp-row ms-auto">
                <action-button v-if="trialOnly && options.length && features.length" variant="light" class="border" icon="fas fa-copy" :label="__('message.pricing_trial_copy')" @click="picking = 'copy'" />
                <action-button v-if="dates.length" variant="light" class="border" icon="fas fa-plus" :label="__('message.pricing_date')" @click="picking = 'dates'" />
                <action-button v-if="addable.length" action="add" :label="__('message.pricing_feature')" @click="picking = 'features'" />
            </div>
        </div>

        <CopyTrialModal v-if="picking === 'copy'" :rows="options" @copy="r => { emit('copy-trial', r); picking = null }" @close="picking = null" />
        <PickModal v-if="picking === 'dates'" :title="__('message.pricing_add_dates')" :items="dates" :intro="__('message.pricing_date_intro')"
                   :addLabel="n => __('message.pricing_add_dates_count', { count: n })" @pick="ids => add(ids, false)" @close="picking = null" />
        <!-- Several features at once: included, or sold as add-ons (priced in the Add-ons tab) -->
        <PickModal v-if="picking === 'features'" :title="__('message.plan_add_features')" :items="addable" :searchText="__('message.plan_find_feature')"
                   :choices="HOW" :choiceTitle="__('message.pricing_how_title')" :listTitle="__('message.pricing_pick_features')" :note="sellNote"
                   :addLabel="n => __('message.pricing_add_features_count', { count: n })" @pick="(ids, how) => add(ids, how === 'addon')" @close="picking = null" />

        <div v-if="!groups.length" class="pp-empty">
            <b>{{ __('message.plan_features_none_yet') }}</b>
            <div class="pp-row">
                <action-button v-if="addable.length" action="add" :label="__('message.pricing_feature')" @click="picking = 'features'" />
                <action-button v-if="dates.length" variant="light" class="border" icon="fas fa-plus" :label="__('message.pricing_date')" @click="picking = 'dates'" />
            </div>
        </div>
        <section v-else class="pp-scroll" tabindex="0" :aria-labelledby="headingId">
            <table class="pp-table" :style="{ '--cols': columns.length }" :class="{ 'pp-compact': columns.length > 3 }">
                <thead>
                    <tr>
                        <th scope="col">{{ __('message.pricing_feature') }}</th>
                        <th v-for="c in columns" :key="c.key" scope="col"><span :class="{ 'pp-note': c.key === 'trial' }">{{ c.label }}</span></th>
                        <th scope="col" class="pp-act">{{ __('message.actions') }}</th>
                    </tr>
                </thead>
                <tbody v-for="g in groups" :key="g.name">
                    <tr class="pp-group"><th :colspan="columns.length + 2" scope="colgroup"><span>{{ g.name }}</span></th></tr>
                    <tr v-for="f in g.items" :key="f.id">
                        <th scope="row"><b>{{ f.label }}</b> <span v-if="!f.is_active" class="pp-tag gray">{{ __('message.entitlement_archived') }}</span></th>
                        <td v-for="c in columns" :key="c.key" :data-label="c.label" :class="{ 'pp-trial': c.key === 'trial' }">
                            <small v-if="f.type === 'date' && c.key === 'trial'">{{ __('message.pricing_ends_with_trial') }}</small>
                            <DateCell v-else-if="f.type === 'date'" :p="p" :d="f" :r="c" :tried="tried" />
                            <FeatureCell v-else :p="p" :f="f" :r="c" :tried="tried" />
                        </td>
                        <td class="pp-act">
                            <action-button v-tooltip="__('message.plan_feature_remove')" :label="`${__('message.plan_feature_remove')}: ${f.label}`" variant="light" class="table_btn" icon="fas fa-trash" :iconOnly="true" @click="emit('remove', f)" />
                        </td>
                    </tr>
                </tbody>
            </table>
        </section>
    </section>
</template>

<script setup>
import { ref, computed } from 'vue'
import { canBeAddon, categoryOf } from '../../plans/planFeatures'
import CopyTrialModal from './CopyTrialModal.vue'
import PickModal from './PickModal.vue'
import FeatureCell from './FeatureCell.vue'
import DateCell from './DateCell.vue'
import Tooltip from '@/components/Reusable/Tooltip.vue'

const props = defineProps({
    p:         { type: Object, required: true },  // usePricing
    tried:     { type: Boolean, default: false },
    trialOnly: { type: Boolean, default: false },
})
const emit = defineEmits(['remove', 'copy-trial'])

const p = props.p
const headingId = props.trialOnly ? 'trial-features-heading' : 'features-heading'
const options = computed(() => p.pricedRows.value)
const columns = computed(() => [
    ...(p.trial.value?.status ? [{ key: 'trial', label: __('message.pricing_free_trial'), term: p.trial.value }] : []),
    ...(props.trialOnly ? [] : options.value),
])
const features = computed(() => p.listed.value)

// Limits first, then each category, then how long updates, support… last
const groups = computed(() => {
    const byName = new Map()
    const put = (name, f) => byName.set(name, [...(byName.get(name) ?? []), f])
    features.value.filter(f => f.type === 'number').forEach(f => put(__('message.pricing_group_limits'), f))
    features.value.filter(f => f.type !== 'number').forEach(f => put(categoryOf(f), f))
    p.listedDates.value.forEach(d => put(__('message.pricing_group_dates'), d))
    return [...byName].map(([name, items]) => ({ name, items }))
})

const picking = ref(null) // copy | dates | features
const TYPES = { boolean: 'pricing_type_switch', number: 'pricing_type_number', select: 'pricing_type_choice' }
const addable = computed(() => p.addable.value.filter(f => f.type !== 'date').map(f => ({ id: f.id, name: f.label, meta: __(`message.${TYPES[f.type] ?? 'pricing_type_text'}`), group: categoryOf(f) })))
const dates = computed(() => p.addable.value.filter(f => f.type === 'date').map(f => ({ id: f.id, name: f.label })))
function add(ids, asAddon) {
    p.addPicked({ ids, asAddon })
    picking.value = null
}
// How the picked features reach customers, each said in full
const HOW = [
    { id: 'included', label: __('message.pricing_how_included'), help: __('message.pricing_how_included_help') },
    { id: 'addon', label: __('message.pricing_how_addon'), help: __('message.pricing_how_addon_help') },
]
// As an add-on, a feature that can't be sold is included instead: said beside it
const sellNote = (item, how) => (how === 'addon' && !canBeAddon(p.features.value.find(f => f.id === item.id) ?? {}) ? __('message.pricing_not_sellable') : '')
</script>
