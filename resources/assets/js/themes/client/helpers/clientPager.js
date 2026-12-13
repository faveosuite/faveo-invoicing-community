/**
 * Options for the client panel's <uib-pagination> (v-pagination-3).
 *
 * ONE object, imported by the eight client pagers, because it is configuration rather
 * than markup: the day the chevrons or the chunk size change, they change once.
 *
 * `texts` is why this exists. The library's defaults are ASCII: `<` `>` for the page
 * steps and `<<` `>>` for the chunk steps, which render as literal angle brackets next to
 * the page numbers. These are the real glyphs.
 *
 * 🔴 `hideCount` is true on purpose. The count line is built from the library's OWN
 * English template -- "Showing {from} to {to} of {count} records|{count} records|One
 * record" -- and nothing translates it, so every non-English client panel was showing an
 * English sentence under its pager. The page buttons already say where you are. Restoring
 * it means composing that string from lang keys, which needs a decision about word order
 * rather than a config flag.
 *
 * `chunksNavigation: 'scroll'` keeps the window of page numbers moving with the current
 * page instead of jumping a chunk at a time.
 */
export const CLIENT_PAGER_OPTIONS = {

	chunk : 3,

	chunksNavigation : 'scroll',

	hideCount : true,

	texts : {

		prevPage  : '‹',

		nextPage  : '›',

		prevChunk : '«',

		nextChunk : '»',
	},
};
