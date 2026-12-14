<?php
namespace App\Services\Mcp;

use App\Services\Database;
use PDO;

/**
 * Member-aware tools: find a member and pull their whole record in one call,
 * and change a member's details the way the admin member screen does
 * (field allowlist, email uniqueness, linked login kept in step).
 *
 * Everything goes through McpDataTools::table() so blocked tables and secret
 * columns stay blocked/redacted, exactly as for get_rows.
 */
class McpMemberTools
{
    private const RELATED_LIMIT = 25;

    /**
     * Related tables shown in get_member, with the column that links them to
     * the member. 'member' = members.id, 'user' = members.user_id,
     * 'email' = members.email. Tables that don't exist on this site are skipped.
     */
    private const RELATED = [
        'membership_periods' => ['member_id', 'member'],
        'memberships' => ['member_id', 'member'],
        'orders' => ['member_id', 'member'],
        'order_items' => null, // via orders, not listed directly
        'store_orders' => ['member_id', 'member'],
        'payments' => ['member_id', 'member'],
        'refunds' => ['member_id', 'member'],
        'store_refunds' => ['member_id', 'member'],
        'member_vehicles' => ['member_id', 'member'],
        'member_bikes' => ['member_id', 'member'],
        'event_rsvps' => ['member_id', 'member'],
        'calendar_event_rsvps' => ['user_id', 'user'],
        'calendar_event_tickets' => ['user_id', 'user'],
        'calendar_orders' => ['user_id', 'user'],
        'agm_registrations' => ['member_id', 'member'],
        'member_profile_change_requests' => ['member_id', 'member'],
        'member_profile_updates' => ['member_id', 'member'],
        'chapter_change_requests' => ['member_id', 'member'],
        'membership_applications' => ['member_id', 'member'],
        'life_members' => ['member_id', 'member'],
        'member_of_year_nominations' => null, // confidential to the configured recipient
    ];

    /**
     * Fields update_member accepts → members column. Aliases match the admin
     * member screen (suburb → city, postcode → postal_code).
     */
    private const UPDATABLE = [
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
        'postal_code' => 'postal_code',
        'country' => 'country',
        'chapter_id' => 'chapter_id',
        'membership_type_id' => 'membership_type_id',
        'member_type' => 'member_type',
        'is_life_member' => 'is_life_member',
        'status' => 'status',
        'wings_preference' => 'wings_preference',
        'australia_presort_code' => 'australia_presort_code',
        'privacy_level' => 'privacy_level',
        'is_historic' => 'is_historic',
        'notes' => 'notes',
        'is_committee' => 'is_committee',
        'is_area_rep' => 'is_area_rep',
        'committee_role' => 'committee_role',
        'committee_private' => 'committee_private',
        'do_not_renew' => 'do_not_renew',
        'directory_pref_a_collect_motorcycle' => 'directory_pref_a_collect_motorcycle',
        'directory_pref_b_accept_calls' => 'directory_pref_b_accept_calls',
        'directory_pref_c_bed_or_tent' => 'directory_pref_c_bed_or_tent',
        'directory_pref_d_tools_or_workshop' => 'directory_pref_d_tools_or_workshop',
        'directory_pref_e_exclude_member_directory' => 'directory_pref_e_exclude_member_directory',
        'directory_pref_f_exclude_electronic_directory' => 'directory_pref_f_exclude_electronic_directory',
    ];

    private const BOOLEAN_FIELDS = ['is_life_member', 'is_historic', 'is_committee', 'is_area_rep', 'committee_private', 'do_not_renew'];
    private const STATUS_MAP = [
        'PENDING' => 'PENDING', 'ACTIVE' => 'ACTIVE', 'EXPIRED' => 'LAPSED', 'LAPSED' => 'LAPSED',
        'CANCELLED' => 'INACTIVE', 'SUSPENDED' => 'INACTIVE', 'INACTIVE' => 'INACTIVE',
    ];

    public static function updatableFields(): array
    {
        return array_keys(self::UPDATABLE);
    }

    // ── Finding a member ──────────────────────────────────────────────────

    /**
     * Resolve the lookup arguments to exactly one member id. When several
     * members match (a name, a shared household email) the candidates are
     * returned instead so the caller can pick.
     *
     * @return array{0: ?int, 1: array} [member id or null, candidates]
     */
    public static function resolve(array $args): array
    {
        $pdo = McpDataTools::pdo();
        $cols = McpDataTools::table('members')['columns'];
        $where = null;
        $params = [];
        if (isset($args['member_id']) && $args['member_id'] !== '') {
            $where = 'm.id = :v';
            $params['v'] = (int) $args['member_id'];
        } elseif (isset($args['member_number']) && trim((string) $args['member_number']) !== '') {
            $num = trim((string) $args['member_number']);
            $parts = [];
            if (isset($cols['member_number'])) {
                $parts[] = 'm.member_number = :n0';
                $params['n0'] = $num;
            }
            if (preg_match('/^(\d+)(?:\.(\d+))?$/', $num, $m) && isset($cols['member_number_base'])) {
                $parts[] = '(m.member_number_base = :n1 AND COALESCE(m.member_number_suffix, 0) = :n2)';
                $params['n1'] = (int) $m[1];
                $params['n2'] = (int) ($m[2] ?? 0);
            }
            if (!$parts) {
                throw new McpToolError('member_number must look like 1234 or 1234.1.');
            }
            $where = '(' . implode(' OR ', $parts) . ')';
        } elseif (isset($args['email']) && trim((string) $args['email']) !== '') {
            $where = 'LOWER(m.email) = LOWER(:v)';
            $params['v'] = trim((string) $args['email']);
        } elseif (isset($args['name']) && trim((string) $args['name']) !== '') {
            $where = "CONCAT_WS(' ', m.first_name, m.last_name) LIKE :v";
            $params['v'] = '%' . addcslashes(trim((string) $args['name']), '%_\\') . '%';
        } else {
            throw new McpToolError('Give one of member_id, member_number, email or name.');
        }
        $numberSql = isset($cols['member_number_base'])
            ? "CONCAT(m.member_number_base, CASE WHEN COALESCE(m.member_number_suffix, 0) > 0 THEN CONCAT('.', m.member_number_suffix) ELSE '' END)"
            : 'NULL';
        $stmt = $pdo->prepare("SELECT m.id, m.first_name, m.last_name, m.email, m.status, m.member_type, {$numberSql} AS member_number FROM members m WHERE {$where} ORDER BY m.id LIMIT 26");
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) === 1) {
            return [(int) $rows[0]['id'], []];
        }
        return [null, $rows];
    }

    // ── get_member ────────────────────────────────────────────────────────

    public static function getMember(array $args): array
    {
        [$memberId, $candidates] = self::resolve($args);
        if ($memberId === null) {
            if (!$candidates) {
                throw new McpToolError('No member matches that.');
            }
            return [
                'found' => false,
                'note' => count($candidates) > 25 ? 'More than 25 members match; narrow the search.' : 'Several members match. Call get_member again with member_id.',
                'candidates' => array_slice($candidates, 0, 25),
            ];
        }
        $pdo = McpDataTools::pdo();
        $limit = max(1, min(100, (int) ($args['limit'] ?? self::RELATED_LIMIT)));

        $member = self::fetchMember($memberId);
        $record = ['found' => true, 'member_id' => $memberId, 'member' => McpDataTools::presentRow('members', $member)];

        // Linked login (users row) and its roles.
        $userId = (int) ($member['user_id'] ?? 0);
        if ($userId > 0 && self::readable('users')) {
            $u = $pdo->prepare('SELECT * FROM users WHERE id = :id');
            $u->execute(['id' => $userId]);
            $userRow = $u->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($userRow) {
                $record['login'] = McpDataTools::presentRow('users', $userRow);
                $r = $pdo->prepare('SELECT r.name FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = :id ORDER BY r.name');
                $r->execute(['id' => $userId]);
                $record['login']['roles'] = $r->fetchAll(PDO::FETCH_COLUMN);
                if (self::readable('user_2fa')) {
                    $t = $pdo->prepare('SELECT enabled_at FROM user_2fa WHERE user_id = :id');
                    $t->execute(['id' => $userId]);
                    $record['login']['two_factor_enabled_at'] = $t->fetchColumn() ?: null;
                }
            }
        }

        // Household: the full member this associate belongs to, and/or the
        // associates attached to this full member.
        $household = [];
        if (!empty($member['full_member_id'])) {
            $household = array_merge($household, self::householdRows('m.id = :v', (int) $member['full_member_id'], 'full member'));
        }
        $household = array_merge($household, self::householdRows('m.full_member_id = :v', $memberId, 'associate'));
        $record['household'] = $household;

        // Chapter and membership type names, for reading convenience.
        if (!empty($member['chapter_id']) && self::readable('chapters')) {
            $c = $pdo->prepare('SELECT * FROM chapters WHERE id = :id');
            $c->execute(['id' => (int) $member['chapter_id']]);
            $record['chapter'] = ($row = $c->fetch(PDO::FETCH_ASSOC)) ? McpDataTools::presentRow('chapters', $row) : null;
        }

        // Related tables.
        $related = [];
        foreach (self::RELATED as $table => $link) {
            if ($link === null || !self::readable($table)) {
                continue;
            }
            [$col, $kind] = $link;
            $value = match ($kind) {
                'member' => $memberId,
                'user' => $userId ?: null,
                default => null,
            };
            $t = McpDataTools::table($table);
            if ($value === null || !isset($t['columns'][$col])) {
                continue;
            }
            $related[$table] = self::recentRows($t, "`{$col}` = :v", ['v' => $value], $limit);
        }
        // Store orders placed under the login but without member_id set.
        if ($userId > 0 && isset($related['store_orders']) && isset(McpDataTools::table('store_orders')['columns']['user_id'])) {
            $seen = array_column($related['store_orders']['rows'], 'id');
            $extra = self::recentRows(McpDataTools::table('store_orders'), '`user_id` = :v AND (`member_id` IS NULL OR `member_id` <> :m)', ['v' => $userId, 'm' => $memberId], $limit);
            foreach ($extra['rows'] as $row) {
                if (!in_array($row['id'], $seen, true)) {
                    $related['store_orders']['rows'][] = $row;
                    $related['store_orders']['total']++;
                }
            }
        }
        $record['related'] = $related;

        // Activity about this member, and emails sent to their address.
        $record['activity'] = self::readable('activity_log')
            ? self::recentRows(McpDataTools::table('activity_log'), '`member_id` = :v', ['v' => $memberId], $limit)
            : null;
        $email = trim((string) ($member['email'] ?? ''));
        if ($email !== '' && self::readable('email_log')) {
            $emailTable = McpDataTools::table('email_log');
            $res = self::recentRows($emailTable, 'LOWER(`recipient`) = LOWER(:v)', ['v' => $email], $limit);
            if (empty($args['include_email_bodies'])) {
                foreach ($res['rows'] as &$row) {
                    unset($row['body']);
                }
                unset($row);
            }
            $record['emails'] = $res;
        }
        $record['note'] = 'Each related list shows the newest ' . $limit . ' rows and its total. Use get_rows or read_log for more.';
        return $record;
    }

    private static function fetchMember(int $memberId): array
    {
        $stmt = McpDataTools::pdo()->prepare('SELECT * FROM members WHERE id = :id');
        $stmt->execute(['id' => $memberId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new McpToolError('No member matches that.');
        }
        return $row;
    }

    private static function householdRows(string $where, int $value, string $relation): array
    {
        $stmt = McpDataTools::pdo()->prepare("SELECT m.id, m.first_name, m.last_name, m.email, m.member_type, m.status, m.chapter_id FROM members m WHERE {$where} ORDER BY m.id");
        $stmt->execute(['v' => $value]);
        return array_map(fn ($r) => ['relation' => $relation] + $r, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private static function readable(string $table): bool
    {
        $schema = McpDataTools::schema();
        return isset($schema[$table]) && McpPolicy::tableAccess($table) !== McpPolicy::ACCESS_BLOCKED;
    }

    /** Newest rows first (by created_at, else primary key) plus the total count. */
    private static function recentRows(array $t, string $where, array $params, int $limit): array
    {
        $pdo = McpDataTools::pdo();
        $order = isset($t['columns']['created_at']) ? '`created_at` DESC' : '';
        if ($t['pk']) {
            $order .= ($order ? ', ' : '') . '`' . $t['pk'][0] . '` DESC';
        }
        $count = $pdo->prepare("SELECT COUNT(*) FROM `{$t['name']}` WHERE {$where}");
        $count->execute($params);
        $stmt = $pdo->prepare("SELECT * FROM `{$t['name']}` WHERE {$where}" . ($order ? " ORDER BY {$order}" : '') . ' LIMIT ' . $limit);
        $stmt->execute($params);
        return [
            'total' => (int) $count->fetchColumn(),
            'rows' => array_map(fn ($r) => McpDataTools::presentRow($t['name'], $r), $stmt->fetchAll(PDO::FETCH_ASSOC)),
        ];
    }

    // ── update_member ─────────────────────────────────────────────────────

    public static function updateMember(array $args, array $ctx): array
    {
        $memberId = (int) ($args['member_id'] ?? 0);
        if ($memberId <= 0) {
            throw new McpToolError('member_id is required (use get_member to find it).');
        }
        $input = $args['changes'] ?? null;
        if (!is_array($input) || !$input) {
            throw new McpToolError('changes must name at least one field.');
        }
        $t = McpDataTools::table('members', true);
        $changes = self::normaliseChanges($input, $t['columns']);
        $dryRun = !empty($args['dry_run']);
        $syncHouseholdChapter = ($args['sync_household_chapter'] ?? true) !== false;

        $pdo = McpDataTools::pdo();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT * FROM members WHERE id = :id FOR UPDATE');
            $stmt->execute(['id' => $memberId]);
            $before = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$before) {
                throw new McpToolError('No member with that id.');
            }

            $diff = [];
            foreach ($changes as $col => $value) {
                $old = $before[$col] ?? null;
                if ((string) ($old ?? '') !== (string) ($value ?? '') || ($old === null) !== ($value === null)) {
                    $diff[$col] = ['from' => $old, 'to' => $value];
                }
            }

            // Email: unique across members (a household may share one), and
            // not already the sign-in of a different user.
            $userId = (int) ($before['user_id'] ?? 0);
            $userChanges = [];
            if (isset($diff['email'])) {
                $newEmail = (string) $diff['email']['to'];
                if ($newEmail !== '') {
                    if (!\App\Services\MemberRepository::isEmailAvailable($newEmail, $memberId)) {
                        throw new McpToolError('That email address is already used by another member.');
                    }
                    if ($userId > 0) {
                        $u = $pdo->prepare('SELECT id FROM users WHERE LOWER(email) = LOWER(:e) AND id <> :id LIMIT 1');
                        $u->execute(['e' => $newEmail, 'id' => $userId]);
                        if ($u->fetchColumn()) {
                            throw new McpToolError('That email address is already the sign-in of another user account.');
                        }
                        $userChanges['email'] = $newEmail;
                    }
                }
            }
            if ($userId > 0 && (isset($diff['first_name']) || isset($diff['last_name']))) {
                $name = trim((string) (($diff['first_name']['to'] ?? $before['first_name']) . ' ' . ($diff['last_name']['to'] ?? $before['last_name'])));
                if ($name !== '') {
                    $userChanges['name'] = $name;
                }
            }

            // Associates follow the full member's chapter (as on the admin screen).
            $associates = [];
            if (isset($diff['chapter_id']) && in_array(strtoupper((string) ($diff['member_type']['to'] ?? $before['member_type'] ?? '')), ['FULL', 'LIFE'], true)) {
                $a = $pdo->prepare('SELECT * FROM members WHERE full_member_id = :id AND id <> :id2 FOR UPDATE');
                $a->execute(['id' => $memberId, 'id2' => $memberId]);
                foreach ($a->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    if ((string) ($row['chapter_id'] ?? '') !== (string) ($diff['chapter_id']['to'] ?? '')) {
                        $associates[] = $row;
                    }
                }
            }

            $result = [
                'dry_run' => $dryRun,
                'member_id' => $memberId,
                'member' => trim(($before['first_name'] ?? '') . ' ' . ($before['last_name'] ?? '')),
                'changes' => $diff,
                'login_changes' => $userChanges ?: null,
                'household_chapter' => $associates
                    ? ($syncHouseholdChapter ? 'Associates moved to the same chapter: ' : 'Not moved (sync_household_chapter false): ') . implode(', ', array_map(fn ($r) => '#' . $r['id'] . ' ' . trim($r['first_name'] . ' ' . $r['last_name']), $associates))
                    : null,
            ];
            if ($dryRun || !$diff) {
                $pdo->rollBack();
                if (!$diff) {
                    $result['note'] = 'Nothing would change.';
                }
                return $result;
            }

            McpDataTools::assertWriteBudget($ctx);
            $sets = [];
            $params = ['id' => $memberId];
            $i = 0;
            foreach ($diff as $col => $pair) {
                $sets[] = "`{$col}` = :s{$i}";
                $params['s' . $i++] = $pair['to'];
            }
            if (isset($t['columns']['updated_at'])) {
                $sets[] = '`updated_at` = NOW()';
            }
            $pdo->prepare('UPDATE members SET ' . implode(', ', $sets) . ' WHERE id = :id LIMIT 1')->execute($params);
            $after = self::fetchMember($memberId);
            McpDataTools::logWrite($ctx, 'mcp.row_updated', 'members', ['id' => $memberId], $before, $after);

            if ($userChanges) {
                $ub = $pdo->prepare('SELECT * FROM users WHERE id = :id FOR UPDATE');
                $ub->execute(['id' => $userId]);
                $userBefore = $ub->fetch(PDO::FETCH_ASSOC);
                if ($userBefore) {
                    $uSets = [];
                    $uParams = ['id' => $userId];
                    foreach ($userChanges as $col => $value) {
                        $uSets[] = "`{$col}` = :{$col}";
                        $uParams[$col] = $value;
                    }
                    if (array_key_exists('updated_at', $userBefore)) {
                        $uSets[] = '`updated_at` = NOW()';
                    }
                    $pdo->prepare('UPDATE users SET ' . implode(', ', $uSets) . ' WHERE id = :id LIMIT 1')->execute($uParams);
                    $ub->execute(['id' => $userId]);
                    McpDataTools::logWrite($ctx, 'mcp.row_updated', 'users', ['id' => $userId], $userBefore, $ub->fetch(PDO::FETCH_ASSOC) ?: null);
                }
            }

            if ($associates && $syncHouseholdChapter) {
                $upd = $pdo->prepare('UPDATE members SET chapter_id = :c WHERE id = :id LIMIT 1');
                foreach ($associates as $row) {
                    $upd->execute(['c' => $diff['chapter_id']['to'], 'id' => (int) $row['id']]);
                    McpDataTools::logWrite($ctx, 'mcp.row_updated', 'members', ['id' => (int) $row['id']], $row, self::fetchMember((int) $row['id']));
                }
            }
            $pdo->commit();
        } catch (McpToolError $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        } catch (\PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw new McpToolError('Update failed: ' . $e->getMessage());
        }
        $result['updated'] = true;
        return $result;
    }

    /** Map friendly field names to columns, validate values. */
    private static function normaliseChanges(array $input, array $columns): array
    {
        $out = [];
        foreach ($input as $field => $value) {
            $field = strtolower(trim((string) $field));
            if (!isset(self::UPDATABLE[$field])) {
                throw new McpToolError("update_member can't change '{$field}'. Fields: " . implode(', ', self::updatableFields()) . '. Use update_row for anything else.');
            }
            if (is_array($value) || is_object($value)) {
                throw new McpToolError("'{$field}' must be a single value.");
            }
            $col = self::UPDATABLE[$field];
            if (!isset($columns[$col])) {
                throw new McpToolError("The members table on this site has no '{$col}' column.");
            }
            if (is_string($value)) {
                $value = trim($value);
            }
            if (in_array($col, self::BOOLEAN_FIELDS, true) || str_starts_with($col, 'directory_pref_')) {
                $value = (int) (bool) $value;
            } elseif ($col === 'status') {
                $mapped = self::STATUS_MAP[strtoupper((string) $value)] ?? null;
                if ($mapped === null) {
                    throw new McpToolError('status must be one of PENDING, ACTIVE, LAPSED, INACTIVE.');
                }
                $value = $mapped;
            } elseif ($col === 'member_type') {
                $value = strtoupper((string) $value);
                if (!in_array($value, ['FULL', 'ASSOCIATE', 'LIFE'], true)) {
                    throw new McpToolError('member_type must be FULL, ASSOCIATE or LIFE.');
                }
            } elseif ($col === 'email') {
                if ($value !== '' && $value !== null && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
                    throw new McpToolError('That is not a valid email address.');
                }
            } elseif ($col === 'date_of_birth') {
                if ($value !== '' && $value !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $value)) {
                    throw new McpToolError('date_of_birth must be YYYY-MM-DD.');
                }
            } elseif (in_array($col, ['chapter_id', 'membership_type_id'], true)) {
                $value = ($value === '' || $value === null) ? null : (int) $value;
            }
            if ($value === '') {
                $value = null;
            }
            if (isset($out[$col]) && $out[$col] !== $value) {
                throw new McpToolError("Two fields set '{$col}' to different values.");
            }
            $out[$col] = $value;
        }
        if (isset($out['city']) && isset($columns['suburb'])) {
            $out['suburb'] = $out['city'];
        }
        // Referenced rows must exist.
        foreach (['chapter_id' => 'chapters', 'membership_type_id' => 'membership_types'] as $col => $table) {
            if (isset($out[$col])) {
                $s = McpDataTools::pdo()->prepare("SELECT 1 FROM `{$table}` WHERE id = :id");
                $s->execute(['id' => $out[$col]]);
                if (!$s->fetchColumn()) {
                    throw new McpToolError("No {$table} row with id {$out[$col]}.");
                }
            }
        }
        return $out;
    }
}
