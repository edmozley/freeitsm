<?php
/**
 * The DPA and TOMs fields, and the transfers list - one markup for the supplier form and
 * the contract form (GH #569). Filled and read by assets/js/contract-dp.js; saved by
 * includes/contracts/data_protection.php through the ordinary save endpoints.
 *
 * @param string $p        id prefix ('sup' or 'con')
 * @param bool   $ownTick  the contract form: "This contract has its own DPA / TOMs"
 */

require_once __DIR__ . '/data_protection.php';
require_once __DIR__ . '/../info_tip.php';   // the ⓘ beside DPA, TOMs, transfers

/** One <select> from a fixed list, labelled from contracts.dp.<group>. */
function contractDpSelect(string $id, array $values, string $group, bool $blank = false): string
{
    $h = '<select id="' . htmlspecialchars($id) . '">';
    if ($blank) $h .= '<option value="">' . htmlspecialchars(t('contracts.dp.choose')) . '</option>';
    foreach ($values as $v) $h .= '<option value="' . htmlspecialchars($v) . '">' . htmlspecialchars(t('contracts.dp.' . $group . '.' . $v)) . '</option>';
    return $h . '</select>';
}

/** The DPA and TOMs groups. */
function contractDpFieldsHtml(string $p, bool $ownTick): string
{
    $L = fn(string $k) => htmlspecialchars(t('contracts.dp.' . $k));
    $own = function (string $kind) use ($p, $ownTick, $L) {
        if (!$ownTick) return '';
        // The page's own toggle switch, like the form's other yes/no fields.
        return '<div class="form-group full-width"><label class="toggle-row dp-own"><span class="toggle-switch"><input type="checkbox" id="' . $p . 'Own' . ucfirst($kind) . '"><span class="toggle-slider"></span></span> ' . $L('own_' . $kind) . '</label>'
             . '<div class="dp-source" id="' . $p . 'Source' . ucfirst($kind) . '"></div></div>';
    };
    return '<div class="dp-group" id="' . $p . 'DpaGroup"><div class="dp-group-title">' . $L('dpa') . infoTipHtml($p . '-dpa', t('contracts.dp.info.dpa')) . '</div>' . $own('dpa')
        . '<div class="form-group"><label for="' . $p . 'DpaRequired">' . $L('dpa_required') . '</label>' . contractDpSelect($p . 'DpaRequired', CONTRACT_DPA_REQUIRED, 'required') . '</div>'
        . '<div class="form-group"><label for="' . $p . 'DpaStatus">' . $L('dpa_status') . '</label>' . contractDpSelect($p . 'DpaStatus', CONTRACT_DPA_STATUS, 'status', true) . '</div>'
        . '<div class="form-group"><label for="' . $p . 'DpaSigned">' . $L('dpa_signed_date') . '</label><input type="date" id="' . $p . 'DpaSigned"></div>'
        . '<div class="form-group"><label for="' . $p . 'DpaLink">' . $L('dpa_link') . '</label><input type="url" id="' . $p . 'DpaLink" placeholder="https://..."></div></div>'
        . '<div class="dp-group" id="' . $p . 'TomsGroup"><div class="dp-group-title">' . $L('toms') . infoTipHtml($p . '-toms', t('contracts.dp.info.toms')) . '</div>' . $own('toms')
        . '<div class="form-group"><label for="' . $p . 'TomsStatus">' . $L('toms_status') . '</label>' . contractDpSelect($p . 'TomsStatus', CONTRACT_TOMS_STATUS, 'toms_status_opt') . '</div>'
        . '<div class="form-group"><label for="' . $p . 'TomsReviewed">' . $L('toms_reviewed_date') . '</label><input type="date" id="' . $p . 'TomsReviewed"></div>'
        . '<div class="form-group full-width"><label for="' . $p . 'TomsLink">' . $L('toms_link') . '</label><input type="url" id="' . $p . 'TomsLink" placeholder="https://..."></div></div>';
}

/** The contract's third-country transfers: the yes/no and the rows. */
function contractDpTransfersHtml(string $p): string
{
    $L = fn(string $k) => htmlspecialchars(t('contracts.dp.' . $k));
    return '<div class="dp-group" id="' . $p . 'TransfersGroup"><div class="dp-group-title">' . $L('transfers') . infoTipHtml($p . '-transfers', t('contracts.dp.info.transfers')) . '</div>'
        . '<div class="form-group full-width"><label for="' . $p . 'TransferState">' . $L('transfer_state') . '</label>' . contractDpSelect($p . 'TransferState', CONTRACT_TRANSFER_STATE, 'required') . '</div>'
        . '<div class="form-group full-width" id="' . $p . 'TransferRowsWrap"><div id="' . $p . 'TransferRows" class="dp-transfer-rows"></div>'
        . '<button type="button" class="btn btn-secondary btn-sm" id="' . $p . 'TransferAdd">' . $L('add_country') . '</button></div></div>';
}

/** What the page's script needs: country names (in the reader's language), mechanism names. */
function contractDpBootstrap(): string
{
    $locale = class_exists('I18n') ? I18n::getLocale() : 'en';
    $mech = [];
    foreach (CONTRACT_TRANSFER_MECHANISM as $m) $mech[$m] = t('contracts.dp.mechanism_opt.' . $m);
    return '<script>window.CONTRACT_DP = ' . json_encode(['countries' => contractCountryList($locale), 'mechanisms' => $mech],
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) . ';</script>';
}
