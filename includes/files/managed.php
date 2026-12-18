<?php
/**
 * Files - module-managed folders: the resolvers (6.10.0, Purchase orders - discussion #559).
 *
 * A module that keeps its records' documents in Files registers a resolver here. FilesAcl
 * (includes/files/acl.php, withManaged()) calls it for that module's managed folders and
 * uses what it returns as the person's level - capped at DOWNLOAD there, because every
 * change to a managed folder goes through its module.
 *
 * A resolver: fn(PDO $conn, int $analystId, array $folders): array
 *   $folders  [folderId => recordId|null] - null for the module's own top and year folders
 *   returns   [folderId => level] - leave a folder out to keep it invisible
 *
 * @wiki Purchase-Orders-Developer-Guide
 */

function filesManagedResolvers(): array
{
    return [
        'purchase-orders' => function (PDO $conn, int $analystId, array $folders): array {
            require_once __DIR__ . '/../services/purchase_orders.php';
            return PurchaseOrdersService::filesLevels($conn, $analystId, $folders);
        },
    ];
}
