<?php
require_once __DIR__ . '/../../app/bootstrap.php';

use App\Services\Csrf;
use App\Services\AdminMemberAccess;
use App\Services\MembershipService;
use App\Services\MembershipOrderService;
use App\Services\AuditService;
use App\Services\ActivityLogger;
use App\Services\StripeService;
use App\Services\OrderService;
use App\Services\NoticeService;
use App\Services\EventService;
use App\Services\NotificationService;
use App\Services\SmsService;
use App\Services\EmailService;
use App\Services\PaymentSettingsService;
use App\Services\StripeSettingsService;
use App\Services\SettingsService;
use App\Services\MemberRepository;
use App\Services\ChapterRepository;
use App\Services\DomSnapshotService;
use App\Services\BaseUrlService;
use App\Services\MediaService;
use App\Services\OrderAdminService;

require_login();

function orders_member_column(\PDO $pdo): string
{
  static $column = null;
  if ($column !== null) {
    return $column;
  }
  try {
    $stmt = $pdo->query("SHOW COLUMNS FROM orders LIKE 'member_id'");
    if ($stmt && $stmt->fetchColumn()) {
      $column = 'member_id';
      return $column;
    }
    $stmt = $pdo->query("SHOW COLUMNS FROM orders LIKE 'user_id'");
    if ($stmt && $stmt->fetchColumn()) {
      $column = 'user_id';
      return $column;
    }
  } catch (\Throwable $e) {
    // Ignore schema inspection errors.
  }
  $column = '';
  return $column;
}

function orders_payment_status_column(\PDO $pdo): string
{
  static $column = null;
  if ($column !== null) {
    return $column;
  }
  try {
    $stmt = $pdo->query("SHOW COLUMNS FROM orders LIKE 'payment_status'");
    if ($stmt && $stmt->fetchColumn()) {
      $column = 'payment_status';
      return $column;
    }
  } catch (\Throwable $e) {
    // Ignore schema inspection errors.
  }
  $column = 'status';
  return $column;
}

function format_bytes(?int $bytes): string
{
  if ($bytes === null || $bytes <= 0) {
    return 'N/A';
  }
  $units = ['B', 'KB', 'MB', 'GB', 'TB'];
  $idx = 0;
  $size = (float) $bytes;
  while ($size >= 1024 && $idx < count($units) - 1) {
    $size /= 1024;
    $idx += 1;
  }
  return number_format($size, $size >= 10 || $idx === 0 ? 0 : 1) . ' ' . $units[$idx];
}

function directory_size_bytes(string $dir): int
{
  if (!is_dir($dir)) {
    return 0;
  }
  $size = 0;
  $iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
  );
  foreach ($iterator as $fileInfo) {
    if ($fileInfo->isFile()) {
      $size += $fileInfo->getSize();
    }
  }
  return $size;
}

$page = $_GET['page'] ?? 'dashboard';
$page = preg_replace('/[^a-z0-9-]/', '', strtolower($page));
$user = current_user();
$pdo = db();

$permissionMap = [
  'dashboard' => 'admin.dashboard.view',
  'applications' => 'admin.members.view',
  'payments' => 'admin.payments.view',
  'events' => 'admin.events.manage',
  'notices' => 'admin.pages.edit',
  'fallen-wings' => 'admin.pages.view',
  'wings' => 'admin.wings_magazine.manage',
  'media' => 'admin.media_library.manage',
  'reports' => 'admin.logs.view',
  'audit' => 'admin.logs.view',
];
$permissionKey = $permissionMap[$page] ?? 'admin.dashboard.view';
require_permission($permissionKey);

if ($page === 'menus') {
  header('Location: /admin/navigation.php');
  exit;
}
if ($page === 'pages') {
  header('Location: /admin/navigation.php');
  exit;
}
if ($page === 'ai-editor') {
  header('Location: /admin/page-builder');
  exit;
}
if ($page === 'reports') {
  header('Location: /admin/reports/');
  exit;
}
if ($page === 'audit') {
  // Folded into the unified Audit Hub at /admin/audit/.
  header('Location: /admin/audit/');
  exit;
}

$alerts = [];
$baseUrlError = BaseUrlService::validationError();
if ($baseUrlError !== null) {
  $alerts[] = [
    'type' => 'error',
    'message' => 'Email dispatching is paused: ' . $baseUrlError,
  ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!Csrf::verify($_POST['csrf_token'] ?? '')) {
    $alerts[] = ['type' => 'error', 'message' => 'Invalid CSRF token.'];
  } else {
    if ($page === 'media' && ($_POST['action'] ?? '') === 'sync_media_index') {
      if (!current_admin_can('admin.media_library.manage', $user)) {
        $alerts[] = ['type' => 'error', 'message' => 'You do not have permission to sync media.'];
      } else {
        $result = MediaService::syncIndex((int) ($user['id'] ?? 0));
        $alerts[] = [
          'type' => 'success',
          'message' => 'Media index synced. Added ' . ($result['added'] ?? 0) . ' item(s).',
        ];
      }
    }
    if ($page === 'media' && ($_POST['action'] ?? '') === 'delete_media') {
      if (!current_admin_can('admin.media_library.manage', $user)) {
        if (!empty($_POST['ajax'])) {
          header('Content-Type: application/json');
          echo json_encode(['ok' => false, 'error' => 'You do not have permission to delete media.']);
          exit;
        }
        $alerts[] = ['type' => 'error', 'message' => 'You do not have permission to delete media.'];
      } else {
        $mediaId = (int) ($_POST['media_id'] ?? 0);
        $result = $mediaId > 0 ? MediaService::deleteMedia($mediaId, (int) ($user['id'] ?? 0)) : ['ok' => false, 'error' => 'Media not found.'];
        if (!empty($_POST['ajax'])) {
          header('Content-Type: application/json');
          echo json_encode([
            'ok' => !empty($result['ok']),
            'media_id' => $mediaId,
            'error' => $result['error'] ?? null,
          ]);
          exit;
        }
        if (!empty($result['ok'])) {
          $alerts[] = ['type' => 'success', 'message' => 'Media deleted.'];
        } else {
          $alerts[] = ['type' => 'error', 'message' => $result['error'] ?? 'Unable to delete media.'];
        }
      }
    }
    if ($page === 'media' && ($_POST['action'] ?? '') === 'bulk_delete_media') {
      if (!current_admin_can('admin.media_library.manage', $user)) {
        $alerts[] = ['type' => 'error', 'message' => 'You do not have permission to delete media.'];
      } else {
        $ids = array_filter(array_map('intval', (array) ($_POST['media_ids'] ?? [])));
        $bulkId = bin2hex(random_bytes(6));
        $deleted = 0;
        $failed = [];
        foreach ($ids as $mediaId) {
          $result = MediaService::deleteMedia($mediaId, (int) ($user['id'] ?? 0), $bulkId);
          if (!empty($result['ok'])) {
            $deleted += 1;
          } else {
            $failed[] = ['id' => $mediaId, 'reason' => $result['error'] ?? 'Unknown error'];
          }
        }
        $message = 'Bulk delete complete. Deleted ' . $deleted . ', failed ' . count($failed) . '.';
        if ($failed) {
          $message .= ' Failed IDs: ' . implode(', ', array_map(fn($item) => $item['id'] . ' (' . $item['reason'] . ')', $failed));
        }
        $alerts[] = [
          'type' => $failed ? 'error' : 'success',
          'message' => $message,
        ];
      }
    }
    if ($page === 'applications' && isset($_POST['assign_chapter_id'], $_POST['member_id'])) {
      $memberId = (int) $_POST['member_id'];
      $chapterId = $_POST['assign_chapter_id'] !== '' ? (int) $_POST['assign_chapter_id'] : null;
      $stmt = $pdo->prepare('UPDATE members SET chapter_id = :chapter_id WHERE id = :id');
      $stmt->execute(['chapter_id' => $chapterId, 'id' => $memberId]);
      AuditService::log($user['id'], 'assign_chapter', 'Assigned chapter for member #' . $memberId . '.');
      $alerts[] = ['type' => 'success', 'message' => 'Chapter assignment updated.'];
    }
    if ($page === 'applications' && isset($_POST['approve_id'])) {
      $appId = (int) $_POST['approve_id'];
      $stmt = $pdo->prepare('SELECT status, member_id, member_type, notes FROM membership_applications WHERE id = :id');
      $stmt->execute(['id' => $appId]);
      $row = $stmt->fetch();
      $memberNumberInput = trim((string) ($_POST['member_number_input'] ?? ''));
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
          goto approve_application_end;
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
        approve_application_end:
      }
    }
    if ($page === 'applications' && isset($_POST['reject_id'])) {
      $appId = (int) $_POST['reject_id'];
      $reason = substr(trim($_POST['reason'] ?? ''), 0, 255);
      $stmt = $pdo->prepare('SELECT status FROM membership_applications WHERE id = :id');
      $stmt->execute(['id' => $appId]);
      $status = $stmt->fetchColumn();
      if (!$status) {
        $alerts[] = ['type' => 'error', 'message' => 'Application not found.'];
      } elseif ($status === 'APPROVED') {
        $alerts[] = ['type' => 'error', 'message' => 'Approved applications cannot be rejected.'];
      } elseif ($status === 'REJECTED') {
        $alerts[] = ['type' => 'error', 'message' => 'Application already rejected.'];
      } else {
        $stmt = $pdo->prepare('UPDATE membership_applications SET status = "REJECTED", rejected_by = :user_id, rejected_at = NOW(), rejection_reason = :reason WHERE id = :id');
        $stmt->execute(['user_id' => $user['id'], 'reason' => $reason, 'id' => $appId]);
        AuditService::log($user['id'], 'reject_application', 'Application #' . $appId . ' rejected.');
        $alerts[] = ['type' => 'success', 'message' => 'Application rejected.'];
      }
    }
    if ($page === 'applications' && isset($_POST['resend_approval_id'])) {
      $appId = (int) $_POST['resend_approval_id'];
      $stmt = $pdo->prepare('SELECT a.member_id, m.user_id, m.first_name, m.last_name, m.email, m.phone FROM membership_applications a JOIN members m ON m.id = a.member_id WHERE a.id = :id');
      $stmt->execute(['id' => $appId]);
      $row = $stmt->fetch();
      if ($row && !empty($row['email'])) {
        $ordersMemberColumn = orders_member_column($pdo);
        $ordersPaymentStatusColumn = orders_payment_status_column($pdo);
        $ordersMemberValue = null;
        if ($ordersMemberColumn === 'member_id') {
          $ordersMemberValue = (int) ($row['member_id'] ?? 0);
        } elseif ($ordersMemberColumn === 'user_id') {
          $ordersMemberValue = (int) ($row['user_id'] ?? 0);
        }
        $order = null;
        if ($ordersMemberColumn && $ordersMemberValue) {
          $stmt = $pdo->prepare('SELECT * FROM orders WHERE ' . $ordersMemberColumn . ' = :value AND order_type = "membership" AND ' . $ordersPaymentStatusColumn . ' IN ("pending", "failed") ORDER BY created_at DESC LIMIT 1');
          $stmt->execute(['value' => $ordersMemberValue]);
          $order = $stmt->fetch();
        }
        if (!$order) {
          $alerts[] = ['type' => 'success', 'message' => 'No pending membership order found to resend.'];
        } else {
          $paymentLink = BaseUrlService::buildUrl('/member/index.php?page=billing');
          if (($order['payment_method'] ?? '') === 'bank_transfer') {
            $bankInstructions = (string) SettingsService::getGlobal('payments.bank_transfer_instructions', '');
            NotificationService::dispatch('membership_order_created', [
              'primary_email' => $row['email'],
              'admin_emails' => NotificationService::getAdminEmails(),
              'order_number' => $order['order_number'] ?? '',
              'payment_link' => NotificationService::escape($paymentLink),
              'payment_method' => 'bank_transfer',
              'bank_transfer_instructions' => NotificationService::escape($bankInstructions),
            ]);
            $memberName = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
            NotificationService::dispatch('membership_admin_pending_approval', [
              'primary_email' => '',
              'admin_emails' => NotificationService::getAdminEmails(),
              'order_number' => $order['order_number'] ?? '',
              'member_name' => $memberName !== '' ? $memberName : $row['email'],
            ]);
          } else {
            $itemsStmt = $pdo->prepare('SELECT * FROM order_items WHERE order_id = :order_id ORDER BY id ASC');
            $itemsStmt->execute(['order_id' => (int) $order['id']]);
            $items = $itemsStmt->fetchAll();
            $lineItems = [];
            foreach ($items as $item) {
              $lineItems[] = [
                'name' => $item['name'],
                'unit_amount' => (int) round(((float) $item['unit_price']) * 100),
                'quantity' => (int) ($item['quantity'] ?? 1),
                'currency' => strtolower((string) ($order['currency'] ?? 'aud')),
              ];
            }
            if (!$lineItems) {
              $lineItems[] = [
                'name' => 'Membership',
                'unit_amount' => (int) round(((float) ($order['total'] ?? 0)) * 100),
                'quantity' => 1,
                'currency' => strtolower((string) ($order['currency'] ?? 'aud')),
              ];
            }
            // Land on the dashboard with ?renewed=1 (thank-you lightbox + confetti).
            $successUrl = BaseUrlService::buildUrl('/member/?renewed=1');
            $cancelUrl = BaseUrlService::buildUrl('/member/index.php?page=billing&cancel=1');
            $session = StripeService::createCheckoutSessionWithLineItems($lineItems, $row['email'], $successUrl, $cancelUrl, [
              'order_id' => (string) $order['id'],
              'order_type' => 'membership',
              'member_id' => (string) $row['member_id'],
              'period_id' => (string) ($order['membership_period_id'] ?? ''),
              'channel_id' => (string) ($order['channel_id'] ?? ''),
            ]);
            if ($session && !empty($session['id'])) {
              OrderService::updateStripeSession((int) $order['id'], $session['id']);
              $paymentLink = $session['url'] ?? $paymentLink;
            }
            NotificationService::dispatch('membership_order_created', [
              'primary_email' => $row['email'],
              'admin_emails' => NotificationService::getAdminEmails(),
              'order_number' => $order['order_number'] ?? '',
              'payment_link' => NotificationService::escape($paymentLink),
              'payment_method' => 'stripe',
            ]);
          }
          if (!empty($row['phone'])) {
            SmsService::send($row['phone'], 'Membership approved. Pay now: ' . $paymentLink);
          }
          AuditService::log($user['id'], 'resend_application_approval', 'Resent approval email for application #' . $appId . '.');
          $alerts[] = ['type' => 'success', 'message' => 'Approval email resent.'];
        }
      } else {
        $alerts[] = ['type' => 'error', 'message' => 'Unable to resend approval email. Missing member email.'];
      }
    }
    if ($page === 'notices' && ($_POST['action'] ?? '') === 'create_notice_admin') {
      $title = trim($_POST['notice_title'] ?? '');
      $contentRaw = trim($_POST['notice_content'] ?? '');
      $content = DomSnapshotService::sanitize($contentRaw);
      $category = strtolower(trim($_POST['notice_category'] ?? 'notice'));
      $audienceScope = strtolower(trim($_POST['notice_audience_scope'] ?? 'all'));
      $audienceState = trim($_POST['notice_audience_state'] ?? '');
      $audienceChapterId = (int) ($_POST['notice_audience_chapter'] ?? 0);
      $attachmentUrl = trim($_POST['notice_attachment_url'] ?? '');
      $attachmentType = strtolower(trim($_POST['notice_attachment_type'] ?? ''));

      $allowedCategories = ['notice', 'advert', 'announcement'];
      if (!in_array($category, $allowedCategories, true)) {
        $category = 'notice';
      }
      $allowedAttachmentTypes = ['image', 'pdf'];
      if (!in_array($attachmentType, $allowedAttachmentTypes, true) || $attachmentUrl === '') {
        $attachmentType = '';
      }
      $allowedScopes = ['all', 'state', 'chapter'];
      if (!in_array($audienceScope, $allowedScopes, true)) {
        $audienceScope = 'all';
      }

      $australianStates = [
        ['code' => 'ACT', 'label' => 'Australian Capital Territory'],
        ['code' => 'NSW', 'label' => 'New South Wales'],
        ['code' => 'NT', 'label' => 'Northern Territory'],
        ['code' => 'QLD', 'label' => 'Queensland'],
        ['code' => 'SA', 'label' => 'South Australia'],
        ['code' => 'TAS', 'label' => 'Tasmania'],
        ['code' => 'VIC', 'label' => 'Victoria'],
        ['code' => 'WA', 'label' => 'Western Australia'],
      ];
      $stateCodes = array_column($australianStates, 'code');

      if ($audienceScope === 'state' && ($audienceState === '' || !in_array($audienceState, $stateCodes, true))) {
        $alerts[] = ['type' => 'error', 'message' => 'Please select a valid state.'];
      } elseif ($audienceScope === 'chapter' && $audienceChapterId <= 0) {
        $alerts[] = ['type' => 'error', 'message' => 'Please select a chapter.'];
      } elseif ($title === '' || $content === '') {
        $alerts[] = ['type' => 'error', 'message' => 'Please provide a title and description.'];
      } else {
        $noticeColumns = [];
        try {
          $noticeColumns = $pdo->query('SHOW COLUMNS FROM notices')->fetchAll(PDO::FETCH_COLUMN, 0);
        } catch (PDOException $e) {
          $noticeColumns = [];
        }
        $hasCategory = in_array('category', $noticeColumns, true);
        $hasAudience = in_array('audience_scope', $noticeColumns, true);
        $hasAttachmentUrl = in_array('attachment_url', $noticeColumns, true);
        $hasAttachmentType = in_array('attachment_type', $noticeColumns, true);
        $hasPublishedAt = in_array('published_at', $noticeColumns, true);

        $insertColumns = ['title', 'content', 'visibility', 'created_by', 'created_at'];
        $insertValues = [':title', ':content', ':visibility', ':created_by', 'NOW()'];
        $params = [
          'title' => $title,
          'content' => $content,
          'visibility' => 'member',
          'created_by' => $user['id'],
        ];

        if ($hasCategory) {
          $insertColumns[] = 'category';
          $insertValues[] = ':category';
          $params['category'] = $category;
        }
        if ($hasAudience) {
          $insertColumns[] = 'audience_scope';
          $insertValues[] = ':scope';
          $params['scope'] = $audienceScope;

          $insertColumns[] = 'audience_state';
          $insertValues[] = ':state';
          $params['state'] = $audienceScope === 'state' ? $audienceState : null;

          $insertColumns[] = 'audience_chapter_id';
          $insertValues[] = ':chapter';
          $params['chapter'] = $audienceScope === 'chapter' ? $audienceChapterId : null;
        }
        if ($hasAttachmentUrl) {
          $insertColumns[] = 'attachment_url';
          $insertValues[] = ':attachment_url';
          $params['attachment_url'] = $attachmentUrl !== '' ? $attachmentUrl : null;
        }
        if ($hasAttachmentType) {
          $insertColumns[] = 'attachment_type';
          $insertValues[] = ':attachment_type';
          $params['attachment_type'] = $attachmentType !== '' ? $attachmentType : null;
        }
        if ($hasPublishedAt) {
          $insertColumns[] = 'published_at';
          $insertValues[] = 'NOW()';
        }

        $stmt = $pdo->prepare('INSERT INTO notices (' . implode(', ', $insertColumns) . ') VALUES (' . implode(', ', $insertValues) . ')');
        $stmt->execute($params);

        AuditService::log($user['id'], 'notice_create', 'Notice created by admin.');
        $alerts[] = ['type' => 'success', 'message' => 'Notice published.'];
      }
    }
    if ($page === 'notices' && ($_POST['action'] ?? '') === 'approve_notice') {
      $noticeId = (int) ($_POST['notice_id'] ?? 0);
      $hasPublishedAt = (bool) $pdo->query("SHOW COLUMNS FROM notices LIKE 'published_at'")->fetch();
      if ($noticeId > 0 && $hasPublishedAt) {
        // Flip status too, or the notice lingers as Pending in the Notification Hub.
        $stmt = $pdo->prepare("UPDATE notices SET published_at = NOW(), status = 'approved', reviewed_by = :reviewer, reviewed_at = NOW() WHERE id = :id");
        $stmt->execute(['id' => $noticeId, 'reviewer' => (int) $user['id']]);
        AuditService::log($user['id'], 'notice_approve', 'Notice #' . $noticeId . ' approved.');
        $alerts[] = ['type' => 'success', 'message' => 'Notice approved.'];
      } else {
        $alerts[] = ['type' => 'error', 'message' => 'Unable to approve notice.'];
      }
    }
    if ($page === 'notices' && ($_POST['action'] ?? '') === 'reject_notice') {
      $noticeId = (int) ($_POST['notice_id'] ?? 0);
      $reason = trim($_POST['reject_reason'] ?? '');
      if ($noticeId <= 0 || $reason === '') {
        $alerts[] = ['type' => 'error', 'message' => 'Please provide a rejection reason.'];
      } else {
        $noticeRow = null;
        $stmt = $pdo->prepare('SELECT n.*, u.email AS created_by_email, u.name AS created_by_name FROM notices n LEFT JOIN users u ON u.id = n.created_by WHERE n.id = :id');
        $stmt->execute(['id' => $noticeId]);
        $noticeRow = $stmt->fetch();

        $noticeColumns = [];
        try {
          $noticeColumns = $pdo->query('SHOW COLUMNS FROM notices')->fetchAll(PDO::FETCH_COLUMN, 0);
        } catch (PDOException $e) {
          $noticeColumns = [];
        }
        $hasVisibility = in_array('visibility', $noticeColumns, true);
        $hasPublishedAt = in_array('published_at', $noticeColumns, true);

        if ($noticeId > 0) {
          if ($hasVisibility) {
            $updateSql = 'UPDATE notices SET visibility = "rejected"';
            $params = ['id' => $noticeId];
            if ($hasPublishedAt) {
              $updateSql .= ', published_at = NULL';
            }
            $updateSql .= ' WHERE id = :id';
            $stmt = $pdo->prepare($updateSql);
            $stmt->execute($params);
          } else {
            $stmt = $pdo->prepare('DELETE FROM notices WHERE id = :id');
            $stmt->execute(['id' => $noticeId]);
          }
        }

        if (!empty($noticeRow['created_by_email'])) {
          $subject = 'Notice rejected';
          $body = '<p>Your notice request was rejected.</p>'
            . '<p><strong>Title:</strong> ' . e($noticeRow['title'] ?? 'Notice') . '</p>'
            . '<p><strong>Reason:</strong> ' . e($reason) . '</p>';
          EmailService::send($noticeRow['created_by_email'], $subject, $body);
        }
        AuditService::log($user['id'], 'notice_reject', 'Notice #' . $noticeId . ' rejected.');
        $alerts[] = ['type' => 'success', 'message' => 'Notice rejected.'];
      }
    }
    if ($page === 'notices' && ($_POST['action'] ?? '') === 'update_notice') {
      $noticeId = (int) ($_POST['notice_id'] ?? 0);
      $title = trim($_POST['notice_title'] ?? '');
      $contentRaw = trim($_POST['notice_content'] ?? '');
      $content = DomSnapshotService::sanitize($contentRaw);
      $category = strtolower(trim($_POST['notice_category'] ?? 'notice'));
      $audienceScope = strtolower(trim($_POST['notice_audience_scope'] ?? 'all'));
      $audienceState = trim($_POST['notice_audience_state'] ?? '');
      $audienceChapterId = (int) ($_POST['notice_audience_chapter'] ?? 0);
      $attachmentUrl = trim($_POST['notice_attachment_url'] ?? '');
      $attachmentType = strtolower(trim($_POST['notice_attachment_type'] ?? ''));
      $removeAttachment = !empty($_POST['remove_attachment']);

      $allowedCategories = ['notice', 'advert', 'announcement'];
      if (!in_array($category, $allowedCategories, true)) {
        $category = 'notice';
      }
      $allowedAttachmentTypes = ['image', 'pdf'];
      if (!in_array($attachmentType, $allowedAttachmentTypes, true) || $attachmentUrl === '') {
        $attachmentType = '';
        $attachmentUrl = '';
      }
      $allowedScopes = ['all', 'state', 'chapter'];
      if (!in_array($audienceScope, $allowedScopes, true)) {
        $audienceScope = 'all';
      }

      $stateCodes = ['ACT', 'NSW', 'NT', 'QLD', 'SA', 'TAS', 'VIC', 'WA'];

      if ($noticeId <= 0) {
        $alerts[] = ['type' => 'error', 'message' => 'Invalid notice.'];
      } elseif ($audienceScope === 'state' && !in_array($audienceState, $stateCodes, true)) {
        $alerts[] = ['type' => 'error', 'message' => 'Please select a valid state.'];
      } elseif ($audienceScope === 'chapter' && $audienceChapterId <= 0) {
        $alerts[] = ['type' => 'error', 'message' => 'Please select a chapter.'];
      } elseif ($title === '' || $content === '') {
        $alerts[] = ['type' => 'error', 'message' => 'Please provide a title and description.'];
      } else {
        $noticeColumns = [];
        try {
          $noticeColumns = $pdo->query('SHOW COLUMNS FROM notices')->fetchAll(PDO::FETCH_COLUMN, 0);
        } catch (PDOException $e) {
          $noticeColumns = [];
        }
        $hasCategory = in_array('category', $noticeColumns, true);
        $hasAudience = in_array('audience_scope', $noticeColumns, true);
        $hasAttachmentUrl = in_array('attachment_url', $noticeColumns, true);
        $hasAttachmentType = in_array('attachment_type', $noticeColumns, true);

        $sets = ['title = :title', 'content = :content'];
        $params = ['id' => $noticeId, 'title' => $title, 'content' => $content];

        if ($hasCategory) {
          $sets[] = 'category = :category';
          $params['category'] = $category;
        }
        if ($hasAudience) {
          $sets[] = 'audience_scope = :scope';
          $params['scope'] = $audienceScope;
          $sets[] = 'audience_state = :state';
          $params['state'] = $audienceScope === 'state' ? $audienceState : null;
          $sets[] = 'audience_chapter_id = :chapter';
          $params['chapter'] = $audienceScope === 'chapter' ? $audienceChapterId : null;
        }
        if ($hasAttachmentUrl) {
          if ($removeAttachment) {
            $sets[] = 'attachment_url = :attachment_url';
            $params['attachment_url'] = null;
          } elseif ($attachmentUrl !== '') {
            $sets[] = 'attachment_url = :attachment_url';
            $params['attachment_url'] = $attachmentUrl;
          }
        }
        if ($hasAttachmentType) {
          if ($removeAttachment) {
            $sets[] = 'attachment_type = :attachment_type';
            $params['attachment_type'] = null;
          } elseif ($attachmentType !== '') {
            $sets[] = 'attachment_type = :attachment_type';
            $params['attachment_type'] = $attachmentType;
          }
        }

        $stmt = $pdo->prepare('UPDATE notices SET ' . implode(', ', $sets) . ' WHERE id = :id');
        $stmt->execute($params);
        AuditService::log($user['id'], 'notice_update', 'Notice #' . $noticeId . ' updated.');
        $alerts[] = ['type' => 'success', 'message' => 'Notice updated.'];
      }
    }
    if ($page === 'notices' && ($_POST['action'] ?? '') === 'delete_notice') {
      $noticeId = (int) ($_POST['notice_id'] ?? 0);
      if ($noticeId > 0) {
        $stmt = $pdo->prepare('DELETE FROM notices WHERE id = :id');
        $stmt->execute(['id' => $noticeId]);
        AuditService::log($user['id'], 'notice_delete', 'Notice #' . $noticeId . ' deleted.');
        $alerts[] = ['type' => 'success', 'message' => 'Notice deleted.'];
      } else {
        $alerts[] = ['type' => 'error', 'message' => 'Invalid notice.'];
      }
    }
    if ($page === 'fallen-wings' && ($_POST['action'] ?? '') === 'approve_fallen') {
      $entryId = (int) ($_POST['fallen_id'] ?? 0);
      $stmt = $pdo->prepare('UPDATE fallen_wings SET status = "APPROVED", approved_by = :user_id, approved_at = NOW(), updated_at = NOW() WHERE id = :id');
      $stmt->execute(['user_id' => $user['id'], 'id' => $entryId]);
      $alerts[] = ['type' => 'success', 'message' => 'Memorial entry approved.'];
    }
    if ($page === 'fallen-wings' && ($_POST['action'] ?? '') === 'reject_fallen') {
      $entryId = (int) ($_POST['fallen_id'] ?? 0);
      $stmt = $pdo->prepare('UPDATE fallen_wings SET status = "REJECTED", approved_by = :user_id, approved_at = NOW(), updated_at = NOW() WHERE id = :id');
      $stmt->execute(['user_id' => $user['id'], 'id' => $entryId]);
      $alerts[] = ['type' => 'success', 'message' => 'Memorial entry rejected.'];
    }
    if ($page === 'fallen-wings' && ($_POST['action'] ?? '') === 'add_fallen_wings') {
      $fullName = trim($_POST['full_name'] ?? '');
      $year = (int) ($_POST['year_of_passing'] ?? 0);
      $memberNumberRaw = trim($_POST['member_number'] ?? '');
      $memberNumberNormalized = $memberNumberRaw !== '' ? preg_replace('/\\s+/', '', $memberNumberRaw) : null;
      $tribute = trim($_POST['tribute'] ?? '');
      $tribute = $tribute !== '' ? $tribute : null;
      $statusInput = strtoupper(trim($_POST['status'] ?? 'APPROVED'));
      $status = in_array($statusInput, ['APPROVED', 'PENDING'], true) ? $statusInput : 'APPROVED';

      if ($fullName === '' || $year <= 0) {
        $alerts[] = ['type' => 'error', 'message' => 'Please provide a valid name and year.'];
      } elseif ($memberNumberNormalized !== null && !preg_match('/^[A-Za-z0-9\\.\\-]+$/', $memberNumberNormalized)) {
        $alerts[] = ['type' => 'error', 'message' => 'Member number may only contain letters, numbers, dots, or dashes.'];
      } else {
        $imageUrl = null;
        $pdfUrl = null;
        $uploadDir = __DIR__ . '/../uploads/fallen_wings/';
        if (!is_dir($uploadDir)) {
          mkdir($uploadDir, 0755, true);
        }
        $uploadError = '';

        if (isset($_FILES['tribute_image']) && $_FILES['tribute_image']['error'] !== UPLOAD_ERR_NO_FILE) {
          if ($_FILES['tribute_image']['error'] === UPLOAD_ERR_OK) {
            $ext = strtolower(pathinfo($_FILES['tribute_image']['name'], PATHINFO_EXTENSION));
            if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'])) {
              $filename = uniqid('img_') . '.' . $ext;
              if (move_uploaded_file($_FILES['tribute_image']['tmp_name'], $uploadDir . $filename)) {
                $imageUrl = '/uploads/fallen_wings/' . $filename;
              }
            } else {
              $uploadError = 'Image must be JPG, PNG, or WEBP.';
            }
          } else {
            $uploadError = 'Failed to upload image. Error code: ' . $_FILES['tribute_image']['error'];
          }
        }

        if ($uploadError === '' && isset($_FILES['tribute_pdf']) && $_FILES['tribute_pdf']['error'] !== UPLOAD_ERR_NO_FILE) {
          if ($_FILES['tribute_pdf']['error'] === UPLOAD_ERR_OK) {
            $ext = strtolower(pathinfo($_FILES['tribute_pdf']['name'], PATHINFO_EXTENSION));
            if ($ext === 'pdf') {
              $filename = uniqid('pdf_') . '.pdf';
              if (move_uploaded_file($_FILES['tribute_pdf']['tmp_name'], $uploadDir . $filename)) {
                $pdfUrl = '/uploads/fallen_wings/' . $filename;
              }
            } else {
              $uploadError = 'Tribute document must be a PDF.';
            }
          } else {
            $uploadError = 'Failed to upload PDF. Error code: ' . $_FILES['tribute_pdf']['error'];
          }
        }

        if ($uploadError !== '') {
          $alerts[] = ['type' => 'error', 'message' => $uploadError];
        } else {
          $approvedBy = $status === 'APPROVED' ? $user['id'] : null;
          $approvedAt = $status === 'APPROVED' ? date('Y-m-d H:i:s') : null;
          $stmt = $pdo->prepare('INSERT INTO fallen_wings (full_name, year_of_passing, member_number, tribute, status, submitted_by, approved_by, approved_at, image_url, pdf_url, created_at, updated_at) VALUES (:full_name, :year_of_passing, :member_number, :tribute, :status, :submitted_by, :approved_by, :approved_at, :image_url, :pdf_url, NOW(), NOW())');
          $stmt->execute([
            'full_name' => $fullName,
            'year_of_passing' => $year,
            'member_number' => $memberNumberNormalized,
            'tribute' => $tribute,
            'status' => $status,
            'submitted_by' => $user['id'],
            'approved_by' => $approvedBy,
            'approved_at' => $approvedAt,
            'image_url' => $imageUrl,
            'pdf_url' => $pdfUrl,
          ]);
          AuditService::log($user['id'], 'fallen_wings_create', 'Memorial added for ' . $fullName . ' (' . $year . ').');
          $alerts[] = ['type' => 'success', 'message' => 'Memorial added.'];
        }
      }
    }
    if ($page === 'fallen-wings' && ($_POST['action'] ?? '') === 'delete_fallen_wings') {
      $entryId = (int) ($_POST['fallen_id'] ?? 0);
      if ($entryId > 0) {
        $stmt = $pdo->prepare('DELETE FROM fallen_wings WHERE id = :id');
        $stmt->execute(['id' => $entryId]);
        AuditService::log($user['id'], 'fallen_wings_delete', 'Memorial #' . $entryId . ' deleted.');
        $alerts[] = ['type' => 'success', 'message' => 'Memorial deleted.'];
      } else {
        $alerts[] = ['type' => 'error', 'message' => 'Invalid memorial entry.'];
      }
    }
    if ($page === 'fallen-wings' && ($_POST['action'] ?? '') === 'edit_fallen_wings') {
      $entryId = (int) ($_POST['fallen_id'] ?? 0);
      $fullName = trim($_POST['full_name'] ?? '');
      $year = (int) ($_POST['year_of_passing'] ?? 0);
      $memberNumberRaw = trim($_POST['member_number'] ?? '');
      $memberNumberNormalized = $memberNumberRaw !== '' ? preg_replace('/\\s+/', '', $memberNumberRaw) : null;
      $tribute = trim($_POST['tribute'] ?? '');
      $tribute = $tribute !== '' ? $tribute : null;

      if ($entryId > 0 && $fullName !== '' && $year > 0) {
        $uploadDir = __DIR__ . '/../uploads/fallen_wings/';
        if (!is_dir($uploadDir)) {
          mkdir($uploadDir, 0755, true);
        }

        $sql = 'UPDATE fallen_wings SET full_name = :full_name, year_of_passing = :year_of_passing, member_number = :member_number, tribute = :tribute, updated_at = NOW()';
        $params = [
          'full_name' => $fullName,
          'year_of_passing' => $year,
          'member_number' => $memberNumberNormalized,
          'tribute' => $tribute,
          'id' => $entryId
        ];

        if (isset($_FILES['tribute_image']) && $_FILES['tribute_image']['error'] === UPLOAD_ERR_OK) {
          $ext = strtolower(pathinfo($_FILES['tribute_image']['name'], PATHINFO_EXTENSION));
          if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'])) {
            $filename = uniqid('img_') . '.' . $ext;
            if (move_uploaded_file($_FILES['tribute_image']['tmp_name'], $uploadDir . $filename)) {
              $sql .= ', image_url = :image_url';
              $params['image_url'] = '/uploads/fallen_wings/' . $filename;
            }
          }
        }

        if (isset($_FILES['tribute_pdf']) && $_FILES['tribute_pdf']['error'] === UPLOAD_ERR_OK) {
          $ext = strtolower(pathinfo($_FILES['tribute_pdf']['name'], PATHINFO_EXTENSION));
          if ($ext === 'pdf') {
            $filename = uniqid('pdf_') . '.pdf';
            if (move_uploaded_file($_FILES['tribute_pdf']['tmp_name'], $uploadDir . $filename)) {
              $sql .= ', pdf_url = :pdf_url';
              $params['pdf_url'] = '/uploads/fallen_wings/' . $filename;
            }
          }
        }

        $sql .= ' WHERE id = :id';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        AuditService::log($user['id'], 'fallen_wings_update', 'Memorial #' . $entryId . ' updated.');
        $alerts[] = ['type' => 'success', 'message' => 'Memorial entry updated successfully.'];
      } else {
        $alerts[] = ['type' => 'error', 'message' => 'Please provide a valid name and year.'];
      }
    }
    if ($page === 'events' && isset($_POST['event_id'])) {
      EventService::updateDescription((int) $_POST['event_id'], $_POST['description'] ?? '', $user['id'], 'Manual update');
      AuditService::log($user['id'], 'event_update', 'Event #' . (int) $_POST['event_id'] . ' updated.');
      $alerts[] = ['type' => 'success', 'message' => 'Event updated.'];
    }
    if ($page === 'media' && !empty($_POST['embed_url'])) {
      $url = trim($_POST['embed_url']);
      $embedHtml = null;
      $thumbnail = null;
      $youtubeEnabled = SettingsService::getGlobal('integrations.youtube_embeds_enabled', true);
      $vimeoEnabled = SettingsService::getGlobal('integrations.vimeo_embeds_enabled', true);
      if (preg_match('~(youtube\\.com/watch\\?v=|youtu\\.be/)([A-Za-z0-9_-]+)~', $url, $matches)) {
        if (!$youtubeEnabled) {
          $alerts[] = ['type' => 'error', 'message' => 'YouTube embeds are disabled.'];
        } else {
          $videoId = $matches[2];
          $embedHtml = '<iframe width="560" height="315" src="https://www.youtube.com/embed/' . $videoId . '" frameborder="0" allowfullscreen></iframe>';
          $thumbnail = 'https://img.youtube.com/vi/' . $videoId . '/hqdefault.jpg';
        }
      } elseif (preg_match('~vimeo\\.com/(\\d+)~', $url, $matches)) {
        if (!$vimeoEnabled) {
          $alerts[] = ['type' => 'error', 'message' => 'Vimeo embeds are disabled.'];
        } else {
          $videoId = $matches[1];
          $embedHtml = '<iframe width="560" height="315" src="https://player.vimeo.com/video/' . $videoId . '" frameborder="0" allowfullscreen></iframe>';
          $thumbnail = 'https://vumbnail.com/' . $videoId . '.jpg';
        }
      }
      if ($embedHtml) {
        $stmt = $pdo->prepare('INSERT INTO media (type, title, path, embed_html, thumbnail_url, tags, visibility, uploaded_by, created_at) VALUES (:type, :title, :path, :embed_html, :thumbnail, :tags, :visibility, :uploaded_by, NOW())');
        $defaultVisibility = SettingsService::getGlobal('media.privacy_default', 'member');
        $stmt->execute([
          'type' => 'video',
          'title' => trim($_POST['title'] ?? $url),
          'path' => $url,
          'embed_html' => $embedHtml,
          'thumbnail' => $thumbnail,
          'tags' => trim($_POST['tags'] ?? ''),
          'visibility' => $_POST['visibility'] ?? $defaultVisibility,
          'uploaded_by' => $user['id'],
        ]);
        $alerts[] = ['type' => 'success', 'message' => 'Video embed saved.'];
      }
    }
    if ($page === 'media' && isset($_FILES['media_file']) && $_FILES['media_file']['name'] !== '') {
      $allowedTypes = SettingsService::getGlobal('media.allowed_types', []);
      $maxUploadMb = (float) SettingsService::getGlobal('media.max_upload_mb', 10);
      $maxBytes = (int) max(0, $maxUploadMb) * 1024 * 1024;
      $file = $_FILES['media_file'];
      if ($file['error'] === UPLOAD_ERR_OK) {
        if ($maxBytes > 0 && (int) $file['size'] > $maxBytes) {
          $alerts[] = ['type' => 'error', 'message' => 'Upload exceeds size limit.'];
        } else {
          $finfo = new finfo(FILEINFO_MIME_TYPE);
          $mime = $finfo->file($file['tmp_name']) ?: '';
          if (is_array($allowedTypes) && $allowedTypes && !in_array($mime, $allowedTypes, true)) {
            $alerts[] = ['type' => 'error', 'message' => 'File type is not allowed.'];
          } else {
            $uploadDir = __DIR__ . '/../uploads/';
            if (!is_dir($uploadDir)) {
              mkdir($uploadDir, 0755, true);
            }
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            if (in_array($ext, ['php', 'phtml', 'php3', 'php4', 'php5', 'shtml', 'cgi', 'pl', 'py', 'sh', 'phar', 'htaccess'])) {
              $alerts[] = ['type' => 'error', 'message' => 'File extension is not allowed.'];
            } else {
              $baseName = basename($file['name'], '.' . $ext);
              $safeName = uniqid() . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $baseName) . ($ext ? '.' . $ext : '');
              $targetPath = $uploadDir . $safeName;
            if (move_uploaded_file($file['tmp_name'], $targetPath)) {
              $optimizeImages = SettingsService::getGlobal('media.image_optimization_enabled', false);
              if ($optimizeImages && strpos($mime, 'image/') === 0) {
                if ($mime === 'image/jpeg' && function_exists('imagecreatefromjpeg')) {
                  $img = @imagecreatefromjpeg($targetPath);
                  if ($img) {
                    imagejpeg($img, $targetPath, 85);
                    imagedestroy($img);
                  }
                } elseif ($mime === 'image/png' && function_exists('imagecreatefrompng')) {
                  $img = @imagecreatefrompng($targetPath);
                  if ($img) {
                    imagepng($img, $targetPath, 6);
                    imagedestroy($img);
                  }
                } elseif ($mime === 'image/webp' && function_exists('imagecreatefromwebp')) {
                  $img = @imagecreatefromwebp($targetPath);
                  if ($img && function_exists('imagewebp')) {
                    imagewebp($img, $targetPath, 80);
                    imagedestroy($img);
                  }
                }
              }
              $relativePath = '/uploads/' . $safeName;
              $defaultVisibility = SettingsService::getGlobal('media.privacy_default', 'member');
              MediaService::registerUpload([
                'path' => $relativePath,
                'file_type' => $mime,
                'file_size' => (int) ($file['size'] ?? 0),
                'type' => (($_POST['media_type'] ?? 'file') === 'file' && $mime === 'application/pdf') ? 'pdf' : ($_POST['media_type'] ?? 'file'),
                'title' => trim($_POST['title'] ?? $safeName),
                'tags' => trim($_POST['tags'] ?? ''),
                'visibility' => $_POST['visibility'] ?? $defaultVisibility,
                'uploaded_by_user_id' => (int) $user['id'],
                'source_context' => 'library',
              ]);
              $alerts[] = ['type' => 'success', 'message' => 'Media uploaded.'];
            } else {
              $alerts[] = ['type' => 'error', 'message' => 'Upload failed.'];
            }
          }
        }
        }
      } else {
        $alerts[] = ['type' => 'error', 'message' => 'Upload error.'];
      }
    }
    if ($page === 'wings' && isset($_FILES['pdf_file']) && $_FILES['pdf_file']['name'] !== '') {
      $allowedTypes = SettingsService::getGlobal('media.allowed_types', []);
      $maxUploadMb = (float) SettingsService::getGlobal('media.max_upload_mb', 10);
      $maxBytes = (int) max(0, $maxUploadMb) * 1024 * 1024;
      $finfo = new finfo(FILEINFO_MIME_TYPE);
      $uploadDir = __DIR__ . '/../uploads/';
      if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0755, true);
      }
      $pdfFile = $_FILES['pdf_file'];
      $coverFile = $_FILES['cover_file'] ?? null;
      if ($pdfFile['error'] === UPLOAD_ERR_OK) {
        $pdfOk = true;
        if ($maxBytes > 0 && (int) $pdfFile['size'] > $maxBytes) {
          $alerts[] = ['type' => 'error', 'message' => 'PDF exceeds size limit.'];
          $pdfOk = false;
        }
        $pdfMime = $finfo->file($pdfFile['tmp_name']) ?: '';
        if (is_array($allowedTypes) && $allowedTypes && !in_array($pdfMime, $allowedTypes, true)) {
          $alerts[] = ['type' => 'error', 'message' => 'PDF file type is not allowed.'];
          $pdfOk = false;
        }
        $pdfExt = strtolower(pathinfo($pdfFile['name'], PATHINFO_EXTENSION));
        if ($pdfExt !== 'pdf') {
          $alerts[] = ['type' => 'error', 'message' => 'PDF extension is required.'];
          $pdfOk = false;
        }
        if (!$pdfOk) {
          $pdfFile['error'] = UPLOAD_ERR_EXTENSION;
        }
      }
      if ($pdfFile['error'] === UPLOAD_ERR_OK) {
        $pdfBaseName = basename($pdfFile['name'], '.pdf');
        $pdfName = uniqid('pdf_') . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $pdfBaseName) . '.pdf';
        $pdfPath = $uploadDir . $pdfName;
        if (move_uploaded_file($pdfFile['tmp_name'], $pdfPath)) {
          $coverUrl = null;
          $coverMime = null;
          $coverName = null;
          if ($coverFile && $coverFile['error'] === UPLOAD_ERR_OK && $coverFile['name'] !== '') {
            if ($maxBytes > 0 && (int) $coverFile['size'] > $maxBytes) {
              $alerts[] = ['type' => 'error', 'message' => 'Cover exceeds size limit.'];
            } else {
              $coverMime = $finfo->file($coverFile['tmp_name']) ?: '';
              if (is_array($allowedTypes) && $allowedTypes && !in_array($coverMime, $allowedTypes, true)) {
                $alerts[] = ['type' => 'error', 'message' => 'Cover file type is not allowed.'];
              } else {
                $ext = strtolower(pathinfo($coverFile['name'], PATHINFO_EXTENSION));
                if (in_array($ext, ['php', 'phtml', 'php3', 'php4', 'php5', 'shtml', 'cgi', 'pl', 'py', 'sh', 'phar', 'htaccess'])) {
                  $alerts[] = ['type' => 'error', 'message' => 'Cover file extension is not allowed.'];
                } else {
                  $coverBaseName = basename($coverFile['name'], '.' . $ext);
                  $coverName = uniqid('cover_') . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $coverBaseName) . ($ext ? '.' . $ext : '');
                  $coverPath = $uploadDir . $coverName;
                  if (move_uploaded_file($coverFile['tmp_name'], $coverPath)) {
                    $coverUrl = '/uploads/' . $coverName;
                  }
                }
              }
            }
          }
          if (!empty($_POST['is_latest'])) {
            $pdo->query('UPDATE wings_issues SET is_latest = 0');
          }
          $stmt = $pdo->prepare('INSERT INTO wings_issues (title, pdf_url, cover_image_url, is_latest, published_at, created_by, created_at) VALUES (:title, :pdf_url, :cover_url, :is_latest, :published_at, :created_by, NOW())');
          $stmt->execute([
            'title' => trim($_POST['title'] ?? $pdfName),
            'pdf_url' => '/uploads/' . $pdfName,
            'cover_url' => $coverUrl,
            'is_latest' => !empty($_POST['is_latest']) ? 1 : 0,
            'published_at' => $_POST['published_at'] ?? date('Y-m-d'),
            'created_by' => $user['id'],
          ]);
          $issueId = (int) $pdo->lastInsertId();
          MediaService::registerUpload([
            'path' => '/uploads/' . $pdfName,
            'file_type' => $pdfMime,
            'file_size' => (int) ($pdfFile['size'] ?? 0),
            'type' => 'pdf',
            'title' => trim($_POST['title'] ?? $pdfName),
            'uploaded_by_user_id' => (int) $user['id'],
            'source_context' => 'wings',
            'source_table' => 'wings_issues',
            'source_record_id' => $issueId,
          ]);
          if ($coverUrl) {
            MediaService::registerUpload([
              'path' => $coverUrl,
              'file_type' => $coverMime ?? null,
              'file_size' => (int) ($coverFile['size'] ?? 0),
              'type' => 'image',
              'title' => trim($_POST['title'] ?? $coverName ?? $pdfName),
              'uploaded_by_user_id' => (int) $user['id'],
              'source_context' => 'wings',
              'source_table' => 'wings_issues',
              'source_record_id' => $issueId,
            ]);
          }
          $alerts[] = ['type' => 'success', 'message' => 'Wings issue uploaded. When it\'s ready to go out, press "Email to members" on it.'];
        } else {
          $alerts[] = ['type' => 'error', 'message' => 'PDF upload failed.'];
        }
      }
    }
    if ($page === 'payments' && ($_POST['action'] ?? '') === 'save_payment_settings') {
      header('Location: /admin/settings/index.php?section=payments');
      exit;
    }

    if ($page === 'payments' && in_array(($_POST['action'] ?? ''), ['void_order', 'unvoid_order', 'delete_order'], true)) {
      $orderAction = (string) $_POST['action'];
      $orderId = (int) ($_POST['order_id'] ?? 0);
      $reason = trim((string) ($_POST['reason'] ?? ''));
      if (!AdminMemberAccess::canManualOrderFix($user)) {
        $alerts[] = ['type' => 'error', 'message' => 'Voiding / deleting orders is restricted.'];
      } elseif ($orderId <= 0) {
        $alerts[] = ['type' => 'error', 'message' => 'Order not found.'];
      } else {
        $orderRow = null;
        try {
          $stmt = $pdo->prepare('SELECT id, order_number, order_type FROM orders WHERE id = :id LIMIT 1');
          $stmt->execute(['id' => $orderId]);
          $orderRow = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (\Throwable $e) {
          $orderRow = null;
        }
        if (!$orderRow) {
          $alerts[] = ['type' => 'error', 'message' => 'Order not found.'];
        } else {
          $linkedStoreId = null;
          if (($orderRow['order_type'] ?? '') === 'store' && !empty($orderRow['order_number'])) {
            try {
              $stmt = $pdo->prepare('SELECT id FROM store_orders WHERE order_number = :n LIMIT 1');
              $stmt->execute(['n' => $orderRow['order_number']]);
              $linkedStoreId = (int) ($stmt->fetchColumn() ?: 0) ?: null;
            } catch (\Throwable $e) {
              $linkedStoreId = null;
            }
          }

          try {
            if ($orderAction === 'void_order') {
              OrderAdminService::voidMembershipOrder($orderId, (int) ($user['id'] ?? 0), $reason !== '' ? $reason : null);
              if ($linkedStoreId) {
                OrderAdminService::voidStoreOrder($linkedStoreId, (int) ($user['id'] ?? 0), $reason !== '' ? $reason : null);
              }
              OrderAdminService::sendOrderVoidedNotification($orderId, $reason !== '' ? $reason : null);
              $alerts[] = ['type' => 'success', 'message' => 'Order voided.'];
            } elseif ($orderAction === 'unvoid_order') {
              OrderAdminService::unvoidMembershipOrder($orderId);
              if ($linkedStoreId) {
                OrderAdminService::unvoidStoreOrder($linkedStoreId, (int) ($user['id'] ?? 0));
              }
              $alerts[] = ['type' => 'success', 'message' => 'Order restored.'];
            } elseif ($orderAction === 'delete_order') {
              $confirm = strtoupper(trim((string) ($_POST['delete_confirm'] ?? '')));
              if ($confirm !== 'DELETE') {
                $alerts[] = ['type' => 'error', 'message' => 'Type DELETE to confirm permanent removal.'];
              } else {
                if ($linkedStoreId) {
                  OrderAdminService::deleteStoreOrder($linkedStoreId);
                }
                OrderAdminService::deleteMembershipOrder($orderId);
                $alerts[] = ['type' => 'success', 'message' => 'Order permanently deleted.'];
              }
            }
          } catch (\Throwable $e) {
            $alerts[] = ['type' => 'error', 'message' => 'Order action failed: ' . $e->getMessage()];
          }
        }
      }
    }

    if ($page === 'wings' && ($_POST['action'] ?? '') === 'edit_wings_issue') {
      $issueId = (int) ($_POST['issue_id'] ?? 0);
      $title = trim($_POST['title'] ?? '');
      $publishedAt = trim($_POST['published_at'] ?? '');
      $isLatest = isset($_POST['is_latest']) ? 1 : 0;
      if ($title && $publishedAt && $issueId > 0) {
        if ($isLatest) {
          $pdo->query('UPDATE wings_issues SET is_latest = 0');
        }

        $uploadDir = __DIR__ . '/../uploads/';
        if (!is_dir($uploadDir)) {
          mkdir($uploadDir, 0755, true);
        }

        $sql = 'UPDATE wings_issues SET title = :title, published_at = :published_at, is_latest = :is_latest';
        $params = [
          'title' => $title,
          'published_at' => $publishedAt,
          'is_latest' => $isLatest,
          'id' => $issueId
        ];

        if (!empty($_POST['remove_pdf'])) {
          $sql .= ', pdf_url = NULL';
        } elseif (isset($_FILES['pdf_file']) && $_FILES['pdf_file']['error'] === UPLOAD_ERR_OK) {
          $finfo = new finfo(FILEINFO_MIME_TYPE);
          $mime = $finfo->file($_FILES['pdf_file']['tmp_name']) ?: '';
          if ($mime === 'application/pdf') {
            $pdfBaseName = basename($_FILES['pdf_file']['name'], '.pdf');
            $pdfName = uniqid('pdf_') . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $pdfBaseName) . '.pdf';
            if (move_uploaded_file($_FILES['pdf_file']['tmp_name'], $uploadDir . $pdfName)) {
              $sql .= ', pdf_url = :pdf_url';
              $params['pdf_url'] = '/uploads/' . $pdfName;
            }
          } else {
            $alerts[] = ['type' => 'error', 'message' => 'New PDF file is not a valid PDF.'];
          }
        }

        if (!empty($_POST['remove_cover'])) {
          $sql .= ', cover_image_url = NULL';
        } elseif (isset($_FILES['cover_file']) && $_FILES['cover_file']['error'] === UPLOAD_ERR_OK) {
          $finfo = new finfo(FILEINFO_MIME_TYPE);
          $mime = $finfo->file($_FILES['cover_file']['tmp_name']) ?: '';
          if (in_array($mime, ['image/jpeg', 'image/png', 'image/webp'])) {
            $ext = strtolower(pathinfo($_FILES['cover_file']['name'], PATHINFO_EXTENSION));
            $baseName = basename($_FILES['cover_file']['name'], '.' . $ext);
            $coverName = uniqid('cover_') . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $baseName) . ($ext ? '.' . $ext : '');
            if (move_uploaded_file($_FILES['cover_file']['tmp_name'], $uploadDir . $coverName)) {
              $sql .= ', cover_image_url = :cover_url';
              $params['cover_url'] = '/uploads/' . $coverName;
            }
          } else {
            $alerts[] = ['type' => 'error', 'message' => 'New Cover image is not a valid image.'];
          }
        }

        $sql .= ' WHERE id = :id';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $alerts[] = ['type' => 'success', 'message' => 'Wings issue updated.'];
      }
    }

    if ($page === 'wings' && ($_POST['action'] ?? '') === 'delete_wings_issue') {
      $issueId = (int) ($_POST['issue_id'] ?? 0);
      if ($issueId > 0) {
        $stmt = $pdo->prepare('DELETE FROM wings_issues WHERE id = :id');
        $stmt->execute(['id' => $issueId]);
        $alerts[] = ['type' => 'success', 'message' => 'Wings issue deleted.'];
      }
    }
  }
}

$pageTitles = [
  'dashboard' => 'Admin Dashboard',
  'members' => 'Members Directory',
  'applications' => 'Applications',
  'payments' => 'Payments & Refunds',
  'events' => 'Events Management',
  'notices' => 'Notice Board Management',
  'fallen-wings' => 'Fallen Wings Memorials',
  'media' => 'Media Library',
  'wings' => 'Wings Magazine',
  'ai-editor' => 'AI Page Builder',
  'audit' => 'Audit Log',
  'reports' => 'Reports',
];
$pageTitle = $pageTitles[$page] ?? 'Admin CRM';
$activePage = $page;

require __DIR__ . '/../../app/Views/partials/backend_head.php';
?>
<div class="flex h-screen overflow-hidden">
  <?php require __DIR__ . '/../../app/Views/partials/backend_admin_sidebar.php'; ?>
  <main class="flex-1 overflow-y-auto bg-background-light relative">
    <?php $topbarTitle = $pageTitle;
    require __DIR__ . '/../../app/Views/partials/backend_mobile_topbar.php'; ?>
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6">
      <?php foreach ($alerts as $alert): ?>
        <div
          class="rounded-lg px-4 py-2 text-sm <?= $alert['type'] === 'error' ? 'bg-red-50 text-red-700' : 'bg-green-50 text-green-700' ?>">
          <?= e($alert['message']) ?>
        </div>
      <?php endforeach; ?>

      <?php if ($page === 'dashboard'): ?>
        <?php
        $activeCount = $pdo->query("SELECT COUNT(*) as c FROM members WHERE status = 'ACTIVE'")->fetch()['c'] ?? 0;
        $lapsedCount = $pdo->query("SELECT COUNT(*) as c FROM members WHERE status = 'LAPSED'")->fetch()['c'] ?? 0;
        $pendingCount = $pdo->query("SELECT COUNT(*) as c FROM membership_applications WHERE status = 'PENDING'")->fetch()['c'] ?? 0;
        $dueSoon = $pdo->query("SELECT COUNT(*) as c FROM membership_periods WHERE end_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 60 DAY)")->fetch()['c'] ?? 0;
        $totalUsers = $pdo->query("SELECT COUNT(*) as c FROM users")->fetch()['c'] ?? 0;
        $recentPayments = $pdo->query("SELECT * FROM payments ORDER BY created_at DESC LIMIT 5")->fetchAll();
        $recentLogins = $pdo->query("SELECT u.name, ul.created_at FROM user_logins ul JOIN users u ON u.id = ul.user_id ORDER BY ul.created_at DESC LIMIT 5")->fetchAll();
        $events = $pdo->query("SELECT id, title, start_at, scope, chapter_id FROM calendar_events WHERE status = 'published' AND start_at >= NOW() ORDER BY start_at ASC LIMIT 5")->fetchAll();
        $notices = $pdo->query("SELECT * FROM notices ORDER BY created_at DESC LIMIT 5")->fetchAll();
        $failedLogins24h = (int) ($pdo->query("SELECT COUNT(*) FROM activity_log WHERE action = 'security.login_failed' AND created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)")->fetchColumn() ?? 0);
        $newAdminDevices24h = (int) ($pdo->query("SELECT COUNT(*) FROM activity_log WHERE action = 'security.admin_new_device' AND created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)")->fetchColumn() ?? 0);
        $recentSecurityEvents = $pdo->query("SELECT action, created_at FROM activity_log WHERE action IN ('refund.processed','member.export','security.role_escalation') ORDER BY created_at DESC LIMIT 5")->fetchAll();
        $fimRow = $pdo->query("SELECT approved_at, last_scan_at, last_scan_status FROM file_integrity_baseline WHERE id = 1 LIMIT 1")->fetch();
        $pendingHubItems = \App\Services\PendingRequestsService::all(null, 'pending');
        $pendingHubCounts = \App\Services\PendingRequestsService::counts();
        $pendingHubTotal = (int) ($pendingHubCounts['__total'] ?? 0);
        ?>

        <?php /* ── Stat cards ─────────────────────────────────────────────── */ ?>
        <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-4">

          <?php /* Active Members */ ?>
          <div class="bg-white rounded-2xl p-5 shadow-sm border border-gray-100 flex flex-col gap-3">
            <div class="flex items-start justify-between">
              <span class="inline-flex items-center justify-center w-10 h-10 rounded-xl bg-emerald-50 text-emerald-600">
                <span class="material-icons-outlined text-[20px]">group</span>
              </span>
              <span class="text-xs font-semibold text-emerald-600 bg-emerald-50 px-2 py-0.5 rounded-full">+2%</span>
            </div>
            <div>
              <p class="text-[11px] uppercase tracking-widest text-gray-400 font-semibold">Active Members</p>
              <p class="text-3xl font-bold text-gray-900 mt-0.5"><?= e((string) $activeCount) ?></p>
            </div>
          </div>

          <?php /* Lapsed Members */ ?>
          <a href="/admin/members/?status=expired" class="bg-white rounded-2xl p-5 shadow-sm border border-gray-100 hover:border-rose-200 transition-colors flex flex-col gap-3">
            <div class="flex items-start justify-between">
              <span class="inline-flex items-center justify-center w-10 h-10 rounded-xl bg-gray-100 text-gray-400">
                <span class="material-icons-outlined text-[20px]">person_off</span>
              </span>
              <span class="text-xs font-semibold text-gray-400 bg-gray-100 px-2 py-0.5 rounded-full">Stable</span>
            </div>
            <div>
              <p class="text-[11px] uppercase tracking-widest text-gray-400 font-semibold">Lapsed Members</p>
              <p class="text-3xl font-bold text-gray-900 mt-0.5"><?= e((string) $lapsedCount) ?></p>
            </div>
          </a>

          <?php /* Pending Approvals */ ?>
          <div class="bg-white rounded-2xl p-5 shadow-sm border border-gray-100 flex flex-col gap-3 <?= $pendingCount > 0 ? 'ring-1 ring-amber-300' : '' ?>">
            <div class="flex items-start justify-between">
              <span class="inline-flex items-center justify-center w-10 h-10 rounded-xl bg-amber-50 text-amber-500">
                <span class="material-icons-outlined text-[20px]">pending_actions</span>
              </span>
              <?php if ($pendingCount > 0): ?>
                <a href="/admin/index.php?page=applications" class="text-[10px] font-bold text-amber-600 bg-amber-50 px-2 py-0.5 rounded-full uppercase tracking-wide hover:bg-amber-100">Action Req.</a>
              <?php endif; ?>
            </div>
            <div>
              <p class="text-[11px] uppercase tracking-widest text-gray-400 font-semibold">Pending Approvals</p>
              <p class="text-3xl font-bold <?= $pendingCount > 0 ? 'text-amber-600' : 'text-gray-900' ?> mt-0.5"><?= e((string) $pendingCount) ?></p>
            </div>
          </div>

          <?php /* Due Soon */ ?>
          <a href="/admin/members/?expiring_within=60d" class="bg-white rounded-2xl p-5 shadow-sm border border-gray-100 hover:border-blue-200 transition-colors flex flex-col gap-3">
            <div class="flex items-start justify-between">
              <span class="inline-flex items-center justify-center w-10 h-10 rounded-xl bg-blue-50 text-blue-500">
                <span class="material-icons-outlined text-[20px]">alarm</span>
              </span>
            </div>
            <div>
              <p class="text-[11px] uppercase tracking-widest text-gray-400 font-semibold">Due Soon</p>
              <p class="text-3xl font-bold text-gray-900 mt-0.5"><?= e((string) $dueSoon) ?></p>
            </div>
          </a>

          <?php /* Total Users */ ?>
          <div class="bg-white rounded-2xl p-5 shadow-sm border border-gray-100 flex flex-col gap-3">
            <div class="flex items-start justify-between">
              <span class="inline-flex items-center justify-center w-10 h-10 rounded-xl bg-violet-50 text-violet-500">
                <span class="material-icons-outlined text-[20px]">manage_accounts</span>
              </span>
            </div>
            <div>
              <p class="text-[11px] uppercase tracking-widest text-gray-400 font-semibold">Total Users</p>
              <p class="text-3xl font-bold text-gray-900 mt-0.5"><?= e((string) $totalUsers) ?></p>
            </div>
          </div>

        </div>

        <?php /* ── Middle row: Logins / Payments / Events ───────────────────── */ ?>
        <section class="grid grid-cols-1 lg:grid-cols-3 gap-6">

          <?php /* Recent Logins */ ?>
          <div class="bg-white rounded-2xl p-6 shadow-sm border border-gray-100 flex flex-col">
            <div class="flex items-center gap-2 mb-5">
              <span class="material-icons-outlined text-gray-400 text-[20px]">login</span>
              <h2 class="font-display text-lg font-bold text-gray-900">Recent Logins</h2>
            </div>
            <ul class="space-y-3 flex-1">
              <?php foreach ($recentLogins as $login):
                $initials = implode('', array_map(fn($w) => strtoupper($w[0]), array_filter(explode(' ', $login['name']))));
                $initials = substr($initials, 0, 2);
              ?>
                <li class="flex items-center gap-3">
                  <span class="inline-flex items-center justify-center w-8 h-8 rounded-full bg-gray-200 text-gray-600 text-xs font-bold shrink-0"><?= e($initials) ?></span>
                  <div class="min-w-0">
                    <p class="text-sm font-semibold text-gray-800 truncate"><?= e($login['name']) ?></p>
                    <p class="text-xs text-gray-400"><?= e($login['created_at']) ?></p>
                  </div>
                </li>
              <?php endforeach; ?>
              <?php if (empty($recentLogins)): ?>
                <li class="text-sm text-gray-400">No recent logins.</li>
              <?php endif; ?>
            </ul>
            <a href="/admin/audit/?source=activity" class="mt-5 text-xs text-center text-blue-600 hover:underline">View Login Audit Log</a>
          </div>

          <?php /* Recent Payments */ ?>
          <div class="bg-white rounded-2xl p-6 shadow-sm border border-gray-100 flex flex-col">
            <div class="flex items-center justify-between mb-5">
              <div class="flex items-center gap-2">
                <span class="material-icons-outlined text-gray-400 text-[20px]">receipt_long</span>
                <h2 class="font-display text-lg font-bold text-gray-900">Recent Payments</h2>
              </div>
              <?php if (function_exists('can_access_path') && can_access_path($user, '/admin/settings/index.php')): ?>
                <a class="text-xs text-blue-600 hover:underline" href="/admin/settings/index.php?section=payments">Stripe settings</a>
              <?php endif; ?>
            </div>
            <?php if (empty($recentPayments)): ?>
              <div class="flex-1 flex flex-col items-center justify-center gap-2 text-gray-400 py-6">
                <span class="material-icons-outlined text-[36px] text-gray-200">credit_card_off</span>
                <p class="text-sm">No recent transactions to display</p>
              </div>
            <?php else: ?>
              <ul class="space-y-3 flex-1">
                <?php foreach ($recentPayments as $payment): ?>
                  <li class="flex items-center justify-between text-sm">
                    <span class="text-gray-700 truncate mr-2"><?= e($payment['description']) ?></span>
                    <span class="font-semibold text-gray-900 shrink-0">$<?= e($payment['amount']) ?></span>
                  </li>
                <?php endforeach; ?>
              </ul>
            <?php endif; ?>
          </div>

          <?php /* Upcoming Events */ ?>
          <div class="bg-white rounded-2xl p-6 shadow-sm border border-gray-100 flex flex-col">
            <div class="flex items-center justify-between mb-5">
              <div class="flex items-center gap-2">
                <span class="material-icons-outlined text-gray-400 text-[20px]">event</span>
                <h2 class="font-display text-lg font-bold text-gray-900">Upcoming Events</h2>
              </div>
              <?php if (function_exists('can_access_path') && can_access_path($user, '/admin/settings/index.php')): ?>
                <a class="text-xs text-blue-600 hover:underline" href="/admin/settings/index.php?section=events">Event settings</a>
              <?php endif; ?>
            </div>
            <?php if (empty($events)): ?>
              <div class="flex-1 flex flex-col items-center justify-center gap-2 text-gray-400 py-6">
                <span class="material-icons-outlined text-[36px] text-gray-200">event_busy</span>
                <p class="text-sm">No upcoming events.</p>
              </div>
            <?php else: ?>
              <ul class="space-y-3 flex-1">
                <?php foreach ($events as $ev):
                  $evDate = new DateTime($ev['start_at']);
                  $evMonth = strtoupper($evDate->format('M'));
                  $evDay = $evDate->format('j');
                  $evTime = $evDate->format('H:i');
                  $evTimeLabel = ($evTime !== '00:00') ? $evTime . ' Departure' : '';
                ?>
                  <li>
                    <a href="/calendar/admin_event_view.php?id=<?= (int) $ev['id'] ?>" class="flex items-center gap-3 p-3 rounded-xl bg-amber-50 hover:bg-amber-100 transition group">
                      <div class="shrink-0 w-12 h-12 rounded-xl bg-amber-400 flex flex-col items-center justify-center text-white leading-none">
                        <span class="text-[10px] font-bold uppercase tracking-wide"><?= e($evMonth) ?></span>
                        <span class="text-xl font-bold"><?= e($evDay) ?></span>
                      </div>
                      <div class="min-w-0 flex-1">
                        <p class="text-sm font-semibold text-gray-900 truncate"><?= e($ev['title']) ?></p>
                        <?php if ($evTimeLabel): ?><p class="text-xs text-gray-500 flex items-center gap-1"><span class="material-icons-outlined text-[13px]">schedule</span><?= e($evTimeLabel) ?></p><?php endif; ?>
                      </div>
                      <span class="material-icons-outlined text-gray-400 group-hover:text-amber-600 text-[18px] shrink-0">chevron_right</span>
                    </a>
                  </li>
                <?php endforeach; ?>
              </ul>
            <?php endif; ?>
            <a href="/calendar/events.php" class="mt-4 text-xs text-center text-blue-600 hover:underline">View all events</a>
          </div>

        </section>

        <?php /* ── Bottom row: Notices / Pending Notifications / Security ───── */ ?>
        <section class="grid grid-cols-1 lg:grid-cols-3 gap-6">

          <?php /* Notices */ ?>
          <div class="bg-white rounded-2xl p-6 shadow-sm border border-gray-100 flex flex-col">
            <div class="flex items-center justify-between mb-4">
              <div class="flex items-center gap-2">
                <span class="material-icons-outlined text-gray-400 text-[20px]">campaign</span>
                <h2 class="font-display text-lg font-bold text-gray-900">Notices</h2>
              </div>
              <?php if (function_exists('can_access_path') && can_access_path($user, '/admin/settings/index.php')): ?>
                <a class="text-xs text-blue-600 hover:underline" href="/admin/settings/index.php?section=notifications">Settings</a>
              <?php endif; ?>
            </div>
            <?php if (empty($notices)): ?>
              <p class="text-sm text-gray-400">No notices.</p>
            <?php else: ?>
              <ul class="space-y-2 flex-1">
                <?php foreach ($notices as $notice): ?>
                  <li class="flex items-center gap-2 text-sm text-gray-700">
                    <span class="material-icons-outlined text-gray-300 text-[16px] shrink-0">info</span>
                    <span class="truncate"><?= e($notice['title']) ?></span>
                  </li>
                <?php endforeach; ?>
              </ul>
            <?php endif; ?>
          </div>

          <?php /* Pending Notifications */ ?>
          <div class="bg-white rounded-2xl p-6 shadow-sm border border-gray-100 flex flex-col">
            <div class="flex items-center justify-between mb-4">
              <div class="flex items-center gap-2">
                <span class="material-icons-outlined text-gray-400 text-[20px]">notifications_active</span>
                <h2 class="font-display text-lg font-bold text-gray-900">Pending Actions</h2>
              </div>
              <?php if ($pendingHubTotal > 0): ?>
                <span class="inline-flex items-center justify-center min-w-[22px] h-[22px] px-1.5 rounded-full bg-amber-500 text-white text-xs font-bold"><?= $pendingHubTotal ?></span>
              <?php endif; ?>
            </div>
            <?php if (empty($pendingHubItems)): ?>
              <div class="flex-1 flex flex-col items-center justify-center gap-2 text-gray-400 py-4">
                <span class="material-icons-outlined text-[32px] text-gray-200">check_circle</span>
                <p class="text-sm">All clear — nothing pending.</p>
              </div>
            <?php else: ?>
              <?php
                $typeIcons = [
                  'notice'                 => 'campaign',
                  'event'                  => 'event',
                  'member_of_year'         => 'emoji_events',
                  'fallen_wings'           => 'military_tech',
                  'chapter_change'         => 'swap_horiz',
                  'store_order'            => 'storefront',
                  'membership_application' => 'how_to_reg',
                  'feedback'               => 'feedback',
                ];
                $typeLabels = \App\Services\PendingRequestsService::types();
                $shownItems = array_slice($pendingHubItems, 0, 5);
              ?>
              <ul class="space-y-2 flex-1">
                <?php foreach ($shownItems as $item):
                  $icon = $typeIcons[$item['type']] ?? 'notifications';
                  $label = $typeLabels[$item['type']]['label'] ?? ucfirst(str_replace('_', ' ', $item['type']));
                  $detailUrl = $item['detail_url'] ?? '/admin/requests/index.php';
                ?>
                  <li>
                    <a href="<?= e($detailUrl) ?>" class="flex items-start gap-3 p-2.5 rounded-xl hover:bg-gray-50 transition group">
                      <span class="inline-flex items-center justify-center w-8 h-8 rounded-lg bg-amber-50 text-amber-500 shrink-0">
                        <span class="material-icons-outlined text-[16px]"><?= e($icon) ?></span>
                      </span>
                      <div class="min-w-0 flex-1">
                        <p class="text-xs font-semibold text-gray-400 uppercase tracking-wide"><?= e($label) ?></p>
                        <p class="text-sm font-medium text-gray-800 truncate"><?= e($item['title'] ?? '—') ?></p>
                      </div>
                      <span class="material-icons-outlined text-gray-300 group-hover:text-amber-500 text-[16px] shrink-0 mt-1">chevron_right</span>
                    </a>
                  </li>
                <?php endforeach; ?>
              </ul>
              <?php if ($pendingHubTotal > 5): ?>
                <a href="/admin/requests/index.php" class="mt-3 text-xs text-center text-blue-600 hover:underline">+<?= $pendingHubTotal - 5 ?> more — view all</a>
              <?php else: ?>
                <a href="/admin/requests/index.php" class="mt-3 text-xs text-center text-blue-600 hover:underline">View notification hub</a>
              <?php endif; ?>
            <?php endif; ?>
          </div>

          <?php /* Security */ ?>
          <div class="bg-white rounded-2xl p-6 shadow-sm border border-gray-100 flex flex-col">
            <div class="flex items-center gap-2 mb-4">
              <span class="material-icons-outlined text-gray-400 text-[20px]">security</span>
              <h2 class="font-display text-lg font-bold text-gray-900">Security</h2>
            </div>
            <dl class="space-y-3 flex-1">
              <div class="flex items-center justify-between">
                <dt class="text-xs text-gray-500 uppercase tracking-wide font-semibold">Fail Logins (24h)</dt>
                <dd class="text-lg font-bold <?= $failedLogins24h > 0 ? 'text-rose-600' : 'text-gray-900' ?>"><?= e((string) $failedLogins24h) ?></dd>
              </div>
              <div class="flex items-center justify-between">
                <dt class="text-xs text-gray-500 uppercase tracking-wide font-semibold">New Devices</dt>
                <dd class="text-lg font-bold <?= $newAdminDevices24h > 0 ? 'text-amber-600' : 'text-gray-900' ?>"><?= e((string) $newAdminDevices24h) ?></dd>
              </div>
              <div class="pt-2 border-t border-gray-100">
                <p class="text-xs text-gray-400">Baseline: <span class="font-medium text-gray-600"><?= e($fimRow['approved_at'] ?? 'Never') ?></span></p>
                <p class="text-xs text-gray-400 mt-1">Last scan: <span class="font-medium text-gray-600"><?= e($fimRow['last_scan_at'] ?? 'Never') ?></span></p>
              </div>
            </dl>
          </div>

        </section>

        <?php /* ── Recent Security Events ───────────────────────────────────── */ ?>
        <section class="bg-white rounded-2xl p-6 shadow-sm border border-gray-100">
          <div class="flex items-center gap-2 mb-4">
            <span class="material-icons-outlined text-gray-400 text-[20px]">history</span>
            <h2 class="font-display text-lg font-bold text-gray-900">Recent Security Events</h2>
          </div>
          <?php if (empty($recentSecurityEvents)): ?>
            <div class="flex flex-col items-center justify-center gap-2 py-8 text-gray-400">
              <span class="material-icons-outlined text-[40px] text-gray-200">verified_user</span>
              <p class="text-sm">No recent security events flagged by the system.</p>
            </div>
          <?php else: ?>
            <ul class="divide-y divide-gray-100">
              <?php foreach ($recentSecurityEvents as $event): ?>
                <li class="flex items-center justify-between py-2.5 text-sm">
                  <span class="font-medium text-gray-700"><?= e($event['action']) ?></span>
                  <span class="text-xs text-gray-400"><?= e($event['created_at']) ?></span>
                </li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
        </section>
      <?php elseif ($page === 'members'): ?>
        <section class="rounded-2xl border border-gray-200 bg-white p-6 shadow-sm text-sm">
          <h1 class="font-display text-2xl font-bold text-gray-900 mb-3">Members module is now here</h1>
          <p class="text-gray-600 mb-4">
            The legacy members section has moved to <a class="font-semibold text-primary"
              href="/admin/members">/admin/members</a>.
            Please use the new Members area for directory management, orders, refunds, and reporting.
          </p>
          <div class="flex flex-wrap gap-2">
            <a class="inline-flex items-center px-4 py-2 rounded-lg border border-gray-200 text-sm font-semibold text-gray-700"
              href="/admin/members">Open Members area</a>
          </div>
        </section>
      <?php elseif ($page === 'applications'): ?>
        <?php
        $statusFilter = strtoupper($_GET['status'] ?? 'PENDING');
        $allowedStatuses = ['PENDING', 'APPROVED', 'REJECTED'];
        if (!in_array($statusFilter, $allowedStatuses, true)) {
          $statusFilter = 'PENDING';
        }
        $statusCounts = ['PENDING' => 0, 'APPROVED' => 0, 'REJECTED' => 0];
        $statusRows = $pdo->query('SELECT status, COUNT(*) as total FROM membership_applications GROUP BY status')->fetchAll();
        foreach ($statusRows as $row) {
          $status = strtoupper($row['status']);
          if (isset($statusCounts[$status])) {
            $statusCounts[$status] = (int) $row['total'];
          }
        }
        $hasMemberNumberColumn = MemberRepository::hasMemberNumberColumn($pdo);
        $stmt = $pdo->prepare('SELECT a.*, m.first_name, m.last_name, m.email, m.phone, m.chapter_id, m.member_number_base, m.member_number_suffix' . ($hasMemberNumberColumn ? ', m.member_number' : '') . ', ' . ChapterRepository::displayNameSql($pdo) . ' as chapter_name, c.state as chapter_state FROM membership_applications a JOIN members m ON m.id = a.member_id LEFT JOIN chapters c ON c.id = m.chapter_id WHERE a.status = :status ORDER BY a.created_at ASC');
        $stmt->execute(['status' => $statusFilter]);
        $applications = $stmt->fetchAll();
        $chapters = ChapterRepository::listForSelection($pdo, false);
        $applicationRows = [];
        foreach ($applications as $application) {
          $notes = json_decode($application['notes'] ?? '', true);
          if (!is_array($notes)) {
            $notes = [];
          }
          $application['notes_data'] = $notes;
          $primaryBase = (int) ($application['member_number_base'] ?? 0);
          $primarySuffix = (int) ($application['member_number_suffix'] ?? 0);
          $primaryMemberNumber = $primaryBase > 0
            ? MembershipService::displayMembershipNumber($primaryBase, $primarySuffix)
            : trim((string) ($application['member_number'] ?? ''));
          $applicationRows[] = [
            'application' => $application,
            'display_name' => trim($application['first_name'] . ' ' . $application['last_name']),
            'display_type' => $application['member_type'],
            'linked_label' => null,
            'display_email' => $application['email'] ?? '',
            'member_number_display' => $primaryMemberNumber,
            'is_primary' => true,
          ];
          $associateSelected = $notes['membership']['associate_selected'] ?? false;
          $associateAdd = $notes['membership']['associate_add'] ?? '';
          $associate = $notes['associate'] ?? [];
          $associateName = trim(($associate['first_name'] ?? '') . ' ' . ($associate['last_name'] ?? ''));
          if ($associateSelected && $associateAdd === 'yes' && $associateName !== '') {
            $applicationRows[] = [
              'application' => $application,
              'display_name' => $associateName,
              'display_type' => 'ASSOCIATE',
              'linked_label' => 'Linked to application #' . (string) $application['id'],
              'display_email' => $associate['email'] ?? '',
              'member_number_display' => '',
              'is_primary' => false,
            ];
          }
        }
        $statusLabels = [
          'PENDING' => ['label' => 'Pending', 'classes' => 'bg-amber-100 text-amber-800'],
          'APPROVED' => ['label' => 'Approved', 'classes' => 'bg-emerald-100 text-emerald-800'],
          'REJECTED' => ['label' => 'Rejected', 'classes' => 'bg-rose-100 text-rose-800'],
        ];
        ?>
        <section class="grid gap-4 sm:grid-cols-3">
          <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center justify-between">
            <div>
              <p class="text-xs uppercase tracking-[0.3em] text-gray-500">Pending</p>
              <p class="text-2xl font-semibold text-gray-900"><?= e((string) $statusCounts['PENDING']) ?></p>
            </div>
            <div class="h-10 w-10 rounded-full bg-amber-100 text-amber-700 flex items-center justify-center">
              <span class="material-icons-outlined text-base">hourglass_top</span>
            </div>
          </div>
          <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center justify-between">
            <div>
              <p class="text-xs uppercase tracking-[0.3em] text-gray-500">Approved</p>
              <p class="text-2xl font-semibold text-gray-900"><?= e((string) $statusCounts['APPROVED']) ?></p>
            </div>
            <div class="h-10 w-10 rounded-full bg-emerald-100 text-emerald-700 flex items-center justify-center">
              <span class="material-icons-outlined text-base">check_circle</span>
            </div>
          </div>
          <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center justify-between">
            <div>
              <p class="text-xs uppercase tracking-[0.3em] text-gray-500">Rejected</p>
              <p class="text-2xl font-semibold text-gray-900"><?= e((string) $statusCounts['REJECTED']) ?></p>
            </div>
            <div class="h-10 w-10 rounded-full bg-rose-100 text-rose-700 flex items-center justify-center">
              <span class="material-icons-outlined text-base">block</span>
            </div>
          </div>
        </section>

        <section data-tour="approve-app-panel" class="rounded-2xl border border-gray-200 bg-white shadow-sm">
          <div
            class="border-b border-gray-100 px-5 py-4 flex flex-col gap-2 md:flex-row md:items-center md:justify-between">
            <div>
              <h1 class="font-display text-2xl font-bold text-gray-900">Applications</h1>
              <p class="text-sm text-gray-500">Review and action membership applications.</p>
            </div>
            <div data-tour="approve-app-filters" class="flex flex-wrap items-center gap-2">
              <?php foreach ($statusLabels as $statusKey => $statusMeta): ?>
                <a class="inline-flex items-center gap-2 rounded-full border px-4 py-2 text-xs font-semibold <?= $statusFilter === $statusKey ? 'border-gray-900 text-gray-900' : 'border-gray-200 text-gray-600 hover:border-gray-300' ?>"
                  href="/admin/index.php?page=applications&status=<?= strtolower($statusKey) ?>">
                  <?= e($statusMeta['label']) ?>
                  <span
                    class="rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-600"><?= e((string) $statusCounts[$statusKey]) ?></span>
                </a>
              <?php endforeach; ?>
            </div>
          </div>
          <div data-tour="approve-app-table" class="overflow-x-auto">
            <table class="w-full text-sm">
              <thead class="text-left text-xs uppercase text-gray-500 border-b">
                <tr>
                  <th class="py-3 px-5">Name</th>
                  <th class="py-3 pr-4">Type</th>
                  <th class="py-3 pr-4">Submitted</th>
                  <th class="py-3 pr-4">Status</th>
                  <th class="py-3 pr-4">Member ID</th>
                  <th class="py-3 pr-4">Chapter</th>
                  <th class="py-3 pr-4">Assign Chapter</th>
                  <th class="py-3 pr-4">Approve</th>
                  <th class="py-3 pr-4">Reject</th>
                  <th class="py-3 pr-4">Resend Email</th>
                  <th class="py-3 pr-5">Details</th>
                </tr>
              </thead>
              <tbody class="divide-y">
                <?php $applicationRowIndex = 0; ?>
                <?php foreach ($applicationRows as $row): ?>
                  <?php
                  $application = $row['application'];
                  $statusMeta = $statusLabels[$application['status']] ?? ['label' => $application['status'], 'classes' => 'bg-slate-100 text-slate-800'];
                  $canApprove = $application['status'] !== 'APPROVED';
                  $canReject = $application['status'] === 'PENDING';
                  $isFirstApplicationRow = ($applicationRowIndex === 0);
                  $applicationRowIndex++;
                  $requestedChapterName = '';
                  $requestedChapterId = $application['notes_data']['requested_chapter_id'] ?? null;
                  if ($requestedChapterId) {
                    foreach ($chapters as $chapter) {
                      if ((int) $chapter['id'] === (int) $requestedChapterId) {
                        $requestedChapterName = $chapter['display_label'] ?? $chapter['name'];
                        break;
                      }
                    }
                  }
                  ?>
                  <tr>
                    <td class="py-4 px-5 text-gray-900">
                      <div class="font-semibold"><?= e($row['display_name']) ?></div>
                      <?php if ($row['linked_label']): ?>
                        <div class="text-xs text-gray-500"><?= e($row['linked_label']) ?></div>
                      <?php endif; ?>
                      <?php if (!empty($row['display_email'])): ?>
                        <div class="text-xs text-gray-500"><?= e($row['display_email']) ?></div>
                      <?php endif; ?>
                    </td>
                    <td class="py-4 pr-4 text-gray-600"><?= e($row['display_type']) ?></td>
                    <td class="py-4 pr-4 text-gray-600"><?= e($application['created_at']) ?></td>
                    <td class="py-4 pr-4">
                      <span
                        class="inline-flex items-center rounded-full px-2.5 py-1 text-xs font-semibold <?= $statusMeta['classes'] ?>">
                        <?= e($statusMeta['label']) ?>
                      </span>
                    </td>
                    <td class="py-4 pr-4 text-gray-700 font-medium">
                      <?php if (!empty($row['member_number_display'])): ?>
                        <?= e($row['member_number_display']) ?>
                      <?php elseif (!$row['is_primary']): ?>
                        <span class="text-xs text-gray-400 italic">Assigned with primary</span>
                      <?php else: ?>
                        <span class="text-xs text-gray-400">Not assigned</span>
                      <?php endif; ?>
                    </td>
                    <td class="py-4 pr-4 text-gray-600">
                      <?= e($application['chapter_name'] ? $application['chapter_name'] . ' (' . $application['chapter_state'] . ')' : 'Unassigned') ?>
                      <?php if ($requestedChapterName): ?>
                        <div class="text-xs text-gray-500">Requested: <?= e($requestedChapterName) ?></div>
                      <?php endif; ?>
                    </td>
                    <td class="py-4 pr-4">
                      <form method="post" class="flex flex-col gap-2" <?= $isFirstApplicationRow ? 'data-tour="approve-app-chapter"' : '' ?>>
                        <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
                        <input type="hidden" name="member_id" value="<?= e((string) $application['member_id']) ?>">
                        <select name="assign_chapter_id"
                          class="rounded-lg border border-gray-200 px-2 py-1 text-xs text-gray-700">
                          <option value="">Assign chapter</option>
                          <?php foreach ($chapters as $chapter): ?>
                            <option value="<?= e((string) $chapter['id']) ?>" <?= (int) $chapter['id'] === (int) $application['chapter_id'] ? 'selected' : '' ?>><?= e($chapter['display_label'] ?? $chapter['name']) ?></option>
                          <?php endforeach; ?>
                        </select>
                        <button
                          class="inline-flex items-center justify-center rounded-lg border border-gray-200 px-3 py-1.5 text-xs font-semibold text-gray-700 hover:border-gray-300"
                          type="submit">Assign</button>
                      </form>
                    </td>
                    <td class="py-4 pr-4">
                      <?php if ($canApprove): ?>
                        <?php
                        $approveDialogBase = (int) ($application['member_number_base'] ?? 0);
                        $approveDialogSuffix = (int) ($application['member_number_suffix'] ?? 0);
                        $approveDialogMemberNumber = $approveDialogBase > 0
                          ? MembershipService::displayMembershipNumber($approveDialogBase, $approveDialogSuffix)
                          : '';
                        ?>
                        <button type="button"
                          <?= $isFirstApplicationRow ? 'data-tour="approve-app-button"' : '' ?>
                          class="inline-flex items-center justify-center rounded-full border border-emerald-200 bg-emerald-50 text-emerald-700 h-9 w-9 hover:bg-emerald-100"
                          data-approve-open data-app-id="<?= e((string) $application['id']) ?>"
                          data-app-name="<?= e(trim($application['first_name'] . ' ' . $application['last_name'])) ?>"
                          data-member-number="<?= e($approveDialogMemberNumber) ?>">
                          <span class="material-icons-outlined text-base">check</span>
                        </button>
                      <?php else: ?>
                        <span
                          class="inline-flex items-center justify-center rounded-full border border-emerald-200 bg-emerald-50 text-emerald-700 h-9 w-9 opacity-50 cursor-not-allowed"
                          title="Already approved">
                          <span class="material-icons-outlined text-base">check</span>
                        </span>
                      <?php endif; ?>
                    </td>
                    <td class="py-4 pr-4">
                      <?php if ($canReject): ?>
                        <button type="button"
                          class="inline-flex items-center justify-center rounded-full border border-rose-200 bg-rose-50 text-rose-700 h-9 w-9 hover:bg-rose-100"
                          data-reject-open data-app-id="<?= e((string) $application['id']) ?>"
                          data-app-name="<?= e($row['display_name']) ?>">
                          <span class="material-icons-outlined text-base">close</span>
                        </button>
                      <?php else: ?>
                        <span
                          class="inline-flex items-center justify-center rounded-full border border-rose-200 bg-rose-50 text-rose-700 h-9 w-9 opacity-50 cursor-not-allowed"
                          title="Cannot reject">
                          <span class="material-icons-outlined text-base">close</span>
                        </span>
                      <?php endif; ?>
                    </td>
                    <td class="py-4 pr-4">
                      <form method="post">
                        <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
                        <input type="hidden" name="resend_approval_id" value="<?= e((string) $application['id']) ?>">
                        <button
                          class="inline-flex items-center justify-center rounded-full border border-blue-200 bg-blue-50 text-blue-700 h-9 w-9 hover:bg-blue-100 <?= $application['status'] !== 'APPROVED' ? 'opacity-50 cursor-not-allowed' : '' ?>"
                          type="submit" <?= $application['status'] !== 'APPROVED' ? 'disabled' : '' ?>
                          title="Resend approval email">
                          <span class="material-icons-outlined text-base">forward_to_inbox</span>
                        </button>
                      </form>
                    </td>
                    <td class="py-4 pr-5">
                      <a <?= $isFirstApplicationRow ? 'data-tour="approve-app-view"' : '' ?>
                        class="inline-flex items-center gap-2 rounded-full border border-gray-200 px-3 py-1.5 text-xs font-semibold text-gray-700 hover:border-gray-300"
                        href="/admin/applications/view.php?id=<?= e((string) $application['id']) ?>&status=<?= strtolower($statusFilter) ?>">
                        <span class="material-icons-outlined text-base">visibility</span>
                        View
                      </a>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </section>

        <dialog id="approve-dialog" class="rounded-2xl border border-gray-200 shadow-xl p-0 w-full max-w-lg">
          <form method="post" class="p-6 space-y-4">
            <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
            <input type="hidden" name="approve_id" id="approve-id">
            <div>
              <h2 class="text-lg font-semibold text-gray-900">Approve application</h2>
              <p class="text-sm text-gray-600">You're about to approve <span class="font-semibold"
                  id="approve-name"></span>.</p>
            </div>
            <label class="block space-y-1">
              <span class="text-sm font-medium text-gray-800">Member ID</span>
              <input type="text" name="member_number_input" id="approve-member-number" required
                class="w-full rounded-lg border border-gray-200 px-3 py-2 text-sm focus:border-primary focus:ring-2 focus:ring-primary/30"
                placeholder="e.g. 1234 (Full) or 1234.2 (Associate)" autocomplete="off">
              <span class="block text-xs text-gray-500">Type the member number you want to assign. For applications with an associate, the associate gets the next suffix off this number automatically.</span>
            </label>
            <div class="flex flex-wrap gap-2">
              <button class="inline-flex items-center rounded-lg bg-primary px-4 py-2 text-xs font-semibold text-gray-900"
                type="submit">Yes, approve</button>
              <button
                class="inline-flex items-center rounded-lg border border-gray-200 px-4 py-2 text-xs font-semibold text-gray-700"
                type="button" data-dialog-close>Cancel</button>
            </div>
          </form>
        </dialog>

        <dialog id="reject-dialog" class="rounded-2xl border border-gray-200 shadow-xl p-0 w-full max-w-lg">
          <form method="post" class="p-6 space-y-4">
            <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
            <input type="hidden" name="reject_id" id="reject-id">
            <div>
              <h2 class="text-lg font-semibold text-gray-900">Reject application</h2>
              <p class="text-sm text-gray-600">Provide a one-line reason for rejecting <span class="font-semibold"
                  id="reject-name"></span>.</p>
            </div>
            <input type="text" name="reason" maxlength="255" required
              class="w-full rounded-lg border border-gray-200 px-3 py-2 text-sm focus:border-primary focus:ring-2 focus:ring-primary/30"
              placeholder="Reason for rejection">
            <div class="flex flex-wrap gap-2">
              <button class="inline-flex items-center rounded-lg bg-rose-600 px-4 py-2 text-xs font-semibold text-white"
                type="submit">Reject</button>
              <button
                class="inline-flex items-center rounded-lg border border-gray-200 px-4 py-2 text-xs font-semibold text-gray-700"
                type="button" data-dialog-close>Cancel</button>
            </div>
          </form>
        </dialog>

        <script>
          (() => {
            const approveDialog = document.getElementById('approve-dialog');
            const rejectDialog = document.getElementById('reject-dialog');
            const approveId = document.getElementById('approve-id');
            const rejectId = document.getElementById('reject-id');
            const approveName = document.getElementById('approve-name');
            const rejectName = document.getElementById('reject-name');
            const approveMemberNumber = document.getElementById('approve-member-number');

            if (!approveDialog || !rejectDialog || typeof approveDialog.showModal !== 'function') {
              return;
            }

            document.querySelectorAll('[data-approve-open]').forEach((button) => {
              button.addEventListener('click', () => {
                approveId.value = button.dataset.appId || '';
                approveName.textContent = button.dataset.appName || 'this applicant';
                if (approveMemberNumber) {
                  approveMemberNumber.value = button.dataset.memberNumber || '';
                  setTimeout(() => approveMemberNumber.focus(), 0);
                }
                approveDialog.showModal();
              });
            });

            document.querySelectorAll('[data-reject-open]').forEach((button) => {
              button.addEventListener('click', () => {
                rejectId.value = button.dataset.appId || '';
                rejectName.textContent = button.dataset.appName || 'this applicant';
                rejectDialog.showModal();
              });
            });

            document.querySelectorAll('[data-dialog-close]').forEach((button) => {
              button.addEventListener('click', (event) => {
                event.preventDefault();
                approveDialog.close();
                rejectDialog.close();
              });
            });
          })();
        </script>
      <?php elseif ($page === 'payments'): ?>
        <?php
        $channel = PaymentSettingsService::getChannelByCode('primary');
        $paymentSettings = PaymentSettingsService::getSettingsByChannelId((int) $channel['id']);
        $stripeSettings = StripeSettingsService::getSettings();
        $activeKeys = StripeSettingsService::getActiveKeys();
        $webhookHealth = StripeSettingsService::webhookHealth($paymentSettings);
        $isConnected = !empty($activeKeys['secret_key']) && !empty($activeKeys['publishable_key']);
        $canRefund = AdminMemberAccess::canRefund($user);

        $canManualOrderFix = AdminMemberAccess::canManualOrderFix($user);
        $hasVoidedCol = false;
        try {
          $hasVoidedCol = (bool) $pdo->query("SHOW COLUMNS FROM orders LIKE 'voided_at'")->fetchColumn();
        } catch (\Throwable $e) {
          $hasVoidedCol = false;
        }

        $ordersPerPage = 10;
        $ordersPage = max(1, (int) ($_GET['orders_page'] ?? 1));
        $ordersSearch = trim((string) ($_GET['orders_q'] ?? ''));
        $ordersStatusFilter = trim((string) ($_GET['orders_status'] ?? ''));
        $ordersTypeFilter = trim((string) ($_GET['orders_type'] ?? ''));
        $ordersFrom = trim((string) ($_GET['orders_from'] ?? ''));
        $ordersTo = trim((string) ($_GET['orders_to'] ?? ''));
        $ordersVoided = trim((string) ($_GET['orders_voided'] ?? 'hide'));
        $allowedStatuses = ['paid', 'pending', 'failed', 'refunded', 'cancelled'];
        $allowedTypes = ['membership', 'store'];
        if ($ordersStatusFilter !== '' && !in_array($ordersStatusFilter, $allowedStatuses, true)) {
          $ordersStatusFilter = '';
        }
        if ($ordersTypeFilter !== '' && !in_array($ordersTypeFilter, $allowedTypes, true)) {
          $ordersTypeFilter = '';
        }
        if (!in_array($ordersVoided, ['hide', 'show', 'only'], true)) {
          $ordersVoided = 'hide';
        }
        $isValidDate = static function (string $value): bool {
          return $value !== '' && (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $value);
        };
        $ordersConditions = [];
        $ordersParams = [];
        if ($ordersSearch !== '') {
          $ordersConditions[] = '(o.order_number LIKE :q1 OR u.name LIKE :q2 OR u.email LIKE :q3)';
          $like = '%' . $ordersSearch . '%';
          $ordersParams[':q1'] = $like;
          $ordersParams[':q2'] = $like;
          $ordersParams[':q3'] = $like;
        }
        if ($ordersStatusFilter !== '') {
          $ordersConditions[] = 'o.status = :status';
          $ordersParams[':status'] = $ordersStatusFilter;
        }
        if ($ordersTypeFilter !== '') {
          $ordersConditions[] = 'o.order_type = :otype';
          $ordersParams[':otype'] = $ordersTypeFilter;
        }
        if ($isValidDate($ordersFrom)) {
          $ordersConditions[] = 'o.created_at >= :ofrom';
          $ordersParams[':ofrom'] = $ordersFrom . ' 00:00:00';
        }
        if ($isValidDate($ordersTo)) {
          $ordersConditions[] = 'o.created_at <= :oto';
          $ordersParams[':oto'] = $ordersTo . ' 23:59:59';
        }
        if ($hasVoidedCol) {
          if ($ordersVoided === 'hide') {
            $ordersConditions[] = 'o.voided_at IS NULL';
          } elseif ($ordersVoided === 'only') {
            $ordersConditions[] = 'o.voided_at IS NOT NULL';
          }
        }
        $ordersWhere = $ordersConditions ? 'WHERE ' . implode(' AND ', $ordersConditions) : '';
        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM orders o LEFT JOIN users u ON u.id = o.user_id {$ordersWhere}");
        $countStmt->execute($ordersParams);
        $ordersTotal = (int) $countStmt->fetchColumn();
        $ordersTotalPages = max(1, (int) ceil($ordersTotal / $ordersPerPage));
        $ordersPage = min($ordersPage, $ordersTotalPages);
        $ordersOffset = ($ordersPage - 1) * $ordersPerPage;
        $listStmt = $pdo->prepare("SELECT o.*, u.name, u.email FROM orders o LEFT JOIN users u ON u.id = o.user_id {$ordersWhere} ORDER BY o.created_at DESC LIMIT {$ordersPerPage} OFFSET {$ordersOffset}");
        $listStmt->execute($ordersParams);
        $orders = $listStmt->fetchAll();

        $hasActiveFilter = $ordersStatusFilter !== '' || $ordersTypeFilter !== '' || $isValidDate($ordersFrom) || $isValidDate($ordersTo) || $ordersVoided !== 'hide';
        $activeFilterCount = (int) ($ordersStatusFilter !== '') + (int) ($ordersTypeFilter !== '') + (int) $isValidDate($ordersFrom) + (int) $isValidDate($ordersTo) + (int) ($ordersVoided !== 'hide');

        $webhookEvents = $pdo->query('SELECT * FROM webhook_events ORDER BY received_at DESC LIMIT 50')->fetchAll();

        $maskKey = static function (string $key, int $prefixLen = 8): string {
          if ($key === '') return '';
          return substr($key, 0, $prefixLen) . '••••••••';
        };
        $pkRaw = (string) ($activeKeys['publishable_key'] ?? '');
        $skRaw = (string) ($activeKeys['secret_key'] ?? '');
        $whsecRaw = (string) ($stripeSettings['webhook_secret'] ?? '');
        $pkMasked = $maskKey($pkRaw, 8);
        $skMasked = $maskKey($skRaw, 8);
        $whsecMasked = $whsecRaw !== '' ? (substr($whsecRaw, 0, 6) . '••••••••') : '';
        $modeLabel = strtoupper((string) ($activeKeys['mode'] ?? 'test'));
        $pdfEnabled = !empty($paymentSettings['generate_pdf']);
        $invoicePrefix = $paymentSettings['invoice_prefix'] ?? 'INV';
        $lastWebhook = $webhookHealth['last_received_at'] ?? null;
        $lastWebhookError = $webhookHealth['last_error'] ?? null;
        $systemsOperational = $isConnected && !$lastWebhookError;
        $canEditSettings = function_exists('can_access_path') && can_access_path($user, '/admin/settings/index.php');
        ?>

        <section class="space-y-6" data-tour="admin-payments-page">
          <div class="flex flex-wrap items-center gap-3" data-tour="admin-payments-header">
            <h1 class="font-display text-2xl font-bold text-gray-900">Payments &amp; Settings</h1>
            <span class="inline-flex items-center gap-1.5 rounded-full <?= $systemsOperational ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-700' ?> px-2.5 py-1 text-[11px] font-semibold tracking-wide">
              <span class="h-1.5 w-1.5 rounded-full <?= $systemsOperational ? 'bg-emerald-500' : 'bg-rose-500' ?>"></span>
              <?= $systemsOperational ? 'SYSTEM ONLINE' : 'NEEDS ATTENTION' ?>
            </span>
          </div>

          <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
            <div class="lg:col-span-2 bg-white rounded-2xl border border-gray-100 shadow-sm p-6" data-tour="admin-payments-stripe-status">
              <div class="flex items-start justify-between gap-4 mb-5">
                <div class="flex items-center gap-3">
                  <span class="inline-flex h-9 w-9 items-center justify-center rounded-xl bg-emerald-50 text-emerald-600">
                    <span class="material-icons-outlined text-[20px]">payments</span>
                  </span>
                  <div>
                    <h2 class="text-sm font-semibold uppercase tracking-[0.18em] text-slate-700">Stripe Connection (Primary)</h2>
                    <p class="mt-0.5 text-xs text-slate-500">Managed via the secure infrastructure gateway.</p>
                  </div>
                </div>
                <?php if ($canEditSettings): ?>
                  <a href="/admin/settings/index.php?section=payments"
                    class="inline-flex items-center gap-2 rounded-xl bg-gray-900 px-3.5 py-2 text-xs font-semibold text-white hover:bg-gray-800">
                    Go to Stripe Settings
                    <span class="material-icons-outlined text-[14px]">open_in_new</span>
                  </a>
                <?php endif; ?>
              </div>

              <div class="grid grid-cols-1 md:grid-cols-2 gap-x-8 gap-y-4 text-sm">
                <div class="flex items-center justify-between">
                  <span class="text-slate-500">Status</span>
                  <span class="font-semibold <?= $isConnected ? 'text-emerald-600' : 'text-rose-600' ?>">
                    <?= $isConnected ? 'Connected' : 'Not connected' ?>
                  </span>
                </div>
                <div class="flex items-center justify-between">
                  <span class="text-slate-500">Publishable key</span>
                  <span class="flex items-center gap-2">
                    <span class="font-mono text-xs text-slate-800" data-key-display="pk"><?= e($pkMasked !== '' ? $pkMasked : 'Not set') ?></span>
                    <?php if ($pkMasked !== ''): ?>
                      <button type="button"
                        class="text-slate-400 hover:text-slate-700"
                        data-toggle-key="pk"
                        data-key-real="<?= e($pkRaw) ?>"
                        data-key-mask="<?= e($pkMasked) ?>"
                        aria-label="Reveal publishable key">
                        <span class="material-icons-outlined text-[16px]">visibility</span>
                      </button>
                    <?php endif; ?>
                  </span>
                </div>
                <div class="flex items-center justify-between">
                  <span class="text-slate-500">Mode</span>
                  <span class="inline-flex items-center rounded-md <?= $modeLabel === 'LIVE' ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-700' ?> px-2 py-0.5 text-[11px] font-bold tracking-wide"><?= e($modeLabel) ?></span>
                </div>
                <div class="flex items-center justify-between">
                  <span class="text-slate-500">Secret key</span>
                  <span class="flex items-center gap-2">
                    <span class="font-mono text-xs text-slate-800"><?= e($skMasked !== '' ? $skMasked : 'Not set') ?></span>
                    <?php if ($skMasked !== ''): ?>
                      <span class="text-slate-300" title="Hidden — manage in Stripe Settings">
                        <span class="material-icons-outlined text-[16px]">visibility_off</span>
                      </span>
                    <?php endif; ?>
                  </span>
                </div>
                <div class="flex items-center justify-between">
                  <span class="text-slate-500">Currency</span>
                  <span class="font-semibold text-slate-800">AUD ($)</span>
                </div>
                <div class="flex items-center justify-between">
                  <span class="text-slate-500">Webhook secret</span>
                  <span class="flex items-center gap-2">
                    <span class="font-mono text-xs text-slate-800"><?= e($whsecMasked !== '' ? $whsecMasked : 'Not set') ?></span>
                    <?php if ($whsecMasked !== ''): ?>
                      <span class="text-slate-300" title="Hidden — manage in Stripe Settings">
                        <span class="material-icons-outlined text-[16px]">visibility_off</span>
                      </span>
                    <?php endif; ?>
                  </span>
                </div>
              </div>

              <div class="mt-5 pt-4 border-t border-gray-100 flex flex-wrap items-center justify-between gap-3 text-xs">
                <span class="text-slate-500">Last successful webhook:
                  <span class="font-semibold text-slate-700"><?= e($lastWebhook ?: 'Never') ?></span>
                </span>
                <span class="<?= $systemsOperational ? 'text-emerald-600' : 'text-rose-600' ?> font-semibold">
                  <?= $systemsOperational ? 'All systems operational' : ($lastWebhookError ? 'Last error: ' . e($lastWebhookError) : 'Not connected') ?>
                </span>
              </div>
            </div>

            <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-6 space-y-5">
              <h2 class="font-display text-lg font-bold text-gray-900">Billing Configuration</h2>

              <div class="flex items-start justify-between gap-3">
                <div>
                  <p class="text-sm font-semibold text-slate-800">Invoice prefix</p>
                  <p class="text-xs text-slate-500">Custom label for store orders</p>
                </div>
                <span class="rounded-lg bg-gray-100 px-2.5 py-1 text-xs font-bold tracking-wide text-slate-700"><?= e($invoicePrefix) ?></span>
              </div>

              <div class="flex items-start justify-between gap-3">
                <div>
                  <p class="text-sm font-semibold text-slate-800">PDF Invoices</p>
                  <p class="text-xs text-slate-500">Auto-generate upon payment</p>
                </div>
                <span class="relative inline-flex h-6 w-11 items-center rounded-full <?= $pdfEnabled ? 'bg-gray-900' : 'bg-gray-300' ?>">
                  <span class="inline-block h-5 w-5 rounded-full bg-white transition <?= $pdfEnabled ? 'translate-x-5' : 'translate-x-0.5' ?>"></span>
                </span>
              </div>

              <div class="flex items-start justify-between gap-3">
                <div>
                  <p class="text-sm font-semibold text-slate-800">Refund permissions</p>
                  <p class="text-xs text-slate-500">Restricted to Admin/Treasurer</p>
                </div>
                <div class="flex -space-x-1.5">
                  <span class="inline-flex h-7 w-7 items-center justify-center rounded-full bg-amber-100 text-[10px] font-bold text-amber-800 ring-2 ring-white">AD</span>
                  <span class="inline-flex h-7 w-7 items-center justify-center rounded-full bg-amber-50 text-[10px] font-bold text-amber-700 ring-2 ring-white">TR</span>
                </div>
              </div>

              <?php if ($canEditSettings): ?>
                <a href="/admin/settings/index.php?section=payments"
                  class="block w-full text-center rounded-xl border border-gray-200 px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-gray-50">
                  Edit Global Settings
                </a>
              <?php endif; ?>
            </div>
          </div>

          <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-6" data-tour="admin-payments-transactions">
            <div class="flex flex-wrap items-center justify-between gap-3 mb-5">
              <div class="flex items-center gap-2">
                <h2 class="font-display text-xl font-bold text-gray-900">Recent Transactions</h2>
                <span class="rounded-md bg-gray-900 px-2 py-0.5 text-[10px] font-bold tracking-wider text-white">NEW</span>
              </div>
              <form method="get" class="flex flex-wrap items-center gap-2" id="orders-filter-form">
                <input type="hidden" name="page" value="payments">
                <label class="relative" data-tour="admin-payments-search">
                  <span class="material-icons-outlined absolute left-3 top-1/2 -translate-y-1/2 text-[18px] text-slate-400">search</span>
                  <input type="text" name="orders_q" value="<?= e($ordersSearch) ?>"
                    placeholder="Search orders..."
                    class="rounded-xl border border-gray-200 bg-white pl-9 pr-3 py-2 text-sm w-64 focus:outline-none focus:ring-2 focus:ring-gray-200">
                </label>
                <button type="button"
                  data-filter-toggle
                  data-tour="admin-payments-filters"
                  class="relative inline-flex h-9 items-center gap-1.5 rounded-xl border border-gray-200 px-3 text-sm font-semibold text-slate-600 hover:bg-gray-50"
                  aria-expanded="<?= $hasActiveFilter ? 'true' : 'false' ?>"
                  aria-controls="orders-filter-panel">
                  <span class="material-icons-outlined text-[18px]">tune</span>
                  <span>Filters</span>
                  <?php if ($activeFilterCount > 0): ?>
                    <span class="inline-flex h-5 min-w-[20px] items-center justify-center rounded-full bg-gray-900 px-1.5 text-[10px] font-bold text-white"><?= e((string) $activeFilterCount) ?></span>
                  <?php endif; ?>
                </button>
                <button type="submit"
                  class="inline-flex h-9 items-center rounded-xl bg-gray-900 px-3 text-xs font-semibold text-white hover:bg-gray-800">
                  Apply
                </button>
                <?php if ($hasActiveFilter || $ordersSearch !== ''): ?>
                  <a href="?page=payments"
                    class="inline-flex h-9 items-center rounded-xl border border-gray-200 px-3 text-xs font-semibold text-slate-600 hover:bg-gray-50">
                    Clear
                  </a>
                <?php endif; ?>

                <div id="orders-filter-panel"
                  class="w-full <?= $hasActiveFilter ? '' : 'hidden' ?> mt-2 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3 rounded-xl border border-gray-200 bg-gray-50 p-4">
                  <label class="text-xs font-semibold text-slate-600">
                    Status
                    <select name="orders_status" class="mt-1 w-full rounded-lg border border-gray-200 bg-white px-2 py-1.5 text-sm">
                      <option value="">All statuses</option>
                      <?php foreach ($allowedStatuses as $s): ?>
                        <option value="<?= e($s) ?>" <?= $ordersStatusFilter === $s ? 'selected' : '' ?>><?= e(ucfirst($s)) ?></option>
                      <?php endforeach; ?>
                    </select>
                  </label>
                  <label class="text-xs font-semibold text-slate-600">
                    Type
                    <select name="orders_type" class="mt-1 w-full rounded-lg border border-gray-200 bg-white px-2 py-1.5 text-sm">
                      <option value="">All types</option>
                      <?php foreach ($allowedTypes as $t): ?>
                        <option value="<?= e($t) ?>" <?= $ordersTypeFilter === $t ? 'selected' : '' ?>><?= e(ucfirst($t)) ?></option>
                      <?php endforeach; ?>
                    </select>
                  </label>
                  <label class="text-xs font-semibold text-slate-600">
                    From
                    <input type="date" name="orders_from" value="<?= e($ordersFrom) ?>"
                      class="mt-1 w-full rounded-lg border border-gray-200 bg-white px-2 py-1.5 text-sm">
                  </label>
                  <label class="text-xs font-semibold text-slate-600">
                    To
                    <input type="date" name="orders_to" value="<?= e($ordersTo) ?>"
                      class="mt-1 w-full rounded-lg border border-gray-200 bg-white px-2 py-1.5 text-sm">
                  </label>
                  <?php if ($hasVoidedCol): ?>
                    <label class="text-xs font-semibold text-slate-600">
                      Voided
                      <select name="orders_voided" class="mt-1 w-full rounded-lg border border-gray-200 bg-white px-2 py-1.5 text-sm">
                        <option value="hide" <?= $ordersVoided === 'hide' ? 'selected' : '' ?>>Hide voided</option>
                        <option value="show" <?= $ordersVoided === 'show' ? 'selected' : '' ?>>Include voided</option>
                        <option value="only" <?= $ordersVoided === 'only' ? 'selected' : '' ?>>Voided only</option>
                      </select>
                    </label>
                  <?php endif; ?>
                </div>
              </form>
            </div>

            <div class="overflow-x-auto">
              <table class="w-full text-sm">
                <thead class="text-left text-[11px] uppercase tracking-wider text-slate-500 border-b border-gray-100">
                  <tr>
                    <th class="py-3 pr-4 font-semibold">Date / Time</th>
                    <th class="py-3 pr-4 font-semibold">Order ID</th>
                    <th class="py-3 pr-4 font-semibold">Customer</th>
                    <th class="py-3 pr-4 font-semibold">Type</th>
                    <th class="py-3 pr-4 font-semibold">Total</th>
                    <th class="py-3 pr-4 font-semibold">Status</th>
                    <th class="py-3 font-semibold">Action</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                  <?php $isFirstPaymentRow = true; foreach ($orders as $order): ?>
                    <?php
                    $orderNumber = $order['order_number'] ?? ('ORD-' . $order['id']);
                    $orderTypeRaw = (string) ($order['order_type'] ?? '');
                    $isMembership = $orderTypeRaw === 'membership';
                    $isStore = $orderTypeRaw === 'store';
                    $orderViewUrl = null;
                    if (!empty($order['member_id']) && $isMembership) {
                      $orderViewUrl = '/admin/members/view.php?id=' . urlencode((string) $order['member_id'])
                        . '&tab=orders&orders_section=membership&order_id=' . urlencode((string) $order['id']);
                    } elseif ($isStore && !empty($order['order_number'])) {
                      $orderViewUrl = '/admin/store/orders/' . urlencode((string) $order['order_number']);
                    }
                    $status = strtolower((string) $order['status']);
                    $isVoided = $hasVoidedCol && !empty($order['voided_at']);
                    $statusStyles = [
                      'paid' => 'bg-emerald-50 text-emerald-700',
                      'pending' => 'bg-amber-50 text-amber-700',
                      'failed' => 'bg-rose-50 text-rose-700',
                      'refunded' => 'bg-slate-100 text-slate-700',
                      'cancelled' => 'bg-slate-100 text-slate-500',
                    ];
                    $statusClass = $statusStyles[$status] ?? 'bg-slate-100 text-slate-700';
                    $typeClass = $isMembership ? 'bg-indigo-50 text-indigo-700' : ($isStore ? 'bg-sky-50 text-sky-700' : 'bg-slate-100 text-slate-700');
                    $createdAt = (string) $order['created_at'];
                    $canRefundRow = $canRefund && $status === 'paid' && !$isVoided;
                    $canVoidRow = $canManualOrderFix && !$isVoided && $status !== 'refunded';
                    $canUnvoidRow = $canManualOrderFix && $isVoided;
                    $canDeleteRow = $canManualOrderFix;
                    ?>
                    <tr class="<?= $orderViewUrl ? 'cursor-pointer' : '' ?> hover:bg-gray-50/60 <?= $isVoided ? 'opacity-60' : '' ?>"
                      <?= $orderViewUrl ? 'data-row-href="' . e($orderViewUrl) . '"' : '' ?>>
                      <td class="py-4 pr-4 align-top">
                        <span class="block font-medium text-slate-800"><?= e(substr($createdAt, 0, 10)) ?></span>
                        <span class="block text-xs text-slate-500"><?= e(substr($createdAt, 11, 8)) ?></span>
                      </td>
                      <td class="py-4 pr-4 align-top">
                        <span class="font-mono text-xs font-semibold <?= $orderViewUrl ? 'text-indigo-600' : 'text-slate-600' ?>">#<?= e($orderNumber) ?></span>
                        <?php if ($isVoided): ?>
                          <span class="ml-2 inline-flex items-center rounded-md bg-rose-50 px-1.5 py-0.5 text-[9px] font-bold tracking-wide text-rose-700 uppercase">Voided</span>
                        <?php endif; ?>
                      </td>
                      <td class="py-4 pr-4 align-top">
                        <span class="block font-semibold text-slate-900"><?= e($order['name'] ?? 'Member') ?></span>
                        <span class="block text-xs text-slate-500"><?= e($order['email'] ?? '') ?></span>
                      </td>
                      <td class="py-4 pr-4 align-top">
                        <span class="inline-flex items-center rounded-md <?= $typeClass ?> px-2 py-0.5 text-[10px] font-bold tracking-wide uppercase"><?= e($orderTypeRaw !== '' ? $orderTypeRaw : '—') ?></span>
                      </td>
                      <td class="py-4 pr-4 align-top font-semibold text-slate-900">A$<?= e(number_format((float) $order['total'], 2)) ?></td>
                      <td class="py-4 pr-4 align-top">
                        <span class="inline-flex items-center rounded-full <?= $statusClass ?> px-2.5 py-0.5 text-[10px] font-bold tracking-wide uppercase"><?= e($status !== '' ? $status : '—') ?></span>
                      </td>
                      <td class="py-4 align-top" data-no-row-click <?= $isFirstPaymentRow ? 'data-tour="admin-payments-row-actions"' : '' ?>>
                        <div class="flex items-center gap-1">
                          <?php if ($orderViewUrl): ?>
                            <a href="<?= e($orderViewUrl) ?>"
                              class="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-gray-200 text-slate-500 hover:bg-gray-50 hover:text-slate-800"
                              title="View order" aria-label="View order">
                              <span class="material-icons-outlined text-[16px]">visibility</span>
                            </a>
                          <?php endif; ?>
                          <?php if ($canRefundRow): ?>
                            <button type="button"
                              data-action="refund"
                              data-order-id="<?= e((string) $order['id']) ?>"
                              data-order-number="<?= e((string) $orderNumber) ?>"
                              data-order-total="A$<?= e(number_format((float) $order['total'], 2)) ?>"
                              <?= $isFirstPaymentRow ? 'data-tour="admin-payments-refund-button"' : '' ?>
                              class="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-gray-200 text-emerald-600 hover:bg-emerald-50"
                              title="Refund" aria-label="Refund order">
                              <span class="material-icons-outlined text-[16px]">currency_exchange</span>
                            </button>
                          <?php endif; ?>
                          <?php if ($canVoidRow): ?>
                            <button type="button"
                              data-action="void"
                              data-order-id="<?= e((string) $order['id']) ?>"
                              data-order-number="<?= e((string) $orderNumber) ?>"
                              class="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-gray-200 text-amber-600 hover:bg-amber-50"
                              title="Void" aria-label="Void order">
                              <span class="material-icons-outlined text-[16px]">block</span>
                            </button>
                          <?php elseif ($canUnvoidRow): ?>
                            <button type="button"
                              data-action="unvoid"
                              data-order-id="<?= e((string) $order['id']) ?>"
                              data-order-number="<?= e((string) $orderNumber) ?>"
                              class="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-gray-200 text-slate-500 hover:bg-gray-50"
                              title="Restore voided order" aria-label="Restore order">
                              <span class="material-icons-outlined text-[16px]">restart_alt</span>
                            </button>
                          <?php endif; ?>
                          <?php if ($canDeleteRow): ?>
                            <button type="button"
                              data-action="delete"
                              data-order-id="<?= e((string) $order['id']) ?>"
                              data-order-number="<?= e((string) $orderNumber) ?>"
                              class="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-gray-200 text-rose-600 hover:bg-rose-50"
                              title="Delete permanently" aria-label="Delete order">
                              <span class="material-icons-outlined text-[16px]">delete</span>
                            </button>
                          <?php endif; ?>
                          <?php if (!$orderViewUrl && !$canRefundRow && !$canVoidRow && !$canUnvoidRow && !$canDeleteRow): ?>
                            <span class="text-xs text-slate-400">—</span>
                          <?php endif; ?>
                        </div>
                      </td>
                    </tr>
                    <?php $isFirstPaymentRow = false; ?>
                  <?php endforeach; ?>
                  <?php if (!$orders): ?>
                    <tr><td colspan="7" class="py-8 text-center text-slate-500">No transactions found.</td></tr>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>

            <?php if ($ordersTotal > 0): ?>
              <?php
                $prevPage = max(1, $ordersPage - 1);
                $nextPage = min($ordersTotalPages, $ordersPage + 1);
                $buildPageUrl = static function (int $p) use ($ordersSearch, $ordersStatusFilter, $ordersTypeFilter, $ordersFrom, $ordersTo, $ordersVoided): string {
                  $params = ['page' => 'payments', 'orders_page' => $p];
                  if ($ordersSearch !== '') { $params['orders_q'] = $ordersSearch; }
                  if ($ordersStatusFilter !== '') { $params['orders_status'] = $ordersStatusFilter; }
                  if ($ordersTypeFilter !== '') { $params['orders_type'] = $ordersTypeFilter; }
                  if ($ordersFrom !== '') { $params['orders_from'] = $ordersFrom; }
                  if ($ordersTo !== '') { $params['orders_to'] = $ordersTo; }
                  if ($ordersVoided !== 'hide') { $params['orders_voided'] = $ordersVoided; }
                  return '?' . http_build_query($params);
                };
                $rangeStart = $ordersOffset + 1;
                $rangeEnd = $ordersOffset + count($orders);
              ?>
              <div class="mt-5 flex flex-wrap items-center justify-between gap-3 text-xs text-slate-500">
                <span>Showing <?= e((string) $rangeStart) ?>–<?= e((string) $rangeEnd) ?> of <?= e((string) $ordersTotal) ?> transactions</span>
                <div class="flex items-center gap-2">
                  <a href="<?= e($buildPageUrl($prevPage)) ?>"
                    class="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-gray-200 text-slate-600 <?= $ordersPage <= 1 ? 'pointer-events-none opacity-50' : 'hover:bg-gray-50' ?>"
                    aria-label="Previous page">
                    <span class="material-icons-outlined text-[16px]">chevron_left</span>
                  </a>
                  <span class="px-2 font-semibold text-slate-700">Page <?= e((string) $ordersPage) ?> of <?= e((string) $ordersTotalPages) ?></span>
                  <a href="<?= e($buildPageUrl($nextPage)) ?>"
                    class="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-gray-200 text-slate-600 <?= $ordersPage >= $ordersTotalPages ? 'pointer-events-none opacity-50' : 'hover:bg-gray-50' ?>"
                    aria-label="Next page">
                    <span class="material-icons-outlined text-[16px]">chevron_right</span>
                  </a>
                </div>
              </div>
            <?php endif; ?>
          </div>

          <details class="group bg-white rounded-2xl border border-gray-100 shadow-sm [&_summary::-webkit-details-marker]:hidden" data-tour="admin-payments-debug-log">
            <summary class="flex items-center justify-between gap-3 px-6 py-4 cursor-pointer list-none">
              <div class="flex items-center gap-2">
                <span class="material-icons-outlined text-slate-600 text-[20px]">terminal</span>
                <span class="font-display text-lg font-bold text-gray-900">Payments Debug Log</span>
              </div>
              <span class="material-icons-outlined text-slate-400 transition group-open:rotate-180">expand_more</span>
            </summary>
            <div class="px-6 pb-6 overflow-x-auto">
              <table class="w-full text-sm">
                <thead class="text-left text-[11px] uppercase tracking-wider text-slate-500 border-b border-gray-100">
                  <tr>
                    <th class="py-2 pr-3 font-semibold">Received</th>
                    <th class="py-2 pr-3 font-semibold">Event</th>
                    <th class="py-2 pr-3 font-semibold">Type</th>
                    <th class="py-2 pr-3 font-semibold">Status</th>
                    <th class="py-2 font-semibold">Error</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                  <?php foreach ($webhookEvents as $event): ?>
                    <tr>
                      <td class="py-2 pr-3 text-slate-600"><?= e($event['received_at']) ?></td>
                      <td class="py-2 pr-3 font-mono text-xs text-slate-700"><?= e($event['stripe_event_id']) ?></td>
                      <td class="py-2 pr-3 text-slate-600"><?= e($event['type']) ?></td>
                      <td class="py-2 pr-3 text-slate-600"><?= e($event['processed_status']) ?></td>
                      <td class="py-2 text-slate-600"><?= e($event['error'] ?? '') ?></td>
                    </tr>
                  <?php endforeach; ?>
                  <?php if (!$webhookEvents): ?>
                    <tr><td colspan="5" class="py-4 text-center text-slate-500">No webhook events yet.</td></tr>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>
          </details>

          <div id="orders-modal-backdrop"
            class="hidden fixed inset-0 z-40 bg-black/40 backdrop-blur-sm flex items-center justify-center p-4"
            data-modal-backdrop>
            <div class="bg-white rounded-2xl shadow-card w-full max-w-md p-6" data-modal-card>
              <div class="flex items-start justify-between gap-3 mb-3">
                <h3 class="font-display text-lg font-bold text-gray-900" data-modal-title>Confirm</h3>
                <button type="button" class="text-slate-400 hover:text-slate-700" data-modal-close aria-label="Close">
                  <span class="material-icons-outlined text-[18px]">close</span>
                </button>
              </div>
              <p class="text-sm text-slate-600 mb-4" data-modal-body></p>

              <form method="post" class="space-y-3 hidden" data-modal-form="refund">
                <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
                <input type="hidden" name="action" value="api_refund">
                <input type="hidden" name="order_id" value="">
                <label class="block text-xs font-semibold text-slate-600">
                  Reason (optional)
                  <input type="text" name="reason" maxlength="200"
                    class="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2 text-sm">
                </label>
                <div class="flex items-center justify-end gap-2 pt-2">
                  <button type="button" data-modal-close class="rounded-lg border border-gray-200 px-3 py-1.5 text-xs font-semibold text-slate-600 hover:bg-gray-50">Cancel</button>
                  <button type="submit" class="rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700">Refund order</button>
                </div>
              </form>

              <form method="post" class="space-y-3 hidden" data-modal-form="void">
                <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
                <input type="hidden" name="action" value="void_order">
                <input type="hidden" name="order_id" value="">
                <label class="block text-xs font-semibold text-slate-600">
                  Reason (optional)
                  <input type="text" name="reason" maxlength="200"
                    class="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2 text-sm">
                </label>
                <div class="flex items-center justify-end gap-2 pt-2">
                  <button type="button" data-modal-close class="rounded-lg border border-gray-200 px-3 py-1.5 text-xs font-semibold text-slate-600 hover:bg-gray-50">Cancel</button>
                  <button type="submit" class="rounded-lg bg-amber-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-amber-700">Void order</button>
                </div>
              </form>

              <form method="post" class="space-y-3 hidden" data-modal-form="unvoid">
                <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
                <input type="hidden" name="action" value="unvoid_order">
                <input type="hidden" name="order_id" value="">
                <div class="flex items-center justify-end gap-2 pt-2">
                  <button type="button" data-modal-close class="rounded-lg border border-gray-200 px-3 py-1.5 text-xs font-semibold text-slate-600 hover:bg-gray-50">Cancel</button>
                  <button type="submit" class="rounded-lg bg-slate-700 px-3 py-1.5 text-xs font-semibold text-white hover:bg-slate-800">Restore order</button>
                </div>
              </form>

              <form method="post" class="space-y-3 hidden" data-modal-form="delete">
                <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
                <input type="hidden" name="action" value="delete_order">
                <input type="hidden" name="order_id" value="">
                <label class="block text-xs font-semibold text-slate-600">
                  Type <span class="font-mono font-bold text-rose-600">DELETE</span> to confirm permanent removal
                  <input type="text" name="delete_confirm" autocomplete="off" required
                    class="mt-1 w-full rounded-lg border border-rose-200 px-3 py-2 text-sm uppercase">
                </label>
                <div class="flex items-center justify-end gap-2 pt-2">
                  <button type="button" data-modal-close class="rounded-lg border border-gray-200 px-3 py-1.5 text-xs font-semibold text-slate-600 hover:bg-gray-50">Cancel</button>
                  <button type="submit" class="rounded-lg bg-rose-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-rose-700">Delete permanently</button>
                </div>
              </form>
            </div>
          </div>
        </section>

        <script>
          document.querySelectorAll('[data-toggle-key]').forEach((btn) => {
            btn.addEventListener('click', () => {
              const target = btn.parentElement.querySelector('[data-key-display]');
              if (!target) return;
              const real = btn.dataset.keyReal || '';
              const mask = btn.dataset.keyMask || '';
              const icon = btn.querySelector('.material-icons-outlined');
              if (target.dataset.revealed === '1') {
                target.textContent = mask;
                target.dataset.revealed = '0';
                if (icon) icon.textContent = 'visibility';
              } else {
                target.textContent = real;
                target.dataset.revealed = '1';
                if (icon) icon.textContent = 'visibility_off';
              }
            });
          });

          (() => {
            const toggle = document.querySelector('[data-filter-toggle]');
            const panel = document.getElementById('orders-filter-panel');
            if (toggle && panel) {
              toggle.addEventListener('click', () => {
                const isHidden = panel.classList.toggle('hidden');
                toggle.setAttribute('aria-expanded', isHidden ? 'false' : 'true');
              });
            }
          })();

          (() => {
            document.querySelectorAll('tr[data-row-href]').forEach((row) => {
              row.addEventListener('click', (event) => {
                if (event.target.closest('[data-no-row-click], a, button, input, select, textarea, label')) return;
                window.location.href = row.dataset.rowHref;
              });
            });
          })();

          (() => {
            const backdrop = document.getElementById('orders-modal-backdrop');
            if (!backdrop) return;
            const title = backdrop.querySelector('[data-modal-title]');
            const body = backdrop.querySelector('[data-modal-body]');
            const forms = backdrop.querySelectorAll('[data-modal-form]');

            const open = (action, orderId, orderNumber, extras = {}) => {
              forms.forEach((f) => f.classList.add('hidden'));
              const form = backdrop.querySelector('[data-modal-form="' + action + '"]');
              if (!form) return;
              form.classList.remove('hidden');
              const orderIdInput = form.querySelector('input[name="order_id"]');
              if (orderIdInput) orderIdInput.value = orderId;
              const reasonInput = form.querySelector('input[name="reason"]');
              if (reasonInput) reasonInput.value = '';
              const confirmInput = form.querySelector('input[name="delete_confirm"]');
              if (confirmInput) confirmInput.value = '';

              const titles = {
                refund: 'Refund order',
                void: 'Void order',
                unvoid: 'Restore order',
                delete: 'Delete order permanently',
              };
              const bodies = {
                refund: 'Issue a full refund for order #' + orderNumber + (extras.total ? ' (' + extras.total + ').' : '.') + ' This cannot be undone.',
                void: 'Void order #' + orderNumber + '. Voided orders are hidden by default but can be restored.',
                unvoid: 'Restore order #' + orderNumber + ' so it appears in default views again.',
                delete: 'Permanently delete order #' + orderNumber + ' and all related items, refunds, and events. This cannot be undone.',
              };
              if (title) title.textContent = titles[action] || 'Confirm';
              if (body) body.textContent = bodies[action] || '';
              backdrop.classList.remove('hidden');
              backdrop.classList.add('flex');
            };
            const close = () => {
              backdrop.classList.add('hidden');
              backdrop.classList.remove('flex');
            };

            document.querySelectorAll('[data-action]').forEach((btn) => {
              btn.addEventListener('click', (event) => {
                event.stopPropagation();
                open(btn.dataset.action, btn.dataset.orderId, btn.dataset.orderNumber, {
                  total: btn.dataset.orderTotal || '',
                });
              });
            });

            backdrop.addEventListener('click', (event) => {
              if (event.target === backdrop) close();
            });
            backdrop.querySelectorAll('[data-modal-close]').forEach((el) => {
              el.addEventListener('click', (event) => { event.preventDefault(); close(); });
            });
            document.addEventListener('keydown', (event) => {
              if (event.key === 'Escape' && !backdrop.classList.contains('hidden')) close();
            });

            const refundForm = backdrop.querySelector('[data-modal-form="refund"]');
            if (refundForm) {
              refundForm.addEventListener('submit', async (event) => {
                event.preventDefault();
                const fd = new FormData(refundForm);
                const payload = {
                  order_id: fd.get('order_id'),
                  reason: fd.get('reason') || null,
                  csrf_token: '<?= e(Csrf::token()) ?>',
                };
                const submitBtn = refundForm.querySelector('button[type="submit"]');
                if (submitBtn) { submitBtn.disabled = true; submitBtn.textContent = 'Refunding…'; }
                try {
                  const response = await fetch('/api/admin/refunds/create', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload),
                  });
                  const data = await response.json();
                  if (data.error) { alert(data.error); }
                  else { window.location.reload(); }
                } catch (err) {
                  alert('Refund failed: ' + err.message);
                } finally {
                  if (submitBtn) { submitBtn.disabled = false; submitBtn.textContent = 'Refund order'; }
                }
              });
            }
          })();
        </script>
      <?php elseif ($page === 'events'): ?>
        <?php $events = $pdo->query('SELECT * FROM events ORDER BY event_date DESC')->fetchAll(); ?>
        <section class="bg-card-light rounded-2xl p-6 shadow-sm border border-gray-100 space-y-4">
          <h1 class="font-display text-2xl font-bold text-gray-900">Events Management</h1>
          <?php foreach ($events as $event): ?>
            <div class="border border-gray-100 rounded-xl p-4">
              <h3 class="text-lg font-semibold text-gray-900"><?= e($event['title']) ?></h3>
              <p class="text-sm text-gray-500 mb-3"><?= e($event['event_date']) ?> - <?= e($event['location']) ?></p>
              <form method="post" class="space-y-2">
                <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
                <input type="hidden" name="event_id" value="<?= e((string) $event['id']) ?>">
                <textarea name="description" rows="4" class="w-full"><?= e($event['description']) ?></textarea>
                <button
                  class="inline-flex items-center px-3 py-1.5 rounded-lg bg-primary text-gray-900 text-xs font-semibold"
                  type="submit">Save</button>
              </form>
            </div>
          <?php endforeach; ?>
        </section>
      <?php elseif ($page === 'notices'): ?>
        <?php
        $noticeHasPublishedAt = (bool) $pdo->query("SHOW COLUMNS FROM notices LIKE 'published_at'")->fetch();
        $noticeHasAudience = (bool) $pdo->query("SHOW COLUMNS FROM notices LIKE 'audience_scope'")->fetch();

        $australianStates = [
          ['code' => 'ACT', 'label' => 'Australian Capital Territory'],
          ['code' => 'NSW', 'label' => 'New South Wales'],
          ['code' => 'NT', 'label' => 'Northern Territory'],
          ['code' => 'QLD', 'label' => 'Queensland'],
          ['code' => 'SA', 'label' => 'South Australia'],
          ['code' => 'TAS', 'label' => 'Tasmania'],
          ['code' => 'VIC', 'label' => 'Victoria'],
          ['code' => 'WA', 'label' => 'Western Australia'],
        ];
        $noticeStates = $australianStates;
        $noticeChapters = ChapterRepository::listForSelection($pdo, true);
        $noticeFormState = $_POST['notice_audience_state'] ?? '';

        if ($noticeHasPublishedAt) {
          $pendingNotices = $pdo->query('SELECT n.*, u.name AS created_by_name, u.email AS created_by_email FROM notices n LEFT JOIN users u ON u.id = n.created_by WHERE n.visibility IN ("member", "public") AND n.published_at IS NULL ORDER BY n.created_at DESC')->fetchAll();
          $liveNotices = $pdo->query('SELECT n.*, u.name AS created_by_name, u.email AS created_by_email FROM notices n LEFT JOIN users u ON u.id = n.created_by WHERE n.visibility IN ("member", "public") AND n.published_at IS NOT NULL ORDER BY n.published_at DESC, n.created_at DESC')->fetchAll();
        } else {
          $pendingNotices = [];
          $liveNotices = $pdo->query('SELECT n.*, u.name AS created_by_name, u.email AS created_by_email FROM notices n LEFT JOIN users u ON u.id = n.created_by WHERE n.visibility IN ("member", "public") ORDER BY n.created_at DESC')->fetchAll();
        }
        ?>
        <section class="space-y-6">
          <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
            <div>
              <h1 class="font-display text-2xl font-bold text-gray-900">Notice Board Management</h1>
              <p class="text-sm text-gray-500">Publish new notices or review pending requests.</p>
            </div>
            <div class="inline-flex items-center rounded-lg border border-gray-200 bg-white p-1 text-sm">
              <button type="button" data-notice-tab="live" class="px-3 py-1.5 rounded-md font-semibold text-gray-700">Live
                notices</button>
              <button type="button" data-notice-tab="pending"
                class="px-3 py-1.5 rounded-md font-semibold text-gray-700">Pending requests</button>
            </div>
          </div>

          <?php if (!$noticeHasPublishedAt): ?>
            <div class="rounded-lg bg-amber-50 text-amber-700 px-4 py-2 text-sm">
              Notice approval requires the new notices schema (published_at). Until then, all notices are live immediately.
            </div>
          <?php endif; ?>

          <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
            <div class="lg:col-span-2 bg-card-light rounded-2xl p-6 shadow-sm border border-gray-100">
              <div class="flex items-center gap-3 mb-6">
                <div class="p-2 bg-amber-100 rounded-lg text-amber-600">
                  <span class="material-icons-outlined">edit</span>
                </div>
                <div>
                  <h2 class="font-display text-xl font-bold text-gray-900">Create Notice</h2>
                  <p class="text-sm text-gray-500">Admin notices publish instantly.</p>
                </div>
              </div>
              <form data-tour="send-notice-form" method="post" class="space-y-4" id="notice-create-form">
                <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
                <input type="hidden" name="action" value="create_notice_admin">
                <input type="hidden" name="notice_attachment_url" id="notice-attachment-url">
                <input type="hidden" name="notice_attachment_type" id="notice-attachment-type">
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                  <label data-tour="send-notice-title" class="text-sm font-medium text-gray-700">Title
                    <input type="text" name="notice_title"
                      class="mt-1 w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm" required>
                  </label>
                  <label class="text-sm font-medium text-gray-700">Category
                    <select name="notice_category"
                      class="mt-1 w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm">
                      <option value="notice">Notice</option>
                      <option value="advert">Advert</option>
                      <option value="announcement">Important Announcement</option>
                    </select>
                  </label>
                </div>
                <div data-tour="send-notice-audience" class="grid grid-cols-1 md:grid-cols-3 gap-4">
                  <label class="text-sm font-medium text-gray-700">Audience
                    <select name="notice_audience_scope" id="notice-audience-scope"
                      class="mt-1 w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm">
                      <option value="all">All members</option>
                      <option value="state">State</option>
                      <option value="chapter">Chapter</option>
                    </select>
                  </label>
                  <label class="text-sm font-medium text-gray-700">State
                    <select name="notice_audience_state" id="notice-audience-state"
                      class="mt-1 w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm" disabled>
                      <option value="">Select state</option>
                      <?php foreach ($noticeStates as $state): ?>
                        <option value="<?= e($state['code']) ?>" <?= $noticeFormState === $state['code'] ? 'selected' : '' ?>>
                          <?= e($state['label']) ?> (<?= e($state['code']) ?>)
                        </option>
                      <?php endforeach; ?>
                    </select>
                  </label>
                  <label class="text-sm font-medium text-gray-700">Chapter
                    <select name="notice_audience_chapter" id="notice-audience-chapter"
                      class="mt-1 w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm" disabled>
                      <option value="">Select chapter</option>
                      <?php foreach ($noticeChapters as $chapter): ?>
                        <option value="<?= e((string) $chapter['id']) ?>">
                          <?= e($chapter['display_label'] ?? $chapter['name']) ?>
                          <?= !empty($chapter['state']) ? ' (' . e($chapter['state']) . ')' : '' ?>
                        </option>
                      <?php endforeach; ?>
                    </select>
                  </label>
                </div>
                <div data-tour="send-notice-editor">
                  <p class="text-sm font-medium text-gray-700 mb-2">Description</p>
                  <textarea name="notice_content" id="notice-content-input" data-wysiwyg rows="6"
                    placeholder="Write the notice details…" required></textarea>
                </div>
                <div class="rounded-xl border border-dashed border-gray-200 bg-gray-50 p-4" id="notice-upload-zone">
                  <div class="flex items-center justify-between gap-3">
                    <div>
                      <p class="text-sm font-semibold text-gray-700">Attachment (image or PDF)</p>
                      <p class="text-xs text-gray-500">Drag & drop or browse to upload.</p>
                    </div>
                    <input type="file" id="notice-attachment-input" accept="image/*,application/pdf" class="text-xs">
                  </div>
                  <div id="notice-attachment-preview" class="mt-3 hidden"></div>
                </div>
                <button data-tour="send-notice-publish"
                  class="inline-flex items-center px-5 py-2.5 rounded-lg bg-primary text-gray-900 text-sm font-semibold"
                  type="submit">Publish Notice</button>
              </form>
            </div>
            <div class="bg-card-light rounded-2xl p-6 shadow-sm border border-gray-100 space-y-4">
              <div class="flex items-center gap-3">
                <div class="p-2 bg-slate-100 rounded-lg text-slate-600">
                  <span class="material-icons-outlined">info</span>
                </div>
                <div>
                  <h3 class="font-display text-lg font-bold text-gray-900">Review Tips</h3>
                  <p class="text-sm text-gray-500">Pending requests show who submitted them.</p>
                </div>
              </div>
              <ul class="text-sm text-gray-600 space-y-2">
                <li>Approving a notice sends it live immediately.</li>
                <li>Rejected notices will notify the member with a reason.</li>
                <li>Weekly digest includes new approved notices.</li>
              </ul>
            </div>
          </div>

          <div id="notice-live-tab" class="space-y-4">
            <div class="flex items-center justify-between">
              <h3 class="font-display text-xl font-bold text-gray-900">Live Notices</h3>
              <div class="inline-flex items-center rounded-lg border border-gray-200 bg-white p-1 text-sm">
                <button type="button" data-notice-view="list"
                  class="px-3 py-1.5 rounded-md font-semibold text-gray-700">List view</button>
                <button type="button" data-notice-view="grid"
                  class="px-3 py-1.5 rounded-md font-semibold text-gray-700">Grid view</button>
              </div>
            </div>
            <div class="bg-card-light rounded-2xl p-6 shadow-sm border border-gray-100">
              <?php if ($liveNotices): ?>
                <div id="notice-list" class="space-y-4">
                  <?php foreach ($liveNotices as $notice): ?>
                    <?php
                    $category = $notice['category'] ?? 'notice';
                    $categoryLabel = $category === 'announcement' ? 'Important Announcement' : ucfirst($category);
                    ?>
                    <article class="border border-gray-100 rounded-2xl p-5 bg-white">
                      <div class="flex items-center gap-3 mb-3">
                        <div class="flex-1">
                          <p class="text-lg font-semibold text-gray-900"><?= e($notice['title']) ?></p>
                          <p class="text-xs text-gray-500"><?= e($categoryLabel) ?> •
                            <?= e($notice['created_by_name'] ?? 'Member') ?>
                          </p>
                        </div>
                        <span
                          class="text-xs font-semibold uppercase tracking-wide text-gray-400"><?= e(format_date_au($notice['published_at'] ?? $notice['created_at'])) ?></span>
                        <div class="flex items-center gap-1.5 ml-2">
                          <button type="button"
                            class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-gray-200 text-xs font-semibold text-gray-700 hover:bg-gray-50"
                            onclick="document.getElementById('edit-notice-<?= (int) $notice['id'] ?>').showModal()">
                            <span class="material-icons-outlined text-sm">edit</span>Edit
                          </button>
                          <button type="button"
                            class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-rose-200 text-xs font-semibold text-rose-600 hover:bg-rose-50"
                            onclick="document.getElementById('delete-notice-<?= (int) $notice['id'] ?>').showModal()">
                            <span class="material-icons-outlined text-sm">delete</span>Delete
                          </button>
                        </div>
                      </div>
                      <?php if (!empty($notice['attachment_url'])): ?>
                        <div class="mb-3 rounded-xl border border-gray-100 overflow-hidden">
                          <?php if (($notice['attachment_type'] ?? '') === 'pdf'): ?>
                            <object data="<?= e($notice['attachment_url']) ?>#page=1&zoom=page-fit" type="application/pdf"
                              class="w-full h-72">
                              <div class="p-4 text-sm text-gray-500">PDF attached. <a class="text-secondary font-semibold"
                                  href="<?= e($notice['attachment_url']) ?>">Open</a></div>
                            </object>
                          <?php else: ?>
                            <img src="<?= e($notice['attachment_url']) ?>" alt="<?= e($notice['title']) ?>"
                              class="w-full h-72 object-cover">
                          <?php endif; ?>
                        </div>
                      <?php endif; ?>
                      <div class="prose prose-sm text-gray-600"><?= render_media_shortcodes($notice['content']) ?></div>
                    </article>
                  <?php endforeach; ?>
                </div>
                <div id="notice-grid" class="hidden grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-5">
                  <?php foreach ($liveNotices as $notice): ?>
                    <?php
                    $category = $notice['category'] ?? 'notice';
                    $categoryLabel = $category === 'announcement' ? 'Important Announcement' : ucfirst($category);
                    ?>
                    <article class="bg-white border border-gray-100 rounded-2xl overflow-hidden shadow-sm">
                      <div class="relative aspect-[210/297] bg-gray-50">
                        <?php if (!empty($notice['attachment_url'])): ?>
                          <?php if (($notice['attachment_type'] ?? '') === 'pdf'): ?>
                            <object data="<?= e($notice['attachment_url']) ?>#page=1&zoom=page-fit" type="application/pdf"
                              class="w-full h-full">
                              <div class="absolute inset-0 flex items-center justify-center text-gray-400 text-sm">PDF</div>
                            </object>
                          <?php else: ?>
                            <img src="<?= e($notice['attachment_url']) ?>" alt="<?= e($notice['title']) ?>"
                              class="w-full h-full object-cover">
                          <?php endif; ?>
                        <?php else: ?>
                          <div class="h-full w-full flex items-center justify-center text-gray-300">
                            <span class="material-icons-outlined text-5xl">campaign</span>
                          </div>
                        <?php endif; ?>
                        <span
                          class="absolute top-3 left-3 inline-flex items-center rounded-full bg-white/90 px-3 py-1 text-xs font-semibold text-gray-700"><?= e($categoryLabel) ?></span>
                      </div>
                      <div class="p-4 space-y-2">
                        <h4 class="text-base font-semibold text-gray-900"><?= e($notice['title']) ?></h4>
                        <p class="text-xs text-gray-500">
                          <?= e(format_date_au($notice['published_at'] ?? $notice['created_at'])) ?>
                        </p>
                        <div class="prose prose-sm text-gray-600"><?= render_media_shortcodes($notice['content']) ?></div>
                        <div class="flex items-center gap-1.5 pt-2 border-t border-gray-100 mt-2">
                          <button type="button"
                            class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-gray-200 text-xs font-semibold text-gray-700 hover:bg-gray-50"
                            onclick="document.getElementById('edit-notice-<?= (int) $notice['id'] ?>').showModal()">
                            <span class="material-icons-outlined text-sm">edit</span>Edit
                          </button>
                          <button type="button"
                            class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-rose-200 text-xs font-semibold text-rose-600 hover:bg-rose-50"
                            onclick="document.getElementById('delete-notice-<?= (int) $notice['id'] ?>').showModal()">
                            <span class="material-icons-outlined text-sm">delete</span>Delete
                          </button>
                        </div>
                      </div>
                    </article>
                  <?php endforeach; ?>
                </div>
              <?php else: ?>
                <p class="text-sm text-gray-500">No live notices.</p>
              <?php endif; ?>
            </div>
          </div>

          <div id="notice-pending-tab" class="space-y-4 hidden">
            <h3 class="font-display text-xl font-bold text-gray-900">Pending Requests</h3>
            <div class="bg-card-light rounded-2xl p-6 shadow-sm border border-gray-100 space-y-4">
              <?php if ($pendingNotices): ?>
                <?php foreach ($pendingNotices as $notice): ?>
                  <?php
                  $category = $notice['category'] ?? 'notice';
                  $categoryLabel = $category === 'announcement' ? 'Important Announcement' : ucfirst($category);
                  ?>
                  <div class="border border-gray-100 rounded-xl p-4 space-y-3">
                    <div class="flex flex-col md:flex-row md:items-start md:justify-between gap-3">
                      <div>
                        <h4 class="text-lg font-semibold text-gray-900"><?= e($notice['title']) ?></h4>
                        <p class="text-xs text-gray-500"><?= e($categoryLabel) ?> • Requested by
                          <?= e($notice['created_by_name'] ?? 'Member') ?>
                          <?= !empty($notice['created_by_email']) ? ' (' . e($notice['created_by_email']) . ')' : '' ?>
                        </p>
                        <p class="text-xs text-gray-400 mt-1">Submitted <?= e(format_date_au($notice['created_at'])) ?></p>
                      </div>
                      <div class="flex items-center gap-2">
                        <form method="post">
                          <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
                          <input type="hidden" name="action" value="approve_notice">
                          <input type="hidden" name="notice_id" value="<?= e((string) $notice['id']) ?>">
                          <button
                            class="inline-flex items-center px-3 py-1.5 rounded-lg bg-primary text-gray-900 text-xs font-semibold"
                            type="submit">Approve</button>
                        </form>
                      </div>
                    </div>
                    <div class="prose prose-sm text-gray-600"><?= render_media_shortcodes($notice['content']) ?></div>
                    <form method="post" class="space-y-2">
                      <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
                      <input type="hidden" name="action" value="reject_notice">
                      <input type="hidden" name="notice_id" value="<?= e((string) $notice['id']) ?>">
                      <label class="text-xs font-semibold text-gray-600">Rejection reason
                        <textarea name="reject_reason" rows="2"
                          class="mt-1 w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm"
                          required></textarea>
                      </label>
                      <button
                        class="inline-flex items-center px-3 py-1.5 rounded-lg border border-gray-200 text-xs font-semibold text-gray-700"
                        type="submit">Reject with reason</button>
                    </form>
                  </div>
                <?php endforeach; ?>
              <?php else: ?>
                <p class="text-sm text-gray-500">No pending notices.</p>
              <?php endif; ?>
            </div>
          </div>

          <?php foreach ($liveNotices as $notice): ?>
            <?php
            $editScope = $notice['audience_scope'] ?? 'all';
            $editState = $notice['audience_state'] ?? '';
            $editChapter = (int) ($notice['audience_chapter_id'] ?? 0);
            $editCategory = $notice['category'] ?? 'notice';
            $editAttachmentUrl = $notice['attachment_url'] ?? '';
            $editAttachmentType = $notice['attachment_type'] ?? '';
            ?>
            <dialog id="edit-notice-<?= (int) $notice['id'] ?>"
              class="p-0 rounded-2xl shadow-2xl backdrop:bg-gray-900/40 w-full max-w-2xl my-auto mx-auto border-0 isolate overflow-hidden">
              <form method="post" class="flex flex-col text-left" data-notice-edit-form>
                <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
                <input type="hidden" name="action" value="update_notice">
                <input type="hidden" name="notice_id" value="<?= (int) $notice['id'] ?>">
                <input type="hidden" name="notice_attachment_url" value="<?= e($editAttachmentUrl) ?>"
                  data-edit-attachment-url>
                <input type="hidden" name="notice_attachment_type" value="<?= e($editAttachmentType) ?>"
                  data-edit-attachment-type>

                <div class="flex items-center justify-between px-6 py-4 border-b border-gray-100">
                  <h3 class="font-display font-bold text-lg text-gray-900">Edit Notice</h3>
                  <button type="button" class="text-gray-400 hover:text-gray-900"
                    onclick="this.closest('dialog').close()" formnovalidate>
                    <span class="material-icons-outlined">close</span>
                  </button>
                </div>

                <div class="px-6 py-5 space-y-4 max-h-[70vh] overflow-y-auto">
                  <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <label class="text-sm font-medium text-gray-700">Title
                      <input type="text" name="notice_title" value="<?= e($notice['title']) ?>"
                        class="mt-1 w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm" required>
                    </label>
                    <label class="text-sm font-medium text-gray-700">Category
                      <select name="notice_category"
                        class="mt-1 w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm">
                        <option value="notice" <?= $editCategory === 'notice' ? 'selected' : '' ?>>Notice</option>
                        <option value="advert" <?= $editCategory === 'advert' ? 'selected' : '' ?>>Advert</option>
                        <option value="announcement" <?= $editCategory === 'announcement' ? 'selected' : '' ?>>Important
                          Announcement</option>
                      </select>
                    </label>
                  </div>
                  <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <label class="text-sm font-medium text-gray-700">Audience
                      <select name="notice_audience_scope" data-edit-scope
                        class="mt-1 w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm">
                        <option value="all" <?= $editScope === 'all' ? 'selected' : '' ?>>All members</option>
                        <option value="state" <?= $editScope === 'state' ? 'selected' : '' ?>>State</option>
                        <option value="chapter" <?= $editScope === 'chapter' ? 'selected' : '' ?>>Chapter</option>
                      </select>
                    </label>
                    <label class="text-sm font-medium text-gray-700">State
                      <select name="notice_audience_state" data-edit-state
                        class="mt-1 w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm"
                        <?= $editScope === 'state' ? '' : 'disabled' ?>>
                        <option value="">Select state</option>
                        <?php foreach ($noticeStates as $state): ?>
                          <option value="<?= e($state['code']) ?>" <?= $editState === $state['code'] ? 'selected' : '' ?>>
                            <?= e($state['label']) ?> (<?= e($state['code']) ?>)
                          </option>
                        <?php endforeach; ?>
                      </select>
                    </label>
                    <label class="text-sm font-medium text-gray-700">Chapter
                      <select name="notice_audience_chapter" data-edit-chapter
                        class="mt-1 w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm"
                        <?= $editScope === 'chapter' ? '' : 'disabled' ?>>
                        <option value="">Select chapter</option>
                        <?php foreach ($noticeChapters as $chapter): ?>
                          <option value="<?= e((string) $chapter['id']) ?>" <?= $editChapter === (int) $chapter['id'] ? 'selected' : '' ?>>
                            <?= e($chapter['display_label'] ?? $chapter['name']) ?>
                            <?= !empty($chapter['state']) ? ' (' . e($chapter['state']) . ')' : '' ?>
                          </option>
                        <?php endforeach; ?>
                      </select>
                    </label>
                  </div>
                  <div>
                    <p class="text-sm font-medium text-gray-700 mb-1">Description</p>
                    <textarea name="notice_content" data-wysiwyg rows="8"
                      placeholder="Write the notice details…" required><?= e($notice['content']) ?></textarea>
                  </div>

                  <div class="rounded-xl border border-dashed border-gray-200 bg-gray-50 p-4 space-y-3"
                    data-edit-upload-zone>
                    <div class="flex items-center justify-between gap-3">
                      <div>
                        <p class="text-sm font-semibold text-gray-700">Attachment (image or PDF)</p>
                        <p class="text-xs text-gray-500">Upload to replace the current attachment.</p>
                      </div>
                      <input type="file" accept="image/*,application/pdf" class="text-xs" data-edit-attachment-input>
                    </div>
                    <div data-edit-attachment-preview>
                      <?php if (!empty($editAttachmentUrl)): ?>
                        <?php if ($editAttachmentType === 'pdf'): ?>
                          <div class="flex items-center gap-2 text-gray-600 text-xs">
                            <span class="material-icons-outlined text-base">picture_as_pdf</span>Current: PDF attached
                          </div>
                        <?php else: ?>
                          <img src="<?= e($editAttachmentUrl) ?>" alt="Current attachment"
                            class="w-full h-32 object-cover rounded-lg">
                        <?php endif; ?>
                      <?php else: ?>
                        <p class="text-xs text-gray-400">No attachment</p>
                      <?php endif; ?>
                    </div>
                    <?php if (!empty($editAttachmentUrl)): ?>
                      <label class="flex items-center gap-2 text-xs text-rose-600 font-semibold cursor-pointer">
                        <input type="checkbox" name="remove_attachment" value="1"
                          class="rounded border-rose-300 text-rose-600 focus:ring-rose-600 w-3.5 h-3.5">
                        Remove existing attachment
                      </label>
                    <?php endif; ?>
                  </div>
                </div>

                <div class="flex gap-3 justify-end px-6 py-4 border-t border-gray-100 bg-gray-50">
                  <button type="button" class="px-4 py-2 font-semibold text-sm text-gray-600"
                    onclick="this.closest('dialog').close()" formnovalidate>Cancel</button>
                  <button type="submit"
                    class="px-4 py-2 font-semibold text-sm rounded-lg bg-primary text-gray-900">Save Changes</button>
                </div>
              </form>
            </dialog>

            <dialog id="delete-notice-<?= (int) $notice['id'] ?>"
              class="p-6 rounded-2xl shadow-xl backdrop:bg-gray-900/50 w-full max-w-md my-auto mx-auto border-0 isolate">
              <form method="post" class="space-y-4 text-left">
                <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
                <input type="hidden" name="action" value="delete_notice">
                <input type="hidden" name="notice_id" value="<?= (int) $notice['id'] ?>">
                <h3 class="font-display font-bold text-lg text-rose-600">Delete Notice?</h3>
                <p class="text-sm text-gray-600">Are you sure you want to permanently delete
                  &ldquo;<?= e($notice['title']) ?>&rdquo;? This cannot be undone.</p>
                <div class="flex gap-3 justify-end pt-2">
                  <button type="button" class="px-4 py-2 font-semibold text-gray-600"
                    onclick="this.closest('dialog').close()" formnovalidate>Cancel</button>
                  <button type="submit" class="px-4 py-2 font-semibold bg-rose-600 text-white rounded-lg">Delete</button>
                </div>
              </form>
            </dialog>
          <?php endforeach; ?>
        </section>
        <script>
          (() => {
            const noticeForm = document.getElementById('notice-create-form');
            const audienceScope = document.getElementById('notice-audience-scope');
            const audienceState = document.getElementById('notice-audience-state');
            const audienceChapter = document.getElementById('notice-audience-chapter');
            const noticeUploadInput = document.getElementById('notice-attachment-input');
            const noticeUploadZone = document.getElementById('notice-upload-zone');
            const noticeAttachmentUrl = document.getElementById('notice-attachment-url');
            const noticeAttachmentType = document.getElementById('notice-attachment-type');
            const noticeAttachmentPreview = document.getElementById('notice-attachment-preview');
            const csrfToken = '<?= e(Csrf::token()) ?>';

            const updateAudienceFields = () => {
              if (!audienceScope) {
                return;
              }
              const scope = audienceScope.value;
              if (audienceState) {
                audienceState.disabled = scope !== 'state';
              }
              if (audienceChapter) {
                audienceChapter.disabled = scope !== 'chapter';
              }
            };

            if (audienceScope) {
              audienceScope.addEventListener('change', updateAudienceFields);
              updateAudienceFields();
            }

            const uploadFile = async (file, context) => {
              const formData = new FormData();
              formData.append('file', file);
              formData.append('context', context);
              const response = await fetch('/api/uploads/image', {
                method: 'POST',
                headers: { 'X-CSRF-Token': csrfToken },
                body: formData,
              });
              return response.json();
            };

            const setNoticeAttachmentPreview = (file, result) => {
              if (!noticeAttachmentPreview) {
                return;
              }
              noticeAttachmentPreview.classList.remove('hidden');
              if (file.type === 'application/pdf') {
                noticeAttachmentPreview.innerHTML = `<div class="flex items-center gap-2 text-gray-600"><span class="material-icons-outlined text-base">picture_as_pdf</span>${file.name}</div>`;
              } else {
                noticeAttachmentPreview.innerHTML = `<img src="${result.url}" alt="Attachment" class="w-full h-40 object-cover rounded-lg">`;
              }
            };

            const noticeSubmitBtn = noticeForm ? noticeForm.querySelector('button[type="submit"]') : null;

            const handleNoticeFile = async (file) => {
              if (!file || !noticeAttachmentUrl || !noticeAttachmentType) {
                return;
              }
              if (noticeAttachmentPreview) {
                noticeAttachmentPreview.classList.remove('hidden');
                noticeAttachmentPreview.innerHTML = '<span class="text-xs text-gray-500">Uploading…</span>';
              }
              if (noticeSubmitBtn) noticeSubmitBtn.disabled = true;
              let result;
              try {
                result = await uploadFile(file, 'notices');
              } catch (e) {
                if (noticeAttachmentPreview) {
                  noticeAttachmentPreview.innerHTML = '<span class="text-xs text-red-600">Upload failed. Please try again.</span>';
                }
                if (noticeSubmitBtn) noticeSubmitBtn.disabled = false;
                return;
              }
              if (!result || result.error) {
                if (noticeAttachmentPreview) {
                  noticeAttachmentPreview.innerHTML = `<span class="text-xs text-red-600">${result?.error || 'Upload failed. Please try again.'}</span>`;
                }
                if (noticeSubmitBtn) noticeSubmitBtn.disabled = false;
                return;
              }
              noticeAttachmentUrl.value = result.url || '';
              noticeAttachmentType.value = result.type || '';
              setNoticeAttachmentPreview(file, result);
              if (noticeSubmitBtn) noticeSubmitBtn.disabled = false;
            };

            if (noticeUploadInput) {
              noticeUploadInput.addEventListener('change', (event) => {
                const file = event.target.files[0];
                if (file) handleNoticeFile(file);
              });
            }
            if (noticeUploadZone) {
              noticeUploadZone.addEventListener('dragover', (event) => {
                event.preventDefault();
                noticeUploadZone.classList.add('border-primary');
              });
              noticeUploadZone.addEventListener('dragleave', () => {
                noticeUploadZone.classList.remove('border-primary');
              });
              noticeUploadZone.addEventListener('drop', (event) => {
                event.preventDefault();
                noticeUploadZone.classList.remove('border-primary');
                const file = event.dataTransfer.files[0];
                if (file) handleNoticeFile(file);
              });
            }

            const noticeList = document.getElementById('notice-list');
            const noticeGrid = document.getElementById('notice-grid');
            const viewButtons = document.querySelectorAll('[data-notice-view]');
            const applyNoticeView = (view) => {
              if (!noticeList || !noticeGrid) {
                return;
              }
              noticeList.classList.toggle('hidden', view !== 'list');
              noticeGrid.classList.toggle('hidden', view !== 'grid');
              viewButtons.forEach((btn) => {
                btn.classList.toggle('bg-primary/10', btn.dataset.noticeView === view);
              });
              localStorage.setItem('adminNoticeView', view);
            };
            if (viewButtons.length) {
              viewButtons.forEach((btn) => {
                btn.addEventListener('click', () => applyNoticeView(btn.dataset.noticeView));
              });
              const savedView = localStorage.getItem('adminNoticeView') || 'list';
              applyNoticeView(savedView);
            }

            const liveTab = document.getElementById('notice-live-tab');
            const pendingTab = document.getElementById('notice-pending-tab');
            const tabButtons = document.querySelectorAll('[data-notice-tab]');
            const applyNoticeTab = (tab) => {
              if (!liveTab || !pendingTab) {
                return;
              }
              liveTab.classList.toggle('hidden', tab !== 'live');
              pendingTab.classList.toggle('hidden', tab !== 'pending');
              tabButtons.forEach((btn) => {
                btn.classList.toggle('bg-primary/10', btn.dataset.noticeTab === tab);
              });
              localStorage.setItem('adminNoticeTab', tab);
            };
            if (tabButtons.length) {
              tabButtons.forEach((btn) => {
                btn.addEventListener('click', () => applyNoticeTab(btn.dataset.noticeTab));
              });
              const savedTab = localStorage.getItem('adminNoticeTab') || 'live';
              applyNoticeTab(savedTab);
            }

            document.querySelectorAll('[data-notice-edit-form]').forEach((form) => {
              const scope = form.querySelector('[data-edit-scope]');
              const state = form.querySelector('[data-edit-state]');
              const chapter = form.querySelector('[data-edit-chapter]');
              const syncScope = () => {
                if (!scope) return;
                if (state) state.disabled = scope.value !== 'state';
                if (chapter) chapter.disabled = scope.value !== 'chapter';
              };
              if (scope) scope.addEventListener('change', syncScope);
              syncScope();

              const fileInput = form.querySelector('[data-edit-attachment-input]');
              const urlInput = form.querySelector('[data-edit-attachment-url]');
              const typeInput = form.querySelector('[data-edit-attachment-type]');
              const preview = form.querySelector('[data-edit-attachment-preview]');
              const submitBtn = form.querySelector('button[type="submit"]');
              if (fileInput && urlInput && typeInput) {
                fileInput.addEventListener('change', async (event) => {
                  const file = event.target.files[0];
                  if (!file) return;
                  if (preview) {
                    preview.innerHTML = '<span class="text-xs text-gray-500">Uploading…</span>';
                  }
                  if (submitBtn) submitBtn.disabled = true;
                  let result;
                  try {
                    result = await uploadFile(file, 'notices');
                  } catch (e) {
                    if (preview) preview.innerHTML = '<span class="text-xs text-red-600">Upload failed.</span>';
                    if (submitBtn) submitBtn.disabled = false;
                    return;
                  }
                  if (!result || result.error) {
                    if (preview) preview.innerHTML = `<span class="text-xs text-red-600">${result?.error || 'Upload failed.'}</span>`;
                    if (submitBtn) submitBtn.disabled = false;
                    return;
                  }
                  urlInput.value = result.url || '';
                  typeInput.value = result.type || '';
                  if (preview) {
                    if (file.type === 'application/pdf') {
                      preview.innerHTML = `<div class="flex items-center gap-2 text-gray-600 text-xs"><span class="material-icons-outlined text-base">picture_as_pdf</span>${file.name}</div>`;
                    } else {
                      preview.innerHTML = `<img src="${result.url}" alt="Attachment" class="w-full h-32 object-cover rounded-lg">`;
                    }
                  }
                  if (submitBtn) submitBtn.disabled = false;
                });
              }
            });
          })();
        </script>
      <?php elseif ($page === 'fallen-wings'): ?>
        <?php
        $pendingMemorials = [];
        $approvedMemorials = [];
        $fallenTableExists = false;
        try {
          $fallenTableExists = (bool) $pdo->query("SHOW TABLES LIKE 'fallen_wings'")->fetch();
        } catch (PDOException $e) {
          $fallenTableExists = false;
        }
        if ($fallenTableExists) {
          $pendingMemorials = $pdo->query('SELECT * FROM fallen_wings WHERE status = "PENDING" ORDER BY created_at DESC')->fetchAll();
          $approvedMemorials = $pdo->query('SELECT *, SUBSTRING_INDEX(full_name, " ", -1) AS last_name FROM fallen_wings WHERE status = "APPROVED" ORDER BY year_of_passing DESC, last_name ASC, full_name ASC')->fetchAll();
        }

        $editFallenId = (int) ($_GET['edit_fallen'] ?? 0);
        $addFallen = !empty($_GET['add_fallen']);
        $editEntry = null;
        if ($editFallenId > 0) {
          foreach ($approvedMemorials as $m) {
            if ((int) $m['id'] === $editFallenId) { $editEntry = $m; break; }
          }
          if (!$editEntry) {
            foreach ($pendingMemorials as $m) {
              if ((int) $m['id'] === $editFallenId) { $editEntry = $m; break; }
            }
          }
        }

        $approvedByYear = [];
        foreach ($approvedMemorials as $m) {
          $yr = (int) ($m['year_of_passing'] ?? 0);
          $approvedByYear[$yr][] = $m;
        }
        krsort($approvedByYear);
        $approvedYears = array_keys($approvedByYear);
        $totalHonored = count($approvedMemorials);
        ?>
        <section data-tour="approve-fallen-panel" class="space-y-6">
          <?php if (!$fallenTableExists): ?>
            <div class="rounded-lg bg-amber-50 text-amber-700 px-4 py-2 text-sm">
              Fallen Wings table not found. Run the migration to enable memorial approvals.
            </div>
          <?php endif; ?>

          <div data-tour="approve-fallen-section" class="bg-card-light rounded-2xl p-6 shadow-sm border border-gray-100">
            <div class="flex items-center justify-between gap-3 mb-4">
              <div>
                <h2 class="font-display text-lg font-bold text-gray-900">Pending Submissions</h2>
                <p class="text-sm text-gray-500">Approve, reject, or edit before publishing.</p>
              </div>
              <span class="inline-flex items-center px-3 py-1 rounded-full bg-amber-100 text-amber-800 text-xs font-semibold">
                <?= count($pendingMemorials) ?> waiting
              </span>
            </div>
            <?php if ($pendingMemorials): ?>
            <div class="space-y-3">
              <?php $pendingFallenIndex = 0; ?>
              <?php foreach ($pendingMemorials as $entry): ?>
                <?php $isFirstPendingFallen = ($pendingFallenIndex === 0); $pendingFallenIndex++; ?>
                <div <?= $isFirstPendingFallen ? 'data-tour="approve-fallen-entry"' : '' ?>
                  class="border border-gray-100 rounded-xl p-4 flex flex-col md:flex-row md:items-center md:justify-between gap-4">
                  <div class="min-w-0">
                    <div class="flex items-center gap-2 flex-wrap">
                      <p class="text-base font-semibold text-gray-900"><?= e($entry['full_name']) ?>
                        <span class="text-gray-500 font-normal">(<?= e((string) $entry['year_of_passing']) ?>)</span></p>
                      <?php if (!empty($entry['image_url'])): ?>
                        <span class="px-2 py-0.5 rounded text-[10px] font-semibold bg-blue-50 text-blue-700 uppercase tracking-wide">Image</span>
                      <?php endif; ?>
                      <?php if (!empty($entry['pdf_url'])): ?>
                        <span class="px-2 py-0.5 rounded text-[10px] font-semibold bg-red-50 text-red-700 uppercase tracking-wide">PDF</span>
                      <?php endif; ?>
                    </div>
                    <?php if (!empty($entry['member_number'])): ?>
                      <p class="text-xs text-gray-500 mt-1">Member ID: <?= e($entry['member_number']) ?></p>
                    <?php endif; ?>
                    <?php if (!empty($entry['tribute'])): ?>
                      <p class="text-sm text-gray-600 mt-1 line-clamp-2"><?= e($entry['tribute']) ?></p>
                    <?php endif; ?>
                  </div>
                  <div class="flex items-center gap-2 flex-wrap">
                    <form method="post">
                      <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
                      <input type="hidden" name="action" value="approve_fallen">
                      <input type="hidden" name="fallen_id" value="<?= e((string) $entry['id']) ?>">
                      <button <?= $isFirstPendingFallen ? 'data-tour="approve-fallen-approve"' : '' ?>
                        class="inline-flex items-center px-3 py-1.5 rounded-lg bg-primary text-gray-900 text-xs font-semibold"
                        type="submit">Approve</button>
                    </form>
                    <form method="post">
                      <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
                      <input type="hidden" name="action" value="reject_fallen">
                      <input type="hidden" name="fallen_id" value="<?= e((string) $entry['id']) ?>">
                      <button <?= $isFirstPendingFallen ? 'data-tour="approve-fallen-reject"' : '' ?>
                        class="inline-flex items-center px-3 py-1.5 rounded-lg border border-gray-200 text-xs font-semibold text-gray-700"
                        type="submit">Reject</button>
                    </form>
                    <a href="?page=fallen-wings&edit_fallen=<?= e((string) $entry['id']) ?>"
                      class="inline-flex items-center px-3 py-1.5 rounded-lg border border-gray-200 text-xs font-semibold text-gray-700 hover:bg-gray-50">Edit</a>
                    <form method="post" onsubmit="return confirm('Delete this memorial entry? This cannot be undone.');">
                      <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
                      <input type="hidden" name="action" value="delete_fallen_wings">
                      <input type="hidden" name="fallen_id" value="<?= e((string) $entry['id']) ?>">
                      <button type="submit"
                        class="inline-flex items-center px-3 py-1.5 rounded-lg border border-rose-200 text-xs font-semibold text-rose-700 hover:bg-rose-50">Delete</button>
                    </form>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>
            <?php else: ?>
              <p class="text-sm text-gray-500">No pending submissions.</p>
            <?php endif; ?>
          </div>

          <div class="bg-card-light rounded-2xl p-6 md:p-8 shadow-sm border border-gray-100">
            <div class="flex flex-col md:flex-row md:items-start md:justify-between gap-4 pb-5 border-b border-gray-200">
              <div>
                <p class="text-[11px] font-semibold uppercase tracking-[0.18em] text-gray-500">Registry Archive</p>
                <h1 class="font-display text-3xl font-bold text-gray-900 mt-1">Memorial Roll</h1>
              </div>
              <span class="inline-flex items-center self-start px-3 py-1.5 rounded-full bg-amber-100 text-amber-800 text-xs font-semibold">
                Total Honored: <?= e((string) $totalHonored) ?>
              </span>
            </div>

            <div class="mt-6 rounded-xl bg-slate-50 border border-slate-100 p-3 flex flex-col md:flex-row gap-3">
              <div class="relative flex-1">
                <span class="material-icons-outlined text-base text-gray-400 absolute left-3 top-1/2 -translate-y-1/2">search</span>
                <input id="admin-fallen-search"
                  class="w-full pl-9 pr-3 py-2.5 text-sm border border-gray-200 rounded-lg bg-white"
                  placeholder="Search by name..." type="search">
              </div>
              <select id="admin-fallen-year" class="py-2.5 pl-3 pr-8 text-sm border border-gray-200 rounded-lg bg-white md:w-56">
                <option value="all">Filter by year</option>
                <?php foreach ($approvedYears as $yr): ?>
                  <option value="<?= e((string) $yr) ?>"><?= e((string) $yr) ?></option>
                <?php endforeach; ?>
              </select>
              <button type="button" data-fallen-open="add"
                class="inline-flex items-center justify-center gap-2 px-5 py-2.5 rounded-lg bg-gray-900 text-white text-sm font-semibold hover:bg-gray-800">
                <span class="material-icons-outlined text-base">add</span>
                Add Memorial
              </button>
            </div>

            <?php if ($approvedByYear): ?>
              <div class="mt-6 space-y-8" id="admin-fallen-year-groups">
                <?php foreach ($approvedByYear as $yearGroup => $entries): ?>
                  <div class="admin-fallen-year-block" data-year-group="<?= e((string) $yearGroup) ?>">
                    <div class="flex items-center gap-3 mb-2">
                      <span class="inline-block w-1 h-5 bg-amber-400 rounded-sm"></span>
                      <h3 class="font-display text-lg font-bold text-gray-900">Final Rides in <?= e((string) $yearGroup) ?></h3>
                    </div>
                    <ul class="divide-y divide-gray-100">
                      <?php foreach ($entries as $entry): ?>
                        <?php $displayName = $entry['full_name'] ?? ''; ?>
                        <li class="py-4 admin-fallen-card"
                            data-name="<?= e(strtolower($displayName)) ?>"
                            data-year="<?= e((string) ($entry['year_of_passing'] ?? '')) ?>">
                          <div class="flex items-center justify-between gap-4">
                            <div class="flex items-center gap-4 min-w-0">
                              <?php if (!empty($entry['image_url'])): ?>
                                <a href="/fallen-wings.php?id=<?= e((string) $entry['id']) ?>" target="_blank" class="flex-shrink-0">
                                  <img src="<?= e($entry['image_url']) ?>" alt="Tribute image for <?= e($displayName) ?>"
                                    class="w-11 h-11 object-cover rounded-full bg-slate-100">
                                </a>
                              <?php else: ?>
                                <div class="w-11 h-11 rounded-full bg-slate-100 text-slate-500 flex items-center justify-center flex-shrink-0">
                                  <span class="material-icons-outlined text-lg">person</span>
                                </div>
                              <?php endif; ?>
                              <div class="min-w-0">
                                <div class="flex items-center gap-2 flex-wrap">
                                  <a href="/fallen-wings.php?id=<?= e((string) $entry['id']) ?>" target="_blank"
                                    class="text-base font-semibold text-gray-900 hover:text-primary hover:underline"><?= e($displayName) ?></a>
                                  <?php if (!empty($entry['pdf_url'])): ?>
                                    <span class="px-1.5 py-0.5 rounded text-[10px] font-semibold bg-red-50 text-red-700 uppercase tracking-wide">PDF</span>
                                  <?php endif; ?>
                                </div>
                                <?php if (!empty($entry['member_number'])): ?>
                                  <p class="text-xs text-gray-500">Member ID: <?= e($entry['member_number']) ?></p>
                                <?php endif; ?>
                              </div>
                            </div>
                            <div class="flex items-center gap-2 flex-shrink-0">
                              <span class="text-sm text-gray-500 whitespace-nowrap mr-2"><?= e((string) ($entry['year_of_passing'] ?? '')) ?></span>
                              <a href="?page=fallen-wings&edit_fallen=<?= e((string) $entry['id']) ?>"
                                class="inline-flex items-center px-3 py-1.5 rounded-md border border-gray-200 text-[11px] font-semibold uppercase tracking-wide text-gray-700 hover:bg-gray-50">Edit</a>
                              <form method="post" onsubmit="return confirm('Delete this memorial entry? This cannot be undone.');">
                                <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
                                <input type="hidden" name="action" value="delete_fallen_wings">
                                <input type="hidden" name="fallen_id" value="<?= e((string) $entry['id']) ?>">
                                <button type="submit"
                                  class="inline-flex items-center px-3 py-1.5 rounded-md border border-rose-200 text-[11px] font-semibold uppercase tracking-wide text-rose-700 hover:bg-rose-50">Delete</button>
                              </form>
                            </div>
                          </div>
                        </li>
                      <?php endforeach; ?>
                    </ul>
                  </div>
                <?php endforeach; ?>
              </div>
              <p id="admin-fallen-empty" class="hidden text-sm text-gray-500 mt-6">No memorial entries match those filters.</p>
              <script>
                (() => {
                  const searchInput = document.getElementById('admin-fallen-search');
                  const yearSelect = document.getElementById('admin-fallen-year');
                  const cards = document.querySelectorAll('.admin-fallen-card');
                  const yearBlocks = document.querySelectorAll('.admin-fallen-year-block');
                  const emptyState = document.getElementById('admin-fallen-empty');
                  if (!searchInput || !yearSelect || !cards.length) return;
                  const applyFilters = () => {
                    const term = searchInput.value.trim().toLowerCase();
                    const yearValue = yearSelect.value;
                    let visibleCount = 0;
                    cards.forEach((card) => {
                      const name = card.dataset.name || '';
                      const cardYear = card.dataset.year || '';
                      const matchesTerm = term === '' || name.includes(term);
                      const matchesYear = yearValue === 'all' || cardYear === yearValue;
                      const isVisible = matchesTerm && matchesYear;
                      card.classList.toggle('hidden', !isVisible);
                      if (isVisible) visibleCount += 1;
                    });
                    yearBlocks.forEach((block) => {
                      const anyVisible = block.querySelectorAll('.admin-fallen-card:not(.hidden)').length > 0;
                      block.classList.toggle('hidden', !anyVisible);
                    });
                    if (emptyState) emptyState.classList.toggle('hidden', visibleCount !== 0);
                  };
                  searchInput.addEventListener('input', applyFilters);
                  yearSelect.addEventListener('change', applyFilters);
                })();
              </script>
            <?php else: ?>
              <p class="text-sm text-gray-500 mt-6">No approved memorials yet.</p>
            <?php endif; ?>
          </div>
        </section>

        <?php
        $modalOpen = $addFallen || $editEntry !== null;
        $isEdit = $editEntry !== null;
        ?>
        <div id="fallen-admin-modal"
          class="fixed inset-0 z-50 <?= $modalOpen ? 'flex' : 'hidden' ?> items-center justify-center bg-black/50 p-4"
          data-fallen-admin-modal>
          <div class="w-full max-w-3xl rounded-2xl bg-white shadow-xl border border-gray-200 max-h-[90vh] overflow-y-auto">
            <div class="flex items-start justify-between px-6 pt-6 pb-4 border-b border-gray-100">
              <div>
                <p class="text-[11px] font-semibold uppercase tracking-[0.18em] text-gray-500">
                  <?= $isEdit ? 'Edit Memorial' : 'Add Memorial' ?>
                </p>
                <h3 class="font-display text-2xl font-bold text-gray-900 mt-1">
                  <?= $isEdit ? e($editEntry['full_name'] ?? 'Edit Memorial') : 'New Memorial Entry' ?>
                </h3>
                <p class="text-sm text-gray-500 mt-1">
                  <?= $isEdit ? 'Update the details below and save changes.' : 'Add a new memorial entry to the registry.' ?>
                </p>
              </div>
              <a href="?page=fallen-wings" class="text-gray-400 hover:text-gray-600 -mt-1" data-fallen-admin-close>
                <span class="material-icons-outlined">close</span>
              </a>
            </div>
            <form method="post" enctype="multipart/form-data" class="px-6 py-5 space-y-4">
              <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
              <input type="hidden" name="action" value="<?= $isEdit ? 'edit_fallen_wings' : 'add_fallen_wings' ?>">
              <?php if ($isEdit): ?>
                <input type="hidden" name="fallen_id" value="<?= e((string) $editEntry['id']) ?>">
              <?php endif; ?>

              <div>
                <label class="block text-[11px] font-semibold uppercase tracking-wide text-gray-700 mb-1.5">Full Name</label>
                <input type="text" name="full_name"
                  value="<?= e($editEntry['full_name'] ?? '') ?>"
                  class="w-full rounded-lg border border-gray-200 bg-slate-50 px-3 py-2.5 text-sm" required>
              </div>

              <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                  <label class="block text-[11px] font-semibold uppercase tracking-wide text-gray-700 mb-1.5">Year of Passing</label>
                  <input type="number" name="year_of_passing"
                    value="<?= e((string) ($editEntry['year_of_passing'] ?? '')) ?>"
                    class="w-full rounded-lg border border-gray-200 bg-slate-50 px-3 py-2.5 text-sm"
                    min="1900" max="<?= date('Y') ?>" required>
                </div>
                <div>
                  <label class="block text-[11px] font-semibold uppercase tracking-wide text-gray-700 mb-1.5">
                    Member Number <span class="text-gray-400 italic normal-case font-normal lowercase">(optional)</span>
                  </label>
                  <input type="text" name="member_number"
                    value="<?= e($editEntry['member_number'] ?? '') ?>"
                    placeholder="e.g. GW-000000"
                    class="w-full rounded-lg border border-gray-200 bg-slate-50 px-3 py-2.5 text-sm"
                    pattern="[A-Za-z0-9.\-]+">
                </div>
              </div>

              <?php if (!$isEdit): ?>
                <div>
                  <label class="block text-[11px] font-semibold uppercase tracking-wide text-gray-700 mb-1.5">Status</label>
                  <select name="status"
                    class="w-full rounded-lg border border-gray-200 bg-slate-50 px-3 py-2.5 text-sm">
                    <option value="APPROVED" selected>Approved (publish immediately)</option>
                    <option value="PENDING">Pending (queue for review)</option>
                  </select>
                </div>
              <?php endif; ?>

              <div>
                <label class="block text-[11px] font-semibold uppercase tracking-wide text-gray-700 mb-1.5">Tribute Text</label>
                <textarea name="tribute" rows="4"
                  placeholder="Share a brief memory or tribute..."
                  class="w-full rounded-lg border border-gray-200 bg-slate-50 px-3 py-2.5 text-sm"><?= e($editEntry['tribute'] ?? '') ?></textarea>
              </div>

              <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                  <label class="block text-[11px] font-semibold uppercase tracking-wide text-gray-700 mb-1.5">
                    <?= $isEdit ? 'Replace Image' : 'Memorial Photo' ?>
                  </label>
                  <?php if ($isEdit && !empty($editEntry['image_url'])): ?>
                    <div class="mb-2">
                      <img src="<?= e($editEntry['image_url']) ?>" class="h-14 w-14 rounded-lg object-cover bg-slate-100" alt="Current Image">
                    </div>
                  <?php endif; ?>
                  <input type="file" name="tribute_image" accept=".jpg,.jpeg,.png,.webp"
                    class="w-full rounded-lg border border-gray-200 bg-slate-50 px-3 py-2 text-sm">
                </div>
                <div>
                  <label class="block text-[11px] font-semibold uppercase tracking-wide text-gray-700 mb-1.5">
                    <?= $isEdit ? 'Replace PDF' : 'Tribute PDF' ?> <span class="text-gray-400 italic normal-case font-normal lowercase">(optional)</span>
                  </label>
                  <?php if ($isEdit && !empty($editEntry['pdf_url'])): ?>
                    <div class="mb-2 text-xs">
                      <a href="<?= e($editEntry['pdf_url']) ?>" target="_blank" class="text-primary hover:underline">View current PDF</a>
                    </div>
                  <?php endif; ?>
                  <input type="file" name="tribute_pdf" accept=".pdf"
                    class="w-full rounded-lg border border-gray-200 bg-slate-50 px-3 py-2 text-sm">
                </div>
              </div>

              <div class="flex justify-end gap-2 pt-2">
                <a href="?page=fallen-wings"
                  class="inline-flex items-center px-4 py-2.5 rounded-lg border border-gray-200 text-sm font-semibold text-gray-700 hover:bg-gray-50">Cancel</a>
                <button type="submit"
                  class="inline-flex items-center px-5 py-2.5 rounded-lg bg-gray-900 text-white text-sm font-semibold hover:bg-gray-800">
                  <?= $isEdit ? 'Save Changes' : 'Save Memorial' ?>
                </button>
              </div>
            </form>
          </div>
        </div>
        <script>
          (() => {
            const modal = document.getElementById('fallen-admin-modal');
            if (!modal) return;
            const closeFn = (e) => {
              if (e) e.preventDefault();
              const url = new URL(window.location.href);
              url.searchParams.delete('add_fallen');
              url.searchParams.delete('edit_fallen');
              window.location.href = url.toString();
            };
            document.querySelectorAll('[data-fallen-open="add"]').forEach((btn) => {
              btn.addEventListener('click', () => {
                const url = new URL(window.location.href);
                url.searchParams.set('add_fallen', '1');
                url.searchParams.delete('edit_fallen');
                window.location.href = url.toString();
              });
            });
            modal.querySelectorAll('[data-fallen-admin-close]').forEach((btn) => btn.addEventListener('click', closeFn));
            modal.addEventListener('click', (e) => { if (e.target === modal) closeFn(); });
            document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !modal.classList.contains('hidden')) closeFn(); });
          })();
        </script>
      <?php elseif ($page === 'media'): ?>
        <?php
        $search = trim($_GET['search'] ?? '');
        $typeFilter = trim($_GET['type'] ?? '');
        $contextFilter = trim($_GET['context'] ?? '');
        $unusedOnly = !empty($_GET['unused']);

        $where = [];
        $params = [];
        if ($search !== '') {
          $where[] = '(title LIKE :search1 OR path LIKE :search2 OR file_name LIKE :search3)';
          $searchTerm = '%' . $search . '%';
          $params['search1'] = $searchTerm;
          $params['search2'] = $searchTerm;
          $params['search3'] = $searchTerm;
        }
        if ($typeFilter !== '') {
          if ($typeFilter === 'other') {
            $where[] = "type NOT IN ('image','video','pdf','file')";
          } else {
            $where[] = 'type = :type';
            $params['type'] = $typeFilter;
          }
        }
        if ($contextFilter !== '') {
          $where[] = 'source_context = :context';
          $params['context'] = $contextFilter;
        }
        $sql = 'SELECT * FROM media';
        if ($where) {
          $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY created_at DESC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $media = $stmt->fetchAll();
        $referenceCounts = MediaService::referenceCounts($media);
        if ($unusedOnly) {
          $media = array_values(array_filter($media, function ($item) use ($referenceCounts) {
            if (!empty($item['source_table']) && !empty($item['source_record_id'])) {
              return false;
            }
            $pathKey = $item['file_path'] ?? MediaService::normalizeUploadsPath((string) ($item['path'] ?? ''));
            if (!$pathKey) {
              return true;
            }
            return ($referenceCounts[$pathKey] ?? 0) === 0;
          }));
        }
        $sourceContexts = $pdo->query('SELECT DISTINCT source_context FROM media WHERE source_context IS NOT NULL AND source_context <> "" ORDER BY source_context ASC')->fetchAll(PDO::FETCH_COLUMN, 0);
        $recentCutoff = strtotime('-7 days');
        $newCount = 0;
        $sharedCount = 0;
        $typeCounts = ['image' => 0, 'video' => 0, 'pdf' => 0, 'file' => 0];
        foreach ($media as $item) {
          $typeKey = strtolower($item['type'] ?? 'file');
          if (!isset($typeCounts[$typeKey])) {
            $typeKey = 'file';
          }
          $typeCounts[$typeKey] += 1;
          $createdAt = isset($item['created_at']) ? strtotime($item['created_at']) : false;
          if ($createdAt && $createdAt >= $recentCutoff) {
            $newCount += 1;
          }
          if (($item['visibility'] ?? '') !== 'admin') {
            $sharedCount += 1;
          }
        }
        $uploadDir = __DIR__ . '/../uploads';
        $mediaBytes = directory_size_bytes($uploadDir);
        $mediaUsageMb = round($mediaBytes / 1024 / 1024, 1);
        $storageLimitMb = (float) SettingsService::getGlobal('media.storage_limit_mb', 5120);
        $usagePercent = $storageLimitMb > 0 ? min(100, ($mediaUsageMb / $storageLimitMb) * 100) : 0;
        $usageLabel = $mediaUsageMb >= 1024 ? round($mediaUsageMb / 1024, 1) . ' GB' : round($mediaUsageMb, 1) . ' MB';
        $limitLabel = $storageLimitMb >= 1024 ? round($storageLimitMb / 1024, 1) . ' GB' : round($storageLimitMb, 0) . ' MB';
        ?>
        <section class="relative overflow-hidden rounded-3xl border border-line bg-atmosphere p-6 shadow-soft">
          <div class="pointer-events-none absolute inset-0">
            <div class="absolute -top-24 right-0 h-52 w-52 rounded-full bg-primary/20 blur-3xl"></div>
            <div class="absolute bottom-10 left-24 h-60 w-60 rounded-full bg-ocean/20 blur-3xl"></div>
          </div>
          <div class="relative flex flex-col gap-6">
            <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4 animate-fade-up">
              <div>
                <p class="text-[10px] uppercase tracking-[0.3em] text-ocean/80">Media</p>
                <h1 class="font-display text-2xl text-ink">Media Library</h1>
                <p class="text-sm text-slate-500">Uploads are stored in /public_html/uploads/ and logged here.</p>
              </div>
              <div class="flex flex-wrap items-center gap-3">
                <form method="get" class="relative hidden md:block">
                  <input type="hidden" name="page" value="media">
                  <span class="absolute inset-y-0 left-0 flex items-center pl-3 text-slate-400">
                    <span class="material-icons-outlined text-lg">search</span>
                  </span>
                  <input
                    class="w-64 pl-10 pr-4 py-2 text-sm bg-white/80 border border-line rounded-lg focus:ring-2 focus:ring-primary/40 focus:border-primary placeholder-slate-400 text-ink"
                    placeholder="Search media..." type="text" name="search" value="<?= e($search) ?>">
                </form>
                <form method="post">
                  <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
                  <input type="hidden" name="action" value="sync_media_index">
                  <button
                    class="inline-flex items-center gap-2 bg-sand hover:bg-sand/70 text-ink px-4 py-2 rounded-lg text-sm font-medium shadow-soft transition-colors"
                    type="submit">
                    <span class="material-icons-outlined text-lg">sync</span>
                    Sync Media Index
                  </button>
                </form>
                <a href="#media-upload"
                  class="inline-flex items-center gap-2 bg-ink hover:bg-primary-strong text-white px-4 py-2 rounded-lg text-sm font-medium shadow-soft transition-colors">
                  <span class="material-icons-outlined text-lg">cloud_upload</span>
                  Upload
                </a>
              </div>
            </div>
            <div class="grid lg:grid-cols-[260px_1fr] gap-6">
              <aside class="space-y-6">
                <div class="bg-paper border border-line rounded-2xl p-4 shadow-soft animate-float-in">
                  <div class="flex items-center justify-between">
                    <h2 class="text-xs font-semibold uppercase tracking-[0.24em] text-slate-500">Storage</h2>
                    <span class="text-xs font-medium text-ink"><?= e($usageLabel) ?></span>
                  </div>
                  <div class="mt-4 h-2 rounded-full bg-sand">
                    <div class="h-2 rounded-full bg-gradient-to-r from-primary to-ember"
                      style="width: <?= e((string) $usagePercent) ?>%"></div>
                  </div>
                  <div class="mt-3 flex items-center justify-between text-xs text-slate-500">
                    <span><?= e($usageLabel) ?> of <?= e($limitLabel) ?></span>
                    <span><?= e((string) count($media)) ?> items</span>
                  </div>
                </div>
                <div class="bg-paper border border-line rounded-2xl p-4 shadow-soft animate-float-in stagger-1">
                  <h2 class="text-xs font-semibold uppercase tracking-[0.24em] text-slate-500 mb-3">Collections</h2>
                  <div class="flex flex-wrap gap-2">
                    <span class="px-3 py-1 text-xs font-medium rounded-full bg-sand text-ink">Photos
                      <?= e((string) $typeCounts['image']) ?></span>
                    <span class="px-3 py-1 text-xs font-medium rounded-full bg-sand text-ink">Videos
                      <?= e((string) $typeCounts['video']) ?></span>
                    <span class="px-3 py-1 text-xs font-medium rounded-full bg-sand text-ink">Docs
                      <?= e((string) ($typeCounts['pdf'] + $typeCounts['file'])) ?></span>
                  </div>
                  <p class="mt-4 text-xs text-slate-500"><span
                      class="font-semibold text-ink"><?= e((string) $sharedCount) ?></span> shared items</p>
                </div>
                <div class="bg-paper border border-line rounded-2xl p-4 shadow-soft animate-float-in stagger-2">
                  <h2 class="text-xs font-semibold uppercase tracking-[0.24em] text-slate-500 mb-3">Visibility</h2>
                  <div class="space-y-2 text-sm text-slate-600">
                    <p class="flex items-center justify-between"><span>Public + Member</span><span
                        class="font-semibold text-ink"><?= e((string) $sharedCount) ?></span></p>
                    <p class="flex items-center justify-between"><span>Admin only</span><span
                        class="font-semibold text-ink"><?= e((string) (count($media) - $sharedCount)) ?></span></p>
                  </div>
                </div>
              </aside>
              <section class="space-y-6">
                <div class="grid md:grid-cols-3 gap-4 animate-fade-up">
                  <div class="bg-paper border border-line rounded-xl p-4 shadow-soft flex items-center justify-between">
                    <div>
                      <p class="text-xs uppercase tracking-[0.24em] text-slate-500">Items</p>
                      <p class="mt-2 text-2xl font-semibold text-ink"><?= e((string) count($media)) ?></p>
                      <p class="text-xs text-slate-500">Across <?= e((string) count(array_filter($typeCounts))) ?> types
                      </p>
                    </div>
                    <div class="h-10 w-10 rounded-full bg-primary/15 text-primary flex items-center justify-center">
                      <span class="material-icons-outlined">perm_media</span>
                    </div>
                  </div>
                  <div class="bg-paper border border-line rounded-xl p-4 shadow-soft flex items-center justify-between">
                    <div>
                      <p class="text-xs uppercase tracking-[0.24em] text-slate-500">New</p>
                      <p class="mt-2 text-2xl font-semibold text-ink"><?= e((string) $newCount) ?></p>
                      <p class="text-xs text-slate-500">Uploaded this week</p>
                    </div>
                    <div class="h-10 w-10 rounded-full bg-ember/15 text-ember flex items-center justify-center">
                      <span class="material-icons-outlined">bolt</span>
                    </div>
                  </div>
                  <div class="bg-paper border border-line rounded-xl p-4 shadow-soft flex items-center justify-between">
                    <div>
                      <p class="text-xs uppercase tracking-[0.24em] text-slate-500">Shared</p>
                      <p class="mt-2 text-2xl font-semibold text-ink"><?= e((string) $sharedCount) ?></p>
                      <p class="text-xs text-slate-500">Visible to members</p>
                    </div>
                    <div class="h-10 w-10 rounded-full bg-ocean/15 text-ocean flex items-center justify-center">
                      <span class="material-icons-outlined">group</span>
                    </div>
                  </div>
                </div>
                <div id="media-upload"
                  class="relative overflow-hidden bg-gradient-to-br from-paper via-sand to-white border border-line rounded-2xl p-6 shadow-card animate-fade-up stagger-1">
                  <div class="absolute -right-12 -top-12 h-32 w-32 rounded-full bg-primary/20 blur-2xl"></div>
                  <div class="absolute bottom-0 left-10 h-24 w-24 rounded-full bg-ocean/15 blur-2xl"></div>
                  <div class="relative space-y-4">
                    <div>
                      <p class="text-xs uppercase tracking-[0.3em] text-slate-500">Upload</p>
                      <h2 class="mt-2 font-display text-xl text-ink">Add media to the library</h2>
                      <p class="mt-1 text-sm text-slate-500">Images, PDFs, videos, and files are supported.</p>
                    </div>
                    <form method="post" enctype="multipart/form-data" class="grid grid-cols-1 md:grid-cols-2 gap-4">
                      <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
                      <div>
                        <label class="text-sm font-medium text-slate-700">Title</label>
                        <input type="text" name="title"
                          class="mt-1 w-full rounded-lg border border-line bg-white/80 px-3 py-2 text-sm text-ink focus:ring-2 focus:ring-primary/40 focus:border-primary">
                      </div>
                      <div>
                        <label class="text-sm font-medium text-slate-700">Video Embed URL (YouTube/Vimeo)</label>
                        <input type="text" name="embed_url"
                          class="mt-1 w-full rounded-lg border border-line bg-white/80 px-3 py-2 text-sm text-ink focus:ring-2 focus:ring-primary/40 focus:border-primary"
                          placeholder="https://...">
                      </div>
                      <div>
                        <label class="text-sm font-medium text-slate-700">File</label>
                        <input type="file" name="media_file"
                          class="mt-1 w-full rounded-lg border border-line bg-white/80 px-3 py-2 text-sm text-ink file:mr-3 file:rounded-md file:border-0 file:bg-sand file:px-3 file:py-1.5 file:text-sm file:font-semibold">
                      </div>
                      <div>
                        <label class="text-sm font-medium text-slate-700">Type</label>
                        <select name="media_type"
                          class="mt-1 w-full rounded-lg border border-line bg-white/80 px-3 py-2 text-sm text-ink focus:ring-2 focus:ring-primary/40">
                          <option value="image">Image</option>
                          <option value="pdf">PDF</option>
                          <option value="video">Video</option>
                          <option value="file">File</option>
                        </select>
                      </div>
                      <div>
                        <label class="text-sm font-medium text-slate-700">Visibility</label>
                        <select name="visibility"
                          class="mt-1 w-full rounded-lg border border-line bg-white/80 px-3 py-2 text-sm text-ink focus:ring-2 focus:ring-primary/40">
                          <option value="public">Public</option>
                          <option value="member">Member</option>
                          <option value="admin">Admin</option>
                        </select>
                      </div>
                      <div>
                        <label class="text-sm font-medium text-slate-700">Tags</label>
                        <input type="text" name="tags"
                          class="mt-1 w-full rounded-lg border border-line bg-white/80 px-3 py-2 text-sm text-ink focus:ring-2 focus:ring-primary/40">
                      </div>
                      <div class="md:col-span-2">
                        <button
                          class="inline-flex items-center gap-2 px-4 py-2 rounded-lg bg-ink text-white text-sm font-semibold shadow-soft hover:bg-primary-strong transition-colors"
                          type="submit">
                          <span class="material-icons-outlined text-lg">cloud_upload</span>
                          Upload
                        </button>
                      </div>
                    </form>
                  </div>
                </div>
                <div class="bg-paper border border-line rounded-2xl p-5 shadow-soft animate-fade-up stagger-2">
                  <form method="get" class="flex flex-wrap items-center justify-between gap-4 mb-5">
                    <input type="hidden" name="page" value="media">
                    <?php if ($search !== ''): ?>
                      <input type="hidden" name="search" value="<?= e($search) ?>">
                    <?php endif; ?>
                    <div class="flex flex-wrap items-center gap-2">
                      <select name="type"
                        class="text-sm bg-paper border border-line rounded-lg px-3 py-2 text-slate-600 focus:ring-2 focus:ring-primary/40">
                        <option value="">All types</option>
                        <option value="image" <?= $typeFilter === 'image' ? 'selected' : '' ?>>Images</option>
                        <option value="video" <?= $typeFilter === 'video' ? 'selected' : '' ?>>Videos</option>
                        <option value="pdf" <?= $typeFilter === 'pdf' ? 'selected' : '' ?>>PDFs</option>
                        <option value="file" <?= $typeFilter === 'file' ? 'selected' : '' ?>>Files</option>
                        <option value="other" <?= $typeFilter === 'other' ? 'selected' : '' ?>>Other</option>
                      </select>
                      <select name="context"
                        class="text-sm bg-paper border border-line rounded-lg px-3 py-2 text-slate-600 focus:ring-2 focus:ring-primary/40">
                        <option value="">All sources</option>
                        <?php foreach ($sourceContexts as $context): ?>
                          <option value="<?= e($context) ?>" <?= $contextFilter === $context ? 'selected' : '' ?>>
                            <?= e(ucfirst($context)) ?>
                          </option>
                        <?php endforeach; ?>
                      </select>
                      <label
                        class="inline-flex items-center gap-2 text-xs text-slate-600 px-2 py-1.5 border border-line rounded-full bg-sand">
                        <input type="checkbox" name="unused" value="1" <?= $unusedOnly ? 'checked' : '' ?>>
                        Unused only
                      </label>
                      <button class="px-3 py-1.5 rounded-full bg-primary/15 text-ink text-xs font-semibold"
                        type="submit">Apply</button>
                      <a class="px-3 py-1.5 rounded-full bg-sand text-slate-600 text-xs font-medium hover:text-ink transition-colors"
                        href="/admin/index.php?page=media">Reset</a>
                    </div>
                    <div class="flex items-center gap-2">
                      <label class="inline-flex items-center gap-2 text-xs text-slate-600">
                        <input id="media-select-all" type="checkbox" class="rounded border-line">
                        Select all
                      </label>
                      <button class="px-3 py-1.5 rounded-full bg-ember/15 text-ember text-xs font-semibold" type="button"
                        id="bulk-delete-trigger">Bulk Delete</button>
                    </div>
                  </form>
                  <div id="bulk-action-bar"
                    class="hidden items-center justify-between gap-3 rounded-lg border border-ember/30 bg-ember/5 px-3 py-2 text-xs text-ember">
                    <span><span id="bulk-selected-count">0</span> selected</span>
                    <button class="px-3 py-1.5 rounded-full bg-ember text-white text-xs font-semibold" type="button"
                      id="bulk-delete-trigger-alt">Delete selected</button>
                  </div>
                  <form id="bulk-delete-form" method="post" class="hidden">
                    <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
                    <input type="hidden" name="action" value="bulk_delete_media">
                  </form>
                  <?php if (empty($media)): ?>
                    <div class="text-sm text-slate-500">No media has been uploaded yet.</div>
                  <?php else: ?>
                    <div class="grid sm:grid-cols-2 xl:grid-cols-3 gap-5">
                      <?php foreach ($media as $item): ?>
                        <?php
                        $type = strtolower($item['type'] ?? 'file');
                        $title = $item['title'] ?: basename($item['path'] ?? '');
                        $path = $item['path'] ?? '';
                        $previewUrl = $item['thumbnail_url'] ?? '';
                        if ($previewUrl === '' && $type === 'image' && $path !== '') {
                          $previewUrl = $path;
                        }
                        $pathKey = $item['file_path'] ?? MediaService::normalizeUploadsPath($path);
                        $usedCount = $pathKey ? ($referenceCounts[$pathKey] ?? 0) : 0;
                        if (!empty($item['source_table']) && !empty($item['source_record_id'])) {
                          $usedCount += 1;
                        }
                        $missing = false;
                        if ($pathKey) {
                          $absolutePath = __DIR__ . '/../uploads/' . ltrim($pathKey, '/');
                          $missing = !is_file($absolutePath);
                        }
                        $rawSize = isset($item['file_size']) ? (int) $item['file_size'] : null;
                        if ($rawSize === null && !$missing && $pathKey) {
                          $absolutePath = __DIR__ . '/../uploads/' . ltrim($pathKey, '/');
                          $rawSize = is_file($absolutePath) ? filesize($absolutePath) : null;
                        }
                        $sizeLabel = format_bytes($rawSize);
                        $sourceContext = $item['source_context'] ?? '';
                        $createdLabel = '';
                        if (!empty($item['created_at'])) {
                          $createdAt = strtotime($item['created_at']);
                          $createdLabel = $createdAt ? format_date_au(date('Y-m-d H:i:s', $createdAt)) : '';
                        }
                        $visibility = ucfirst($item['visibility'] ?? 'member');
                        $typeLabel = strtoupper($type);
                        $icon = 'insert_drive_file';
                        if ($type === 'video') {
                          $icon = 'play_circle';
                        } elseif ($type === 'pdf') {
                          $icon = 'picture_as_pdf';
                        } elseif ($type === 'image') {
                          $icon = 'photo';
                        }
                        ?>
                        <div
                          class="group bg-white border border-line rounded-2xl overflow-hidden shadow-soft hover:shadow-card transition-all">
                          <div class="relative h-36 bg-sand flex items-center justify-center">
                            <label
                              class="absolute top-3 right-3 z-20 flex items-center gap-1 text-[10px] uppercase tracking-[0.16em] text-slate-600 bg-paper/90 border border-line rounded-full px-2 py-1">
                              <input type="checkbox" form="bulk-delete-form" class="rounded border-line" name="media_ids[]"
                                value="<?= e((string) $item['id']) ?>" data-media-checkbox>
                              Select
                            </label>
                            <?php if ($previewUrl): ?>
                              <img alt="<?= e($title) ?>" class="w-full h-full object-cover" src="<?= e($previewUrl) ?>">
                            <?php else: ?>
                              <span class="material-icons-outlined text-5xl text-ember"><?= e($icon) ?></span>
                            <?php endif; ?>
                            <div
                              class="absolute top-3 left-3 px-2 py-1 text-[10px] font-semibold uppercase tracking-[0.18em] bg-paper/90 border border-line rounded-full text-ink">
                              <?= e($typeLabel) ?>
                            </div>
                            <?php if ($missing): ?>
                              <div
                                class="absolute bottom-3 left-3 px-2 py-1 text-[10px] font-semibold uppercase tracking-[0.18em] bg-ember/15 text-ember border border-ember/30 rounded-full">
                                Missing media</div>
                            <?php endif; ?>
                            <?php if ($path): ?>
                              <a class="absolute inset-0 z-10 bg-ink/60 opacity-0 group-hover:opacity-100 transition-opacity flex items-center justify-center"
                                href="<?= e($path) ?>" target="_blank" rel="noopener">
                                <span class="material-icons-outlined text-2xl text-white">open_in_new</span>
                              </a>
                            <?php endif; ?>
                          </div>
                          <div class="p-4 space-y-2">
                            <div class="flex items-start justify-between gap-2">
                              <h3 class="text-sm font-semibold text-ink truncate" title="<?= e($title) ?>"><?= e($title) ?>
                              </h3>
                              <span
                                class="text-[10px] uppercase tracking-[0.16em] text-slate-400"><?= e($visibility) ?></span>
                            </div>
                            <p class="text-xs text-slate-500 truncate" title="<?= e($path) ?>"><?= e($path) ?></p>
                            <div class="flex items-center justify-between text-xs text-slate-500">
                              <span><?= e($createdLabel ?: 'N/A') ?></span>
                              <code
                                class="text-[11px] bg-sand/70 text-ink px-2 py-1 rounded-lg">[media:<?= e((string) $item['id']) ?>]</code>
                            </div>
                            <div class="flex items-center justify-between text-xs text-slate-500">
                              <span><?= e($sizeLabel) ?></span>
                              <span><?= e($sourceContext !== '' ? ucfirst($sourceContext) : 'Unknown') ?></span>
                            </div>
                            <div class="flex items-center justify-between text-xs text-slate-500">
                              <span>Used in <?= e((string) $usedCount) ?></span>
                              <form method="post" data-media-delete>
                                <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
                                <input type="hidden" name="action" value="delete_media">
                                <input type="hidden" name="media_id" value="<?= e((string) $item['id']) ?>">
                                <button class="text-ember font-semibold hover:text-ember/80" type="submit">Delete</button>
                              </form>
                            </div>
                          </div>
                        </div>
                      <?php endforeach; ?>
                    </div>
                    <div id="bulk-delete-modal"
                      class="fixed inset-0 z-50 hidden items-center justify-center bg-black/40 p-4">
                      <div class="bg-white rounded-2xl p-6 max-w-md w-full shadow-card">
                        <h3 class="text-lg font-semibold text-ink">Confirm bulk delete</h3>
                        <p class="text-sm text-slate-600 mt-2">You are about to delete <span id="bulk-delete-count"
                            class="font-semibold text-ink">0</span> item(s). This is permanent.</p>
                        <div class="mt-4 flex justify-end gap-2">
                          <button id="bulk-delete-cancel" type="button"
                            class="px-3 py-1.5 rounded-lg border border-line text-sm text-slate-600">Cancel</button>
                          <button id="bulk-delete-confirm" type="button"
                            class="px-3 py-1.5 rounded-lg bg-ember text-white text-sm font-semibold">Delete</button>
                        </div>
                      </div>
                    </div>
                    <script>
                      (() => {
                        const selectAll = document.getElementById('media-select-all');
                        const checkboxes = Array.from(document.querySelectorAll('[data-media-checkbox]'));
                        const bulkBtn = document.getElementById('bulk-delete-trigger');
                        const bulkBar = document.getElementById('bulk-action-bar');
                        const bulkAltBtn = document.getElementById('bulk-delete-trigger-alt');
                        const bulkCount = document.getElementById('bulk-selected-count');
                        const modal = document.getElementById('bulk-delete-modal');
                        const countEl = document.getElementById('bulk-delete-count');
                        const confirmBtn = document.getElementById('bulk-delete-confirm');
                        const cancelBtn = document.getElementById('bulk-delete-cancel');
                        const bulkForm = document.getElementById('bulk-delete-form');

                        const selectedCount = () => checkboxes.filter((box) => box.checked).length;
                        const syncSelectAll = () => {
                          if (!selectAll) {
                            return;
                          }
                          const count = selectedCount();
                          selectAll.checked = count > 0 && count === checkboxes.length;
                          selectAll.indeterminate = count > 0 && count < checkboxes.length;
                          if (bulkBar && bulkCount) {
                            bulkCount.textContent = count.toString();
                            bulkBar.classList.toggle('hidden', count === 0);
                            bulkBar.classList.toggle('flex', count > 0);
                          }
                        };

                        checkboxes.forEach((box) => {
                          box.addEventListener('change', syncSelectAll);
                        });
                        if (selectAll) {
                          selectAll.addEventListener('change', () => {
                            checkboxes.forEach((box) => {
                              box.checked = selectAll.checked;
                            });
                            syncSelectAll();
                          });
                        }
                        const openModal = () => {
                          if (!modal || !countEl) {
                            return;
                          }
                          const count = selectedCount();
                          if (count === 0) {
                            alert('Select at least one item to delete.');
                            return;
                          }
                          countEl.textContent = count.toString();
                          modal.classList.remove('hidden');
                          modal.classList.add('flex');
                        };

                        if (bulkBtn && modal && countEl && confirmBtn && cancelBtn && bulkForm) {
                          bulkBtn.addEventListener('click', openModal);
                          if (bulkAltBtn) {
                            bulkAltBtn.addEventListener('click', openModal);
                          }
                          cancelBtn.addEventListener('click', () => {
                            modal.classList.add('hidden');
                            modal.classList.remove('flex');
                          });
                          confirmBtn.addEventListener('click', () => {
                            bulkForm.submit();
                          });
                        }

                        document.querySelectorAll('[data-media-delete]').forEach((form) => {
                          form.addEventListener('submit', async (event) => {
                            event.preventDefault();
                            if (!confirm('Delete this media item? This is permanent.')) {
                              return;
                            }
                            const button = form.querySelector('button[type=\"submit\"]');
                            const label = button ? button.textContent : '';
                            if (button) {
                              button.disabled = true;
                              button.textContent = 'Deleting...';
                            }
                            const data = new FormData(form);
                            data.append('ajax', '1');
                            try {
                              const response = await fetch(window.location.href, {
                                method: 'POST',
                                body: data,
                                headers: {
                                  'X-Requested-With': 'fetch',
                                },
                              });
                              const result = await response.json();
                              if (result && result.ok) {
                                window.location.reload();
                              } else {
                                alert(result.error || 'Unable to delete media.');
                              }
                            } catch (err) {
                              alert('Unable to delete media.');
                            }
                            if (button) {
                              button.disabled = false;
                              button.textContent = label;
                            }
                          });
                        });
                      })();
                    </script>
                  <?php endif; ?>
                </div>
              </section>
            </div>
          </div>
        </section>
      <?php elseif ($page === 'wings'): ?>
        <?php
        $issues = $pdo->query('SELECT * FROM wings_issues ORDER BY published_at DESC')->fetchAll();
        $wingsSends = \App\Services\WingsSendService::latestSendByIssue();
        $latestIssue = null;
        $archiveIssues = [];
        foreach ($issues as $iss) {
          if ($iss['is_latest']) {
            $latestIssue = $iss;
          } else {
            $archiveIssues[] = $iss;
          }
        }
        if (!$latestIssue && count($issues) > 0) {
          $latestIssue = $issues[0];
          $archiveIssues = array_slice($issues, 1);
        }
        ?>
        <div class="space-y-8">
          <!-- Header -->
          <div class="flex items-center justify-between bg-white rounded-2xl p-4 shadow-sm border border-gray-100">
            <div class="relative w-full max-w-md">
              <svg class="absolute left-3 top-1/2 -translate-y-1/2 w-5 h-5 text-gray-400" fill="none"
                stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                  d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
              </svg>
              <input type="text" id="wings-admin-search" placeholder="Search issues..."
                class="w-full pl-10 pr-4 py-2.5 bg-gray-50 border border-gray-100 rounded-xl text-sm focus:bg-white focus:ring-2 focus:ring-blue-100 focus:border-blue-500 outline-none transition-all">
            </div>
            <div class="flex items-center gap-4 flex-shrink-0">
              <button onclick="document.getElementById('new-wings-issue').showModal()"
                class="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl bg-[#EB5E28] hover:bg-[#D95322] text-white text-sm font-semibold transition-colors shadow-sm">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"></path>
                </svg>
                Upload New Issue
              </button>
              <div class="w-px h-8 bg-gray-200 hidden sm:block"></div>
              <button class="text-gray-400 hover:text-gray-600 hidden sm:block relative">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                    d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9">
                  </path>
                </svg>
              </button>
            </div>
          </div>

          <!-- Upload Modal -->
          <dialog id="new-wings-issue"
            class="p-6 rounded-2xl shadow-xl backdrop:bg-gray-900/50 w-full max-w-lg my-auto mx-auto border-0 isolate">
            <form method="post" enctype="multipart/form-data" class="space-y-4 text-left">
              <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
              <h3 class="font-display font-bold text-xl mb-4 text-gray-900">Upload New Issue</h3>
              <div class="space-y-4">
                <div>
                  <label class="text-sm font-bold text-gray-700 block mb-1">Title</label>
                  <input type="text" name="title"
                    class="w-full bg-gray-50 border border-gray-200 rounded-lg px-3 py-2 text-sm focus:border-blue-500 outline-none"
                    required>
                </div>
                <div>
                  <label class="text-sm font-bold text-gray-700 block mb-1">Published Date</label>
                  <input type="date" name="published_at"
                    class="w-full bg-gray-50 border border-gray-200 rounded-lg px-3 py-2 text-sm focus:border-blue-500 outline-none"
                    value="<?= e(date('Y-m-d')) ?>" required>
                </div>
                <div>
                  <label class="text-sm font-bold text-gray-700 block mb-1">PDF File</label>
                  <input type="file" name="pdf_file" accept=".pdf"
                    class="w-full bg-gray-50 border border-gray-200 rounded-lg px-3 py-2 text-sm focus:border-blue-500 outline-none"
                    required>
                </div>
                <div>
                  <label class="text-sm font-bold text-gray-700 block mb-1">Cover Image (optional)</label>
                  <input type="file" name="cover_file" accept=".jpg,.jpeg,.png,.webp"
                    class="w-full bg-gray-50 border border-gray-200 rounded-lg px-3 py-2 text-sm focus:border-blue-500 outline-none">
                </div>
                <div class="flex items-center gap-2">
                  <label class="flex items-center gap-2 text-sm text-gray-600 cursor-pointer">
                    <input type="checkbox" name="is_latest" value="1"
                      class="rounded border-gray-300 text-blue-600 focus:ring-blue-500">
                    Set as active/latest issue
                  </label>
                </div>
              </div>
              <div class="flex gap-3 justify-end pt-4 mt-4 border-t border-gray-100">
                <button type="button"
                  class="px-4 py-2 font-semibold text-gray-600 hover:bg-gray-50 rounded-lg transition-colors"
                  onclick="this.closest('dialog').close()" formnovalidate>Cancel</button>
                <button type="submit"
                  class="px-4 py-2 font-semibold bg-blue-600 text-white rounded-lg shadow-sm hover:bg-blue-700 transition-colors">Upload</button>
              </div>
            </form>
          </dialog>

          <!-- Latest Issue Section -->
          <div class="space-y-4">
            <div class="flex items-center justify-between">
              <h2 class="text-2xl font-bold font-display text-gray-900">Latest Issue</h2>
              <span
                class="px-3 py-1 rounded-full bg-orange-100 text-[#EB5E28] text-xs font-black tracking-widest uppercase">Active
                Now</span>
            </div>

            <?php if ($latestIssue): ?>
              <div class="bg-white rounded-2xl p-6 md:p-8 shadow-sm border border-gray-100 flex flex-col md:flex-row gap-8">
                <!-- Cover -->
                <div
                  class="flex-none w-full md:w-64 aspect-[3/4] bg-gray-100 rounded-xl overflow-hidden relative shadow-sm group">
                  <?php if (!empty($latestIssue['cover_image_url'])): ?>
                    <img src="<?= e($latestIssue['cover_image_url']) ?>" alt="<?= e($latestIssue['title']) ?>"
                      class="w-full h-full object-cover">
                  <?php else: ?>
                    <div class="w-full h-full flex flex-col items-center justify-center text-gray-400">
                      <svg class="w-12 h-12 mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5"
                          d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z">
                        </path>
                      </svg>
                      <span class="text-sm font-medium">No Cover</span>
                    </div>
                  <?php endif; ?>
                  <div
                    class="absolute bottom-4 left-4 bg-[#EB5E28] text-white text-[10px] uppercase font-black tracking-wider px-2 py-0.5 rounded shadow-sm">
                    <?= date('M Y', strtotime($latestIssue['published_at'])) ?>
                  </div>
                </div>

                <!-- Details -->
                <div class="flex-grow flex flex-col justify-center">
                  <div class="flex flex-col sm:flex-row sm:items-start justify-between gap-4 mb-4">
                    <h3 class="text-2xl font-bold font-display text-gray-900"><?= e($latestIssue['title']) ?></h3>
                    <div class="flex items-center gap-2 flex-shrink-0">
                      <button onclick="document.getElementById('edit-wings-<?= $latestIssue['id'] ?>').showModal()"
                        class="w-10 h-10 rounded-full bg-gray-50 flex items-center justify-center text-gray-500 hover:bg-gray-100 hover:text-gray-900 transition-colors"
                        title="Edit Issue">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z">
                          </path>
                        </svg>
                      </button>
                      <a href="<?= e($latestIssue['pdf_url']) ?>" target="_blank"
                        class="w-10 h-10 rounded-full bg-gray-50 flex items-center justify-center text-gray-500 hover:bg-gray-100 hover:text-gray-900 transition-colors"
                        title="View PDF">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path>
                          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z">
                          </path>
                        </svg>
                      </a>
                    </div>
                  </div>

                  <p class="text-gray-600 text-base leading-relaxed mb-5 max-w-3xl">
                    View the latest issue of Wings Magazine. Keep up to date on all things Goldwing, touring events,
                    maintenance guides, and community stories.
                  </p>

                  <?php $latestSend = $wingsSends[(int) $latestIssue['id']] ?? null; ?>
                  <div class="flex flex-wrap items-center gap-x-4 gap-y-2 mb-8">
                    <a href="/admin/wings-send.php?issue=<?= (int) $latestIssue['id'] ?>"
                      class="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl bg-[#EB5E28] hover:bg-[#D95322] text-white text-sm font-semibold transition-colors shadow-sm">
                      <span class="material-icons-outlined text-base">forward_to_inbox</span>
                      <?= $latestSend ? 'Email again' : 'Email to members' ?>
                    </a>
                    <span class="text-sm text-gray-500">
                      <?php if (!$latestSend): ?>
                        Not emailed to members yet.
                      <?php elseif ((int) $latestSend['queued'] > 0): ?>
                        Sending paused with <?= (int) $latestSend['queued'] ?> still to go.
                        <a class="font-semibold text-gray-900 underline" href="/admin/wings-send.php?send=<?= (int) $latestSend['id'] ?>">Resume</a>
                      <?php else: ?>
                        Emailed <?= e(date('j M', strtotime($latestSend['created_at']))) ?> to <?= (int) $latestSend['sent'] ?> members, <?= (int) $latestSend['opened'] ?> opened.
                        <a class="font-semibold text-gray-900 underline" href="/admin/wings-send.php?send=<?= (int) $latestSend['id'] ?>">Report</a>
                      <?php endif; ?>
                    </span>
                  </div>

                  <div class="grid grid-cols-2 lg:grid-cols-3 gap-4">
                    <div class="bg-gray-50 rounded-xl p-4 border border-gray-100">
                      <span class="text-[10px] uppercase font-bold text-gray-400 tracking-widest block mb-1">Status</span>
                      <div class="flex items-center gap-1.5 font-semibold text-[#00BFA6]">
                        <div class="w-2 h-2 rounded-full bg-[#00BFA6]"></div>
                        Published
                      </div>
                    </div>
                    <div class="bg-gray-50 rounded-xl p-4 border border-gray-100">
                      <span class="text-[10px] uppercase font-bold text-gray-400 tracking-widest block mb-1">Date</span>
                      <div class="font-semibold text-gray-900">
                        <?= date('F d, Y', strtotime($latestIssue['published_at'])) ?>
                      </div>
                    </div>
                    <div class="bg-gray-50 rounded-xl p-4 border border-gray-100">
                      <span
                        class="text-[10px] uppercase font-bold text-gray-400 tracking-widest block mb-1">Downloads</span>
                      <div class="font-semibold text-gray-900"><?= number_format((int) ($latestIssue['downloads'] ?? 0)) ?>
                      </div>
                    </div>
                  </div>
                </div>
              </div>
            <?php else: ?>
              <div class="bg-white rounded-2xl p-12 text-center shadow-sm border border-gray-100">
                <p class="text-gray-500 font-medium">No published issues found.</p>
              </div>
            <?php endif; ?>
          </div>

          <!-- Issue Archive Section -->
          <div class="space-y-6 pt-4">
            <div class="flex items-center justify-between">
              <h2 class="text-2xl font-bold font-display text-gray-900">Issue Archive</h2>
              <div class="flex items-center gap-3">
                <select id="wings-admin-sort"
                  class="text-sm bg-gray-50 border border-gray-200 text-gray-700 rounded-lg py-1.5 pl-3 pr-8 focus:ring-blue-500 focus:border-blue-500 transition-colors">
                  <option value="date-desc">Newest First</option>
                  <option value="date-asc">Oldest First</option>
                  <option value="title-asc">Title (A-Z)</option>
                  <option value="title-desc">Title (Z-A)</option>
                </select>
              </div>
            </div>

            <?php if (!empty($archiveIssues)): ?>
              <div id="wings-archive-grid" class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-6">
                <?php foreach ($archiveIssues as $issue): ?>
                  <div
                    class="wings-admin-card bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden flex flex-col group relative"
                    data-title="<?= e(strtolower($issue['title'])) ?>"
                    data-date="<?= strtotime($issue['published_at'] ?? '0') ?>">
                    <!-- Cover Image -->
                    <div class="aspect-[3/4] bg-gray-100 relative overflow-hidden">
                      <?php if (!empty($issue['cover_image_url'])): ?>
                        <img src="<?= e($issue['cover_image_url']) ?>" alt="<?= e($issue['title']) ?>"
                          class="w-full h-full object-cover group-hover:scale-105 transition-transform duration-500">
                      <?php else: ?>
                        <div class="w-full h-full flex flex-col items-center justify-center text-gray-400">
                          <svg class="w-8 h-8 mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5"
                              d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z">
                            </path>
                          </svg>
                        </div>
                      <?php endif; ?>

                      <!-- Hover Actions Overlay -->
                      <div
                        class="absolute inset-0 bg-gray-900/60 opacity-0 group-hover:opacity-100 transition-opacity flex items-center justify-center gap-3 backdrop-blur-[2px]">
                        <button onclick="document.getElementById('edit-wings-<?= $issue['id'] ?>').showModal()"
                          class="w-10 h-10 rounded-full bg-white text-gray-900 flex items-center justify-center hover:scale-110 transition-transform"
                          title="Edit">
                          <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                              d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z">
                            </path>
                          </svg>
                        </button>
                        <button onclick="document.getElementById('delete-wings-<?= $issue['id'] ?>').showModal()"
                          class="w-10 h-10 rounded-full bg-white text-rose-600 flex items-center justify-center hover:scale-110 transition-transform"
                          title="Delete">
                          <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                              d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16">
                            </path>
                          </svg>
                        </button>
                        <a href="/admin/wings-send.php?issue=<?= (int) $issue['id'] ?>"
                          class="w-10 h-10 rounded-full bg-white text-gray-900 flex items-center justify-center hover:scale-110 transition-transform"
                          title="<?= isset($wingsSends[(int) $issue['id']]) ? 'Emailed ' . e(date('j M Y', strtotime($wingsSends[(int) $issue['id']]['created_at']))) . ', email again' : 'Email to members' ?>">
                          <span class="material-icons-outlined text-base">forward_to_inbox</span>
                        </a>
                        <a href="<?= e($issue['pdf_url']) ?>" target="_blank"
                          class="w-10 h-10 rounded-full bg-white text-gray-900 flex items-center justify-center hover:scale-110 transition-transform"
                          title="View PDF">
                          <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                              d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path>
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                              d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z">
                            </path>
                          </svg>
                        </a>
                      </div>
                    </div>
                    <!-- Info -->
                    <div class="p-5 flex-grow flex flex-col justify-center relative">
                      <span
                        class="text-[10px] font-bold text-[#EB5E28] tracking-widest uppercase mb-1.5"><?= date('M Y', strtotime($issue['published_at'])) ?></span>
                      <h4 class="font-bold text-gray-900 text-[15px] leading-snug line-clamp-1 mb-1"
                        title="<?= e($issue['title']) ?>"><?= e($issue['title']) ?></h4>
                      <p class="text-xs text-gray-500 italic">Published
                        <?= date('M jS, Y', strtotime($issue['published_at'])) ?>
                      </p>

                      <div
                        class="absolute bottom-5 right-5 flex items-center gap-1 text-[11px] font-bold text-gray-400 bg-gray-50 px-2 py-1 rounded-md border border-gray-100"
                        title="Downloads">
                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"></path>
                        </svg>
                        <?= number_format((int) ($issue['downloads'] ?? 0)) ?>
                      </div>
                    </div>
                  </div>
                <?php endforeach; ?>
              </div>
              <p id="wings-admin-empty" class="hidden py-12 text-center text-gray-500 font-medium text-sm">No issues match
                your search.</p>
              <script>
                (() => {
                  const searchInput = document.getElementById('wings-admin-search');
                  const sortSelect = document.getElementById('wings-admin-sort');
                  const grid = document.getElementById('wings-archive-grid');
                  const emptyState = document.getElementById('wings-admin-empty');

                  if (!searchInput || !sortSelect || !grid || !emptyState) return;

                  const applyFiltersAndSort = () => {
                    const term = searchInput.value.trim().toLowerCase();
                    const sortVal = sortSelect.value;
                    const cards = Array.from(grid.querySelectorAll('.wings-admin-card'));
                    let visibleCount = 0;

                    // Filter
                    cards.forEach(card => {
                      const title = card.dataset.title || '';
                      const isVisible = term === '' || title.includes(term);
                      card.style.display = isVisible ? '' : 'none';
                      if (isVisible) visibleCount++;
                    });

                    emptyState.classList.toggle('hidden', visibleCount !== 0);

                    // Sort
                    const visibleCards = cards.filter(c => c.style.display !== 'none');
                    visibleCards.sort((a, b) => {
                      if (sortVal === 'date-desc' || sortVal === 'date-asc') {
                        const dateA = parseInt(a.dataset.date, 10) || 0;
                        const dateB = parseInt(b.dataset.date, 10) || 0;
                        return sortVal === 'date-desc' ? dateB - dateA : dateA - dateB;
                      } else {
                        const titleA = a.dataset.title;
                        const titleB = b.dataset.title;
                        return sortVal === 'title-asc' ? titleA.localeCompare(titleB) : titleB.localeCompare(titleA);
                      }
                    });

                    // Re-append to preserve DOM layout
                    visibleCards.forEach(card => grid.appendChild(card));
                  };

                  searchInput.addEventListener('input', applyFiltersAndSort);
                  sortSelect.addEventListener('change', applyFiltersAndSort);
                })();
              </script>
            <?php else: ?>
              <div class="py-12 text-center border-2 border-dashed border-gray-200 rounded-2xl">
                <p class="text-gray-500 font-medium text-sm">No older issues in the archive.</p>
              </div>
            <?php endif; ?>
          </div>

          <!-- Pre-existing dialogs (Edit/Delete) remain mapped to $issues loop -->
          <?php foreach ($issues as $issue): ?>
            <dialog id="edit-wings-<?= $issue['id'] ?>"
              class="p-0 rounded-2xl shadow-2xl backdrop:bg-gray-900/40 w-full max-w-3xl my-auto mx-auto border-0 isolate overflow-hidden">
              <form method="post" enctype="multipart/form-data" class="flex flex-col md:flex-row h-full w-full relative">
                <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
                <input type="hidden" name="action" value="edit_wings_issue">
                <input type="hidden" name="issue_id" value="<?= $issue['id'] ?>">

                <!-- Left Column: Media -->
                <div
                  class="bg-gray-50 flex-none w-full md:w-5/12 p-8 border-r border-gray-100 flex flex-col gap-6 text-left">
                  <div>
                    <h4 class="text-xs font-bold text-gray-500 uppercase tracking-wider mb-3">Cover Preview</h4>
                    <div
                      class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-hidden relative aspect-[3/4] flex items-center justify-center group bg-gray-100">
                      <?php if (!empty($issue['cover_image_url'])): ?>
                        <img src="<?= e($issue['cover_image_url']) ?>" alt="Cover" class="w-full h-full object-cover">
                      <?php else: ?>
                        <div class="text-gray-400 text-sm font-medium">No Cover Image</div>
                      <?php endif; ?>
                      <div
                        class="absolute inset-0 bg-black/40 opacity-0 group-hover:opacity-100 transition-opacity flex items-center justify-center p-4">
                        <input type="file" name="cover_file" accept=".jpg,.jpeg,.png,.webp"
                          class="absolute inset-0 w-full h-full opacity-0 cursor-pointer text-sm" title="Upload new cover">
                        <span
                          class="text-white text-sm font-semibold bg-gray-900/60 shadow px-4 py-2 rounded-lg pointer-events-none">Replace
                          Cover</span>
                      </div>
                    </div>
                    <?php if (!empty($issue['cover_image_url'])): ?>
                      <div class="mt-3 text-right">
                        <label
                          class="text-[11px] font-bold uppercase tracking-wide text-red-500 hover:text-red-700 cursor-pointer flex items-center justify-end gap-1.5 transition-colors">
                          <input type="checkbox" name="remove_cover" value="1"
                            class="rounded border-red-300 text-red-600 focus:ring-red-600 w-3.5 h-3.5">
                          Remove Cover
                        </label>
                      </div>
                    <?php endif; ?>
                  </div>

                  <div>
                    <div
                      class="bg-white rounded-xl shadow-sm border border-gray-200 p-4 flex items-center gap-3 relative group transition-all hover:border-gray-300 hover:shadow">
                      <div class="flex-none flex items-center justify-center w-10 h-10 bg-red-50 text-red-600 rounded-lg">
                        <svg class="w-5 h-5 mx-auto" fill="currentColor" viewBox="0 0 20 20">
                          <path fill-rule="evenodd"
                            d="M4 4a2 2 0 012-2h4.586A2 2 0 0112 2.586L15.414 6A2 2 0 0116 7.414V16a2 2 0 01-2 2H6a2 2 0 01-2-2V4zm2 6a1 1 0 011-1h6a1 1 0 110 2H7a1 1 0 01-1-1zm1 3a1 1 0 100 2h6a1 1 0 100-2H7z"
                            clip-rule="evenodd"></path>
                        </svg>
                      </div>
                      <div class="flex-grow min-w-0 pr-6">
                        <?php if (!empty($issue['pdf_url'])): ?>
                          <a href="<?= e($issue['pdf_url']) ?>" target="_blank"
                            class="text-xs font-bold text-gray-900 truncate block hover:underline"
                            title="<?= e(basename($issue['pdf_url'])) ?>"><?= e(basename($issue['pdf_url'])) ?></a>
                          <p class="text-[10px] text-gray-500 mt-0.5">Click to replace PDF</p>
                        <?php else: ?>
                          <p class="text-xs font-bold text-gray-900">No PDF uploaded</p>
                          <p class="text-[10px] text-gray-500 mt-0.5">Click to upload PDF</p>
                        <?php endif; ?>
                      </div>
                      <input type="file" name="pdf_file" accept=".pdf"
                        class="absolute inset-0 w-full h-full opacity-0 cursor-pointer" title="Upload new PDF">
                      <?php if (!empty($issue['pdf_url'])): ?>
                        <label
                          class="absolute right-3 top-1/2 -translate-y-1/2 text-gray-400 hover:text-red-600 cursor-pointer z-10 transition-colors"
                          title="Remove PDF" onclick="event.stopPropagation()">
                          <input type="checkbox" name="remove_pdf" value="1" class="sr-only peer">
                          <svg class="w-5 h-5 peer-checked:text-red-600" fill="none" stroke="currentColor"
                            viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12">
                            </path>
                          </svg>
                        </label>
                      <?php endif; ?>
                    </div>
                  </div>
                </div>

                <!-- Right Column: Details -->
                <div class="bg-white flex-grow p-10 flex flex-col items-stretch relative text-left">
                  <button type="button" class="absolute top-6 right-6 text-gray-400 hover:text-gray-900 transition-colors"
                    onclick="this.closest('dialog').close()"><svg class="w-6 h-6" fill="none" stroke="currentColor"
                      viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12">
                      </path>
                    </svg></button>

                  <h3 class="font-display font-bold text-2xl text-gray-900 mb-8 mt-1">Edit Magazine Issue</h3>

                  <div class="space-y-6 flex-grow">
                    <div>
                      <label class="text-[11px] font-bold text-gray-500 uppercase tracking-wider block mb-2">Issue
                        Title</label>
                      <input type="text" name="title"
                        class="w-full bg-gray-50 border border-gray-100 rounded-xl px-4 py-3.5 text-sm font-medium text-gray-900 focus:bg-white focus:border-blue-500 focus:ring-1 focus:ring-blue-500 outline-none transition-colors"
                        value="<?= e($issue['title']) ?>" required>
                    </div>

                    <div class="grid grid-cols-2 gap-5">
                      <div>
                        <label class="text-[11px] font-bold text-gray-500 uppercase tracking-wider block mb-2">Publication
                          Date</label>
                        <input type="date" name="published_at"
                          class="w-full bg-gray-50 border border-gray-100 rounded-xl px-4 py-3.5 text-sm font-medium text-gray-900 focus:bg-white focus:border-blue-500 focus:ring-1 focus:ring-blue-500 outline-none transition-colors"
                          value="<?= e($issue['published_at']) ?>" required>
                      </div>
                      <div>
                        <label
                          class="text-[11px] font-bold text-gray-500 uppercase tracking-wider block mb-2">Status</label>
                        <div
                          class="h-[50px] flex items-center px-4 bg-gray-50 border border-gray-100 rounded-xl hover:bg-white hover:border-blue-200 transition-colors">
                          <label class="flex items-center gap-3 text-sm text-gray-900 cursor-pointer w-full">
                            <input type="checkbox" name="is_latest" value="1"
                              class="w-4 h-4 text-blue-600 rounded border-gray-300 focus:ring-blue-500"
                              <?= $issue['is_latest'] ? 'checked' : '' ?>>
                            <span class="font-medium">Latest Issue</span>
                          </label>
                        </div>
                      </div>
                    </div>
                  </div>

                  <div class="flex gap-4 justify-end pt-8 mt-auto">
                    <button type="button"
                      class="px-6 py-3 font-bold text-sm text-gray-500 hover:text-gray-900 bg-gray-50 hover:bg-gray-100 rounded-xl transition-colors"
                      onclick="this.closest('dialog').close()" formnovalidate>Cancel</button>
                    <button type="submit"
                      class="px-6 py-3 font-bold text-sm text-white bg-blue-600 hover:bg-blue-700 rounded-xl shadow-sm hover:shadow-md transition-all">Save
                      Changes</button>
                  </div>
                </div>
              </form>
            </dialog>

            <dialog id="delete-wings-<?= $issue['id'] ?>"
              class="p-6 rounded-2xl shadow-xl backdrop:bg-gray-900/50 w-full max-w-md my-auto mx-auto border-0 isolate">
              <form method="post" class="space-y-4 text-left">
                <input type="hidden" name="csrf_token" value="<?= e(Csrf::token()) ?>">
                <input type="hidden" name="action" value="delete_wings_issue">
                <input type="hidden" name="issue_id" value="<?= $issue['id'] ?>">
                <h3 class="font-display font-bold text-lg text-rose-600">Delete Issue?</h3>
                <p class="text-sm text-gray-600 whitespace-normal">Are you sure you want to permanently delete
                  this issue (<?= e($issue['title']) ?>)? This will remove it from the directory list.</p>
                <div class="flex gap-3 justify-end pt-4">
                  <button type="button" class="px-4 py-2 font-semibold text-gray-600"
                    onclick="this.closest('dialog').close()" formnovalidate>Cancel</button>
                  <button type="submit" class="px-4 py-2 font-semibold bg-rose-600 text-white rounded">Delete</button>
                </div>
              </form>
            </dialog>
          <?php endforeach; ?>
        </div>
      <?php elseif ($page === 'ai-editor'): ?>
        <section class="bg-card-light rounded-2xl p-6 shadow-sm border border-gray-100">
          <h1 class="font-display text-2xl font-bold text-gray-900 mb-2">AI Page Builder</h1>
          <p class="text-sm text-gray-500 mb-4">Open the interactive page builder to edit front-facing pages.</p>
          <a class="inline-flex items-center px-4 py-2 rounded-lg bg-primary text-gray-900 text-sm font-semibold"
            href="/admin/page-builder">Open AI Page Builder</a>
        </section>
      <?php else: ?>
        <section class="bg-card-light rounded-2xl p-6 shadow-sm border border-gray-100">
          <h1 class="font-display text-2xl font-bold text-gray-900">Admin CRM</h1>
          <p class="text-sm text-gray-500">Page not found.</p>
        </section>
      <?php endif; ?>
    </div>
  </main>
</div>
<?php require __DIR__ . '/../../app/Views/partials/backend_footer.php'; ?>