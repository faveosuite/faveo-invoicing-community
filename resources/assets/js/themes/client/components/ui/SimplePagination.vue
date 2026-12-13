<!--
	⚠️ 2026-09-15 -- `:class="[panel === 'client' ? 'btn-custom' : 'btn-primary']"` removed from
	both buttons. Bootstrap's `.btn-primary` and the AdminLTE-era `.btn-custom` are both inert
	(no SPA shell loads Bootstrap CSS), and the button already carries its full appearance in
	utilities on the line above -- so the binding was branching on the panel to apply nothing,
	twice.
-->
<template>

  <!-- dual-class: prototype toolbar pill recipe for agent/admin; the Bootstrap
       btn classes stay alive for the client panel (no Tailwind there) -->
  <div class="simple-pagination flex items-center gap-2 pt-2">

    <button class="inline-flex cursor-pointer items-center gap-1.5 whitespace-nowrap rounded-[6px] border-none bg-[#3da6d7] px-2.5 py-1.5 text-[13px] leading-4 font-medium text-white transition-colors hover:bg-[#2d8fb8] disabled:cursor-not-allowed disabled:opacity-60" @click="onPagination('previous')"
            :style="btnStyle" :disabled="!prev_page">

      <mat-icon icon="fas fa-arrow-left text-[12px]" /> {{ trans('previous') }}
    </button>

    <button class="inline-flex cursor-pointer items-center gap-1.5 whitespace-nowrap rounded-[6px] border-none bg-[#3da6d7] px-2.5 py-1.5 text-[13px] leading-4 font-medium text-white transition-colors hover:bg-[#2d8fb8] disabled:cursor-not-allowed disabled:opacity-60" @click="onPagination('next')"
            :style="btnStyle" :disabled="!next_page">

      {{ trans('next') }} <mat-icon icon="fas fa-arrow-right text-[12px]" />
    </button>
  </div>
</template>

<script>
export default {
  name : 'simple-pagination',
  props : {
    prev_page : { type : [String,null], default : '' },
    next_page : { type : [String,null], default : '' },
    onPagination : { type : Function, default : ()=>{} },
    btnStyle : {type : Object, default : () => ({})},
    panel : { type : String, default : 'agent' }
  }
}
</script>