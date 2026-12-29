<template>
    <section class="row">
        <div class="col-md-4 mb-3">
            <div class="mb-2">
                <span id="trial_on_label" class="fw-semibold">{{ __('message.pricing_trial_enable') }}</span>
                <Tooltip :message="__('message.pricing_trial_help')" size="small" />
            </div>
            <!-- The switch also reports a value set from outside (Discard): only a real change turns the trial on or off -->
            <Switch name="trial_on" :value="on" :onChange="v => v !== on && p.setTrial(v)" labelledby="trial_on_label" />
        </div>
        <div v-if="on" class="col-md-4">
            <TextField id="trial-days" name="trial_days" type="number" inputmode="numeric" autocomplete="off" :label="__('message.pricing_trial_length')" :suffix="__('message.days')"
                       :error="p.problemAt('trial-days', tried) ?? undefined" :value="String(trial.days ?? '')" :onChange="v => (trial.days = v === '' ? '' : Number(v))" />
        </div>
    </section>
    <FeatureTab v-if="on" :p="p" :tried="tried" trialOnly @remove="f => emit('remove', f)" @copy-trial="r => emit('copy-trial', r)" />
</template>

<script setup>
import { computed } from 'vue'
import TextField from '@/components/Reusable/FormField/TextField.vue'
import Switch from '@/components/Reusable/FormField/Switch.vue'
import FeatureTab from './FeatureTab.vue'
import Tooltip from '@/components/Reusable/Tooltip.vue'

const props = defineProps({
    p:     { type: Object, required: true }, // usePricing
    tried: { type: Boolean, default: false },
})
const emit = defineEmits(['remove', 'copy-trial'])
const p = props.p
const trial = computed(() => p.trial.value)
const on = computed(() => !!trial.value?.status)
</script>
