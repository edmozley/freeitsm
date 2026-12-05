<?php
/* 🔴 NEVER OVER THE WEB. See tests/README.md. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Runtime libraries are components, whatever the source says (AssetInventoryService::isRuntime).
 *
 *   php tests/asset-inventory-runtimes.php      (files only - no database)
 *
 * Windows lists the Visual C++ redistributables and the .NET runtimes in Programs and
 * Features, so every inventory source reported them as applications - a dozen per PC.
 * Names below are real ones, read from Windows 11 PCs. An SDK, a template pack or a
 * program that merely mentions .NET stays an application.
 * Control: empty AssetInventoryService::RUNTIMES and the "is a runtime" checks fail.
 */
require_once __DIR__ . '/../includes/services/asset_inventory.php';

$pass = 0; $fail = 0;
/** Records and prints one PASS or FAIL line. */
function ok(string $what, bool $cond): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$what}\n"; } else { $fail++; echo "  FAIL  {$what}\n"; }
}

echo "\nInventory: runtime libraries are components\n" . str_repeat('=', 60) . "\n";
foreach ([
    'Microsoft Visual C++ v14 Redistributable (x86) - 14.52.37029',
    'Microsoft Visual C++ 2015-2022 Redistributable (x64) - 14.40.33810',
    'Microsoft Visual C++ 2010  x64 Redistributable - 10.0.40219',
    'Microsoft Visual C++ 2022 X64 Minimum Runtime - 14.52.37029',
    'Microsoft .NET Runtime - 8.0.34 (x64)',
    'Microsoft .NET Host FX Resolver - 8.0.34 (x64)',
    'Microsoft .NET Targeting Pack - 9.0.20 (x86)',
    'Microsoft .NET Framework 4.8 Targeting Pack',
    'Microsoft ASP.NET Core 8.0.34 - Shared Framework (x64)',
    'Microsoft ASP.NET Core Runtime - 10.0.12 (x64)',
    'Microsoft Windows Desktop Runtime - 8.0.31 (x64)',
    'Microsoft Edge WebView2 Runtime',
    'Microsoft Edge WebView2-Laufzeit',
] as $name) ok("is a runtime: $name", AssetInventoryService::isRuntime($name));

foreach ([
    'STARFACE App v10.0.2.7',
    'Microsoft .NET SDK 10.0.401 (x64) from Visual Studio',
    'Microsoft .NET 8.0 Templates 8.0.425 (x64)',
    'Microsoft .NET Framework 4.8 SDK',
    'Microsoft Visual Studio Code',
    'Microsoft Edge',
    'Paint.NET',
] as $name) ok("stays an application: $name", !AssetInventoryService::isRuntime($name));

echo "\n" . str_repeat('=', 60) . "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
