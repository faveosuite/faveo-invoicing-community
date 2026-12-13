<!--
	The spinner a Modal draws over its own body while `busy` is set.

	It sits ON the body rather than replacing it, so a dialog never empties out mid-request: the
	admin keeps seeing the licence code they typed, or the plugin name they are about to
	deactivate, while the round trip is in flight (sheet "UI Feedback After Beta 1" #11).

	⚠️ The geometry is the point of this component, so keep it here rather than inlining it:

	- OPAQUE white, not a wash. A translucent ground left the body text ghosting through at
	  partial opacity next to the spinner, which reads as a rendering fault rather than a busy
	  state. The content stays MOUNTED underneath -- that is what stops the dialog collapsing and
	  losing what the admin typed -- it is simply not shown while the request runs.

	- the spinner stays at the stock 60px, the same size every other loader in this app uses.
	  Shrinking it to fit a short body was the wrong lever: Modal reserves height instead
	  (min-h while busy), so the ring has room without being made small here.

	- `inset-0`, covering the body EDGE TO EDGE. It was inset by 8px at first, which left an
	  uncovered ring: the body text starts flush against the body's own edge, so the left sliver
	  of the first character showed past the overlay -- a stray "C" floating beside the spinner.
	  The inset was never what kept the spinner off the rules either; the reserved height is.
	  With min-h-[120px] and a 60px ring there is 30px of clear white above and below it.
-->
<template>

	<div class="absolute inset-0 z-10 flex items-center justify-center bg-white"
	     role="status" :aria-label="lang('loading')">

		<loader :animation-duration="4000" color="#3c8dbc" :size="60" />
	</div>
</template>

<script setup>

	import { lang } from '../../helpers/common';
</script>
