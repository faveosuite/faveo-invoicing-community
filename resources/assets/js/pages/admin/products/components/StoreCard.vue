<template>
    <!-- Where the product is sold and how it's bought: the store's questions, each explained in its tooltip -->
    <div class="card card-light mb-4">
        <div class="card-header">
            <h4 class="card-title"><i class="fas fa-store text-muted me-2" aria-hidden="true"></i>{{ __('message.store_title') }}</h4>
        </div>
        <div class="card-body">
            <!-- Two columns, the checkboxes under the questions, so everything lines up -->
            <div class="row g-3">
                <div class="col-md-6">
                    <RadioButton name="store_shown" :label="__('message.store_show')" :hint="__('message.store_show_help')" classname="mb-0"
                                 :value="form.hidden ? 'hidden' : 'shown'" :onChange="v => (form.hidden = v === 'hidden')"
                                 :options="[{ name: __('message.store_shown'), value: 'shown' }, { name: __('message.store_hidden'), value: 'hidden' }]" />
                </div>
                <div class="col-md-6">
                    <RadioButton name="store_buy" :label="__('message.store_buy')" :hint="__('message.store_buy_help')" classname="mb-0"
                                 :value="form.add_to_contact ? 'contact' : 'online'" :onChange="v => (form.add_to_contact = v === 'contact')"
                                 :options="[{ name: __('message.store_buy_online'), value: 'online' }, { name: __('message.store_buy_contact'), value: 'contact' }]" />
                </div>
                <!-- The dark "Most popular" card: only for what's listed -->
                <div class="col-md-6">
                    <div v-if="!form.hidden" class="d-flex align-items-center gap-1">
                        <Checkbox name="highlight" :label="__('message.store_popular')" :value="form.highlight" :onChange="v => (form.highlight = v)" classname="mb-0" />
                        <Tooltip :message="__('message.store_popular_help')" />
                    </div>
                </div>
                <!-- Saved the other way round: invoice_hidden is "not offered to admins" -->
                <div class="col-md-6">
                    <div class="d-flex align-items-center gap-1">
                        <Checkbox name="invoice_offered" :label="__('message.store_admin_invoice')" :value="!form.invoice_hidden" :onChange="v => (form.invoice_hidden = !v)" classname="mb-0" />
                        <Tooltip :message="__('message.store_admin_invoice_help')" />
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>

<script setup>
import Checkbox from '@/components/Reusable/FormField/Checkbox.vue'
import RadioButton from '@/components/Reusable/FormField/RadioButton.vue'
import Tooltip from '@/components/Reusable/Tooltip.vue'

// The product form, shared with the page: this card edits hidden, add_to_contact, highlight and invoice_hidden
const form = defineModel('form', { type: Object, required: true })
</script>
