<template>
    <!-- Included on/off features as chips per category, with a filter, so twenty plugins don't make twenty rows -->
    <div>
        <div class="row align-items-center mb-2">
            <div class="col-md">
                <span class="form-label fw-bold mb-0">{{ __('message.pricing_capabilities', { count: count }) }}</span>
            </div>
            <div class="col-md-4">
                <TextField name="feature_filter" type="search" autocomplete="off" :spellcheck="false" classname="mb-0" :placeholder="__('message.pricing_filter_features')"
                           :ariaLabel="__('message.pricing_filter_features')" :value="query" :onChange="v => (query = v)" />
            </div>
        </div>
        <p v-if="count" class="text-muted small mb-2">{{ __('message.pricing_chip_help') }}</p>
        <p v-if="!shown.length" class="small text-muted">{{ count ? __('message.pricing_no_match') : __('message.plan_features_none_yet') }}</p>
        <div v-for="g in shown" :key="g.name" class="mb-3">
            <div class="small text-muted mb-1">{{ g.name }} ({{ g.items.length }})</div>
            <div class="d-flex flex-wrap gap-1">
                <span v-for="f in g.items" :key="f.id" class="badge bg-light text-dark border fw-normal text-wrap text-start d-inline-flex align-items-center gap-1 mw-100">
                    <i class="fas fa-check text-success small" aria-hidden="true"></i>
                    <span class="text-break">{{ f.label }}</span>
                    <span v-if="!f.is_active" class="badge bg-secondary">{{ __('message.entitlement_archived') }}</span>
                    <button v-if="canBeAddon(f)" type="button" class="btn btn-link btn-sm p-1 lh-1 text-muted" v-tooltip="__('message.plan_make_addon')"
                            :aria-label="`${__('message.plan_make_addon')}: ${f.label}`" @click="emit('addon', f)">
                        <i class="fas fa-tag" aria-hidden="true"></i>
                    </button>
                    <button type="button" class="btn btn-link btn-sm p-1 lh-1 text-muted" v-tooltip="__('message.plan_feature_remove')"
                            :aria-label="`${__('message.plan_feature_remove')}: ${f.label}`" @click="emit('remove', f)">
                        <i class="fas fa-xmark" aria-hidden="true"></i>
                    </button>
                </span>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, computed } from 'vue'
import TextField from '@/components/Reusable/FormField/TextField.vue'
import { canBeAddon } from '../../plans/planFeatures'

const props = defineProps({ groups: { type: Array, required: true } }) // [{ name, items }]
const emit = defineEmits(['addon', 'remove'])

const query = ref('')
const count = computed(() => props.groups.reduce((n, g) => n + g.items.length, 0))
const shown = computed(() => {
    const q = query.value.trim().toLowerCase()
    return props.groups.map(g => ({ ...g, items: g.items.filter(f => f.label.toLowerCase().includes(q)) })).filter(g => g.items.length)
})
</script>

