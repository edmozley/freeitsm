<?php
/**
 * FreeITSM REST API v1 - a contract's documents (GH #606, the same shape as a
 * project's, GH #287).
 *
 *   GET    /contracts/{id}/documents                          contracts.read
 *   POST   /contracts/{id}/documents                          contracts.update  (a file, or a link)
 *   POST   /contracts/{id}/documents/{document_id}/link       contracts.update  (attach one that exists)
 *   GET    /contracts/{id}/documents/{document_id}/content    contracts.read + documents.download
 *   DELETE /contracts/{id}/documents/{document_id}            contracts.update  (the link, not the document)
 *
 * The rules are DocumentsService's - the same as the Documents panel on a contract,
 * acting as the key's analyst with that analyst's modules. A contract the key cannot
 * reach is 404 (apiLoadContract: the key's companies, and a customer contract's own
 * company, #153); so is a document that is not on THAT contract - a document is never
 * served by id alone.
 *
 * A new document takes the CONTRACT's company (contractTenantOf), not the key analyst's
 * active one: an API key has no "company I am working in".
 *
 * Downloads go through apiStreamDocument() in project_documents.php - the download
 * guard, the log and the headers in one place.
 *
 * @wiki Project-Documents-API-Developer-Guide
 */

require_once __DIR__ . '/project_documents.php';   // apiDocAllowedModules, apiSerializeDocumentAt, apiStreamDocument
require_once dirname(__DIR__, 3) . '/includes/contract_party.php';

/** A contract's documents path, for content_url. */
function apiContractDocumentsBase(int $contractId): string {
    return '/api/v1/contracts/' . $contractId . '/documents/';
}

/** One document on a contract, as the API shows it; 404 when it is not on that contract. */
function apiContractDocumentRow(PDO $conn, int $contractId, int $documentId): array {
    if (!DocumentsService::isOn($conn, $documentId, 'contract', $contractId)) apiError(404, 'not_found', 'Document not found on this contract.');
    $refCol = DocumentsService::referenceReady($conn) ? 'd.client_reference' : 'NULL AS client_reference';
    $st = $conn->prepare("SELECT d.*, a.full_name AS uploaded_by_name, $refCol FROM documents d LEFT JOIN analysts a ON a.id = d.uploaded_by_id WHERE d.id = ?");
    $st->execute([$documentId]);
    return $st->fetch(PDO::FETCH_ASSOC);
}

/** GET /contracts/{id}/documents - metadata only, newest first, paged; ?client_reference= finds a retry. */
function apiContractDocumentsList(PDO $conn, array $apiKey, array $params, array $body): void {
    $cid = (int)$params[0];
    apiLoadContract($conn, $cid, $apiKey);
    [$page, $perPage, $offset] = apiPagination();
    $ref = isset($_GET['client_reference']) && is_string($_GET['client_reference']) ? $_GET['client_reference'] : null;
    try {
        $res = DocumentsService::listFor($conn, (int)$apiKey['analyst_id'], apiDocAllowedModules($conn, $apiKey), 'contract', $cid, $offset, $perPage, $ref);
    } catch (ServiceError $e) {
        apiError(404, 'not_found', 'Contract not found.');   // the key reaches the contract but its analyst cannot see documents there
    }
    $base = apiContractDocumentsBase($cid);
    apiRespond(array_map(fn($r) => apiSerializeDocumentAt($r, $base), $res['rows']), 200,
        ['page' => $page, 'per_page' => $perPage, 'total' => $res['total'], 'total_pages' => (int)ceil($res['total'] / max(1, $perPage))]);
}

/**
 * POST /contracts/{id}/documents - multipart `file` (+ title, description, client_reference),
 * or JSON {external_url, title, description, client_reference} for a link.
 * 201 new; 200 a retry with the same reference and the same content; 409 a reference naming something else.
 */
function apiContractDocumentsCreate(PDO $conn, array $apiKey, array $params, array $body): void {
    $cid = (int)$params[0];
    apiLoadContract($conn, $cid, $apiKey);
    $isFile = isset($_FILES['file']);
    $in = $isFile ? $_POST : $body;
    foreach (['title', 'description', 'external_url', 'client_reference'] as $f) {
        if (isset($in[$f]) && !is_string($in[$f])) apiError(422, 'invalid_field', "$f must be a string.");
    }
    if (!$isFile && empty($in['external_url'])) apiError(422, 'missing_file', 'Send a multipart/form-data file part named file, or JSON with external_url for a link.');
    try {
        $result = DocumentsService::add($conn, (int)$apiKey['analyst_id'], apiDocAllowedModules($conn, $apiKey), 'contract', $cid, [
            'file'             => $isFile ? $_FILES['file'] : null,
            'external_url'     => $isFile ? '' : (string)($in['external_url'] ?? ''),
            'title'            => (string)($in['title'] ?? ''),
            'description'      => (string)($in['description'] ?? ''),
            'client_reference' => $in['client_reference'] ?? null,
            'tenant_id'        => contractStoreTenant($conn, contractTenantOf($conn, $cid)),   // the contract's company (NULL = Default)
        ]);
    } catch (ServiceError $e) {
        if ($e->kind === 'forbidden') apiError(403, 'forbidden', 'The key\'s analyst may not add documents to this contract.');
        apiFailFromService($e);
    }
    apiRespond(apiSerializeDocumentAt(apiContractDocumentRow($conn, $cid, $result['id']), apiContractDocumentsBase($cid)), $result['replayed'] ? 200 : 201);
}

/** POST /contracts/{id}/documents/{document_id}/link - attach a document the key's analyst can already see. */
function apiContractDocumentsLink(PDO $conn, array $apiKey, array $params, array $body): void {
    [$cid, $did] = [(int)$params[0], (int)$params[1]];
    apiLoadContract($conn, $cid, $apiKey);
    $already = DocumentsService::isOn($conn, $did, 'contract', $cid);
    if (!$already && !apiDocKeyCanView($conn, $apiKey, $did)) apiError(404, 'not_found', 'Document not found.');   // project_documents.php
    try {
        DocumentsService::attach($conn, (int)$apiKey['analyst_id'], apiDocAllowedModules($conn, $apiKey), 'contract', $cid, $did);
    } catch (ServiceError $e) {
        if ($e->kind === 'forbidden') apiError(403, 'forbidden', 'The key\'s analyst may not add documents to this contract.');
        apiError(404, 'not_found', 'Document not found.');
    }
    apiRespond(apiSerializeDocumentAt(apiContractDocumentRow($conn, $cid, $did), apiContractDocumentsBase($cid)), $already ? 200 : 201);
}

/**
 * GET /contracts/{id}/documents/{document_id}/content - the file, or a link's URL as JSON
 * (never a redirect). Needs documents.download as well as contracts.read; through the
 * download guard, logged with the key and the bytes.
 */
function apiContractDocumentContent(PDO $conn, array $apiKey, array $params, array $body): void {
    [$cid, $did] = [(int)$params[0], (int)$params[1]];
    apiLoadContract($conn, $cid, $apiKey);
    apiRequirePermission($apiKey, 'documents', 'download');
    $doc = apiContractDocumentRow($conn, $cid, $did);
    if (!apiDocKeyCanView($conn, $apiKey, $did)) apiError(404, 'not_found', 'Document not found on this contract.');
    apiStreamDocument($conn, $apiKey, $doc, $did);
}

/** DELETE /contracts/{id}/documents/{document_id} - the link; the last link soft-deletes the document. */
function apiContractDocumentsDelete(PDO $conn, array $apiKey, array $params, array $body): void {
    [$cid, $did] = [(int)$params[0], (int)$params[1]];
    apiLoadContract($conn, $cid, $apiKey);
    if (!DocumentsService::isOn($conn, $did, 'contract', $cid)) apiError(404, 'not_found', 'Document not found on this contract.');
    try {
        $orphaned = DocumentsService::detach($conn, (int)$apiKey['analyst_id'], apiDocAllowedModules($conn, $apiKey), 'contract', $cid, $did);
    } catch (ServiceError $e) {
        if ($e->kind === 'forbidden') apiError(403, 'forbidden', 'The key\'s analyst may not remove documents from this contract.');
        apiError(404, 'not_found', 'Document not found on this contract.');
    }
    apiRespond(['id' => $did, 'removed' => true, 'document_deleted' => $orphaned]);
}
