# Feature requests

## For administrators

### What this is

A simple way for admins to say "I'd like the website to do X". Each request is saved with who asked and when. It is recorded in the Audit Hub, and the webmaster gets an email so they can pick it up. Members are never emailed and can't see the requests.

### Sending a request

There are two ways:

- **In the admin area:** go to **Admin → System → Feature Requests**, write a short title and the details (what it should do, who would use it, where on the site), and click **Send request**.
- **Through Claude (AI Connector):** if you've connected Claude, just tell it what you'd like, for example "suggest a feature: export a chapter's members to Excel". Claude agrees the wording with you, then sends it with the `suggest_feature` tool. It works even when the connector's **Allow edits** switch is off.

Either way the request is listed on the Feature Requests page with its status: New, Planned, In progress, Done or Declined. The webmaster's reply shows there too.

### How the webmaster is told

- **Email:** each new request is emailed to the one address set under **Who gets told about new requests** on the Feature Requests page. Changing that address asks for your password again (step-up). The email's wording is under **Settings → Notifications** ("Admin: feature request"), where it can also be switched off.
- **Menu count:** the **Feature Requests** item in the admin menu shows how many requests are still **New**. Only people who can manage requests see the count.
- **Claude:** the webmaster can ask Claude "what feature requests are open?" (`list_feature_requests`) and mark them planned, in progress or done (`update_feature_request`).

If no address is set, requests are still saved and counted. They just aren't emailed.

### Who's allowed

- **Send requests and see the list:** `admin.feature_requests.submit`. Migration 060 gives it to the **admin** role only.
- **Change status, reply, and set the email address:** `admin.feature_requests.manage`. Also given to the admin role only.

Both are in the Role Builder under "Feature requests". Through the AI Connector, the person also has to be an admin, because the connector itself is admin-only.

### Limits

- Title: 3–200 characters. Details: 10–5000 characters.
- 20 requests per person per 24 hours.

{{link:/admin/feature-requests/|Take me to Feature Requests}}

## For developers

<details>
<summary>How it's built</summary>

### Files

- `app/Services/FeatureRequestService.php`: submit (validation, daily limit, audit, notify), list, counts, update, notify.
- `public_html/admin/feature-requests/index.php`: the page (form, notify address, list, status and reply).
- `app/Services/Mcp/McpFeatureTools.php`: the `suggest_feature`, `list_feature_requests` and `update_feature_request` tools, registered in `McpServer`. These tools have no scope and don't depend on `mcp.write_enabled`. They check the **person's own** `admin.feature_requests.*` permissions rather than the `mcp_connector` role's.
- `database/migrations/2026_12_15_feature_requests.sql`, applied as Migration 060 in `admin/run-migration.php`.
- Notification catalog entry `admin_feature_request` in `NotificationService::definitions()`.
- Test: `tests/test_feature_requests.php`, run against a throwaway database.

### Table `feature_requests`

| Column | |
|---|---|
| `user_id` | Who asked (FK `users`, `ON DELETE SET NULL`). The name and email are also stored, so history survives a deleted login. |
| `title`, `details` | As typed. |
| `source` | `admin` (admin area) or `mcp` (AI Connector) |
| `status` | `new`, `planned`, `in_progress`, `done`, `declined` |
| `response` | Webmaster's reply, shown on the page |
| `notified_at` | When the email went out; NULL if it didn't |
| `status_changed_by`, `status_changed_at` | |

### Audit trail (`activity_log`, visible in the Audit Hub)

| Action | When |
|---|---|
| `feature_request.submitted` | Request saved. `target_type` is `feature_request`. |
| `feature_request.notified` / `feature_request.notify_failed` / `feature_request.notify_skipped` | Email outcome |
| `feature_request.updated` | Status or reply changed (with before and after) |
| `feature_request.notify_address_changed` | Email address changed (with before and after) |
| `mcp.tool.suggest_feature` and so on | Every connector call, as usual |

### Email

`FeatureRequestService::notify()` calls `NotificationService::dispatch('admin_feature_request', …, ['recipients' => [address], 'visibility' => 'admin'])`. The exact-recipient override means the catalog's recipient settings, and any member address, can never be added. What the admin typed is HTML-escaped before it goes into the template. The catalog's on/off switch and the global notifications switch are respected.

### Settings

| Key | Default | |
|---|---|---|
| `feature_requests.notify_email` | empty | One address. Empty means nobody is emailed. |

### Gotchas

- `app/mcp_bootstrap.php` now defines `e()`, because `EmailService` uses it. Without it, any email sent from a connector call failed with "undefined function e()".
- Saving the email address right after a step-up prompt needs a second click, because step-up doesn't replay POSTs (see Chapter 06).

</details>

## Related chapters

- [40 — AI Connector (MCP)](view.php?slug=40-ai-connector)
- [22 — Notifications & email](view.php?slug=22-notifications-email)
- [07 — Roles & permissions](view.php?slug=07-roles-permissions)
- [08 — Activity & audit](view.php?slug=08-activity-audit)
