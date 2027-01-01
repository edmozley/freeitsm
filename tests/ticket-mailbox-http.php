<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * GH #677 through the real mailbox-list and reply endpoints.
 *
 *   FREEITSM_TEST_SYSTEM=1 \
 *   FREEITSM_TEST_DATABASE=<throwaway db> \
 *   FREEITSM_TEST_URL=http://127.0.0.1:<port> \
 *   FREEITSM_SESS_DIR=<shared session dir> \
 *   php tests/ticket-mailbox-http.php
 *
 * The test-system guard holds every recipient (no allow list or redirect), so
 * no provider is contacted. The endpoint still records the outbound email,
 * which is what these checks inspect. Fixtures are removed in finally.
 */

$root = dirname(__DIR__);
chdir($root);
require_once 'config.php';
require_once 'includes/functions.php';
require_once 'includes/tenancy.php';
require_once 'includes/test_system.php';

$expected = getenv('FREEITSM_TEST_DATABASE');
$base = rtrim((string)getenv('FREEITSM_TEST_URL'), '/');
$sessDir = rtrim((string)getenv('FREEITSM_SESS_DIR'), '/');
$host = parse_url($base, PHP_URL_HOST);
if (!$expected || !$base || !$sessDir || !is_dir($sessDir) || !in_array($host, ['127.0.0.1', 'localhost'], true)) {
    echo "Set FREEITSM_TEST_DATABASE, a loopback FREEITSM_TEST_URL, and FREEITSM_SESS_DIR.\n";
    exit(1);
}
if (!testSystemOn()) {
    echo "Refusing to run without FREEITSM_TEST_SYSTEM=1; no email may leave this test.\n";
    exit(1);
}
$conn = connectToDatabase();
if ($conn->query('SELECT DATABASE()')->fetchColumn() !== $expected) {
    echo "Refusing to run outside the throwaway database.\n";
    exit(1);
}

$pass = 0; $fail = 0;
function check677Http(string $label, bool $condition, string $detail = ''): void {
    global $pass, $fail;
    if ($condition) { $pass++; echo "  PASS  $label\n"; }
    else { $fail++; echo "  FAIL  $label" . ($detail !== '' ? "  <- $detail" : '') . "\n"; }
}

$tag = 'zz677http' . bin2hex(random_bytes(3));
$csrf = str_repeat('a', 64);
$sessionId = $tag;
$sessionFile = "$sessDir/sess_$sessionId";
$made = ['tenants' => [], 'mailboxes' => [], 'tickets' => [], 'analyst' => 0];

$request = function (string $method, string $path, ?array $body = null) use ($base, $sessionId, $csrf): array {
    $ch = curl_init($base . '/' . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_COOKIE => 'PHPSESSID=' . $sessionId,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf],
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    $raw = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $json = json_decode($raw, true);
    return ['status' => $status, 'json' => is_array($json) ? $json : [], 'raw' => $raw];
};

try {
    $newTenant = function (string $name) use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO tenants (name, is_default, is_active) VALUES (?, 0, 1)")
            ->execute(["$tag $name"]);
        $id = (int)$conn->lastInsertId();
        $made['tenants'][] = $id;
        return $id;
    };
    $newMailbox = function (string $name, ?int $tenantId, int $active = 1, string $provider = 'imap') use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO target_mailboxes
            (name, provider, azure_tenant_id, azure_client_id, azure_client_secret, oauth_redirect_uri,
             imap_server, imap_port, smtp_server, smtp_port, smtp_encryption, target_mailbox, is_active, tenant_id)
            VALUES (?, ?, '', '', '', '', '127.0.0.1', 993, '127.0.0.1', 25, 'none', ?, ?, ?)")
            ->execute(["$tag $name", $provider, "$name@$tag.invalid", $active, $tenantId]);
        $id = (int)$conn->lastInsertId();
        $made['mailboxes'][] = $id;
        return $id;
    };
    $newTicket = function (?int $tenantId, string $subject) use ($conn, $tag, &$made): int {
        $conn->prepare("INSERT INTO tickets (tenant_id, ticket_number, subject) VALUES (?, ?, ?)")
            ->execute([$tenantId, "$tag-" . bin2hex(random_bytes(3)), "$tag $subject"]);
        $id = (int)$conn->lastInsertId();
        $made['tickets'][] = $id;
        return $id;
    };

    $default = getDefaultTenantId($conn);
    $companyB = $newTenant('company B');
    $companyC = $newTenant('company C');
    $mailboxA = $newMailbox('company A first', $default);
    $mailboxA2 = $newMailbox('company A second', $default);
    $mailboxB = $newMailbox('company B pinned', $companyB);
    $shared = $newMailbox('shared intake', null);
    $inactive = $newMailbox('inactive', $default, 0);
    $tokenless = $newMailbox('tokenless', $default, 1, 'microsoft');

    $ticketA = $newTicket($default, 'no mailbox');
    $ticketB = $newTicket($companyB, 'other company');
    $ticketOriginal = $newTicket($default, 'original mailbox');
    $conn->prepare("INSERT INTO emails (ticket_id, subject, received_datetime, is_initial, direction, mailbox_id)
        VALUES (?, ?, UTC_TIMESTAMP(), 1, 'Inbound', ?)")
        ->execute([$ticketOriginal, "$tag original", $mailboxA]);
    $ticketInvalid = $newTicket($default, 'invalid choice');
    $ticketNoAuthorized = $newTicket($companyC, 'no authorized mailbox');
    $ticketBrowser = $newTicket($default, 'browser no mailbox');
    $ticketBrowserOriginal = $newTicket($default, 'browser original mailbox');
    $conn->prepare("INSERT INTO emails (ticket_id, subject, received_datetime, is_initial, direction, mailbox_id)
        VALUES (?, ?, UTC_TIMESTAMP(), 1, 'Inbound', ?)")
        ->execute([$ticketBrowserOriginal, "$tag browser original", $mailboxA]);

    $conn->prepare("INSERT INTO analysts
        (username, password_hash, full_name, email, is_active, is_admin, can_access_all_modules, can_access_all_tenants)
        VALUES (?, '!', ?, ?, 1, 1, 1, 1)")
        ->execute([$tag, "$tag analyst", "$tag@example.invalid"]);
    $made['analyst'] = (int)$conn->lastInsertId();
    file_put_contents($sessionFile, 'analyst_id|i:' . $made['analyst'] . ';csrf_token|s:64:"' . $csrf . '";');

    $listA = $request('GET', 'api/tickets/get_sendable_mailboxes.php?ticket_id=' . $ticketA);
    $j = $listA['json'];
    $ids = array_map('intval', array_column($j['mailboxes'] ?? [], 'id'));
    check677Http('ticket A list contains only A and shared sendable mailboxes',
        ($j['success'] ?? false) && in_array($mailboxA, $ids, true) && in_array($mailboxA2, $ids, true)
        && in_array($shared, $ids, true) && !in_array($mailboxB, $ids, true)
        && !in_array($inactive, $ids, true) && !in_array($tokenless, $ids, true));
    check677Http('ticket A list reports that no original mailbox exists',
        array_key_exists('original_mailbox_id', $j) && $j['original_mailbox_id'] === null);

    $listB = $request('GET', 'api/tickets/get_sendable_mailboxes.php?ticket_id=' . $ticketB);
    $j = $listB['json'];
    $ids = array_map('intval', array_column($j['mailboxes'] ?? [], 'id'));
    check677Http('ticket B list follows the ticket company, not the active company',
        ($j['success'] ?? false) && in_array($mailboxB, $ids, true) && in_array($shared, $ids, true)
        && !in_array($mailboxA, $ids, true) && !in_array($mailboxA2, $ids, true));

    $listOriginal = $request('GET', 'api/tickets/get_sendable_mailboxes.php?ticket_id=' . $ticketOriginal);
    check677Http('an original ticket reports its original mailbox id',
        (int)($listOriginal['json']['original_mailbox_id'] ?? 0) === $mailboxA);

    $missing = $request('GET', 'api/tickets/get_sendable_mailboxes.php?ticket_id=99999999');
    check677Http('an unknown ticket is refused rather than answered with a mailbox list',
        $missing['status'] === 404 && ($missing['json']['success'] ?? true) === false,
        'HTTP ' . $missing['status']);

    $reply = fn(int $ticketId, ?int $mailboxId) => $request('POST', 'api/tickets/send_email.php', [
        'to' => 'person@example.invalid',
        'cc' => '',
        'subject' => "$tag reply",
        'body' => '<p>Synthetic reply</p>',
        'ticket_id' => $ticketId,
        'mailbox_id' => $mailboxId,
        'type' => 'reply',
        'attachments' => [],
        'send_and_wait' => 0,
    ]);
    $latestMailbox = function (int $ticketId) use ($conn): ?int {
        $stmt = $conn->prepare("SELECT mailbox_id FROM emails WHERE ticket_id = ? AND direction = 'Outbound' ORDER BY id DESC LIMIT 1");
        $stmt->execute([$ticketId]);
        $value = $stmt->fetchColumn();
        return $value === false || $value === null ? null : (int)$value;
    };

    $invalid = $reply($ticketInvalid, $mailboxB);
    check677Http('the reply endpoint refuses an other-company From choice',
        ($invalid['json']['success'] ?? true) === false
        && ($invalid['json']['error'] ?? '') === 'The selected mailbox is not available for this company.',
        (string)($invalid['json']['error'] ?? 'no error'));
    check677Http('a refused choice records no outbound email', $latestMailbox($ticketInvalid) === null);

    $chosen = $reply($ticketA, $mailboxA2);
    check677Http('the real reply endpoint accepts an authorized From choice',
        ($chosen['json']['success'] ?? false) === true,
        (string)($chosen['json']['error'] ?? 'no error'));
    check677Http('the chosen sender is stored on the outbound email', $latestMailbox($ticketA) === $mailboxA2);

    sleep(2);   // received_datetime has one-second resolution; make the first sender deterministically oldest.
    $subsequent = $reply($ticketA, $mailboxA);
    check677Http('a subsequent reply still succeeds',
        ($subsequent['json']['success'] ?? false) === true,
        (string)($subsequent['json']['error'] ?? 'no error'));
    check677Http('a subsequent reply retains the first stored sender', $latestMailbox($ticketA) === $mailboxA2);

    $original = $reply($ticketOriginal, $mailboxB);
    check677Http('an original-mailbox reply ignores an other-company posted id',
        ($original['json']['success'] ?? false) === true,
        (string)($original['json']['error'] ?? 'no error'));
    check677Http('the original sender wins over the posted choice', $latestMailbox($ticketOriginal) === $mailboxA);

    $conn->prepare("UPDATE target_mailboxes SET is_active = 0 WHERE id = ?")->execute([$shared]);
    $none = $reply($ticketNoAuthorized, null);
    $expectedError = "No active, signed-in mailbox is available for this ticket's company. Configure one in Tickets → Settings → Mailboxes.";
    check677Http('no authorized mailbox produces clear configuration guidance',
        ($none['json']['success'] ?? true) === false && ($none['json']['error'] ?? '') === $expectedError,
        (string)($none['json']['error'] ?? 'no error'));
    check677Http('no authorized mailbox records no outbound email', $latestMailbox($ticketNoAuthorized) === null);
    $conn->prepare("UPDATE target_mailboxes SET is_active = 1 WHERE id = ?")->execute([$shared]);

    if (in_array('--browser', $argv, true)) {
        require_once 'tests/support/ticket-workspace-browser.php';
        $browserExit = ticketWorkspaceBrowser([], [
            'url' => $base . '/login.php',
            'verify' => function (string $ws) use ($base, $sessionId, $ticketBrowser, $ticketBrowserOriginal, $mailboxA, $mailboxA2, $shared, $mailboxB, $inactive, $tokenless): array {
                cdpEvaluate($ws, '', 10, ['method' => 'Network.setCookie', 'params' => [
                    'name' => 'PHPSESSID', 'value' => $sessionId, 'url' => $base,
                ]]);
                cdpEvaluate($ws, '', 10, ['method' => 'Page.navigate', 'params' => [
                    'url' => $base . '/tickets/?ticket_id=' . $ticketBrowser,
                ]]);
                usleep(500000);
                $js = <<<JS
(async()=>{
 const checks=[], check=(label,pass,detail)=>checks.push({label,pass:!!pass,detail});
 const wait=async(fn)=>{for(let i=0;i<150;i++){try{if(await fn())return true;}catch(e){}await new Promise(r=>setTimeout(r,100));}return false;};
 const visible=el=>!!el&&!el.hidden&&el.getClientRects().length>0;
 await wait(()=>typeof openReplyModal==='function'&&typeof currentEmail!=='undefined'&&currentEmail&&Number(currentEmail.ticket_id)===$ticketBrowser);
 openReplyModal(null);
 await wait(()=>{const r=document.getElementById('replyMailboxRow'),s=document.getElementById('emailMailbox');return r&&!r.hidden&&s&&s.options.length>0;});
 const row=document.getElementById('replyMailboxRow'),sel=document.getElementById('emailMailbox');
 const ids=sel?[...sel.options].map(o=>Number(o.value)):[];
 check('picker appears with only authorized company and shared mailboxes',visible(row)&&ids.includes($mailboxA)&&ids.includes($mailboxA2)&&ids.includes($shared)&&!ids.includes($mailboxB)&&!ids.includes($inactive)&&!ids.includes($tokenless),ids);
 check('the first authorized mailbox is the default',Number(sel?.value)===$mailboxA,sel?.value);
 const capture=async()=>{
   let posted=null;const realFetch=window.fetch,realSelect=window.selectEmail;
   document.getElementById('emailTo').value='person@example.invalid';
   document.getElementById('emailSubject').value='Browser reply';
   window.fetch=async(url,options)=>{if(String(url).endsWith('send_email.php')){posted=JSON.parse(options.body);return{text:async()=>JSON.stringify({success:true,after:{}})};}return realFetch(url,options);};
   window.selectEmail=()=>{};
   try{await sendEmailNow(false);}finally{window.fetch=realFetch;window.selectEmail=realSelect;}
   return posted;
 };
 if(sel){sel.value='$mailboxA2';}
 const chosen=sel?await capture():null;
 check('the reply POST carries the chosen mailbox id',Number(chosen?.mailbox_id)===$mailboxA2,chosen?(chosen.mailbox_id??'missing'):'no POST');
 if(typeof closeEmailModal==='function')closeEmailModal();
 // A slow response from the FIRST opening of this same ticket must not overwrite
 // the picker from a later opening. The stale answer claims an original mailbox;
 // the current answer offers only mailbox A2.
 const realPickerFetch=window.fetch;
 let pickerCalls=0,releaseStale=()=>{};
 const staleGate=new Promise(resolve=>{releaseStale=resolve;});
 window.fetch=async(url,options)=>{
   if(String(url).includes('get_sendable_mailboxes.php')){
     pickerCalls++;
     if(pickerCalls===1){await staleGate;return{json:async()=>({success:true,original_mailbox_id:$mailboxA,mailboxes:[]})};}
     return{json:async()=>({success:true,original_mailbox_id:null,mailboxes:[{id:$mailboxA2,name:'newest choice',tenant_id:null,pinned:false}]})};
   }
   return realPickerFetch(url,options);
 };
 try{
   openReplyModal(null);
   await wait(()=>pickerCalls===1);
   if(typeof closeEmailModal==='function')closeEmailModal();
   openReplyModal(null);
   await wait(()=>{const r=document.getElementById('replyMailboxRow'),s=document.getElementById('emailMailbox');return r&&!r.hidden&&s&&s.options.length===1&&Number(s.value)===$mailboxA2;});
   releaseStale();
   await new Promise(r=>setTimeout(r,500));
   const staleRow=document.getElementById('replyMailboxRow'),staleSel=document.getElementById('emailMailbox');
   check('a stale response from a previous opening cannot replace the current picker',
     staleRow&&!staleRow.hidden&&staleSel&&staleSel.options.length===1&&Number(staleSel.value)===$mailboxA2,
     {hidden:staleRow?.hidden,options:staleSel?[...staleSel.options].map(o=>Number(o.value)):[],calls:pickerCalls});
 }finally{window.fetch=realPickerFetch;}
 if(typeof closeEmailModal==='function')closeEmailModal();
 await loadTicketById($ticketBrowserOriginal);
 await wait(()=>typeof currentEmail!=='undefined'&&currentEmail&&Number(currentEmail.ticket_id)===$ticketBrowserOriginal);
 openReplyModal(null);
 await new Promise(r=>setTimeout(r,750));
 const originalRow=document.getElementById('replyMailboxRow');
 check('an original-mailbox ticket keeps the picker hidden',originalRow?.hidden===true,originalRow?.hidden);
 const originalPosted=await capture();
 check('an original reply POST has no fallback mailbox choice',originalPosted&&originalPosted.mailbox_id===null,originalPosted?String(originalPosted.mailbox_id):'no POST');
 return JSON.stringify(checks);
})()
JS;
                return json_decode(cdpEvaluate($ws, $js, 45), true);
            },
        ]);
        check677Http('browser reply-picker regression', $browserExit === 0, "exit=$browserExit");
    }
} finally {
    if (is_file($sessionFile)) unlink($sessionFile);
    $in = fn(array $ids): string => implode(',', array_map('intval', $ids ?: [0]));
    $ticketIds = $in($made['tickets']);
    $mailboxIds = $in($made['mailboxes']);
    $tenantIds = $in($made['tenants']);
    $conn->exec("DELETE FROM email_send_log WHERE ticket_id IN ($ticketIds)");
    $conn->exec("DELETE FROM ticket_audit WHERE ticket_id IN ($ticketIds)");
    $conn->exec("DELETE FROM notifications WHERE entity_type = 'ticket' AND entity_id IN ($ticketIds)");
    $stmt = $conn->prepare('DELETE FROM workflow_executions WHERE trigger_payload LIKE ?');
    $stmt->execute(["%$tag%"]);
    $conn->exec("DELETE FROM emails WHERE ticket_id IN ($ticketIds)");
    $conn->exec("DELETE FROM tickets WHERE id IN ($ticketIds)");
    $conn->exec("DELETE FROM target_mailboxes WHERE id IN ($mailboxIds)");
    if ($made['analyst']) $conn->prepare('DELETE FROM analysts WHERE id = ?')->execute([$made['analyst']]);
    $conn->exec("DELETE FROM tenants WHERE id IN ($tenantIds)");

    $left = is_file($sessionFile) ? 1 : 0;
    foreach (['tenants' => 'name', 'target_mailboxes' => 'name', 'tickets' => 'subject', 'analysts' => 'username', 'emails' => 'subject'] as $table => $column) {
        $stmt = $conn->prepare("SELECT COUNT(*) FROM `$table` WHERE `$column` LIKE ?");
        $stmt->execute(["$tag%"]);
        $left += (int)$stmt->fetchColumn();
    }
    foreach (['email_send_log', 'ticket_audit'] as $table) {
        $left += (int)$conn->query("SELECT COUNT(*) FROM `$table` WHERE ticket_id IN ($ticketIds)")->fetchColumn();
    }
    $left += (int)$conn->query("SELECT COUNT(*) FROM notifications WHERE entity_type = 'ticket' AND entity_id IN ($ticketIds)")->fetchColumn();
    check677Http('nothing left behind', $left === 0, "$left rows/files");
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
