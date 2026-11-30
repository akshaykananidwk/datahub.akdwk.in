<?php
declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\HttpException;
use App\Core\Middleware;
use App\Core\Request;
use App\Core\Response;
use App\Services\VpsService;

/** VPS browser worker endpoints — docs/VPS_PROTOCOL.md (signed device requests, type "vps" only). */
final class VpsApi
{
    private function vps(): array
    {
        $d = Middleware::$device ?? throw new HttpException(401, 'unauthenticated', 'Device authentication required');
        VpsService::requireVps($d);
        return $d;
    }

    public function next(Request $req): Response
    {
        $in = $req->json();
        $job = VpsService::claimNext($this->vps(), is_array($in['active_job_ids'] ?? null) ? array_slice($in['active_job_ids'], 0, 10) : []);
        return Response::ok(['job' => $job]);
    }

    public function progress(Request $req, string $id): Response
    {
        return Response::ok(VpsService::progress($this->vps(), (int)$id, $req->json()));
    }

    public function screenshot(Request $req, string $id): Response
    {
        return Response::ok(VpsService::screenshot($this->vps(), (int)$id, $req->json()), 201);
    }

    public function complete(Request $req, string $id): Response
    {
        return Response::ok(VpsService::complete($this->vps(), (int)$id, $req->json()));
    }

    public function fail(Request $req, string $id): Response
    {
        return Response::ok(VpsService::fail($this->vps(), (int)$id, $req->json()));
    }

    public function config(Request $req): Response
    {
        $this->vps();
        return Response::ok(['config' => VpsService::config()]);
    }
}
