<?php
/**
 * FreeITSM REST API v1 — response + input helpers.
 *
 * Every success body is  { "data": ..., "meta": {...}? }
 * Every error body is    { "error": { "code": "...", "message": "..." } }
 * with a real HTTP status code (unlike the internal session AJAX endpoints,
 * which always return 200 — the v1 surface is for machines, so status codes
 * carry the outcome).
 */

/**
 * include= on GET /tickets/{id} (discussion #319): a whole ticket in one call, each part made
 * by its OWN handler - the same permission, module and company checks as calling it directly.
 * While $GLOBALS['FREEITSM_API_CAPTURE'] is set, apiRespond() and apiError() throw this
 * instead of sending and exiting, and apiTicketIncluded() turns it into that part.
 *
 * TRAP: only ever set the capture flag around a handler call, and unset it in finally - left
 * on, every later response would vanish into an uncaught exception.
 */
final class ApiCaptured extends Exception
{
    public $status; public $data; public $meta; public $error;

    public function __construct(int $status, $data, ?array $meta, ?array $error)
    {
        parent::__construct('captured API response');
        $this->status = $status; $this->data = $data; $this->meta = $meta; $this->error = $error;
    }
}

/**
 * Emit a success response and stop. $meta (pagination etc.) is optional.
 *
 * @param mixed $data  the payload, sent as the body's "data" member (any JSON-encodable value)
 * @param int $status  HTTP status code, 200 by default
 * @param array|null $meta  extra "meta" member such as pagination totals; null leaves it out
 */
function apiRespond($data, int $status = 200, ?array $meta = null): void {
    if (!empty($GLOBALS['FREEITSM_API_CAPTURE'])) throw new ApiCaptured($status, $data, $meta, null);   // include= (discussion #319)
    http_response_code($status);
    $body = ['data' => $data];
    if ($meta !== null) {
        $body['meta'] = $meta;
    }
    $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $GLOBALS['FREEITSM_API_BYTES'] = strlen((string)$json);   // GH #287: the activity log
    echo $json;
    exit;
}

/**
 * Emit an error response and stop.
 *
 * @param int $status  HTTP status code (400, 403, 404, 409, 500 ...)
 * @param string $code  machine-readable error code such as 'invalid_parameter' or 'not_found'
 * @param string $message  human-readable explanation, sent as-is
 * @param array|null $details  extra structured detail added as error.details; null leaves it out
 */
function apiError(int $status, string $code, string $message, ?array $details = null): void {
    // include= (discussion #319): a part that refused becomes that part's error, never the
    // whole response's - and is not counted as probing (the ticket itself was allowed).
    if (!empty($GLOBALS['FREEITSM_API_CAPTURE'])) {
        throw new ApiCaptured($status, null, null, ['code' => $code, 'message' => $message] + ($details !== null ? ['details' => $details] : []));
    }
    // GH #287: a valid key refused again and again is probing (includes/api_security.php).
    if (($status === 403 || $status === 404) && !empty($GLOBALS['FREEITSM_API_KEY']) && function_exists('apiRefusalRecord')) {
        apiRefusalRecord($GLOBALS['FREEITSM_API_CONN'], $GLOBALS['FREEITSM_API_KEY'], $status, $code);
    }
    http_response_code($status);
    $GLOBALS['FREEITSM_API_ERROR_CODE'] = $code;   // GH #287: the activity log
    $error = ['code' => $code, 'message' => $message];
    if ($details !== null) {
        $error['details'] = $details;
    }
    $json = json_encode(['error' => $error], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $GLOBALS['FREEITSM_API_BYTES'] = strlen((string)$json);
    echo $json;
    exit;
}

/**
 * Emit the API error response for a ServiceError raised by a shared service
 * (see includes/service_context.php). Maps kind -> HTTP status and passes the
 * code + message through verbatim, so a service-backed handler produces the
 * same error body it did when the logic lived inline. Resolves ServiceError /
 * serviceErrorHttpStatus at call time (the calling resource has required them).
 *
 * @param ServiceError $e  the error a shared service threw - its kind picks the status, errorCode and message pass through
 */
function apiFailFromService(ServiceError $e): void {
    apiError($e->httpStatus ?? serviceErrorHttpStatus($e->kind), $e->errorCode, $e->getMessage(), $e->details);
}

/**
 * Parse the JSON request body. Returns [] for an empty body; 400s on a body
 * that is present but not valid JSON (silent garbage-in is worse than an error).
 */
function apiJsonBody(): array {
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        apiError(400, 'invalid_json', 'Request body must be a valid JSON object.');
    }
    return $decoded;
}

/**
 * DB "YYYY-MM-DD HH:MM:SS" (stored UTC) -> ISO 8601 "YYYY-MM-DDTHH:MM:SSZ", or null.
 *
 * @param string|null $dbDatetime  a UTC datetime column value; null or '' gives null
 */
function apiIsoDate(?string $dbDatetime): ?string {
    if ($dbDatetime === null || $dbDatetime === '') {
        return null;
    }
    return str_replace(' ', 'T', $dbDatetime) . 'Z';
}

/**
 * A WALL-CLOCK DB value -> "YYYY-MM-DDTHH:MM:SS" with NO "Z", or null: a change's
 * work, outage and PIR windows and a ticket's scheduled work are stored and shown
 * exactly as typed, not as UTC instants (GH #375; serviceWallClockDateTime()).
 *
 * @param string|null $dbDatetime  a wall-clock datetime column value; null or '' gives null
 */
function apiWallClockDate(?string $dbDatetime): ?string {
    if ($dbDatetime === null || $dbDatetime === '') {
        return null;
    }
    return str_replace(' ', 'T', $dbDatetime);
}

/**
 * A wall-clock filter value (a date, or a local date and time with no Z or offset)
 * as "YYYY-MM-DD HH:MM:SS". 400s on an offset or garbage.
 *
 * @param string $value  the caller-supplied value (untrusted)
 * @param string $field  the query parameter name, quoted in the 400 message
 */
function apiParseWallClock(string $value, string $field): string {
    require_once dirname(__DIR__, 3) . '/includes/service_context.php';
    try {
        return (string)serviceWallClockDateTime($value, $field);
    } catch (ServiceError $e) {
        apiError(400, 'invalid_parameter', $e->getMessage());
    }
}

/**
 * Parse an incoming date/time filter or field (ISO 8601, with or without Z,
 * or "YYYY-MM-DD HH:MM:SS") into a UTC DB string. 400s on garbage.
 *
 * @param string $value  the caller-supplied date/time text (untrusted); no offset is read as UTC
 * @param string $field  the field or query parameter name, quoted in the 400 message
 */
function apiParseDate(string $value, string $field): string {
    $v = trim($value);
    try {
        $dt = new DateTimeImmutable($v, new DateTimeZone('UTC'));
        return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    } catch (Exception $e) {
        apiError(400, 'invalid_parameter', "'{$field}' is not a valid date/time. Use ISO 8601, e.g. 2026-07-02T09:00:00Z.");
    }
}

/** Pagination from ?page= and ?per_page= (defaults 1 / 25, per_page capped at 100). */
function apiPagination(): array {
    $page    = max(1, (int)($_GET['page'] ?? 1));
    $perPage = (int)($_GET['per_page'] ?? 25);
    if ($perPage < 1)   $perPage = 25;
    if ($perPage > 100) $perPage = 100;
    return [$page, $perPage, ($page - 1) * $perPage];
}
