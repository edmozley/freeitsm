<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/** Run the shipped composer and reader in Chrome. No server, login or real clipboard needed. */
require __DIR__ . '/support/ticket-workspace-browser.php';

$html = '<!doctype html><meta charset="utf-8"><style>'
    . file_get_contents(__DIR__ . '/../assets/css/note-code.css')
    . '.note-editor { white-space: pre-wrap; }</style>'
    . '<pre id="result">RUNNING</pre><div class="note-editor" contenteditable="true"></div><div id="view"></div>'
    . '<script>window.t = key => key;</script><script>'
    . file_get_contents(__DIR__ . '/../assets/js/note-images.js') . '</script>' . <<<'JS'
<script>
(async function () {
    const results = [];
    const check = (label, pass) => results.push({label, pass: !!pass});
    try {
        const box = document.querySelector('.note-editor');
        const view = document.getElementById('view');
        const editor = NoteImages.attachEditor(box);
        const docs = [{id: 42, original_name: 'zz.png', kind: 'file'}];
        const url = d => '#picture-' + d.id;
        const command = "printf '%s' '<b>literal</b> [image:42]'\n\tcat < input > result && echo done";
        const text = 'Start\n```sh\n' + command + '\n```\nEnd [image:42]';
        editor.load(text, docs, url);
        let input = box.querySelector('textarea');
        check('code is editable with indentation', input && input.value === command);
        check('only the marker outside code is a picture', box.querySelectorAll('img').length === 1);
        check('open and save preserves the text', editor.serialize().text === text);
        const data = new DataTransfer();
        data.setData('text/plain', 'ZZ pasted');
        const paste = new ClipboardEvent('paste', {clipboardData: data, bubbles: true, cancelable: true});
        check('the note does not intercept pasting into code', input.dispatchEvent(paste));
        const body = NoteImages.render(text, docs, {url});
        view.innerHTML = body.html;
        check('commands render as text, never HTML', !view.querySelector('b') && view.querySelector('code').textContent === command);
        check('reader keeps the real picture', view.querySelectorAll('img').length === 1 && body.used[42]);
        let copied;
        window.copyToClipboard = async value => { copied = value; return true; };
        view.querySelector('button').click();
        await Promise.resolve();
        check('copy gets only the literal command', copied === command);
        const paired = text + '\n' + text;
        editor.load(paired, docs, url);
        check('several blocks stay separate', box.querySelectorAll('textarea').length === 2 && editor.serialize().text === paired);
        editor.load(text, docs, url);
        input = box.querySelector('textarea');
        input.value = 'echo "```"\n\n';
        const updated = editor.serialize().text;
        editor.load(updated, docs, url);
        check('longer fences and final blank lines survive', box.querySelector('textarea').value === 'echo "```"\n\n');
        editor.load('echo one\n  echo two', [], url);
        box.focus();
        const sel = getSelection();
        sel.selectAllChildren(box);
        editor.insertCode();
        check('turn selected lines into code', box.querySelector('textarea').value === 'echo one\n  echo two');
        box.querySelector('button:last-child').click();
        check('convert back to plain text', editor.serialize().text === 'echo one\n  echo two');
        editor.clear();
        editor.insertCode();
        check('empty block has focus and saves no scaffolding', document.activeElement === box.querySelector('textarea') && !editor.serialize().text);
        box.querySelector('textarea').value = 'Get-Service | Sort-Object Name';
        box.querySelector('button').click();
        document.execCommand('insertText', false, 'More text');
        check('resume prose below code', editor.serialize().text === '```\nGet-Service | Sort-Object Name\n```\nMore text');
        const unfinished = '```\n<b>unfinished';
        view.innerHTML = NoteImages.render(unfinished, [], {url}).html;
        check('unmatched fence remains plain text', view.textContent === unfinished && !view.querySelector('b'));
    } catch (e) {
        results.push({label: e.message, pass: false});
    }
    document.getElementById('result').textContent = JSON.stringify(results);
})();
</script>
JS;

exit(ticketWorkspaceBrowser(['index.html' => $html]));
