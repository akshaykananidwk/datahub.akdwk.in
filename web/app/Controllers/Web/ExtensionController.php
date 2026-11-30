<?php
declare(strict_types=1);

namespace App\Controllers\Web;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Core\Validator;
use App\Services\ExtensionService;

final class ExtensionController extends Controller
{
    /** Latest packaged ZIP shipped with the website (public/downloads). */
    public static function packageFile(): ?array
    {
        $files = glob(AKDH_ROOT . '/public/downloads/akdatahub-chrome-extension-*.zip') ?: [];
        usort($files, fn($a, $b) => version_compare(self::ver($b), self::ver($a)));
        if (!$files) {
            return null;
        }
        return ['path' => $files[0], 'name' => basename($files[0]), 'version' => self::ver($files[0]), 'size' => filesize($files[0]), 'sha256' => hash_file('sha256', $files[0])];
    }

    private static function ver(string $f): string
    {
        return preg_match('/-(\d+\.\d+\.\d+)\.zip$/', $f, $m) ? $m[1] : '0.0.0';
    }

    public function download(Request $req): Response
    {
        return $this->render('pages/extension_download', [
            'pkg' => self::packageFile(),
            'version' => ExtensionService::versionInfo(null),
            'mine' => DB::all('SELECT uuid, name, browser, browser_version, os, extension_version, status, last_seen_at, created_at FROM chrome_extension_devices WHERE user_id = ? AND deleted_at IS NULL ORDER BY last_seen_at DESC', [Auth::id()]),
        ], 'Chrome Extension');
    }

    public function zip(Request $req): Response
    {
        $pkg = self::packageFile();
        if (!$pkg) {
            throw new HttpException(404, 'not_found', 'The extension package has not been built on this server yet.');
        }
        Audit::log('extension.downloaded', 'extension_package', $pkg['version']);
        return Response::download($pkg['path'], $pkg['name'], 'application/zip');
    }

    public function admin(Request $req): Response
    {
        $t = Auth::tenantId();
        $since = date('Y-m-d H:i:s', time() - ExtensionService::ONLINE_WINDOW);
        return $this->render('pages/extensions_admin', [
            'stats' => ExtensionService::stats($t),
            'devices' => DB::all(
                'SELECT d.*, u.name user_name, u.email user_email, (d.status = "active" AND d.last_seen_at >= ?) online,
                        (SELECT COUNT(*) FROM chrome_extension_jobs x WHERE x.device_id = d.id) jobs
                 FROM chrome_extension_devices d JOIN users u ON u.id = d.user_id
                 WHERE d.tenant_id = ? AND d.deleted_at IS NULL ORDER BY d.last_seen_at DESC LIMIT 200',
                [$since, $t]
            ),
            'versions' => DB::all('SELECT * FROM chrome_extension_versions ORDER BY id DESC LIMIT 20'),
            'minVersion' => (string)Settings::get('extension.min_version', '1.0.0'),
            'logs' => DB::all('SELECT l.*, d.name device_name, u.name user_name FROM chrome_extension_logs l LEFT JOIN chrome_extension_devices d ON d.id = l.device_id LEFT JOIN users u ON u.id = l.user_id ORDER BY l.id DESC LIMIT 100'),
            'jobs' => DB::all('SELECT j.uuid, j.name, j.status, j.processed_records, j.total_records, j.created_at, d.name device_name, u.name user_name FROM chrome_extension_jobs x JOIN extraction_jobs j ON j.id = x.job_id JOIN chrome_extension_devices d ON d.id = x.device_id JOIN users u ON u.id = x.user_id WHERE j.tenant_id = ? AND j.deleted_at IS NULL ORDER BY j.id DESC LIMIT 25', [$t]),
            'pkg' => self::packageFile(),
        ], 'Chrome Extension Management');
    }

    public function saveVersion(Request $req): Response
    {
        return $this->form($req, function () use ($req) {
            if ($req->str('action') === 'min') {
                $d = Validator::validate($req->post, ['min_version' => 'required|regex:/^\d+\.\d+\.\d+$/']);
                Settings::set('extension.min_version', $d['min_version']);
                Audit::log('extension.min_version', 'setting', $d['min_version']);
                flash('success', 'Minimum supported extension version set to ' . $d['min_version'] . '. Older installations are asked to update.');
                return null;
            }
            $d = Validator::validate($req->post, ['version' => 'required|regex:/^\d+\.\d+\.\d+$/', 'release_notes' => 'max:5000', 'download_url' => 'max:500', 'sha256' => 'regex:/^[0-9a-f]{64}$/']);
            $url = $d['download_url'] ?: '/extension';
            if (!str_starts_with($url, '/') && !str_starts_with($url, 'https://')) {
                throw HttpException::validation(['download_url' => 'Use a site path (/extension) or an https:// URL.']);
            }
            DB::query('INSERT INTO chrome_extension_versions (version, release_notes, download_url, sha256, is_active, released_at, created_by) VALUES (?,?,?,?,1,NOW(),?) ON DUPLICATE KEY UPDATE release_notes = VALUES(release_notes), download_url = VALUES(download_url), sha256 = VALUES(sha256), is_active = 1', [$d['version'], $d['release_notes'], $url, $d['sha256'], Auth::id()]);
            Audit::log('extension.version_published', 'extension_version', $d['version']);
            flash('success', 'Extension version ' . $d['version'] . ' published. Installed extensions will show "Update available".');
            return null;
        }, '/extensions');
    }

    public function deviceAction(Request $req, string $uuid, string $action): Response
    {
        return $this->form($req, function () use ($uuid, $action) {
            $id = (int)DB::scalar('SELECT id FROM chrome_extension_devices WHERE uuid = ? AND tenant_id = ? AND deleted_at IS NULL', [$uuid, Auth::tenantId()]);
            if (!$id) {
                throw new HttpException(404, 'not_found', 'Installation not found');
            }
            match ($action) {
                'revoke' => ExtensionService::revoke($id, Auth::id()),
                'restore' => ExtensionService::restore($id, Auth::id()),
                'remove' => ExtensionService::remove($id, Auth::id()),
                default => throw new HttpException(404, 'not_found', 'Unknown action'),
            };
            flash('success', ['revoke' => 'Access revoked. The extension is signed out immediately.', 'restore' => 'Access restored. The user can sign in again.', 'remove' => 'Installation removed.'][$action]);
            return null;
        }, '/extensions');
    }
}
