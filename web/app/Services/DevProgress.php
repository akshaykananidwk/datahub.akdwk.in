<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;

/**
 * Development progress tracking (Live Progress Dashboard). The task list and each
 * task's status/evidence come from database/seeds/dev_tasks.json, which is
 * maintained alongside the code and only marks a task "tested" when an automated
 * test or verification run backs it (see `evidence`). Admins can update statuses in-app.
 */
final class DevProgress
{
    public function file(): string
    {
        return AKDH_ROOT . '/database/seeds/dev_tasks.json';
    }

    /** Upsert tasks from the JSON file (statuses in the file win on version bump). */
    public function sync(): int
    {
        if (!is_file($this->file())) {
            return 0;
        }
        $data = json_decode((string)file_get_contents($this->file()), true) ?: [];
        $n = 0;
        foreach ($data['phases'] ?? [] as $ph) {
            foreach ($ph['tasks'] ?? [] as $t) {
                $existing = DB::one('SELECT id FROM dev_tasks WHERE phase_no = ? AND title = ?', [(int)$ph['no'], (string)$t['title']]);
                $row = [
                    'phase_no' => (int)$ph['no'], 'phase' => (string)$ph['name'], 'module' => (string)($t['module'] ?? $ph['name']),
                    'title' => (string)$t['title'], 'status' => (string)($t['status'] ?? 'pending'), 'estimate_hours' => (float)($t['hours'] ?? 1),
                    'evidence' => isset($t['evidence']) ? mb_substr((string)$t['evidence'], 0, 500) : null,
                    'completed_at' => in_array($t['status'] ?? '', ['done', 'tested'], true) ? ($t['completed'] ?? date('Y-m-d H:i:s')) : null,
                    'updated_at' => date('Y-m-d H:i:s'),
                ];
                if ($existing) {
                    DB::update('dev_tasks', $row, 'id = :id', ['id' => $existing['id']]);
                } else {
                    DB::insert('dev_tasks', $row);
                }
                $n++;
            }
        }
        return $n;
    }

    public function summary(): array
    {
        $tasks = DB::all('SELECT * FROM dev_tasks ORDER BY phase_no, id');
        $totalH = 0.0;
        $doneH = 0.0;
        $phases = [];
        foreach ($tasks as $t) {
            $h = (float)$t['estimate_hours'];
            $totalH += $h;
            $isDone = in_array($t['status'], ['done', 'tested'], true);
            if ($isDone) {
                $doneH += $h;
            }
            $p = &$phases[$t['phase_no']];
            $p['no'] = (int)$t['phase_no'];
            $p['name'] = $t['phase'];
            $p['tasks'][] = $t;
            $p['total'] = ($p['total'] ?? 0) + 1;
            $p['done'] = ($p['done'] ?? 0) + ($isDone ? 1 : 0);
            unset($p);
        }
        $remainingH = $totalH - $doneH;
        $current = DB::one('SELECT * FROM dev_tasks WHERE status = "in_progress" ORDER BY phase_no, id LIMIT 1');
        $velocity = 6.0; // assumed productive hours per working day for the estimate
        $days = (int)ceil($remainingH / $velocity);
        $date = new \DateTime('today');
        $added = 0;
        while ($added < $days) {
            $date->modify('+1 day');
            if ((int)$date->format('N') < 7) {
                $added++;
            }
        }
        return [
            'tasks' => $tasks,
            'phases' => array_values($phases),
            'total' => count($tasks),
            'completed' => count(array_filter($tasks, fn($t) => in_array($t['status'], ['done', 'tested'], true))),
            'tested' => count(array_filter($tasks, fn($t) => $t['status'] === 'tested')),
            'blocked' => array_values(array_filter($tasks, fn($t) => $t['status'] === 'blocked')),
            'percent' => $totalH > 0 ? round($doneH / $totalH * 100, 1) : 0,
            'remaining_hours' => round($remainingH, 1),
            'estimated_completion' => $remainingH > 0 ? $date->format('Y-m-d') : date('Y-m-d'),
            'current' => $current,
            'generated_at' => date('c'),
        ];
    }

    public function setStatus(int $id, string $status, ?string $evidence): void
    {
        if (!in_array($status, ['pending', 'in_progress', 'done', 'tested', 'blocked'], true)) {
            throw new \InvalidArgumentException('Invalid status');
        }
        DB::update('dev_tasks', ['status' => $status, 'evidence' => $evidence !== null ? mb_substr($evidence, 0, 500) : null, 'completed_at' => in_array($status, ['done', 'tested'], true) ? date('Y-m-d H:i:s') : null, 'updated_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $id]);
    }
}
