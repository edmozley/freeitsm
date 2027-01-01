<?php
/**
 * Knowledge -> Settings -> Embeddings: which provider and model make the article
 * embeddings (GH #449). The rules: includes/knowledge/kb_embeddings.php.
 *
 *   GET                                        the saved settings (never the key) and whether they can embed
 *   POST { action: 'save', provider, model, api_key, clear_api_key, azure_*, compatible_base_url }
 *   POST { action: 'models', ...the same fields }   the models the provider offers, for the dropdown
 *   POST { action: 'test' }                         embed one sentence with the SAVED settings
 *
 * api_key blank = keep the saved one. Saving a different MODEL is not a re-embed: the
 * stored vectors simply stop counting (they belong to the old model) and the tab
 * offers Generate - a run can cost money, so it is never started behind the
 * administrator's back.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/rbac.php';
require_once '../../includes/encryption.php';
require_once '../../includes/knowledge/kb_embeddings.php';

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('knowledge');
requireCapabilityJson(Cap::KNOWLEDGE_EMBEDDINGS);   // the Embeddings tab's own capability

/** The settings as the page shows them: everything but the key, which is only hinted at. */
function kbEmbedSettingsState(PDO $conn): array
{
    $cfg = kbEmbedConfig($conn);
    $missing = aiEmbeddingMissing($cfg);
    return [
        'success'  => true,
        'provider' => in_array($cfg['provider'], AI_EMBEDDING_PROVIDERS, true) ? $cfg['provider'] : '',
        'model'    => (string)$cfg['model'],
        'has_key'  => $cfg['api_key'] !== '',
        'key_hint' => $cfg['api_key'] !== '' ? maskSecret($cfg['api_key']) : '',
        'azure_endpoint'      => (string)($cfg['azure_endpoint'] ?? ''),
        'azure_deployment'    => (string)($cfg['azure_deployment'] ?? ''),
        'azure_api_version'   => (string)($cfg['azure_api_version'] ?? ''),
        'compatible_base_url' => (string)($cfg['compatible_base_url'] ?? ''),
        'usable'   => $missing === null,
        'reason'   => $missing === null ? null : kbEmbedMissingMessage($missing),
        'model_id' => kbEmbedModelId($cfg),
    ];
}

/** The posted fields as an aiEmbedBatch() configuration; a blank key means the saved one. */
function kbEmbedPostedCfg(PDO $conn, array $in): array
{
    $saved = kbEmbedConfig($conn);
    $provider = (string)($in['provider'] ?? '');
    if (!in_array($provider, AI_EMBEDDING_PROVIDERS, true)) {
        throw new InvalidArgumentException('Choose OpenAI, Azure OpenAI or your own server - those are the providers that can make embeddings.');
    }
    $key = (string)($in['api_key'] ?? '');
    // TRAP (as in aiSettingsSave()): a saved key is only lent to the SAME provider. Asking
    // a new server for its models with the OpenAI key would send that key to it.
    // ...and only to the SAME address: a new Azure endpoint or base URL gets no saved key (includes/secret_targets.php).
    $sameAddress = strcasecmp(trim((string)($in['azure_endpoint'] ?? '')), trim((string)($saved['azure_endpoint'] ?? ''))) === 0
                && strcasecmp(trim((string)($in['compatible_base_url'] ?? '')), trim((string)($saved['compatible_base_url'] ?? ''))) === 0;
    $useSaved = isMaskedNoChangeValue($key) && $provider === $saved['provider'] && $sameAddress && empty($in['clear_api_key']);
    return [
        'provider' => $provider,
        'model'    => trim((string)($in['model'] ?? '')),
        'api_key'  => $useSaved ? (string)$saved['api_key'] : (isMaskedNoChangeValue($key) ? '' : trim($key)),
        'azure_endpoint'      => trim((string)($in['azure_endpoint'] ?? '')),
        'azure_deployment'    => trim((string)($in['azure_deployment'] ?? '')),
        'azure_api_version'   => trim((string)($in['azure_api_version'] ?? '')),
        'compatible_base_url' => trim((string)($in['compatible_base_url'] ?? '')),
    ];
}

try {
    $conn = connectToDatabase();
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        echo json_encode(kbEmbedSettingsState($conn));
        exit;
    }

    csrfRequireWriteMethod();   // changes data: never on a GET (csrf.php)
    $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
    $action = (string)($in['action'] ?? '');

    if ($action === 'models') {
        $r = aiEmbeddingModels(kbEmbedPostedCfg($conn, $in));
        echo json_encode(['success' => true, 'models' => $r['models'], 'error' => $r['error']]);
        exit;
    }

    if ($action === 'test') {
        $cfg = kbEmbedConfig($conn);
        $t = microtime(true);
        $r = kbEmbedText($cfg, 'How do I connect to the office Wi-Fi?');
        echo json_encode([
            'success' => $r['vector'] !== null, 'error' => $r['error'],
            'dimensions' => $r['vector'] !== null ? count($r['vector']) : null,
            'ms' => (int)round((microtime(true) - $t) * 1000), 'model' => $r['model'],
        ]);
        exit;
    }

    if ($action !== 'save') throw new InvalidArgumentException('Unknown action');

    $cfg = kbEmbedPostedCfg($conn, $in);
    if ($cfg['model'] === '') throw new InvalidArgumentException('Choose a model.');
    $before = kbEmbedModelId(kbEmbedConfig($conn));
    // Through the shared AI settings: they encrypt the key, and drop a kept key that
    // would otherwise follow a provider change to another server.
    aiSettingsSave($conn, KB_EMBED_NS, [
        'provider' => $cfg['provider'], 'model' => $cfg['model'], 'api_key' => (string)($in['api_key'] ?? ''),
        'clear_api_key' => !empty($in['clear_api_key']),
        'azure_endpoint' => $cfg['azure_endpoint'], 'azure_deployment' => $cfg['azure_deployment'],
        'azure_api_version' => $cfg['azure_api_version'], 'compatible_base_url' => $cfg['compatible_base_url'],
    ]);
    $state = kbEmbedSettingsState($conn);
    $state['model_changed'] = $state['model_id'] !== $before;
    if ($state['model_changed']) kbEmbedModelChanged($conn);
    echo json_encode($state);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('knowledge/embedding_settings.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Could not save the embedding settings. Try again.']);
}
