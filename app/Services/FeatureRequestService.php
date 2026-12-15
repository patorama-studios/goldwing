<?php
namespace App\Services;

use PDO;

/**
 * Feature requests from admins: "please add / change this on the site".
 *
 * Sent from Admin → System → Feature Requests or through the AI Connector's
 * suggest_feature tool. Each request is stored with who asked, written to
 * the audit trail (activity_log, so it shows in the Audit Hub), and emailed
 * to ONE configured address (feature_requests.notify_email) through the
 * notification catalog entry "admin_feature_request". Members are never
 * emailed: the send uses an exact-recipient override.
 */
class FeatureRequestService
{
    public const STATUSES = [
        'new' => 'New',
        'planned' => 'Planned',
        'in_progress' => 'In progress',
        'done' => 'Done',
        'declined' => 'Declined',
    ];
    public const SOURCES = ['admin' => 'Admin area', 'mcp' => 'AI Connector'];
    public const PERMISSION_SUBMIT = 'admin.feature_requests.submit';
    public const PERMISSION_MANAGE = 'admin.feature_requests.manage';
    public const NOTIFY_SETTING = 'feature_requests.notify_email';
    public const NOTIFICATION_KEY = 'admin_feature_request';
    public const DAILY_LIMIT_PER_PERSON = 20;
    public const MAX_TITLE = 200;
    public const MAX_DETAILS = 5000;

    public static function tableReady(): bool
    {
        try {
            Database::connection()->query('SELECT 1 FROM feature_requests LIMIT 0');
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function notifyEmail(): string
    {
        $email = trim((string) SettingsService::getGlobal(self::NOTIFY_SETTING, ''));
        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
    }

    /**
     * Save a request, record it in the audit trail and notify the configured
     * address.
     *
     * @param array{id:int|string, name?:string, email?:string} $user the person asking
     * @return array{request: array, notified: bool, notify_note: string}
     * @throws \InvalidArgumentException with a message fit to show the person
     */
    public static function submit(array $user, string $title, string $details, string $source, array $extra = []): array
    {
        $title = trim(preg_replace('/\s+/u', ' ', $title) ?? '');
        $details = trim(str_replace("\r\n", "\n", $details));
        if (!isset(self::SOURCES[$source])) {
            throw new \InvalidArgumentException('Unknown source.');
        }
        if (mb_strlen($title) < 3) {
            throw new \InvalidArgumentException('Give the request a short title (at least 3 characters).');
        }
        if (mb_strlen($title) > self::MAX_TITLE) {
            throw new \InvalidArgumentException('The title is too long (max ' . self::MAX_TITLE . ' characters). Put the rest in the details.');
        }
        if (mb_strlen($details) < 10) {
            throw new \InvalidArgumentException('Describe what you need in the details (at least 10 characters).');
        }
        if (mb_strlen($details) > self::MAX_DETAILS) {
            throw new \InvalidArgumentException('The details are too long (max ' . self::MAX_DETAILS . ' characters).');
        }
        $userId = (int) ($user['id'] ?? 0);
        if ($userId <= 0) {
            throw new \InvalidArgumentException('Sign in first.');
        }
        $pdo = Database::connection();
        $u = $pdo->prepare('SELECT name, email FROM users WHERE id = :id');
        $u->execute(['id' => $userId]);
        $row = $u->fetch(PDO::FETCH_ASSOC) ?: [];
        $name = trim((string) ($row['name'] ?? $user['name'] ?? ''));
        $email = trim((string) ($row['email'] ?? $user['email'] ?? ''));

        $recent = $pdo->prepare('SELECT COUNT(*) FROM feature_requests WHERE user_id = :u AND created_at >= :since');
        $recent->execute(['u' => $userId, 'since' => date('Y-m-d H:i:s', time() - 86400)]);
        if ((int) $recent->fetchColumn() >= self::DAILY_LIMIT_PER_PERSON) {
            throw new \InvalidArgumentException('You have sent ' . self::DAILY_LIMIT_PER_PERSON . ' requests in the last 24 hours. Try again tomorrow, or add to an existing request.');
        }

        $now = date('Y-m-d H:i:s');
        $pdo->prepare('INSERT INTO feature_requests (user_id, requester_name, requester_email, title, details, source, status, created_at, updated_at)
            VALUES (:u, :n, :e, :t, :d, :s, :st, :c, :c2)')
            ->execute(['u' => $userId, 'n' => $name, 'e' => $email, 't' => $title, 'd' => $details, 's' => $source, 'st' => 'new', 'c' => $now, 'c2' => $now]);
        $id = (int) $pdo->lastInsertId();

        ActivityLogger::log('admin', $userId, null, 'feature_request.submitted', [
            'target_type' => 'feature_request',
            'target_id' => $id,
            'title' => $title,
            'source' => $source,
            'client' => $extra['client'] ?? null,
        ]);

        [$notified, $note] = self::notify($id);
        return ['request' => self::find($id), 'notified' => $notified, 'notify_note' => $note];
    }

    /**
     * Email the configured address about one request. Never a member: the
     * catalog's recipient settings are bypassed with an exact recipient.
     *
     * @return array{0: bool, 1: string} [sent, note]
     */
    public static function notify(int $id): array
    {
        $req = self::find($id);
        if (!$req) {
            return [false, 'Request not found.'];
        }
        $to = self::notifyEmail();
        if ($to === '') {
            ActivityLogger::log('system', null, null, 'feature_request.notify_skipped', [
                'target_type' => 'feature_request', 'target_id' => $id, 'reason' => 'no notify address set',
            ]);
            return [false, 'No notification address is set, so nobody was emailed. It is listed under Admin → System → Feature Requests.'];
        }
        $context = [
            'request_id' => (string) $id,
            'request_title' => NotificationService::escape((string) $req['title']),
            'request_details' => nl2br(NotificationService::escape((string) $req['details'])),
            'requester_name' => NotificationService::escape((string) $req['requester_name']),
            'requester_email' => NotificationService::escape((string) $req['requester_email']),
            'request_source' => NotificationService::escape(self::SOURCES[$req['source']] ?? (string) $req['source']),
            'request_link' => NotificationService::escape(self::adminLink($id)),
        ];
        $sent = false;
        try {
            $sent = NotificationService::dispatch(self::NOTIFICATION_KEY, $context, [
                'recipients' => [$to],
                'visibility' => 'admin',
            ]);
        } catch (\Throwable $e) {
            error_log('[FeatureRequest] notify failed: ' . $e->getMessage());
        }
        if ($sent) {
            Database::connection()->prepare('UPDATE feature_requests SET notified_at = :n WHERE id = :id')
                ->execute(['n' => date('Y-m-d H:i:s'), 'id' => $id]);
        }
        ActivityLogger::log('system', null, null, $sent ? 'feature_request.notified' : 'feature_request.notify_failed', [
            'target_type' => 'feature_request', 'target_id' => $id, 'recipient' => $to,
        ]);
        return [$sent, $sent ? 'The webmaster has been emailed.' : 'Saved, but the email could not be sent (the notification may be switched off). It is listed under Admin → System → Feature Requests.'];
    }

    public static function adminLink(int $id): string
    {
        $path = '/admin/feature-requests/?id=' . $id . '#request-' . $id;
        try {
            $link = BaseUrlService::emailLink($path);
            if ($link !== '') {
                return $link;
            }
        } catch (\Throwable $e) {
        }
        return $path;
    }

    public static function find(int $id): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM feature_requests WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** Newest first. $status: one of STATUSES, 'open' (not done/declined) or '' for all. */
    public static function list(string $status = '', int $limit = 100, int $offset = 0): array
    {
        $where = '';
        $params = [];
        if ($status === 'open') {
            $where = "WHERE status NOT IN ('done', 'declined')";
        } elseif ($status !== '' && isset(self::STATUSES[$status])) {
            $where = 'WHERE status = :s';
            $params['s'] = $status;
        }
        $limit = max(1, min(200, $limit));
        $offset = max(0, $offset);
        $stmt = Database::connection()->prepare("SELECT * FROM feature_requests {$where} ORDER BY created_at DESC, id DESC LIMIT {$limit} OFFSET {$offset}");
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function counts(): array
    {
        $out = array_fill_keys(array_keys(self::STATUSES), 0);
        if (!self::tableReady()) {
            return $out;
        }
        foreach (Database::connection()->query('SELECT status, COUNT(*) AS n FROM feature_requests GROUP BY status')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[$r['status']] = (int) $r['n'];
        }
        return $out;
    }

    /**
     * Change status and/or the response shown to the requester. Logged with
     * before/after.
     */
    public static function update(int $id, int $actorId, ?string $status, ?string $response): array
    {
        $before = self::find($id);
        if (!$before) {
            throw new \InvalidArgumentException('No feature request with that number.');
        }
        $sets = [];
        $params = ['id' => $id];
        if ($status !== null && $status !== $before['status']) {
            if (!isset(self::STATUSES[$status])) {
                throw new \InvalidArgumentException('Status must be one of: ' . implode(', ', array_keys(self::STATUSES)) . '.');
            }
            $sets[] = 'status = :st';
            $sets[] = 'status_changed_by = :by';
            $sets[] = 'status_changed_at = :at';
            $params += ['st' => $status, 'by' => $actorId, 'at' => date('Y-m-d H:i:s')];
        }
        if ($response !== null) {
            $response = trim($response);
            if (mb_strlen($response) > self::MAX_DETAILS) {
                throw new \InvalidArgumentException('The response is too long.');
            }
            if ($response !== (string) ($before['response'] ?? '')) {
                $sets[] = 'response = :r';
                $params['r'] = $response === '' ? null : $response;
            }
        }
        if (!$sets) {
            return $before;
        }
        $sets[] = 'updated_at = :u';
        $params['u'] = date('Y-m-d H:i:s');
        Database::connection()->prepare('UPDATE feature_requests SET ' . implode(', ', $sets) . ' WHERE id = :id')->execute($params);
        $after = self::find($id);
        ActivityLogger::log('admin', $actorId, null, 'feature_request.updated', [
            'target_type' => 'feature_request',
            'target_id' => $id,
            'before' => ['status' => $before['status'], 'response' => $before['response']],
            'after' => ['status' => $after['status'], 'response' => $after['response']],
        ]);
        return $after;
    }
}
