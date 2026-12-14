<?php
namespace App\Services\Mcp;

use App\Services\StripeSettingsService;
use PDO;

/**
 * check_store_payment: has a store order (or a site order) really been paid?
 * Reads the order from the database, asks Stripe for the matching Checkout
 * Session / PaymentIntent (read-only retrieve calls; nothing is charged,
 * refunded or changed), and reports whether the two agree.
 */
class McpStoreTools
{
    private const LIST_MAX = 50;
    private const LIST_STRIPE_MAX = 10;

    /**
     * Swappable Stripe reader, for tests: fn(string $kind, string $id, string $accountKey): ?array
     * where $kind is 'session' or 'payment_intent'. Returns null when not found.
     * @var callable|null
     */
    public static $stripeReader = null;

    public static function checkStorePayment(array $args): array
    {
        if (!empty($args['list_unpaid'])) {
            return self::listUnpaid($args);
        }
        $order = self::findOrder($args);
        return self::checkOrder($order, ($args['check_stripe'] ?? true) !== false);
    }

    // ── Finding the order ─────────────────────────────────────────────────

    /** @return array{source: string, row: array} */
    private static function findOrder(array $args): array
    {
        $pdo = McpDataTools::pdo();
        $sources = self::sources();
        $wanted = $args['source'] ?? null;
        if ($wanted !== null && !isset($sources[$wanted])) {
            throw new McpToolError("source must be one of: " . implode(', ', array_keys($sources)) . '.');
        }
        $lookups = [];
        if (!empty($args['order_id'])) {
            $lookups[] = ['id', (int) $args['order_id']];
        }
        if (!empty($args['order_number'])) {
            $lookups[] = ['order_number', trim((string) $args['order_number'])];
        }
        if (!empty($args['stripe_id'])) {
            $sid = trim((string) $args['stripe_id']);
            $lookups[] = [str_starts_with($sid, 'pi_') ? 'stripe_payment_intent_id' : 'stripe_session_id', $sid];
        }
        if (!$lookups) {
            throw new McpToolError('Give order_number, order_id or stripe_id (cs_… or pi_…), or list_unpaid: true.');
        }
        if (isset($args['order_id']) && $wanted === null && count($lookups) === 1) {
            $wanted = 'store_orders';
        }
        $found = [];
        foreach ($sources as $source => $t) {
            if ($wanted !== null && $source !== $wanted) {
                continue;
            }
            $where = [];
            $params = [];
            foreach ($lookups as $i => [$col, $value]) {
                if (!isset($t['columns'][$col])) {
                    continue 2;
                }
                $where[] = "`{$col}` = :v{$i}";
                $params['v' . $i] = $value;
            }
            $stmt = $pdo->prepare("SELECT * FROM `{$source}` WHERE " . implode(' AND ', $where) . ' LIMIT 2');
            $stmt->execute($params);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $found[] = ['source' => $source, 'row' => $row];
            }
        }
        if (!$found) {
            throw new McpToolError('No order matches that.');
        }
        if (count($found) > 1) {
            throw new McpToolError('More than one order matches (' . implode(', ', array_map(fn ($f) => $f['source'] . ' #' . $f['row']['id'], $found)) . '). Add source or use order_id.');
        }
        return $found[0];
    }

    /** Order tables present on this site, with their schema. */
    private static function sources(): array
    {
        $schema = McpDataTools::schema();
        $out = [];
        foreach (['store_orders', 'orders'] as $table) {
            if (isset($schema[$table])) {
                $out[$table] = McpDataTools::table($table);
            }
        }
        if (!$out) {
            throw new McpToolError('This site has no store_orders or orders table.');
        }
        return $out;
    }

    // ── Checking one order ────────────────────────────────────────────────

    private static function checkOrder(array $found, bool $checkStripe): array
    {
        $source = $found['source'];
        $row = $found['row'];
        $pdo = McpDataTools::pdo();

        $totalCents = self::orderTotalCents($source, $row);
        $dbPaymentStatus = strtolower((string) ($row['payment_status'] ?? ''));
        $dbStatus = strtolower((string) ($row['status'] ?? ''));
        $dbPaid = in_array($dbPaymentStatus, ['paid', 'refunded', 'partial_refund', 'partially_refunded'], true)
            || ($dbPaymentStatus === '' && in_array($dbStatus, ['paid', 'completed', 'fulfilled', 'shipped'], true))
            || !empty($row['paid_at']);
        $dbRefunded = in_array($dbPaymentStatus, ['refunded', 'partial_refund', 'partially_refunded'], true) || $dbStatus === 'refunded';

        $result = [
            'source' => $source,
            'order' => [
                'id' => (int) $row['id'],
                'order_number' => $row['order_number'] ?? null,
                'status' => $row['status'] ?? null,
                'payment_status' => $row['payment_status'] ?? null,
                'total' => $totalCents !== null ? number_format($totalCents / 100, 2, '.', '') : null,
                'paid_at' => $row['paid_at'] ?? null,
                'customer' => $row['customer_name'] ?? null,
                'customer_email' => $row['customer_email'] ?? null,
                'member_id' => $row['member_id'] ?? null,
                'created_at' => $row['created_at'] ?? null,
                'stripe_session_id' => $row['stripe_session_id'] ?? null,
                'stripe_payment_intent_id' => $row['stripe_payment_intent_id'] ?? null,
            ],
            'database_says_paid' => $dbPaid,
        ];

        // What else the site recorded: payments, refunds, order events.
        $orderNumber = (string) ($row['order_number'] ?? '');
        if ($orderNumber !== '' && self::hasColumns('payments', ['order_reference'])) {
            $p = $pdo->prepare('SELECT * FROM payments WHERE order_reference = :n ORDER BY id DESC LIMIT 10');
            $p->execute(['n' => $orderNumber]);
            $result['payments'] = array_map(fn ($r) => McpDataTools::presentRow('payments', $r), $p->fetchAll(PDO::FETCH_ASSOC));
        }
        if ($source === 'store_orders' && self::hasColumns('store_refunds', ['order_id'])) {
            $r = $pdo->prepare('SELECT * FROM store_refunds WHERE order_id = :id ORDER BY id DESC LIMIT 10');
            $r->execute(['id' => (int) $row['id']]);
            $result['refunds'] = array_map(fn ($x) => McpDataTools::presentRow('store_refunds', $x), $r->fetchAll(PDO::FETCH_ASSOC));
        }
        if ($source === 'store_orders' && self::hasColumns('store_order_events', ['order_id'])) {
            $e = $pdo->prepare('SELECT * FROM store_order_events WHERE order_id = :id ORDER BY id DESC LIMIT 15');
            $e->execute(['id' => (int) $row['id']]);
            $result['order_events'] = array_map(fn ($x) => McpDataTools::presentRow('store_order_events', $x), $e->fetchAll(PDO::FETCH_ASSOC));
        }

        if (!$checkStripe) {
            $result['stripe'] = ['checked' => false, 'reason' => 'check_stripe was false.'];
            $result['verdict'] = 'not_checked';
            return $result;
        }
        $stripe = self::stripeView($row);
        $result['stripe'] = $stripe;
        [$verdict, $explain] = self::verdict($dbPaid, $dbRefunded, $totalCents, $stripe);
        $result['verdict'] = $verdict;
        $result['explanation'] = $explain;
        return $result;
    }

    private static function orderTotalCents(string $source, array $row): ?int
    {
        foreach (['total_cents', 'amount_cents'] as $c) {
            if (isset($row[$c]) && is_numeric($row[$c])) {
                return (int) $row[$c];
            }
        }
        foreach (['total', 'amount'] as $c) {
            if (isset($row[$c]) && is_numeric($row[$c])) {
                return (int) round((float) $row[$c] * 100);
            }
        }
        return null;
    }

    /** Ask Stripe about the order's session / payment intent. */
    private static function stripeView(array $row): array
    {
        $sessionId = trim((string) ($row['stripe_session_id'] ?? ''));
        $piId = trim((string) ($row['stripe_payment_intent_id'] ?? ''));
        if ($sessionId === '' && $piId === '') {
            return ['checked' => false, 'reason' => 'The order has no Stripe session or payment intent recorded, so it never reached Stripe checkout (or the id was not saved).'];
        }
        $reader = self::$stripeReader;
        if ($reader === null) {
            try {
                $hasKey = StripeSettingsService::getActiveSecretKey(StripeSettingsService::ACCOUNT_PRIMARY) !== '';
            } catch (\Throwable $e) {
                error_log('[MCP] Stripe settings unreadable: ' . $e->getMessage());
                return ['checked' => false, 'reason' => 'The Stripe settings could not be read (see the system log).'];
            }
            if (!$hasKey) {
                return ['checked' => false, 'reason' => 'No Stripe secret key is configured on this site.'];
            }
            $reader = [self::class, 'readFromStripe'];
        }
        $accounts = [StripeSettingsService::ACCOUNT_PRIMARY, StripeSettingsService::ACCOUNT_AGM];
        $session = null;
        $pi = null;
        $account = null;
        $errors = [];
        foreach ($accounts as $acct) {
            try {
                if ($sessionId !== '') {
                    $session = $reader('session', $sessionId, $acct);
                }
                $sessionPi = is_array($session) ? ($session['payment_intent'] ?? null) : null;
                if (is_array($sessionPi) && ($piId === '' || ($sessionPi['id'] ?? '') === $piId)) {
                    $pi = $sessionPi; // already expanded with latest_charge
                } elseif ($piId !== '' || is_string($sessionPi)) {
                    $pi = $reader('payment_intent', $piId !== '' ? $piId : (string) $sessionPi, $acct);
                }
            } catch (\Throwable $e) {
                $errors[] = $acct . ': ' . $e->getMessage();
            }
            if ($session || $pi) {
                $account = $acct;
                break;
            }
        }
        if (!$session && !$pi) {
            return ['checked' => true, 'found' => false, 'reason' => 'Stripe has no session or payment intent with those ids on the configured accounts.' . ($errors ? ' Errors: ' . implode('; ', $errors) : '')];
        }
        $charge = is_array($pi['latest_charge'] ?? null) ? $pi['latest_charge'] : null;
        return [
            'checked' => true,
            'found' => true,
            'account' => $account,
            'mode' => self::mode($session, $pi),
            'session' => $session ? [
                'id' => $session['id'] ?? null,
                'status' => $session['status'] ?? null,
                'payment_status' => $session['payment_status'] ?? null,
                'amount_total_cents' => $session['amount_total'] ?? null,
                'currency' => $session['currency'] ?? null,
                'customer_email' => $session['customer_details']['email'] ?? $session['customer_email'] ?? null,
                'created' => isset($session['created']) ? gmdate('Y-m-d H:i:s', (int) $session['created']) . ' UTC' : null,
            ] : null,
            'payment_intent' => $pi ? [
                'id' => $pi['id'] ?? null,
                'status' => $pi['status'] ?? null,
                'amount_cents' => $pi['amount'] ?? null,
                'amount_received_cents' => $pi['amount_received'] ?? null,
                'currency' => $pi['currency'] ?? null,
                'created' => isset($pi['created']) ? gmdate('Y-m-d H:i:s', (int) $pi['created']) . ' UTC' : null,
                'last_payment_error' => $pi['last_payment_error']['message'] ?? null,
            ] : null,
            'charge' => $charge ? [
                'id' => $charge['id'] ?? null,
                'status' => $charge['status'] ?? null,
                'paid' => $charge['paid'] ?? null,
                'amount_refunded_cents' => $charge['amount_refunded'] ?? 0,
                'refunded' => $charge['refunded'] ?? false,
                'disputed' => $charge['disputed'] ?? false,
            ] : null,
        ];
    }

    private static function mode(?array $session, ?array $pi): ?string
    {
        $live = $session['livemode'] ?? $pi['livemode'] ?? null;
        return $live === null ? null : ($live ? 'live' : 'test');
    }

    /** Read-only Stripe calls (retrieve only). */
    public static function readFromStripe(string $kind, string $id, string $accountKey): ?array
    {
        $secret = StripeSettingsService::getActiveSecretKey($accountKey);
        if ($secret === '') {
            return null;
        }
        require_once __DIR__ . '/../../ThirdParty/stripe-php/init.php';
        $client = new \Stripe\StripeClient($secret);
        try {
            if ($kind === 'session') {
                return $client->checkout->sessions->retrieve($id, ['expand' => ['payment_intent', 'payment_intent.latest_charge']])->toArray();
            }
            return $client->paymentIntents->retrieve($id, ['expand' => ['latest_charge']])->toArray();
        } catch (\Stripe\Exception\InvalidRequestException $e) {
            if ($e->getHttpStatus() === 404) {
                return null;
            }
            throw new McpToolError('Stripe: ' . $e->getMessage());
        } catch (\Stripe\Exception\ApiErrorException $e) {
            throw new McpToolError('Stripe: ' . $e->getMessage());
        }
    }

    /** @return array{0: string, 1: string} */
    private static function verdict(bool $dbPaid, bool $dbRefunded, ?int $totalCents, array $stripe): array
    {
        if (empty($stripe['checked'])) {
            return [$dbPaid ? 'paid_in_database_only' : 'not_paid', $stripe['reason'] ?? ''];
        }
        if (empty($stripe['found'])) {
            return ['stripe_not_found', 'The order points at Stripe ids that Stripe does not have on this site\'s accounts (wrong mode or account, or the ids are wrong).'];
        }
        $piStatus = $stripe['payment_intent']['status'] ?? null;
        $sessionPaid = ($stripe['session']['payment_status'] ?? null) === 'paid';
        $stripePaid = $sessionPaid || $piStatus === 'succeeded';
        $refunded = (int) ($stripe['charge']['amount_refunded_cents'] ?? 0);
        $stripeAmount = $stripe['payment_intent']['amount_received_cents'] ?? $stripe['session']['amount_total_cents'] ?? null;

        if ($stripePaid && !$dbPaid) {
            return ['mismatch_paid_in_stripe_not_in_database', 'Stripe took the money but the order is not marked paid. Usually a missed or failed webhook: check read_log webhooks / stripe_errors before changing anything.'];
        }
        if (!$stripePaid && $dbPaid) {
            $state = $piStatus ?? ($stripe['session']['payment_status'] ?? 'unknown');
            return ['mismatch_paid_in_database_not_in_stripe', "The order is marked paid but Stripe says '{$state}'. Check whether it was paid another way (cash, bank transfer) before acting."];
        }
        if ($stripePaid && $refunded > 0 && !$dbRefunded) {
            return ['mismatch_refunded_in_stripe', 'Stripe shows ' . number_format($refunded / 100, 2) . ' refunded but the order is not marked refunded.'];
        }
        if ($stripePaid && $totalCents !== null && $stripeAmount !== null && (int) $stripeAmount !== $totalCents) {
            return ['amount_differs', 'Paid in both, but Stripe received ' . number_format($stripeAmount / 100, 2) . ' and the order total is ' . number_format($totalCents / 100, 2) . ' (processing fees or a discount can explain this).'];
        }
        if ($stripePaid) {
            return ['paid', 'Paid: Stripe and the database agree.'];
        }
        if ($piStatus === 'canceled' || ($stripe['session']['status'] ?? null) === 'expired') {
            return ['not_paid', 'Not paid: the checkout was abandoned or cancelled, and the database agrees.'];
        }
        return ['not_paid', 'Not paid yet' . ($piStatus ? " (Stripe status '{$piStatus}')" : '') . ', and the database agrees.'];
    }

    // ── Listing unpaid orders ─────────────────────────────────────────────

    private static function listUnpaid(array $args): array
    {
        $sources = self::sources();
        $source = $args['source'] ?? 'store_orders';
        if (!isset($sources[$source])) {
            throw new McpToolError('source must be one of: ' . implode(', ', array_keys($sources)) . '.');
        }
        $t = $sources[$source];
        $days = max(1, min(365, (int) ($args['days'] ?? 30)));
        $limit = max(1, min(self::LIST_MAX, (int) ($args['limit'] ?? 20)));
        $cond = isset($t['columns']['payment_status'])
            ? "(`payment_status` IS NULL OR `payment_status` NOT IN ('paid','refunded','partial_refund','partially_refunded'))"
            : "`status` IN ('pending','unpaid','awaiting_payment')";
        $created = isset($t['columns']['created_at']) ? ' AND `created_at` >= NOW() - INTERVAL ' . $days . ' DAY' : '';
        $stmt = McpDataTools::pdo()->query("SELECT * FROM `{$source}` WHERE {$cond}{$created} ORDER BY id DESC LIMIT {$limit}");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $checkStripe = !empty($args['check_stripe']);
        $out = [];
        foreach ($rows as $i => $row) {
            if ($checkStripe && $i < self::LIST_STRIPE_MAX) {
                $c = self::checkOrder(['source' => $source, 'row' => $row], true);
                $out[] = ['order' => $c['order'], 'verdict' => $c['verdict'], 'explanation' => $c['explanation'] ?? null];
            } else {
                $out[] = ['order' => [
                    'id' => (int) $row['id'],
                    'order_number' => $row['order_number'] ?? null,
                    'status' => $row['status'] ?? null,
                    'payment_status' => $row['payment_status'] ?? null,
                    'total' => $row['total'] ?? null,
                    'customer_email' => $row['customer_email'] ?? null,
                    'created_at' => $row['created_at'] ?? null,
                    'has_stripe_reference' => !empty($row['stripe_session_id']) || !empty($row['stripe_payment_intent_id']),
                ]];
            }
        }
        return [
            'source' => $source,
            'days' => $days,
            'count' => count($out),
            'orders' => $out,
            'note' => $checkStripe ? 'Stripe was checked for the newest ' . self::LIST_STRIPE_MAX . ' orders.' : 'Pass check_stripe: true to ask Stripe about the newest ' . self::LIST_STRIPE_MAX . ', or check one order at a time.',
        ];
    }

    private static function hasColumns(string $table, array $cols): bool
    {
        $schema = McpDataTools::schema();
        if (!isset($schema[$table]) || McpPolicy::tableAccess($table) === McpPolicy::ACCESS_BLOCKED) {
            return false;
        }
        foreach ($cols as $c) {
            if (!isset($schema[$table]['columns'][$c])) {
                return false;
            }
        }
        return true;
    }
}
