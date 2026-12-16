<template>
    <section class="card card-light pp-card">
        <div class="card-header pp-pad pp-row">
            <h2>{{ __('message.pricing_free_trial') }}</h2>
            <div class="pp-row ms-auto">
                <b id="trial_on_label" role="button" tabindex="-1" @click="p.setTrial(!on)">{{ __('message.pricing_trial_enable') }}</b>
                <!-- The switch also reports a value set from outside (Discard): only a real change turns the trial on or off -->
                <Switch name="trial_on" :value="on" :onChange="v => v !== on && p.setTrial(v)" labelledby="trial_on_label" />
            </div>
        </div>
        <div v-if="on" class="pp-pad pp-row">
            <label for="trial-days" class="mb-0">{{ __('message.pricing_trial_length') }}</label>
            <TextField id="trial-days" name="trial_days" type="number" inputmode="numeric" classname="mb-0" inputClass="text-end" autocomplete="off" :inputStyle="{ width: '110px' }"
                       :error="p.problemAt('trial-days', tried) ?? undefined" :value="String(trial.days ?? '')" :onChange="v => (trial.days = v === '' ? '' : Number(v))" />
            <span>{{ __('message.pricing_trial_days_hint') }}</span>
        </div>
        <p v-else class="pp-pad m-0">{{ __('message.pricing_trial_off_help') }}</p>
    </section>
    <FeatureTab v-if="on" :p="p" :tried="tried" trialOnly @remove="f => emit('remove', f)" @copy-trial="r => emit('copy-trial', r)" />
</template>

<script setup>
import { computed } from 'vue'
import TextField from '@/components/Reusable/FormField/TextField.vue'
import Switch from '@/components/Reusable/FormField/Switch.vue'
import FeatureTab from './FeatureTab.vue'

const props = defineProps({
    p:     { type: Object, required: true }, // usePricing
    tried: { type: Boolean, default: false },
})
const emit = defineEmits(['remove', 'copy-trial'])
const p = props.p
const trial = computed(() => p.trial.value)
const on = computed(() => !!trial.value?.status)
</script>
