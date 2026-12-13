<template>
    <!-- The free trial: a switch and its length. The only place a trial is set; a feature's value
         during the trial is set on that feature. -->
    <div>
        <div class="d-flex align-items-center gap-2">
            <Switch name="trial_on" :value="!!trial?.status" labelledby="trial_on_label" :onChange="on => on !== !!trial?.status && emit('toggle', on)" />
            <span id="trial_on_label" class="fw-bold">{{ __('message.pricing_offer_trial') }}</span>
        </div>
        <template v-if="trial?.status">
            <div class="row mt-3">
                <div class="col-md-6">
                    <TextField name="trial_days" type="number" inputmode="numeric" :label="__('message.pricing_trial_days')" :error="invalidDays ? __('message.pricing_trial_days_range') : undefined"
                               :value="String(trial.days ?? '')"
                               :onChange="v => (trial.days = v === '' ? '' : Number(v))" />
                </div>
            </div>
            <p class="text-muted small mb-0">{{ __('message.pricing_trial_help') }}</p>
            <p class="text-muted small mb-0 mt-1">{{ __('message.pricing_trial_values_where') }}</p>
        </template>
    </div>
</template>

<script setup>
import Switch from '@/components/Reusable/FormField/Switch.vue'
import TextField from '@/components/Reusable/FormField/TextField.vue'

defineProps({
    trial:       { type: Object, default: null },
    invalidDays: { type: Boolean, default: false },
})
const emit = defineEmits(['toggle'])
</script>
