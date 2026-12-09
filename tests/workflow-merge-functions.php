<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Discussion #305: text functions after a merge code - {{path | first | lower}}.
 *
 * Every function in WorkflowEngine::MERGE_FUNCTIONS, chaining, arguments (numbers, double
 * and single quotes), accents and other scripts (mb_*), an unknown function leaving the text
 * alone, a code with no | exactly as before, and the starter-form username from the
 * discussion - through a real action (log_message) so the renderer every action uses is the
 * one tested. runActionList() writes a run-history row per case; they are deleted at the end.
 *
 *   FREEITSM_TEST_DATABASE=<test db> php tests/workflow-merge-functions.php
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/service_context.php';
require_once __DIR__ . '/../workflow/includes/engine.php';

$pass = 0; $fail = 0;
/** Records and prints one PASS or FAIL line. */
function ok(string $what, bool $cond, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; }
    else       { $fail++; echo "  FAIL  {$what}" . ($detail !== '' ? '  <- ' . json_encode($detail, JSON_UNESCAPED_UNICODE) : '') . "\n"; }
}
echo "Workflow: text functions in merge codes (discussion #305)\n";
$conn = connectToDatabase();
if (!$expected = getenv('FREEITSM_TEST_DATABASE')) { echo "Set FREEITSM_TEST_DATABASE.\n"; exit(1); }
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) { echo "Wrong database.\n"; exit(1); }

$payload = ['submission' => ['fields' => ['First name' => '  José ', 'Last name' => 'van der Berg', 'Empty' => '']],
            'ticket' => ['subject' => 'printer on floor 2', 'number' => 'TKT-001234']];
/** What one template renders to, through a real log_message action. */
$render = function (string $tmpl) use ($payload): string {
    $r = WorkflowEngine::runActionList('ZZ305', 'zz.test', [['type' => 'log_message', 'args' => ['message' => $tmpl]]], $payload);
    foreach ($r['steps'] ?? [] as $s) if (isset($s['result']['message'])) return $s['result']['message'];
    return json_encode($r);
};

$cases = [
    ['no | - exactly as before',              '{{ticket.subject}}',                                        'printer on floor 2'],
    ['upper',                                  '{{ticket.subject | upper}}',                                'PRINTER ON FLOOR 2'],
    ['lower, with accents',                    '[{{submission.fields.First name | lower}}]',                '[  josé ]'],
    ['title',                                  '{{ticket.subject | title}}',                                'Printer On Floor 2'],
    ['trim',                                   '[{{submission.fields.First name | trim}}]',                 '[José]'],
    ['first - the first letter, after trimming', '{{submission.fields.First name | first}}',              'J'],
    ['left(3)',                                '{{ticket.subject | left(3)}}',                              'pri'],
    ['right(4)',                               '{{ticket.number | right(4)}}',                              '1234'],
    ['first_word',                             '{{submission.fields.Last name | first_word}}',              'van'],
    ['last_word',                              '{{submission.fields.Last name | last_word}}',               'Berg'],
    ['nospace',                                '{{submission.fields.Last name | nospace}}',                 'vanderBerg'],
    ['replace with double quotes',             '{{ticket.subject | replace(" ", ".")}}',                    'printer.on.floor.2'],
    ["replace with single quotes",             "{{ticket.subject | replace('floor', 'level')}}",           'printer on level 2'],
    ['default on an empty value',              '{{submission.fields.Empty | default("not given")}}',        'not given'],
    ['default leaves a value alone',           '{{ticket.subject | default("x")}}',                          'printer on floor 2'],
    ['default on a code that does not exist',  '{{ticket.nothing | default("none")}}',                       'none'],
    ['an unknown function leaves the text',    '{{ticket.subject | shout}}',                                'printer on floor 2'],
    ['the username from the discussion',       '{{submission.fields.First name | first | lower}}{{submission.fields.Last name | lower | nospace}}', 'jvanderberg'],
    ['text around codes is kept',              'Ticket {{ticket.number | right(4)}} - {{ticket.subject | upper}}!', 'Ticket 1234 - PRINTER ON FLOOR 2!'],
];
foreach ($cases as [$what, $tmpl, $want]) {
    $got = $render($tmpl);
    ok($what, $got === $want, ['got' => $got, 'want' => $want]);
}
ok('every function is described for the help', count(WorkflowEngine::MERGE_FUNCTIONS) === 12);
$conn->exec("DELETE FROM workflow_executions WHERE workflow_name = 'ZZ305' AND trigger_event = 'zz.test'");

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
