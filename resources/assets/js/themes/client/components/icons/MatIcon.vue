<template>

	<!-- classic Material Icons (outlined) inline SVG — the app-wide FA
	     replacement. Non-fa tokens in the icon string (sizes, colors,
	     modifiers like fa-spin) carry over as classes; unmapped names
	     (brand icons, plugin-supplied classes) keep the FA font icon. -->
	<svg v-if="paths" :class="['m-icon', 'm-' + name, extraClasses, uprightClass]" viewBox="0 0 24 24"
		width="1em" height="1em" fill="currentColor" aria-hidden="true" focusable="false">
		<path v-for="(d, i) in paths" :key="i" :d="d"/>
	</svg>

	<i v-else :class="icon" aria-hidden="true"></i>
</template>

<script setup>

import { computed } from 'vue';

import ICONS from './matIcons';

// style prefixes are consumed; anything else (utilities, fa-spin/fa-fw…) stays on the svg
const STYLE_TOKENS = new Set(['fa', 'fas', 'far', 'fal', 'fab', 'fa-solid', 'fa-regular', 'fa-light', 'fa-thin', 'fa-duotone', 'fa-brands', 'nav-icon']);
const MODIFIERS = new Set(['fa-fw', 'fa-spin', 'fa-pulse', 'fa-beat', 'fa-fade', 'fa-bounce', 'fa-shake',
	'fa-flip-horizontal', 'fa-flip-vertical', 'fa-flip-both', 'fa-rotate-90', 'fa-rotate-180', 'fa-rotate-270',
	'fa-pull-left', 'fa-pull-right', 'fa-inverse', 'fa-border', 'fa-li', 'fa-ul',
	'fa-2xs', 'fa-xs', 'fa-sm', 'fa-lg', 'fa-xl', 'fa-2xl']);
// fa-stack, fa-stack-1x... and the fa-2x... sizes
const isModifier = (token) => MODIFIERS.has(token) || token.startsWith('fa-stack') || /^fa-\d+x$/.test(token);

/* FA classes that position the glyph ABSOLUTELY. They are how the icon font stacks
   layers (fa-stack-1x is `position:absolute; width:100%; text-align:center`), so they
   are harmless on the <i> fallback — but carried onto the inline SVG they take it out
   of flow and paint it on top of whatever sits next to it. Never pass them through.
   Every stock report's icon_class ends in `fa-stack-1x`, so this is not a rare input. */
const FA_POSITIONING_RE = /^fa-(stack(-\d+x)?|li)$/;

const props = defineProps({

	/** full FA class string, e.g. "fas fa-user text-xs" — static or bound.
	 *  Non-string class bindings (object/array) just render the FA fallback. */
	icon : { type : [String, Object, Array], default : '' },
});

const parsed = computed(() => {

	if (typeof props.icon !== 'string') return null;

	const tokens = props.icon.split(/\s+/).filter(Boolean);

	const nameToken = tokens.find(t => t.startsWith('fa-') && !STYLE_TOKENS.has(t) && !isModifier(t));

	if (!nameToken) return null;

	return {
		name : nameToken.slice(3),
		extras : tokens.filter(t => t !== nameToken && !STYLE_TOKENS.has(t) && !FA_POSITIONING_RE.test(t)).join(' '),
	};
});

const name = computed(() => parsed.value ? parsed.value.name : '');

const extraClasses = computed(() => parsed.value ? parsed.value.extras : '');

const paths = computed(() => parsed.value ? ICONS[parsed.value.name] || null : null);

/** the rocket glyph is drawn pointing up-right at 45 degrees, so it never looked symmetric beside the upright icons around it (Release);
 *  turned back 45 degrees it points straight up, with the fins either side of it. Every <mat-icon> rocket gets it, wherever it is used. */
const uprightClass = computed(() => name.value === 'rocket' ? '-rotate-45' : '');
</script>
