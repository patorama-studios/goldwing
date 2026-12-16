<?php
namespace App\Services;

use DateTimeImmutable;
use PDO;

class MemberRepository
{
    private static ?bool $memberAuthAvailable = null;
    private static ?bool $memberNumberAvailable = null;
    private static array $memberColumnCache = [];
    private static array $orderColumnCache = [];
    private static array $directoryPreferenceCache = [];

    private static function hasMemberAuthTable(PDO $pdo): bool
    {
        if (self::$memberAuthAvailable !== null) {
            return self::$memberAuthAvailable;
        }

        try {
            $stmt = $pdo->query("SHOW TABLES LIKE 'member_auth'");
            self::$memberAuthAvailable = (bool) $stmt->fetchColumn();
        } catch (\Throwable $e) {
            self::$memberAuthAvailable = false;
        }

        return self::$memberAuthAvailable;
    }

    public static function hasMemberNumberColumn(PDO $pdo): bool
    {
        if (self::$memberNumberAvailable !== null) {
            return self::$memberNumberAvailable;
        }

        try {
            $stmt = $pdo->query("SHOW COLUMNS FROM members LIKE 'member_number'");
            self::$memberNumberAvailable = (bool) $stmt->fetchColumn();
        } catch (\Throwable $e) {
            self::$memberNumberAvailable = false;
        }

        return self::$memberNumberAvailable;
    }

    public static function hasMemberColumn(PDO $pdo, string $column): bool
    {
        if (array_key_exists($column, self::$memberColumnCache)) {
            return self::$memberColumnCache[$column];
        }

        try {
            $stmt = $pdo->query("SHOW COLUMNS FROM members LIKE " . $pdo->quote($column));
            self::$memberColumnCache[$column] = (bool) $stmt->fetchColumn();
        } catch (\Throwable $e) {
            self::$memberColumnCache[$column] = false;
        }

        return self::$memberColumnCache[$column];
    }

    /**
     * Life status lives in TWO places: member_type = 'LIFE' (a full life
     * member) OR is_life_member = 1 (an associate granted life membership —
     * member_type stays ASSOCIATE so the household link and .1 numbering keep
     * working). Every "never lapses / no renewal" check must use this.
     */
    public static function isLifeMember(array $member): bool
    {
        return strtoupper((string) ($member['member_type'] ?? '')) === 'LIFE'
            || !empty($member['is_life_member']);
    }

    /**
     * SQL fragment (members aliased `m`) excluding life members — both
     * member_type LIFE and flagged associate-life. The flag clause is only
     * added once the is_life_member column exists (pre-migration safe).
     */
    public static function notLifeSql(PDO $pdo): string
    {
        $sql = "UPPER(COALESCE(m.member_type, '')) <> 'LIFE'";
        if (self::hasMemberColumn($pdo, 'is_life_member')) {
            $sql .= ' AND COALESCE(m.is_life_member, 0) = 0';
        }
        return $sql;
    }

    /**
     * Build a YYYY-MM-DD date string from separate day/month/year parts
     * (as posted by the apply form's DOB dropdowns). Returns null if any part
     * is missing or the combination isn't a real calendar date.
     */
    public static function composeDateOfBirth($year, $month, $day): ?string
    {
        $y = (int) $year;
        $m = (int) $month;
        $d = (int) $day;
        if ($y <= 0 || $m <= 0 || $d <= 0 || !checkdate($m, $d, $y)) {
            return null;
        }
        return sprintf('%04d-%02d-%02d', $y, $m, $d);
    }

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

    public static function search(array $filters, int $limit, int $offset): array
    {
        $pdo = Database::connection();
        $params = [];
        $whereClause = self::buildWhereClause($filters, $params);
        $memberAuthAvailable = self::hasMemberAuthTable($pdo);
        $memberAuthSelect = $memberAuthAvailable ? 'ma.last_login_at' : 'NULL AS last_login_at';
        $memberAuthJoin = $memberAuthAvailable ? 'LEFT JOIN member_auth ma ON ma.member_id = m.id ' : '';
        $memberNumberSelect = self::hasMemberNumberColumn($pdo)
            ? 'COALESCE(m.member_number, CONCAT(m.member_number_base, CASE WHEN m.member_number_suffix > 0 THEN CONCAT(".", m.member_number_suffix) ELSE "" END))'
            : 'CONCAT(m.member_number_base, CASE WHEN m.member_number_suffix > 0 THEN CONCAT(".", m.member_number_suffix) ELSE "" END)';
        $membershipTypeAvailable = self::hasMemberColumn($pdo, 'membership_type_id');
        $membershipTypeSelect = $membershipTypeAvailable ? 'mt.name AS membership_type_name' : 'NULL AS membership_type_name';
        $membershipTypeJoin = $membershipTypeAvailable ? 'LEFT JOIN membership_types mt ON mt.id = m.membership_type_id ' : '';

        $base = 'SELECT m.*, ' . ChapterRepository::displayNameSql($pdo) . ' AS chapter_name, c.state AS chapter_state, ' . $membershipTypeSelect . ', ' . $memberAuthSelect . ', '
            . 'u.id AS user_id, u.email AS user_email, u2.enabled_at AS twofa_enabled_at, uo.twofa_override, '
            . '(SELECT GROUP_CONCAT(r.name) FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = u.id) AS user_roles_csv, '
            . '(SELECT CONCAT(pm.first_name, \' \', pm.last_name) FROM members pm WHERE pm.id = m.full_member_id) AS primary_member_name, '
            . $memberNumberSelect . ' AS member_number_display '
            . 'FROM members m '
            . 'LEFT JOIN chapters c ON c.id = m.chapter_id '
            . $membershipTypeJoin
            . $memberAuthJoin
            . 'LEFT JOIN users u ON u.id = m.user_id '
            . 'LEFT JOIN user_2fa u2 ON u2.user_id = u.id '
            . 'LEFT JOIN user_security_overrides uo ON uo.user_id = u.id '
            . 'LEFT JOIN members fm ON fm.id = m.full_member_id';

        if ($whereClause !== '') {
            $base .= ' WHERE ' . $whereClause;
        }

        $orderBy = self::buildOrderClause($filters, $pdo);
        $base .= ' ORDER BY ' . $orderBy . ' LIMIT :limit OFFSET :offset';

        $stmt = $pdo->prepare($base);
        self::bindParams($stmt, $params);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            if (!empty($row['member_number_base'])) {
                $row['member_number_display'] = MembershipService::displayMembershipNumber(
                    (int) $row['member_number_base'],
                    (int) ($row['member_number_suffix'] ?? 0)
                );
            }
        }
        unset($row);

        $total = self::countMembers($whereClause, $params);

        return ['data' => $rows, 'total' => $total];
    }

    public static function stats(array $filters = []): array
    {
        $pdo = Database::connection();
        $params = [];
        $whereClause = self::buildWhereClause($filters, $params);
        $chapterId = $filters['chapter_id'] ?? null;

        $sql = 'SELECT status, COUNT(*) as c FROM members m';
        if ($whereClause !== '') {
            $sql .= ' WHERE ' . $whereClause;
        }
        $sql .= ' GROUP BY status';
        $stmt = $pdo->prepare($sql);
        self::bindParams($stmt, $params);
        $stmt->execute();

        $result = [
            'total' => 0,
            'active' => 0,
            'pending' => 0,
            'expired' => 0,
            'cancelled' => 0,
            'suspended' => 0,
            'new_last_30_days' => 0,
            'renewals_this_month' => 0,
            'expiring_soon' => 0,
            'overdue' => 0,
        ];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $status = self::normalizeStatusKey((string) ($row['status'] ?? ''));
            $count = (int) $row['c'];
            $result['total'] += $count;
            if (isset($result[$status])) {
                $result[$status] += $count;
            }
        }

        $recent = (new DateTimeImmutable('now'))->modify('-30 days')->format('Y-m-d H:i:s');
        $recentSql = 'SELECT COUNT(*) FROM members m';
        $recentParams = $params;
        if ($whereClause !== '') {
            $recentSql .= ' WHERE ' . $whereClause . ' AND m.created_at >= :recent';
        } else {
            $recentSql .= ' WHERE m.created_at >= :recent';
        }
        $recentParams['recent'] = $recent;
        $stmt = $pdo->prepare($recentSql);
        self::bindParams($stmt, $recentParams);
        $stmt->execute();
        $result['new_last_30_days'] = (int) $stmt->fetchColumn();

        // Latest active end_date, not any active period — an already-renewed
        // member's old (still-ACTIVE) period must not count them as expiring.
        $expiringSoonSql = 'SELECT COUNT(*) FROM members m WHERE (SELECT MAX(mp.end_date) FROM membership_periods mp WHERE mp.member_id = m.id AND mp.status = \'ACTIVE\') BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 60 DAY)';
        $expiringSoonParams = $params;
        if ($whereClause !== '') {
            $expiringSoonSql .= ' AND ' . $whereClause;
        }
        $stmt = $pdo->prepare($expiringSoonSql);
        self::bindParams($stmt, $expiringSoonParams);
        $stmt->execute();
        $result['expiring_soon'] = (int) $stmt->fetchColumn();

        // Past expiry but still ACTIVE — the grace-period cohort the expire
        // cron hasn't flipped to LAPSED yet. These members appear in neither
        // the "expired" status counts nor the future-only expiring window.
        $overdueSql = 'SELECT COUNT(*) FROM members m WHERE (SELECT MAX(mp.end_date) FROM membership_periods mp WHERE mp.member_id = m.id AND mp.status = \'ACTIVE\') < CURDATE() AND LOWER(m.status) = \'active\' AND ' . self::notLifeSql($pdo);
        $overdueParams = $params;
        if ($whereClause !== '') {
            $overdueSql .= ' AND ' . $whereClause;
        }
        $stmt = $pdo->prepare($overdueSql);
        self::bindParams($stmt, $overdueParams);
        $stmt->execute();
        $result['overdue'] = (int) $stmt->fetchColumn();

        if (self::hasOrderColumn($pdo, 'member_id')) {
            $monthStart = (new DateTimeImmutable('first day of this month'))->setTime(0, 0, 0)->format('Y-m-d H:i:s');
            $monthEnd = (new DateTimeImmutable('last day of this month'))->setTime(23, 59, 59)->format('Y-m-d H:i:s');
            $renewalSql = 'SELECT COUNT(*) FROM orders o JOIN members m ON m.id = o.member_id WHERE o.order_type = \'membership\' AND o.status = \'paid\' AND o.paid_at BETWEEN :start AND :end';
            $renewalParams = ['start' => $monthStart, 'end' => $monthEnd];
            if ($chapterId !== null && $chapterId !== '') {
                if ((int) $chapterId === 0) {
                    $renewalSql .= ' AND m.chapter_id IS NULL';
                } else {
                    $renewalSql .= ' AND m.chapter_id = :chapter_id';
                    $renewalParams['chapter_id'] = (int) $chapterId;
                }
            }
            $stmt = $pdo->prepare($renewalSql);
            foreach ($renewalParams as $key => $value) {
                $paramType = $key === 'chapter_id' ? PDO::PARAM_INT : PDO::PARAM_STR;
                $stmt->bindValue(':' . $key, $value, $paramType);
            }
            $stmt->execute();
            $result['renewals_this_month'] = (int) $stmt->fetchColumn();
        }

        return $result;
    }

    public static function findById(int $memberId): ?array
    {
        $pdo = Database::connection();
        $memberAuthAvailable = self::hasMemberAuthTable($pdo);
        $memberAuthSelect = $memberAuthAvailable
            ? 'ma.last_login_at, ma.failed_login_count'
            : 'NULL AS last_login_at, NULL AS failed_login_count';
        $memberAuthJoin = $memberAuthAvailable ? 'LEFT JOIN member_auth ma ON ma.member_id = m.id ' : '';
        $membershipTypeAvailable = self::hasMemberColumn($pdo, 'membership_type_id');
        $membershipTypeSelect = $membershipTypeAvailable ? 'mt.name AS membership_type_name' : 'NULL AS membership_type_name';
        $membershipTypeJoin = $membershipTypeAvailable ? 'LEFT JOIN membership_types mt ON mt.id = m.membership_type_id ' : '';
        $stmt = $pdo->prepare('SELECT m.*, ' . ChapterRepository::displayNameSql($pdo) . ' AS chapter_name, ' . $membershipTypeSelect . ', '
            . $memberAuthSelect
            . ', u.id AS user_id, u.email AS user_email, u2.enabled_at AS twofa_enabled_at, uo.twofa_override, '
            . '(SELECT GROUP_CONCAT(r.name) FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = u.id) AS user_roles_csv '
            . 'FROM members m '
            . 'LEFT JOIN chapters c ON c.id = m.chapter_id '
            . $membershipTypeJoin
            . $memberAuthJoin
            . 'LEFT JOIN users u ON u.id = m.user_id '
            . 'LEFT JOIN user_2fa u2 ON u2.user_id = u.id '
            . 'LEFT JOIN user_security_overrides uo ON uo.user_id = u.id '
            . 'WHERE m.id = :id LIMIT 1');
        $stmt->execute(['id' => $memberId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $row['suburb'] = $row['city'] ?? '';
        $row['member_number_display'] = $row['member_number_display'] ?? self::formatMemberNumber($row);
        return $row;
    }

    public static function update(int $memberId, array $payload): bool
    {
        if (array_key_exists('email', $payload) && !self::isEmailAvailable((string) $payload['email'], $memberId)) {
            return false;
        }
        $fields = [];
        $params = ['id' => $memberId];
        $pdo = Database::connection();
        $mapping = [
            'first_name' => 'first_name',
            'last_name' => 'last_name',
            'email' => 'email',
            'phone' => 'phone',
            'date_of_birth' => 'date_of_birth',
            'address_line1' => 'address_line1',
            'address_line2' => 'address_line2',
            'suburb' => 'city',
            'city' => 'city',
            'state' => 'state',
            'postcode' => 'postal_code',
            'country' => 'country',
            'chapter_id' => 'chapter_id',
            'membership_type_id' => 'membership_type_id',
            'member_type' => 'member_type',
            'is_life_member' => 'is_life_member',
            'full_member_id' => 'full_member_id',
            'status' => 'status',
            'wings_preference' => 'wings_preference',
            'australia_presort_code' => 'australia_presort_code',
            'privacy_level' => 'privacy_level',
            'is_historic' => 'is_historic',
        ];

        $columnValues = [];
        foreach ($mapping as $input => $column) {
            if (!array_key_exists($input, $payload)) {
                continue;
            }
            if (!self::hasMemberColumn($pdo, $column)) {
                continue;
            }
            $value = $payload[$input];
            if (is_string($value)) {
                $value = trim($value);
            }
            if ($column === 'status') {
                $mapped = self::normalizeStatus($value);
                if ($mapped === null) {
                    continue;
                }
                $value = $mapped;
            }
            if ($column === 'member_type') {
                $value = strtoupper(trim((string) $value));
                if (!in_array($value, ['FULL', 'ASSOCIATE', 'LIFE'], true)) {
                    continue;
                }
            }
            if ($column === 'is_life_member') {
                $value = (int) (bool) $value;
            }
            $columnValues[$column] = $value === '' ? null : $value;
        }

        if (array_key_exists('suburb', $payload)) {
            $value = trim($payload['suburb']);
            $normalizedSuburb = $value === '' ? null : $value;
            if (self::hasMemberColumn($pdo, 'suburb')) {
                $columnValues['suburb'] = $normalizedSuburb;
            }
            if (self::hasMemberColumn($pdo, 'city')) {
                $columnValues['city'] = $normalizedSuburb;
            }
        }

        // Only touch A–F when the caller is actually saving them (any
        // directory_pref_* key present). Writing them unconditionally reset
        // every preference to 0 on unrelated updates such as a status change.
        $prefMap = self::directoryPreferenceMap();
        $savingPrefs = false;
        foreach ($prefMap as $letter => $column) {
            if (array_key_exists('directory_pref_' . $letter, $payload)) {
                $savingPrefs = true;
                break;
            }
        }
        if ($savingPrefs) {
            foreach ($prefMap as $letter => $column) {
                $columnValues[$column] = !empty($payload['directory_pref_' . $letter]) ? 1 : 0;
            }
        }

        if (isset($payload['notes']) && self::hasMemberColumn($pdo, 'notes')) {
            $columnValues['notes'] = trim((string) $payload['notes']);
        }

        // Committee / leadership flags — these aren't part of the main mapping
        // above because not every payload includes them (callers vary). Only
        // touch the column when the key is explicitly present in the payload.
        $committeeColumns = ['is_committee', 'is_area_rep', 'committee_role', 'committee_private'];
        foreach ($committeeColumns as $col) {
            if (!array_key_exists($col, $payload)) {
                continue;
            }
            if (!self::hasMemberColumn($pdo, $col)) {
                continue;
            }
            $value = $payload[$col];
            if (is_string($value)) {
                $value = trim($value);
            }
            $columnValues[$col] = ($col === 'committee_role') ? ($value === '' ? null : $value) : (int) (bool) $value;
        }

        if ($columnValues === []) {
            return false;
        }

        foreach ($columnValues as $column => $value) {
            $fields[] = "$column = :$column";
            $params[$column] = $value;
        }

        $fields[] = 'updated_at = NOW()';
        $sql = 'UPDATE members SET ' . implode(', ', $fields) . ' WHERE id = :id';
        $stmt = Database::connection()->prepare($sql);
        $success = false;
        try {
            $success = $stmt->execute($params);
        } catch (\PDOException $exception) {
            $message = $exception->getMessage();
            if (stripos($message, 'Unknown column') !== false) {
                $matches = [];
                preg_match_all("/Unknown column '([^']+)'/i", $message, $matches);
                foreach ($matches[1] ?? [] as $column) {
                    unset($columnValues[$column]);
                    unset($params[$column]);
                }
                if ($columnValues === []) {
                    return false;
                }
                $fields = [];
                foreach ($columnValues as $column => $value) {
                    $fields[] = "$column = :$column";
                }
                $fields[] = 'updated_at = NOW()';
                $sql = 'UPDATE members SET ' . implode(', ', $fields) . ' WHERE id = :id';
                $stmt = Database::connection()->prepare($sql);
                $success = $stmt->execute($params);
            } else {
                throw $exception;
            }
        }

        // Mirror first_name / last_name into users.name so the admin sidebar
        // header ("Welcome <name>"), the user chip at the bottom, and any
        // other surface that reads users.name stays consistent with the
        // member's display name. Only runs when a name field was actually
        // touched and there's a linked user record.
        if ($success && (array_key_exists('first_name', $columnValues) || array_key_exists('last_name', $columnValues))) {
            self::syncLinkedUserName($memberId);
        }

        return $success;
    }

    /**
     * Sync users.name with the linked member's first_name + last_name so the
     * admin sidebar and other surfaces that read users.name (set once at
     * login) reflect the latest member display name. No-op if no user_id is
     * linked.
     */
    public static function syncLinkedUserName(int $memberId): void
    {
        try {
            $pdo = Database::connection();
            $row = $pdo->prepare('SELECT user_id, first_name, last_name FROM members WHERE id = :id LIMIT 1');
            $row->execute(['id' => $memberId]);
            $member = $row->fetch(\PDO::FETCH_ASSOC);
            if (!$member || empty($member['user_id'])) {
                return;
            }
            $fullName = trim(($member['first_name'] ?? '') . ' ' . ($member['last_name'] ?? ''));
            if ($fullName === '') {
                return;
            }
            $upd = $pdo->prepare('UPDATE users SET name = :name WHERE id = :uid');
            $upd->execute(['name' => $fullName, 'uid' => (int) $member['user_id']]);
        } catch (\Throwable $e) {
            // Sync is best-effort. Members table is the source of truth; if
            // the users update fails we don't want to roll back the original
            // edit, the sidebar just stays stale until next login.
        }
    }

    public static function isEmailAvailable(?string $email, ?int $excludeMemberId = null): bool
    {
        $email = trim((string) $email);
        if ($email === '') {
            return true;
        }
        $pdo = Database::connection();
        // Households share one inbox (the add-member wizard allows an associate
        // to reuse the full member's address), so a member who already holds
        // this address keeps it — otherwise their record can never be saved
        // again. Only a *change* onto someone else's address is a conflict.
        if ($excludeMemberId) {
            $stmt = $pdo->prepare('SELECT id FROM members WHERE id = :id AND LOWER(email) = LOWER(:email) LIMIT 1');
            $stmt->execute(['id' => $excludeMemberId, 'email' => $email]);
            if ($stmt->fetch(PDO::FETCH_ASSOC)) {
                return true;
            }
        }
        $sql = 'SELECT id FROM members WHERE LOWER(email) = LOWER(:email)';
        $params = ['email' => $email];
        if ($excludeMemberId) {
            $sql .= ' AND id != :exclude_id';
            $params['exclude_id'] = $excludeMemberId;
        }
        $sql .= ' LIMIT 1';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return !$stmt->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * The associate currently occupying a full/life member's household slot.
     * A member may only carry one associate at a time; archived / cancelled
     * associates (a former partner) release the slot so a new one can be added.
     */
    public static function activeAssociateFor(int $fullMemberId, ?int $excludeAssociateId = null): ?array
    {
        if ($fullMemberId <= 0) {
            return null;
        }
        // Status is matched case-insensitively: the live column carries the
        // legacy UPPERCASE values, other environments the lowercase enum.
        $sql = 'SELECT id, first_name, last_name, email, status, member_number_base, member_number_suffix '
            . 'FROM members WHERE full_member_id = :full_id '
            . "AND LOWER(COALESCE(status, '')) NOT IN ('inactive', 'cancelled', 'archived')";
        $params = ['full_id' => $fullMemberId];
        if ($excludeAssociateId) {
            $sql .= ' AND id <> :exclude_id';
            $params['exclude_id'] = $excludeAssociateId;
        }
        $sql .= ' ORDER BY id ASC LIMIT 1';
        $stmt = Database::connection()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Admin-facing wording for the "slot already taken" rejection. */
    public static function associateSlotMessage(array $associate): string
    {
        $name = trim(($associate['first_name'] ?? '') . ' ' . ($associate['last_name'] ?? ''));
        $base = (int) ($associate['member_number_base'] ?? 0);
        $who = $name !== '' ? $name : 'an associate';
        if ($base > 0) {
            $who .= ' (' . MembershipService::displayMembershipNumber($base, (int) ($associate['member_number_suffix'] ?? 0)) . ')';
        }
        return 'This member already has an associate: ' . $who
            . '. Only one associate is allowed per member — unlink the existing one first.';
    }

    public static function directoryPreferences(): array
    {
        if (self::$directoryPreferenceCache !== []) {
            return self::$directoryPreferenceCache;
        }
        $pdo = Database::connection();
        foreach (self::directoryPreferenceCandidates() as $letter => $info) {
            $column = self::resolveDirectoryPreferenceColumn($pdo, $info['columns']);
            if ($column === null) {
                continue;
            }
            self::$directoryPreferenceCache[$letter] = [
                'label' => $info['label'],
                'column' => $column,
            ];
        }
        return self::$directoryPreferenceCache;
    }

    /**
     * Form field name for each directory preference letter on the public
     * application form (apply.php) and in recovered application metadata.
     */
    public const APPLICATION_DIRECTORY_FIELDS = [
        'A' => 'assist_ute',
        'B' => 'assist_phone',
        'C' => 'assist_bed',
        'D' => 'assist_tools',
        'E' => 'exclude_printed',
        'F' => 'exclude_electronic',
    ];

    /**
     * Directory preference flags (letter => 0|1) from an application form
     * submission. A box counts only when the applicant actually ticked it
     * (value "1"); anything missing or blank is 0. In particular E and F
     * ("exclude me from the printed / online directory") are never implied by
     * ticking A–D — leaving them blank keeps the member IN both directories.
     */
    public static function directoryFlagsFromApplication(array $input): array
    {
        $flags = [];
        foreach (self::APPLICATION_DIRECTORY_FIELDS as $letter => $field) {
            $value = $input[$field] ?? null;
            $flags[$letter] = ($value === 1 || $value === true || $value === '1' || $value === 'on') ? 1 : 0;
        }
        return $flags;
    }

    /**
     * Store directory preference flags (letter => 0|1) on a member, writing
     * EVERY column that holds that letter on this database: the
     * directory_pref_* column the directories and admin screens read, and the
     * legacy assist_* / exclude_* column the application screens read. The
     * application form used to write only the legacy columns, so on a database
     * with both sets the directories never saw what the applicant ticked.
     * Letters missing from $flags are stored as 0.
     */
    public static function setDirectoryPreferences(int $memberId, array $flags): void
    {
        if ($memberId <= 0) {
            return;
        }
        $pdo = Database::connection();
        $sets = [];
        $params = ['id' => $memberId];
        foreach (self::directoryPreferenceCandidates() as $letter => $info) {
            $value = !empty($flags[$letter]) ? 1 : 0;
            foreach ($info['columns'] as $column) {
                if (self::hasMemberColumn($pdo, $column)) {
                    $sets[] = $column . ' = :' . $column;
                    $params[$column] = $value;
                }
            }
        }
        if ($sets) {
            $pdo->prepare('UPDATE members SET ' . implode(', ', $sets) . ' WHERE id = :id')->execute($params);
        }
    }

    public static function summarizeDirectoryPreferences(array $member): array
    {
        $summary = [];
        foreach (self::directoryPreferences() as $letter => $info) {
            $summary[$letter] = isset($member[$info['column']]) && (int) $member[$info['column']] === 1;
        }
        return $summary;
    }

    private static function normalizeStatus(string $value): ?string
    {
        $value = strtoupper(trim($value));
        $map = [
            'PENDING' => 'PENDING',
            'ACTIVE' => 'ACTIVE',
            'EXPIRED' => 'LAPSED',
            'CANCELLED' => 'INACTIVE',
            'SUSPENDED' => 'INACTIVE',
            'LAPSED' => 'LAPSED',
            'INACTIVE' => 'INACTIVE',
        ];
        return $map[$value] ?? null;
    }

    private static function normalizeStatusKey(string $status): string
    {
        $clean = strtolower(trim($status));
        return match ($clean) {
            'inactive', 'cancelled', 'archived' => 'cancelled',
            'lapsed', 'expired' => 'expired',
            default => $clean,
        };
    }

    private static function expandStatusFilter(string $status): array
    {
        $clean = strtolower(trim($status));
        return match ($clean) {
            'pending' => ['pending'],
            'active' => ['active'],
            'expired' => ['expired', 'lapsed'],
            'cancelled', 'archived' => ['cancelled', 'inactive', 'archived'],
            'suspended' => ['suspended'],
            default => [$clean],
        };
    }

    private static function buildWhereClause(array $filters, array &$params): string
    {
        $parts = [];
        $pdo = Database::connection();
        $memberNumberExpr = self::memberNumberExpression($pdo);
        $memberNumberBaseExists = self::hasMemberColumn($pdo, 'member_number_base');
        $memberNumberSuffixExists = self::hasMemberColumn($pdo, 'member_number_suffix');
        if (!empty($filters['q'])) {
            $raw = trim((string) $filters['q']);
            $value = '%' . mb_strtolower($raw) . '%';
            $searchParts = [
                'LOWER(m.first_name) LIKE :search1',
                'LOWER(m.last_name) LIKE :search2',
                'LOWER(m.email) LIKE :search3',
                'LOWER(COALESCE(m.phone, \'\')) LIKE :search4',
                'LOWER(' . $memberNumberExpr . ') LIKE :search5',
                'CAST(m.id AS CHAR) LIKE :search6',
            ];
            $params['search1'] = $value;
            $params['search2'] = $value;
            $params['search3'] = $value;
            $params['search4'] = $value;
            $params['search5'] = $value;
            $params['search6'] = $value;
            if ($raw !== '' && ctype_digit($raw)) {
                $params['search_id'] = (int) $raw;
                $searchParts[] = 'm.id = :search_id';
            }
            $parts[] = '(' . implode(' OR ', $searchParts) . ')';
        }
        if (!empty($filters['member_id'])) {
            $parts[] = 'm.id = :member_id';
            $params['member_id'] = (int) $filters['member_id'];
        }
        if (!empty($filters['member_number'])) {
            $memberNumberRaw = trim((string) $filters['member_number']);
            $normalizedNumber = mb_strtolower(preg_replace('/\\s+/', '', $memberNumberRaw));
            if ($normalizedNumber !== '') {
                $parsed = MembershipService::parseMemberNumberString($memberNumberRaw);
                if ($parsed && $memberNumberBaseExists) {
                    $parts[] = 'm.member_number_base = :member_number_base';
                    $params['member_number_base'] = $parsed['base'];
                    if ($memberNumberSuffixExists) {
                        $parts[] = 'm.member_number_suffix = :member_number_suffix';
                        $params['member_number_suffix'] = $parsed['suffix'];
                    } elseif ($parsed['suffix'] > 0) {
                        $params['member_number_search'] = '%' . $normalizedNumber . '%';
                        $parts[] = 'LOWER(' . $memberNumberExpr . ') LIKE :member_number_search';
                    }
                } else {
                    $params['member_number_search'] = '%' . $normalizedNumber . '%';
                    $parts[] = 'LOWER(' . $memberNumberExpr . ') LIKE :member_number_search';
                }
            }
        }
        if (isset($filters['chapter_id']) && $filters['chapter_id'] !== '' && $filters['chapter_id'] !== null) {
            $chapterFilterId = (int) $filters['chapter_id'];
            if ($chapterFilterId === 0) {
                $parts[] = 'm.chapter_id IS NULL';
            } else {
                $parts[] = 'm.chapter_id = :chapter_id';
                $params['chapter_id'] = $chapterFilterId;
            }
        }
        if (!empty($filters['membership_type_id'])) {
            $parts[] = 'm.membership_type_id = :membership_type_id';
            $params['membership_type_id'] = (int) $filters['membership_type_id'];
        }
        if (!empty($filters['expiring_within'])) {
            $expiringMap = ['30d' => 30, '60d' => 60, '90d' => 90];
            $expiringKey = (string) $filters['expiring_within'];
            // Compare the member's LATEST active end_date, not any active
            // period: after a renewal the old period stays ACTIVE until the
            // cron flips it, so a plain EXISTS kept listing already-renewed
            // members as "expiring" (July 2026: Strong, Dunbar, Langley).
            $latestActiveEnd = '(SELECT MAX(mp.end_date) FROM membership_periods mp WHERE mp.member_id = m.id AND mp.status = \'ACTIVE\')';
            if (isset($expiringMap[$expiringKey])) {
                $params['expiring_days'] = $expiringMap[$expiringKey];
                $parts[] = $latestActiveEnd . ' BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL :expiring_days DAY)';
            } elseif ($expiringKey === 'eoy') {
                $today = new DateTimeImmutable('today');
                $cutoffYear = (int) $today->format('m') >= 8 ? (int) $today->format('Y') + 1 : (int) $today->format('Y');
                $params['expiring_cutoff'] = $cutoffYear . '-07-31';
                $parts[] = $latestActiveEnd . ' BETWEEN CURDATE() AND :expiring_cutoff';
            } elseif ($expiringKey === 'overdue') {
                // Grace-period cohort: period has ended but the expire cron
                // hasn't flipped them to LAPSED yet (end_date + GRACE_MONTHS).
                // LIFE members never expire, so a stale ACTIVE period row on
                // one must not list them here.
                $parts[] = $latestActiveEnd . ' < CURDATE()';
                $parts[] = "LOWER(m.status) = 'active'";
                $parts[] = self::notLifeSql($pdo);
            } elseif ($expiringKey === 'expired') {
                $statusValues = self::expandStatusFilter('expired');
                $placeholders = [];
                foreach ($statusValues as $idx => $sv) {
                    $key = 'expiring_status_' . $idx;
                    $placeholders[] = ':' . $key;
                    $params[$key] = $sv;
                }
                $parts[] = 'm.status IN (' . implode(', ', $placeholders) . ')';
            }
        }
        if (!empty($filters['status'])) {
            $statusValues = self::expandStatusFilter((string) $filters['status']);
            $placeholders = [];
            foreach ($statusValues as $index => $statusValue) {
                $key = 'status_' . $index;
                $placeholders[] = ':' . $key;
                $params[$key] = $statusValue;
            }
            $parts[] = 'LOWER(m.status) IN (' . implode(', ', $placeholders) . ')';
        } else {
            $excludeList = [];
            if (!empty($filters['exclude_status'])) {
                $excludeList[] = (string) $filters['exclude_status'];
            }
            if (isset($filters['exclude_statuses'])) {
                if (is_array($filters['exclude_statuses'])) {
                    foreach ($filters['exclude_statuses'] as $status) {
                        $excludeList[] = (string) $status;
                    }
                } elseif ($filters['exclude_statuses'] !== '') {
                    $excludeList[] = (string) $filters['exclude_statuses'];
                }
            }
            $excludeList = array_values(array_filter(array_map('trim', $excludeList), static fn($value) => $value !== ''));
            if ($excludeList !== []) {
                $placeholders = [];
                $expanded = [];
                foreach ($excludeList as $statusValue) {
                    $expanded = array_merge($expanded, self::expandStatusFilter($statusValue));
                }
                $expanded = array_values(array_unique(array_filter($expanded, static fn($value) => $value !== '')));
                foreach ($expanded as $index => $statusValue) {
                    $key = 'exclude_status_' . $index;
                    $placeholders[] = ':' . $key;
                    $params[$key] = strtolower($statusValue);
                }
                if ($placeholders !== []) {
                    $parts[] = 'LOWER(m.status) NOT IN (' . implode(', ', $placeholders) . ')';
                }
            }
        }
        if (!empty($filters['role'])) {
            $parts[] = 'EXISTS (SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = m.user_id AND r.name = :role)';
            $params['role'] = $filters['role'];
        }

        $createdRange = trim((string) ($filters['created_range'] ?? ''));
        $createdFromInput = trim((string) ($filters['created_from'] ?? ''));
        $createdToInput = trim((string) ($filters['created_to'] ?? ''));
        $createdFrom = null;
        $createdTo = null;
        if ($createdFromInput !== '') {
            $parsed = DateTimeImmutable::createFromFormat('Y-m-d', $createdFromInput);
            if ($parsed instanceof DateTimeImmutable) {
                $createdFrom = $parsed->format('Y-m-d');
            }
        }
        if ($createdToInput !== '') {
            $parsed = DateTimeImmutable::createFromFormat('Y-m-d', $createdToInput);
            if ($parsed instanceof DateTimeImmutable) {
                $createdTo = $parsed->format('Y-m-d');
            }
        }
        if ($createdRange !== '' && !$createdFrom && !$createdTo) {
            $today = new DateTimeImmutable('today');
            $createdFrom = match ($createdRange) {
                '7d' => $today->modify('-7 days')->format('Y-m-d'),
                '30d' => $today->modify('-30 days')->format('Y-m-d'),
                '90d' => $today->modify('-90 days')->format('Y-m-d'),
                '1y' => $today->modify('-1 year')->format('Y-m-d'),
                'this_year' => $today->modify('first day of January')->format('Y-m-d'),
                default => null,
            };
        }
        if ($createdFrom) {
            $parts[] = 'm.created_at >= :created_from';
            $params['created_from'] = $createdFrom . ' 00:00:00';
        }
        if ($createdTo) {
            $parts[] = 'm.created_at <= :created_to';
            $params['created_to'] = $createdTo . ' 23:59:59';
        }

        // "Renewals" summary card filter: members with a paid membership order
        // this calendar month. Mirrors the renewals_this_month stat query so the
        // card can filter the list, not just count. Guarded on orders.member_id
        // existing, same as the stat.
        if (($filters['renewed'] ?? '') === 'this_month' && self::hasOrderColumn($pdo, 'member_id')) {
            $params['renewed_start'] = (new DateTimeImmutable('first day of this month'))->setTime(0, 0, 0)->format('Y-m-d H:i:s');
            $params['renewed_end'] = (new DateTimeImmutable('last day of this month'))->setTime(23, 59, 59)->format('Y-m-d H:i:s');
            $parts[] = "EXISTS (SELECT 1 FROM orders o WHERE o.member_id = m.id AND o.order_type = 'membership' AND o.status = 'paid' AND o.paid_at BETWEEN :renewed_start AND :renewed_end)";
        }

        // "Renewed within" custom date range: members with a paid membership
        // payment whose paid_at falls in the window. Same definition as the
        // "Renewals" card (any paid membership order counts as a renewal), just
        // with admin-chosen bounds. Either bound may be supplied on its own.
        $renewedFromInput = trim((string) ($filters['renewed_from'] ?? ''));
        $renewedToInput = trim((string) ($filters['renewed_to'] ?? ''));
        $renewedFrom = null;
        $renewedTo = null;
        if ($renewedFromInput !== '') {
            $parsed = DateTimeImmutable::createFromFormat('Y-m-d', $renewedFromInput);
            if ($parsed instanceof DateTimeImmutable) {
                $renewedFrom = $parsed->format('Y-m-d');
            }
        }
        if ($renewedToInput !== '') {
            $parsed = DateTimeImmutable::createFromFormat('Y-m-d', $renewedToInput);
            if ($parsed instanceof DateTimeImmutable) {
                $renewedTo = $parsed->format('Y-m-d');
            }
        }
        if (($renewedFrom || $renewedTo) && self::hasOrderColumn($pdo, 'member_id')) {
            $renewedConds = ['o.member_id = m.id', "o.order_type = 'membership'", "o.status = 'paid'"];
            if ($renewedFrom) {
                $renewedConds[] = 'o.paid_at >= :renewed_from';
                $params['renewed_from'] = $renewedFrom . ' 00:00:00';
            }
            if ($renewedTo) {
                $renewedConds[] = 'o.paid_at <= :renewed_to';
                $params['renewed_to'] = $renewedTo . ' 23:59:59';
            }
            $parts[] = 'EXISTS (SELECT 1 FROM orders o WHERE ' . implode(' AND ', $renewedConds) . ')';
        }

        $prefList = self::normalizeDirectoryPreferences($filters['directory_prefs'] ?? []);
        if ($prefList !== []) {
            $prefConditions = [];
            foreach ($prefList as $letter) {
                $column = self::directoryPreferenceMap()[$letter] ?? null;
                if ($column) {
                    $prefConditions[] = "m.$column = 1";
                }
            }
            if ($prefConditions) {
                $parts[] = '(' . implode(' OR ', $prefConditions) . ')';
            }
        }

        if (!empty($filters['vehicle_type'])) {
            $value = strtolower($filters['vehicle_type']);
            if (in_array($value, ['bike', 'trike', 'sidecar', 'trailer'], true)) {
                self::addVehicleExistsCondition($parts, $params, ['mv.vehicle_type = :vehicle_type'], ['vehicle_type' => $value]);
            }
        }
        if (!empty($filters['vehicle_make'])) {
            $value = '%' . mb_strtolower((string) $filters['vehicle_make']) . '%';
            self::addVehicleExistsCondition($parts, $params, ['LOWER(mv.make) LIKE :vehicle_make'], ['vehicle_make' => $value]);
        }
        if (!empty($filters['vehicle_model'])) {
            $value = '%' . mb_strtolower((string) $filters['vehicle_model']) . '%';
            self::addVehicleExistsCondition($parts, $params, ['LOWER(mv.model) LIKE :vehicle_model'], ['vehicle_model' => $value]);
        }

        if (!empty($filters['vehicle_year_exact'])) {
            $year = (int) $filters['vehicle_year_exact'];
            $condition = '(mv.year_exact = :vehicle_year_exact OR (mv.year_from IS NOT NULL AND mv.year_to IS NOT NULL AND mv.year_from <= :vehicle_year_exact AND mv.year_to >= :vehicle_year_exact))';
            self::addVehicleExistsCondition($parts, $params, [$condition], ['vehicle_year_exact' => $year]);
        }

        $rangeConditions = [];
        if (isset($filters['vehicle_year_from']) && $filters['vehicle_year_from'] !== '') {
            $from = (int) $filters['vehicle_year_from'];
            $rangeConditions[] = '(COALESCE(mv.year_exact, mv.year_from, mv.year_to) >= :vehicle_year_from)';
            $params['vehicle_year_from'] = $from;
        }
        if (isset($filters['vehicle_year_to']) && $filters['vehicle_year_to'] !== '') {
            $to = (int) $filters['vehicle_year_to'];
            $rangeConditions[] = '(COALESCE(mv.year_exact, mv.year_from, mv.year_to) <= :vehicle_year_to)';
            $params['vehicle_year_to'] = $to;
        }
        if ($rangeConditions !== []) {
            self::addVehicleExistsCondition($parts, $params, $rangeConditions);
        }

        foreach (['trike', 'trailer', 'sidecar'] as $type) {
            $key = 'has_' . $type;
            $value = isset($filters[$key]) ? filter_var($filters[$key], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : null;
            if ($value === true) {
                self::addVehicleExistsCondition($parts, $params, ["mv.vehicle_type = :vehicle_type_{$type}"], ["vehicle_type_{$type}" => $type]);
            }
        }

        // Historic rego is a member-level flag (members.is_historic) — no JOIN to vehicles needed.
        if (isset($filters['has_historic_rego'])) {
            $value = filter_var($filters['has_historic_rego'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($value === true) {
                $parts[] = 'm.is_historic = 1';
            }
        }

        // Wings magazine preference (members.wings_preference). Whitelisted values only.
        // 'printed' is a convenience value meaning "needs a physical copy" — i.e.
        // print OR both — since everyone now receives the email PDF regardless.
        if (!empty($filters['wings_preference'])) {
            $wp = strtolower((string) $filters['wings_preference']);
            if ($wp === 'printed') {
                $parts[] = "LOWER(m.wings_preference) IN ('print', 'both')";
            } elseif (in_array($wp, ['digital', 'print', 'both'], true)) {
                $parts[] = 'LOWER(m.wings_preference) = :wings_preference';
                $params['wings_preference'] = $wp;
            }
        }

        return implode(' AND ', $parts);
    }

    private static function bindParams(\PDOStatement $stmt, array $params): void
    {
        foreach ($params as $key => $value) {
            $stmt->bindValue(':' . $key, $value);
        }
    }

    private static function memberNumberExpression(PDO $pdo): string
    {
        $suffixExists = self::hasMemberColumn($pdo, 'member_number_suffix');
        $suffixPart = $suffixExists
            ? 'CASE WHEN m.member_number_suffix > 0 THEN CONCAT(".", m.member_number_suffix) ELSE "" END'
            : "''";
        if (!self::hasMemberColumn($pdo, 'member_number_base')) {
            if (self::hasMemberNumberColumn($pdo)) {
                return 'm.member_number';
            }
            return 'm.id';
        }
        $combined = 'CONCAT(m.member_number_base, ' . $suffixPart . ')';
        if (self::hasMemberNumberColumn($pdo)) {
            return 'COALESCE(m.member_number, ' . $combined . ')';
        }
        return $combined;
    }

    private static function buildOrderClause(array $filters, PDO $pdo): string
    {
        $sortBy = strtolower(trim((string) ($filters['sort_by'] ?? 'created')));
        if ($sortBy === 'member_id') {
            $sortBy = 'member_number';
        }
        $direction = strtolower(trim((string) ($filters['sort_dir'] ?? 'desc'))) === 'asc' ? 'ASC' : 'DESC';

        $memberNumberBase = self::hasMemberColumn($pdo, 'member_number_base') ? 'm.member_number_base' : null;
        $memberNumberOrder = $memberNumberBase
            ?: (self::hasMemberNumberColumn($pdo) ? 'm.member_number' : 'm.id');
        $memberNumberSuffix = self::hasMemberColumn($pdo, 'member_number_suffix') ? 'm.member_number_suffix' : null;

        if ($sortBy === 'member') {
            return 'COALESCE(fm.last_name, m.last_name) ' . $direction
                . ', COALESCE(fm.first_name, m.first_name) ' . $direction
                . ', CASE WHEN m.full_member_id IS NULL THEN 0 ELSE 1 END ASC'
                . ', m.last_name ' . $direction
                . ', m.first_name ' . $direction
                . ', m.id DESC';
        }

        $map = [
            'chapter' => ['c.name', 'm.last_name', 'm.first_name'],
            'status' => ['LOWER(m.status)', 'm.last_name', 'm.first_name'],
            'created' => ['m.created_at'],
            'member_number' => array_values(array_filter([$memberNumberOrder, $memberNumberSuffix])),
            'id' => ['m.id'],
        ];

        $columns = $map[$sortBy] ?? $map['created'];
        $parts = [];
        foreach ($columns as $column) {
            $parts[] = $column . ' ' . $direction;
        }

        $parts[] = 'm.id DESC';
        return implode(', ', $parts);
    }

    private static function countMembers(string $whereClause, array $params): int
    {
        $pdo = Database::connection();
        $sql = 'SELECT COUNT(*) FROM members m';
        if ($whereClause !== '') {
            $sql .= ' WHERE ' . $whereClause;
        }
        $stmt = $pdo->prepare($sql);
        self::bindParams($stmt, $params);
        $stmt->execute();
        return (int) $stmt->fetchColumn();
    }

    private static function addVehicleExistsCondition(array &$parts, array &$params, array $conditions, array $extraParams = []): void
    {
        if ($conditions === []) {
            return;
        }
        $clause = 'EXISTS (SELECT 1 FROM member_vehicles mv WHERE mv.member_id = m.id';
        foreach ($conditions as $condition) {
            $clause .= ' AND ' . $condition;
        }
        $clause .= ')';
        $parts[] = $clause;
        foreach ($extraParams as $key => $value) {
            $params[$key] = $value;
        }
    }

    private static function directoryPreferenceMap(): array
    {
        $map = [];
        foreach (self::directoryPreferences() as $letter => $info) {
            $map[$letter] = $info['column'];
        }
        return $map;
    }

    private static function normalizeDirectoryPreferences($input): array
    {
        if (!is_array($input)) {
            return [];
        }
        $clean = [];
        foreach ($input as $pref) {
            $pref = strtoupper(trim((string) $pref));
            if (isset(self::directoryPreferences()[$pref])) {
                $clean[] = $pref;
            }
        }
        return array_values(array_unique($clean));
    }

    private static function directoryPreferenceCandidates(): array
    {
        return [
            'A' => ['label' => 'Collect motorcycle', 'columns' => ['directory_pref_a_collect_motorcycle', 'assist_ute']],
            'B' => ['label' => 'Accept phone calls', 'columns' => ['directory_pref_b_accept_calls', 'assist_phone']],
            'C' => ['label' => 'Provide bed or tent space', 'columns' => ['directory_pref_c_bed_or_tent', 'assist_bed']],
            'D' => ['label' => 'Provide tools or workshop', 'columns' => ['directory_pref_d_tools_or_workshop', 'assist_tools']],
            'E' => ['label' => 'Exclude Member Directory', 'columns' => ['directory_pref_e_exclude_member_directory', 'exclude_printed']],
            'F' => ['label' => 'Exclude Electronic Directory', 'columns' => ['directory_pref_f_exclude_electronic_directory', 'exclude_electronic']],
        ];
    }

    private static function resolveDirectoryPreferenceColumn(PDO $pdo, array $candidates): ?string
    {
        foreach ($candidates as $column) {
            if (self::hasMemberColumn($pdo, $column)) {
                return $column;
            }
        }
        return null;
    }


    private static function formatMemberNumber(array $member): string
    {
        $base = $member['member_number_base'] ?? null;
        $suffix = $member['member_number_suffix'] ?? 0;
        if ($base === null) {
            return '—';
        }
        return MembershipService::displayMembershipNumber((int) $base, (int) $suffix);
    }
}
