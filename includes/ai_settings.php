<?php
/**
 * Per-namespace AI configuration storage, shared by every module that offers
 * an AI provider/model/key panel.
 *
 * Config for a namespace `<ns>` lives in three system_settings rows:
 *   <ns>_provider     anthropic | openai | openrouter | azure | openai_compatible
 *   <ns>_model        model id (curated for anthropic/openai; namespaced for openrouter)
 *   <ns>_api_key      encrypted at rest (key must be in ENCRYPTED_SETTING_KEYS + MASKED_SETTING_KEYS)
 *   <ns>_compatible_base_url  openai_compatible only (GH #192) - the server's base URL, not a secret
 *
 * SSL certificate verification is NOT configured here — it is a single global
 * switch (SSL_VERIFY_PEER in config.php, applied via sslApplyCurl). There is no
 * per-provider toggle: the tick-box that used to live on each AI settings page
 * was confusing (it ANDed with the global) and gave the false impression the UI
 * could enable verification the server couldn't actually perform.
 *
 * SECURITY: the registry is an allowlist. The generic api/system/ai/* endpoints
 * only ever read/write keys derived from a REGISTERED namespace, so they can't be
 * abused to read or overwrite arbitrary system_settings (e.g. other secrets).
 */

require_once __DIR__ . '/encryption.php';
require_once __DIR__ . '/ai_provider.php';

/**
 * Allowlisted AI config namespaces. Adding a module = one line here + dropping
 * renderAiSettingsPanel('<ns>') on its settings page. The <ns>_api_key MUST also
 * be added to ENCRYPTED_SETTING_KEYS + MASKED_SETTING_KEYS in encryption.php.
 */
function aiSettingsRegistry(): array
{
    return [
        'knowledge_ai' => [
            'label'           => 'Knowledge AI',
            'default_provider'=> 'anthropic',
            'default_model'   => 'claude-haiku-4-5-20251001',
        ],
        'cmdb_ai' => [
            'label'           => 'CMDB AI',
            'default_provider'=> 'anthropic',
            'default_model'   => 'claude-haiku-4-5-20251001',
        ],
        'workflow_ai' => [
            'label'           => 'Workflow AI',
            'default_provider'=> 'anthropic',
            'default_model'   => 'claude-sonnet-4-6',
        ],
        'forms_ai' => [
            'label'           => 'Forms AI',
            'default_provider'=> 'anthropic',
            'default_model'   => 'claude-sonnet-4-6',
        ],
        'tickets_reply_cleanup' => [
            'label'           => 'Tickets Reply Cleanup',
            'default_provider'=> 'anthropic',
            'default_model'   => 'claude-haiku-4-5-20251001',
        ],
        'problem_ai' => [
            'label'           => 'Problem AI',
            'default_provider'=> 'anthropic',
            'default_model'   => 'claude-sonnet-4-6',
        ],
        'lms_ai' => [
            'label'           => 'LMS AI',
            'default_provider'=> 'anthropic',
            'default_model'   => 'claude-sonnet-4-6',
        ],
        // The Knowledge assistant: judging whether a closed ticket contains an
        // article, and drafting one when it does. Sonnet rather than Haiku
        // because the valuable half of this feature is the REFUSAL — deciding
        // "there is no article here, and here is what I'd need to know" is a
        // harder judgement than writing the prose once that's settled.
        'knowledge_writeup' => [
            'label'           => 'Knowledge Assistant',
            'default_provider'=> 'anthropic',
            'default_model'   => 'claude-sonnet-4-6',
        ],
        // The war room situation report: reading an incident's chat and drafting
        // the update a service delivery manager sends to the business. Sonnet
        // rather than Haiku because the job is judgement, not summarising — it has
        // to tell a fact from a guess, and promoting somebody's speculation to a
        // cause would go out to the whole company under a manager's name.
        'warroom_ai' => [
            'label'           => 'War Room AI',
            'default_provider'=> 'anthropic',
            'default_model'   => 'claude-sonnet-4-6',
        ],
        // The AI project manager (3.2.0): the Overview's briefing and drafted
        // highlight / exception / checkpoint reports. Sonnet, like the war room
        // report: the job is judgement - what slipped, what needs a decision -
        // and a report goes to a board under the project manager's name.
        'projects_ai' => [
            'label'           => 'Projects AI',
            'default_provider'=> 'anthropic',
            'default_model'   => 'claude-sonnet-4-6',
        ],
        // Ask AI about a background job run (Job-Logs-Design, point 4 - 9 Dec 2026): Reporting ->
        // Logs -> a run's log -> Problems -> Ask. Its own key, so its cost shows on its own. Sonnet:
        // it reads a digest, searches Knowledge and has to tell a cause from a guess.
        // includes/job_ask.php. Set up on Reporting -> Settings (administrators).
        // The PO assistant (7.0.0 stage 4, discussion #559): filling a PO in from a supplier's
        // quote or invoice, sense checks and a draft covering email. Sonnet: reading a quote
        // and judging "this looks like a duplicate" is judgement, and a wrong total costs money.
        // Set up on Purchase orders -> Settings -> AI.
        'purchase_orders_ai' => [
            'label'           => 'Purchase orders AI',
            'default_provider'=> 'anthropic',
            'default_model'   => 'claude-sonnet-4-6',
        ],
        // Knowledge picture descriptions (#605 follow-up, Ed 23 Dec 2026): a model that can SEE
        // describes each picture in a public article once, so the web chat AI can choose a
        // picture by what it shows, not only by its alt text. Optional - with no model set up
        // the chat still shows pictures, chosen by their alt text. Its own provider, model and
        // key because many chat models cannot see pictures. Haiku: one or two sentences per
        // picture, many pictures. includes/knowledge/picture_descriptions.php.
        'knowledge_vision' => [
            'label'           => 'Knowledge picture descriptions',
            'default_provider'=> 'anthropic',
            'default_model'   => 'claude-haiku-4-5-20251001',
        ],
        'reporting_ai' => [
            'label'           => 'Reporting AI',
            'default_provider'=> 'anthropic',
            'default_model'   => 'claude-sonnet-4-6',
        ],
        // The help assistant's written answers (wiki Help-Assistant-Design, step 5) - its own
        // chat AI and key, so its cost shows on its own. A small, fast model is plenty: it
        // only rewrites a few help sections into a short answer. includes/help_ask.php.
        'help_ai' => [
            'label'           => 'Help assistant answers',
            'default_provider'=> 'anthropic',
            'default_model'   => 'claude-haiku-4-5-20251001',
        ],
        // Talk (voice assistant stage 2, wiki Voice-Assistant-Design) - its own provider, model
        // and key, so switching it on changes no module's AI and its cost shows on its own. It
        // calls tools, several rounds, so a capable model. includes/talk.php.
        'voice_ai' => [
            'label'           => 'Talk',
            'default_provider'=> 'anthropic',
            'default_model'   => 'claude-sonnet-4-6',
        ],
        // The help assistant's EMBEDDING model (wiki Help-Assistant-Design, step 4) - its
        // own key so its cost shows on its own. Only OpenAI, Azure OpenAI and an
        // OpenAI-compatible server can embed (AI_EMBEDDING_PROVIDERS); System -> Help
        // assistant offers only those, and api/system/help_assistant.php refuses others.
        // Knowledge article embeddings (GH #449) - what Ask AI, the web chat's answers and
        // the gap analysis find articles with. Knowledge -> Settings -> Embeddings.
        // TRAP: the namespace is 'knowledge_openai' although the provider may be Azure or
        // your own server: its key row is then knowledge_openai_api_key, the row every
        // install has had since embeddings shipped, so an upgrade reads the existing key
        // as OpenAI text-embedding-3-small - the same vectors - with nothing migrated.
        // Renaming it would orphan every saved key. includes/knowledge/kb_embeddings.php.
        'knowledge_openai' => [
            'label'           => 'Knowledge embeddings',
            'default_provider'=> 'openai',
            'default_model'   => 'text-embedding-3-small',
            'embeddings'      => true,
        ],
        'help_embed' => [
            'label'           => 'Help assistant embeddings',
            'default_provider'=> 'openai',
            'default_model'   => 'text-embedding-3-small',
            // Embeddings only: it never chats or thinks, so System -> AI thinking and the
            // AI connections debug tool (which test a chat) leave it out.
            'embeddings'      => true,
        ],
        // Deferred: 'rfp_ai' (RFP Builder) — needs real OpenRouter SSE streaming first.
    ];
}

/**
 * True when $ns is a namespace registered in aiSettingsRegistry().
 *
 * @param string $ns  the namespace to check, possibly from the request (e.g. 'knowledge_ai')
 */
function aiSettingsIsValidNs(string $ns): bool
{
    return array_key_exists($ns, aiSettingsRegistry());
}

/**
 * Returns a namespace's registry entry (label, default provider and model); throws RuntimeException for an unknown namespace.
 *
 * @param string $ns  a namespace key from aiSettingsRegistry(), e.g. 'workflow_ai'
 */
function aiSettingsEntry(string $ns): array
{
    $reg = aiSettingsRegistry();
    if (!isset($reg[$ns])) {
        throw new RuntimeException('Unknown AI settings namespace: ' . $ns);
    }
    return $reg[$ns];
}

/**
 * The system_settings keys for a namespace.
 *
 * @param string $ns  the namespace, used as the prefix of every key; not checked against the registry here
 */
function aiSettingsKeys(string $ns): array
{
    return [
        'provider'   => $ns . '_provider',
        'model'      => $ns . '_model',
        'api_key'    => $ns . '_api_key',
        // Whether this feature may use a model's EXTENDED THINKING. Set from
        // System → AI thinking, one switch per feature. See aiSettingsLoad().
        'reasoning'  => $ns . '_reasoning',
        /* Azure OpenAI deployment-based endpoints (discussion #86). Three rows
           rather than one composed URL, because that is how they appear in the
           Azure portal and how the administrator will have them written down —
           and because a single pasted URL gives us nothing to say when it is
           wrong beyond "that did not work".
           ⚠️ NOT SECRETS: an endpoint host, a deployment name and a date-shaped
           version string. Only the api_key is encrypted, and adding these to the
           encrypted list would mean an existing key could not be read back. */
        'azure_endpoint'    => $ns . '_azure_endpoint',
        'azure_deployment'  => $ns . '_azure_deployment',
        'azure_api_version' => $ns . '_azure_api_version',
        /* GH #192: a custom OpenAI-compatible endpoint (Ollama, LM Studio, vLLM...).
           NOT a secret, so returned in the clear like the Azure endpoint.
           ⚠️ Deliberately NOT called `base_url`: aiProviderChat() has long accepted a
           `base_url` override for openai/openrouter, and a saved custom address
           arriving under that name would quietly redirect an OpenAI-configured
           feature to it. */
        'compatible_base_url' => $ns . '_compatible_base_url',
    ];
}

/**
 * Load a ready-to-use config (decrypted key) for aiProviderChat().
 * Defaults: provider/model from the registry; verify_ssl from the row, else the
 * global SSL_VERIFY_PEER constant (preserves existing localhost behaviour).
 *
 * @param string $ns  a registered namespace, e.g. 'workflow_ai'; an unknown one throws
 */
function aiSettingsLoad(PDO $conn, string $ns): array
{
    $entry = aiSettingsEntry($ns);
    $keys  = aiSettingsKeys($ns);

    $rows = [];
    $place = implode(',', array_fill(0, count($keys), '?'));
    $stmt = $conn->prepare("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ($place)");
    $stmt->execute(array_values($keys));
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rows[$r['setting_key']] = $r['setting_value'];
    }

    $provider = $rows[$keys['provider']] ?? $entry['default_provider'];
    if (AiProvider::tryFrom((string)$provider) === null) {   // a stale or hand-edited value
        $provider = $entry['default_provider'];
    }

    $model = $rows[$keys['model']] ?? '';
    if ($model === '' || $model === null) {
        $model = $entry['default_model'];
    }

    $apiKey = '';
    if (!empty($rows[$keys['api_key']])) {
        $apiKey = (string)decryptValue($rows[$keys['api_key']]);
    }

    // SSL verification is a single global switch now (SSL_VERIFY_PEER, applied
    // via sslApplyCurl) — there is no per-namespace row or toggle. We still
    // surface 'verify_ssl' here, mirroring the global, so existing callers that
    // read $cfg['verify_ssl'] keep working; the value no longer drives any curl
    // handle (they all go through sslApplyCurl), it is informational only.
    /* ⚠️ DEFAULT OFF, and the default is the interesting part.
       A model that reasons spends its output budget thinking BEFORE it writes a
       word. Measured on qwen/qwen3.7-plus summarising a two-message ticket:
       3,437 reasoning tokens and 64 seconds with no control, versus 0 tokens and
       5.4 seconds with thinking off — and the fast answer was the BETTER one,
       catching details the slow one missed. Every AI feature here summarises,
       extracts or drafts; none of them is a puzzle. So thinking is off unless an
       administrator asks for it, per feature.
       An absent row therefore means off, which is also what a settings table we
       cannot read gives us — the safe direction. */
    /* The AI activity log (includes/ai_activity.php) names each call by its feature. 'ns'
       travels on the config; the remembered feature covers callers that pass a copy of
       the settings without it (the Anthropic streaming path). */
    require_once __DIR__ . '/ai_activity.php';
    aiActivityFeature($ns);
    return [
        'ns'         => $ns,
        'provider'   => $provider,
        'model'      => $model,
        'api_key'    => $apiKey,
        'reasoning'  => !empty($rows[$keys['reasoning']]) && (int)$rows[$keys['reasoning']] === 1,
        'verify_ssl' => defined('SSL_VERIFY_PEER') ? (bool)SSL_VERIFY_PEER : true,
        // Only meaningful when provider === 'azure'; harmless and empty otherwise.
        'azure_endpoint'    => (string)($rows[$keys['azure_endpoint']]    ?? ''),
        'azure_deployment'  => (string)($rows[$keys['azure_deployment']]  ?? ''),
        'azure_api_version' => (string)($rows[$keys['azure_api_version']] ?? ''),
        // Only meaningful when provider === 'openai_compatible' (GH #192).
        'compatible_base_url' => (string)($rows[$keys['compatible_base_url']] ?? ''),
    ];
}

/**
 * UI-safe view of the config — never returns the plaintext key, only a mask
 * and a has_key flag.
 *
 * @param string $ns  a registered namespace, e.g. 'workflow_ai'; an unknown one throws
 */
function aiSettingsForUi(PDO $conn, string $ns): array
{
    $cfg = aiSettingsLoad($conn, $ns);
    return [
        'provider'   => $cfg['provider'],
        'model'      => $cfg['model'],
        'has_key'    => $cfg['api_key'] !== '',
        'masked_key' => $cfg['api_key'] !== '' ? maskSecret($cfg['api_key']) : '',
        'reasoning'  => $cfg['reasoning'],
        // Returned in the clear: these are not secrets, and an administrator
        // coming back to the page needs to SEE what is saved. Masking an
        // endpoint would make a typo in it impossible to spot.
        'azure_endpoint'    => $cfg['azure_endpoint'],
        'azure_deployment'  => $cfg['azure_deployment'],
        'azure_api_version' => $cfg['azure_api_version'],
        'compatible_base_url' => $cfg['compatible_base_url'],
    ];
}

/**
 * Persist a config. Validates provider; encrypts the key; honours
 * masked/empty "no change" so saving provider+model alone never wipes the key.
 *
 * @param string $ns  a registered namespace, e.g. 'workflow_ai'; an unknown one throws
 * @param array $data ['provider','model','api_key'?]
 */
function aiSettingsSave(PDO $conn, string $ns, array $data): void
{
    aiSettingsEntry($ns); // throws on bad ns
    $keys = aiSettingsKeys($ns);

    $provider = $data['provider'] ?? 'anthropic';
    if (AiProvider::tryFrom((string)$provider) === null) {
        throw new InvalidArgumentException('Invalid provider');
    }
    $model = trim((string)($data['model'] ?? ''));

    // TRAP: a kept key goes only to the address it was saved for (includes/secret_targets.php).
    // Changing the Azure endpoint or a custom server's base URL with the key field left blank
    // would otherwise send the saved key to the new address - a way for whoever may edit these
    // settings to receive it. Checked BEFORE anything is written, so a refusal changes nothing.
    require_once __DIR__ . '/secret_targets.php';
    $cur = [];
    $st = $conn->prepare("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN (?, ?, ?, ?)");
    $st->execute([$keys['api_key'], $keys['azure_endpoint'], $keys['compatible_base_url'], $keys['provider']]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $cur[$r['setting_key']] = (string)$r['setting_value'];
    // Not when the switch drops an untyped key anyway (to or from a custom endpoint - below):
    // then nothing is carried. Every other kept key is guarded, provider switch or not.
    $wasProvider = ($cur[$keys['provider']] ?? '') ?: aiSettingsEntry($ns)['default_provider'];
    $keyDropped = $wasProvider !== $provider && ($provider === 'openai_compatible' || $wasProvider === 'openai_compatible');
    secretTargetGuard(!$keyDropped && ($cur[$keys['api_key']] ?? '') !== '', !isMaskedNoChangeValue($data['api_key'] ?? '') || !empty($data['clear_api_key']),
        ['azure' => $cur[$keys['azure_endpoint']] ?? '', 'base' => $cur[$keys['compatible_base_url']] ?? ''],
        // Only the address THIS provider sends the key to (the other is kept but unused).
        ['azure' => $provider === 'azure' && array_key_exists('azure_endpoint', $data) ? (string)$data['azure_endpoint'] : null,
         'base'  => $provider === 'openai_compatible' && array_key_exists('compatible_base_url', $data) ? (string)$data['compatible_base_url'] : null]);

    $upsert = function (string $key, string $value) use ($conn) {
        // UPDATE-then-INSERT (matches save_email_settings.php) keeps it portable.
        $upd = $conn->prepare("UPDATE system_settings SET setting_value = :v WHERE setting_key = :k");
        $upd->execute([':k' => $key, ':v' => $value]);
        if ($upd->rowCount() === 0) {
            $ins = $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (:k, :v)
                                   ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
            $ins->execute([':k' => $key, ':v' => $value]);
        }
    };

    /* Azure's three fields. Written whenever they are PRESENT in the payload,
       not only when the provider is Azure — so switching to OpenAI and back does
       not silently empty an endpoint the administrator spent time getting right.
       The provider row alone decides which configuration is actually used. */
    foreach (['azure_endpoint', 'azure_deployment', 'azure_api_version'] as $f) {
        if (array_key_exists($f, $data)) {
            $upsert($keys[$f], trim((string)$data[$f]));
        }
    }

    /* GH #192: the custom endpoint's address. Checked when it is the provider in
       use - an address FreeITSM will not send to is better refused here than
       found at the first AI request. Kept whatever the provider, like Azure's,
       so switching away and back does not empty it; an unusable one is simply
       not stored when it is not in use. */
    if (array_key_exists('compatible_base_url', $data)) {
        $baseUrl = trim((string)$data['compatible_base_url']);
        if ($provider === 'openai_compatible') {
            if (!aiCompatibleBaseUrlValid($baseUrl)) {
                throw new InvalidArgumentException('Enter the base URL as an http:// or https:// address, for example http://llm-host:11434/v1');
            }
            if ($model === '') {
                throw new InvalidArgumentException('Enter the model ID, exactly as the server names it.');
            }
        }
        if ($baseUrl === '' || aiCompatibleBaseUrlValid($baseUrl)) {
            $upsert($keys['compatible_base_url'], $baseUrl);
        }
    } elseif ($provider === 'openai_compatible') {
        throw new InvalidArgumentException('Enter the base URL as an http:// or https:// address, for example http://llm-host:11434/v1');
    }

    $old = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
    $old->execute([$keys['provider']]);
    // TRAP (GH #449): no row is not "no provider" - it is the namespace's DEFAULT, which is
    // what aiSettingsLoad() has been using all along. Read as '' it skipped the key-drop
    // below on exactly the upgraded install that has only ever had a key row, and the
    // OpenAI key went with the feature to a custom server.
    $oldProvider = (string)($old->fetchColumn() ?: aiSettingsEntry($ns)['default_provider']);

    $upsert($keys['provider'], $provider);
    $upsert($keys['model'], $model);

    // Key: only write when the user actually entered a new one.
    $rawKey = $data['api_key'] ?? '';
    if (!isMaskedNoChangeValue($rawKey)) {
        $upsert($keys['api_key'], encryptValue(trim((string)$rawKey)));
    } elseif (!empty($data['clear_api_key'])) {
        // GH #192: a custom endpoint's key is optional, so it must be removable.
        $upsert($keys['api_key'], '');
    } elseif ($oldProvider !== '' && $oldProvider !== $provider
              && ($provider === 'openai_compatible' || $oldProvider === 'openai_compatible')) {
        /* 🔴 TRAP: a kept key follows the feature to its NEW address. Switching
           from OpenAI to a custom endpoint without typing a key would otherwise
           send the OpenAI key, as a Bearer token, to whatever server the base URL
           names - and switching back would send a local server's key to OpenAI.
           Across that boundary an untyped key is dropped, never carried. */
        $upsert($keys['api_key'], '');
    }
}

/**
 * Is this feature's AI set up? For deciding whether to SHOW an AI button at all
 * (GH #309) - a button that only says "no API key" after the click is clutter on
 * an install that does not use AI.
 *
 * Uses aiConfigured(), never an empty-key test (a custom endpoint needs no key).
 * Any failure reading the settings - a part-migrated install - counts as not set up.
 *
 * @param string $ns  a registered namespace, e.g. 'knowledge_ai'
 */
function aiFeatureReady(PDO $conn, string $ns): bool
{
    try {
        return aiConfigured(aiSettingsLoad($conn, $ns));
    } catch (Throwable $e) {
        return false;
    }
}
