<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;

final class Notifier
{
    /** user_id null = broadcast to all users. */
    public static function send(?int $userId, string $type, string $title, ?string $message = null, ?string $link = null): void
    {
        DB::insert('notifications', ['user_id' => $userId, 'type' => $type, 'title' => mb_substr($title, 0, 160), 'message' => $message ? mb_substr($message, 0, 1000) : null, 'link' => $link, 'created_at' => date('Y-m-d H:i:s')]);
    }

    public static function jobFinished(int $jobId): void
    {
        $j = DB::one('SELECT uuid, name, status, processed_records, failed_records, total_records, created_by, error_message FROM extraction_jobs WHERE id = ?', [$jobId]);
        if (!$j) {
            return;
        }
        $type = match ($j['status']) { 'completed' => 'success', 'failed' => 'error', default => 'warning' };
        $msg = $j['status'] === 'failed'
            ? (string)$j['error_message']
            : sprintf('%d of %d records processed, %d failed.', $j['processed_records'], $j['total_records'], $j['failed_records']);
        self::send($j['created_by'] ? (int)$j['created_by'] : null, $type, 'Job ' . $j['status'] . ': ' . $j['name'], $msg, '/jobs/' . $j['uuid']);
    }

    public static function unreadCount(int $userId): int
    {
        return (int)DB::scalar(
            'SELECT COUNT(*) FROM notifications n LEFT JOIN notification_reads r ON r.notification_id = n.id AND r.user_id = ?
             WHERE (n.user_id = ? OR n.user_id IS NULL) AND n.read_at IS NULL AND r.notification_id IS NULL',
            [$userId, $userId]
        );
    }

    public static function forUser(int $userId, int $limit = 50, int $offset = 0): array
    {
        return DB::all(
            'SELECT n.*, (n.read_at IS NOT NULL OR r.notification_id IS NOT NULL) AS is_read FROM notifications n
             LEFT JOIN notification_reads r ON r.notification_id = n.id AND r.user_id = ?
             WHERE n.user_id = ? OR n.user_id IS NULL ORDER BY n.id DESC LIMIT ? OFFSET ?',
            [$userId, $userId, $limit, $offset]
        );
    }

    public static function markRead(int $userId, ?int $id = null): void
    {
        $ids = $id ? [$id] : DB::column('SELECT id FROM notifications WHERE user_id = ? OR user_id IS NULL', [$userId]);
        foreach ($ids as $nid) {
            $n = DB::one('SELECT user_id FROM notifications WHERE id = ?', [$nid]);
            if (!$n) {
                continue;
            }
            if ($n['user_id'] === null) {
                DB::query('INSERT IGNORE INTO notification_reads (notification_id, user_id, read_at) VALUES (?,?,NOW())', [$nid, $userId]);
            } elseif ((int)$n['user_id'] === $userId) {
                DB::query('UPDATE notifications SET read_at = COALESCE(read_at, NOW()) WHERE id = ?', [$nid]);
            }
        }
    }
}
