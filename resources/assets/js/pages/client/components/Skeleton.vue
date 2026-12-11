<template>
    <!-- Grey placeholders shaped like the page that is loading (the page puts empty .skel blocks in
         the slot, so screen readers hear only "Loading…"). Classes land on this box, for the layout. -->
    <div class="skeleton" aria-busy="true">
        <span class="visually-hidden" role="status">{{ __('message.loading') }}</span>
        <slot />
    </div>
</template>
