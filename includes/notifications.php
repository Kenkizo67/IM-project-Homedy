<?php
declare(strict_types=1);

/** Adds an in-app notification (the bell). Never throws: a failure must not break the page. */
function notify_user(int $userId, string $message, ?string $link = null): void
{
    try {
        db()->prepare('INSERT INTO notifications (user_id, message, link, is_read, created_at) VALUES (?, ?, ?, 0, ?)')
            ->execute([$userId, mb_substr($message, 0, 255), $link, now_sql()]);
    } catch (Throwable $e) {
        error_log('notify_user: ' . $e->getMessage());
    }
}

/** Same, addressed by worker_id. */
function notify_worker_user(PDO $pdo, int $workerId, string $message, ?string $link = null): void
{
    try {
        $s = $pdo->prepare('SELECT user_id FROM workers WHERE worker_id = ?');
        $s->execute([$workerId]);
        $uid = (int) $s->fetchColumn();
        if ($uid > 0) {
            notify_user($uid, $message, $link);
        }
    } catch (Throwable $e) {
        error_log('notify_worker_user: ' . $e->getMessage());
    }
}

function unread_notifications(int $userId): int
{
    try {
        $s = db()->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
        $s->execute([$userId]);
        return (int) $s->fetchColumn();
    } catch (Throwable $e) {
        return 0;   // e.g. the table has not been created yet
    }
}
