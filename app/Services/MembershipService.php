<?php
namespace App\Services;

use DateTimeImmutable;
use PDO;

class MembershipService
{
    /**
     * End of the first membership year for a BRAND-NEW join starting $startDate:
     * 31 Jul of the current membership year, or a year later when the join
     * rollover window (default from 1 June) is active. Renewals never use this.
     */
    public static function newJoinYearEnd(string $startDate): DateTimeImmutable
    {
        $end = new DateTimeImmutable(self::calculateExpiry($startDate, 1));
        try {
            if (MembershipPricingService::joinRolloverActive(new DateTimeImmutable($startDate))) {
                $end = $end->modify('+1 year');
            }
        } catch (\Throwable $e) {
            // Pricing config unavailable (e.g. CLI without DB) — plain year end.
        }
        return $end;
    }

    /**
     * Expiry for a brand-new join of $months whole months, rollover-aware.
     * Mirrors the paid new-join path in
     * MembershipOrderService::activateMembershipForOrder() so a manual admin
     * add lands on the SAME date a paid join would. During the late-year
     * join-rollover window (Jun/Jul) this is a year later than the plain
     * calculateExpiry() anchor — which is exactly why manual 3-year adds were
     * reading a year short (a "3 year" pick showing a 2-year span).
     */
    public static function newJoinExpiry(string $startDate, int $months): string
    {
        $extraMonths = max(0, $months - 12);
        return self::newJoinYearEnd($startDate)->modify("+{$extraMonths} months")->format('Y-m-d');
    }

    /**
     * The 31 Jul a lapsed/expired renewal's term runs from, given the payment
     * date. Within the renewal grace window after year end (default 3 months,
     * so through 31 Oct) the member is renewing the year that JUST started —
     * anchor on the 31 Jul that just passed, so a 1Y renewal paid 3 Aug 2026
     * ends 31 Jul 2027, not 2028. Past the window, the full term runs from
     * the coming year end instead (never short).
     */
    public static function lapsedRenewalAnchor(string $paidDate): DateTimeImmutable
    {
        $paid = new DateTimeImmutable($paidDate);
        $comingYearEnd = new DateTimeImmutable(self::calculateExpiry($paidDate, 1));
        $prevYearEnd = $comingYearEnd->modify('-1 year');
        try {
            $graceMonths = MembershipPricingService::renewalGraceMonths();
        } catch (\Throwable $e) {
            $graceMonths = 0; // Pricing config unavailable (e.g. CLI without DB).
        }
        if ($graceMonths > 0 && $paid <= $prevYearEnd->modify("+{$graceMonths} months")) {
            return $prevYearEnd;
        }
        return $comingYearEnd;
    }

    public static function calculateExpiry(string $startDate, int $termYears): string
    {
        $start = new DateTimeImmutable($startDate);
        $year = (int) $start->format('Y');
        $month = (int) $start->format('n');

        if ($month >= 8) {
            $year += 1;
        }
        $expiryYear = $year + ($termYears - 1);
        return sprintf('%04d-07-31', $expiryYear);
    }

    /**
     * Resolve any term / pricing-period key to a whole number of months, so a
     * configured renewal-period duration always carries through to the stored
     * membership dates. Understands: 'NNM' (months), 'NY'/bare 'N' (years),
     * legacy word keys (ONE_YEAR/THREE_YEARS/...), and pricing-config renewal
     * period ids — including the JOIN_<id> / JOIN_PLUS_<id> option keys
     * produced by MembershipPricingService::getJoinOptions().
     *
     * Returns null for LIFE (no expiry). Falls back to 12 months only when
     * nothing else resolves, so a stray value never silently becomes zero.
     */
    public static function termToMonths(string $term): ?int
    {
        $t = strtoupper(trim($term));
        if ($t === '') {
            return 12;
        }
        if ($t === 'LIFE') {
            return null;
        }
        if (preg_match('/^(\d+)\s*M$/', $t, $m)) {
            return max(1, (int) $m[1]);
        }
        if (preg_match('/^(\d+)\s*Y$/', $t, $m)) {
            return max(1, (int) $m[1]) * 12;
        }
        if (ctype_digit($t)) {
            return max(1, (int) $t); // bare month count, e.g. "36"
        }

        $legacy = [
            'ONE_THIRD' => 4, 'TWO_THIRDS' => 8, 'ONE_YEAR' => 12,
            'TWO_YEARS' => 24, 'TWO_ONE_THIRDS' => 28, 'TWO_TWO_THIRDS' => 32,
            'THREE_YEARS' => 36,
        ];
        if (isset($legacy[$t])) {
            return $legacy[$t];
        }

        // Pricing-config renewal-period id, possibly wrapped in a join key.
        // JOIN_<id> = buy that period as a new joiner (joining-window pricing
        // bakes in the partial first year). JOIN_PLUS_<id> = pro-rata rest of
        // year + the period on top, so add the implicit first year back.
        $pid = $t;
        $plus = 0;
        if ($pid === 'JOIN_ONLY') {
            return 12; // pro-rata "rest of the current year" bucket
        }
        if (str_starts_with($pid, 'JOIN_PLUS_')) {
            $pid = substr($pid, strlen('JOIN_PLUS_'));
            $plus = 12;
        } elseif (str_starts_with($pid, 'JOIN_')) {
            $pid = substr($pid, strlen('JOIN_'));
        }
        try {
            foreach (MembershipPricingService::getRenewalPeriods(false) as $period) {
                if (strtoupper((string) ($period['id'] ?? '')) === $pid) {
                    return max(1, (int) $period['duration_months']) + $plus;
                }
            }
        } catch (\Throwable $e) {
            // Pricing config unavailable (e.g. CLI without DB) — fall through.
        }
        return 12;
    }

    /**
     * Canonical string stored in membership_periods.term. Whole years render
     * as 'NY' (so existing '1Y'/'2Y'/'3Y' comparisons keep working), other
     * durations as 'NNM', LIFE as 'LIFE'.
     */
    public static function canonicalTerm(string $term): string
    {
        $months = self::termToMonths($term);
        if ($months === null) {
            return 'LIFE';
        }
        return $months % 12 === 0 ? ((int) ($months / 12)) . 'Y' : $months . 'M';
    }

    public static function displayMembershipNumber(int $base, int $suffix): string
    {
        $fullFormat = (string) SettingsService::getGlobal('membership.member_number_format_full', '{base}');
        $associateFormat = (string) SettingsService::getGlobal('membership.member_number_format_associate', '{base}.{suffix}');
        $basePadding = (int) SettingsService::getGlobal('membership.member_number_base_padding', 0);
        $suffixPadding = (int) SettingsService::getGlobal('membership.member_number_suffix_padding', 0);
        $template = $suffix > 0 ? $associateFormat : $fullFormat;
        $formatted = self::formatMemberNumberFromTemplate($template, $base, $suffix, $basePadding, $suffixPadding);
        if ($formatted !== '') {
            return $formatted;
        }
        return $suffix === 0 ? (string) $base : $base . '.' . $suffix;
    }

    public static function parseMemberNumberString(string $value): ?array
    {
        $normalized = trim($value);
        if ($normalized === '') {
            return null;
        }

        $fullFormat = (string) SettingsService::getGlobal('membership.member_number_format_full', '{base}');
        $associateFormat = (string) SettingsService::getGlobal('membership.member_number_format_associate', '{base}.{suffix}');

        $patterns = array_filter([
            self::buildMemberNumberRegex($associateFormat),
            self::buildMemberNumberRegex($fullFormat),
        ]);

        foreach ($patterns as $pattern) {
            if (!preg_match($pattern, $normalized, $matches)) {
                continue;
            }
            $base = isset($matches['base']) ? (int) $matches['base'] : 0;
            $suffix = isset($matches['suffix']) ? (int) $matches['suffix'] : 0;
            if ($base <= 0 || $suffix < 0) {
                return null;
            }
            return [
                'base' => $base,
                'suffix' => $suffix,
                'display' => self::displayMembershipNumber($base, $suffix),
            ];
        }

        $fallback = str_replace(' ', '', $normalized);
        if (!preg_match('/^\d+(?:\.\d+)?$/', $fallback)) {
            return null;
        }
        $parts = explode('.', $fallback, 2);
        $base = (int) $parts[0];
        $suffix = count($parts) === 2 ? (int) $parts[1] : 0;
        if ($base <= 0 || $suffix < 0) {
            return null;
        }
        return [
            'base' => $base,
            'suffix' => $suffix,
            'display' => self::displayMembershipNumber($base, $suffix),
        ];
    }

    private static function formatMemberNumberFromTemplate(string $template, int $base, int $suffix, int $basePadding, int $suffixPadding): string
    {
        $template = trim($template);
        if ($template === '') {
            return '';
        }
        $hasBase = strpos($template, '{base}') !== false || strpos($template, '{base_padded}') !== false;
        if (!$hasBase) {
            return '';
        }
        $needsSuffix = strpos($template, '{suffix}') !== false || strpos($template, '{suffix_padded}') !== false;
        if ($suffix > 0 && !$needsSuffix) {
            return '';
        }
        $baseText = (string) $base;
        $suffixText = (string) $suffix;
        $basePadded = $basePadding > 0 ? str_pad($baseText, $basePadding, '0', STR_PAD_LEFT) : $baseText;
        $suffixPadded = $suffixPadding > 0 ? str_pad($suffixText, $suffixPadding, '0', STR_PAD_LEFT) : $suffixText;

        return str_replace(
            ['{base_padded}', '{base}', '{suffix_padded}', '{suffix}'],
            [$basePadded, $baseText, $suffixPadded, $suffixText],
            $template
        );
    }

    private static function buildMemberNumberRegex(string $template): ?string
    {
        $template = trim($template);
        if ($template === '') {
            return null;
        }
        $hasBase = strpos($template, '{base}') !== false || strpos($template, '{base_padded}') !== false;
        if (!$hasBase) {
            return null;
        }
        $pattern = preg_quote($template, '/');
        $pattern = str_replace(preg_quote('{base}', '/'), '(?P<base>\d+)', $pattern);
        $pattern = str_replace(preg_quote('{base_padded}', '/'), '(?P<base>\d+)', $pattern);
        $pattern = str_replace(preg_quote('{suffix}', '/'), '(?P<suffix>\d+)', $pattern);
        $pattern = str_replace(preg_quote('{suffix_padded}', '/'), '(?P<suffix>\d+)', $pattern);
        return '/^' . $pattern . '$/';
    }

    public static function createMembershipPeriod(int $memberId, string $term, string $startDate): int
    {
        $months = self::termToMonths($term);
        $canonical = self::canonicalTerm($term);
        $expiry = null;
        if ($months !== null) {
            // Provisional new-joiner expiry: the rest of the current membership
            // year (rollover-aware) plus any whole years beyond the first. Paid
            // renewals re-derive the authoritative end date in
            // MembershipOrderService::activateMembershipForOrder(); this value
            // stands for periods activated straight through markPaid()
            // (e.g. associate members approved by an admin).
            $extraMonths = max(0, $months - 12);
            $expiry = self::newJoinYearEnd($startDate)->modify("+{$extraMonths} months")->format('Y-m-d');
        }
        $pdo = Database::connection();
        $stmt = $pdo->prepare('INSERT INTO membership_periods (member_id, term, start_date, end_date, status, created_at) VALUES (:member_id, :term, :start_date, :end_date, :status, NOW())');
        $stmt->execute([
            'member_id' => $memberId,
            'term' => $canonical,
            'start_date' => $startDate,
            'end_date' => $expiry,
            'status' => 'PENDING_PAYMENT',
        ]);
        return (int) $pdo->lastInsertId();
    }

    /**
     * The member's newest unpaid PENDING_PAYMENT period that nothing else has
     * claimed (no order points at it, other than $allowOrderId), or 0.
     *
     * An admin who edits an applicant's renewal date before approving creates
     * one of these (admin/members/actions.php, membership_renewal_update).
     * Approval adopts it instead of minting a second period beside it.
     */
    public static function findReusablePendingPeriod(int $memberId, ?int $allowOrderId = null): int
    {
        $pdo = Database::connection();
        $stmt = $pdo->prepare(
            'SELECT p.id FROM membership_periods p
              WHERE p.member_id = :member_id
                AND p.status = "PENDING_PAYMENT"
                AND p.payment_id IS NULL
                AND p.paid_at IS NULL
                AND NOT EXISTS (
                    SELECT 1 FROM orders o
                     WHERE o.membership_period_id = p.id AND o.id <> :allow_order_id
                )
              ORDER BY p.id DESC
              LIMIT 1'
        );
        $stmt->execute(['member_id' => $memberId, 'allow_order_id' => (int) ($allowOrderId ?? 0)]);
        return (int) ($stmt->fetchColumn() ?: 0);
    }

    /**
     * Point an existing pending period at a fresh term and start date, with
     * the same provisional new-joiner expiry createMembershipPeriod() gives.
     */
    public static function resetPendingPeriod(int $periodId, string $term, string $startDate): void
    {
        $months = self::termToMonths($term);
        $expiry = null;
        if ($months !== null) {
            $extraMonths = max(0, $months - 12);
            $expiry = self::newJoinYearEnd($startDate)->modify("+{$extraMonths} months")->format('Y-m-d');
        }
        Database::connection()
            ->prepare('UPDATE membership_periods SET term = :term, start_date = :start_date, end_date = :end_date WHERE id = :id AND status = "PENDING_PAYMENT" AND payment_id IS NULL')
            ->execute([
                'term' => self::canonicalTerm($term),
                'start_date' => $startDate,
                'end_date' => $expiry,
                'id' => $periodId,
            ]);
    }

    /**
     * Remove the member's leftover unpaid PENDING_PAYMENT periods other than
     * $keepPeriodId: never paid, not attached to any order, no renewal
     * reminder sent against them. Returns the ids removed.
     */
    public static function discardStrayPendingPeriods(int $memberId, int $keepPeriodId): array
    {
        $pdo = Database::connection();
        $stmt = $pdo->prepare(
            'SELECT p.id FROM membership_periods p
              WHERE p.member_id = :member_id
                AND p.id <> :keep_id
                AND p.status = "PENDING_PAYMENT"
                AND p.payment_id IS NULL
                AND p.paid_at IS NULL
                AND NOT EXISTS (SELECT 1 FROM orders o WHERE o.membership_period_id = p.id)'
        );
        $stmt->execute(['member_id' => $memberId, 'keep_id' => $keepPeriodId]);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);

        $removed = [];
        $delete = $pdo->prepare('DELETE FROM membership_periods WHERE id = :id');
        foreach ($ids as $id) {
            try {
                $delete->execute(['id' => $id]);
                $removed[] = $id;
            } catch (\Throwable $e) {
                // Still referenced somewhere (e.g. renewal_reminders): leave it.
            }
        }
        return $removed;
    }

    public static function markPaid(int $periodId, string $paymentId): void
    {
        $pdo = Database::connection();
        $stmt = $pdo->prepare('UPDATE membership_periods SET status = :status, payment_id = :payment_id, paid_at = NOW() WHERE id = :id');
        $stmt->execute([
            'status' => 'ACTIVE',
            'payment_id' => $paymentId,
            'id' => $periodId,
        ]);
        $stmt = $pdo->prepare('UPDATE members SET status = :status WHERE id = (SELECT member_id FROM membership_periods WHERE id = :id)');
        $stmt->execute([
            'status' => 'ACTIVE',
            'id' => $periodId,
        ]);
    }
}
