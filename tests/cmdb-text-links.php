<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * A web address in a CMDB text property is a link, and the value can still be edited.
 * Runs the shipped propCard() / propValueHtml() / linkifiedText() / wireProps() /
 * beginEdit() from cmdb/object.js in Chrome. No database.
 *
 * A documentation_url property used to be plain text, and a click on it opened the
 * editor. Now the address opens in a new tab, and a pencil beside it - or a click on the
 * rest of the field - edits it, with the address as typed. Only http(s) becomes a link;
 * a javascript: address and markup stay text.
 * Control: drop the 'text' branch in propValueHtml() and the link and pencil checks fail.
 */
require __DIR__ . '/support/ticket-workspace-browser.php';

$root = dirname(__DIR__);
$source = file_get_contents($root . '/cmdb/object.js');
if ($source === false) throw new RuntimeException('Cannot read cmdb/object.js.');
$code = '';
foreach (['esc', 'dateOnly', 'propCard', 'propValueHtml', 'linkifiedText', 'wireProps', 'beginEdit'] as $name) {
    if (!preg_match('/^(?:async )?function ' . preg_quote($name, '/') . '\([^\n]*\).*?^\}/ms', $source, $match)) {
        throw new RuntimeException('Cannot find CMDB function: ' . $name);
    }
    $code .= $match[0] . "\n";
}

$html = '<!doctype html><html><head><meta charset="utf-8"></head><body><div id="props"></div><pre id="result">RUNNING</pre><script>' . <<<'JS'
window.t = (key, p) => key + (p && p.label ? ':' + p.label : '');
const RECORD_TYPES = new Set(), SEVERITY = {};
const saved = [];
async function saveProperty(p, raw) { saved.push([p.property_id, raw]); }
const props = [
    {property_id: 1, label: 'Documentation URL', property_type: 'text', value: 'https://docs.example.com/wiki/Server_01?a=1&b=2'},
    {property_id: 2, label: 'Rack', property_type: 'text', value: 'Rack 4, Unit 12'},
    {property_id: 3, label: 'Notes', property_type: 'text', value: 'See https://vendor.example/portal. Then call (https://help.example/x).'},
    {property_id: 4, label: 'Wiki', property_type: 'text', value: 'https://en.wikipedia.org/wiki/Foo_(bar)'},
    {property_id: 5, label: 'Danger', property_type: 'text', value: 'javascript:alert(1) <b>bold</b> data:text/html,x'},
];
let obj = {id: 9, name: 'ZZ', parent_id: null, properties: props};
document.getElementById('props').innerHTML = props.map(propCard).join('');
JS
    . $code . <<<'JS'
// Keep the test page where it is: a click on a link in this harness must not navigate.
document.addEventListener('click', e => { if (e.target.closest('a')) e.preventDefault(); }, true);
wireProps();
const checks = [], check = (label, pass, detail) => checks.push({label, pass: !!pass, detail});
const cell = id => document.getElementById('o2p_' + id);
(async () => {
try {
    const a = cell(1).querySelector('a.o2-url');
    check('a URL is a link to that address', !!a && a.getAttribute('href') === 'https://docs.example.com/wiki/Server_01?a=1&b=2', a && a.getAttribute('href'));
    check('...opening in a new tab, without handing over the page', !!a && a.target === '_blank' && a.rel === 'noopener noreferrer', a && (a.target + ' ' + a.rel));
    check('...with an edit button beside it, named for the field', !!cell(1).querySelector('button.o2-edit[aria-label="cmdb.details.edit_value:Documentation URL"]'));
    check('plain text stays text, with no link and no button', !cell(2).querySelector('a, button') && cell(2).textContent === 'Rack 4, Unit 12');

    const links = [...cell(3).querySelectorAll('a.o2-url')].map(x => x.getAttribute('href'));
    check('URLs inside a sentence: the full stop and the closing bracket are not part of them',
        JSON.stringify(links) === JSON.stringify(['https://vendor.example/portal', 'https://help.example/x']), JSON.stringify(links));
    check('...and the text around them is kept', cell(3).textContent.startsWith('See https://vendor.example/portal. Then call (https://help.example/x).'), cell(3).textContent);
    check('a bracket the address opened stays in it', cell(4).querySelector('a.o2-url')?.getAttribute('href') === 'https://en.wikipedia.org/wiki/Foo_(bar)');
    check('javascript:, data: and markup stay text', !cell(5).querySelector('a, b') && cell(5).textContent.includes('<b>bold</b>'));

    a.click();
    check('a click on the link does not open the editor', !cell(1).querySelector('input'));
    cell(1).querySelector('button.o2-edit').click();
    const input = cell(1).querySelector('input');
    check('the pencil opens the editor, with the address as typed', !!input && input.value === 'https://docs.example.com/wiki/Server_01?a=1&b=2', input && input.value);
    input.value = 'https://docs.example.com/new';
    input.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter', bubbles: true}));
    await new Promise(r => setTimeout(r, 0));
    check('...and Enter saves the new address', JSON.stringify(saved) === JSON.stringify([[1, 'https://docs.example.com/new']]), JSON.stringify(saved));

    cell(2).click();
    check('a click on a plain text value still opens its editor', cell(2).querySelector('input')?.value === 'Rack 4, Unit 12');
} catch (error) { check('the page ran without errors', false, String(error)); }
document.getElementById('result').textContent = JSON.stringify(checks);
})();
JS
    . '</script></body></html>';
exit(ticketWorkspaceBrowser(['index.html' => $html]));
