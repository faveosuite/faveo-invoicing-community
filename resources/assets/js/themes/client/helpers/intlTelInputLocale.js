import * as locales from 'intl-tel-input/locale';

// app language codes that are not the BCP-47 tag intl-tel-input's locales use
const LANGUAGE_ALIASES = {
	kr: 'ko',
	bsn: 'bs',
	'zh-hans': 'zh',
	'zh-hant': 'zh',
	'en-gb': 'en',
};

// country names come from the browser's Intl.DisplayNames, so the region/script variants matter there
const COUNTRY_NAME_LOCALES = {
	'zh-hans': 'zh-Hans',
	'zh-hant': 'zh-Hant',
	'en-gb': 'en-GB',
};

// intl-tel-input's translation options for the app language, falling back to English when the library has no locale for it
export function getIntlTelInputLocale(appLanguage) {
	const code = LANGUAGE_ALIASES[appLanguage] || appLanguage;
	const uiTranslations = locales[code] || locales.en;
	const countryNameLocale = locales[code] ? (COUNTRY_NAME_LOCALES[appLanguage] || code) : 'en';

	return { uiTranslations, countryNameLocale };
}
