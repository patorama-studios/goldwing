<?php
namespace App\Services;

use App\Services\BaseUrlService;
use App\Services\EmailPreferencesTokenService;

class EmailService
{
    public static function send(string $to, string $subject, string $message, array $metadata = []): bool
    {
        $message = self::wrapIfNeeded($subject, $message);
        $message = self::appendFooter($message, $metadata);
        $message = self::normalizeMessage($message);
        $baseUrlError = BaseUrlService::validationError();
        if ($baseUrlError !== null) {
            ActivityLogger::log('system', null, null, 'email.base_url_invalid', [
                'recipient' => $to,
                'subject' => $subject,
                'error' => $baseUrlError,
            ]);
            self::log($to, $subject, $message, false, $metadata);
            return false;
        }
        $sender = self::resolveSender($metadata);
        $from = $sender['from_email'];
        $fromName = $sender['from_name'];
        $replyTo = $sender['reply_to'];
        if ($from === '') {
            ActivityLogger::log('system', null, null, 'email.invalid_sender', [
                'recipient' => $to,
                'subject' => $subject,
            ]);
            self::log($to, $subject, $message, false, $metadata);
            return false;
        }
        $provider = SettingsService::getGlobal('integrations.email_provider', 'php_mail');
        $sent = false;
        if ($provider === 'smtp') {
            $smtpConfig = [
                'host' => SettingsService::getGlobal('integrations.smtp_host', ''),
                'port' => (int) SettingsService::getGlobal('integrations.smtp_port', 587),
                'username' => SettingsService::getGlobal('integrations.smtp_user', ''),
                'password' => SettingsService::getGlobal('integrations.smtp_password', ''),
                'encryption' => SettingsService::getGlobal('integrations.smtp_encryption', 'tls'),
                'helo' => SettingsService::getGlobal('site.base_url', ''),
            ];
            $sent = SmtpMailer::send($smtpConfig, $from, $fromName, $to, $subject, $message, $replyTo);
            if (!$sent) {
                ActivityLogger::log('system', null, null, 'email.smtp_failed', [
                    'recipient' => $to,
                    'subject' => $subject,
                    'smtp_host' => $smtpConfig['host'],
                    'smtp_port' => $smtpConfig['port'],
                    'smtp_user' => $smtpConfig['username'],
                ]);
            }
        } elseif ($provider === 'resend') {
            $apiKey = SettingsService::getGlobal('integrations.resend_api_key', '');
            if ($apiKey !== '') {
                $payload = [
                    'from' => ($fromName !== '' ? $fromName . ' <' . $from . '>' : $from),
                    'to' => $to,
                    'subject' => $subject,
                    'html' => $message,
                ];
                if ($replyTo !== '') {
                    $payload['reply_to'] = $replyTo;
                }

                $ch = curl_init('https://api.resend.com/emails');
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => json_encode($payload),
                    CURLOPT_HTTPHEADER => [
                        'Authorization: Bearer ' . $apiKey,
                        'Content-Type: application/json',
                    ],
                    CURLOPT_TIMEOUT => 15,
                ]);
                $response = curl_exec($ch);
                $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);

                if ($statusCode >= 200 && $statusCode < 300) {
                    $sent = true;
                } else {
                    ActivityLogger::log('system', null, null, 'email.resend_error', [
                        'recipient' => $to,
                        'status' => $statusCode,
                        'response' => $response,
                    ]);
                }
            } else {
                ActivityLogger::log('system', null, null, 'email.resend_missing_key', [
                    'recipient' => $to,
                ]);
            }
        } else {
            // php_mail provider (default) — no fallback from other providers
            $headers = 'From: ' . $fromName . ' <' . $from . ">\r\n";
            if (!empty($replyTo)) {
                $headers .= 'Reply-To: ' . $replyTo . "\r\n";
            }
            $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
            $sent = mail($to, $subject, $message, $headers);
            if (!$sent) {
                ActivityLogger::log('system', null, null, 'email.php_mail_failed', [
                    'recipient' => $to,
                    'subject' => $subject,
                ]);
            }
        }
        self::log($to, $subject, $message, $sent, $metadata, [
            'from_name' => $fromName,
            'from_email' => $from,
            'reply_to' => $replyTo,
        ]);
        return $sent;
    }

    private static function wrapIfNeeded(string $subject, string $message): string
    {
        if (strpos($message, 'data-email-template="goldwing"') !== false) {
            return $message;
        }
        return self::wrapHtml($subject, $message);
    }

    public static function wrapHtml(string $subject, string $bodyHtml, string $eyebrow = 'Member Portal'): string
    {
        $siteName = (string) SettingsService::getGlobal('site.name', 'Australian Goldwing Association');
        $logoUrl = trim((string) SettingsService::getGlobal('site.logo_url', ''));
        if ($logoUrl === '') {
            $logoUrl = '/uploads/library/2023/good-logo-cropped.png';
        }
        $logoUrl = self::normalizeAssetUrl($logoUrl);
        $safeSiteName = htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');

        $logoHtml = $logoUrl !== ''
            ? '<img src="' . htmlspecialchars($logoUrl, ENT_QUOTES, 'UTF-8') . '" alt="' . $safeSiteName . '" width="120" style="display:block;margin:0 auto 16px;height:auto;">'
            : '<div style="font-size:20px;font-weight:bold;letter-spacing:0.02em;color:#9e9140;">' . $safeSiteName . '</div>';

        $supportEmail = 'webmaster@goldwing.org.au';
        $safeSupport  = htmlspecialchars($supportEmail, ENT_QUOTES, 'UTF-8');

        // ── Outer page ────────────────────────────────────────────────────────
        $html  = '<div data-email-template="goldwing" style="margin:0;padding:40px 20px;background:#e8e3d7;font-family:Arial,Helvetica,sans-serif;">';
        $html .= '<table width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;margin:0 auto;">';

        // Gold top bar
        $html .= '<tr><td style="background:#9e9140;height:6px;border-radius:8px 8px 0 0;font-size:0;line-height:0;">&nbsp;</td></tr>';

        // Main white card
        $html .= '<tr><td style="background:#ffffff;border-radius:0 0 12px 12px;overflow:hidden;box-shadow:0 4px 24px rgba(0,0,0,0.08);">';
        $html .= '<table width="100%" cellpadding="0" cellspacing="0" border="0">';

        // Logo header (cream)
        $html .= '<tr><td style="background:#f4f1e8;padding:32px 40px;text-align:center;border-bottom:1px solid #e8e3d7;">';
        $html .= $logoHtml;
        $html .= '<p style="margin:0;font-size:13px;color:#9e9140;font-weight:600;letter-spacing:0.08em;text-transform:uppercase;">' . htmlspecialchars($eyebrow, ENT_QUOTES, 'UTF-8') . '</p>';
        $html .= '</td></tr>';

        // Body content
        $html .= '<tr><td style="padding:40px;font-size:15px;line-height:1.6;color:#374151;">';
        $html .= $bodyHtml;
        $html .= '</td></tr>';

        // Footer (cream)
        $html .= '<tr><td style="background:#f4f1e8;border-top:1px solid #e8e3d7;padding:20px 40px;text-align:center;">';
        $html .= '<p style="margin:0 0 4px;font-size:13px;font-weight:600;color:#9e9140;">' . $safeSiteName . '</p>';
        $html .= '<p style="margin:0;font-size:12px;color:#9a9a94;">';
        $html .= '<a href="mailto:' . $safeSupport . '" style="color:#9a9a94;text-decoration:none;">' . $safeSupport . '</a>';
        $html .= ' &nbsp;&middot;&nbsp; ';
        $html .= '<a href="https://goldwing.org.au" style="color:#9a9a94;text-decoration:none;">goldwing.org.au</a>';
        $html .= '</p></td></tr>';

        $html .= '</table>';
        $html .= '</td></tr>';

        // Bottom spacing
        $html .= '<tr><td style="height:32px;"></td></tr>';
        $html .= '</table>';
        $html .= '</div>';

        return $html;
    }

    private static function normalizeAssetUrl(string $url): string
    {
        if ($url === '') {
            return '';
        }
        if (preg_match('/^https?:\\/\\//i', $url)) {
            return $url;
        }
        $baseUrl = BaseUrlService::configuredBaseUrl();
        if ($baseUrl === '') {
            return $url;
        }
        return rtrim($baseUrl, '/') . '/' . ltrim($url, '/');
    }

    private static function resolveSender(array $metadata): array
    {
        $fromName = trim((string) ($metadata['from_name'] ?? ''));
        if ($fromName === '') {
            $fromName = (string) SettingsService::getGlobal('notifications.from_name', 'Australian Goldwing Association');
        }
        $fromEmail = self::normalizeSenderEmail((string) ($metadata['from_email'] ?? ''));
        if ($fromEmail === '') {
            $fromEmail = self::normalizeSenderEmail((string) SettingsService::getGlobal('notifications.from_email', 'no-reply@goldwing.org.au'));
        }
        $replyTo = trim((string) ($metadata['reply_to'] ?? ''));
        if ($replyTo === '' || !filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
            $replyTo = trim((string) SettingsService::getGlobal('notifications.reply_to', ''));
        }
        if ($replyTo !== '' && !filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
            $replyTo = '';
        }
        return [
            'from_name' => $fromName,
            'from_email' => $fromEmail,
            'reply_to' => $replyTo,
        ];
    }

    private static function normalizeSenderEmail(string $value): string
    {
        $email = trim($value);
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return '';
        }
        if (!preg_match('/@([a-z0-9-]+\\.)*goldwing\\.org\\.au$/i', $email)) {
            return '';
        }
        return $email;
    }

    private static function normalizeMessage(string $message): string
    {
        $message = str_replace(["\r\n", "\r"], "\n", $message);
        $lines = explode("\n", $message);
        $wrapped = [];
        foreach ($lines as $line) {
            if (strlen($line) > 990) {
                $line = wordwrap($line, 990, "\n", true);
            }
            $wrapped[] = $line;
        }
        return str_replace("\n", "\r\n", implode("\n", $wrapped));
    }

    private static function appendFooter(string $message, array $metadata): string
    {
        $footer = self::renderFooter($metadata);
        if ($footer === '') {
            return $message;
        }
        return $message . $footer;
    }

    private static function renderFooter(array $metadata): string
    {
        $memberId = isset($metadata['member_id']) ? (int) $metadata['member_id'] : 0;
        $isMandatory = !empty($metadata['is_mandatory']);
        $links = [];
        if ($memberId > 0) {
            $prefsToken = EmailPreferencesTokenService::createToken($memberId, 'preferences');
            if ($prefsToken) {
                $links[] = '<a href="' . e(BaseUrlService::emailLink('/email_preferences.php?token=' . urlencode($prefsToken))) . '" style="color:#6b7280; text-decoration:none;">Update email preferences</a>';
            }
            if (!$isMandatory) {
                $unsubscribeToken = EmailPreferencesTokenService::createToken($memberId, 'unsubscribe');
                if ($unsubscribeToken) {
                    $links[] = '<a href="' . e(BaseUrlService::emailLink('/email_preferences.php?token=' . urlencode($unsubscribeToken) . '&action=unsubscribe')) . '" style="color:#6b7280; text-decoration:none;">Unsubscribe from all non-essential emails</a>';
                }
            }
        } else {
            $configured = BaseUrlService::configuredBaseUrl();
            if ($configured !== '') {
                $baseLink = rtrim($configured, '/') . '/member/index.php?page=settings#notifications';
                $links[] = '<a href="' . e($baseLink) . '" style="color:#6b7280; text-decoration:none;">Update email preferences</a>';
                if (!$isMandatory) {
                    $links[] = '<a href="' . e($baseLink) . '" style="color:#6b7280; text-decoration:none;">Unsubscribe from all non-essential emails</a>';
                }
            }
        }
        if (empty($links)) {
            return '';
        }
        $content = implode(' &bull; ', $links);
        return '<div style="font-size:12px; line-height:1.4; color:#9ca3af; padding-top:18px; text-align:center;">' . $content . '</div>';
    }

    private static function log(string $to, string $subject, string $message, bool $sent, array $metadata = [], array $sender = []): void
    {
        // Confidential emails (Member of the Year nominations) are logged as
        // "sent / not sent" only: no body, no context, no snapshot, so their
        // content can't be read anywhere on the site (e.g. a member's
        // activity timeline in the admin).
        if (!empty($metadata['confidential'])) {
            $message = '[confidential — content not stored]';
            unset($metadata['context']);
        }
        $pdo = Database::connection();
        $stmt = $pdo->prepare('INSERT INTO email_log (recipient, subject, body, sent, created_at) VALUES (:recipient, :subject, :body, :sent, NOW())');
        $stmt->execute([
            'recipient' => $to,
            'subject' => $subject,
            'body' => $message,
            'sent' => $sent ? 1 : 0,
        ]);

        $activityMemberId = self::resolveMemberId($metadata, $to);
        $activityMeta = [
            'recipient' => $to,
            'subject' => $subject,
            'sent' => $sent,
            'notification_key' => $metadata['notification_key'] ?? null,
            'category' => $metadata['category'] ?? null,
            'is_mandatory' => $metadata['is_mandatory'] ?? false,
            'admin_override' => $metadata['admin_override'] ?? false,
            'from_name' => $sender['from_name'] ?? null,
            'from_email' => $sender['from_email'] ?? null,
            'reply_to' => $sender['reply_to'] ?? null,
            'context' => $metadata['context'] ?? null,
            'resend_of' => $metadata['resend_of'] ?? null,
            'visibility' => $metadata['visibility'] ?? 'member',
            'confidential' => !empty($metadata['confidential']) ? true : null,
            'email_snapshot' => !empty($metadata['confidential']) ? null : [
                'subject' => $subject,
                'body' => $message,
                'from_name' => $sender['from_name'] ?? null,
                'from_email' => $sender['from_email'] ?? null,
                'reply_to' => $sender['reply_to'] ?? null,
            ],
        ];
        ActivityLogger::log('system', null, $activityMemberId, 'email.sent', array_filter($activityMeta, fn ($value) => $value !== null));
    }

    private static function resolveMemberId(array $metadata, string $recipient): ?int
    {
        if (!empty($metadata['member_id'])) {
            return (int) $metadata['member_id'];
        }
        if (!empty($metadata['user_id'])) {
            $pdo = Database::connection();
            $stmt = $pdo->prepare('SELECT member_id FROM users WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => (int) $metadata['user_id']]);
            $row = $stmt->fetch();
            if (!empty($row['member_id'])) {
                return (int) $row['member_id'];
            }
        }
        $email = trim($recipient);
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        $pdo = Database::connection();
        $stmt = $pdo->prepare('SELECT member_id FROM users WHERE email = :email LIMIT 1');
        $stmt->execute(['email' => $email]);
        $row = $stmt->fetch();
        if (!empty($row['member_id'])) {
            return (int) $row['member_id'];
        }
        $stmt = $pdo->prepare('SELECT id FROM members WHERE email = :email LIMIT 1');
        $stmt->execute(['email' => $email]);
        $row = $stmt->fetch();
        return !empty($row['id']) ? (int) $row['id'] : null;
    }
}
