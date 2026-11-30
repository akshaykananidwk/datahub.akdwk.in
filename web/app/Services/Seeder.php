<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Uuid;

/** Idempotent base data seeding (roles, permissions, categories, locations, settings). */
final class Seeder
{
    public const PERMISSIONS = [
        'Dashboard' => ['dashboard.view' => 'View dashboard', 'analytics.view' => 'View analytics', 'progress.view' => 'View development progress'],
        'Extraction' => ['extraction.view' => 'View extraction jobs', 'extraction.create' => 'Create extraction jobs', 'extraction.manage' => 'Pause/resume/cancel/retry jobs', 'mock.manage' => 'Manage Mock Data Engine'],
        'Data' => ['data.view' => 'View business records', 'data.delete' => 'Delete business records', 'data.export' => 'Export records', 'exports.view' => 'View export history'],
        'Catalog' => ['categories.manage' => 'Manage categories', 'locations.manage' => 'Manage locations'],
        'Devices' => ['devices.view' => 'View desktop agents', 'devices.manage' => 'Pair/revoke/command desktop agents', 'extension.manage' => 'Manage Chrome extension installations', 'vps.view' => 'View VPS browsers and browser jobs', 'vps.manage' => 'Run browser jobs and control VPS workers'],
        'System' => ['api.manage' => 'Manage API settings', 'updates.manage' => 'Manage updates', 'backups.manage' => 'Manage backups', 'logs.view' => 'View system logs', 'settings.manage' => 'Manage system settings', 'notifications.view' => 'View notifications', 'docs.view' => 'View documentation'],
        'Access' => ['users.manage' => 'Manage users', 'roles.manage' => 'Manage roles & permissions'],
    ];

    public const ROLES = [
        'super_admin' => ['Super Admin', 'Full unrestricted access', '*'],
        'admin' => ['Administrator', 'Manage the platform except roles', ['!roles.manage']],
        'operator' => ['Operator', 'Run extractions and work with data', ['dashboard.view', 'analytics.view', 'progress.view', 'extraction.view', 'extraction.create', 'extraction.manage', 'data.view', 'data.export', 'exports.view', 'devices.view', 'vps.view', 'notifications.view', 'docs.view']],
        'viewer' => ['Viewer', 'Read-only access', ['dashboard.view', 'analytics.view', 'progress.view', 'extraction.view', 'data.view', 'exports.view', 'devices.view', 'vps.view', 'notifications.view', 'docs.view']],
    ];

    public const CATEGORIES = [
        ['Hotels', 'building', 'hotel,resort,lodge,stay'], ['Restaurants', 'cup-hot', 'restaurant,food,dining,cafe'],
        ['Hospitals', 'hospital', 'hospital,medical,healthcare'], ['Clinics', 'heart-pulse', 'clinic,doctor,dental'],
        ['Schools', 'backpack', 'school,education,academy'], ['Colleges', 'mortarboard', 'college,institute,university'],
        ['Computer Shops', 'pc-display', 'computer,laptop,pc,it'], ['Mobile Shops', 'phone', 'mobile,smartphone,phone'],
        ['Electronics Stores', 'cpu', 'electronics,appliances'], ['Real Estate', 'house', 'real estate,property,realtor,broker'],
        ['Automobile Dealers', 'car-front', 'car dealer,showroom,automobile'], ['Automobile Service Centers', 'tools', 'garage,car service,workshop'],
        ['CCTV Dealers', 'camera-video', 'cctv,security camera,surveillance'], ['Hardware Shops', 'hammer', 'hardware,tools,sanitary'],
        ['Supermarkets', 'cart', 'supermarket,grocery,mart'], ['Shopping Malls', 'bag', 'mall,shopping centre'],
        ['Travel Agencies', 'airplane', 'travel,tours,tour operator'], ['Digital Marketing Agencies', 'megaphone', 'digital marketing,seo,advertising'],
        ['Banks', 'bank', 'bank,atm,finance'], ['Other Businesses', 'briefcase', 'business,services'],
    ];

    /** [city, district, state, postal, lat, lng] */
    public const LOCATIONS = [
        ['Ahmedabad', 'Ahmedabad', 'Gujarat', '380001', 23.0225, 72.5714], ['Surat', 'Surat', 'Gujarat', '395003', 21.1702, 72.8311],
        ['Rajkot', 'Rajkot', 'Gujarat', '360001', 22.3039, 70.8022], ['Vadodara', 'Vadodara', 'Gujarat', '390001', 22.3072, 73.1812],
        ['Jamnagar', 'Jamnagar', 'Gujarat', '361001', 22.4707, 70.0577], ['Dwarka', 'Devbhumi Dwarka', 'Gujarat', '361335', 22.2394, 68.9678],
        ['Bhavnagar', 'Bhavnagar', 'Gujarat', '364001', 21.7645, 72.1519], ['Gandhinagar', 'Gandhinagar', 'Gujarat', '382010', 23.2156, 72.6369],
        ['Junagadh', 'Junagadh', 'Gujarat', '362001', 21.5222, 70.4579], ['Mumbai', 'Mumbai', 'Maharashtra', '400001', 19.0760, 72.8777],
        ['Pune', 'Pune', 'Maharashtra', '411001', 18.5204, 73.8567], ['Nagpur', 'Nagpur', 'Maharashtra', '440001', 21.1458, 79.0882],
        ['Delhi', 'New Delhi', 'Delhi', '110001', 28.6139, 77.2090], ['Bengaluru', 'Bengaluru Urban', 'Karnataka', '560001', 12.9716, 77.5946],
        ['Chennai', 'Chennai', 'Tamil Nadu', '600001', 13.0827, 80.2707], ['Hyderabad', 'Hyderabad', 'Telangana', '500001', 17.3850, 78.4867],
        ['Kolkata', 'Kolkata', 'West Bengal', '700001', 22.5726, 88.3639], ['Jaipur', 'Jaipur', 'Rajasthan', '302001', 26.9124, 75.7873],
        ['Udaipur', 'Udaipur', 'Rajasthan', '313001', 24.5854, 73.7125], ['Lucknow', 'Lucknow', 'Uttar Pradesh', '226001', 26.8467, 80.9462],
        ['Indore', 'Indore', 'Madhya Pradesh', '452001', 22.7196, 75.8577], ['Bhopal', 'Bhopal', 'Madhya Pradesh', '462001', 23.2599, 77.4126],
        ['Kochi', 'Ernakulam', 'Kerala', '682001', 9.9312, 76.2673], ['Chandigarh', 'Chandigarh', 'Chandigarh', '160017', 30.7333, 76.7794],
        ['Goa', 'North Goa', 'Goa', '403001', 15.4909, 73.8278],
    ];

    public const SCHEDULED = [
        ['device_status_sweep', 'device_status_sweep', 30],
        ['release_stale_jobs', 'release_stale_jobs', 60],
        ['cleanup_expired_exports', 'cleanup_expired_exports', 3600],
        ['prune_telemetry', 'prune_telemetry', 3600],
        ['scheduled_backup', 'scheduled_backup', 86400],
        ['prune_screenshots', 'prune_screenshots', 3600],
    ];

    public function run(): void
    {
        $now = date('Y-m-d H:i:s');
        if (!DB::scalar('SELECT COUNT(*) FROM tenants')) {
            DB::insert('tenants', ['id' => 1, 'uuid' => Uuid::v4(), 'name' => 'AK DataHub', 'slug' => 'default', 'created_at' => $now]);
        }
        foreach (self::PERMISSIONS as $group => $perms) {
            foreach ($perms as $slug => $name) {
                DB::query('INSERT IGNORE INTO permissions (slug, name, group_name) VALUES (?,?,?)', [$slug, $name, $group]);
            }
        }
        $allPerms = DB::all('SELECT id, slug FROM permissions');
        foreach (self::ROLES as $slug => [$name, $desc, $grant]) {
            DB::query('INSERT IGNORE INTO roles (slug, name, description, is_system, created_at) VALUES (?,?,?,1,?)', [$slug, $name, $desc, $now]);
            $roleId = (int)DB::scalar('SELECT id FROM roles WHERE slug = ?', [$slug]);
            if (DB::scalar('SELECT COUNT(*) FROM role_permissions WHERE role_id = ?', [$roleId])) {
                continue; // never clobber admin customisations
            }
            foreach ($allPerms as $p) {
                $ok = $grant === '*'
                    || (is_array($grant) && in_array($p['slug'], $grant, true))
                    || (is_array($grant) && isset($grant[0]) && str_starts_with($grant[0], '!') && !in_array('!' . $p['slug'], $grant, true));
                if ($ok) {
                    DB::query('INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES (?,?)', [$roleId, $p['id']]);
                }
            }
        }
        foreach (self::CATEGORIES as $i => [$name, $icon, $kw]) {
            DB::query(
                'INSERT IGNORE INTO categories (uuid, tenant_id, name, slug, icon, search_keywords, is_default, is_active, sort_order, created_at) VALUES (?,1,?,?,?,?,1,1,?,?)',
                [Uuid::v4(), $name, self::slug($name), $icon, $kw, $i + 1, $now]
            );
        }
        foreach (self::LOCATIONS as [$city, $district, $state, $pin, $lat, $lng]) {
            DB::query(
                'INSERT IGNORE INTO locations (uuid, tenant_id, country, state, district, city, postal_code, latitude, longitude, created_at) VALUES (?,1,"India",?,?,?,?,?,?,?)',
                [Uuid::v4(), $state, $district, $city, $pin, $lat, $lng, $now]
            );
        }
        $defaults = [
            'app.name' => 'AK DataHub', 'app.tagline' => 'Extract. Organize. Analyze.', 'app.mode' => 'testing',
            'maintenance_mode' => '0', 'export.expiry_hours' => '24', 'export.sync_threshold' => '2000',
            'jobs.batch_size' => '25', 'jobs.max_limit' => '5000', 'devices.heartbeat_interval' => '30',
            'devices.offline_after' => '90', 'jobs.stale_after' => '300', 'backup.retention' => '10', 'backup.encrypt' => '1',
            'backup.scheduled_enabled' => '0', 'security.session_lifetime' => '7200',
        ];
        foreach ($defaults as $k => $v) {
            DB::query('INSERT IGNORE INTO system_settings (setting_key, setting_value, updated_at) VALUES (?,?,?)', [$k, $v, $now]);
        }
        DB::query('INSERT IGNORE INTO api_configurations (provider, name, is_enabled, settings, created_at) VALUES ("mock", "Mock Data Engine (Testing Mode)", 1, ?, ?)', [json_encode(['note' => 'No credentials required']), $now]);
        DB::query('INSERT IGNORE INTO api_configurations (provider, name, is_enabled, settings, created_at) VALUES ("google_places", "Google Places API (Live Mode)", 0, ?, ?)', [json_encode(['endpoint' => 'https://places.googleapis.com/v1/places:searchText', 'language' => 'en', 'region' => 'IN']), $now]);
        if (!DB::scalar('SELECT COUNT(*) FROM update_configurations')) {
            DB::insert('update_configurations', ['repo_url' => 'https://github.com/akshaykananidwk/datahub.akdwk.in', 'repo_owner' => 'akshaykananidwk', 'repo_name' => 'datahub.akdwk.in', 'branch' => 'main', 'current_version' => app_version(), 'updated_at' => $now]);
        }
        // Trust the committed release-signing PUBLIC key (written by tools/setup-signing-keys.sh).
        $pkFile = AKDH_ROOT . '/database/seeds/release_signing_public_key.txt';
        $pk = is_file($pkFile) ? trim((string)file_get_contents($pkFile)) : '';
        if ($pk !== '' && strlen((string)base64_decode($pk, true)) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            DB::query('UPDATE update_configurations SET public_key = ? WHERE public_key IS NULL OR public_key = ""', [$pk]);
        }
        foreach (self::SCHEDULED as [$name, $handler, $interval]) {
            DB::query('INSERT IGNORE INTO scheduled_jobs (name, handler, interval_seconds, is_enabled, next_run_at) VALUES (?,?,?,?,?)', [$name, $handler, $interval, $name === 'scheduled_backup' ? 0 : 1, $now]);
        }
        (new DevProgress())->sync();
    }

    public static function slug(string $s): string
    {
        $s = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', $s) ?? '', '-'));
        return $s !== '' ? $s : 'item-' . bin2hex(random_bytes(3));
    }
}
