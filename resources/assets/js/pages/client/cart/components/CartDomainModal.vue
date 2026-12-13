<template>
  <modal :showModal="show" :onClose="() => emit('close')" :showCloseBtn="false">
    <template #title>
      <h2 class="m-0 text-lg font-semibold text-ink-1">{{ __('message.enter_domain_new') }}</h2>
    </template>

    <template #fields>
      <p class="m-0 mb-3 text-sm text-ink-3">{{ __('message.enter_domain_name') }}</p>
      <p v-if="error" class="m-0 mb-3 rounded-md border border-solid border-state-bad-rule bg-state-bad-bg px-3 py-2 text-[13px] text-state-bad-ink" role="alert">{{ error }}</p>
      <ClientField
        v-for="item in items"
        :key="item.id"
        :name="`domain_${item.id}`"
        :label="item.name"
        placeholder="support.example.com…"
        autocomplete="off"
        inputmode="url"
        :spellcheck="false"
        :modelValue="domains[`domain_${item.id}`]"
        :error="errors[`domain_${item.id}`]"
        :required="true"
        @update:modelValue="domains[`domain_${item.id}`] = $event; setFieldError(`domain_${item.id}`, undefined)"
        @keyup.enter="submit"
      />
    </template>

    <template #controls>
      <button type="button" class="client-btn-alt" @click="emit('close')">{{ __('message.cancel') }}</button>
      <button type="button" data-domain-submit class="client-btn" :disabled="submitting" @click="submit">
        <mat-icon v-if="submitting" icon="fas fa-circle-notch fa-spin" />{{ submitting ? __('message.saving') : __('message.proceed_checkout') }}
      </button>
    </template>
  </modal>
</template>

<script setup>
import { ref, watch } from 'vue'
import { useForm } from 'vee-validate'
import { __ } from '@/plugins/i18n'
import { scrollToFirstError } from '@/helpers/formUtils.js'
import { buildCartDomainSchema } from '@/validations/client/cartDomainValidations'

// items: cart items with require_domain = true. Emits `save` with { [itemId]: domain }.
const props = defineProps({
  show:  { type: Boolean, default: false },
  items: { type: Array, default: () => [] },
  // The server's reason a domain was refused; the customer fixes it here
  error: { type: String, default: '' },
})
const emit = defineEmits(['close', 'save'])

// No validationSchema on useForm: it would validate as soon as the fields are
// prefilled and show "required" errors on open. Validate on submit only.
const { errors, setErrors, setFieldError } = useForm()
const domains = ref({})
const submitting = ref(false)

// Prefill with whatever is already saved on each item every time the modal opens.
watch(() => props.show, (open) => {
  if (!open) return
  submitting.value = false
  setErrors({})
  domains.value = Object.fromEntries(props.items.map(i => [`domain_${i.id}`, i.domain || '']))
})

// A refused domain hands the form back to the customer.
watch(() => props.error, (err) => { if (err) submitting.value = false })

function submit() {
  if (submitting.value) return // Enter pressed again while saving
  try {
    buildCartDomainSchema(props.items).validateSync(domains.value, { abortEarly: false })
  } catch (err) {
    const errMap = {}
    err.inner?.forEach(e => { if (e.path && !errMap[e.path]) errMap[e.path] = e.message })
    setErrors(errMap)
    scrollToFirstError()
    return
  }
  submitting.value = true
  emit('save', Object.fromEntries(props.items.map(i => [i.id, domains.value[`domain_${i.id}`].trim()])))
}
</script>
