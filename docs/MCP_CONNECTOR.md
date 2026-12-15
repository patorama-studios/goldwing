# Goldwing AI Connector (MCP): plan and setup

An MCP server built into goldwing.org.au. With it, an AI client (Claude on
claude.ai, Claude Desktop or Claude Code) can sign in as a named admin, read and
edit the database, and read activity and logs. Every call is recorded.

**It ships switched off.** Deploying the code changes nothing on the live site.
The connector does nothing until a webmaster runs Migration 059, gives a person
the role, and turns it on under Admin → System → AI Connector.

---

## 1. Role and permissions

A new role, **`mcp_connector`** ("AI Connector"), created by Migration 059.
To sign a connector in, a person must hold **both**:

* the **`admin`** role. It must be the role actually named `admin`. Names the
  site otherwise treats as admin (committee, treasurer, membership_admin,
  "super admin" and so on) don't count. A non-admin given the AI Connector
  role is refused.
* the **`mcp_connector`** role. Holding `admin` alone is not enough, so no
  existing admin gets MCP access by accident.

| Permission key | What it allows | `mcp_connector` | `admin` |
|---|---|:-:|:-:|
| `admin.mcp.connect` | Sign an AI client in, and read data (`db:read` scope) | ✔ | |
| `admin.mcp.logs`    | Read activity, audit and email/SMS/system logs (`logs:read` scope) | ✔ | |
| `admin.mcp.write`   | Insert, update and delete rows (`db:write` scope) | ✔ | |
| `admin.mcp.manage`  | Admin → System → AI Connector: on/off switches, list and revoke connections | | ✔ |

* The permissions sit in the Role Builder like any other, under the
  "AI Connector (MCP)" section. To make a read-only connector role, untick
  `admin.mcp.write`.
  Only the `mcp_connector` role's own ticks count, so being an admin as
  well grants the connector nothing extra.
* What a token can do is decided **on every request**. It is the scopes
  approved at sign-in, narrowed by the permissions the person holds *now*. If
  either role is taken away, the account is disabled, or the developer access
  window closes, the very next call fails.
* Two site-wide switches (category `mcp` in Settings) sit above all of this:
  `mcp.enabled` (off by default) and `mcp.write_enabled` (off by default).
  Until write is turned on, the connector is read-only for everyone.

## 2. How it signs in

It uses standard **OAuth 2.1 with PKCE**, the sign-in flow claude.ai and Claude
Code use for remote MCP servers. No password or API key is ever pasted into
the AI client.

1. In Claude, add a custom connector with the URL `https://goldwing.org.au/mcp`.
2. Claude discovers the sign-in endpoints from
   `/.well-known/oauth-protected-resource` and
   `/.well-known/oauth-authorization-server`, then registers itself
   (Dynamic Client Registration).
3. Claude opens `https://goldwing.org.au/ai-connector/oauth/authorize.php` in your browser.
   * You sign in with the **normal Goldwing login, including 2FA**.
   * You pass **step-up** (re-enter your password or 2FA code) even if you
     were already signed in.
   * The account must hold `mcp_connector`, the connector must be enabled,
     and the account needs a second factor. Every Goldwing login already
     has one: an emailed code, or an authenticator app.
   * A consent screen names the client and the scopes. You can untick
     "edit data" or "read logs" before approving.
4. The site returns a one-time code (60 s, single use, PKCE S256 required).
   Claude swaps it for:
   * an **access token** (1 hour), and
   * a **refresh token** (30 days, rotated on every use; reusing an old one
     revokes the whole connection).

Hardening:

* Tokens are 256-bit random values. Only their SHA-256 hashes are stored, so a
  database dump does not leak usable tokens.
* Redirect URIs must be on an allow-list: `https://claude.ai/api/mcp/auth_callback`,
  `https://claude.com/api/mcp/auth_callback`, and `http://localhost` or
  `http://127.0.0.1` on any port (for Claude Code and Desktop). Others are
  refused at registration and again at authorize.
* Tokens are bound to the resource `https://<site>/mcp` (RFC 8707). The
  endpoint uses no cookies or sessions, so there is nothing to CSRF.
* Admin → System → AI Connector lists every live connection (person, client,
  scopes, last used, expiry). Each one has **Revoke**, and there is a
  **Revoke all** button. Turning `mcp.enabled` off stops every connection
  at once.
* Sign-ins, refresh-token reuse and revocations are written to `activity_log`
  (`mcp.authorized`, `mcp.refresh_reuse_detected`, `mcp.revoked`) and show
  in the Audit Hub.

## 3. Database tables

Access is worked out from the live schema (`INFORMATION_SCHEMA`), so new
tables are covered automatically. Each table falls into one of three classes.

### Blocked (no read, no write)
Credentials, sessions and the connector's own tokens:

`sessions`, `user_2fa`, `password_resets`, `stepup_tokens`, `email_otp_codes`,
`email_otp_trust`, `trusted_devices`, `membership_migration_tokens`,
`ai_provider_keys`, `settings_payments` (encrypted Stripe keys),
`mcp_oauth_clients`, `mcp_oauth_codes`, `mcp_oauth_tokens`.

### Read-only
* **Logs.** The connector must not be able to cover its own tracks:
  `activity_log`, `audit_log`, `audit_logs`, `email_log`, `sms_log`,
  `login_attempts`, `user_logins`, `webhook_events`, `stripe_errors`,
  `page_views`, `downloads_log`, `store_order_events`, `file_integrity_baseline`,
  `wings_sends`, `wings_send_recipients`, `tour_test_runs`, `ai_usage_monthly`.
* **Access control.** Roles stay with the admin UI, which has step-up:
  `roles`, `user_roles`, `role_permissions`, `page_role_access`,
  `user_security_overrides`, `security_settings`.

### Read and write: everything else
This covers members, memberships and periods, users, orders and payments,
store, events and calendar, AGM, pages, navigation, notices, chapters,
committee, awards, Wings issues, media, applications, settings, and more.

### Rules within readable and writable tables
* **Redacted columns.** Any column whose name contains `password`, `secret`,
  `token`, `_encrypted`, `recovery_code`, `api_key`, `totp` or
  `fingerprint` is shown as `[redacted]` and cannot be written.
  `users.password_hash` is one example.
* **`settings_global`.** Rows in the `security`, `mcp` and `migrations`
  categories are read-only. Encrypted values (SMTP password, Stripe keys) are
  redacted. This stops the connector from turning itself on, raising its own
  limits, or extending the developer access window.
* **Writes are single-row, by primary key.** `insert_row`,
  `update_row` and `delete_row` each run in a transaction and change exactly
  one row. Every write tool supports `dry_run` to preview the change.
  `delete_row` also needs `confirm: true`.
* **The full before and after row of every write goes to `activity_log`**
  (`mcp.row_inserted`, `mcp.row_updated`, `mcp.row_deleted`). You can see who
  changed what in the Audit Hub, and a deleted row can be put back by hand.
* **A daily write cap** (default 500 rows per person in any 24 hours, set by
  `mcp.daily_write_limit`). It is measured on the database clock, because
  `activity_log` is stamped by MySQL `NOW()`.
* **Raw SQL is read-only.** The `query` tool runs inside
  `START TRANSACTION READ ONLY` and is always rolled back. It accepts one
  statement only (SELECT, SHOW, DESCRIBE, EXPLAIN or WITH), has a 10-second
  timeout, and returns at most 500 rows. Statements that name a blocked table
  or a redacted column, or use `INTO OUTFILE`, `LOAD_FILE`, `SLEEP` or
  `BENCHMARK`, are refused.
* **Out of scope by design.** The connector cannot change table structure
  (no DDL), send email or SMS, charge or refund through Stripe, run code, or
  touch files.

> ⚠️ **Rows are written directly.** For example, setting a membership to
> `active` with `update_row` does **not** send the welcome email, create a
> Stripe invoice, or run any other step the admin screens would. The tool
> descriptions tell the AI this, and that it should prefer the admin screens
> when a workflow matters.

## 4. Logs and activity

| Tool | Source |
|---|---|
| `read_log` with `log` = `email` | `email_log`: recipient, subject, sent or failed, time; body on request |
| `sms` | `sms_log` |
| `activity` | `activity_log`: admin, member and system actions, including every MCP call |
| `audit` | Unified Audit Hub feed (`activity_log` + `audit_log` + `audit_logs`) |
| `settings_audit` | `audit_log`: settings changes with before and after |
| `logins` / `login_attempts` | `user_logins`, `login_attempts` |
| `webhooks` / `stripe_errors` | `webhook_events`, `stripe_errors` |
| `page_views` / `downloads` | `page_views`, `downloads_log` |
| `store_order_events` | `store_order_events` |
| `wings_sends` | `wings_sends` |
| `mcp` | MCP activity only (`activity_log` rows with an `mcp.*` action) |
| `read_system_log` | Tail of the PHP error log (`app/storage/logs/system.log`), with an optional text filter |
| `activity_summary` | Per-source counts for today and the last 7 days, plus recent sign-ins |

All of them accept `since`, `until`, `search`, `limit` (max 200) and `offset`.
Relative times (`24h`, `7d`) are measured on the database clock, which is
what most log rows are stamped with. `whoami` shows both the site and
database time.

Every tool call, reads included, is logged as `mcp.tool.<name>` in
`activity_log` with the person, client and a summary of the arguments.

## 5. Tool list

| Tool | Scope |
|---|---|
| `whoami` | any |
| `get_member`, `check_store_payment` | `db:read` |
| `list_tables`, `describe_table`, `get_rows`, `query` | `db:read` |
| `update_member` | `db:write` |
| `insert_row`, `update_row`, `delete_row` | `db:write` |
| `read_log`, `read_system_log`, `activity_summary` | `logs:read` |
| `suggest_feature`, `list_feature_requests`, `update_feature_request` | any. These check the person's own `admin.feature_requests.*` permissions instead; see System Docs chapter 41. |

### 5a. Members and store payments

These three cover everyday admin questions without making the AI piece
records together from raw tables.

**`get_member`: a member's full record in one call.** Look up by
`member_id`, member number (`1234` or `1234.1`), email (any case) or part of
a name. If several match, it returns the candidates. It returns:

* the member row
* the linked login with its roles and 2FA status
* the household: the full member, or the associates
* the chapter
* the newest 25 rows (and the total) of each related table that exists:
  membership periods, memberships, orders, store orders, payments, refunds,
  bikes, vehicles, event RSVPs, calendar tickets and orders, AGM
  registrations, profile change requests and updates, chapter change
  requests, applications, life-member records
* activity about the member
* emails sent to their address (bodies on request)

The usual redaction applies. Member of the Year nominations are left out
on purpose because they are confidential.

**`update_member`: change a member's details safely.** It follows what the
admin member screen does:

* Only member fields can be changed: name, contact details, address, chapter,
  membership type and status, member type, Wings preference, privacy,
  notes, committee flags, `do_not_renew` and the directory preferences.
  Anything else is refused, with a pointer to `update_row`.
* Values are checked. Status must be PENDING, ACTIVE, LAPSED or INACTIVE.
  Email must be valid and must not belong to another member or another
  login. Date of birth must be `YYYY-MM-DD`. Chapter and membership type
  must exist.
* `suburb` and `postcode` are accepted as aliases.
* A changed email or name is copied to the member's login (`users`).
* When a full member's chapter changes, their associates move with them.
  Pass `sync_household_chapter: false` to skip this.
* Only the fields you name are touched. (The site's
  `MemberRepository::update` resets directory preferences that aren't in
  the form; this tool doesn't call it.)
* `dry_run` shows the before and after. Each changed row (member, login,
  associate) is logged as `mcp.row_updated` against the member and counts
  towards the daily cap.
* Like the other writes, it sends no emails and doesn't recalculate
  memberships.

**`check_store_payment`: has this order really been paid?**

* Finds a store order (`store_orders`), or a site order (`orders`) where
  that table exists, by order number, id, or Stripe id (`cs_…` / `pi_…`).
* Asks Stripe for the Checkout Session and PaymentIntent, including the
  latest charge. These are **retrieve calls only**: nothing is charged,
  refunded or changed. It tries the main account, then the AGM account.
* Compares Stripe with the order's `payment_status` / `paid_at`, and shows
  the site's own `payments`, `store_refunds` and `store_order_events` rows.
* Returns a verdict:
  * `paid`
  * `not_paid`
  * `mismatch_paid_in_stripe_not_in_database`: usually a missed webhook
  * `mismatch_paid_in_database_not_in_stripe`
  * `mismatch_refunded_in_stripe`
  * `amount_differs`
  * `stripe_not_found`
  * `paid_in_database_only`: no Stripe ids, or no key configured
* `list_unpaid: true` lists recent orders that aren't marked paid
  (`days`, default 30). Adding `check_stripe: true` also asks Stripe about
  the newest 10.
* It never fixes anything itself. Fixing a mismatch is a separate,
  deliberate `update_row` (or the admin order screen, which runs the
  site's workflows).

## 6. Files

```
app/mcp_bootstrap.php                 lightweight bootstrap (no session) for the MCP + token endpoints
app/Services/Mcp/McpPolicy.php        table/column access rules + read-only SQL guard (pure)
app/Services/Mcp/McpAuthService.php   OAuth clients, codes, tokens, PKCE, redirect allow-list
app/Services/Mcp/McpDataTools.php     list/describe/get/query/insert/update/delete
app/Services/Mcp/McpLogTools.php      read_log, read_system_log, activity_summary
app/Services/Mcp/McpMemberTools.php   get_member, update_member
app/Services/Mcp/McpStoreTools.php    check_store_payment (Stripe retrieve calls only)
app/Services/Mcp/McpServer.php        JSON-RPC 2.0 / MCP Streamable HTTP dispatcher
public_html/ai-connector/index.php    the MCP endpoint (POST JSON-RPC), served at /mcp by a rewrite
public_html/ai-connector/well-known.php  RFC 9728 + RFC 8414 metadata (/.well-known/* rewrites)
public_html/ai-connector/oauth/*.php  register, authorize (uses the normal login + step-up), token, revoke
public_html/.htaccess                 /mcp and /.well-known rewrites (+ Authorization header passthrough)
public_html/admin/help/docs/chapters/40-ai-connector.md  System Docs chapter
public_html/admin/security/mcp.php    admin page: switches, connections, revoke, recent MCP activity
database/migrations/2026_12_14_mcp_connector.sql   + Migration 059 in admin/run-migration.php
tests/test_mcp_policy.php             pure checks (no DB)
tests/test_mcp_integration.php        end-to-end against a throwaway local MariaDB
```

## 7. How it was tested

* `tests/test_mcp_policy.php`: 101 pure checks covering table classes,
  redaction, settings rules, scopes, the SQL guard (UNION, CTE, executable
  comments, processlist and so on), redirect allow-list and PKCE.
* `tests/test_mcp_integration.php`: 124 end-to-end checks against a throwaway
  MariaDB. The first 88 ran under both `php -S` and **Apache with the real
  `.htaccess`**. The member and store-payment checks ran under `php -S`; they
  added no routes. Stripe verdicts are tested with faked Stripe answers, so
  no network calls are made and nothing is charged.
  It covers discovery, 401 behaviour, registration, authorize error handling,
  code exchange (wrong verifier, replay, wrong redirect), every tool, every
  write rule, the daily cap, switches and permissions applying on the next
  call, refresh rotation and reuse detection, revocation, the kill switch,
  role removal, account disable, and the developer lockout.
* A Playwright run of the real browser flow: authorize → login (with 2FA) →
  return to authorize → step-up → consent (unticking "Edit data") → redirect
  with code and state → token exchange. The token carried only the approved
  scopes.
* The admin page was checked the same way: switches, revoke, and the
  activity list.

## 8. Going live (only with the owner's go-ahead)

1. Merge the PR and deploy as usual.
2. Run **Admin → run-migration.php** to apply Migration 059. It creates the
   three `mcp_oauth_*` tables and the `mcp_connector` role, and adds
   `admin.mcp.manage` to `admin`. It changes no member data.
3. Give your own account the **AI Connector** role (member profile → Roles).
   Your account must also hold the **admin** role.
4. Admin → System → AI Connector: turn on **Enable connector**. Leave
   **Allow edits** off until you have tried it read-only.
5. In Claude → Settings → Connectors → Add custom connector, enter
   `https://goldwing.org.au/mcp`, then sign in and approve.
   For Claude Code, run `claude mcp add --transport http goldwing https://goldwing.org.au/mcp`
   followed by `/mcp` to sign in.
