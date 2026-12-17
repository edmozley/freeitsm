<?php
/**
 * Reusable AI provider/model/key settings panel.
 *
 * Drop one of these on any settings page:
 *     <?php renderAiSettingsPanel('knowledge_ai'); ?>
 *
 * Requirements on the host page:
 *   - BASE_URL defined (config.php)
 *   - i18n: the 'common' namespace exported to window.translations (window.t),
 *     and assets/js/i18n.js loaded
 *   - assets/js/ai-settings.js loaded (drives every [data-ai-panel] on the page)
 *   - showToast() available (assets/js/toast.js — auto-loaded via the waffle menu)
 *
 * The <ns> must be registered in includes/ai_settings.php. All persistence/test
 * goes through the shared api/system/ai/* endpoints, so this partial carries no
 * per-module logic.
 *
 * @param string $ns   Registered AI settings namespace (e.g. 'knowledge_ai')
 * @param array  $opts ['models' => ['anthropic'=>[ids], 'openai'=>[ids]]]
 *                      curated model suggestions for the direct providers.
 */
function renderAiSettingsPanel(string $ns, array $opts = []): void
{
    static $styleEmitted = false;

    $apiBase = (defined('BASE_URL') ? BASE_URL : '/') . 'api/system/ai/';

    // Curated model suggestions for the direct providers (datalist hints — the
    // field still accepts any string). OpenRouter models are fetched live.
    $models = $opts['models'] ?? [];
    $models['anthropic'] = $models['anthropic'] ?? [
        'claude-haiku-4-5-20251001',
        'claude-sonnet-4-6',
        'claude-opus-4-7',
    ];
    $models['openai'] = $models['openai'] ?? [
        'gpt-4o',
        'gpt-4o-mini',
    ];

    $t = function (string $k) { return htmlspecialchars(t('common.ai.' . $k)); };

    if (!$styleEmitted):
        $styleEmitted = true;
    ?>
    <style>
    .ai-settings-panel { max-width: 640px; }
    .ai-settings-panel .form-group { margin-bottom: var(--space-4, 16px); }
    .ai-settings-panel .ai-note {
        font-size: var(--font-size-sm, 12px); color: var(--warning-text, #8a6d1f); background: var(--warning-bg, #fff8e1); border: 1px solid var(--warning-border, #ffe49a);
        border-radius: var(--radius-md, 6px); padding: var(--space-2, 8px) var(--space-3, 12px); margin-bottom: var(--space-4, 16px); display: none;
    }
    .ai-settings-panel .ai-note.show { display: block; }
    .ai-settings-panel .ai-model-hint { display: block; font-size: var(--font-size-sm, 12px); color: var(--text-dim, #888); margin-top: var(--space-1, 4px); }
    /* Self-contained model dropdown — replaces a native <datalist> so a long
       list can't trigger the browser's scroll-into-view on the overflow:hidden
       body (which would push the page header off the top). */
    .ai-settings-panel .ai-model-combo { position: relative; max-width: 420px; }
    .ai-settings-panel .ai-model-combo input { width: 100%; }
    .ai-settings-panel .ai-model-menu {
        position: absolute; top: calc(100% + 2px); left: 0; right: 0; z-index: 60;
        background: var(--surface, #fff); border: 1px solid var(--border, #ddd); border-radius: var(--radius-md, 6px);
        max-height: 240px; overflow-y: auto; box-shadow: 0 4px 14px var(--shadow, rgba(0,0,0,0.14));
    }
    .ai-settings-panel .ai-model-menu[hidden] { display: none; }
    .ai-settings-panel .ai-model-opt {
        padding: var(--space-2, 8px) var(--space-3, 12px); cursor: pointer; font-size: var(--font-size-md, 13px);
        display: flex; justify-content: space-between; gap: 10px; align-items: baseline;
    }
    .ai-settings-panel .ai-model-opt:hover, .ai-settings-panel .ai-model-opt.active { background: var(--accent-soft, #eef4ff); }
    .ai-settings-panel .ai-model-opt .ai-model-id { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .ai-settings-panel .ai-model-opt .ai-model-px { color: var(--text-dim, #888); white-space: nowrap; font-size: var(--font-size-sm, 12px); }
    .ai-settings-panel .ai-model-empty { padding: var(--space-2, 8px) var(--space-3, 12px); color: var(--text-faint, #999); font-size: var(--font-size-sm, 12px); }
    .ai-settings-panel .ai-result { margin-top: var(--space-3, 12px); font-size: var(--font-size-md, 13px); min-height: 18px; }
    .ai-settings-panel .ai-result.ok   { color: var(--success-text, #107c10); }
    .ai-settings-panel .ai-result.err  { color: var(--danger-accent, #d13438); }
    .ai-settings-panel .ai-result.busy { color: var(--text-muted, #666); }
    .ai-settings-panel .ai-key-clear { margin-top: 6px; font-size: var(--font-size-md, 13px); }
    .ai-settings-panel .ai-key-clear[hidden] { display: none; }
    .ai-settings-panel .ai-result-hint { margin-top: 6px; color: var(--text-muted, #666); line-height: 1.45; }
    </style>
    <?php endif; ?>

    <div class="ai-settings-panel"
         data-ai-panel
         data-ns="<?php echo htmlspecialchars($ns); ?>"
         data-api-base="<?php echo htmlspecialchars($apiBase); ?>"
         data-models='<?php echo htmlspecialchars(json_encode($models), ENT_QUOTES); ?>'>

        <div class="form-group">
            <label><?php echo $t('provider'); ?></label>
            <select data-ai-provider style="max-width: 280px;">
                <option value="anthropic"><?php echo $t('provider_anthropic'); ?></option>
                <option value="openai"><?php echo $t('provider_openai'); ?></option>
                <option value="openrouter"><?php echo $t('provider_openrouter'); ?></option>
                <option value="azure"><?php echo $t('provider_azure'); ?></option>
                <option value="openai_compatible"><?php echo $t('provider_compatible'); ?></option>
            </select>
        </div>

        <div class="ai-note" data-ai-openrouter-note><?php echo $t('openrouter_note'); ?></div>

        <!--
            Azure OpenAI's deployment-based endpoints (discussion #86). Shown
            ONLY when Azure is the chosen provider — three fields that mean
            nothing to anybody else, and the Model box below is hidden alongside
            them, because on a deployment-based endpoint the deployment IS the
            model and offering both would be asking the same question twice.

            Every placeholder is a REAL example rather than a shape hint: these
            are copied out of the Azure portal, and "2024-02-01" tells you what
            an api-version looks like in a way that "version" never will.
        -->
        <div data-ai-azure hidden>
            <div class="ai-note" data-ai-azure-note><?php echo $t('azure_note'); ?></div>

            <div class="form-group">
                <label><?php echo $t('azure_endpoint'); ?></label>
                <input type="text" data-ai-azure-endpoint
                       placeholder="https://company.openai.azure.com/"
                       autocomplete="off" style="max-width: 420px;">
                <small class="ai-model-hint"><?php echo $t('azure_endpoint_help'); ?></small>
            </div>

            <div class="form-group">
                <label><?php echo $t('azure_deployment'); ?></label>
                <input type="text" data-ai-azure-deployment
                       placeholder="gpt-4o" autocomplete="off" style="max-width: 280px;">
                <small class="ai-model-hint"><?php echo $t('azure_deployment_help'); ?></small>
            </div>

            <div class="form-group">
                <label><?php echo $t('azure_api_version'); ?></label>
                <input type="text" data-ai-azure-api-version
                       placeholder="2024-02-01" autocomplete="off" style="max-width: 280px;">
                <small class="ai-model-hint"><?php echo $t('azure_api_version_help'); ?></small>
            </div>
        </div>

        <!--
            GH #192: any server that speaks the OpenAI API at an address the
            administrator chooses - most often a model they run themselves. Only
            the address is new; the model box and the key below are reused, and
            the key becomes optional.
        -->
        <div data-ai-compatible hidden>
            <div class="ai-note show"><?php echo $t('compatible_note'); ?></div>

            <div class="form-group">
                <label><?php echo $t('compatible_base_url'); ?></label>
                <input type="text" data-ai-compatible-base-url
                       placeholder="http://llm-host:11434/v1"
                       autocomplete="off" spellcheck="false" style="max-width: 420px;">
                <small class="ai-model-hint"><?php echo $t('compatible_base_url_help'); ?></small>
            </div>
        </div>

        <div class="form-group" data-ai-model-group>
            <label><?php echo $t('model'); ?></label>
            <div class="ai-model-combo">
                <input type="text" data-ai-model placeholder="<?php echo $t('model_placeholder'); ?>" autocomplete="off">
                <div class="ai-model-menu" data-ai-model-menu hidden></div>
            </div>
            <small class="ai-model-hint" data-ai-model-hint></small>
        </div>

        <div class="form-group">
            <label><?php echo $t('api_key'); ?></label>
            <input type="password" data-ai-key placeholder="sk-..." autocomplete="off" style="max-width: 420px;">
            <small class="ai-model-hint" data-ai-key-hint><?php echo $t('api_key_help'); ?></small>
            <?php /* A div, not the label itself: settings pages style `.form-group label`
                     as display:block, which would beat [hidden] and show the box with no key saved. */ ?>
            <div class="ai-key-clear" data-ai-key-clear-wrap hidden>
                <label style="display:flex; align-items:center; gap:6px; font-weight:normal; margin:0;"><input type="checkbox" data-ai-key-clear> <?php echo $t('api_key_clear'); ?></label>
            </div>
        </div>

        <div class="form-actions">
            <button type="button" class="btn btn-primary" data-ai-save><?php echo $t('save'); ?></button>
            <button type="button" class="btn btn-test" data-ai-test><?php echo $t('test'); ?></button>
        </div>
        <div class="ai-result" data-ai-result></div>
    </div>
    <?php
}
