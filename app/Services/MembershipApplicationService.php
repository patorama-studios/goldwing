<?php
namespace App\Services;

use PDO;
use Throwable;

/**
 * Approving a membership application: member number, application status,
 * membership period + order, member login, associate sub-application and the
 * payment-instructions email.
 *
 * Shared by the Applications page (admin/index.php?page=applications) and by
 * every admin path that sets an applicant's status to Active
 * (admin/members/actions.php) — setting a pending applicant to Active IS
 * approving them, so both run exactly this code.
 */
class MembershipApplicationService
{
    /**
     * The member's application still awaiting a decision (status PENDING),
     * newest first, or null.
     */
    public static function pendingApplicationFor(int $memberId): ?array
    {
        if ($memberId <= 0) {
            return null;
        }
        $stmt = Database::connection()->prepare('SELECT id, member_id, member_type, status FROM membership_applications WHERE member_id = :member_id AND status = "PENDING" ORDER BY id DESC LIMIT 1');
        $stmt->execute(['member_id' => $memberId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * The member's current Member ID as typed in the approval dialog
     * (e.g. "1725" or "1725.2"), or '' when none has been assigned yet.
     */
    public static function currentMemberNumberInput(int $memberId): string
    {
        $stmt = Database::connection()->prepare('SELECT member_number_base, member_number_suffix FROM members WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $memberId]);
        $m = $stmt->fetch(PDO::FETCH_ASSOC);
        $base = (int) ($m['member_number_base'] ?? 0);
        if ($base <= 0) {
            return '';
        }
        $suffix = (int) ($m['member_number_suffix'] ?? 0);
        return $suffix > 0 ? $base . '.' . $suffix : (string) $base;
    }

    /**
     * An admin set $memberId to Active. If they have an application still
     * awaiting approval, that IS the approval: run approve() with the Member
     * ID already on their record. Returns null when there is no pending
     * application (the caller does its plain status update), otherwise the
     * approve() result — the caller must NOT then also write the status.
     *
     * With payment recorded the member ends up ACTIVE via the normal
     * activation path (same period/date logic as the Applications page).
     * Without it, they stay PENDING with a pending order and are sent the
     * payment instructions, exactly as an approval from the Applications page.
     */
    public static function approveOnActivate(int $memberId, array $user): ?array
    {
        $application = self::pendingApplicationFor($memberId);
        if (!$application) {
            return null;
        }
        $memberNumber = self::currentMemberNumberInput($memberId);
        if ($memberNumber === '') {
            return [
                'ok' => false,
                'alerts' => [['type' => 'error', 'message' => 'This member has a membership application awaiting approval. Setting them to Active approves it, which needs a Member ID — assign one first (or approve from Applications).']],
                'payment_needed' => false,
                'member_id' => $memberId,
            ];
        }
        $result = self::approve((int) $application['id'], $memberNumber, $user);
        if ($result['ok']) {
            ActivityLogger::log('admin', $user['id'] ?? null, $memberId, 'membership.application_approved_via_status', [
                'application_id' => (int) $application['id'],
                'member_number' => $memberNumber,
                'payment_needed' => $result['payment_needed'],
            ]);
        }
        return $result;
    }

    /** Join an approve() result's alerts into one flash line. */
    public static function alertsText(array $result): string
    {
        return implode(' ', array_map(fn ($a) => (string) ($a['message'] ?? ''), $result['alerts'] ?? []));
    }

    /**
     * Approve application $appId, giving the member the Member ID in
     * $memberNumberInput. $user is the acting admin (needs 'id').
     *
     * Returns ['ok' => bool, 'alerts' => [['type','message'],...],
     *          'payment_needed' => bool, 'member_id' => int].
     */
    public static function approve(int $appId, string $memberNumberInput, array $user): array
    {
        $pdo = Database::connection();
        $alerts = [];
        $stmt = $pdo->prepare('SELECT status, member_id, member_type, notes FROM membership_applications WHERE id = :id');
        $stmt->execute(['id' => $appId]);
        $row = $stmt->fetch();
        $memberNumberInput = trim((string) $memberNumberInput);
        $parsedMemberNumber = $memberNumberInput !== ''
          ? MembershipService::parseMemberNumberString($memberNumberInput)
          : null;
        if (!$row) {
          $alerts[] = ['type' => 'error', 'message' => 'Application not found.'];
        } elseif ($row['status'] === 'APPROVED') {
          $alerts[] = ['type' => 'error', 'message' => 'Application already approved.'];
        } elseif (!$parsedMemberNumber) {
          $alerts[] = ['type' => 'error', 'message' => 'Enter a valid Member ID before approving (e.g. 1234 for a Full member or 1234.2 for an Associate).'];
        } else {
          $dupStmt = $pdo->prepare('SELECT id FROM members WHERE member_number_base = :base AND member_number_suffix = :suffix AND id <> :self LIMIT 1');
          $dupStmt->execute([
            'base' => $parsedMemberNumber['base'],
            'suffix' => $parsedMemberNumber['suffix'],
            'self' => (int) $row['member_id'],
          ]);
          if ($dupStmt->fetchColumn()) {
            $alerts[] = ['type' => 'error', 'message' => 'Member ID ' . $parsedMemberNumber['display'] . ' is already used by another member. Pick a different number.'];
            return ['ok' => false, 'alerts' => $alerts, 'payment_needed' => false, 'member_id' => (int) $row['member_id']];
          }

          $memberNumberColumns = 'member_number_base = :base, member_number_suffix = :suffix';
          $memberNumberParams = [
            'base' => $parsedMemberNumber['base'],
            'suffix' => $parsedMemberNumber['suffix'],
            'id' => (int) $row['member_id'],
          ];
          if (MemberRepository::hasMemberNumberColumn($pdo)) {
            $memberNumberColumns .= ', member_number = :member_number';
            $memberNumberParams['member_number'] = $parsedMemberNumber['display'];
          }
          $pdo->prepare('UPDATE members SET ' . $memberNumberColumns . ' WHERE id = :id')->execute($memberNumberParams);

          $stmt = $pdo->prepare('UPDATE membership_applications SET status = "APPROVED", approved_by = :user_id, approved_at = NOW(), rejected_by = NULL, rejected_at = NULL, rejection_reason = NULL WHERE id = :id');
          $stmt->execute(['user_id' => $user['id'], 'id' => $appId]);

          $notes = json_decode($row['notes'] ?? '', true);
          if (!is_array($notes)) {
            $notes = [];
          }
          $term = '1Y';
          if ($row['member_type'] === 'ASSOCIATE') {
            $term = strtoupper(trim((string) ($notes['membership']['associate']['period_key'] ?? $term)));
          } else {
            $term = strtoupper(trim((string) ($notes['membership']['full']['period_key'] ?? $term)));
          }
          if ($term === '' && $row['member_type'] === 'LIFE') {
            $term = 'LIFE';
          }
          $stmt = $pdo->prepare("SELECT id, stripe_payment_id FROM payments WHERE member_id = :member_id AND type = 'membership' AND status = 'PAID' ORDER BY created_at DESC LIMIT 1");
          $stmt->execute(['member_id' => $row['member_id']]);
          $paidPayment = $stmt->fetch();
          $paymentKey = '';
          if ($paidPayment) {
            $paymentKey = trim((string) ($paidPayment['stripe_payment_id'] ?? ''));
            if ($paymentKey === '' && !empty($paidPayment['id'])) {
              $paymentKey = 'manual-' . $paidPayment['id'];
            }
          }

          // A payment made during signup already created a membership order with
          // no period attached yet. Adopt it below instead of creating a second
          // order. If it was paid by card at signup, that counts as payment
          // recorded — don't email a "pay now" link to someone who already paid.
          $stmt = $pdo->prepare("SELECT * FROM orders WHERE member_id = :member_id AND order_type = 'membership' AND membership_period_id IS NULL AND status <> 'cancelled' ORDER BY id DESC LIMIT 1");
          $stmt->execute(['member_id' => $row['member_id']]);
          $existingOrder = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
          $cardPaidAtSignup = $existingOrder && ($existingOrder['payment_status'] ?? '') === 'accepted';

          // Reuse an unpaid pending period the member already has (e.g. one an
          // admin created by editing the renewal date before approving) rather
          // than minting a second one beside it and leaving it behind.
          $periodId = MembershipService::findReusablePendingPeriod(
            (int) $row['member_id'],
            $existingOrder ? (int) $existingOrder['id'] : null
          );
          if ($periodId > 0) {
            MembershipService::resetPendingPeriod($periodId, $term, date('Y-m-d'));
          } else {
            $periodId = MembershipService::createMembershipPeriod((int) $row['member_id'], $term, date('Y-m-d'));
          }

          $stmt = $pdo->prepare('SELECT first_name, last_name, email, phone FROM members WHERE id = :id');
          $stmt->execute(['id' => $row['member_id']]);
          $memberRow = $stmt->fetch();
          $memberMeta = [];
          if ($memberRow) {
            $stmt = $pdo->prepare('SELECT member_number_base, chapter_id, address_line1, address_line2, city, state, postal_code, country, privacy_level, assist_ute, assist_phone, assist_bed, assist_tools, exclude_printed, exclude_electronic FROM members WHERE id = :id');
            $stmt->execute(['id' => $row['member_id']]);
            $memberMeta = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
          }

          if (!empty($memberRow['email'])) {
            $stmt = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
            $stmt->execute(['email' => $memberRow['email']]);
            $existingUser = $stmt->fetch();
            if (!$existingUser) {
              $tempPassword = bin2hex(random_bytes(4));
              $stmt = $pdo->prepare('INSERT INTO users (member_id, name, email, password_hash, is_active, created_at) VALUES (:member_id, :name, :email, :hash, 1, NOW())');
              $stmt->execute([
                'member_id' => $row['member_id'],
                'name' => 'Member',
                'email' => $memberRow['email'],
                'hash' => password_hash($tempPassword, PASSWORD_DEFAULT),
              ]);
              $newUserId = (int) $pdo->lastInsertId();
              $stmt = $pdo->prepare('UPDATE members SET user_id = :user_id WHERE id = :member_id');
              $stmt->execute(['user_id' => $newUserId, 'member_id' => $row['member_id']]);
              $stmt = $pdo->prepare('INSERT INTO user_roles (user_id, role_id) SELECT :user_id, id FROM roles WHERE name = "member"');
              $stmt->execute(['user_id' => $newUserId]);
              if (SettingsService::getGlobal('accounts.audit_role_changes', true)) {
                AuditService::log($user['id'], 'role_assign', 'Assigned member role to user #' . $newUserId);
              }

              $token = bin2hex(random_bytes(32));
              $tokenHash = hash('sha256', $token);
              $stmt = $pdo->prepare('INSERT INTO password_resets (user_id, token_hash, expires_at, created_at, ip_address) VALUES (:user_id, :token_hash, DATE_ADD(NOW(), INTERVAL 1 HOUR), NOW(), :ip)');
              $stmt->execute([
                'user_id' => $newUserId,
                'token_hash' => $tokenHash,
                'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
              ]);
              $resetLink = BaseUrlService::emailLink('/member/reset_password_confirm.php?token=' . urlencode($token));
              NotificationService::dispatch('member_set_password', [
                'primary_email' => $memberRow['email'],
                'admin_emails' => NotificationService::getAdminEmails(),
                'reset_link' => NotificationService::escape($resetLink),
                'first_name' => NotificationService::escape(trim((string) ($memberRow['first_name'] ?? ''))),
              ]);
            }
          }

          $paymentMethodRaw = strtolower(trim((string) ($notes['payment_method'] ?? 'card')));
          $paymentMethod = $paymentMethodRaw === 'bank_transfer' ? 'bank_transfer' : 'stripe';
          $currency = strtoupper((string) ($notes['membership']['currency'] ?? 'AUD'));
          $totalCents = (int) ($notes['membership']['total_cents'] ?? 0);
          if ($totalCents <= 0) {
            $totalCents = (int) ($notes['membership']['full']['price_cents'] ?? 0);
            $totalCents += (int) ($notes['membership']['associate']['price_cents'] ?? 0);
          }
          $amount = round($totalCents / 100, 2);
          $paymentRecorded = $cardPaidAtSignup || (bool) $paidPayment || $amount <= 0;
          $paymentStatus = $paymentRecorded ? 'accepted' : 'pending';
          $fulfillmentStatus = $paymentRecorded ? 'active' : 'pending';

          $items = [];
          $fullSelected = !empty($notes['membership']['full_selected']);
          $associateSelected = !empty($notes['membership']['associate_selected']) || !empty($notes['membership']['associate_add']);
          $associateAdd = trim((string) ($notes['membership']['associate_add'] ?? 'no'));
          $fullTerm = $term;
          $associateTerm = $term;
          if ($fullSelected) {
            $fullTerm = strtoupper((string) ($notes['membership']['full']['period_key'] ?? $term));
            $fullAmount = (int) ($notes['membership']['full']['price_cents'] ?? 0);
            $items[] = [
              'product_id' => null,
              'name' => 'Full membership ' . $fullTerm,
              'quantity' => 1,
              'unit_price' => round($fullAmount / 100, 2),
              'is_physical' => 0,
            ];
          }
          if ($associateSelected) {
            $associateTerm = strtoupper((string) ($notes['membership']['associate']['period_key'] ?? $term));
            $associateAmount = (int) ($notes['membership']['associate']['price_cents'] ?? 0);
            $items[] = [
              'product_id' => null,
              'name' => 'Associate membership ' . $associateTerm,
              'quantity' => 1,
              'unit_price' => round($associateAmount / 100, 2),
              'is_physical' => 0,
            ];
          }
          if (!$items) {
            $items[] = [
              'product_id' => null,
              'name' => 'Membership ' . $term,
              'quantity' => 1,
              'unit_price' => $amount,
              'is_physical' => 0,
            ];
          }

          $associateMemberId = null;
          $associatePeriodId = null;
          $associateDetails = is_array($notes['associate'] ?? null) ? $notes['associate'] : [];
          $associateFirst = trim((string) ($associateDetails['first_name'] ?? ''));
          $associateLast = trim((string) ($associateDetails['last_name'] ?? ''));
          $associateEmail = trim((string) ($associateDetails['email'] ?? ''));
          $associatePhone = trim((string) ($associateDetails['phone'] ?? ''));
          $associateDob = trim((string) ($associateDetails['date_of_birth'] ?? '')) ?: null;
          $associateAddressDiff = strtolower(trim((string) ($associateDetails['address_diff'] ?? '')));
          $associateAddressLine1 = trim((string) ($associateDetails['address_line1'] ?? ''));
          $associateCity = trim((string) ($associateDetails['city'] ?? ''));
          $associateState = trim((string) ($associateDetails['state'] ?? ''));
          $associatePostalCode = trim((string) ($associateDetails['postal_code'] ?? ''));
          $associateCountry = trim((string) ($associateDetails['country'] ?? ''));
          $associateVehicles = $notes['vehicles']['associate'] ?? [];
          if (!is_array($associateVehicles)) {
            $associateVehicles = [];
          }

          if ($associateSelected && $associateAdd === 'yes') {
            if ($associateEmail === '' || !filter_var($associateEmail, FILTER_VALIDATE_EMAIL)) {
              $alerts[] = ['type' => 'error', 'message' => 'Associate member email is required and must be unique.'];
              $associateAdd = 'no';
            } elseif (!MemberRepository::isEmailAvailable($associateEmail)) {
              $alerts[] = ['type' => 'error', 'message' => 'Associate member email is already linked to another member.'];
              $associateAdd = 'no';
            }
          }

          if ($associateSelected && $associateAdd === 'yes' && ($associateFirst !== '' || $associateLast !== '')) {
            $existingAssociateId = null;
            $nameKey = strtolower(trim($associateFirst . ' ' . $associateLast));
            if ($nameKey !== '') {
              $stmt = $pdo->prepare('SELECT id FROM members WHERE full_member_id = :full_member_id AND LOWER(CONCAT(first_name, " ", last_name)) = :name LIMIT 1');
              $stmt->execute([
                'full_member_id' => $row['member_id'],
                'name' => $nameKey,
              ]);
              $existingAssociateId = (int) ($stmt->fetchColumn() ?: 0);
            }
            if ($existingAssociateId <= 0 && $associateEmail !== '') {
              $stmt = $pdo->prepare('SELECT id FROM members WHERE full_member_id = :full_member_id AND LOWER(email) = :email LIMIT 1');
              $stmt->execute([
                'full_member_id' => $row['member_id'],
                'email' => strtolower($associateEmail),
              ]);
              $existingAssociateId = (int) ($stmt->fetchColumn() ?: 0);
            }

            // One associate per member: an approval never spawns a second one —
            // the admin unlinks the current associate and re-approves.
            $associateSlotHolder = $existingAssociateId > 0
              ? null
              : MemberRepository::activeAssociateFor((int) $row['member_id']);
            if ($existingAssociateId > 0) {
              $associateMemberId = $existingAssociateId;
            } elseif ($associateSlotHolder) {
              $alerts[] = ['type' => 'error', 'message' => 'Associate not added for ' . trim($associateFirst . ' ' . $associateLast) . '. ' . MemberRepository::associateSlotMessage($associateSlotHolder)];
            } else {
              $stmt = $pdo->prepare('SELECT MAX(member_number_suffix) as max_suffix FROM members WHERE full_member_id = :full_id');
              $stmt->execute(['full_id' => $row['member_id']]);
              $suffixRow = $stmt->fetch();
              $maxSuffix = (int) ($suffixRow['max_suffix'] ?? 0);
              $suffixStart = (int) SettingsService::getGlobal('membership.associate_suffix_start', 1);
              $associateSuffix = max($maxSuffix, $suffixStart - 1) + 1;
              $memberNumberBase = (int) ($memberMeta['member_number_base'] ?? 0);
              if ($memberNumberBase <= 0) {
                $stmt = $pdo->prepare('SELECT member_number_base FROM members WHERE id = :id');
                $stmt->execute(['id' => $row['member_id']]);
                $memberNumberBase = (int) ($stmt->fetchColumn() ?: 0);
              }

              $useAssociateAddress = $associateAddressDiff === 'yes';
              $addressLine1 = $useAssociateAddress ? $associateAddressLine1 : (string) ($memberMeta['address_line1'] ?? '');
              $addressLine2 = $useAssociateAddress ? '' : (string) ($memberMeta['address_line2'] ?? '');
              $city = $useAssociateAddress ? $associateCity : (string) ($memberMeta['city'] ?? '');
              $state = $useAssociateAddress ? $associateState : (string) ($memberMeta['state'] ?? '');
              $postal = $useAssociateAddress ? $associatePostalCode : (string) ($memberMeta['postal_code'] ?? '');
              $country = $useAssociateAddress ? $associateCountry : (string) ($memberMeta['country'] ?? '');
              if ($country === '') {
                $country = 'Australia';
              }

              $hasDobColumn = MemberRepository::hasMemberColumn($pdo, 'date_of_birth');
              $dobColumnSql = $hasDobColumn ? ', date_of_birth' : '';
              $dobValueSql = $hasDobColumn ? ', :date_of_birth' : '';
              $stmt = $pdo->prepare('INSERT INTO members (member_type, status, member_number_base, member_number_suffix, full_member_id, chapter_id, first_name, last_name, email, phone' . $dobColumnSql . ', address_line1, address_line2, city, state, postal_code, country, privacy_level, assist_ute, assist_phone, assist_bed, assist_tools, exclude_printed, exclude_electronic, created_at) VALUES ("ASSOCIATE", "PENDING", :base, :suffix, :full_id, :chapter_id, :first_name, :last_name, :email, :phone' . $dobValueSql . ', :address1, :address2, :city, :state, :postal, :country, :privacy, 0, 0, 0, 0, 0, 0, NOW())');
              $associateParams = [
                'base' => $memberNumberBase,
                'suffix' => $associateSuffix,
                'full_id' => $row['member_id'],
                'chapter_id' => $memberMeta['chapter_id'] ?? null,
                'first_name' => $associateFirst,
                'last_name' => $associateLast,
                'email' => $associateEmail !== '' ? $associateEmail : ($memberRow['email'] ?? ''),
                'phone' => $associatePhone !== '' ? $associatePhone : ($memberRow['phone'] ?? null),
                'address1' => $addressLine1 !== '' ? $addressLine1 : null,
                'address2' => $addressLine2 !== '' ? $addressLine2 : null,
                'city' => $city !== '' ? $city : null,
                'state' => $state !== '' ? $state : null,
                'postal' => $postal !== '' ? $postal : null,
                'country' => $country,
                'privacy' => $memberMeta['privacy_level'] ?? 'A',
              ];
              if ($hasDobColumn) {
                $associateParams['date_of_birth'] = $associateDob;
              }
              $stmt->execute($associateParams);
              $associateMemberId = (int) $pdo->lastInsertId();
              if ($associateMemberId > 0 && MemberRepository::hasMemberNumberColumn($pdo)) {
                $memberNumberDisplay = MembershipService::displayMembershipNumber($memberNumberBase, $associateSuffix);
                $stmt = $pdo->prepare('UPDATE members SET member_number = :member_number WHERE id = :id');
                $stmt->execute([
                  'member_number' => $memberNumberDisplay,
                  'id' => $associateMemberId,
                ]);
              }
            }

            if ($associateMemberId) {
              $stmt = $pdo->prepare('SELECT COUNT(*) FROM membership_periods WHERE member_id = :member_id');
              $stmt->execute(['member_id' => $associateMemberId]);
              $hasPeriods = (int) ($stmt->fetchColumn() ?: 0);
              if ($hasPeriods === 0) {
                $associatePeriodId = MembershipService::createMembershipPeriod($associateMemberId, $associateTerm, date('Y-m-d'));
              }
            }
          }

          if ($associateMemberId && $associateVehicles) {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM member_bikes WHERE member_id = :member_id');
            $stmt->execute(['member_id' => $associateMemberId]);
            $hasAssociateBikes = (int) ($stmt->fetchColumn() ?: 0);
            if ($hasAssociateBikes === 0) {
              $bikeColumns = [];
              $bikeHasRego = true;
              $bikeHasColour = false;
              $bikeHasPrimary = false;
              try {
                $bikeColumns = $pdo->query('SHOW COLUMNS FROM member_bikes')->fetchAll(PDO::FETCH_COLUMN, 0);
                $bikeHasRego = in_array('rego', $bikeColumns, true);
                $bikeHasColour = in_array('colour', $bikeColumns, true) || in_array('color', $bikeColumns, true);
                $bikeHasPrimary = in_array('is_primary', $bikeColumns, true);
              } catch (Throwable $e) {
                $bikeColumns = [];
                $bikeHasRego = true;
                $bikeHasColour = false;
                $bikeHasPrimary = false;
              }

              $primarySet = false;
              if ($bikeHasPrimary) {
                $primaryStmt = $pdo->prepare('SELECT 1 FROM member_bikes WHERE member_id = :member_id AND is_primary = 1 LIMIT 1');
                $primaryStmt->execute(['member_id' => $associateMemberId]);
                $primarySet = (bool) $primaryStmt->fetchColumn();
              }

              foreach ($associateVehicles as $vehicle) {
                $make = trim((string) ($vehicle['make'] ?? ''));
                $model = trim((string) ($vehicle['model'] ?? ''));
                $yearValue = trim((string) ($vehicle['year'] ?? ''));
                $year = $yearValue !== '' && is_numeric($yearValue) ? (int) $yearValue : null;
                $rego = trim((string) ($vehicle['rego'] ?? ''));
                $colour = trim((string) ($vehicle['colour'] ?? ($vehicle['color'] ?? '')));
                if (strlen($rego) > 20) {
                  $rego = substr($rego, 0, 20);
                }
                if ($make !== '' && $model !== '') {
                  $columns = ['member_id', 'make', 'model', 'year', 'created_at'];
                  $placeholders = [':member_id', ':make', ':model', ':year', 'NOW()'];
                  $params = [
                    'member_id' => $associateMemberId,
                    'make' => $make,
                    'model' => $model,
                    'year' => $year,
                  ];
                  if ($bikeHasRego) {
                    $columns[] = 'rego';
                    $placeholders[] = ':rego';
                    $params['rego'] = $rego !== '' ? $rego : null;
                  }
                  if ($bikeHasColour && $colour !== '') {
                    if (in_array('colour', $bikeColumns, true)) {
                      $columns[] = 'colour';
                      $placeholders[] = ':colour';
                      $params['colour'] = $colour;
                    } elseif (in_array('color', $bikeColumns, true)) {
                      $columns[] = 'color';
                      $placeholders[] = ':color';
                      $params['color'] = $colour;
                    }
                  }
                  if ($bikeHasPrimary && !$primarySet) {
                    $columns[] = 'is_primary';
                    $placeholders[] = ':is_primary';
                    $params['is_primary'] = 1;
                  }
                  $stmt = $pdo->prepare('INSERT INTO member_bikes (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $placeholders) . ')');
                  $stmt->execute($params);
                  if ($bikeHasPrimary && !$primarySet) {
                    $primarySet = true;
                  }
                }
              }
            }
          }

          $internalNotes = 'Application approval';
          if ($associateMemberId) {
            $internalNotes = json_encode([
              'source' => 'application_approval',
              'associate_member_id' => $associateMemberId,
              'associate_period_id' => $associatePeriodId,
              'membership_selection' => [
                'full_selected' => $fullSelected,
                'associate_selected' => $associateSelected,
                'associate_add' => $associateAdd,
              ],
              'associate_details' => [
                'first_name' => $associateFirst,
                'last_name' => $associateLast,
                'email' => $associateEmail !== '' ? $associateEmail : ($memberRow['email'] ?? ''),
              ],
            ], JSON_UNESCAPED_SLASHES);
          }

          if ($existingOrder) {
            // Adopt the signup order: attach the freshly created period and the
            // associate linkage. Keep its charged total, items and Stripe stamps
            // as-is (the amount actually paid is authoritative).
            $pdo->prepare('UPDATE orders SET membership_period_id = :period_id, internal_notes = :internal, updated_at = NOW() WHERE id = :id')
              ->execute([
                'period_id' => $periodId > 0 ? $periodId : null,
                'internal' => $internalNotes,
                'id' => (int) $existingOrder['id'],
              ]);
            $stmt = $pdo->prepare('SELECT * FROM orders WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => (int) $existingOrder['id']]);
            $order = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
          } else {
            $order = MembershipOrderService::createMembershipOrder((int) $row['member_id'], $periodId, $amount, [
              'payment_method' => $paymentMethod,
              'payment_status' => $paymentStatus,
              'fulfillment_status' => $fulfillmentStatus,
              'currency' => $currency !== '' ? $currency : 'AUD',
              'items' => $items,
              'actor_user_id' => $user['id'] ?? null,
              'term' => $term,
              'admin_notes' => 'Application approval',
              'internal_notes' => $internalNotes,
            ]);
          }
          if ($order && $paymentRecorded) {
            MembershipOrderService::activateMembershipForOrder($order, [
              'payment_reference' => $paymentKey !== '' ? $paymentKey : null,
              'period_id' => $periodId,
              'new_join' => true,
            ]);
            if ($associateMemberId) {
              if ($associatePeriodId) {
                MembershipService::markPaid($associatePeriodId, $paymentKey !== '' ? $paymentKey : ($order['order_number'] ?? ''));
              } else {
                $stmt = $pdo->prepare('UPDATE members SET status = "ACTIVE", updated_at = NOW() WHERE id = :id');
                $stmt->execute(['id' => $associateMemberId]);
              }
            }
          }

          // The order's period is now the member's one live period; drop any
          // other unpaid, unattached pending period so none is left behind.
          $orderPeriodId = (int) ($order['membership_period_id'] ?? 0) ?: (int) $periodId;
          if ($orderPeriodId > 0) {
            $discardedPeriods = MembershipService::discardStrayPendingPeriods((int) $row['member_id'], $orderPeriodId);
            if ($discardedPeriods) {
              ActivityLogger::log('admin', $user['id'] ?? null, (int) $row['member_id'], 'membership.stray_pending_periods_removed', [
                'period_ids' => $discardedPeriods,
                'kept_period_id' => $orderPeriodId,
                'application_id' => $appId,
              ]);
            }
          }

          $paymentNeeded = !$paymentRecorded && $amount > 0;
          if ($paymentNeeded && $order) {
            $paymentLink = BaseUrlService::buildUrl('/member/index.php?page=billing');
            if ($paymentMethod === 'stripe') {
              $priceKey = $row['member_type'] . '_' . $term;
              $prices = SettingsService::getGlobal('payments.membership_prices', []);
              $priceId = is_array($prices) ? ($prices[$priceKey] ?? '') : '';
              $session = null;
              if ($priceId) {
                $session = StripeService::createCheckoutSession($priceId, $memberRow['email'] ?? '', [
                  'period_id' => $periodId,
                  'member_id' => $row['member_id'],
                  'order_id' => $order['id'] ?? null,
                  'order_type' => 'membership',
                ]);
              }
              if ($session && !empty($session['id'])) {
                OrderService::updateStripeSession((int) ($order['id'] ?? 0), $session['id']);
                $paymentLink = $session['url'] ?? $paymentLink;
              }
            }

            $bankInstructions = (string) SettingsService::getGlobal('payments.bank_transfer_instructions', '');
            if (!empty($memberRow['email'])) {
              $approvedFirstName = trim((string) ($memberRow['first_name'] ?? ''));
              NotificationService::dispatch('application_member_approved', [
                'primary_email' => $memberRow['email'],
                'admin_emails' => NotificationService::getAdminEmails(),
                'member_name' => NotificationService::escape($approvedFirstName !== '' ? $approvedFirstName : 'rider'),
                'payment_link' => NotificationService::escape($paymentLink),
                'site_name' => NotificationService::escape((string) SettingsService::getGlobal('site.name', 'Australian Goldwing Association')),
              ]);
              NotificationService::dispatch('membership_order_created', [
                'primary_email' => $memberRow['email'],
                'admin_emails' => NotificationService::getAdminEmails(),
                'member_name' => trim(($memberRow['first_name'] ?? '') . ' ' . ($memberRow['last_name'] ?? '')),
                'order_number' => $order['order_number'] ?? '',
                'payment_link' => NotificationService::escape($paymentLink),
                'payment_method' => $paymentMethod,
                'bank_transfer_instructions' => NotificationService::escape($bankInstructions),
              ]);
            }
            if ($paymentMethod === 'bank_transfer') {
              NotificationService::dispatch('membership_admin_pending_approval', [
                'primary_email' => '',
                'admin_emails' => NotificationService::getAdminEmails(),
                'order_number' => $order['order_number'] ?? '',
                'member_name' => trim(($memberRow['first_name'] ?? '') . ' ' . ($memberRow['last_name'] ?? '')),
              ]);
            }
            if (!empty($memberRow['phone'])) {
              SmsService::send($memberRow['phone'], 'Membership approved. Pay now: ' . $paymentLink);
            }
          }
          AuditService::log($user['id'], 'approve_application', 'Application #' . $appId . ' approved.');
          $alerts[] = [
            'type' => 'success',
            'message' => $paymentNeeded
              ? 'Application approved. Payment instructions sent.'
              : 'Application approved. Payment already recorded; no payment email sent.',
          ];
          return ['ok' => true, 'alerts' => $alerts, 'payment_needed' => $paymentNeeded, 'member_id' => (int) $row['member_id']];
        }
        return ['ok' => false, 'alerts' => $alerts, 'payment_needed' => false, 'member_id' => (int) ($row['member_id'] ?? 0)];
    }
}
