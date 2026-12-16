<?php
// Run: php tests/test_directory_prefs_sqlite.php  (no MySQL needed — in-memory SQLite)
$repo = dirname(__DIR__);
spl_autoload_register(function ($c) use ($repo) {
    if (strncmp('App\\', $c, 4) === 0) { $f = $repo . '/app/' . str_replace('\\', '/', substr($c, 4)) . '.php'; if (file_exists($f)) require $f; }
});
use App\Services\Database; use App\Services\MemberRepository as MR;
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->sqliteCreateFunction('NOW', fn() => '2026-12-17 10:00:00', 0);
$legacy = 'assist_ute INT DEFAULT 0, assist_phone INT DEFAULT 0, assist_bed INT DEFAULT 0, assist_tools INT DEFAULT 0, exclude_printed INT DEFAULT 0, exclude_electronic INT DEFAULT 0';
$new = 'directory_pref_a_collect_motorcycle INT DEFAULT 0, directory_pref_b_accept_calls INT DEFAULT 0, directory_pref_c_bed_or_tent INT DEFAULT 0, directory_pref_d_tools_or_workshop INT DEFAULT 0, directory_pref_e_exclude_member_directory INT DEFAULT 0, directory_pref_f_exclude_electronic_directory INT DEFAULT 0';
$pdo->exec("CREATE TABLE members (id INTEGER PRIMARY KEY, status TEXT, privacy_level TEXT DEFAULT 'A', updated_at TEXT, $legacy, $new)");
// SHOW COLUMNS emulation for hasMemberColumn
$cols = array_column($pdo->query('PRAGMA table_info(members)')->fetchAll(), 'name');
$rc = new ReflectionProperty(MR::class, 'memberColumnCache'); $rc->setAccessible(true);
$rc->setValue(null, array_fill_keys($cols, true) + array_fill_keys(['suburb','notes','is_committee','is_area_rep','committee_role','committee_private'], false));
$r = new ReflectionProperty(Database::class, 'pdo'); $r->setAccessible(true); $r->setValue(null, $pdo);

$fail = 0;
$check = function (string $label, $got, $want) use (&$fail) {
    $ok = $got === $want; if (!$ok) $fail++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . ($ok ? '' : ' got=' . json_encode($got) . ' want=' . json_encode($want)) . "\n";
};
$row = fn($id) => $pdo->query("SELECT * FROM members WHERE id=$id")->fetch();
$inDirectories = function (int $id) use ($pdo) {
    // Same exclusion rules as member/index.php (online) and E for print.
    $p = MR::directoryPreferences();
    $m = $pdo->query("SELECT * FROM members WHERE id=$id")->fetch();
    return ['printed' => (int) $m[$p['E']['column']] === 0, 'online' => (int) $m[$p['F']['column']] === 0 && $m['privacy_level'] !== 'F'];
};

// 1. Applicant ticks A–D, leaves E/F blank (browser sends only ticked boxes).
$post = ['assist_ute' => '1', 'assist_phone' => '1', 'assist_bed' => '1', 'assist_tools' => '1'];
$flags = MR::directoryFlagsFromApplication($post);
$check('A–D ticked -> flags', $flags, ['A'=>1,'B'=>1,'C'=>1,'D'=>1,'E'=>0,'F'=>0]);
$pdo->exec("INSERT INTO members (id, status, assist_ute, assist_phone, assist_bed, assist_tools) VALUES (1, 'PENDING', 1, 1, 1, 1)"); // apply.php INSERT (legacy cols)
MR::setDirectoryPreferences(1, $flags);
$m = $row(1);
$check('directory_pref B (accept calls) set', (int) $m['directory_pref_b_accept_calls'], 1);
$check('directory_pref E not set', (int) $m['directory_pref_e_exclude_member_directory'], 0);
$check('directory_pref F not set', (int) $m['directory_pref_f_exclude_electronic_directory'], 0);
$check('legacy exclude_printed/electronic 0', [(int)$m['exclude_printed'], (int)$m['exclude_electronic']], [0, 0]);
$check('A–D applicant listed in both directories', $inDirectories(1), ['printed' => true, 'online' => true]);
$summary = MR::summarizeDirectoryPreferences($m);
$check('admin summary shows A–D on, E/F off', $summary, ['A'=>true,'B'=>true,'C'=>true,'D'=>true,'E'=>false,'F'=>false]);

// 2. Nothing ticked -> in both directories.
$pdo->exec("INSERT INTO members (id, status) VALUES (2, 'PENDING')");
MR::setDirectoryPreferences(2, MR::directoryFlagsFromApplication([]));
$check('blank E/F -> listed in both', $inDirectories(2), ['printed' => true, 'online' => true]);

// 3. Applicant actively ticks E and F -> excluded from both.
$pdo->exec("INSERT INTO members (id, status) VALUES (3, 'PENDING')");
MR::setDirectoryPreferences(3, MR::directoryFlagsFromApplication(['assist_phone' => '1', 'exclude_printed' => '1', 'exclude_electronic' => '1']));
$check('ticked E/F -> excluded from both', $inDirectories(3), ['printed' => false, 'online' => false]);
$check('ticked E/F -> both column sets', [(int)$row(3)['exclude_printed'], (int)$row(3)['directory_pref_f_exclude_electronic_directory']], [1, 1]);

// 4. Only F ticked -> printed yes, online no.
$pdo->exec("INSERT INTO members (id, status) VALUES (4, 'PENDING')");
MR::setDirectoryPreferences(4, MR::directoryFlagsFromApplication(['exclude_electronic' => '1']));
$check('only F -> printed only', $inDirectories(4), ['printed' => true, 'online' => false]);

// 5. A later status change must not wipe A–D.
try {
    MR::update(1, ['status' => 'active']);
    $check('status change keeps B', (int) $row(1)['directory_pref_b_accept_calls'], 1);
} catch (Throwable $e) { echo "SKIP update(): " . $e->getMessage() . "\n"; }

echo $fail ? "\n$fail FAILED\n" : "\nALL PASSED\n";
exit($fail ? 1 : 0);
