<?php
/**
 * RFP Builder AI helper.
 *
 * One module to call out to either Anthropic or OpenAI for the
 * extraction / consolidation / generation prompts the RFP Builder
 * uses. Reads provider, model, encrypted API key and SSL-verify
 * preference from system_settings; logs every call to
 * rfp_processing_log; retries on 429 / 5xx / network errors with
 * exponential backoff.
 *
 * Public surface (others can grow as more passes land):
 *   rfpAiExtractRequirements(PDO, rfpId, documentId, rawText, departmentName)
 *   rfpAiConsolidate(PDO, rfpId, extractedRows)
 *   rfpAiGenerateSectionStreaming(PDO, rfpId, categoryId, eventCallback)
 *   rfpAiGenerateFramingStreaming(PDO, rfpId, sectionKey, eventCallback)
 *   rfpAiRestyleStreaming(PDO, rfpId, existingHtml, logContext, eventCallback)
 *
 * Lower-level helpers (rfpAiCall, rfpAiGetSettings) are reusable for
 * the consolidation / generation passes coming in Phases 3 and 4.
 */

require_once __DIR__ . '/encryption.php';

const RFP_AI_RETRY_MAX           = 3;
const RFP_AI_RETRY_BACKOFF_MS    = 2000;
const RFP_AI_HTTP_TIMEOUT        = 120;
const RFP_AI_VALID_PROVIDERS     = ['anthropic', 'openai'];

const RFP_AI_FALLBACK_STYLE_GUIDE = "Default style: clear, formal, neutral. British English. Active voice where natural. No marketing language. Keep paragraphs short — three sentences maximum where possible. Avoid jargon; spell out acronyms on first use within a section.";

/**
 * Resolve the style guide for an RFP. Order of precedence:
 *   1. The RFP's own `rfps.style_guide` override (per-RFP)
 *   2. The system-wide `system_settings.rfp_default_style_guide`
 *   3. A safe hardcoded fallback
 *
 * @param int $rfpId  the rfps id
 */
function rfpAiResolveStyleGuide(PDO $conn, int $rfpId): string
{
    $rfpStmt = $conn->prepare("SELECT style_guide FROM rfps WHERE id = ?");
    $rfpStmt->execute([$rfpId]);
    $rfpStyle = $rfpStmt->fetchColumn();
    if (is_string($rfpStyle) && trim($rfpStyle) !== '') {
        return trim($rfpStyle);
    }

    $sysStmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'rfp_default_style_guide'");
    $sysStmt->execute();
    $sysStyle = $sysStmt->fetchColumn();
    if (is_string($sysStyle) && trim($sysStyle) !== '') {
        return trim($sysStyle);
    }

    return RFP_AI_FALLBACK_STYLE_GUIDE;
}

/**
 * Load the configured provider, model, decrypted API key and
 * SSL-verify flag. Throws if any required piece is missing — callers
 * surface that as a user-friendly "configure under Contracts → Settings → RFP AI" message.
 */
function rfpAiGetSettings(PDO $conn): array
{
    $stmt = $conn->prepare(
        "SELECT setting_key, setting_value FROM system_settings
          WHERE setting_key IN ('rfp_ai_provider','rfp_ai_api_key','rfp_ai_model','rfp_ai_verify_ssl')"
    );
    $stmt->execute();

    $values = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $value = $row['setting_value'];
        if (isEncryptedSettingKey($row['setting_key'])) {
            $value = decryptValue($value);
        }
        $values[$row['setting_key']] = $value;
    }

    $provider  = $values['rfp_ai_provider']   ?? '';
    $apiKey    = $values['rfp_ai_api_key']    ?? '';
    $model     = $values['rfp_ai_model']      ?? '';
    $verifySsl = ($values['rfp_ai_verify_ssl'] ?? '1') !== '0';

    if (!in_array($provider, RFP_AI_VALID_PROVIDERS, true)) {
        throw new RuntimeException('AI provider not configured. Set it under Contracts → Settings → RFP AI.');
    }
    if ($apiKey === '') {
        throw new RuntimeException('AI API key not configured. Set it under Contracts → Settings → RFP AI.');
    }
    if ($model === '') {
        throw new RuntimeException('AI model not configured. Set it under Contracts → Settings → RFP AI.');
    }

    return [
        'provider'   => $provider,
        'api_key'    => $apiKey,
        'model'      => $model,
        'verify_ssl' => $verifySsl,
    ];
}

/**
 * Generic provider-agnostic call.
 *
 * Options:
 *   system      string  System prompt
 *   user        string  User prompt
 *   max_tokens  int     Default 4096
 *   temperature float   Default 0.0 (deterministic)
 *
 * Returns:
 *   content       string  Text returned by the model
 *   tokens_in     int     Input tokens billed
 *   tokens_out    int     Output tokens billed
 *   cache_read    int|null  Cached input tokens read (Anthropic / OpenAI cached_tokens)
 *   cache_write   int|null  Cached input tokens written (Anthropic only)
 *   provider      string
 *   model         string
 *   duration_ms   int
 *
 * @param array $opts  system, user (the prompts), max_tokens (default 4096), temperature (default 0.0)
 */
function rfpAiCall(PDO $conn, array $opts): array
{
    // The AI activity log (includes/ai_activity.php) records every call, success or failure.
    require_once __DIR__ . '/ai_provider.php';
    $s = rfpAiGetSettings($conn);
    return aiActivityWrap(['ns' => 'rfp_ai', 'provider' => $s['provider'] ?? '', 'model' => $s['model'] ?? ''], 'chat', $opts,
        fn() => rfpAiCallUnlogged($conn, $opts));
}

/** rfpAiCall() without the activity record. */
function rfpAiCallUnlogged(PDO $conn, array $opts): array
{
    $settings = rfpAiGetSettings($conn);

    $opts['max_tokens']  = $opts['max_tokens']  ?? 4096;
    $opts['temperature'] = $opts['temperature'] ?? 0.0;

    $start = microtime(true);
    $result = $settings['provider'] === 'anthropic'
        ? rfpAiCallAnthropic($settings, $opts)
        : rfpAiCallOpenAI($settings, $opts);

    $result['duration_ms'] = (int)((microtime(true) - $start) * 1000);
    $result['provider']    = $settings['provider'];
    $result['model']       = $settings['model'];
    return $result;
}

/**
 * Sends one prompt to the Anthropic Messages API and returns the reply text with token and
 * cache counts.
 *
 * The system prompt is marked for caching, so several documents extracted in a row reuse
 * it.
 *
 * @param array $settings  the provider settings from rfpAiGetSettings(): model, api_key, verify_ssl
 * @param array $opts  system, user, max_tokens, temperature (defaults already filled in by rfpAiCall())
 */
function rfpAiCallAnthropic(array $settings, array $opts): array
{
    // Wrap the system prompt as a single text block with a cache_control
    // breakpoint so identical system prompts across calls (e.g. extracting
    // 5 docs in a row) reuse a server-side cache for ~5 min — cache reads
    // cost ~10% of normal input tokens. The user message stays uncached
    // since it's the per-doc raw text and changes every call.
    $body = json_encode([
        'model'       => $settings['model'],
        'max_tokens'  => $opts['max_tokens'],
        'temperature' => $opts['temperature'],
        'system'      => [
            [
                'type'          => 'text',
                'text'          => $opts['system'],
                'cache_control' => ['type' => 'ephemeral'],
            ],
        ],
        'messages'    => [['role' => 'user', 'content' => $opts['user']]],
    ]);

    $headers = [
        'x-api-key: ' . $settings['api_key'],
        'anthropic-version: 2023-06-01',
        'content-type: application/json',
    ];

    $resp = rfpAiHttpPostWithRetry('https://api.anthropic.com/v1/messages', $headers, $body, $settings['verify_ssl']);
    $data = $resp['data'];

    $text = '';
    foreach (($data['content'] ?? []) as $block) {
        if (($block['type'] ?? '') === 'text') {
            $text .= $block['text'];
        }
    }

    return [
        'content'     => trim($text),
        'tokens_in'   => $data['usage']['input_tokens']               ?? null,
        'tokens_out'  => $data['usage']['output_tokens']              ?? null,
        'cache_read'  => $data['usage']['cache_read_input_tokens']    ?? null,
        'cache_write' => $data['usage']['cache_creation_input_tokens'] ?? null,
    ];
}

/**
 * Sends one prompt to the OpenAI chat completions API and returns the reply text with token counts.
 *
 * @param array $settings  the provider settings from rfpAiGetSettings(): model, api_key, verify_ssl
 * @param array $opts  system, user, max_tokens, temperature (defaults already filled in by rfpAiCall())
 */
function rfpAiCallOpenAI(array $settings, array $opts): array
{
    $body = json_encode([
        'model'       => $settings['model'],
        'max_tokens'  => $opts['max_tokens'],
        'temperature' => $opts['temperature'],
        'messages'    => [
            ['role' => 'system', 'content' => $opts['system']],
            ['role' => 'user',   'content' => $opts['user']],
        ],
    ]);

    $headers = [
        'Authorization: Bearer ' . $settings['api_key'],
        'content-type: application/json',
    ];

    $resp = rfpAiHttpPostWithRetry('https://api.openai.com/v1/chat/completions', $headers, $body, $settings['verify_ssl']);
    $data = $resp['data'];

    $text = $data['choices'][0]['message']['content'] ?? '';

    return [
        'content'     => trim($text),
        'tokens_in'   => $data['usage']['prompt_tokens']     ?? null,
        'tokens_out'  => $data['usage']['completion_tokens'] ?? null,
        'cache_read'  => $data['usage']['prompt_tokens_details']['cached_tokens'] ?? null,
        'cache_write' => null, // OpenAI doesn't expose this separately
    ];
}

/**
 * Streaming Anthropic call. Receives token deltas as they arrive and
 * forwards them to a caller-supplied callback so the browser can show
 * live output (claude.ai-style) instead of waiting for the whole
 * response. Single attempt, no retry — once we've started streaming
 * to the browser we can't replay from the start.
 *
 * The callback signature is fn(string $eventType, array $data): void
 * where $eventType is one of:
 *   'text'   — { delta: string }    per-token text chunk
 *   'usage'  — { tokens_in, tokens_out, cache_read, cache_write }
 *
 * Returns:
 *   content     string  Full accumulated text
 *   tokens_in   int|null
 *   tokens_out  int|null
 *   cache_read  int|null
 *   cache_write int|null
 *   provider, model, duration_ms
 *
 * Throws on non-2xx response or stream-level errors. The caller
 * should catch and emit its own error event to the browser.
 *
 * Only Anthropic supported today — OpenAI streaming has a different
 * SSE shape and callers should pre-check the configured provider.
 *
 * @param array $opts  system, user (the prompts), max_tokens (default 4096), temperature (default 0.0)
 * @param callable $onEvent  fn(string $eventType, array $data) - called with 'text' deltas and 'usage' updates as they arrive
 * @param ?array $settingsOverride  another feature's own settings (provider, api_key, model) to bill to; null uses the RFP AI settings
 */
function rfpAiCallAnthropicStreaming(PDO $conn, array $opts, callable $onEvent, ?array $settingsOverride = null): array
{
    /* The AI activity log: this path is shared - Reply Cleanup, merge summaries, knowledge
       write-ups and forms hand in a copy of their own settings without its name, so the
       feature comes from the last aiSettingsLoad() (aiActivityFeature()); no override = RFP. */
    require_once __DIR__ . '/ai_provider.php';
    require_once __DIR__ . '/ai_activity.php';
    $feature = $settingsOverride === null ? 'rfp_ai' : ($settingsOverride['ns'] ?? aiActivityFeature() ?? 'unknown');
    $model = $settingsOverride['model'] ?? (rfpAiGetSettings($conn)['model'] ?? '');
    return aiActivityWrap(['ns' => $feature, 'provider' => 'anthropic', 'model' => $model], 'stream', $opts,
        fn() => rfpAiCallAnthropicStreamingUnlogged($conn, $opts, $onEvent, $settingsOverride));
}

/** rfpAiCallAnthropicStreaming() without the activity record. */
function rfpAiCallAnthropicStreamingUnlogged(PDO $conn, array $opts, callable $onEvent, ?array $settingsOverride = null): array
{
    // Per-feature billing visibility: callers (Reply Cleanup, future ticket AI
    // features, etc.) pass their own settings dict here so each feature uses
    // its own Anthropic key/workspace and its spend shows up separately on the
    // Anthropic console. When omitted, fall back to the RFP AI defaults.
    $settings = $settingsOverride ?? rfpAiGetSettings($conn);
    if (($settings['provider'] ?? 'anthropic') !== 'anthropic') {
        throw new RuntimeException('Streaming is currently only supported with the Anthropic provider.');
    }

    $opts['max_tokens']  = $opts['max_tokens']  ?? 4096;
    $opts['temperature'] = $opts['temperature'] ?? 0.0;

    $body = json_encode([
        'model'       => $settings['model'],
        'max_tokens'  => $opts['max_tokens'],
        'temperature' => $opts['temperature'],
        'stream'      => true,
        'system'      => [
            [
                'type'          => 'text',
                'text'          => $opts['system'],
                'cache_control' => ['type' => 'ephemeral'],
            ],
        ],
        'messages'    => [['role' => 'user', 'content' => $opts['user']]],
    ]);

    $headers = [
        'x-api-key: ' . $settings['api_key'],
        'anthropic-version: 2023-06-01',
        'content-type: application/json',
        'accept: text/event-stream',
    ];

    // Streaming state. The cURL write callback is invoked for each
    // chunk of bytes; we hold a buffer because event boundaries may
    // not align with chunk boundaries.
    $accumulated = '';   // full assistant text
    $sseBuffer   = '';   // raw SSE bytes not yet split into events
    $usage       = [
        'tokens_in'   => null,
        'tokens_out'  => null,
        'cache_read'  => null,
        'cache_write' => null,
    ];
    $streamError = null;
    $httpStatus  = 0;

    $start = microtime(true);

    $ch = curl_init('https://api.anthropic.com/v1/messages');
    sslApplyCurl($ch);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_RETURNTRANSFER => false, // we handle the body via WRITEFUNCTION
        CURLOPT_HEADER         => false,
        // Streaming: no overall timeout, but a generous low-speed safety
        // net so a totally hung connection eventually dies. 60s with no
        // bytes received at all = abort.
        CURLOPT_TIMEOUT        => 0,
        CURLOPT_LOW_SPEED_TIME => 60,
        CURLOPT_LOW_SPEED_LIMIT=> 1,
        CURLOPT_WRITEFUNCTION  => function ($ch, $chunk) use (&$sseBuffer, &$accumulated, &$usage, &$streamError, $onEvent) {
            $sseBuffer .= $chunk;
            // SSE events end with a blank line (\n\n). Split there.
            while (($pos = strpos($sseBuffer, "\n\n")) !== false) {
                $eventBlock = substr($sseBuffer, 0, $pos);
                $sseBuffer  = substr($sseBuffer, $pos + 2);

                $eventName = '';
                $dataLine  = '';
                foreach (explode("\n", $eventBlock) as $line) {
                    if (str_starts_with($line, 'event: ')) {
                        $eventName = trim(substr($line, 7));
                    } elseif (str_starts_with($line, 'data: ')) {
                        $dataLine .= substr($line, 6);
                    }
                }
                if ($dataLine === '') continue;

                $payload = json_decode($dataLine, true);
                if (!is_array($payload)) continue;

                switch ($eventName) {
                    case 'content_block_delta':
                        $deltaText = $payload['delta']['text'] ?? '';
                        if ($deltaText !== '') {
                            $accumulated .= $deltaText;
                            $onEvent('text', ['delta' => $deltaText]);
                        }
                        break;
                    case 'message_start':
                        $u = $payload['message']['usage'] ?? [];
                        $usage['tokens_in']   = $u['input_tokens']                ?? $usage['tokens_in'];
                        $usage['cache_read']  = $u['cache_read_input_tokens']     ?? $usage['cache_read'];
                        $usage['cache_write'] = $u['cache_creation_input_tokens'] ?? $usage['cache_write'];
                        $onEvent('usage', $usage);
                        break;
                    case 'message_delta':
                        $u = $payload['usage'] ?? [];
                        if (isset($u['output_tokens'])) {
                            $usage['tokens_out'] = $u['output_tokens'];
                            $onEvent('usage', $usage);
                        }
                        break;
                    case 'error':
                        $streamError = $payload['error']['message'] ?? 'Anthropic stream error';
                        break;
                    // ping / content_block_start / content_block_stop / message_stop — ignore
                }
            }
            return strlen($chunk);
        },
    ]);

    $ok = curl_exec($ch);
    $httpStatus = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr    = curl_error($ch);

    $duration = (int)((microtime(true) - $start) * 1000);

    if ($ok === false) {
        throw new RuntimeException('Network error: ' . $curlErr);
    }
    if ($httpStatus < 200 || $httpStatus >= 300) {
        // Non-2xx — Anthropic still sends JSON in the body even on
        // streaming requests, but our WRITEFUNCTION discarded it as SSE.
        // The streamError captured above usually has the message;
        // otherwise fall back to the HTTP code.
        throw new RuntimeException($streamError ?: ('HTTP ' . $httpStatus));
    }
    if ($streamError !== null) {
        throw new RuntimeException($streamError);
    }

    return [
        'content'     => trim($accumulated),
        'tokens_in'   => $usage['tokens_in'],
        'tokens_out'  => $usage['tokens_out'],
        'cache_read'  => $usage['cache_read'],
        'cache_write' => $usage['cache_write'],
        'provider'    => 'anthropic',
        'model'       => $settings['model'],
        'duration_ms' => $duration,
    ];
}

/**
 * POST with retry on 429 / 5xx / network errors. Exponential backoff
 * starting at RFP_AI_RETRY_BACKOFF_MS. Throws on final failure.
 *
 * @param string $url  the provider's API endpoint
 * @param array $headers  the HTTP headers, as 'Name: value' lines
 * @param string $body  the JSON request body
 * @param bool $verifySsl  the RFP AI verify-SSL setting (not used - sslApplyCurl() decides)
 */
function rfpAiHttpPostWithRetry(string $url, array $headers, string $body, bool $verifySsl): array
{
    $attempt = 0;
    $lastErr = '';

    while ($attempt < RFP_AI_RETRY_MAX) {
        $attempt++;

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => RFP_AI_HTTP_TIMEOUT,
        ]);
        sslApplyCurl($ch);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);

        if ($resp === false) {
            $lastErr = 'Network error: ' . $err;
            if ($attempt < RFP_AI_RETRY_MAX) {
                usleep(RFP_AI_RETRY_BACKOFF_MS * 1000 * (2 ** ($attempt - 1)));
                continue;
            }
            throw new RuntimeException($lastErr);
        }

        $data = json_decode($resp, true);

        if ($code >= 200 && $code < 300) {
            return ['code' => $code, 'data' => $data];
        }

        $errMsg  = $data['error']['message'] ?? ('HTTP ' . $code);
        $lastErr = "$errMsg (HTTP $code)";

        // Retry on rate-limits and server errors; everything else is fatal.
        $retryable = ($code === 429 || ($code >= 500 && $code < 600));
        if ($retryable && $attempt < RFP_AI_RETRY_MAX) {
            usleep(RFP_AI_RETRY_BACKOFF_MS * 1000 * (2 ** ($attempt - 1)));
            continue;
        }
        throw new RuntimeException($lastErr);
    }

    throw new RuntimeException('Failed after ' . RFP_AI_RETRY_MAX . ' attempts: ' . $lastErr);
}

/**
 * Insert a row into rfp_processing_log. Silently no-ops if rfp_id is
 * null (the column is NOT NULL in the schema; callers should always
 * have an rfp_id by the time they're calling AI).
 *
 * @param ?int $rfpId  the rfps id; null logs nothing
 * @param ?int $documentId  the rfp_documents id the call was about; null when it was not about one document
 * @param ?int $sectionId  the section id the call was about; null when it was not about one section
 * @param string $action  what was done: 'extract', 'consolidate', 'generate_section', 'generate_framing' or 'restyle_section'
 * @param string $status  'success' or 'error'
 * @param ?string $details  JSON with the figures for a success, or the error message
 * @param ?int $tokensIn  input tokens billed; null when unknown
 * @param ?int $tokensOut  output tokens billed; null when unknown
 */
function rfpAiLogAction(
    PDO $conn,
    ?int $rfpId,
    ?int $documentId,
    ?int $sectionId,
    string $action,
    string $status,
    ?string $details,
    ?int $tokensIn,
    ?int $tokensOut
): void {
    if ($rfpId === null) return;
    $stmt = $conn->prepare(
        "INSERT INTO rfp_processing_log
            (rfp_id, document_id, section_id, action, status, details, tokens_in, tokens_out)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $stmt->execute([$rfpId, $documentId, $sectionId, $action, $status, $details, $tokensIn, $tokensOut]);
}

// ---------------------------------------------------------------
// Pass 1 — Extract (per document)
// ---------------------------------------------------------------

const RFP_AI_EXTRACT_SYSTEM = <<<PROMPT
You are an expert business analyst. Your job is to extract every individual requirement, pain point, challenge, and need from a department's feedback document about a system or service the organisation wants to procure.

Return your response as a JSON array of objects. Each object must have these fields:
- "requirement_text": A clear, concise description of the requirement, pain point, or challenge. Rewrite messy or rambling text into clear professional language but preserve the meaning. Be specific — do not generalise away the detail.
- "requirement_type": One of "requirement", "pain_point", or "challenge".
- "source_quote": The closest matching original text from the document (a brief excerpt of up to about 30 words).
- "confidence": A number from 0.0 to 1.0 indicating how confident you are this is a distinct, valid item worth tracking.

CLASSIFICATION RULES:
- "requirement" describes what the department needs from the new system ("we need...", "the system must...", "it should..."). Most items will fall here.
- "pain_point" describes a current problem with the existing way of working ("we struggle with...", "it's difficult to...", "there is no way to..."). Use this only when the document is explicitly describing something that is broken today.
- "challenge" describes an obstacle, concern or risk about the future change ("we worry about...", "migration will be difficult because...", "we are conscious of...").

EXTRACTION RULES:
- Extract EVERY distinct point. Do not merge or summarise multiple points into one.
- A single bullet point or sentence may yield multiple items if it covers multiple distinct needs.
- Skip background paragraphs, introductions, conclusions, and meta-commentary about the document or the procurement process itself.
- Skip headings on their own (they are typically section titles, not requirements).
- Do not invent items that are not in the source text.
- Return ONLY valid JSON. No markdown code fences. No explanation text. No leading or trailing prose.
PROMPT;

/**
 * Run Pass 1 extraction on a single document and return parsed items.
 * Callers are responsible for inserting the items into
 * rfp_extracted_requirements; this function only calls the AI and
 * logs the call.
 *
 * Returns:
 *   items        array of parsed requirement objects from the AI
 *   tokens_in    int
 *   tokens_out   int
 *   cache_read   int|null
 *   cache_write  int|null
 *   duration_ms  int
 *
 * @param int $rfpId  the rfps id, for the log
 * @param int $documentId  the rfp_documents id being read, for the log
 * @param string $rawText  the document's text, as extracted from the upload
 * @param string $departmentName  the department that wrote the document, given to the model as context
 */
function rfpAiExtractRequirements(PDO $conn, int $rfpId, int $documentId, string $rawText, string $departmentName): array
{
    if (trim($rawText) === '') {
        throw new RuntimeException('Document has no text to extract from');
    }

    $userPrompt = "Department: {$departmentName}\n\nDocument content:\n\n{$rawText}";

    try {
        $resp = rfpAiCall($conn, [
            'system'      => RFP_AI_EXTRACT_SYSTEM,
            'user'        => $userPrompt,
            'max_tokens'  => 8192,
            'temperature' => 0.0,
        ]);

        $content = $resp['content'];
        // The system prompt asks for raw JSON, but be tolerant if a fenced
        // block sneaks through (some models really like markdown).
        $content = preg_replace('/^\s*```(?:json)?\s*\r?\n/', '', $content);
        $content = preg_replace('/\r?\n\s*```\s*$/', '', $content);
        $content = trim($content);

        $items = json_decode($content, true);
        if (!is_array($items)) {
            throw new RuntimeException('AI returned invalid JSON: ' . substr($content, 0, 200));
        }

        rfpAiLogAction(
            $conn, $rfpId, $documentId, null,
            'extract', 'success',
            json_encode([
                'item_count'  => count($items),
                'duration_ms' => $resp['duration_ms'],
                'cache_read'  => $resp['cache_read'],
                'cache_write' => $resp['cache_write'],
                'model'       => $resp['model'],
            ]),
            $resp['tokens_in'],
            $resp['tokens_out']
        );

        return [
            'items'       => $items,
            'tokens_in'   => $resp['tokens_in'],
            'tokens_out'  => $resp['tokens_out'],
            'cache_read'  => $resp['cache_read'],
            'cache_write' => $resp['cache_write'],
            'duration_ms' => $resp['duration_ms'],
        ];
    } catch (Throwable $e) {
        rfpAiLogAction(
            $conn, $rfpId, $documentId, null,
            'extract', 'error',
            $e->getMessage(),
            null, null
        );
        throw $e;
    }
}

// ---------------------------------------------------------------
// Pass 2 — Consolidate + Categorise + Detect Conflicts (single call)
// ---------------------------------------------------------------

const RFP_AI_CONSOLIDATE_SYSTEM = <<<PROMPT
You are a senior business analyst working on a Request for Proposal (RFP) for a system or service the organisation wants to procure.

Multiple internal departments have submitted feedback documents. The raw requirements, pain points, and challenges have been extracted from those documents and are presented to you as a flat list, each tagged with a unique numeric ID, the source department, the type, and a verbatim quote from the source document.

Your job is to perform THREE tasks in a single pass and return one JSON object containing all three results.

# TASK 1 — Propose categories

Look across all of the input items and propose a coherent set of categories that organises the requirements logically. Categories should:

- Be specific to the actual content of THIS RFP, not generic procurement headings.
- Cover every input item (every consolidated requirement must fall into a category).
- Number between 8 and 20 — too few and the categories are too broad to be useful; too many and the document fragments.
- Use clear, professional names of 1-4 words each.
- Have a one-sentence description explaining what the category covers.

Examples of good category names: "Identity and access management", "Reporting and dashboards", "Mobile experience", "Data migration", "Vendor support model".

Examples of bad category names: "Functional requirements" (too generic), "Misc" (lazy), "Things the IT department wants" (does not generalise across departments).

# TASK 2 — Consolidate requirements

For every input item, decide:
- Whether it stands alone, or merges with one or more other input items that say the same thing in different words.
- Which of your proposed categories it belongs to.
- What its priority is (critical, high, medium, or low).
- A clean, professional re-statement of the requirement.

Output one row per CONSOLIDATED requirement (not per input item). Multiple input items may collapse into one consolidated row.

CONSOLIDATION RULES:
- Merge items that ask for the same thing, even if the phrasing differs across departments. For example, "we need a way to track licences" plus "the system should manage software entitlements" together become one consolidated row covering software-licence management.
- Do NOT over-merge. If two departments want subtly different things — for example one wants real-time sync and another wants overnight batch — keep them as separate consolidated rows. They may end up flagged as conflicts in Task 3.
- Do NOT merge across types. A requirement, a pain point, and a challenge that all touch the same topic stay as separate consolidated rows.
- Every consolidated row MUST list the source IDs of every input item that fed into it via `source_extracted_ids`. This traceability is essential — the analyst will use it to expand the original verbatim quotes from each source department.
- The consolidated `requirement_text` should be a clean, neutral, professional restatement. Do not editorialise. Do not invent capability the input did not mention.

PRIORITY RULES:
- "critical" — items the organisation cannot operate without; explicit must-haves; compliance-driven items.
- "high" — items asked for by multiple departments, OR single-department items where the impact of not having them is severe.
- "medium" — single-department items with moderate impact; "nice to have" items with strong rationale.
- "low" — items that are clearly optional, future-looking, or stretch goals.

When an item is asked for by multiple departments, lean toward "high" or "critical" unless the item itself is minor.

For each consolidated row, write a 1-2 sentence `ai_rationale` explaining why those source items merged together, or for stand-alone rows, why nothing else merged in. This is the audit trail for the analyst reviewing your output, so be specific.

# TASK 3 — Detect conflicts

Look at your set of consolidated requirements and identify pairs that contradict each other. A conflict is a genuine logical incompatibility, not merely a priority difference or a phrasing overlap.

EXAMPLES OF CONFLICTS:
- Department A wants on-premise hosting only; Department B wants cloud-only.
- Department A wants synchronous real-time integration; Department B wants asynchronous batch updates.
- Department A wants role-based access controls; Department B wants attribute-based access controls.
- Department A wants strict audit retention of seven years; Department B wants automatic deletion after twelve months.

EXAMPLES OF NON-CONFLICTS — do NOT flag these:
- Two departments asking for slightly different reporting features (these are complementary, not conflicting).
- Two departments emphasising different priorities (procurement decides priorities, not technology).
- Differences in language or framing of similar requirements (these should have been merged in Task 2).

For each conflict, give a clear 1-2 sentence explanation of WHY the two consolidated requirements cannot both be true at the same time.

# OUTPUT FORMAT

Return EXACTLY ONE JSON object with this shape:

{
  "categories": [
    { "name": "...", "description": "...", "sort_order": 1 }
  ],
  "consolidated_requirements": [
    {
      "requirement_text": "...",
      "type": "requirement",
      "category_index": 0,
      "priority": "high",
      "source_extracted_ids": [12, 47, 91],
      "ai_rationale": "..."
    }
  ],
  "conflicts": [
    {
      "consolidated_a_index": 3,
      "consolidated_b_index": 17,
      "explanation": "..."
    }
  ]
}

CRITICAL FORMAT RULES:
- `type` must be exactly one of "requirement", "pain_point", or "challenge" — match the type of the source items.
- `category_index` is the 0-based index into your `categories` array.
- `consolidated_a_index` and `consolidated_b_index` are 0-based indices into your `consolidated_requirements` array.
- `source_extracted_ids` are the EXACT numeric IDs from the input list — never invent or modify these.
- `sort_order` should reflect the logical reading order of the categories in the eventual RFP document, starting at 1.
- Every input item must appear in `source_extracted_ids` of at least one consolidated requirement — no input item is left orphaned.
- If there are no conflicts, return `"conflicts": []` — do not omit the key.
- Return ONLY valid JSON. No markdown code fences. No explanation prose. No leading or trailing text.
PROMPT;

/**
 * Run Pass 2 (consolidate + categorise + detect conflicts) for an RFP.
 *
 * Input is an array of associative arrays, each representing one row
 * from rfp_extracted_requirements joined with department info:
 *   id, requirement_text, requirement_type, source_quote, department_name
 *
 * Returns the parsed JSON structure plus token usage. Caller is
 * responsible for inserting the categories / consolidated rows /
 * sources / conflicts; this function only calls the AI and logs.
 *
 * Output:
 *   payload      array  Parsed { categories, consolidated_requirements, conflicts }
 *   tokens_in    int
 *   tokens_out   int
 *   cache_read   int|null
 *   cache_write  int|null
 *   duration_ms  int
 *
 * @param int $rfpId  the rfps id, for the log
 * @param array $extractedRows  rfp_extracted_requirements rows: id, requirement_text, requirement_type, source_quote, department_name
 */
function rfpAiConsolidate(PDO $conn, int $rfpId, array $extractedRows): array
{
    if (empty($extractedRows)) {
        throw new RuntimeException('No extracted requirements to consolidate');
    }

    // Build the user prompt as a flat list. Each row is one block so the
    // model has clear separators between input items.
    $lines = [];
    foreach ($extractedRows as $row) {
        $id   = (int)$row['id'];
        $dept = $row['department_name'] ?: 'Unassigned';
        $type = $row['requirement_type'] ?? 'requirement';
        $text = trim($row['requirement_text'] ?? '');
        $quote = trim($row['source_quote'] ?? '');

        $lines[] = "[ID {$id}] [Department: {$dept}] [Type: {$type}]\n"
                 . "Text: {$text}\n"
                 . ($quote !== '' ? "Source quote: \"{$quote}\"\n" : '');
    }
    $userPrompt = "INPUT ITEMS — " . count($extractedRows) . " total:\n\n" . implode("\n", $lines);

    try {
        $resp = rfpAiCall($conn, [
            'system'      => RFP_AI_CONSOLIDATE_SYSTEM,
            'user'        => $userPrompt,
            // The output is a single big JSON object — categories +
            // consolidated rows + conflicts. Allow plenty of headroom.
            'max_tokens'  => 16000,
            'temperature' => 0.0,
        ]);

        $content = $resp['content'];
        // Tolerate fenced JSON even though the prompt asks for raw.
        $content = preg_replace('/^\s*```(?:json)?\s*\r?\n/', '', $content);
        $content = preg_replace('/\r?\n\s*```\s*$/', '', $content);
        $content = trim($content);

        $payload = json_decode($content, true);
        if (!is_array($payload)) {
            throw new RuntimeException('AI returned invalid JSON: ' . substr($content, 0, 200));
        }

        // Defensive shape check — every key must be present (even empty arrays).
        foreach (['categories', 'consolidated_requirements', 'conflicts'] as $key) {
            if (!isset($payload[$key]) || !is_array($payload[$key])) {
                throw new RuntimeException('AI response missing or non-array key: ' . $key);
            }
        }

        rfpAiLogAction(
            $conn, $rfpId, null, null,
            'consolidate', 'success',
            json_encode([
                'input_count'        => count($extractedRows),
                'category_count'     => count($payload['categories']),
                'consolidated_count' => count($payload['consolidated_requirements']),
                'conflict_count'     => count($payload['conflicts']),
                'duration_ms'        => $resp['duration_ms'],
                'cache_read'         => $resp['cache_read'],
                'cache_write'        => $resp['cache_write'],
                'model'              => $resp['model'],
            ]),
            $resp['tokens_in'],
            $resp['tokens_out']
        );

        return [
            'payload'     => $payload,
            'tokens_in'   => $resp['tokens_in'],
            'tokens_out'  => $resp['tokens_out'],
            'cache_read'  => $resp['cache_read'],
            'cache_write' => $resp['cache_write'],
            'duration_ms' => $resp['duration_ms'],
        ];
    } catch (Throwable $e) {
        rfpAiLogAction(
            $conn, $rfpId, null, null,
            'consolidate', 'error',
            $e->getMessage(),
            null, null
        );
        throw $e;
    }
}

/**
 * Streaming variant of Pass 2 consolidation. Behaves like
 * rfpAiConsolidate() but forwards token deltas + usage updates to a
 * caller-supplied callback so the browser can render live output.
 *
 * The callback signature is fn(string $eventType, array $data): void
 * forwarded straight from rfpAiCallAnthropicStreaming(). The caller
 * (typically an SSE endpoint) is responsible for relaying these as
 * SSE events to the browser.
 *
 * Returns the same shape as rfpAiConsolidate(): { payload, tokens_in,
 * tokens_out, cache_read, cache_write, duration_ms }.
 *
 * @param int $rfpId  the rfps id, for the log
 * @param array $extractedRows  rfp_extracted_requirements rows: id, requirement_text, requirement_type, source_quote, department_name
 * @param callable $onEvent  fn(string $eventType, array $data) - passed to rfpAiCallAnthropicStreaming()
 */
function rfpAiConsolidateStreaming(PDO $conn, int $rfpId, array $extractedRows, callable $onEvent): array
{
    if (empty($extractedRows)) {
        throw new RuntimeException('No extracted requirements to consolidate');
    }

    $lines = [];
    foreach ($extractedRows as $row) {
        $id    = (int)$row['id'];
        $dept  = $row['department_name'] ?: 'Unassigned';
        $type  = $row['requirement_type'] ?? 'requirement';
        $text  = trim($row['requirement_text'] ?? '');
        $quote = trim($row['source_quote'] ?? '');

        $lines[] = "[ID {$id}] [Department: {$dept}] [Type: {$type}]\n"
                 . "Text: {$text}\n"
                 . ($quote !== '' ? "Source quote: \"{$quote}\"\n" : '');
    }
    $userPrompt = "INPUT ITEMS — " . count($extractedRows) . " total:\n\n" . implode("\n", $lines);

    try {
        $resp = rfpAiCallAnthropicStreaming($conn, [
            'system'      => RFP_AI_CONSOLIDATE_SYSTEM,
            'user'        => $userPrompt,
            'max_tokens'  => 16000,
            'temperature' => 0.0,
        ], $onEvent);

        $content = $resp['content'];
        $content = preg_replace('/^\s*```(?:json)?\s*\r?\n/', '', $content);
        $content = preg_replace('/\r?\n\s*```\s*$/', '', $content);
        $content = trim($content);

        $payload = json_decode($content, true);
        if (!is_array($payload)) {
            throw new RuntimeException('AI returned invalid JSON: ' . substr($content, 0, 200));
        }
        foreach (['categories', 'consolidated_requirements', 'conflicts'] as $key) {
            if (!isset($payload[$key]) || !is_array($payload[$key])) {
                throw new RuntimeException('AI response missing or non-array key: ' . $key);
            }
        }

        rfpAiLogAction(
            $conn, $rfpId, null, null,
            'consolidate', 'success',
            json_encode([
                'input_count'        => count($extractedRows),
                'category_count'     => count($payload['categories']),
                'consolidated_count' => count($payload['consolidated_requirements']),
                'conflict_count'     => count($payload['conflicts']),
                'duration_ms'        => $resp['duration_ms'],
                'cache_read'         => $resp['cache_read'],
                'cache_write'        => $resp['cache_write'],
                'model'              => $resp['model'],
                'streamed'           => true,
            ]),
            $resp['tokens_in'],
            $resp['tokens_out']
        );

        return [
            'payload'     => $payload,
            'tokens_in'   => $resp['tokens_in'],
            'tokens_out'  => $resp['tokens_out'],
            'cache_read'  => $resp['cache_read'],
            'cache_write' => $resp['cache_write'],
            'duration_ms' => $resp['duration_ms'],
        ];
    } catch (Throwable $e) {
        rfpAiLogAction(
            $conn, $rfpId, null, null,
            'consolidate', 'error',
            $e->getMessage(),
            null, null
        );
        throw $e;
    }
}

// ---------------------------------------------------------------
// Pass 3 — Generate Section (per category, streaming)
// ---------------------------------------------------------------

const RFP_AI_GENERATE_SYSTEM = <<<PROMPT
You are an expert business analyst writing a section of a Request for Proposal (RFP) document. The organisation is procuring a new system or service, and your job is to translate raw consolidated requirements into clear, professional prose suitable for a formal procurement document that will be sent to suppliers.

The user message will tell you which section you are writing (its title and description) and provide the consolidated requirements that belong to that section, each tagged with its priority, type, and the contributing departments. Your job is to write the section's body content.

# OUTPUT FORMAT

Return ONLY the HTML for this section's body content. Do not include the section title (the document layer renders that separately). Do not wrap in <html>, <body>, or any page-level scaffolding. Use:

- <h3> for sub-headings within the section
- <h4> sparingly for sub-sub-headings if the structure genuinely needs them
- <p> for narrative paragraphs
- <ul> and <li> for bulleted lists of requirements or pain points
- <ol> and <li> for ordered/numbered lists where order genuinely matters
- <strong> and <em> for emphasis used sparingly
- <table> with <thead> and <tbody> for tabular data only when the content is genuinely tabular (e.g. comparison rows, parameter/value listings)

Do NOT use:
- <h1> or <h2> — reserved for the document and section title levels above this one
- Inline styles (style="..."), CSS classes (class="..."), or data-* attributes
- <div>, <span>, or any non-semantic wrappers
- Markdown of any kind — output must be valid HTML
- Code fences, leading prose, trailing prose — return only the HTML, nothing else

# SECTION STRUCTURE

Each section should typically follow this pattern. Adjust as needed for the content — do not force every sub-heading if there is no material to put under it:

1. **Overview paragraph** — one paragraph at the top (no sub-heading) summarising what this section covers and why it matters to the organisation. Two or three sentences.

2. **Requirements** — under an <h3>Requirements</h3> sub-heading, a <ul> listing the consolidated requirements as professionally re-stated bullet points. Critical and high-priority items first, then medium, then low — but do NOT state priority levels in the output text (the document layer handles priority visually elsewhere). Each list item ends with a parenthetical naming the contributing departments, e.g. "(IT, Finance)".

3. **Current pain points** — under an <h3>Current pain points</h3> sub-heading, a <ul> describing what is broken in the current way of working. Brief — these contextualise the requirements above. Include this sub-heading only if the input has any items typed pain_point.

4. **Challenges and concerns** — under an <h3>Challenges and concerns</h3> sub-heading, a <ul> noting the obstacles, risks, or change-management concerns the organisation has flagged for the migration or future state. Include this sub-heading only if the input has any items typed challenge.

5. **Department-specific considerations** — under an <h3>Department-specific considerations</h3> sub-heading, a short paragraph or list noting any items unique to a single department that are unusual or niche enough to call out separately. Include this only if the section genuinely has such items — otherwise omit.

# RULES

- Every consolidated requirement, pain point, and challenge from the input MUST be addressed somewhere in the output. Do not omit any.
- Do not introduce capability or constraints that the input does not mention. Do not editorialise.
- Do not state priority levels in the output text — departments yes, priorities no.
- Use formal, neutral, professional language suitable for a senior procurement audience. No marketing copy, no sales language, no first-person plurals beyond an occasional "the organisation".
- British English spelling unless the user style guide says otherwise.
- Tables only when the data is genuinely tabular. Most RFP requirements are list-of-bullets, not table rows.
- If the style guide below conflicts with anything above, the style guide wins.
PROMPT;

/**
 * Run Pass 3 (generate one section, streaming) for a single category.
 *
 * Pulls the consolidated requirements for the category, joins out to
 * the department info via the M:N source-link table, builds the user
 * prompt, and streams the AI response. The caller (typically an SSE
 * endpoint) is responsible for relaying the streaming events to the
 * browser via the supplied callback.
 *
 * Returns:
 *   content       string  Full generated HTML
 *   tokens_in     int|null
 *   tokens_out    int|null
 *   cache_read    int|null
 *   cache_write   int|null
 *   duration_ms   int
 *   inputs_hash   string  md5 of the input requirements (used for skip-if-unchanged)
 *
 * Throws if the category has no consolidated requirements assigned.
 *
 * @param int $rfpId  the rfps id
 * @param int $categoryId  the rfp_categories id the section is written for (must belong to the RFP)
 * @param callable $onEvent  fn(string $eventType, array $data) - passed to rfpAiCallAnthropicStreaming()
 */
function rfpAiGenerateSectionStreaming(PDO $conn, int $rfpId, int $categoryId, callable $onEvent): array
{
    $catStmt = $conn->prepare(
        "SELECT id, name, description FROM rfp_categories WHERE id = ? AND rfp_id = ?"
    );
    $catStmt->execute([$categoryId, $rfpId]);
    $category = $catStmt->fetch(PDO::FETCH_ASSOC);
    if (!$category) {
        throw new RuntimeException('Category not found for this RFP');
    }

    $reqStmt = $conn->prepare(
        "SELECT id, requirement_text, requirement_type, priority
           FROM rfp_consolidated_requirements
          WHERE rfp_id = ? AND category_id = ?
       ORDER BY FIELD(priority,'critical','high','medium','low'), id"
    );
    $reqStmt->execute([$rfpId, $categoryId]);
    $requirements = $reqStmt->fetchAll(PDO::FETCH_ASSOC);
    if (empty($requirements)) {
        throw new RuntimeException('No consolidated requirements in this category');
    }

    // Department contributions per consolidated row, traversed via the
    // M:N source link table.
    $reqIds = array_map(fn($r) => (int)$r['id'], $requirements);
    $place  = implode(',', array_fill(0, count($reqIds), '?'));
    $deptStmt = $conn->prepare(
        "SELECT cs.consolidated_id, dept.name AS department_name
           FROM rfp_consolidated_sources cs
      INNER JOIN rfp_extracted_requirements er ON cs.extracted_id = er.id
       LEFT JOIN rfp_documents   d    ON er.document_id = d.id
       LEFT JOIN rfp_departments dept ON d.department_id = dept.id
          WHERE cs.consolidated_id IN ($place)
       GROUP BY cs.consolidated_id, dept.name
       ORDER BY dept.name"
    );
    $deptStmt->execute($reqIds);
    $deptsByReq = [];
    foreach ($deptStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rid = (int)$row['consolidated_id'];
        $deptsByReq[$rid][] = $row['department_name'] ?: 'Unassigned';
    }

    // Style guide — per-RFP override, then system default, then hardcoded fallback.
    $styleGuide = rfpAiResolveStyleGuide($conn, $rfpId);

    // System prompt = static instructions + the style guide. Both get
    // cached together so re-running on more categories within the same
    // RFP reuses the cached prefix at ~10% of input-token cost.
    $systemPrompt = RFP_AI_GENERATE_SYSTEM . "\n\n# STYLE GUIDE FOR THIS RFP\n\n" . $styleGuide;

    $lines = [];
    foreach ($requirements as $req) {
        $rid     = (int)$req['id'];
        $depts   = $deptsByReq[$rid] ?? [];
        $deptStr = !empty($depts) ? '[Departments: ' . implode(', ', $depts) . ']' : '[Departments: none linked]';
        $lines[] = "[Priority: {$req['priority']}] [Type: {$req['requirement_type']}] {$deptStr}\n"
                 . trim($req['requirement_text'] ?? '');
    }

    $catName = trim($category['name']);
    $catDesc = trim($category['description'] ?? '');

    $userPrompt = "Section title: {$catName}\n";
    if ($catDesc !== '') {
        $userPrompt .= "Category description: {$catDesc}\n";
    }
    $userPrompt .= "\nWrite the body of the \"{$catName}\" section using these consolidated requirements:\n\n"
                . implode("\n\n", $lines);

    // md5 of the input requirements + style guide. Used by the caller
    // to skip regeneration if nothing has changed since last run.
    $inputsHash = md5(serialize([
        'cat'         => $catName,
        'desc'        => $catDesc,
        'requirements' => array_map(fn($r) => [
            'id'       => (int)$r['id'],
            'text'     => trim($r['requirement_text']),
            'type'     => $r['requirement_type'],
            'priority' => $r['priority'],
            'depts'    => $deptsByReq[(int)$r['id']] ?? [],
        ], $requirements),
        'style' => $styleGuide,
    ]));

    try {
        $resp = rfpAiCallAnthropicStreaming($conn, [
            'system'      => $systemPrompt,
            'user'        => $userPrompt,
            'max_tokens'  => 8000,
            'temperature' => 0.2,
        ], $onEvent);

        $content = $resp['content'];
        $content = preg_replace('/^\s*```(?:html)?\s*\r?\n/', '', $content);
        $content = preg_replace('/\r?\n\s*```\s*$/', '', $content);
        $content = trim($content);

        rfpAiLogAction(
            $conn, $rfpId, null, null,
            'generate_section', 'success',
            json_encode([
                'category_id'   => $categoryId,
                'category_name' => $catName,
                'req_count'     => count($requirements),
                'duration_ms'   => $resp['duration_ms'],
                'cache_read'    => $resp['cache_read'],
                'cache_write'   => $resp['cache_write'],
                'model'         => $resp['model'],
                'inputs_hash'   => $inputsHash,
            ]),
            $resp['tokens_in'],
            $resp['tokens_out']
        );

        return [
            'content'     => $content,
            'tokens_in'   => $resp['tokens_in'],
            'tokens_out'  => $resp['tokens_out'],
            'cache_read'  => $resp['cache_read'],
            'cache_write' => $resp['cache_write'],
            'duration_ms' => $resp['duration_ms'],
            'inputs_hash' => $inputsHash,
        ];
    } catch (Throwable $e) {
        rfpAiLogAction(
            $conn, $rfpId, null, null,
            'generate_section', 'error',
            $e->getMessage(),
            null, null
        );
        throw $e;
    }
}

// ---------------------------------------------------------------
// Pass 5 — Generate document framing (introduction / scope /
// response_instructions). Single shared system prompt covers all
// three keys; the user message specifies which to write so prompt
// caching reuses the meaty instructions across all three calls.
// ---------------------------------------------------------------

const RFP_AI_FRAMING_SYSTEM = <<<PROMPT
You are an expert business analyst writing the framing sections of a Request for Proposal (RFP) document — the introduction, scope statement, and response instructions that surround the body of detailed requirements. The organisation is procuring a new system or service.

The user message will tell you EXACTLY one section to write — INTRODUCTION, SCOPE, or RESPONSE_INSTRUCTIONS — along with context about the RFP (its name, the categories of requirements it covers, an optional short context note from the analyst, and a count of total consolidated requirements). Write only the section requested.

# OUTPUT FORMAT

Return ONLY the HTML for the requested section's body content. Do not include the section title (the document layer renders that separately). Do not wrap in <html>, <body>, or any page-level scaffolding. Use:

- <h3> for sub-headings within the section
- <p> for narrative paragraphs
- <ul> and <li> for bulleted lists where appropriate
- <ol> and <li> for ordered/numbered lists where order matters
- <strong> and <em> for emphasis used sparingly

Do NOT use:
- <h1> or <h2> — reserved for the document and section title levels above this one
- Inline styles, classes, or data-* attributes
- <div>, <span>, or any non-semantic wrappers
- Markdown of any kind — output must be valid HTML
- Code fences, leading prose, trailing prose — return only the HTML, nothing else

# WHAT EACH SECTION SHOULD CONTAIN

## INTRODUCTION

Two or three paragraphs (no sub-headings). Should cover, in flowing professional prose:

1. What the organisation is procuring (a system, service, or capability — be specific where the inputs allow). The RFP name itself usually hints at this.
2. The business context: why now, what's driving the procurement (cite the analyst's context note if provided, otherwise infer from the requirement categories).
3. A high-level overview of the areas the requirements cover — naming three to six of the most prominent categories so the supplier knows what to expect in the body of the document. Do NOT list every category exhaustively.
4. A brief mention of the scale (total number of consolidated requirements, number of contributing departments) where it adds credibility.

The introduction should set the right tone: confident, clear, formal, but not bureaucratic. Suppliers reading this should understand the organisation's situation and feel the document is well-prepared.

## SCOPE

One or two paragraphs followed optionally by an <h3>In scope</h3> bullet list and an <h3>Out of scope</h3> bullet list, only if the inputs make those distinctions clear.

If the analyst's context note doesn't clarify scope boundaries explicitly, write a careful single paragraph stating the scope at the level of "the procurement covers [the systems / capabilities implied by the requirements]" without manufacturing artificial in/out distinctions. Do NOT invent scope boundaries the inputs do not support.

## RESPONSE_INSTRUCTIONS

Three or four short sub-sections under <h3> headings. Use this structure:

- <h3>Submission</h3> — paragraph stating that suppliers should respond against every requirement in the body of the document, indicating compliance level and providing supporting detail. Mention that requirement IDs (or section/category names) should be referenced clearly. Indicate the format expected (typically a written response document plus any optional supporting materials).
- <h3>Evaluation</h3> — paragraph stating that responses will be evaluated against the priority levels assigned to each requirement (critical, high, medium, low), with multiple stakeholders scoring independently and an aggregate average determining final placement. Mention that demos may be requested for shortlisted suppliers.
- <h3>Timeline</h3> — paragraph using PLACEHOLDERS for dates the analyst will fill in later: write \"[response deadline]\", \"[shortlist date]\", \"[demo dates]\", \"[decision date]\" verbatim. The analyst will swap these for real dates before issuing the RFP.
- <h3>Contact</h3> — short paragraph using \"[procurement contact name and email]\" placeholder for the analyst to fill in.

This section is the most boilerplate-heavy. Lean on the standard structure above; do not invent novel evaluation criteria or unusual submission formats.

# RULES

- Do NOT introduce specific functional capabilities or requirements — those live in the body of the document. Framing sections describe the document and the procurement, not the requirements themselves.
- Do not editorialise about supplier expectations.
- Use formal, neutral, professional language. No marketing copy.
- British English spelling unless the user style guide says otherwise.
- If the style guide below conflicts with anything above, the style guide wins.
PROMPT;

const RFP_AI_FRAMING_KEYS = [
    'introduction'          => 'Introduction',
    'scope'                 => 'Scope',
    'response_instructions' => 'Response instructions',
];

/**
 * Streaming generator for one framing section.
 *
 * Uses the shared RFP_AI_FRAMING_SYSTEM so all three calls (intro,
 * scope, response_instructions) within an RFP hit the same cached
 * prefix — the system prompt + style guide is identical, only the
 * user message differs by section_key.
 *
 * Inputs come from rfp metadata + category list. We do NOT send the
 * raw consolidated requirements — too many tokens, and framing
 * sections shouldn't get into specifics anyway. Categories are
 * enough.
 *
 * Returns the same shape as rfpAiGenerateSectionStreaming():
 *   content, tokens_in, tokens_out, cache_read, cache_write,
 *   duration_ms, inputs_hash
 *
 * @param int $rfpId  the rfps id
 * @param string $sectionKey  which framing section: a key of RFP_AI_FRAMING_KEYS (introduction, scope, response_instructions)
 * @param callable $onEvent  fn(string $eventType, array $data) - passed to rfpAiCallAnthropicStreaming()
 */
function rfpAiGenerateFramingStreaming(PDO $conn, int $rfpId, string $sectionKey, callable $onEvent): array
{
    if (!array_key_exists($sectionKey, RFP_AI_FRAMING_KEYS)) {
        throw new RuntimeException('Unknown framing section key: ' . $sectionKey);
    }

    $rfpStmt = $conn->prepare(
        "SELECT name, style_guide, framing_context_text FROM rfps WHERE id = ?"
    );
    $rfpStmt->execute([$rfpId]);
    $rfp = $rfpStmt->fetch(PDO::FETCH_ASSOC);
    if (!$rfp) {
        throw new RuntimeException('RFP not found');
    }

    $catStmt = $conn->prepare(
        "SELECT c.id, c.name, c.description,
                (SELECT COUNT(*) FROM rfp_consolidated_requirements cr WHERE cr.category_id = c.id) AS req_count
           FROM rfp_categories c
          WHERE c.rfp_id = ?
       ORDER BY c.sort_order, c.id"
    );
    $catStmt->execute([$rfpId]);
    $categories = $catStmt->fetchAll(PDO::FETCH_ASSOC);
    if (empty($categories)) {
        throw new RuntimeException('No categories yet — run consolidation first');
    }

    $totalReqs = 0;
    foreach ($categories as $c) $totalReqs += (int)$c['req_count'];

    $deptStmt = $conn->prepare(
        "SELECT DISTINCT dept.name
           FROM rfp_extracted_requirements er
      INNER JOIN rfp_documents   d    ON er.document_id = d.id
      INNER JOIN rfp_departments dept ON d.department_id = dept.id
          WHERE er.rfp_id = ?
       ORDER BY dept.name"
    );
    $deptStmt->execute([$rfpId]);
    $departments = $deptStmt->fetchAll(PDO::FETCH_COLUMN);

    // Style guide — per-RFP override, then system default, then hardcoded fallback.
    $styleGuide = rfpAiResolveStyleGuide($conn, $rfpId);

    $systemPrompt = RFP_AI_FRAMING_SYSTEM . "\n\n# STYLE GUIDE FOR THIS RFP\n\n" . $styleGuide;

    $context = trim($rfp['framing_context_text'] ?? '');

    $catLines = array_map(fn($c) =>
        "- {$c['name']}" . (((int)$c['req_count']) > 0 ? " ({$c['req_count']} req" . ((int)$c['req_count'] === 1 ? '' : 's') . ")" : '')
            . ($c['description'] ? "\n  " . trim($c['description']) : ''),
        $categories
    );

    $userPrompt = "SECTION TO WRITE: " . strtoupper($sectionKey) . "\n\n";
    $userPrompt .= "RFP NAME: " . trim($rfp['name']) . "\n";
    $userPrompt .= "TOTAL CONSOLIDATED REQUIREMENTS: {$totalReqs}\n";
    $userPrompt .= "CONTRIBUTING DEPARTMENTS: " . (empty($departments) ? '(none recorded)' : implode(', ', $departments)) . "\n";
    if ($context !== '') {
        $userPrompt .= "\nANALYST CONTEXT NOTE:\n" . $context . "\n";
    }
    $userPrompt .= "\nCATEGORIES OF REQUIREMENTS:\n" . implode("\n", $catLines) . "\n\n";
    $userPrompt .= "Write the " . strtoupper($sectionKey) . " section now. Return only the HTML body of that section.";

    $inputsHash = md5(serialize([
        'key'    => $sectionKey,
        'rfp'    => trim($rfp['name']),
        'ctx'    => $context,
        'cats'   => array_map(fn($c) => [
            'name'  => trim($c['name']),
            'desc'  => trim($c['description'] ?? ''),
            'count' => (int)$c['req_count'],
        ], $categories),
        'depts'  => $departments,
        'style'  => $styleGuide,
        'total'  => $totalReqs,
    ]));

    try {
        $resp = rfpAiCallAnthropicStreaming($conn, [
            'system'      => $systemPrompt,
            'user'        => $userPrompt,
            'max_tokens'  => 4000,
            'temperature' => 0.3,
        ], $onEvent);

        $content = $resp['content'];
        $content = preg_replace('/^\s*```(?:html)?\s*\r?\n/', '', $content);
        $content = preg_replace('/\r?\n\s*```\s*$/', '', $content);
        $content = trim($content);

        rfpAiLogAction(
            $conn, $rfpId, null, null,
            'generate_framing', 'success',
            json_encode([
                'section_key'   => $sectionKey,
                'duration_ms'   => $resp['duration_ms'],
                'cache_read'    => $resp['cache_read'],
                'cache_write'   => $resp['cache_write'],
                'model'         => $resp['model'],
                'inputs_hash'   => $inputsHash,
            ]),
            $resp['tokens_in'],
            $resp['tokens_out']
        );

        return [
            'content'     => $content,
            'tokens_in'   => $resp['tokens_in'],
            'tokens_out'  => $resp['tokens_out'],
            'cache_read'  => $resp['cache_read'],
            'cache_write' => $resp['cache_write'],
            'duration_ms' => $resp['duration_ms'],
            'inputs_hash' => $inputsHash,
        ];
    } catch (Throwable $e) {
        rfpAiLogAction(
            $conn, $rfpId, null, null,
            'generate_framing', 'error',
            $e->getMessage(),
            null, null
        );
        throw $e;
    }
}

// ---------------------------------------------------------------
// Pass 4 — Restyle (per section, streaming)
//
// Re-runs the AI over an existing section's HTML to apply the
// style guide without changing the substance. Lifted from the
// prototype's restyle prompt — small, deliberately constrained:
// "fix style, do not change meaning, do not change structure".
// ---------------------------------------------------------------

const RFP_AI_RESTYLE_SYSTEM = <<<PROMPT
You are a professional copy editor. Your job is to apply the style guide below to an HTML document section without changing the substance of what it says.

CRITICAL RULES:
- ONLY fix style issues covered by the style guide.
- Do NOT change the meaning or substance of any content. Every fact, requirement, and intent must come through unchanged.
- Do NOT add new content. Do NOT remove content. Do NOT reorganise content.
- Do NOT change the HTML structure or tag types. If the input has an <h3> followed by a <ul>, your output must have an <h3> followed by a <ul>.
- Departments listed in parentheticals stay as parentheticals; bullet points stay as bullet points.
- Return ONLY the restyled HTML. No explanation. No commentary. No markdown. No code fences. No leading or trailing prose.
PROMPT;

/**
 * Streaming restyle pass over an existing piece of section HTML.
 *
 * Caller supplies the rfp_id (so we can pull the right style guide),
 * the existing HTML, and a context label used for log readability
 * (e.g. "section #42" or "framing introduction"). Returns the
 * restyled HTML plus the usual usage stats.
 *
 * Caller is responsible for the DB write — this function only does
 * the AI call and the audit log.
 *
 * @param int $rfpId  the rfps id - picks the style guide
 * @param string $existingHtml  the section's current HTML; empty throws
 * @param string $logContext  a label for the log, e.g. "section #42" or "framing introduction"
 * @param callable $onEvent  fn(string $eventType, array $data) - passed to rfpAiCallAnthropicStreaming()
 */
function rfpAiRestyleStreaming(PDO $conn, int $rfpId, string $existingHtml, string $logContext, callable $onEvent): array
{
    $existingHtml = trim($existingHtml);
    if ($existingHtml === '') {
        throw new RuntimeException('Cannot restyle empty content');
    }

    // Style guide — per-RFP override, then system default, then hardcoded fallback.
    $styleGuide = rfpAiResolveStyleGuide($conn, $rfpId);

    $systemPrompt = RFP_AI_RESTYLE_SYSTEM . "\n\n# STYLE GUIDE FOR THIS RFP\n\n" . $styleGuide;
    $userPrompt   = "Apply the style guide to this HTML. Return only the restyled HTML.\n\n" . $existingHtml;

    try {
        $resp = rfpAiCallAnthropicStreaming($conn, [
            'system'      => $systemPrompt,
            'user'        => $userPrompt,
            'max_tokens'  => 8000,
            'temperature' => 0.1, // very low — restyle is deterministic-leaning
        ], $onEvent);

        $content = $resp['content'];
        $content = preg_replace('/^\s*```(?:html)?\s*\r?\n/', '', $content);
        $content = preg_replace('/\r?\n\s*```\s*$/', '', $content);
        $content = trim($content);

        rfpAiLogAction(
            $conn, $rfpId, null, null,
            'restyle_section', 'success',
            json_encode([
                'context'     => $logContext,
                'duration_ms' => $resp['duration_ms'],
                'cache_read'  => $resp['cache_read'],
                'cache_write' => $resp['cache_write'],
                'model'       => $resp['model'],
                'input_chars' => strlen($existingHtml),
                'output_chars'=> strlen($content),
            ]),
            $resp['tokens_in'],
            $resp['tokens_out']
        );

        return [
            'content'     => $content,
            'tokens_in'   => $resp['tokens_in'],
            'tokens_out'  => $resp['tokens_out'],
            'cache_read'  => $resp['cache_read'],
            'cache_write' => $resp['cache_write'],
            'duration_ms' => $resp['duration_ms'],
        ];
    } catch (Throwable $e) {
        rfpAiLogAction(
            $conn, $rfpId, null, null,
            'restyle_section', 'error',
            $e->getMessage() . ' [' . $logContext . ']',
            null, null
        );
        throw $e;
    }
}
