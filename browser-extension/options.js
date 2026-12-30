/**
 * FreeITSM Watchtower — Options Page
 */

document.addEventListener('DOMContentLoaded', async () => {
    // Load saved settings
    const settings = await chrome.storage.sync.get({
        serverUrl: '',
        apiKey: '',
        pollInterval: 5,
        scope: ''
    });

    document.getElementById('serverUrl').value = settings.serverUrl;
    document.getElementById('apiKey').value = settings.apiKey;
    document.getElementById('pollInterval').value = settings.pollInterval;
    // New set-ups start on Mine; someone already using the extension keeps Everything, as before.
    document.getElementById('scope').value = settings.scope || (settings.apiKey ? 'all' : 'mine');

    // Cards: whatever FreeITSM last sent (6.1+), ticked unless hidden. Saved as soon as changed.
    renderCardList();
    document.getElementById('cardList').addEventListener('change', async () => {
        const hiddenCards = Array.from(document.querySelectorAll('#cardList input[data-card]')).filter(c => !c.checked).map(c => c.dataset.card);
        await chrome.storage.sync.set({ hiddenCards });
        showStatus(setupMessage('cards_saved'), 'success');
    });

    // Connect: FreeITSM makes this person's own key and hands it back to connected.html.
    document.getElementById('connectBtn').addEventListener('click', async () => {
        const serverUrl = document.getElementById('serverUrl').value.trim().replace(/\/+$/, '');
        if (!serverUrl) {
            showStatus(setupMessage('enter_address'), 'error');
            return;
        }
        // TRAP: the permission request must be the first await (it needs the click).
        if (!await requestServerAccess(serverUrl)) {
            showStatus(setupMessage('allow_access'), 'error');
            return;
        }
        const state = randomState();
        await chrome.storage.local.set({ pendingConnect: { state, serverUrl, scope: document.getElementById('scope').value, at: Date.now() } });
        const browser = navigator.userAgent.includes('Edg/') ? 'Edge' : 'Chrome';
        const url = serverUrl + '/watchtower/connect.php?return=' + encodeURIComponent(chrome.runtime.getURL('connected.html'))
            + '&state=' + encodeURIComponent(state) + '&browser=' + encodeURIComponent(browser);
        chrome.tabs.create({ url });
        showStatus(setupMessage('finish_connect'), 'testing');
    });

    // Toggle API key visibility
    document.getElementById('toggleKey').addEventListener('click', () => {
        const input = document.getElementById('apiKey');
        input.type = input.type === 'password' ? 'text' : 'password';
    });

    // Save
    document.getElementById('saveBtn').addEventListener('click', async () => {
        const serverUrl = document.getElementById('serverUrl').value.trim().replace(/\/+$/, '');
        const apiKey = document.getElementById('apiKey').value.trim();
        const pollInterval = parseInt(document.getElementById('pollInterval').value, 10);

        if (!serverUrl) {
            showStatus(setupMessage('enter_url'), 'error');
            return;
        }

        if (!apiKey) {
            showStatus(setupMessage('enter_key'), 'error');
            return;
        }

        if (!await requestServerAccess(serverUrl)) {
            showStatus(setupMessage('save_access'), 'error');
            return;
        }

        await chrome.storage.sync.set({ serverUrl, apiKey, pollInterval, scope: document.getElementById('scope').value });
        showStatus(setupMessage('saved') + httpWarning(serverUrl), 'success');
    });

    // Test connection
    document.getElementById('testBtn').addEventListener('click', async () => {
        const serverUrl = document.getElementById('serverUrl').value.trim().replace(/\/+$/, '');
        const apiKey = document.getElementById('apiKey').value.trim();

        if (!serverUrl || !apiKey) {
            showStatus(setupMessage('enter_both'), 'error');
            return;
        }

        if (!await requestServerAccess(serverUrl)) {
            showStatus(setupMessage('allow_access'), 'error');
            return;
        }

        showStatus(setupMessage('testing'), 'testing');

        const url = serverUrl + '/api/watchtower/get_dashboard_ext.php?scope=' + encodeURIComponent(document.getElementById('scope').value);

        try {
            const response = await fetch(url, {
                method: 'GET',
                headers: { 'Authorization': apiKey }
            });

            if (response.status === 401) {
                showStatus(setupMessage('key_missing'), 'error');
                return;
            }

            if (response.status === 403) {
                // The server says why (an agent's key, an old shared key past its date, not allowed).
                const body = await response.json().catch(() => ({}));
                showStatus(setupMessage('failed', body.error || setupMessage('key_invalid')), 'error');
                return;
            }

            if (response.status === 429) {
                showStatus(setupMessage('rate_limited'), 'error');
                return;
            }

            if (!response.ok) {
                showStatus(setupMessage('http_error', response.status), 'error');
                return;
            }

            const data = await response.json();

            if (data.success) {
                showStatus(setupMessage('test_success'), 'success');
            } else {
                showStatus(setupMessage('server_error', data.error || setupMessage('unknown')), 'error');
            }
        } catch (err) {
            showStatus(setupMessage('connection_failed', err.message), 'error');
        }
    });
});

/**
 * Asks the browser for access to this one server only (for example https://helpdesk.example.com/*).
 * TRAP: must be the FIRST await in a click handler - Chrome only shows the prompt during a user gesture.
 * Store reviewers reject (or slow-review) an extension that asks for every website up front, so the
 * manifest lists https/http as OPTIONAL and the user grants their own server here.
 */
async function requestServerAccess(serverUrl) {
    let origin;
    try {
        const u = new URL(serverUrl);
        if (u.protocol !== 'https:' && u.protocol !== 'http:') return false;
        origin = u.origin + '/*';
    } catch (e) {
        return false;
    }
    try {
        return await chrome.permissions.request({ origins: [origin] });
    } catch (e) {
        return false;
    }
}

/** The card ticks: from the last summary FreeITSM sent, so they match that server. */
async function renderCardList() {
    const box = document.getElementById('cardList');
    const { dashboardData } = await chrome.storage.local.get('dashboardData');
    const { hiddenCards } = await chrome.storage.sync.get({ hiddenCards: [] });
    const cards = dashboardData && Array.isArray(dashboardData.ext_cards) ? dashboardData.ext_cards : null;
    box.textContent = '';
    if (!cards) {
        const p = document.createElement('div');
        p.className = 'empty';
        p.textContent = setupMessage('choose_cards');
        box.appendChild(p);
        return;
    }
    cards.forEach(c => {
        const label = document.createElement('label');
        label.className = 'card-toggle';
        const input = document.createElement('input');
        input.type = 'checkbox';
        input.className = 'card-input';
        input.setAttribute('role', 'switch');
        input.dataset.card = c.id;
        input.checked = !hiddenCards.includes(c.id);
        const sw = document.createElement('span');
        sw.className = 'card-switch';
        const name = document.createElement('span');
        name.className = 'card-name';
        name.textContent = c.title;
        label.append(input, sw, name);
        box.appendChild(label);
    });
}

/** A random value the Connect round trip must bring back, so only the tab this page opened can connect. */
function randomState() {
    const b = new Uint8Array(24);
    crypto.getRandomValues(b);
    return Array.from(b, x => x.toString(16).padStart(2, '0')).join('');
}

/** Warning shown with the save message when the server address is plain http. */
function httpWarning(serverUrl) {
    return serverUrl.toLowerCase().startsWith('http://')
        ? ' ' + setupMessage('http_warning')
        : '';
}

/** Shows a success or error message under the settings form. */
function showStatus(msg, type) {
    const el = document.getElementById('statusMsg');
    el.textContent = msg;
    el.className = 'status-msg ' + type;
}
