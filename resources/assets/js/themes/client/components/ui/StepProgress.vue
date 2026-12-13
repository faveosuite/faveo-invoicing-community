<template>
    <!-- Step progress: icon circles joined by a line; a tick once a step is done.
         Width comes from the caller's class (e.g. max-w-[18rem]). -->
    <ol class="mx-auto flex list-none items-start p-0" :aria-label="label || undefined">
        <template v-for="(s, i) in steps" :key="s.key">
            <li v-if="i > 0" class="mt-[17px] h-0.5 grow rounded-full"
                :class="steps[i - 1].done ? 'bg-state-ok' : 'bg-rule-soft'" aria-hidden="true"></li>
            <li class="flex w-[4.5rem] shrink-0 flex-col items-center text-center"
                :aria-current="s.active ? 'step' : undefined">
                <span class="mb-2 inline-flex size-9 items-center justify-center rounded-full"
                      :class="s.done ? 'bg-state-ok text-white' : s.active ? 'bg-portal-header text-white ring-4 ring-portal-header/20' : 'border-2 border-solid border-rule text-ink-3'">
                    <i :class="s.done ? 'fas fa-check' : s.icon" aria-hidden="true"></i>
                </span>
                <span class="text-[13px] leading-tight font-semibold" :class="s.done ? 'text-state-ok-ink' : s.active ? 'text-ink-1' : 'text-ink-3'">{{ s.label }}<span v-if="s.done" class="sr-only"> ({{ __('message.completed') }})</span></span>
            </li>
        </template>
    </ol>
</template>

<script setup>
// steps: [{ key, label, icon, done, active }]
defineProps({
    steps: { type: Array, required: true },
    label: { type: String, default: '' },
})
</script>
