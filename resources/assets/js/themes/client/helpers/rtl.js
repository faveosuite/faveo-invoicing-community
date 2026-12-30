/**
 * Whether a language is written right to left -- the JS twin of the PHP helper isRtlLocale().
 *
 * Components used to ask `language === 'ar'`, so Arabic was the only language that was ever laid out right
 * to left; Urdu, Persian, Hebrew and the others stayed left-to-right. Matches on the primary language
 * subtag (`ar`, `ar-SA`, `ur_PK`, `he-IL`).
 *
 * Lives in its own file, not in extraLogics.js: many specs replace that whole module with a fixed list of
 * mocks, and a layout helper has no business disappearing with them.
 *
 * @param {string} language  a locale / language code
 * @return {boolean}
 */
export const isRtlLanguage = (language) => {

	const primary = String(language || '').split(/[-_]/)[0].toLowerCase();

	// Arabic, Hebrew (`iw` is its legacy code), Persian and Dari, Urdu, Pashto, Sindhi, Uyghur, Yiddish,
	// Divehi, Central Kurdish. Kurdish `ku` is left out on purpose: it is written in Latin script.
	return ['ar', 'he', 'iw', 'fa', 'prs', 'ur', 'ps', 'sd', 'ug', 'yi', 'dv', 'ckb'].includes(primary);
};

export default isRtlLanguage;
