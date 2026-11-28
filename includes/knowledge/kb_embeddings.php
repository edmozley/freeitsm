<?php
/**
 * Knowledge article embeddings - which provider and model make them, which vectors
 * are current, and storing them (GH #449, @Dr4inder).
 *
 * Article embeddings are what Ask AI, the web chat's answers and the gap analysis
 * FIND articles with: the question becomes a vector, and the articles whose vectors
 * point the same way are handed to the chat model. They were hard-wired to OpenAI
 * text-embedding-3-small with the Embeddings tab's own key, whatever the AI tab said
 * - so an install that keeps AI on its own servers sent every article to OpenAI.
 *
 * Now any provider that can embed (OpenAI, Azure OpenAI, an OpenAI-compatible server
 * such as Ollama), set on Knowledge -> Settings -> Embeddings. It is its own setting,
 * not the AI tab's: a local chat model and a local embedding model are different
 * models, and OpenRouter (a chat choice) cannot embed at all.
 *
 * 🔴 VECTORS FROM DIFFERENT MODELS CANNOT BE COMPARED. Every stored article vector
 * carries the identity of the model that made it (knowledge_articles.embedding_model,
 * aiEmbeddingModelId()), and only vectors of the model configured NOW count
 * (kbEmbedCurrentSql()). Change the model and every article reads as "not yet
 * embedded" until Generate re-embeds it; the question is always embedded with the
 * configured model, so it only ever meets vectors of its own kind.
 *
 * Upgrades are invisible: the settings namespace reads the key row every install
 * already has (see the TRAP on 'knowledge_openai' in includes/ai_settings.php), and
 * Database Verification stamps the existing vectors as KB_EMBED_LEGACY_ID - the only
 * model that ever made them.
 *
 * @wiki Knowledge-Embeddings-Developer-Guide
 */

require_once __DIR__ . '/../ai_settings.php';
require_once __DIR__ . '/../ai_embeddings.php';

/** The AI settings namespace (keys knowledge_openai_provider, _model, _api_key ...). */
const KB_EMBED_NS = 'knowledge_openai';

/** What every vector stored before GH #449 was made with. */
const KB_EMBED_LEGACY_ID = 'openai:text-embedding-3-small';

/**
 * The embedding configuration, key decrypted. Full-length vectors (no `dimensions`),
 * so the vectors already stored keep matching.
 */
function kbEmbedConfig(PDO $conn): array
{
    try {
        $cfg = aiSettingsLoad($conn, KB_EMBED_NS);
    } catch (Throwable $e) {
        return ['provider' => 'openai', 'model' => AI_EMBEDDING_MODEL, 'api_key' => ''];
    }
    unset($cfg['dimensions']);
    return $cfg;
}

/** The identity of the vectors the configuration makes, e.g. "compatible:nomic-embed-text". */
function kbEmbedModelId(array $cfg): string
{
    return aiEmbeddingModelId($cfg);
}

/**
 * Has Database Verification added knowledge_articles.embedding_model? Until it has,
 * only the legacy model's vectors can be told apart (they are the only ones there).
 */
function kbEmbedModelColumn(PDO $conn): bool
{
    static $has = [];
    $k = spl_object_id($conn);
    if (!isset($has[$k])) {
        try { $has[$k] = (bool)$conn->query("SHOW COLUMNS FROM knowledge_articles LIKE 'embedding_model'")->fetch(); }
        catch (Throwable $e) { $has[$k] = false; }
    }
    return $has[$k];
}

/**
 * The SQL that keeps only articles with a CURRENT vector - one made by the model
 * configured now. Append it to a WHERE.
 *
 * TRAP: before Database Verification has added embedding_model, the only vectors
 * there are the legacy model's - so they count when that is still the model, and
 * nothing counts when it is not (comparing them with another model's question would
 * give confident nonsense, not an error).
 *
 * @param string $alias  the table alias with its dot ('a.'), or '' for none
 * @return array{0: string, 1: list<string>}  [" AND ...", params]
 */
function kbEmbedCurrentSql(PDO $conn, array $cfg, string $alias = ''): array
{
    $has = " AND {$alias}embedding IS NOT NULL AND LENGTH({$alias}embedding) > 0";
    if (kbEmbedModelColumn($conn)) return [$has . " AND {$alias}embedding_model = ?", [kbEmbedModelId($cfg)]];
    return kbEmbedModelId($cfg) === KB_EMBED_LEGACY_ID ? [$has, []] : [' AND 1 = 0', []];
}

/**
 * Embed one text with the configured model.
 *
 * @return array{vector: ?array, error: ?string, fatal: bool, model: string}  fatal = the setup's fault, stop a run
 */
function kbEmbedText(array $cfg, string $text): array
{
    $model = kbEmbedModelId($cfg);
    if (($missing = aiEmbeddingMissing($cfg)) !== null) {
        return ['vector' => null, 'error' => kbEmbedMissingMessage($missing), 'fatal' => true, 'model' => $model];
    }
    $r = aiEmbedBatch($cfg, [$text]);
    return ['vector' => $r['vectors'][0] ?? null, 'error' => $r['error'], 'fatal' => aiEmbeddingFatal($r), 'model' => $model];
}

/** What to tell an administrator when the configuration cannot embed. */
function kbEmbedMissingMessage(string $missing): string
{
    switch ($missing) {
        case 'provider': return 'Choose an embedding provider on Knowledge -> Settings -> Embeddings (OpenAI, Azure OpenAI or your own server).';
        case 'model':    return 'Choose an embedding model on Knowledge -> Settings -> Embeddings.';
        case 'address':  return 'Enter your server\'s address on Knowledge -> Settings -> Embeddings.';
        case 'endpoint': return 'Enter the Azure endpoint on Knowledge -> Settings -> Embeddings.';
        default:         return 'Add an API key for embeddings on Knowledge -> Settings -> Embeddings.';
    }
}

/**
 * Store an article's vector with the identity of the model that made it. Skipped,
 * not stored without one, before Database Verification has added the column - unless
 * it is the legacy model, which is what an unlabelled vector means.
 *
 * @return bool  stored
 */
function kbEmbedStore(PDO $conn, int $articleId, array $vector, string $modelId): bool
{
    if (kbEmbedModelColumn($conn)) {
        $conn->prepare("UPDATE knowledge_articles SET embedding = ?, embedding_model = ?, embedding_updated = UTC_TIMESTAMP() WHERE id = ?")
             ->execute([json_encode($vector), $modelId, $articleId]);
        return true;
    }
    if ($modelId !== KB_EMBED_LEGACY_ID) return false;
    $conn->prepare("UPDATE knowledge_articles SET embedding = ?, embedding_updated = UTC_TIMESTAMP() WHERE id = ?")
         ->execute([json_encode($vector), $articleId]);
    return true;
}

/**
 * Embed an article's title and text and store it.
 *
 * @return array{ok: bool, error: ?string, fatal: bool, dimensions: int}
 */
function kbEmbedArticle(PDO $conn, array $cfg, int $articleId, string $title, string $bodyHtml): array
{
    $r = kbEmbedText($cfg, aiEmbeddingText($title, $bodyHtml));
    if ($r['vector'] === null) return ['ok' => false, 'error' => $r['error'] ?? 'No embedding was returned', 'fatal' => $r['fatal'], 'dimensions' => 0];
    if (!kbEmbedStore($conn, $articleId, $r['vector'], $r['model'])) {
        return ['ok' => false, 'error' => 'Run System -> Database Verification first: it adds the column that records which model made each vector.', 'fatal' => true, 'dimensions' => 0];
    }
    return ['ok' => true, 'error' => null, 'fatal' => false, 'dimensions' => count($r['vector'])];
}

/**
 * The model changed: what other caches hold vectors of the old one? The gap
 * analysis keeps one per closed ticket (knowledge_gap_tickets, a cache by design),
 * compared with article vectors - so it is emptied and rebuilt on its next run,
 * never compared across models.
 */
function kbEmbedModelChanged(PDO $conn): void
{
    try { $conn->exec("UPDATE knowledge_gap_tickets SET embedding = NULL, embedded_datetime = NULL"); }
    catch (Throwable $e) { error_log('kb embeddings: could not empty the gap ticket cache: ' . $e->getMessage()); }
}
