<?php
declare(strict_types=1);

namespace App\Controllers\Web;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Uuid;
use App\Core\Validator;
use App\Services\Seeder;

final class CatalogController extends Controller
{
    public function categories(Request $req): Response
    {
        $t = Auth::tenantId();
        $cats = DB::all(
            'SELECT c.*, (SELECT COUNT(*) FROM business_records r WHERE r.category_id = c.id AND r.deleted_at IS NULL) records,
                    (SELECT COUNT(*) FROM mock_businesses m WHERE m.category_id = c.id) mock_records
             FROM categories c WHERE c.tenant_id = ? AND c.deleted_at IS NULL ORDER BY c.sort_order, c.name',
            [$t]
        );
        $subs = DB::all('SELECT s.* FROM subcategories s JOIN categories c ON c.id = s.category_id WHERE c.tenant_id = ? AND s.deleted_at IS NULL ORDER BY s.name', [$t]);
        $edit = $req->str('edit') !== '' ? DB::one('SELECT * FROM categories WHERE uuid = ? AND tenant_id = ?', [$req->str('edit'), $t]) : null;
        return $this->render('pages/categories', ['cats' => $cats, 'subs' => $subs, 'edit' => $edit], 'Categories');
    }

    public function saveCategory(Request $req): Response
    {
        return $this->form($req, function () use ($req) {
            $d = Validator::validate($req->post, ['name' => 'required|max:120', 'description' => 'max:500', 'icon' => 'max:60|regex:/^[a-z0-9-]+$/', 'search_keywords' => 'max:500', 'sort_order' => 'int', 'uuid' => 'uuid']);
            $t = Auth::tenantId();
            $slug = Seeder::slug($d['name']);
            $data = ['name' => $d['name'], 'slug' => $slug, 'description' => $d['description'], 'icon' => $d['icon'] ?: 'tag', 'search_keywords' => $d['search_keywords'], 'sort_order' => $d['sort_order'] ?? 100, 'is_active' => isset($req->post['is_active']) ? 1 : 0, 'updated_at' => now()];
            $dupe = DB::scalar('SELECT uuid FROM categories WHERE tenant_id = ? AND slug = ? AND deleted_at IS NULL', [$t, $slug]);
            if ($dupe && $dupe !== $d['uuid']) {
                throw HttpException::validation(['name' => 'A category with this name already exists.']);
            }
            if ($d['uuid']) {
                DB::update('categories', $data, 'uuid = :u AND tenant_id = :t', ['u' => $d['uuid'], 't' => $t]);
                DB::query('UPDATE business_records r JOIN categories c ON c.id = r.category_id SET r.category_name = c.name WHERE c.uuid = ?', [$d['uuid']]);
                Audit::log('category.updated', 'category', $d['uuid']);
                flash('success', 'Category updated.');
            } else {
                // a soft-deleted category with the same slug is revived instead of violating the unique key
                $old = DB::scalar('SELECT uuid FROM categories WHERE tenant_id = ? AND slug = ? AND deleted_at IS NOT NULL', [$t, $slug]);
                if ($old) {
                    DB::update('categories', $data + ['deleted_at' => null], 'uuid = :u', ['u' => $old]);
                } else {
                    DB::insert('categories', $data + ['uuid' => Uuid::v4(), 'tenant_id' => $t, 'is_default' => 0, 'created_at' => now()]);
                }
                Audit::log('category.created', 'category', $slug);
                flash('success', 'Category created.');
            }
            return Response::redirect('/categories');
        }, '/categories');
    }

    public function deleteCategory(Request $req, string $uuid): Response
    {
        return $this->form($req, function () use ($uuid) {
            $c = DB::one('SELECT * FROM categories WHERE uuid = ? AND tenant_id = ? AND deleted_at IS NULL', [$uuid, Auth::tenantId()]);
            if (!$c) {
                throw new HttpException(404, 'not_found', 'Category not found');
            }
            if (DB::scalar('SELECT COUNT(*) FROM extraction_jobs WHERE category_id = ? AND status IN ("queued","running","paused")', [$c['id']])) {
                throw new HttpException(409, 'in_use', 'This category is used by active jobs.');
            }
            DB::update('categories', ['deleted_at' => now(), 'is_active' => 0], 'id = :id', ['id' => $c['id']]);
            Audit::log('category.deleted', 'category', $uuid);
            flash('success', 'Category "' . $c['name'] . '" deleted. Existing records keep their category name.');
        }, '/categories');
    }

    public function saveSubcategory(Request $req, string $uuid): Response
    {
        return $this->form($req, function () use ($req, $uuid) {
            $c = DB::one('SELECT id FROM categories WHERE uuid = ? AND tenant_id = ? AND deleted_at IS NULL', [$uuid, Auth::tenantId()]);
            if (!$c) {
                throw new HttpException(404, 'not_found', 'Category not found');
            }
            $d = Validator::validate($req->post, ['name' => 'required|max:120']);
            $slug = Seeder::slug($d['name']);
            DB::query('INSERT INTO subcategories (uuid, category_id, name, slug, created_at) VALUES (?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE name = VALUES(name), deleted_at = NULL, updated_at = NOW()', [Uuid::v4(), $c['id'], $d['name'], $slug]);
            flash('success', 'Subcategory saved.');
        }, '/categories');
    }

    public function deleteSubcategory(Request $req, string $uuid): Response
    {
        return $this->form($req, function () use ($uuid) {
            DB::query('UPDATE subcategories s JOIN categories c ON c.id = s.category_id SET s.deleted_at = NOW() WHERE s.uuid = ? AND c.tenant_id = ?', [$uuid, Auth::tenantId()]);
            flash('success', 'Subcategory deleted.');
        }, '/categories');
    }

    public function locations(Request $req): Response
    {
        $t = Auth::tenantId();
        $q = $req->str('q', '', 80);
        $rows = DB::all('SELECT l.*, (SELECT COUNT(*) FROM mock_businesses m WHERE m.city = l.city) mock_records FROM locations l WHERE l.tenant_id = ? AND l.deleted_at IS NULL' . ($q !== '' ? ' AND (l.city LIKE ? OR l.state LIKE ? OR l.district LIKE ?)' : '') . ' ORDER BY l.state, l.city', $q !== '' ? [$t, DB::like($q), DB::like($q), DB::like($q)] : [$t]);
        $edit = $req->str('edit') !== '' ? DB::one('SELECT * FROM locations WHERE uuid = ? AND tenant_id = ?', [$req->str('edit'), $t]) : null;
        return $this->render('pages/locations', ['rows' => $rows, 'q' => $q, 'edit' => $edit], 'Locations');
    }

    public function saveLocation(Request $req): Response
    {
        return $this->form($req, function () use ($req) {
            $d = Validator::validate($req->post, ['country' => 'required|max:80', 'state' => 'required|max:80', 'district' => 'max:80', 'city' => 'required|max:80', 'postal_code' => 'max:12|regex:/^[A-Za-z0-9 -]+$/', 'latitude' => 'numeric|between:-90,90', 'longitude' => 'numeric|between:-180,180', 'uuid' => 'uuid']);
            $data = ['country' => $d['country'], 'state' => $d['state'], 'district' => $d['district'], 'city' => $d['city'], 'postal_code' => $d['postal_code'], 'latitude' => $d['latitude'], 'longitude' => $d['longitude'], 'is_active' => isset($req->post['is_active']) ? 1 : 0, 'updated_at' => now()];
            try {
                if ($d['uuid']) {
                    DB::update('locations', $data, 'uuid = :u AND tenant_id = :t', ['u' => $d['uuid'], 't' => Auth::tenantId()]);
                } else {
                    DB::insert('locations', $data + ['uuid' => Uuid::v4(), 'tenant_id' => Auth::tenantId(), 'created_at' => now()]);
                }
            } catch (\PDOException $e) {
                if (str_contains($e->getMessage(), 'Duplicate')) {
                    throw HttpException::validation(['city' => 'This location already exists.']);
                }
                throw $e;
            }
            Audit::log('location.saved', 'location', $d['city']);
            flash('success', 'Location saved.');
            return Response::redirect('/locations');
        }, '/locations');
    }

    public function deleteLocation(Request $req, string $uuid): Response
    {
        return $this->form($req, function () use ($uuid) {
            DB::query('DELETE FROM locations WHERE uuid = ? AND tenant_id = ?', [$uuid, Auth::tenantId()]);
            Audit::log('location.deleted', 'location', $uuid);
            flash('success', 'Location removed.');
        }, '/locations');
    }
}
