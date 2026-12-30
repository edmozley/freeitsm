// These pages run before a server or analyst language is available. Use the
// browser's packaged translations even offline, never text from the server.
function setupMessage(key, detail) {
    const message = chrome.i18n.getMessage(key);
    return detail === undefined ? message : message.replace('{detail}', () => String(detail));
}

document.documentElement.lang = chrome.i18n.getUILanguage();
document.querySelectorAll('[data-i18n]').forEach(el => {
    el.textContent = setupMessage(el.dataset.i18n);
});
document.querySelectorAll('[data-i18n-placeholder]').forEach(el => {
    el.placeholder = setupMessage(el.dataset.i18nPlaceholder);
});
document.querySelectorAll('[data-i18n-title]').forEach(el => {
    el.title = setupMessage(el.dataset.i18nTitle);
});
