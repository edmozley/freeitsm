<?php
/**
 * The ⓘ beside an unfamiliar label (GH #569): a button that opens a short explanation
 * on click, tap or keyboard focus; Esc or a click elsewhere closes it. Behaviour in
 * assets/js/info-tip.js, looks in assets/css/info-tip.css - load both on the page.
 *
 *   echo infoTipHtml('dpa', t('contracts.dp.info.dpa'));
 *
 * Accessible by design: a real <button> (reachable by Tab), aria-describedby pointing at
 * the text, role="tooltip", aria-expanded kept in step. The text is escaped here.
 *
 * @param string $key   unique on the page - becomes the ids
 * @param string $text  the explanation, plain text (already translated)
 */
function infoTipHtml(string $key, string $text): string
{
    $id = 'tip-' . preg_replace('/[^a-z0-9_-]/i', '', $key);
    $label = function_exists('t') ? t('common.info_tip.more') : 'More about this';
    return '<button type="button" class="info-tip" aria-label="' . htmlspecialchars($label) . '" aria-describedby="' . $id . '" aria-expanded="false" data-tip="' . $id . '">i</button>'
         . '<span role="tooltip" id="' . $id . '" class="info-tip-pop" hidden>' . htmlspecialchars($text) . '</span>';
}
