<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Record previews open on hover as well as on click (discussion #459).
 *
 *   php tests/record-preview-hover.php
 *
 * With Preferences -> "Open record previews when I hover over the badge" on, and
 * only for a mouse on a device that can hover, resting on an ⓘ badge opens its
 * card after a short delay, leaving badge and card closes it after a short grace,
 * and a click pins it. With the preference off - the default - previews stay
 * click-only as #91 left them, and touch is unchanged either way.
 *
 * Runs the REAL assets/js/record-preview.js in headless Chrome, with fetch()
 * stubbed so no install is needed, and pointer events dispatched the way a mouse
 * or a finger sends them. Plus: the preference is off by default and reaches the
 * page. No database writes.
 */
require __DIR__ . '/support/ticket-workspace-browser.php';
$root = dirname(__DIR__);
$js = str_replace('</script', '<\/script', (string)file_get_contents("$root/assets/js/record-preview.js"));

$page = '<!doctype html><html><body style="margin:0">
<div style="padding:40px">
  <p><a href="#" id="pillA">ZZ Ticket A</a> <span id="slotA"></span></p>
  <p style="margin-top:20px"><a href="#" id="pillB">ZZ Ticket B</a> <span id="slotB"></span></p>
  <p id="away" style="margin-top:400px">Somewhere else on the page</p>
</div>
<script>' . $js . '</script>
<script>
const checks = [], check = (label, pass, detail) => checks.push({label, pass: !!pass, detail});
const wait = ms => new Promise(r => setTimeout(r, ms));
let fetches = 0;
window.fetch = async url => {
    fetches++;
    const id = new URL(url, location.href).searchParams.get("id");
    return { json: async () => ({ success: true, preview: { heading: "ZZ preview " + id, fields: [], url: "tickets/?ticket_id=" + id } }) };
};
document.getElementById("slotA").innerHTML = FreeITSMPreview.badge("ticket", 1);
document.getElementById("slotB").innerHTML = FreeITSMPreview.badge("ticket", 2);
const A = document.querySelector("#slotA .rp-badge"), B = document.querySelector("#slotB .rp-badge");
const away = document.getElementById("away");
const pop = () => document.querySelector(".rp-popover");
const isOpen = () => !!pop() && !pop().hidden;
const heading = () => isOpen() ? pop().querySelector(".rp-head").textContent : null;

// What the browser sends when a pointer moves from one element to another.
function move(from, to, type) {
    const o = {bubbles: true, cancelable: true, pointerType: type || "mouse"};
    if (from) from.dispatchEvent(new PointerEvent("pointerout", Object.assign({relatedTarget: to}, o)));
    if (to) to.dispatchEvent(new PointerEvent("pointerover", Object.assign({relatedTarget: from}, o)));
}
const click = el => el.dispatchEvent(new MouseEvent("click", {bubbles: true, cancelable: true, button: 0}));
const reset = async () => { FreeITSMPreview.close(); await wait(20); fetches = 0; };

// Run over DevTools once the browser is told it has a mouse (see the bottom).
window.runChecks = async () => {
  try {
    // What the device says. A headless browser in a container has no mouse and
    // says it cannot hover (which the code rightly treats as touch), and DevTools
    // cannot emulate those two features, so the page answers for the device: only
    // the exact query the code is meant to ask counts as "a mouse".
    const realMatchMedia = window.matchMedia;
    const mouseDevice = q => ({matches: q === "(hover: hover) and (pointer: fine)", media: q});
    window.matchMedia = mouseDevice;

    // --- Preference off (the default): click-only, as #91 left it ---------------
    window.RECORD_PREVIEW_HOVER = false;
    move(away, A); await wait(450);
    check("off: resting on a badge opens nothing", !isOpen() && fetches === 0, {open: isOpen(), fetches});
    check("off: the badge keeps its tooltip", A.getAttribute("title") === "Preview this record");
    move(A, away);
    click(A); await wait(50);
    check("off: a click opens the card", heading() === "ZZ preview 1", heading());
    move(A, away); await wait(450);
    check("off: moving away does not close a clicked card", isOpen());
    click(A); await wait(20);
    check("off: a second click on the badge closes it", !isOpen());
    await reset();

    // --- Preference on --------------------------------------------------------
    window.RECORD_PREVIEW_HOVER = true;

    move(away, A); await wait(120); move(A, away); await wait(400);
    check("on: passing over a badge quickly opens nothing and fetches nothing", !isOpen() && fetches === 0, {open: isOpen(), fetches});

    move(away, A); await wait(150);
    check("on: nothing yet before the delay", !isOpen());
    await wait(250);
    check("on: resting on the badge opens its card", heading() === "ZZ preview 1", heading());
    check("on: the browser tooltip is gone (the card replaces it); the label stays",
        !A.hasAttribute("title") && A.getAttribute("aria-label") === "Preview this record");
    check("on: the badge says it is expanded", A.getAttribute("aria-expanded") === "true");

    move(A, away); await wait(120);
    check("on: leaving the badge keeps the card for a moment (the grace)", isOpen());
    await wait(350);
    check("on: ...then it closes", !isOpen());
    check("on: and the badge is no longer expanded", A.getAttribute("aria-expanded") === "false");
    await reset();

    // Into the card and out again.
    move(away, A); await wait(400);
    move(A, away); await wait(100); move(away, pop()); await wait(450);
    check("on: moving from the badge into the card keeps it open", isOpen());
    const open = pop().querySelector(".rp-open");
    move(pop(), open); move(open, pop()); await wait(450);
    check("on: moving around inside the card keeps it open", isOpen());
    move(pop(), A); await wait(450);
    check("on: back from the card onto its badge keeps it open", isOpen());
    move(A, away); await wait(450);
    check("on: leaving both closes it", !isOpen());
    await reset();

    // A click pins it.
    move(away, A); await wait(400);
    click(A); await wait(20);
    check("on: clicking a hover-opened card keeps it open (pins it, does not toggle it shut)", isOpen());
    move(A, away); await wait(500);
    check("on: a pinned card stays when the mouse leaves", isOpen());
    move(away, B); await wait(450);
    check("on: resting on another badge does not replace a pinned card", heading() === "ZZ preview 1", heading());
    move(B, away);
    click(away); await wait(20);
    check("on: clicking elsewhere closes a pinned card", !isOpen());
    await reset();

    move(away, A); await wait(400);
    click(A); await wait(20);
    document.dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true}));
    await wait(20);
    check("on: Escape closes a pinned card", !isOpen());
    await reset();

    // A click without hovering first still toggles, as before.
    click(A); await wait(50);
    const clickedOpen = isOpen();
    click(A); await wait(20);
    check("on: a plain click still opens, and a second click closes", clickedOpen && !isOpen());
    await reset();

    // From one badge to the next.
    move(away, A); await wait(400);
    move(A, B); await wait(700);
    check("on: moving to another badge shows that one instead", heading() === "ZZ preview 2", heading());
    check("on: ...and only that badge is expanded",
        B.getAttribute("aria-expanded") === "true" && A.getAttribute("aria-expanded") === "false",
        [A.getAttribute("aria-expanded"), B.getAttribute("aria-expanded")]);
    move(B, away); await wait(450);
    await reset();
    move(away, A); await wait(400);
    move(A, B); await wait(100); move(B, away); await wait(500);
    check("on: crossing another badge on the way out still closes the card", !isOpen(), heading());
    await reset();

    // Cached: a second hover over the same record fetches nothing.
    move(away, A); await wait(400); move(A, away); await wait(450);
    check("on: a record already previewed is not fetched again", fetches === 0, fetches);
    await reset();

    // Touch is unchanged, even with the preference on.
    move(away, B, "touch"); await wait(450);
    check("on: a finger resting on a badge opens nothing", !isOpen());
    await reset();

    // A device that cannot hover (a phone or tablet) - the media query says no.
    window.matchMedia = q => ({matches: false, media: q});
    move(away, A); await wait(450);
    check("on: a device that cannot hover opens nothing on hover", !isOpen());
    click(A); await wait(50);
    check("on: ...and a tap (click) still opens it", isOpen());
    window.matchMedia = mouseDevice;
    await reset();

    // The real query: whatever this browser answers, the code must agree with it.
    window.matchMedia = realMatchMedia;
    const realMouse = realMatchMedia("(hover: hover) and (pointer: fine)").matches;
    move(away, B); await wait(450);
    check("on: with the answer of this browser itself (" + (realMouse ? "a mouse" : "no mouse") + "), hover " + (realMouse ? "opens" : "does not open"),
        isOpen() === realMouse);
    await reset();
  } catch (e) { check("test runs", false, String(e)); }
  return JSON.stringify(checks);
};
</script></body></html>';

$exit = ticketWorkspaceBrowser(['index.html' => $page], ['verify' => function (string $ws): array {
    return json_decode(cdpEvaluate($ws, 'runChecks()', 60), true) ?: [];
}]);

// PHP side: off by default, and handed to every analyst page.
$fail = 0;
/** Prints one PASS or FAIL line and counts the failures. */
function rphCheck(string $label, bool $cond): void { global $fail; echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . "\n"; if (!$cond) $fail++; }
$prefs = (string)file_get_contents("$root/system/preferences/index.php");
rphCheck('the preference is off by default', (bool)preg_match("/'record_preview_hover'\s*=>\s*''/", $prefs));
rphCheck('the Preferences page saves it as on / empty', str_contains($prefs, "savePref('record_preview_hover', previewHoverToggle.checked ? 'on' : '')"));
$waffle = (string)file_get_contents("$root/includes/waffle-menu.php");
rphCheck('every analyst page is told the preference (true only for "on")',
    str_contains($waffle, "'record_preview_hover')") && str_contains($waffle, "window.RECORD_PREVIEW_HOVER = <?php echo json_encode(\$previewHover === 'on'); ?>"));
$templates = (string)file_get_contents("$root/includes/preference_templates.php");
rphCheck('preference templates can carry it', str_contains($templates, "['record_preview_hover']"));
$preview = (string)file_get_contents("$root/assets/js/record-preview.js");
rphCheck('hover needs the preference AND a mouse device that can hover',
    str_contains($preview, "if (window.RECORD_PREVIEW_HOVER !== true || !window.matchMedia) return false;")
    && str_contains($preview, "window.matchMedia('(hover: hover) and (pointer: fine)').matches"));

exit($exit || $fail ? 1 : 0);
