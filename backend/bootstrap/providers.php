<?php

use App\Providers\AppServiceProvider;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\Filament\TenantPanelProvider;
use App\Providers\SeoAgentEvidenceServiceProvider;
use App\Providers\SeoCouncilServiceProvider;
use App\Providers\SpreadsheetExportServiceProvider;
use Filament\PanelProvider;

$filamentAvailable = class_exists(PanelProvider::class);
$configCachePath = __DIR__.'/cache/config.php';
$cachedConfig = is_file($configCachePath) ? require $configCachePath : [];
$cachedConfig = is_array($cachedConfig) ? $cachedConfig : [];

$adminConfig = is_array($cachedConfig['admin'] ?? null)
    ? $cachedConfig['admin']
    : require __DIR__.'/../config/admin.php';
$tenantConfig = is_array($cachedConfig['tenant'] ?? null)
    ? $cachedConfig['tenant']
    : require __DIR__.'/../config/tenant.php';

$adminPanelEnabled = (bool) ($adminConfig['panel_enabled'] ?? false);
$tenantPanelEnabled = (bool) ($tenantConfig['panel_enabled'] ?? false);

return array_values(array_filter([
    AppServiceProvider::class,
    $filamentAvailable ? SpreadsheetExportServiceProvider::class : null,
    SeoAgentEvidenceServiceProvider::class,
    SeoCouncilServiceProvider::class,
    ($adminPanelEnabled && $filamentAvailable)
        ? AdminPanelProvider::class
        : null,
    ($tenantPanelEnabled && $filamentAvailable)
        ? TenantPanelProvider::class
        : null,
]));
