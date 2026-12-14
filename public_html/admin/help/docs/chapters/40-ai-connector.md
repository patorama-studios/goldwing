# AI Connector (MCP)

## For administrators

### What this is

The AI Connector lets an AI assistant such as Claude (on claude.ai, Claude Desktop or Claude Code) sign in to the website **as a named admin**. It can then look things up in the database, make single-row edits, and read activity and logs, including the email log. Think of it as a very fast, very literal assistant with an admin login. Everything it does is written to the Audit Hub under the name of the person who connected it.

It uses MCP (Model Context Protocol), the standard way AI apps connect to outside systems.

### It is off until you turn it on

Deploying the code changes nothing. It stays off until a webmaster does all four of these:

1. Runs **Migration 059** from the migration runner.
2. Gives someone the **AI Connector** (`mcp_connector`) role from their member profile → Roles. That person also needs 2FA. Every login already uses a second factor (an emailed code, or an authenticator app).
3. Ticks **Enable connector** under Admin → System → **AI Connector**.
4. Optionally, ticks **Allow edits**. Until then the connector is read-only for everyone.

### Connecting Claude

- **claude.ai or Claude Desktop:** Settings → Connectors → Add custom connector. Enter the URL `https://goldwing.org.au/mcp`, click Connect, then sign in on the Goldwing page that opens.
- **Claude Code:** run `claude mcp add --transport http goldwing https://goldwing.org.au/mcp`, then `/mcp` to sign in.

Signing in uses the normal Goldwing login and 2FA, then asks for your password again (step-up). Then it shows a consent page where you can untick **Edit data** or **Read activity and logs** before approving. Only approve if you've just started connecting from your AI app.

### What it can and can't touch

- **Can read:** almost every table (members, orders, events, pages, settings and so on).
- **Can't see:** passwords, 2FA secrets, keys and tokens. They show as `[redacted]`. Sessions and credential tables are blocked entirely.
- **Can edit (when allowed):** one row at a time, by its ID. It previews the change first, and the Audit Hub keeps the full before and after so any change can be undone by hand.
- **Can never edit:**
  - logs, which keeps its own trail honest
  - roles and permissions
  - security, connector and migration settings, so it can't switch itself on, raise its own limits, or open the developer access window
  - encrypted settings
- **Edits skip the site's workflows.** Setting a membership to Active through the connector does *not* send the welcome email or touch Stripe. For anything that should send an email or move money, use the normal admin screen.
- **Members:** it can pull a member's whole record in one go (household, orders, payments, bikes, RSVPs, activity, emails sent). It can also change a member's details like the member screen does. A new email or name is copied to their login, and associates follow a full member's chapter change.
- **Store payments:** it can ask Stripe whether an order was really paid and flag a mismatch, for example "Stripe has the money but the order still says unpaid". It only looks. It never charges, refunds or fixes the order itself.
- **Daily cap:** 500 row edits per person per 24 hours by default. You can change this on the AI Connector page.

### Who's allowed

- **Using it:** admins only. A person needs **both** the `admin` role and the `mcp_connector` role. Giving the AI Connector role to someone who isn't an admin does nothing: they're refused at sign-in, and the AI Connector page flags them as "not an admin". Taking either role away stops their connection on its next call. Only the role actually named `admin` counts; names the site otherwise treats as admin (committee, treasurer and so on) don't. What that role may do is set in the Role Builder, under the "AI Connector (MCP)" section. Untick "AI client can edit data" to make it read-only. Only the `mcp_connector` role's own ticks count; being an admin as well adds nothing.
- **Managing it:** roles with `admin.mcp.manage` (the admin role gets it from Migration 059). This covers the switches, the list of live connections, and **Revoke** / **Revoke all**.

### Where to find it

{{link:/admin/security/mcp.php|Take me to the AI Connector page}}

Admin → System → **AI Connector**. It shows the switches, who holds the role, every live connection (person, client, scopes, last used, expiry) with a Revoke button, and the last 40 AI Connector actions.

### If something looks wrong

- **Untick Enable connector.** Every connection stops on its next call.
- Or **Revoke all**.
- Then open the Audit Hub and search `mcp.` to see exactly what was read or changed. Every write row (`mcp.row_updated`, etc.) holds the full before and after values.

## For developers

<details>
<summary>Technical detail</summary>

### What this covers

A remote MCP server (Streamable HTTP, stateless JSON responses) built into the PHP app, with OAuth 2.1 (authorization code + PKCE S256, Dynamic Client Registration, rotating refresh tokens). The full design and reasoning are in `docs/MCP_CONNECTOR.md` in the repo.

### Endpoints

| URL | File | Notes |
|---|---|---|
| `/mcp` | `public_html/ai-connector/index.php` (rewrite) | POST JSON-RPC. Bearer token required; a 401 carries `WWW-Authenticate: Bearer resource_metadata=…` |
| `/.well-known/oauth-protected-resource` | `ai-connector/well-known.php?type=prm` | RFC 9728 |
| `/.well-known/oauth-authorization-server` | `ai-connector/well-known.php?type=as` | RFC 8414 |
| `/oauth/register` → `ai-connector/oauth/register.php` | | RFC 7591; public clients only; redirect allow-list; 30 per hour; unused clients are swept after a day |
| `/oauth/authorize` → `ai-connector/oauth/authorize.php` | | Full bootstrap (session): login → `require_stepup()` → consent |
| `/oauth/token` → `ai-connector/oauth/token.php` | | `authorization_code` / `refresh_token` |
| `/oauth/revoke` → `ai-connector/oauth/revoke.php` | | RFC 7009 |

The endpoint code lives in `ai-connector/`, not `mcp/`. If `/mcp` were a real directory, Apache's `DirectorySlash` would 301 `POST /mcp` to `/mcp/` before the rewrite runs, and MCP clients drop the body on a 301. The rewrite also copies the `Authorization` header into `HTTP_AUTHORIZATION`, because cPanel's PHP handlers often strip it. `mcp_bearer_token()` also reads `REDIRECT_HTTP_AUTHORIZATION`.

### Services (`app/Services/Mcp/`)

- `McpPolicy`: pure rules. Table classes (blocked / readonly / readwrite), secret-column redaction (`password|secret|token|_encrypted|recovery_code|api_key|totp|fingerprint`), `settings_global` row rules, the read-only SQL guard, the redirect allow-list, and PKCE. Covered by `tests/test_mcp_policy.php`.
- `McpAuthService`: clients, codes, tokens, eligibility (`mcp.enabled`, `is_active`, the `admin` role (raw name, not the site-wide aliases), the `mcp_connector` role, `admin.mcp.connect`, the developer lockout, 2FA). Only SHA-256 hashes are stored. Effective scopes are re-checked **on every request** against the `mcp_connector` role's permissions.
- `McpDataTools`: `list_tables`, `describe_table`, `get_rows`, `query`, `insert_row`, `update_row`, `delete_row`.
- `McpLogTools`: `read_log`, `read_system_log`, `activity_summary`.
- `McpMemberTools`: `get_member` (finds by id, number, email or name, then gathers related tables that exist on the site, through the same redaction) and `update_member` (field allowlist, validation, email uniqueness across members and logins, copies email and name to `users`, associates follow chapter changes; all in one transaction).
- `McpStoreTools`: `check_store_payment`. Uses read-only Stripe `retrieve` calls (session with `payment_intent.latest_charge` expanded, or the PaymentIntent), trying the primary account then the AGM account, and returns a verdict. `McpStoreTools::$stripeReader` can be swapped in tests.
- `McpServer`: JSON-RPC dispatch, the tool list, and per-call logging (`mcp.tool.<name>`).
- `app/mcp_bootstrap.php`: a bootstrap without sessions for the machine endpoints, so no session row is created per API call.

### The `query` tool

`query` runs inside `START TRANSACTION READ ONLY`, is always rolled back, has a 10-second timeout and returns at most 500 rows. The guard refuses the following:

- more than one statement
- write keywords
- MySQL executable comments (`/*! */`)
- `INTO OUTFILE`, `LOAD_FILE`, `SLEEP` and locking reads
- blocked tables, or secret column names
- `SHOW` other than schema questions
- `PROCESSLIST`, `performance_schema` and `mysql.*`
- `information_schema` views beyond the schema ones
- `SELECT *` / `t.*` on tables that have secret columns. Otherwise `UNION`, derived-table column lists or CTE column lists could re-label a secret column and slip past name-based redaction.

### Migration

Migration 059 runs the same SQL as `database/migrations/2026_12_14_mcp_connector.sql`. It creates `mcp_oauth_clients`, `mcp_oauth_codes` and `mcp_oauth_tokens`, creates the `mcp_connector` role (connect / logs / write), and gives `admin` the `admin.mcp.manage` permission. It changes no member data.

### Settings (`settings_global`, category `mcp`)

| Key | Default | |
|---|---|---|
| `mcp.enabled` | false | Master switch |
| `mcp.write_enabled` | false | Edits on or off |
| `mcp.daily_write_limit` | 500 | Rows per person per 24 h; 0 = no limit |
| `mcp.access_token_minutes` | 60 | No UI |
| `mcp.refresh_token_days` | 30 | No UI |

### Tests

- `php tests/test_mcp_policy.php`: no database needed.
- `tests/test_mcp_integration.php`: end to end against a **throwaway** database and a local server. See the file header for how to run it. It refuses to run unless `DB_NAME` contains "test".

### Gotchas

- **`update_member` doesn't call `MemberRepository::update`.** That method resets every directory preference missing from its payload, which is right for the full member form but would wipe preferences on a one-field change. If you add a field to the admin member form, add it to `McpMemberTools::UPDATABLE` too.
- **Never advertise a `.php` address to clients.** The host's bot protection answers any cookieless request for a `*.php` URL with a JavaScript challenge (HTTP 409 and a `humans_…` cookie). Claude's servers can't pass that, which shows up in Claude as "Couldn't register with … sign-in service". So `/mcp`, `/.well-known/*` and `/oauth/*` are extensionless rewrites in `public_html/.htaccess`, and `tests/test_mcp_integration.php` checks that the metadata never lists a `.php` endpoint.
- **Two clocks.** `activity_log` and most tables are stamped by MySQL `NOW()`, but the connector's own token tables use PHP time. The write cap and relative log filters (`24h`) use the database clock. `whoami` shows both clocks.
- **A replayed refresh token revokes the whole connection** (`mcp.refresh_reuse_detected`). A client that retries a refresh after a network error will have to sign in again.
- **Step-up does not replay POSTs** (see Chapter 06), so saving the AI Connector page right after a step-up prompt needs a second click.
- New tables are **read/write by default** unless their name starts with `mcp_` or they're added to a list in `McpPolicy`. When adding a credential or log table, add it to `BLOCKED_TABLES` or `LOG_TABLES`.

</details>

## Related chapters

- [06 — 2FA, step-up & trusted devices](view.php?slug=06-2fa-stepup)
- [07 — Roles & permissions](view.php?slug=07-roles-permissions)
- [08 — Activity & audit log](view.php?slug=08-activity-audit)
- [D — Handover & emergency runbook](view.php?slug=D-handover-runbook)
