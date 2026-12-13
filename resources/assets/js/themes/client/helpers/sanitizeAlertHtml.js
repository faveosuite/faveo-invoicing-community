import DOMPurify from 'dompurify';

/**
 * Alert text is shown with v-html (alerts may carry a link or bold text), and some of it is not ours: a server error that
 * echoes request data, or a `?error=` / `?success=` read from the address bar. Raw, an `<img src=x onerror=...>` in it runs in
 * the signed-in user's session. Scripts, event handlers and `javascript:` urls are stripped; harmless markup stays.
 *
 * @param {*} message alert text, possibly containing HTML
 * @return {string} markup that is safe to render
 */
export const sanitizeAlertHtml = (message) => {
	if (message === null || message === undefined) return '';

	return DOMPurify.sanitize(String(message), {
		FORBID_TAGS: ['style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'form', 'input', 'button', 'textarea', 'select', 'meta', 'link', 'base'],
		FORBID_ATTR: ['srcdoc', 'formaction', 'style'],
	});
};

/**
 * Text that arrived from the address bar is only ever words: markup in it is dropped (its text is kept), so a crafted link cannot
 * put its own buttons, images or links into the page.
 *
 * @param {*} text value of a url parameter
 * @return {string} the text with every tag removed
 */
export const toPlainAlertText = (text) => {
	if (text === null || text === undefined) return '';

	return DOMPurify.sanitize(String(text), { ALLOWED_TAGS: [], ALLOWED_ATTR: [] });
};
