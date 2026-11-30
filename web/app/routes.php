<?php
declare(strict_types=1);

use App\Controllers\Api\AgentApi;
use App\Controllers\Api\AuthApi;
use App\Controllers\Api\CoreApi;
use App\Controllers\Api\ExtensionApi;
use App\Controllers\Api\VpsApi;
use App\Controllers\Web\VpsController;
use App\Controllers\Web\ExtensionController;
use App\Controllers\Web\AdminController;
use App\Controllers\Web\AuthController;
use App\Controllers\Web\CatalogController;
use App\Controllers\Web\DashboardController;
use App\Controllers\Web\DataController;
use App\Controllers\Web\DeviceController;
use App\Controllers\Web\ExtractionController;
use App\Controllers\Web\PublicController;
use App\Controllers\Web\SystemController;
use App\Core\Router;

return static function (Router $r): void {
    // ---------------- public ----------------
    $r->get('/', [PublicController::class, 'landing']);
    $r->get('/health', [PublicController::class, 'health']);
    $r->get('/privacy', [PublicController::class, 'privacy']);
    $r->get('/login', [AuthController::class, 'showLogin'], ['guest']);
    $r->post('/login', [AuthController::class, 'login'], ['guest', 'csrf', 'throttle:login,30,300']);
    $r->post('/logout', [AuthController::class, 'logout'], ['auth', 'csrf']);

    // ---------------- web (session) ----------------
    $r->group(['mw' => ['auth', 'csrf']], function (Router $r) {
        $r->get('/dashboard', [DashboardController::class, 'index'], ['perm:dashboard.view']);
        $r->get('/analytics', [DashboardController::class, 'analytics'], ['perm:analytics.view']);
        $r->get('/progress', [DashboardController::class, 'progress'], ['perm:progress.view']);
        $r->post('/progress/{id}', [DashboardController::class, 'progressUpdate'], ['perm:settings.manage']);

        $r->get('/extraction', [ExtractionController::class, 'center'], ['perm:extraction.view']);
        $r->post('/extraction', [ExtractionController::class, 'create'], ['perm:extraction.create']);
        $r->get('/jobs', [ExtractionController::class, 'history'], ['perm:extraction.view']);
        $r->get('/jobs/{uuid}', [ExtractionController::class, 'show'], ['perm:extraction.view']);
        $r->post('/jobs/{uuid}/{action}', [ExtractionController::class, 'action'], ['perm:extraction.manage']);

        $r->get('/mock-data', [ExtractionController::class, 'mock'], ['perm:mock.manage']);
        $r->post('/mock-data/generate', [ExtractionController::class, 'mockGenerate'], ['perm:mock.manage']);
        $r->post('/mock-data/import', [ExtractionController::class, 'mockImport'], ['perm:mock.manage']);
        $r->post('/mock-data/purge', [ExtractionController::class, 'mockPurge'], ['perm:mock.manage']);

        $r->get('/data', [DataController::class, 'index'], ['perm:data.view']);
        $r->get('/data/{uuid}', [DataController::class, 'show'], ['perm:data.view']);
        $r->post('/data/delete', [DataController::class, 'delete'], ['perm:data.delete']);
        $r->get('/exports', [DataController::class, 'exports'], ['perm:exports.view']);
        $r->post('/exports', [DataController::class, 'export'], ['perm:data.export']);
        $r->get('/exports/download/{uuid}', [DataController::class, 'download'], ['perm:exports.view']);
        $r->post('/exports/link/{uuid}', [DataController::class, 'newLink'], ['perm:exports.view']);

        $r->get('/categories', [CatalogController::class, 'categories'], ['perm:categories.manage']);
        $r->post('/categories', [CatalogController::class, 'saveCategory'], ['perm:categories.manage']);
        $r->post('/categories/{uuid}/delete', [CatalogController::class, 'deleteCategory'], ['perm:categories.manage']);
        $r->post('/categories/{uuid}/subcategories', [CatalogController::class, 'saveSubcategory'], ['perm:categories.manage']);
        $r->post('/subcategories/{uuid}/delete', [CatalogController::class, 'deleteSubcategory'], ['perm:categories.manage']);
        $r->get('/locations', [CatalogController::class, 'locations'], ['perm:locations.manage']);
        $r->post('/locations', [CatalogController::class, 'saveLocation'], ['perm:locations.manage']);
        $r->post('/locations/{uuid}/delete', [CatalogController::class, 'deleteLocation'], ['perm:locations.manage']);

        $r->get('/devices', [DeviceController::class, 'index'], ['perm:devices.view']);
        $r->get('/devices/{uuid}', [DeviceController::class, 'show'], ['perm:devices.view']);
        $r->post('/devices/pairing-code', [DeviceController::class, 'pairingCode'], ['perm:devices.manage']);
        $r->post('/devices/{uuid}/{action}', [DeviceController::class, 'action'], ['perm:devices.manage']);
        $r->post('/agent-releases', [DeviceController::class, 'saveRelease'], ['perm:updates.manage']);

        $r->get('/api-settings', [SystemController::class, 'apiSettings'], ['perm:api.manage']);
        $r->post('/api-settings', [SystemController::class, 'saveApiSettings'], ['perm:api.manage']);
        $r->get('/updates', [SystemController::class, 'updates'], ['perm:updates.manage']);
        $r->post('/updates/config', [SystemController::class, 'saveUpdateConfig'], ['perm:updates.manage']);
        $r->post('/updates/check', [SystemController::class, 'checkUpdate'], ['perm:updates.manage']);
        $r->post('/updates/apply', [SystemController::class, 'applyUpdate'], ['perm:updates.manage']);
        $r->post('/updates/upload', [SystemController::class, 'uploadUpdate'], ['perm:updates.manage']);
        $r->post('/updates/migrate', [SystemController::class, 'runMigrations'], ['perm:updates.manage']);
        $r->post('/system/run-worker', [SystemController::class, 'runWorkerNow'], ['perm:extraction.manage']);
        $r->get('/backups', [SystemController::class, 'backups'], ['perm:backups.manage']);
        $r->post('/backups', [SystemController::class, 'createBackup'], ['perm:backups.manage']);
        $r->get('/backups/{uuid}/download/{part}', [SystemController::class, 'downloadBackup'], ['perm:backups.manage']);
        $r->post('/backups/{uuid}/restore', [SystemController::class, 'restoreBackup'], ['perm:backups.manage']);
        $r->post('/backups/{uuid}/delete', [SystemController::class, 'deleteBackup'], ['perm:backups.manage']);
        $r->get('/logs', [SystemController::class, 'logs'], ['perm:logs.view']);
        $r->get('/settings', [SystemController::class, 'settings'], ['perm:settings.manage']);
        $r->post('/settings', [SystemController::class, 'saveSettings'], ['perm:settings.manage']);

        $r->get('/users', [AdminController::class, 'users'], ['perm:users.manage']);
        $r->post('/users', [AdminController::class, 'saveUser'], ['perm:users.manage']);
        $r->post('/users/{uuid}/delete', [AdminController::class, 'deleteUser'], ['perm:users.manage']);
        $r->get('/roles', [AdminController::class, 'roles'], ['perm:roles.manage']);
        $r->post('/roles', [AdminController::class, 'saveRole'], ['perm:roles.manage']);
        $r->post('/roles/{id}/delete', [AdminController::class, 'deleteRole'], ['perm:roles.manage']);
        $r->get('/notifications', [AdminController::class, 'notifications'], ['perm:notifications.view']);
        $r->post('/notifications/read', [AdminController::class, 'markRead'], ['perm:notifications.view']);
        $r->get('/profile', [AdminController::class, 'profile']);
        $r->post('/profile', [AdminController::class, 'saveProfile']);
        $r->get('/extension', [ExtensionController::class, 'download'], ['perm:extraction.view']);
        $r->get('/extension/download', [ExtensionController::class, 'zip'], ['perm:extraction.view']);
        $r->get('/extensions', [ExtensionController::class, 'admin'], ['perm:extension.manage']);
        $r->post('/extensions/versions', [ExtensionController::class, 'saveVersion'], ['perm:extension.manage']);
        $r->post('/extensions/{uuid}/{action}', [ExtensionController::class, 'deviceAction'], ['perm:extension.manage']);
        // VPS Remote Browser (docs/VPS_PROTOCOL.md)
        $r->get('/vps', [VpsController::class, 'index'], ['perm:vps.view']);
        $r->post('/vps/pairing-code', [VpsController::class, 'pairingCode'], ['perm:vps.manage']);
        $r->post('/vps/settings', [VpsController::class, 'saveSettings'], ['perm:vps.manage']);
        $r->post('/vps/worker-release', [VpsController::class, 'publishRelease'], ['perm:updates.manage']);
        $r->get('/vps/{uuid}', [VpsController::class, 'show'], ['perm:vps.view']);
        $r->post('/vps/{uuid}/{action}', [VpsController::class, 'action'], ['perm:vps.manage']);
        $r->get('/remote-browser', [VpsController::class, 'extraction'], ['perm:vps.view']);
        $r->post('/remote-browser', [VpsController::class, 'createJob'], ['perm:vps.manage']);
        $r->get('/remote-browser/jobs/{uuid}', [VpsController::class, 'job'], ['perm:vps.view']);
        $r->get('/remote-browser/jobs/{uuid}/status', [VpsController::class, 'jobStatus'], ['perm:vps.view']);
        $r->post('/remote-browser/jobs/{uuid}/{action}', [VpsController::class, 'jobAction'], ['perm:vps.manage']);
        $r->get('/remote-browser/screenshots/{uuid}', [VpsController::class, 'screenshot'], ['perm:vps.view']);
        $r->get('/docs', [AdminController::class, 'docs'], ['perm:docs.view']);
        $r->get('/docs/{page}', [AdminController::class, 'docs'], ['perm:docs.view']);
    });

    // ---------------- REST API v1 ----------------
    $r->group(['prefix' => '/api/v1'], function (Router $r) {
        $r->post('/auth/login', [AuthApi::class, 'login'], ['throttle:api_login,10,300']);
        $r->post('/auth/refresh', [AuthApi::class, 'refresh'], ['throttle:api_refresh,30,300']);
        $r->post('/auth/logout', [AuthApi::class, 'logout'], ['api']);
        $r->get('/auth/me', [AuthApi::class, 'me'], ['api']);

        // user-facing (session+CSRF or bearer)
        $r->get('/jobs', [CoreApi::class, 'jobs'], ['api', 'perm:extraction.view']);
        $r->post('/jobs', [CoreApi::class, 'createJob'], ['api', 'perm:extraction.create']);
        $r->get('/jobs/{id}', [CoreApi::class, 'job'], ['api', 'perm:extraction.view']);
        $r->get('/jobs/{id}/logs', [CoreApi::class, 'jobLogs'], ['api', 'perm:extraction.view']);
        $r->get('/jobs/{id}/results', [CoreApi::class, 'jobResults'], ['api', 'perm:data.view']);
        $r->post('/jobs/{id}/pause', [CoreApi::class, 'pause'], ['api', 'perm:extraction.manage']);
        $r->post('/jobs/{id}/resume', [CoreApi::class, 'resume'], ['api', 'perm:extraction.manage']);
        $r->post('/jobs/{id}/cancel', [CoreApi::class, 'cancel'], ['api', 'perm:extraction.manage']);
        $r->post('/jobs/{id}/retry', [CoreApi::class, 'retry'], ['api', 'perm:extraction.manage']);
        $r->get('/categories', [CoreApi::class, 'categories'], ['api']);
        $r->get('/locations', [CoreApi::class, 'locations'], ['api']);
        $r->get('/dashboard/stats', [CoreApi::class, 'stats'], ['api', 'perm:dashboard.view']);
        $r->get('/devices', [CoreApi::class, 'devices'], ['api', 'perm:devices.view']);
        $r->post('/devices/revoke', [CoreApi::class, 'revokeDevice'], ['api', 'perm:devices.manage']);
        $r->post('/devices/pairing-codes', [CoreApi::class, 'pairingCode'], ['api', 'perm:devices.manage']);
        $r->get('/notifications', [CoreApi::class, 'notifications'], ['api']);
        $r->get('/updates/check', [CoreApi::class, 'updateCheck'], ['api', 'perm:updates.manage']);
        $r->post('/updates/apply', [CoreApi::class, 'updateApply'], ['api', 'perm:updates.manage']);
        $r->get('/stream/jobs', [CoreApi::class, 'stream'], ['api', 'perm:extraction.view']);
        $r->get('/progress', [CoreApi::class, 'progress'], ['api', 'perm:progress.view']);

        // desktop agent (signed requests)
        $r->post('/devices/pair', [AgentApi::class, 'pair'], ['throttle:pair,20,600']);
        $r->post('/devices/refresh', [AgentApi::class, 'refresh']);
        $r->post('/devices/heartbeat', [AgentApi::class, 'heartbeat'], ['device']);
        $r->get('/devices/status', [AgentApi::class, 'status'], ['device']);
        $r->post('/devices/commands/{id}/ack', [AgentApi::class, 'ack'], ['device']);
        $r->post('/agent/jobs/next', [AgentApi::class, 'next'], ['device']);
        $r->post('/agent/jobs/{id}/batch', [AgentApi::class, 'batch'], ['device']);
        $r->post('/agent/jobs/{id}/results', [AgentApi::class, 'results'], ['device']);
        $r->post('/agent/jobs/{id}/complete', [AgentApi::class, 'complete'], ['device']);
        $r->post('/agent/jobs/{id}/fail', [AgentApi::class, 'fail'], ['device']);
        $r->post('/agent/jobs/{id}/log', [AgentApi::class, 'log'], ['device']);
        $r->get('/agent/updates/latest', [AgentApi::class, 'latestUpdate'], ['device']);

        // VPS browser worker (signed requests, device type "vps")
        $r->post('/vps/jobs/next', [VpsApi::class, 'next'], ['device']);
        $r->get('/vps/config', [VpsApi::class, 'config'], ['device']);
        $r->post('/vps/jobs/{id}/progress', [VpsApi::class, 'progress'], ['device']);
        $r->post('/vps/jobs/{id}/screenshot', [VpsApi::class, 'screenshot'], ['device']);
        $r->post('/vps/jobs/{id}/complete', [VpsApi::class, 'complete'], ['device']);
        $r->post('/vps/jobs/{id}/fail', [VpsApi::class, 'fail'], ['device']);

        // Chrome extension (docs/EXTENSION_API.md)
        $r->post('/extension/auth/login', [ExtensionApi::class, 'login'], ['throttle:ext_login,30,300']);
        $r->post('/extension/auth/refresh', [ExtensionApi::class, 'refresh'], ['throttle:ext_refresh,60,300']);
        $r->get('/extension/version', [ExtensionApi::class, 'version'], ['throttle:ext_version,120,60']);
        $r->post('/extension/auth/logout', [ExtensionApi::class, 'logout'], ['extension']);
        $r->get('/extension/status', [ExtensionApi::class, 'status'], ['extension']);
        $r->post('/extension/jobs', [ExtensionApi::class, 'createJob'], ['extension']);
        $r->get('/extension/jobs', [ExtensionApi::class, 'jobs'], ['extension']);
        $r->get('/extension/jobs/{uuid}', [ExtensionApi::class, 'job'], ['extension']);
        $r->post('/extension/jobs/{uuid}/{action}', [ExtensionApi::class, 'action'], ['extension']);
        $r->post('/extension/logs', [ExtensionApi::class, 'logs'], ['extension']);
    });
};
