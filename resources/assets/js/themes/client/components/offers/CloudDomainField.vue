<template>
    <!-- The cloud site name, with the domain it will live under shown at the end of the box.
         Used by the free-trial modal and the store's cloud order modal. -->
    <ClientField name="domain" :label="__('message.cloud_field_label')" :placeholder="__('message.cloud_domain')"
                 :modelValue="modelValue" :error="error" autocomplete="off" :spellcheck="false"
                 @update:modelValue="$emit('update:modelValue', $event)" @keyup.enter="$emit('enter')">
        <template #append>
            <span class="relative -ms-1 flex max-w-[55%] items-center truncate rounded-e-[4px] bg-portal-header px-3 text-[13px] font-semibold text-portal-btn-fg">.{{ subdomain }}</span>
        </template>
    </ClientField>
</template>

<script setup>
defineProps({
    modelValue: { type: String, default: '' },
    error:      { type: String, default: undefined },
    subdomain:  { type: String, default: '' },
})
defineEmits(['update:modelValue', 'enter'])
</script>
