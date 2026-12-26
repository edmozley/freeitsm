<?php
/**
 * What an endpoint may say when something fails.
 *
 * A ServiceError carries words written for the person using the screen ("Say why you are
 * rejecting this request", "'Cost code' is too long") and is shown as it is. Anything else
 * is an UNEXPECTED failure - a database error, a provider's raw reply, a file path - whose
 * text was never written for anyone outside: it is logged, and the person gets a generic
 * message.
 *
 * TRAP: a catch that echoes $e->getMessage() for every exception shows that internal text
 * to whoever is signed in. Use safeErrorMessage(), and throw ServiceError for a message
 * that is meant to be seen.
 */
require_once __DIR__ . '/service_context.php';   // ServiceError

/**
 * The message to give the person for a failure; the detail of an unexpected one is logged.
 *
 * @param string $where    the endpoint, for the log line (e.g. 'self-service/get_tickets')
 * @param string $generic  what to say for an unexpected failure
 */
function safeErrorMessage(Throwable $e, string $where, string $generic = 'Something went wrong. Please try again.'): string
{
    if ($e instanceof ServiceError) return $e->getMessage();
    error_log('[' . $where . '] ' . get_class($e) . ': ' . $e->getMessage());
    return $generic;
}

/**
 * A failed OAuth token exchange in words fit to show the administrator connecting a mailbox:
 * the HTTP status and the standard OAuth `error` / `error_description` fields - which say
 * what went wrong ("invalid_client", "AADSTS7000215 ... client secret") - and NEVER the raw
 * reply, whose content depends on the provider or anything in between.
 *
 * @param int $httpCode  the token endpoint's HTTP status
 * @param mixed $response  its body as curl_exec() gave it
 */
function oauthTokenErrorText(int $httpCode, $response): string
{
    $j = is_string($response) ? json_decode($response, true) : null;
    $code = is_array($j) && is_string($j['error'] ?? null) ? $j['error'] : '';
    $desc = is_array($j) && is_string($j['error_description'] ?? null) ? $j['error_description'] : '';
    $code = preg_replace('/[^A-Za-z0-9_.\-]/', '', mb_substr($code, 0, 80));
    $desc = rtrim(trim(preg_replace('/\s+/u', ' ', mb_substr($desc, 0, 300))), '.');
    $out = 'The sign-in service refused the token request (HTTP ' . $httpCode . ')';
    if ($code !== '') $out .= ': ' . $code . ($desc !== '' ? ' - ' . $desc : '');
    return $out . '.';
}
