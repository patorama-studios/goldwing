<?php
namespace App\Services;

use DateTimeImmutable;
use PDO;

class MembershipOrderService
{
    private static array $orderColumnCache = [];

    private static function hasOrderColumn(PDO $pdo, string $column): bool
    {
        if (array_key_exists($column, self::$orderColumnCache)) {
            return self::$orderColumnCache[$column];
        }

        try {
            $stmt = $pdo->query("SHOW COLUMNS FROM orders LIKE " . $pdo->quote($column));
            self::$orderColumnCache[$column] = (bool) $stmt->fetchColumn();
        } catch (\Throwable $e) {
            self::$orderColumnCache[$column] = false;
        }

        return self::$orderColumnCache[$column];
    }

    public static function createMembershipOrder(int $memberId, int $membershipPeriodId, float $amount, array $options = []): ?array
    {
        $pdo = Database::connection();
        $channelCode = (string) ($options['channel_code'] ?? 'primary');
        $channel = PaymentSettingsService::getChannelByCode($channelCode);
        $channelId = (int) ($options['channel_id'] ?? ($channel['id'] ?? 0));
        if ($channelId <= 0) {
            return null;
        }

        $currency = (string) ($options['currency'] ?? 'AUD');
        $paymentMethod = self::normalizePaymentMethod((string) ($options['payment_method'] ?? ''));
        $paymentStatus = self::normalizePaymentStatus((string) ($options['payment_status'] ?? 'pending'));
        $fulfillmentStatus = self::normalizeFulfillmentStatus((string) ($options['fulfillment_status'] ?? 'pending'));
        $status = self::mapOrderStatus($paymentStatus);

        $orderNumber = (string) ($options['order_number'] ?? '');
        if (self::hasOrderColumn($pdo, 'order_number')) {
            if ($orderNumber === '') {
                $orderNumber = self::nextOrderNumber($options['actor_user_id'] ?? null);
            }
            if ($orderNumber === '') {
                return null;
            }
        }

        $userId = isset($options['user_id']) ? (int) $options['user_id'] : self::lookupMemberUserId($pdo, $memberId);
        if ($userId <= 0) {
            $userId = null;
        }

        $adminNotes = self::sanitizeNotes($options['admin_notes'] ?? null);
        $internalNotes = self::sanitizeNotes($options['internal_notes'] ?? null);

        $columns = [
            'order_number' => $orderNumber,
            'user_id' => $userId,
            'member_id' => $memberId,
            'status' => $status,
            'payment_status' => $paymentStatus,
            'fulfillment_status' => $fulfillmentStatus,
            'order_type' => 'membership',
            'membership_period_id' => $membershipPeriodId > 0 ? $membershipPeriodId : null,
            'payment_method' => $paymentMethod !== '' ? $paymentMethod : null,
            'currency' => $currency,
            'subtotal' => $amount,
            'tax_total' => 0,
            'shipping_total' => 0,
            'total' => $amount,
            'channel_id' => $channelId,
            'shipping_required' => 0,
            'shipping_address_json' => null,
            'admin_notes' => $adminNotes,
            'internal_notes' => $internalNotes,
            'stripe_payment_intent_id' => $options['stripe_payment_intent_id'] ?? null,
            'stripe_invoice_id' => $options['stripe_invoice_id'] ?? null,
        ];
        $insertColumns = [];
        $placeholders = [];
        $params = [];
        foreach ($columns as $column => $value) {
            if (!self::hasOrderColumn($pdo, $column)) {
                continue;
            }
            $insertColumns[] = $column;
            $placeholders[] = ':' . $column;
            $params[$column] = $value;
        }
        if (self::hasOrderColumn($pdo, 'created_at')) {
            $insertColumns[] = 'created_at';
            $placeholders[] = 'NOW()';
        }
        $stmt = $pdo->prepare('INSERT INTO orders (' . implode(', ', $insertColumns) . ') VALUES (' . implode(', ', $placeholders) . ')');
        $stmt->execute($params);
        $orderId = (int) $pdo->lastInsertId();
        if ($orderId <= 0) {
            return null;
        }

        $items = $options['items'] ?? [];
        if (!$items) {
            $items = [
                [
                    'product_id' => $options['product_id'] ?? null,
                    'name' => self::defaultItemName($options),
                    'quantity' => 1,
                    'unit_price' => $amount,
                    'is_physical' => 0,
                ],
            ];
        }
        OrderService::insertItems($orderId, $items);

        return [
            'id' => $orderId,
            'order_number' => $orderNumber,
            'member_id' => $memberId,
            'membership_period_id' => $membershipPeriodId,
            'payment_status' => $paymentStatus,
            'fulfillment_status' => $fulfillmentStatus,
            'total' => $amount,
            'currency' => $currency,
        ];
    }

    public static function activateMembershipForOrder(array $order, array $metadata = []): bool
    {
        $memberId = (int) ($order['member_id'] ?? 0);
        if ($memberId <= 0) {
            $memberId = isset($metadata['member_id']) ? (int) $metadata['member_id'] : 0;
        }

        $periodId = (int) ($order['membership_period_id'] ?? 0);
        if ($periodId <= 0) {
            $periodId = isset($metadata['period_id']) ? (int) $metadata['period_id'] : 0;
        }

        if ($memberId <= 0) {
            return false;
        }

        $pdo = Database::connection();

        // No period on the order — an admin "Request payment" top-up, or an
        // order whose period link never landed. This used to return false, so a
        // member whose card HAD been charged was left with no renewal date at
        // all. Mint the period from the term on the order instead and let the
        // expiry maths below fill the date in.
        if ($periodId <= 0) {
            $periodId = self::createPeriodForOrphanOrder($pdo, $memberId, $order);
        }
        if ($periodId <= 0) {
            return false;
        }

        $stmt = $pdo->prepare('SELECT * FROM membership_periods WHERE id = :id AND member_id = :member_id LIMIT 1');
        $stmt->execute(['id' => $periodId, 'member_id' => $memberId]);
        $period = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$period) {
            return false;
        }

        $term = strtoupper((string) ($period['term'] ?? '1Y'));
        // Prevent Stripe webhook delays from pushing start dates into the next pro-rata bucket
        $baseDate = !empty($order['created_at']) ? $order['created_at'] : 'today';
        $today = new DateTimeImmutable($baseDate);
        $startDate = $today->format('Y-m-d');
        $endDate = null;

        // Duration comes from the period's term, resolved against the pricing
        // config so a configured "3 Years" (or any custom period) always
        // advances the date by its real length. null => LIFE (no expiry).
        $months = MembershipService::termToMonths($term);
        if ($months !== null) {
            // Existing future-dated active coverage to extend from.
            $stmt = $pdo->prepare('SELECT end_date FROM membership_periods WHERE member_id = :member_id AND status = "ACTIVE" AND end_date IS NOT NULL ORDER BY end_date DESC LIMIT 1');
            $stmt->execute(['member_id' => $memberId]);
            $activeEnd = $stmt->fetchColumn();
            $activeEndDate = $activeEnd ? new DateTimeImmutable((string) $activeEnd) : null;

            // Any prior (non-pending) membership period means this purchase is a
            // renewal, not a brand-new pro-rata join.
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM membership_periods WHERE member_id = :member_id AND id <> :id AND status <> "PENDING_PAYMENT"');
            $stmt->execute(['member_id' => $memberId, 'id' => $periodId]);
            $isRenewal = ((int) $stmt->fetchColumn()) > 0;

            // Migrated/legacy members have NO period-history rows, so the count
            // above misclassified their renewals as brand-new pro-rata joins and
            // shorted them by up to a year (July 2026: 1Y renewals expiring
            // 31/07/2026, 3Y renewals 31/07/2028). An established member — any
            // status other than a not-yet-approved PENDING applicant — renewing
            // through this path is always a renewal, period history or not.
            //
            // A membership applicant is the exception: they joined through the
            // application form, so with no paid period behind them this is
            // their first, pro-rata year — whatever members.status reads. Admins
            // routinely flip an applicant to Active (or edit their renewal date)
            // before pressing Approve; reading that status as "renewal" ran the
            // lapsed-renewal maths and gave a 1Y join an extra year (Dec 2026,
            // member #1725: 31 Jul 2028 instead of 31 Jul 2027). The approval
            // flow also says so explicitly via $metadata['new_join'].
            if (!$isRenewal) {
                $isApplicant = !empty($metadata['new_join']);
                if (!$isApplicant) {
                    $stmt = $pdo->prepare('SELECT COUNT(*) FROM membership_applications WHERE member_id = :member_id');
                    $stmt->execute(['member_id' => $memberId]);
                    $isApplicant = ((int) $stmt->fetchColumn()) > 0;
                }
                if (!$isApplicant) {
                    $stmt = $pdo->prepare('SELECT status FROM members WHERE id = :id LIMIT 1');
                    $stmt->execute(['id' => $memberId]);
                    $memberStatus = strtoupper(trim((string) ($stmt->fetchColumn() ?: '')));
                    $isRenewal = $memberStatus !== '' && $memberStatus !== 'PENDING';
                }
            }

            if ($activeEndDate && $activeEndDate >= $today) {
                // Active renewal: stack the full term on top of existing cover.
                $startDate = $activeEndDate->modify('+1 day')->format('Y-m-d');
                $endDate = $activeEndDate->modify("+{$months} months")->format('Y-m-d');
            } elseif ($isRenewal) {
                // Lapsed / expired renewal: full term from the renewal anchor,
                // active immediately. Inside the post-year-end grace window the
                // anchor is the 31 Jul that just passed (an August payer is
                // renewing the year that just started, not buying a year
                // ahead); past it, the coming year end (never short).
                $endDate = MembershipService::lapsedRenewalAnchor($startDate)->modify("+{$months} months")->format('Y-m-d');
            } else {
                // Brand-new join: rest of the current membership year plus any
                // whole years beyond the first (the joining-window price already
                // accounts for the partial first year). From the rollover date
                // (default 1 June) the first year is the NEXT membership year.
                $extraMonths = max(0, $months - 12);
                $endDate = MembershipService::newJoinYearEnd($startDate)->modify("+{$extraMonths} months")->format('Y-m-d');
            }
        }

        $paymentReference = (string) ($metadata['payment_reference'] ?? '');
        if ($paymentReference === '') {
            $paymentReference = (string) ($order['stripe_payment_intent_id'] ?? '');
        }
        if ($paymentReference === '') {
            $paymentReference = (string) ($order['order_number'] ?? '');
        }
        $paymentReference = $paymentReference !== '' ? $paymentReference : null;

        $stmt = $pdo->prepare('UPDATE membership_periods SET status = "ACTIVE", start_date = :start_date, end_date = :end_date, payment_id = :payment_id, paid_at = NOW() WHERE id = :id');
        $stmt->execute([
            'start_date' => $startDate,
            'end_date' => $endDate,
            'payment_id' => $paymentReference,
            'id' => $periodId,
        ]);

        $stmt = $pdo->prepare('UPDATE members SET status = "ACTIVE", updated_at = NOW() WHERE id = :id');
        $stmt->execute(['id' => $memberId]);

        $orderSets = ['status = "paid"', 'paid_at = COALESCE(paid_at, NOW())', 'updated_at = NOW()'];
        if (self::hasOrderColumn($pdo, 'payment_status')) $orderSets[] = 'payment_status = "accepted"';
        if (self::hasOrderColumn($pdo, 'fulfillment_status')) $orderSets[] = 'fulfillment_status = "active"';
        $stmt = $pdo->prepare('UPDATE orders SET ' . implode(', ', $orderSets) . ' WHERE id = :id');
        $stmt->execute(['id' => (int) ($order['id'] ?? 0)]);

        ActivityLogger::log('system', null, $memberId, 'membership.activated', [
            'order_id' => $order['id'] ?? null,
            'order_number' => $order['order_number'] ?? null,
            'period_id' => $periodId,
        ]);

        return true;
    }

    /**
     * Mint a membership period for a paid membership order that has none, so
     * activation can calculate and store the renewal date. Returns 0 where a
     * period must NOT be created here: a not-yet-approved applicant (the
     * application-approval flow owns their period, and the committee's decision
     * comes first), a life member (no expiry to set), or an order that doesn't
     * read as a membership purchase.
     */
    private static function createPeriodForOrphanOrder(PDO $pdo, int $memberId, array $order): int
    {
        $orderId = (int) ($order['id'] ?? 0);

        $stmt = $pdo->prepare('SELECT * FROM members WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $memberId]);
        $member = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$member || MemberRepository::isLifeMember($member)) {
            return 0;
        }
        if (strtoupper(trim((string) ($member['status'] ?? ''))) === 'PENDING') {
            return 0;
        }

        $term = self::termFromOrderItems($pdo, $orderId);
        if ($term === null) {
            return 0;
        }

        $periodId = MembershipService::createMembershipPeriod($memberId, $term, date('Y-m-d'));
        if ($periodId > 0 && $orderId > 0) {
            $pdo->prepare('UPDATE orders SET membership_period_id = :period_id, updated_at = NOW() WHERE id = :id')
                ->execute(['period_id' => $periodId, 'id' => $orderId]);
        }
        return $periodId;
    }

    /**
     * Best-effort term for an order that carries no period, read off its line
     * items. Defaults to 1Y — the shortest term, so a wrong guess never
     * over-credits someone.
     *
     * Returns null when the order doesn't read as a membership purchase at all.
     * The admin "Request payment" box is free text, so a one-off charge (say a
     * postage top-up) can land on a membership-typed order; minting a period
     * for that would silently extend the member's cover by a year.
     */
    private static function termFromOrderItems(PDO $pdo, int $orderId): ?string
    {
        if ($orderId <= 0) {
            return null;
        }
        $stmt = $pdo->prepare('SELECT name FROM order_items WHERE order_id = :id');
        $stmt->execute(['id' => $orderId]);
        $names = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
        if (!preg_match('/MEMBERSHIP|RENEW|JOIN/', strtoupper(implode(' ', $names)))) {
            return null;
        }

        // A period key sitting in the item name ("Full membership 3Y",
        // "Associate membership JOIN_P_3Y") is authoritative — termToMonths
        // resolves those, pricing-config period ids included.
        foreach ($names as $name) {
            foreach (preg_split('/\s+/', strtoupper(trim((string) $name))) as $token) {
                if (preg_match('/^(\d+[YM]|JOIN[A-Z0-9_]*|(?:ONE|TWO|THREE)_[A-Z_]+)$/', $token)) {
                    return MembershipService::canonicalTerm($token);
                }
            }
        }

        // Otherwise read the duration out of the prose, e.g. the free-text
        // description on an admin payment request ("3-year membership renewal").
        $text = strtoupper(implode(' ', $names));
        if (preg_match('/(\d+)\s*-?\s*MONTH/', $text, $m)) {
            return max(1, (int) $m[1]) . 'M';
        }
        if (preg_match('/(\d+)\s*-?\s*YEAR/', $text, $m)) {
            return max(1, (int) $m[1]) . 'Y';
        }
        return '1Y';
    }

    public static function markOrderRejected(int $orderId, ?string $reason = null): void
    {
        self::updateOrderStatusWithNote(
            $orderId,
            'UPDATE orders SET status = "cancelled", payment_status = "rejected", updated_at = NOW()',
            $reason
        );
    }

    public static function markOrderFailed(int $orderId, ?string $reason = null): void
    {
        self::updateOrderStatusWithNote(
            $orderId,
            'UPDATE orders SET status = "cancelled", payment_status = "failed", updated_at = NOW()',
            $reason
        );
    }

    public static function markOrderRefunded(array $order, ?string $reason = null): void
    {
        $orderId = (int) ($order['id'] ?? 0);
        if ($orderId <= 0) {
            return;
        }
        self::updateOrderStatusWithNote(
            $orderId,
            'UPDATE orders SET status = "refunded", payment_status = "refunded", fulfillment_status = "expired", refunded_at = NOW(), updated_at = NOW()',
            $reason
        );

        $periodId = (int) ($order['membership_period_id'] ?? 0);
        $memberId = (int) ($order['member_id'] ?? 0);
        if ($periodId > 0 && $memberId > 0) {
            $pdo = Database::connection();
            $stmt = $pdo->prepare('UPDATE membership_periods SET status = "LAPSED" WHERE id = :id');
            $stmt->execute(['id' => $periodId]);
        }
    }

    /**
     * Apply a status-change UPDATE to an order, optionally appending an
     * internal_notes line. Splits the old inline CASE-with-:note-four-times
     * SQL — native PDO prepares can't bind the same placeholder twice and
     * was throwing HY093 "Invalid parameter number".
     */
    private static function updateOrderStatusWithNote(int $orderId, string $baseSetClause, ?string $reason): void
    {
        $pdo = Database::connection();
        $internal = self::sanitizeNotes($reason);
        if ($internal === null || $internal === '') {
            $stmt = $pdo->prepare($baseSetClause . ' WHERE id = :id');
            $stmt->execute(['id' => $orderId]);
            return;
        }
        // The CASE handles "first note" vs "append to existing" without
        // reusing a named placeholder.
        $sql = $baseSetClause . ', internal_notes = CASE WHEN internal_notes IS NULL OR internal_notes = "" THEN :note_first ELSE CONCAT(internal_notes, "\n", :note_append) END WHERE id = :id';
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            'note_first' => $internal,
            'note_append' => $internal,
            'id' => $orderId,
        ]);
    }

    public static function nextOrderNumber(?int $actorUserId = null): string
    {
        $pdo = Database::connection();
        $year = (int) (new DateTimeImmutable('now'))->format('Y');
        $prefix = (string) SettingsService::getGlobal('membership.order_prefix', 'M');
        $prefix = $prefix !== '' ? strtoupper($prefix) : 'M';

        $pdo->beginTransaction();
        try {
            $counterRow = self::getSettingForUpdate($pdo, 'membership', 'order_counter');
            $yearRow = self::getSettingForUpdate($pdo, 'membership', 'order_counter_year');

            $counter = (int) self::decodeSettingValue($counterRow['value_json'] ?? null);
            $counterYear = (int) self::decodeSettingValue($yearRow['value_json'] ?? null);

            if ($counterYear !== $year) {
                $counterYear = $year;
                $counter = 0;
            }
            $counter++;

            self::writeSetting($pdo, $counterRow, 'membership', 'order_counter', $counter, $actorUserId);
            self::writeSetting($pdo, $yearRow, 'membership', 'order_counter_year', $counterYear, $actorUserId);

            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            return '';
        }

        return sprintf('%s-%04d-%06d', $prefix, $year, $counter);
    }

    private static function lookupMemberUserId(PDO $pdo, int $memberId): int
    {
        $stmt = $pdo->prepare('SELECT user_id FROM members WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $memberId]);
        return (int) $stmt->fetchColumn();
    }

    private static function defaultItemName(array $options): string
    {
        $name = trim((string) ($options['item_name'] ?? ''));
        if ($name !== '') {
            return $name;
        }
        $term = strtoupper(trim((string) ($options['term'] ?? '')));
        if ($term !== '') {
            return 'Membership ' . $term;
        }
        return 'Membership';
    }

    private static function normalizePaymentMethod(string $method): string
    {
        $method = strtolower(trim($method));
        if ($method === '') {
            return '';
        }
        $map = [
            'card' => 'stripe',
            'stripe' => 'stripe',
            'bank transfer' => 'bank_transfer',
            'bank_transfer' => 'bank_transfer',
            'manual' => 'manual',
            'cash' => 'cash',
            'complimentary' => 'complimentary',
            'life member' => 'complimentary',
        ];
        return $map[$method] ?? $method;
    }

    private static function normalizePaymentStatus(string $status): string
    {
        $status = strtolower(trim($status));
        $allowed = ['pending', 'accepted', 'rejected', 'failed', 'refunded'];
        return in_array($status, $allowed, true) ? $status : 'pending';
    }

    private static function normalizeFulfillmentStatus(string $status): string
    {
        $status = strtolower(trim($status));
        $allowed = ['pending', 'active', 'expired'];
        return in_array($status, $allowed, true) ? $status : 'pending';
    }

    private static function mapOrderStatus(string $paymentStatus): string
    {
        return match ($paymentStatus) {
            'accepted' => 'paid',
            'refunded' => 'refunded',
            'rejected', 'failed' => 'cancelled',
            default => 'pending',
        };
    }

    private static function sanitizeNotes($value): ?string
    {
        if ($value === null) {
            return null;
        }
        $note = trim((string) $value);
        return $note === '' ? null : $note;
    }

    private static function getSettingForUpdate(PDO $pdo, string $category, string $key): ?array
    {
        $stmt = $pdo->prepare('SELECT id, value_json FROM settings_global WHERE category = :category AND key_name = :key LIMIT 1 FOR UPDATE');
        $stmt->execute(['category' => $category, 'key' => $key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return $row;
        }
        return null;
    }

    private static function writeSetting(PDO $pdo, ?array $row, string $category, string $key, $value, ?int $actorUserId): void
    {
        $encoded = json_encode($value, JSON_UNESCAPED_SLASHES);
        if ($row && isset($row['id'])) {
            $stmt = $pdo->prepare('UPDATE settings_global SET value_json = :value_json, updated_by_user_id = :user_id, updated_at = NOW() WHERE id = :id');
            $stmt->execute([
                'value_json' => $encoded,
                'user_id' => $actorUserId,
                'id' => (int) $row['id'],
            ]);
            return;
        }
        $stmt = $pdo->prepare('INSERT INTO settings_global (category, key_name, value_json, updated_by_user_id, updated_at) VALUES (:category, :key_name, :value_json, :user_id, NOW()) ON DUPLICATE KEY UPDATE value_json = VALUES(value_json), updated_by_user_id = VALUES(updated_by_user_id), updated_at = NOW()');
        $stmt->execute([
            'category' => $category,
            'key_name' => $key,
            'value_json' => $encoded,
            'user_id' => $actorUserId,
        ]);
    }

    private static function decodeSettingValue(?string $valueJson)
    {
        if ($valueJson === null || $valueJson === '') {
            return null;
        }
        $decoded = json_decode($valueJson, true);
        return $decoded;
    }
}
