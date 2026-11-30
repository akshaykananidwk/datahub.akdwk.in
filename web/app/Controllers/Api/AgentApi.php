<?php
declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\DB;
use App\Core\HttpException;
use App\Core\Middleware;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Services\DeviceAuth;
use App\Services\DeviceService;
use App\Services\JobService;

/** Desktop agent endpoints — docs/AGENT_PROTOCOL.md */
final class AgentApi
{
    private function device(): array
    {
        return Middleware::$device ?? throw new HttpException(401, 'unauthenticated', 'Device authentication required');
    }

    private function ownJob(string $id): int
    {
        $dev = $this->device();
        $job = DB::one('SELECT id, claimed_by_device_id FROM extraction_jobs WHERE id = ? AND deleted_at IS NULL', [(int)$id]);
        if (!$job) {
            throw new HttpException(404, 'not_found', 'Job not found');
        }
        if ((int)$job['claimed_by_device_id'] !== (int)$dev['id']) {
            throw new HttpException(409, 'not_claimed', 'This job is not claimed by this device.');
        }
        return (int)$job['id'];
    }

    public function pair(Request $req): Response
    {
        return Response::ok(DeviceService::pair($req->json(), $req->ip()), 201);
    }

    public function refresh(Request $req): Response
    {
        $device = DeviceAuth::authenticate($req, false);
        $rt = (string)($req->json()['refresh_token'] ?? '');
        if ($rt === '') {
            throw HttpException::validation(['refresh_token' => 'required']);
        }
        return Response::ok(DeviceService::refresh($device, $rt));
    }

    public function heartbeat(Request $req): Response
    {
        return Response::ok(DeviceService::heartbeat($this->device(), $req->json()));
    }

    public function status(Request $req): Response
    {
        $d = DB::one('SELECT uuid, name, status, agent_version, last_heartbeat_at, revoked_at FROM desktop_devices WHERE id = ?', [$this->device()['id']]);
        return Response::ok(['device_id' => $d['uuid'], 'name' => $d['name'], 'status' => $d['status'], 'agent_version' => $d['agent_version'], 'last_heartbeat_at' => $d['last_heartbeat_at'], 'revoked' => $d['revoked_at'] !== null]);
    }

    public function ack(Request $req, string $id): Response
    {
        $in = $req->json();
        DeviceService::ackCommand($this->device(), (int)$id, (string)($in['status'] ?? 'done'), isset($in['message']) ? (string)$in['message'] : null);
        return Response::ok(['acknowledged' => true]);
    }

    public function next(Request $req): Response
    {
        if (($this->device()['device_type'] ?? 'desktop') === 'vps') {
            throw new HttpException(403, 'wrong_device_type', 'VPS browser workers use /vps/jobs/next.');
        }
        $job = JobService::claimNext((int)$this->device()['id']);
        if (!$job) {
            return Response::ok(['job' => null]);
        }
        return Response::ok(['job' => [
            'id' => (int)$job['id'], 'uuid' => $job['uuid'], 'name' => $job['name'], 'mode' => $job['mode'], 'provider' => $job['provider'],
            'params' => array_diff_key($job['params'], ['job_id' => 1]), 'total' => (int)$job['total_records'],
            'batch_size' => (int)Settings::get('jobs.batch_size', 25),
        ]]);
    }

    public function batch(Request $req, string $id): Response
    {
        $jobId = $this->ownJob($id);
        return Response::ok(JobService::leaseBatch($jobId, (int)$this->device()['id'], (int)Settings::get('jobs.batch_size', 25)));
    }

    public function results(Request $req, string $id): Response
    {
        $jobId = $this->ownJob($id);
        $in = $req->json();
        $batch = (string)($in['batch_id'] ?? '');
        if ($batch === '' || !is_array($in['results'] ?? []) || !is_array($in['failed'] ?? [])) {
            throw HttpException::validation(['batch_id' => 'batch_id, results[] and failed[] are required']);
        }
        if (count($in['results'] ?? []) + count($in['failed'] ?? []) > 500) {
            throw HttpException::validation(['results' => 'Too many results in one submission']);
        }
        $res = JobService::submitResults($jobId, (int)$this->device()['id'], $batch, $in['results'] ?? [], $in['failed'] ?? []);
        if (isset($in['duration_ms']) && is_numeric($in['duration_ms'])) {
            JobService::log($jobId, 'debug', sprintf('Batch processed: %d accepted, %d failed in %d ms', $res['accepted'], $res['failed'], (int)$in['duration_ms']), [], (int)$this->device()['id']);
        }
        return Response::ok($res);
    }

    public function complete(Request $req, string $id): Response
    {
        return Response::ok(JobService::complete($this->ownJob($id), (int)$this->device()['id']));
    }

    public function fail(Request $req, string $id): Response
    {
        $jobId = $this->ownJob($id);
        return Response::ok(JobService::markFailed($jobId, 'Agent reported: ' . mb_substr((string)($req->json()['error'] ?? 'unknown error'), 0, 800), (int)$this->device()['id']));
    }

    public function log(Request $req, string $id): Response
    {
        $jobId = $this->ownJob($id);
        $in = $req->json();
        $level = in_array($in['level'] ?? '', ['info', 'warning', 'error'], true) ? $in['level'] : 'info';
        JobService::log($jobId, $level, '[agent] ' . mb_substr((string)($in['message'] ?? ''), 0, 900), [], (int)$this->device()['id']);
        return Response::ok(['logged' => true]);
    }

    public function latestUpdate(Request $req): Response
    {
        $current = (string)($req->query['current'] ?? $this->device()['agent_version'] ?? '0.0.0');
        $rel = DB::one('SELECT * FROM agent_releases WHERE is_active = 1 ORDER BY id DESC LIMIT 1');
        if (!$rel || !version_compare($rel['version'], $current, '>')) {
            return Response::ok(['available' => false]);
        }
        return Response::ok(['available' => true, 'version' => $rel['version'], 'download_url' => $rel['download_url'], 'sha256' => $rel['sha256'], 'signature' => $rel['signature'], 'notes' => $rel['notes']]);
    }
}
