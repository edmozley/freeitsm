<?php
/**
 * A model that thinks before answering does not come back empty (GH #444).
 *
 *   php tests/ai-thinking-budget.php
 *
 * A "thinking" model (qwen3, deepseek-r1, gpt-oss on Ollama) spends its tokens on
 * reasoning first. With a feature's fixed cap - 400 for a Teams summary - it answered
 * HTTP 200, finish_reason "length", content "", and the feature said "the AI returned
 * an empty summary". aiProviderChat() now asks once more with room to think, and if
 * that is empty too, throws saying what happened.
 *
 * A stand-in OpenAI-compatible server (PHP's built-in server) plays the model: it
 * "thinks" for 1500 tokens, so any max_tokens below that gets nothing.
 *
 * The controls: a budget big enough the first time is not retried; a model that is
 * never able to answer gives the explanation, not an empty string. Needs no database.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__) . '/includes/ssl.php';
require_once dirname(__DIR__) . '/includes/ai_provider.php';

$pass = 0; $fail = 0;
function ok(bool $c, string $what, string $detail = '') { global $pass, $fail; if ($c) { $pass++; echo "  ok   $what\n"; } else { $fail++; echo "  FAIL $what" . ($detail !== '' ? "  <- $detail" : '') . "\n"; } }

$dir = sys_get_temp_dir() . '/zz_aithink_' . bin2hex(random_bytes(4));
mkdir($dir);
file_put_contents($dir . '/router.php', <<<'PHP'
<?php
$in = json_decode((string)file_get_contents('php://input'), true) ?: [];
$max = (int)($in['max_tokens'] ?? $in['max_completion_tokens'] ?? 0);
$model = (string)($in['model'] ?? '');
$log = __DIR__ . '/calls.log';
file_put_contents($log, $max . "\n", FILE_APPEND);
$think = $model === 'zz-never-answers' ? 100000 : 1500;
header('Content-Type: application/json');
if ($max <= $think) {
    echo json_encode(['choices' => [['message' => ['role' => 'assistant', 'content' => ''], 'finish_reason' => 'length']],
        'usage' => ['prompt_tokens' => 40, 'completion_tokens' => $max, 'completion_tokens_details' => ['reasoning_tokens' => $max]]]);
} else {
    echo json_encode(['choices' => [['message' => ['role' => 'assistant', 'content' => 'ZZ summary: printer on floor 2 is out of toner.'], 'finish_reason' => 'stop']],
        'usage' => ['prompt_tokens' => 40, 'completion_tokens' => $think + 12]]);
}
PHP);
$port = 28471;
$proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", $dir . '/router.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port, $e, $es, 0.1); $i++) usleep(100000);
$calls = function () use ($dir) { $c = @file($dir . '/calls.log', FILE_IGNORE_NEW_LINES) ?: []; @unlink($dir . '/calls.log'); return array_map('intval', $c); };
$cfg = fn(string $model) => ['provider' => 'openai_compatible', 'compatible_base_url' => "http://127.0.0.1:$port/v1", 'model' => $model, 'api_key' => '', 'verify_ssl' => false];

try {
    echo "\nA thinking model with a small cap (the Teams summary's 400)\n";
    $r = aiProviderChat($cfg('zz-thinks'), ['system' => 'Summarise.', 'user' => 'ZZ ticket', 'max_tokens' => 400]);
    $c = $calls();
    ok($r['content'] !== '', 'an answer comes back, not an empty string', json_encode($r));
    ok(!empty($r['retried_for_thinking']), '...after one retry, which the caller is told about');
    ok($c === [400, 4096], 'asked with 400, then once more with 4096', json_encode($c));

    echo "\nThe controls\n";
    $r = aiProviderChat($cfg('zz-thinks'), ['system' => 'Summarise.', 'user' => 'ZZ ticket', 'max_tokens' => 2000]);
    $c = $calls();
    ok($r['content'] !== '' && empty($r['retried_for_thinking']) && $c === [2000], 'a budget big enough the first time is one request, no retry', json_encode($c));
    try {
        aiProviderChat($cfg('zz-never-answers'), ['system' => 'Summarise.', 'user' => 'ZZ ticket', 'max_tokens' => 400]);
        ok(false, 'a model that never gets to its answer throws');
    } catch (RuntimeException $e) {
        ok(str_contains($e->getMessage(), 'thinking and wrote no answer'), 'a model that never gets to its answer says so: "' . mb_substr($e->getMessage(), 0, 70) . '..."');
        ok($calls() === [400, 4096], '...after the one retry, not more');
    }
    $r = aiProviderChat($cfg('zz-thinks'), ['system' => 'Summarise.', 'user' => 'ZZ', 'max_tokens' => 16, 'no_thinking_retry' => true]);
    ok($r['content'] === '' && $calls() === [16], 'no_thinking_retry turns the retry off for a caller that wants the raw answer');
} catch (Throwable $e) {
    ok(false, 'no exception', $e->getMessage());
} finally {
    proc_terminate($proc); proc_close($proc);
    array_map('unlink', glob($dir . '/*')); @rmdir($dir);
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
