<?php
$settingsPermissions = [
    'admin.settings.general.manage',
    'admin.store.view',
    'admin.payments.view',
    'admin.users.view',
    'admin.integrations.manage',
    'admin.media_library.manage',
    'admin.events.manage',
    'admin.membership_types.manage',
    'admin.logs.view',
    'admin.roles.view',
    'admin.roles.manage',
];
$featureRequestsNewCount = 0;
try {
    if (class_exists(\App\Services\FeatureRequestService::class) && function_exists('current_admin_can')
        && current_admin_can(\App\Services\FeatureRequestService::PERMISSION_MANAGE)) {
        $featureRequestsNewCount = (int) (\App\Services\FeatureRequestService::counts()['new'] ?? 0);
    }
} catch (Throwable $e) {
}
$pendingRequestsCount = 0;
try {
    if (class_exists(\App\Services\PendingRequestsService::class)) {
        $pendingRequestsCount = (int) (\App\Services\PendingRequestsService::counts()['__total'] ?? 0);
    }
} catch (Throwable $e) {
    $pendingRequestsCount = 0;
}

$tourAttentionCount = 0;
try {
    if (class_exists(\App\Services\TourService::class)) {
        $tourAttentionCount = (int) \App\Services\TourService::attentionCount();
    }
} catch (Throwable $e) {
    $tourAttentionCount = 0;
}

$items = [
    // OVERVIEW
    ['key' => 'dashboard', 'group' => 'Overview', 'label' => 'Dashboard', 'icon' => 'dashboard', 'href' => '/admin/index.php', 'permission' => 'admin.dashboard.view'],
    ['key' => 'requests', 'group' => 'Overview', 'label' => 'Notification Hub', 'icon' => 'notifications_active', 'href' => '/admin/requests/', 'permission' => 'admin.requests.view', 'badge' => $pendingRequestsCount],
    ['key' => 'reports', 'group' => 'Overview', 'label' => 'Reports', 'icon' => 'insights', 'href' => '/admin/reports/', 'permission' => 'admin.logs.view'],

    // MEMBERSHIP
    ['key' => 'members', 'group' => 'Membership', 'label' => 'Members', 'icon' => 'group', 'href' => '/admin/members/', 'permission' => 'admin.members.view'],
    ['key' => 'applications', 'group' => 'Membership', 'label' => 'Applications', 'icon' => 'fact_check', 'href' => '/admin/index.php?page=applications', 'permission' => 'admin.members.view'],
    ['key' => 'committee-roles', 'group' => 'Membership', 'label' => 'Committee Roles', 'icon' => 'workspace_premium', 'href' => '/admin/settings/committee-roles.php', 'permission' => 'admin.members.view'],
    ['key' => 'payments', 'group' => 'Membership', 'label' => 'Payments', 'icon' => 'payments', 'href' => '/admin/index.php?page=payments', 'permission' => 'admin.payments.view'],

    // CONTENT
    // 'events' (legacy admin page reading the old `events` table) removed —
    // all event management now happens via the Calendar entry below.
    ['key' => 'calendar-events', 'group' => 'Content', 'label' => 'Calendar', 'icon' => 'calendar_month', 'href' => '/calendar/events.php', 'permission' => 'admin.calendar.view'],
    [
        'key' => 'agm',
        'group' => 'Content',
        'label' => 'AGM (coming soon)',
        'icon' => 'celebration',
        'muted' => true,
        'children' => [
            ['key' => 'agm-dashboard', 'label' => 'Dashboard', 'href' => '/admin/agm/?tab=dashboard', 'path' => '/admin/agm/', 'permission' => 'admin.agm.view'],
            ['key' => 'agm-event', 'label' => 'Event Setup', 'href' => '/admin/agm/?tab=event', 'path' => '/admin/agm/', 'permission' => 'admin.agm.manage'],
            ['key' => 'agm-content', 'label' => 'Content', 'href' => '/admin/agm/?tab=content', 'path' => '/admin/agm/', 'permission' => 'admin.agm.manage'],
            ['key' => 'agm-products', 'label' => 'Products & Pricing', 'href' => '/admin/agm/?tab=products', 'path' => '/admin/agm/', 'permission' => 'admin.agm.manage'],
            ['key' => 'agm-fields', 'label' => 'Form Fields', 'href' => '/admin/agm/?tab=fields', 'path' => '/admin/agm/', 'permission' => 'admin.agm.manage'],
            ['key' => 'agm-submissions', 'label' => 'Submissions', 'href' => '/admin/agm/?tab=submissions', 'path' => '/admin/agm/', 'permission' => 'admin.agm.view'],
            ['key' => 'agm-archive', 'label' => 'Archive', 'href' => '/admin/agm/?tab=archive', 'path' => '/admin/agm/', 'permission' => 'admin.agm.view'],
            ['key' => 'agm-settings', 'label' => 'Settings (Stripe)', 'href' => '/admin/agm/?tab=settings', 'path' => '/admin/agm/', 'permission' => 'admin.agm.settings'],
        ],
    ],
    ['key' => 'navigation', 'group' => 'Content', 'label' => 'Pages and Nav', 'icon' => 'menu', 'href' => '/admin/navigation.php', 'permission' => 'admin.pages.edit'],
    ['key' => 'notices', 'group' => 'Content', 'label' => 'Notices', 'icon' => 'campaign', 'href' => '/admin/index.php?page=notices', 'permission' => 'admin.pages.edit'],
    ['key' => 'wings', 'group' => 'Content', 'label' => 'Wings', 'icon' => 'menu_book', 'href' => '/admin/index.php?page=wings', 'permission' => 'admin.wings_magazine.manage'],
    ['key' => 'media', 'group' => 'Content', 'label' => 'Media', 'icon' => 'photo_library', 'href' => '/admin/index.php?page=media', 'permission' => 'admin.media_library.manage'],

    // RECOGNITION
    ['key' => 'awards', 'group' => 'Recognition', 'label' => 'AGM Awards', 'icon' => 'workspace_premium', 'href' => '/admin/awards/', 'permission' => 'admin.awards.view'],
    ['key' => 'fallen-wings', 'group' => 'Recognition', 'label' => 'Fallen Wings', 'icon' => 'military_tech', 'href' => '/admin/index.php?page=fallen-wings', 'permission' => 'admin.pages.view'],
    ['key' => 'life-members', 'group' => 'Recognition', 'label' => 'Life Members', 'icon' => 'stars', 'href' => '/admin/life-members/', 'permission' => 'admin.pages.view'],

    // STORE
    [
        'key' => 'store',
        'group' => 'Store',
        'label' => 'Store',
        'icon' => 'storefront',
        'children' => [
            ['key' => 'store-orders', 'label' => 'Orders', 'href' => '/admin/store/orders', 'path' => '/admin/store/orders', 'permission' => 'admin.orders.view'],
            ['key' => 'store-products', 'label' => 'Products (Inventory)', 'href' => '/admin/store/products', 'path' => '/admin/store/products', 'permission' => 'admin.products.manage'],
            ['key' => 'store-front', 'label' => 'View Store (member view)', 'href' => '/store', 'path' => '/store'],
        ],
    ],

    // SYSTEM
    ['key' => 'settings', 'group' => 'System', 'label' => 'Settings', 'icon' => 'settings', 'href' => '/admin/settings/index.php', 'permission_any' => $settingsPermissions],
    ['key' => 'audit-hub', 'group' => 'System', 'label' => 'Audit Hub', 'icon' => 'receipt_long', 'href' => '/admin/audit/', 'permission' => 'admin.logs.view'],
    ['key' => 'feature-requests', 'group' => 'System', 'label' => 'Feature Requests', 'icon' => 'lightbulb', 'href' => '/admin/feature-requests/', 'permission' => 'admin.feature_requests.submit', 'badge' => $featureRequestsNewCount],
    ['key' => 'ai-connector', 'group' => 'System', 'label' => 'AI Connector', 'icon' => 'hub', 'href' => '/admin/security/mcp.php', 'permission' => 'admin.mcp.manage'],
    ['key' => 'ai-editor', 'group' => 'System', 'label' => 'AI Page Builder', 'icon' => 'smart_toy', 'href' => '/admin/page-builder', 'permission' => 'admin.ai_page_builder.access'],
    ['key' => 'help-validator', 'group' => 'System', 'label' => 'Tour Validator', 'icon' => 'fact_check', 'href' => '/admin/help/validator.php', 'badge' => $tourAttentionCount],
    ['key' => 'help-docs', 'group' => 'System', 'label' => 'System Docs', 'icon' => 'menu_book', 'href' => '/admin/help/docs/'],
];
$user = $user ?? current_user();
if (function_exists('current_admin_can')) {
    $filteredItems = [];
    foreach ($items as $item) {
        if (!empty($item['children'])) {
            $children = array_values(array_filter($item['children'], function ($child) use ($user) {
                if (!empty($child['permission']) && !current_admin_can($child['permission'], $user)) {
                    return false;
                }
                $path = $child['path'] ?? $child['href'];
                if (function_exists('can_access_path')) {
                    return can_access_path($user, $path);
                }
                return true;
            }));
            if (!$children) {
                continue;
            }
            $item['children'] = $children;
            $filteredItems[] = $item;
            continue;
        }
        if (!empty($item['permission']) && !current_admin_can($item['permission'], $user)) {
            continue;
        }
        if (!empty($item['permission_any'])) {
            $allowed = false;
            foreach ($item['permission_any'] as $perm) {
                if (current_admin_can($perm, $user)) { $allowed = true; break; }
            }
            if (!$allowed) {
                continue;
            }
        }
        $path = $item['path'] ?? $item['href'];
        if (!function_exists('can_access_path') || can_access_path($user, $path)) {
            $filteredItems[] = $item;
        }
    }
    $items = $filteredItems;
}
$activePage = $activePage ?? 'dashboard';
$settingsActiveKeys = ['settings', 'settings-ai'];
$isSettingsActive = in_array($activePage, $settingsActiveKeys, true);
$currentPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?? '';
if (!$isSettingsActive && $currentPath && strpos($currentPath, '/admin/settings/') === 0) {
    $isSettingsActive = true;
}
// Dark admin sidebar uses the white-text logo so the Admin shell is visually
// distinct from the member portal.
$logoUrl = '/uploads/library/2023/good-logo-cropped-white.png';
?>
<aside class="admin-sidebar w-64 flex flex-col shadow-sm z-40 fixed inset-y-0 left-0 transform -translate-x-full transition-transform duration-200 ease-out md:translate-x-0 md:static md:flex" style="background-color: #1c1a17;" data-backend-sidebar aria-hidden="true">
  <div class="px-6 py-5" style="border-bottom: 1px solid rgba(255,255,255,0.08);">
    <div class="flex flex-col items-center text-center gap-2">
      <img src="<?= e($logoUrl) ?>" alt="Goldwing logo" class="h-36 w-auto">
      <div>
        <p class="font-display text-lg font-bold text-white">Admin Area</p>
        <p class="text-sm" style="color: rgba(255,255,255,0.6);">Welcome <?= e($user['name'] ?? 'Admin') ?></p>
      </div>
    </div>
    <a href="/member/index.php" class="mt-4 flex items-center justify-center gap-2 px-4 py-2.5 text-sm font-semibold rounded-lg transition-colors bg-primary text-gray-900 hover:bg-primary/90">
      <span class="material-icons-outlined text-base">switch_account</span>
      View as Member
    </a>
  </div>
  <?php
    $groups = [];
    foreach ($items as $item) {
      $groups[$item['group'] ?? 'Other'][] = $item;
    }
    $activeGroup = null;
    foreach ($items as $item) {
      $matches = false;
      if (($item['key'] ?? null) === $activePage) {
          $matches = true;
      } elseif ($item['key'] === 'settings' && $isSettingsActive) {
          $matches = true;
      } elseif (!empty($item['children']) && $currentPath) {
          foreach ($item['children'] as $child) {
              if (!empty($child['path']) && strpos($currentPath, $child['path']) === 0) {
                  $matches = true;
                  break;
              }
          }
      }
      if ($matches) {
          $activeGroup = $item['group'] ?? null;
          break;
      }
    }
  ?>
  <nav class="flex-1 overflow-y-auto py-3 px-3 space-y-0.5" data-sidebar-nav="admin">
    <?php $isFirstGroup = true; foreach ($groups as $groupName => $groupItems): ?>
      <?php $isActiveGroup = $groupName === $activeGroup; ?>
      <details class="sidebar-cat" data-sidebar-group="<?= e($groupName) ?>" data-active-group="<?= $isActiveGroup ? '1' : '0' ?>" <?= $isActiveGroup ? 'open' : '' ?>>
        <summary class="admin-sidebar-group-summary flex items-center justify-between cursor-pointer list-none px-3 <?= $isFirstGroup ? 'pt-1' : 'pt-4 mt-2 admin-sidebar-group-divider' ?> pb-2 text-[11px] font-semibold uppercase tracking-wider transition-colors">
          <span><?= e($groupName) ?></span>
          <span class="material-icons-outlined text-sm sidebar-cat-chevron transition-transform">expand_more</span>
        </summary>
        <div class="space-y-0.5 pb-1">
          <?php foreach ($groupItems as $item): ?>
            <?php if (!empty($item['children'])): ?>
              <?php
                $isDropdownActive = false;
                if ($currentPath) {
                    foreach ($item['children'] as $child) {
                        if (!empty($child['path']) && strpos($currentPath, $child['path']) === 0) {
                            $isDropdownActive = true;
                            break;
                        }
                    }
                }
              ?>
              <?php $isMuted = !empty($item['muted']); ?>
              <details class="group rounded-lg <?= $isDropdownActive ? 'admin-sidebar-item-active' : '' ?> <?= $isMuted ? 'opacity-60' : '' ?>" <?= $isDropdownActive ? 'open' : '' ?>>
                <summary class="admin-sidebar-item flex items-center gap-3 px-3 py-3 text-base font-medium rounded-lg cursor-pointer list-none transition-colors <?= $isDropdownActive ? 'is-active' : '' ?> <?= $isMuted ? 'is-muted' : '' ?>">
                  <span class="material-icons-outlined"><?= e($item['icon']) ?></span>
                  <span class="flex-1"><?= e($item['label']) ?></span>
                  <span class="material-icons-outlined text-base transition-transform group-open:rotate-180">expand_more</span>
                </summary>
                <div class="mt-1 space-y-0.5 pl-11 pr-2 pb-2">
                  <?php foreach ($item['children'] as $child): ?>
                    <?php
                      $isChildActive = false;
                      if ($activePage === $child['key']) {
                          $isChildActive = true;
                      }
                      if (!$isChildActive && $currentPath && !empty($child['path']) && strpos($currentPath, $child['path']) === 0) {
                          $isChildActive = true;
                      }
                    ?>
                    <a class="admin-sidebar-child <?= $isChildActive ? 'is-active' : '' ?> block rounded-lg px-3 py-2 text-sm font-medium transition-colors" href="<?= e($child['href']) ?>">
                      <?= e($child['label']) ?>
                    </a>
                  <?php endforeach; ?>
                </div>
              </details>
            <?php else: ?>
              <?php
                $isActive = $activePage === $item['key'];
                if ($item['key'] === 'settings' && $isSettingsActive) {
                    $isActive = true;
                }
                $badge = (int) ($item['badge'] ?? 0);
              ?>
              <a class="admin-sidebar-item flex items-center gap-3 px-3 py-3 text-base font-medium rounded-lg transition-colors <?= $isActive ? 'is-active' : '' ?>" href="<?= e($item['href']) ?>">
                <span class="material-icons-outlined"><?= e($item['icon']) ?></span>
                <span class="flex-1"><?= e($item['label']) ?></span>
                <?php if ($badge > 0): ?>
                  <span class="inline-flex items-center justify-center min-w-[1.5rem] h-5 px-1.5 rounded-full bg-amber-500 text-white text-xs font-bold"><?= $badge ?></span>
                <?php endif; ?>
              </a>
            <?php endif; ?>
          <?php endforeach; ?>
        </div>
      </details>
      <?php $isFirstGroup = false; ?>
    <?php endforeach; ?>
  </nav>
  <style>
    details[data-sidebar-group] > summary::-webkit-details-marker { display: none; }
    details[data-sidebar-group] > summary { list-style: none; }
    details[data-sidebar-group][open] > summary .sidebar-cat-chevron { transform: rotate(180deg); }

    /* Dark admin sidebar palette */
    .admin-sidebar-group-summary { color: rgba(255,255,255,0.5); }
    .admin-sidebar-group-summary:hover { color: rgba(255,255,255,0.85); }
    .admin-sidebar-group-divider { border-top: 1px solid rgba(255,255,255,0.08); }

    .admin-sidebar-item { color: rgba(255,255,255,0.82); }
    .admin-sidebar-item:hover { background-color: rgba(255,255,255,0.06); color: #ffffff; }
    .admin-sidebar-item.is-active { background-color: rgba(255,255,255,0.12); color: #ffffff; }
    .admin-sidebar-item.is-muted { color: rgba(255,255,255,0.45); }
    .admin-sidebar-item.is-muted:hover { background-color: rgba(255,255,255,0.04); color: rgba(255,255,255,0.7); }
    .admin-sidebar-item-active { background-color: rgba(255,255,255,0.04); }

    .admin-sidebar-child { color: rgba(255,255,255,0.65); }
    .admin-sidebar-child:hover { background-color: rgba(255,255,255,0.06); color: #ffffff; }
    .admin-sidebar-child.is-active { background-color: rgba(255,255,255,0.12); color: #ffffff; }
  </style>
  <script>
  (function() {
    try {
      var storageKey = 'gw:sidebar:admin:v1';
      var saved = {};
      try { saved = JSON.parse(localStorage.getItem(storageKey) || '{}') || {}; } catch (e) { saved = {}; }
      var groups = document.querySelectorAll('[data-sidebar-nav="admin"] details[data-sidebar-group]');
      groups.forEach(function(d) {
        var name = d.dataset.sidebarGroup;
        var isActive = d.dataset.activeGroup === '1';
        if (saved[name] === 'open') d.setAttribute('open', '');
        else if (saved[name] === 'closed' && !isActive) d.removeAttribute('open');
        d.addEventListener('toggle', function() {
          saved[name] = d.open ? 'open' : 'closed';
          try { localStorage.setItem(storageKey, JSON.stringify(saved)); } catch (e) {}
        });
      });
    } catch (e) {}
  })();
  </script>
  <div class="p-4" style="border-top: 1px solid rgba(255,255,255,0.08);">
    <div class="flex items-center gap-3 px-4 py-3">
      <div class="w-8 h-8 rounded-full bg-primary flex items-center justify-center text-gray-900 font-bold text-xs">
        <?= e(strtoupper(substr($user['name'] ?? 'A', 0, 2))) ?>
      </div>
      <div class="flex-1 min-w-0">
        <p class="text-sm font-medium text-white truncate"><?= e($user['name'] ?? 'Admin') ?></p>
        <p class="text-xs truncate" style="color: rgba(255,255,255,0.55);"><?= e($user['email'] ?? '') ?></p>
      </div>
    </div>
    <a class="w-full mt-2 flex items-center justify-center gap-2 px-4 py-2 text-sm font-medium rounded-lg transition-colors" style="color: #fca5a5; background-color: rgba(220,38,38,0.12);" onmouseover="this.style.backgroundColor='rgba(220,38,38,0.2)'" onmouseout="this.style.backgroundColor='rgba(220,38,38,0.12)'" href="/logout.php">
      <span class="material-icons-outlined text-lg">logout</span>
      Logout
    </a>
  </div>
</aside>
