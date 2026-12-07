/**
 * FreeITSM Watchtower - the end of Connect.
 *
 * FreeITSM's Allow page (watchtower/connect.php) sends the browser here with the person's
 * own key in the address fragment (#key=...&state=...), which never reaches any server.
 * The state must match the one the options page stored when it opened the tab, and be
 * recent - so only a Connect started from this extension's own settings can set the key.
 */
(async () => {
    const msg = document.getElementById('msg');
    const say = (text, cls) => { msg.textContent = text; msg.className = cls || ''; };
    const params = new URLSearchParams(location.hash.slice(1));
    // Take the key out of the address bar and history straight away.
    history.replaceState(null, '', location.pathname);

    const { pendingConnect } = await chrome.storage.local.get('pendingConnect');
    await chrome.storage.local.remove('pendingConnect');
    const fresh = pendingConnect && (Date.now() - pendingConnect.at) < 30 * 60 * 1000;

    if (!fresh || !params.get('state') || params.get('state') !== pendingConnect.state) {
        say('This did not come from a Connect started in the extension settings, so nothing was changed. Open the settings and click Connect again.', 'bad');
        return;
    }
    if (params.get('cancelled')) {
        say('Not connected - you chose Cancel. You can close this tab.', '');
        return;
    }
    const key = params.get('key') || '';
    if (!/^fext_[0-9a-f]{48}$/.test(key)) {
        say('FreeITSM did not send a connection. Open the settings and click Connect again.', 'bad');
        return;
    }
    await chrome.storage.sync.set({ serverUrl: pendingConnect.serverUrl, apiKey: key, scope: pendingConnect.scope || 'mine' });
    chrome.runtime.sendMessage({ action: 'refresh' });
    say('Connected. Your Watchtower summary is in the toolbar - you can close this tab.', 'ok');
})();
