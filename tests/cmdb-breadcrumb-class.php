<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * The class in a CI's breadcrumb opens the list on that class. Runs the shipped
 * breadcrumbHtml() from cmdb/object.js and readUrlState() from cmdb/browse.js in Chrome,
 * so the link and the list are checked against each other. No database.
 *
 * The breadcrumb linked to ./#class-20, but the list reads its class from ?class=
 * (its URL state since the filters and columns came in), so the link opened the list
 * on no class at all.
 * Control: put the #class- link back and the class check fails.
 */
require __DIR__ . '/support/ticket-workspace-browser.php';

$root = dirname(__DIR__);
$code = '';
foreach (['cmdb/object.js' => ['esc', 'breadcrumbHtml'], 'cmdb/browse.js' => ['readUrlState']] as $file => $names) {
    $source = (string)file_get_contents("$root/$file");
    foreach ($names as $name) {
        if (!preg_match('/^(?:async )?function ' . preg_quote($name, '/') . '\([^\n]*\).*?^\}/ms', $source, $match)) {
            throw new RuntimeException("Cannot find $name in $file");
        }
        $code .= $match[0] . "\n";
    }
}
// readUrlState() caps the columns with the list's own constant.
if (!preg_match('/^const MAX_COLUMNS = [^;]+;/m', (string)file_get_contents("$root/cmdb/browse.js"), $match)) {
    throw new RuntimeException('Cannot find MAX_COLUMNS in cmdb/browse.js');
}
$code .= $match[0] . "\n";

$html = '<!doctype html><html><head><meta charset="utf-8"></head><body><div id="crumb"></div><pre id="result">RUNNING</pre><script>'
    . "window.t = k => k;\nlet obj = {id: 5, name: 'ZZ SW01', class_id: 20, class_name: 'ZZ Network devices', parent_id: null};\n"
    . $code . <<<'JS'
const checks = [], check = (label, pass, detail) => checks.push({label, pass: !!pass, detail});
try {
    document.getElementById('crumb').innerHTML = breadcrumbHtml();
    const link = [...document.querySelectorAll('#crumb a')].find(a => a.textContent === 'ZZ Network devices');
    // Where the link leads from a CI's page, cmdb/object.php?id=5.
    const to = new URL(link.getAttribute('href'), 'https://itsm.example/cmdb/object.php?id=5');
    check('the class links to the CMDB list', to.pathname === '/cmdb/', to.href);
    history.replaceState(null, '', to.search + to.hash);
    check('...and the list opens on that class', readUrlState().classId === 20, JSON.stringify(readUrlState()));
} catch (error) { check('the page ran without errors', false, String(error)); }
document.getElementById('result').textContent = JSON.stringify(checks);
JS
    . '</script></body></html>';
exit(ticketWorkspaceBrowser(['index.html' => $html]));
