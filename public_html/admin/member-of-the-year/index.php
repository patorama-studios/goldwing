<?php
// Member of the Year nominations are confidential: they are emailed only to
// the recipient set in Admin → Settings → Notifications and are not viewable
// anywhere in the admin. This old URL just points to that setting.
require_once __DIR__ . '/../../../app/bootstrap.php';

header('Location: /admin/settings/index.php?section=notifications#moty-recipient', true, 302);
exit;
