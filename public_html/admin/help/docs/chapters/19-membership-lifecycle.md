# Membership lifecycle

## For administrators

### What this is

The **membership lifecycle** is the journey someone takes from first hearing about us to being a member for years. It runs: **someone applies → an admin reviews → it's approved (or rejected) → they pay → they're an active member → reminders go out near expiry → they renew (or lapse) → if they lapse, they can rejoin any time**.

Life members are a special case — once approved, they're members forever. No expiry, no renewal reminders, ever.

You'll wear your "membership secretary" hat for most of this. Day-to-day it's checking the applications queue, approving the new ones, and following up on the renewals that didn't go through.

### The lifecycle in plain English

1. **Application** — someone fills out the form on the website (Full, Associate, or Life).
2. **Review** — an admin opens the application, checks the details, approves or rejects.
3. **Approval** — an admin assigns a member number in the approval dialog, the system creates their member record, and emails them a password-reset link so they can set up their login. A membership "period" is created with an end date of 31 July (our membership year runs Aug–Jul).
4. **Payment** — if they paid by card during the application, they're already active. If they chose bank transfer, the period stays "pending payment" until the treasurer marks the payment received.
5. **Active** — they can log in, see member-only content, book rides, buy from the store.
6. **Renewal reminders** — 60 days before their expiry, an automatic email goes out with a link to renew from their member billing page. If they don't pay, a second reminder goes out at 30 days. (The reminder only sends the email; the renewal period and Stripe checkout are created when the member actually renews, not before.)
7. **Renew or expire** — within 60 days of expiry (or once lapsed) members see a prominent red **Renew now** call-to-action on their dashboard and billing page. Clicking it opens a renewal lightbox where they pick a term — the list comes from the admin-defined renewal periods (ships with 1 Year and 3 Years, but admins can add/remove/rename any of them at `/admin/settings/index.php?section=membership_pricing`) — optionally bundle their partner's renewal (Full members can renew their Associate and vice-versa), confirm their details are current, and pay by card (Stripe) or bank transfer.
8. **Grace period (2 months)** — if expiry passes without a renewal the member's status badge immediately shows **Lapsed** and an amber warning banner appears at the top of every member-area page. However member features stay fully accessible during this 2-month window. The banner shows the exact date access will lock if they don't renew.
9. **Locked out** — once the 2-month grace window closes, member-only features (calendar, Wings, directory, etc.) lock behind a blur overlay. They can still log in, view their dashboard, and update their billing/profile details. No features are restored until a renewal payment clears.
10. **Cancellation request** — members can choose **Cancel my membership** from the renewal lightbox. This is a "do not renew" intent, not a hard cancellation: they keep access until their current paid period ends, the committee gets notified, and the member's record is flagged so staff can follow up. Withdrawable at any time.
11. **Life members** — never expire, never get reminders, never lapse.
9. **Cancellation request** — members can choose **Cancel my membership** from the renewal lightbox. This is a "do not renew" intent, not a hard cancellation: they keep access until their current paid period ends, the committee gets notified, and the member's record is flagged so staff can follow up. Withdrawable at any time.
10. **Life members** — never expire, never get reminders, never lapse.

### What you can do at each stage

- **Application stage** — approve, reject (with a reason), or just view the details (vehicles, chapter request, magazine preference, associate sub-application).
- **Active stage** — view the member's profile, change their chapter, send them a manual payment link if they need one, edit details.
- **Renewal stage** — issue a Stripe checkout link manually if the automatic reminder didn't work for them.
- **Grace period stage** — the amber banner tells you when access will lock. Encourage them to renew while features are still accessible. To see everyone in this stage at once, use the **Past expiry (grace)** card on Admin → Members (or the **Past expiry (in grace period)** option in the Expiring filter) — it lists members whose end date has passed but who haven't been flipped to lapsed yet, i.e. exactly the people to chase for a renewal.
- **Locked-out stage** — encourage them to rejoin; once they pay they're active again.
- **Life members** — same as active, but no renewal admin needed.

### Who's allowed

- **Admin** can do everything — view, approve, reject, send payment links, edit members.
- **Committee Member** can approve and reject applications (this is the body that formally accepts new members).
- **Treasurer** can mark bank-transfer payments as received.
- **Read-only roles** can view but not act.

If you can't see the buttons you expect, ask the site admin to check your role in Admin → Settings → Accounts & Roles.

### Where to find it in admin

- **New applications** — Admin → Applications (the queue defaults to "Pending").
- **Existing members** (active, lapsed, anyone) — Admin → Members.
- **Cron jobs** — these run on their own. You don't have to push any buttons. They send renewal reminders and flip expired members to lapsed status overnight.

### How to approve an application (step by step)

![The Applications queue (empty here — when a new application lands it shows as a row with Approve / Reject buttons)](images/19-applications.jpg)

{{tour:admin-approve-application}}

1. Go to **Admin → Applications**. New ones show in the **Pending** tab.
2. Click the applicant's name to open the full application. You'll see their address, vehicles, requested chapter, magazine preference, and any associate (e.g. spouse) sub-application.
3. Check the basics:
   - Email looks right (we'll send their password-reset link here)
   - Chapter request matches where they actually ride
   - Vehicles are filled in
4. Click **Approve**.
5. The system does the rest: creates the member record, allocates a member number, creates a membership period ending 31 July, and emails them a password-reset link. If they paid by card during the application, they're immediately active. If they chose bank transfer, the treasurer marks the payment when it lands.
6. Their status changes to **Approved** in the applications list, and they show up in **Admin → Members**.

**Setting an applicant to Active is the same as approving them.** If you open a member whose application is still waiting and change their status to **Active** (status button, the inline dropdown on the members list, the profile form, or a bulk status change), the system runs the full approval above using the Member ID already on their record — same membership period, same dates, same emails. If they've paid they become Active straight away; if not, they stay Pending and are sent the payment instructions, exactly as if you'd clicked Approve. If no Member ID has been assigned yet you'll get an error asking you to set one first.

New applications also appear in the **Notification Hub**, but you can't approve them there. Its button says **Approve in Applications** and takes you to this page, because only this page asks for the Member ID and sends a bank-transfer applicant the email with the bank details.

To **reject**: click Reject, type a short reason (the applicant sees this), submit. The application is marked rejected and the placeholder member record stays in "pending" so a future re-application with the same email isn't blocked.

### How to handle an overdue renewal

A member's expiry has passed and they're now **lapsed**. What you do depends on the cause:

1. **Open Admin → Members**, find the member, click into their profile.
2. Check the **Periods** section — is there a "pending payment" period? That means a renewal was started (the member began checkout, or an admin created a manual order) but the payment never cleared.
3. Check the **Notifications log** — did the reminder emails actually go out 60 and 30 days before expiry?
4. If reminders went out and they ignored them: send a personal email (a real one, not the templated kind) asking if they want to renew. Include a fresh Stripe link (see below).
5. If reminders never went out (e.g. SMTP was down on the day): apologise, send a manual link, and consider extending their expiry as a goodwill gesture if you can.
6. If they don't want to renew: leave them as lapsed. They can come back any time.

### How to issue a manual renewal payment link

When the automatic reminder didn't reach the member, or you just want to send a personal "time to renew" message:

1. **Admin → Members** → click the member → **Renewals** or **Payment** section.
2. Click **Send renewal link** (or **Create checkout session**).
3. The system builds a Stripe checkout link tied to their member type (Full, Associate) and 1-year renewal price.
4. You can either email it directly from this page or copy the link and paste it into your own email / SMS.
5. When they pay, Stripe tells us about it (via webhook), their period flips to active, and the member status goes back to active.

### How members renew themselves

{{tour:member-pay-fees}}

In addition to the 60/30-day reminder emails, members can renew on demand from inside the member area. There's nothing they have to remember and no menu to find — the prompt appears for them automatically:

- A high-contrast red **Renew now** button **auto-appears** on the member's dashboard and on **Billing & Payments** as soon as their period is within 60 days of expiry (or already lapsed). Life members never see it. Members outside the 60-day window don't see it either — only members who actually need to act. Nothing pops up on its own; the button is a visible CTA, not a modal that opens itself.
- Clicking it opens the **renewal lightbox** — a focused, full-screen modal that handles the whole renewal in one place. Inside the lightbox they:
  1. Pick a **term** — the options come straight from the admin-defined renewal periods (ships with 1 Year and 3 Years; add/rename/remove them under Settings → Membership pricing). Each option shows the price for their member type and magazine preference; greyed-out options mean that term has no AUD amount set in the pricing matrix. Whatever length a period is set to is exactly how far the renewal date advances — a 3-year renewal always moves the date three whole years on, even if the member had already lapsed. One refinement (Aug 2026): a member who renews within the **renewal grace window** after the 31 July year end (default 3 months, so through 31 October — configurable in Settings → Membership pricing) is renewing the year that *just started*, so a 1-year renewal paid in early August ends at the **next** 31 July, not a year beyond it. Only renewals *after* the window run their full term from the coming year end.
  2. Optionally tick **"Also renew my partner"** — visible only when the member has a linked partner (Full ↔ Associate, either direction) AND a partner price is configured for at least one term. When ticked, the modal shows the combined total live. If the card-surcharge setting is on (Settings Hub → Store → "pass Stripe fees", shared with the store checkout and the application form), a **card processing fee** line appears in the running total and in the order summary, and is included in the Stripe charge.
  3. Confirm the **"details are correct"** acknowledgement.
  4. Click **Continue to payment** — the lightbox slides to a second view with the order summary and an embedded Stripe card form (Payment Element). They enter their card and click **Pay** without ever leaving the site; no redirect to a Stripe-hosted checkout page.
- If they bundle the partner, both renewals are covered by one combined Stripe payment — the member pays once, and the webhook activates both periods (the partner's order rides along in the PaymentIntent's `extra_order_ids` metadata).
- A small **Cancel my membership instead** link sits at the bottom of the lightbox. It opens a confirmation step with a reason field; submitting flags the member as "do not renew" and emails the committee. They keep access until their period ends — nothing is terminated immediately.

<!-- SCREENSHOT: Member dashboard at /member/index.php for a member within 60 days of expiry, showing the red "Renew now" button in Quick Actions. Save as 19-renew-now-cta.png. -->
<!-- ![Renew now CTA on the member dashboard](../images/19-renew-now-cta.png) -->

<!-- SCREENSHOT: The renewal lightbox open (click "Renew now"), showing the three term radios, the partner toggle, and the running total. Save as 19-renewal-lightbox.png. -->
<!-- ![Renewal lightbox](../images/19-renewal-lightbox.png) -->

<!-- SCREENSHOT: The cancel-membership confirmation step (click "Cancel my membership instead" from the lightbox), showing the reason textarea. Save as 19-cancel-request.png. -->
<!-- ![Cancel-membership request modal](../images/19-cancel-request.png) -->

### Pending renewals — approve or deny in the Notification Hub

Card renewals that get paid are automatic: the Stripe webhook confirms the payment and activates the membership with no admin action. But every renewal order still waiting on money shows in the Notification Hub under **Membership Renewal**, whatever the payment method:

- **Bank transfer** rows ("awaiting payment confirmation") **need a human to confirm the money landed** — that's the classic flow below.
- **Stripe** rows ("awaiting member payment") are renewals or admin-sent checkout links the member hasn't paid yet. Normally you just wait (or re-send the link from the member's page); they disappear by themselves when the member pays. If Stripe's dashboard shows the money but the order is stuck on pending (a missed webhook), **Approve** activates the membership manually.

1. **Member picks bank transfer** in the renewal lightbox. We create the renewal order (unpaid), show them the bank details, and email them a "your membership is pending confirmation" notice. **If their current membership has already ended**, their member-only features (calendar, Wings, directory, store) stay blurred behind the lockdown until you approve — with a blue "your renewal is pending" banner (not the red "expired" one), since they have already paid. A member who renews **early** (current period still running) keeps full access while the transfer awaits approval — submitting a renewal never downgrades someone who is still covered.
2. **You get a to-do in the Notification Hub** (`/admin/requests/`) under **Membership Renewal**. It shows the member, the payment method, the term they chose, the amount, and the order number.
3. **Check the bank.** Once the transfer has cleared, open the request and hit **Approve** or **Deny**:
   - **Approve** → activates the membership exactly like a card payment would: sets them active and sets the new renewal date from the term they chose (a 3-year renewal advances three whole years, etc.). Approvals in the first months after 31 July land on the *next* year end (renewal grace window — a 1-year renewal approved on 3 August 2026 ends 31 July 2027, not 2028), so the Treasurer no longer has to hand-correct early-August renewals. The member is emailed that their membership is active.
   - **Deny** → for a **bank transfer**, **expires the membership immediately** (regardless of any remaining cover) and emails the member the reason you typed — use this if the claimed payment never arrives. For a **Stripe** order it just cancels the unpaid order and its period; the member keeps their current status and lapses naturally if they never renew. A reason is required to deny either way.

The member sees the same request — pending, then approved/denied — in their own notifications area (`/member/notifications.php`).

> **Heads-up (fixed July 2026):** bank transfer used to lock the member the moment they submitted, even when their current membership was still active — early renewers lost access for no reason (the Leonie Dunbar report). Now only members whose coverage has actually ended wait behind the lockdown, and they see a "renewal pending approval" message instead of "expired". Approving promptly is still kind.

### How renewal reminder emails work

- **60 days before expiry** — first reminder goes out. Includes their member name, what they're renewing, the price, and a Stripe checkout link.
- **30 days before expiry** — second reminder (only if they haven't paid yet).
- If their phone number is on file, an SMS goes with each reminder too.
- Each member only gets each window **once** — if the email server is down on the day, that window is lost. The 30-day reminder catches most of those; if both fail, the member only finds out at lapse.
- Life members get **no** reminders. Ever.

### What can go wrong

- **"They never got the reminder."** — Check Admin → Members → their profile → Notifications log. The cron may have run while the email server was down. Send a manual link.
- **"The application is stuck in Pending."** — Approval requires an email on the member. If the applicant left email blank (very rare on a web form), the user account can't be created. Edit the application to add an email, then approve.
- **"They're showing as expired but they paid."** — Check the Stripe dashboard for a payment matching their email. If Stripe received it but our webhook missed it, ask your developer to look at Admin → Webhooks. They can re-process the event by hand.
- **"There are two member records with the same name."** — Probably a re-application with a different email. Open both, decide which is canonical, and use the merge tool (or ask your developer) to consolidate. Don't just delete — the old one might have order history.
- **"A new member was left out of the directories they asked to be in."** — Fixed December 2026. The application form now has two clearly separate sections: *Contact Information – Preferences* (A–D, things the member can offer) and *Members' Directory – Privacy Preferences* (E/F, opting **out** of the printed / online directory). E and F are only set when the applicant ticks them; left blank, the member is listed in both directories. Earlier applications saved their boxes where the directory didn't read them, so check A–F on members who joined before the fix.
- **"A new member's renewal date is a year too far out."** — Fixed December 2026. Setting an applicant to Active or editing their renewal date *before* clicking Approve used to make approval treat the join as a renewal: a 1-year join ended 31 July 2028 instead of 2027, and a stray pending period was left on their record. Approval now reuses that pending period and always uses new-join dates, so editing first is safe.
- **"The Associate's member number didn't allocate correctly."** — If you approved an associate manually without their "full" member being approved first, the suffix lookup falls back oddly. Easiest fix is to approve the full first, then the associate.

### What gets recorded

- **Members table** — name, status (Pending / Active / Lapsed / Inactive), member type (Full / Associate / Life), member number.
- **Membership periods** — every term ever bought, with start date, end date, status, and the payment that triggered it. Lapsed-and-rejoined members keep their old period rows, so you can see they've been around before.
- **Applications** — pending, approved, rejected with reason, who approved/rejected and when.
- **Renewal reminders log** — which member got which reminder on which date, so they don't get the same one twice.
- **Notifications log** — every renewal email/SMS we sent (or tried to send).
- **Activity log** — Admin → Security Log captures approvals and rejections.

### Good practice

- **Review pending applications weekly.** A new rider shouldn't wait two weeks for someone to click Approve.
- **Investigate stuck cases promptly.** If a member's been "pending payment" for more than 30 days, follow up — they may have meant to pay and forgotten.
- **Spot-check member numbers.** Once a quarter, sort the member list by member number and look for gaps or duplicates. There shouldn't be any — but it's worth checking.
- **Don't delete lapsed members.** Their history is valuable and they often come back. Lapsed is fine.
- **Use the reject reason field properly.** The applicant sees it. A polite, specific reason ("we couldn't verify your chapter") is much better than "rejected".

### Who to ask if stuck

- **Application form not working** — your developer (it's `apply.php`).
- **Stripe payment received but member still pending** — Treasurer or developer (webhook may have missed).
- **Cron didn't run last night** — developer (check `last_renewal_reminder_run` / `last_expire_run` in system settings).
- **Two members with overlapping data** — flag to admin team, then merge carefully.

---

<details>
<summary><strong>Dev notes</strong></summary>

### What this covers

The end-to-end journey of a membership: a prospect submits an application, an admin reviews it, approval kicks off a welcome email + member account + a `membership_periods` row, and a pair of cron jobs (`send_renewal_reminders.php`, `expire_memberships.php`) drive the rest — emailing before expiry, then flipping `ACTIVE` to `LAPSED` when the end date passes. Reactivation is just another paid period.

The Stripe plumbing is in [Chapter 13 — Stripe overview](view.php?slug=13-stripe-overview), the price matrix in [Chapter 14 — Membership pricing](view.php?slug=14-membership-pricing), and the admin member screen in [Chapter 20 — Members admin console](view.php?slug=20-members-admin).

### Why it exists

Split into small tables + cron jobs, not a single `members.expiry_date` column, because:

- The association needs **history**. `membership_periods` keeps every term ever bought, so a member who lapsed for years and rejoined still has the old record.
- **Pending application** ≠ **pending payment** ≠ **lapsed**. `members.status` (`PENDING / ACTIVE / LAPSED / INACTIVE`) summarises life-stage; period rows tell you *why*.
- Renewal is **batch + async**: cron builds a Stripe link, emails it, member pays weeks later. A webhook + date column would couple things that don't belong.

### How it works

#### 1. Application (`/apply.php`)

The wizard at `public_html/apply.php` (also `/become-a-member`). On submit:

1. CSRF + email-uniqueness check (`MemberRepository::isEmailAvailable`).
2. Insert `members` row with `member_number_base = 0` (unassigned). Member numbers are **not** auto-allocated on application submit — an admin types the number manually in the approval dialog.
3. Insert `members` row with `status = 'PENDING'` and `member_type` of `FULL`, `ASSOCIATE`, or `LIFE`.
4. Insert `membership_applications` row with `status = 'PENDING'` and a JSON `notes` blob (magazine type, period key, requested chapter, vehicles, associate sub-application, payment method).
5. Send confirmation email.

No `membership_periods` yet. The member exists but cannot log in (no `users` row).

#### 2. Review (`/admin/index.php?page=applications`)

Lists applications filtered by `pending / approved / rejected`. Each row links to `/admin/applications/view.php?id=…` for the full notes blob, address, vehicles, and requested chapter.

- **Approve** posts to `/admin/index.php` with `approve_id`.
- **Reject** posts with `reject_id` plus a `rejection_reason`. The application row goes to `status = 'REJECTED'` with `rejected_by`, `rejected_at`, and the reason. The `members` row stays `PENDING` so a re-application doesn't collide on the email.

#### 3. Approval

The approve handler lives in `MembershipApplicationService::approve()` (`app/Services/MembershipApplicationService.php`). The Applications page (`admin/index.php`, `approve_id`) calls it with the Member ID from the dialog; every admin path that sets a member with a `PENDING` application to `active` (`admin/members/actions.php`: `change_status`, `member_inline_update`, bulk `change_status`, `save_profile`) calls `approveOnActivate()`, which approves with the member's current number instead of flipping `members.status` (logged as `membership.application_approved_via_status`). In order:

1. **Reads the member number** typed in the approval dialog, parses it via `MembershipService::parseMemberNumberString()`, and duplicate-checks against existing members. Aborts with an error if the field is blank or the number is already in use. Writes `member_number_base`, `member_number_suffix`, and the legacy `member_number` display string onto the `members` row.
2. Application → `APPROVED`, stamps `approved_by` / `approved_at`.
3. Reads the term from `notes` (`membership.full.period_key` etc.); defaults to `'1Y'`, or `'LIFE'`.
3. If the member already has an unpaid `PENDING_PAYMENT` period that no other order claims (typically one created by an admin editing the renewal date before approving), `MembershipService::findReusablePendingPeriod()` adopts it and `resetPendingPeriod()` re-points it at the application's term. Otherwise `MembershipService::createMembershipPeriod()` inserts a `membership_periods` row with `status = 'PENDING_PAYMENT'`. Expiry via `calculateExpiry()` is **always 31 July**, N years out (membership year is Aug–Jul). For **brand-new joins** the first-year end comes from `MembershipService::newJoinYearEnd()`: normally the current year's 31 July, but from the join-rollover date (default 1 June, see Ch 14) it's 31 July of the **next** year — a June/July joiner pays the start-of-year price and gets the remaining weeks free. `LIFE` rows have `end_date = NULL`.
4. If a paid `payments` row already exists (bank-transfer-upfront or admin-recorded), `markPaid()` flips the period to `ACTIVE` immediately.
5. Creates a `users` row + `member` role assignment + password-reset email via `NotificationService::dispatch('member_set_password', …)` if no user exists for that email.
6. Repeats 3–5 for the associate sub-application under the same `full_member_id` — unless that member already has a live associate, in which case the approval posts an error alert and skips the associate (one associate per member; see below).
7. When the period is `ACTIVE`, `members.status = 'ACTIVE'`.
8. Activation is called with `new_join => true`, so `activateMembershipForOrder()` uses the new-join maths (rest of the current year + extra whole years) even if an admin already set the member to Active. Any member who has a `membership_applications` row and no paid period is treated the same way on later activations (e.g. a Stripe webhook for an unpaid approval).
9. `MembershipService::discardStrayPendingPeriods()` deletes any other unpaid, order-less `PENDING_PAYMENT` period for the member, logged as `membership.stray_pending_periods_removed`.

#### 4. Active

Member can log in, use the member area, calendar, store. `members.status = 'ACTIVE'`; current period is the latest `membership_periods` row with `status = 'ACTIVE'`.

#### 5. Renewal reminders (`cron/send_renewal_reminders.php`)

Daily. Two windows: **60** and **30 days** before `end_date`. For each due active non-LIFE period not already in `renewal_reminders`: create-or-find a `PENDING_PAYMENT` period for the day after current expiry, build a Stripe checkout session using `stripe.membership_prices.{TYPE}_1Y`, send HTML email + SMS (if phone on file), insert a `renewal_reminders` row to prevent double-firing. Writes `last_renewal_reminder_run` into `system_settings`.

#### 6. Renewal payment

Two paths land here:

1. **Cron-emailed link.** The 60/30-day reminder includes a Stripe Checkout link built by `cron/send_renewal_reminders.php` against the legacy `stripe.membership_prices.{TYPE}_1Y` key.
2. **Member-initiated renewal lightbox** (`public_html/member/index.php`). On the dashboard and `?page=billing` views the member sees a red **Renew now** button when `$renewEligible` (current period ends within 60 days, or LAPSED). It opens a modal that lets the member pick a term — the term options come from the admin-defined renewal periods (`MembershipPricingService::getRenewalPeriods()`) so they reflect whatever the admin has configured (default: 1 Year, 3 Years; admin can add 2 Years, 5 Years, etc. at `/admin/settings/index.php?section=membership_pricing`). They can also optionally bundle their partner (associate or full — symmetric), confirm a "details are correct" acknowledgement, and submit. The POST handler (search for `$_POST['action'] === 'membership_renew'`):
   - **Cancels any prior pending/failed membership orders for the involved members and deletes their `PENDING_PAYMENT` periods.** Without this, the second renewal attempt would short-circuit on the existing pending order and Stripe would charge the original term's price regardless of what the member just picked.
   - Creates one fresh `membership_periods` (`PENDING_PAYMENT`) and one `MembershipOrderService::createMembershipOrder()` per renewer (self + optional partner).
   - Pulls each renewer's amount via `membership_renewal_amount_cents()`. That helper calls `MembershipPricingService::findRenewalPeriodByMonths()` to match the chosen term to an admin-defined renewal period and reads its price from `renewal_prices`. The pricing config at `/admin/settings/index.php?section=membership_pricing` is the single source of truth for AUD amounts. No Stripe Price IDs are needed for member renewals. (A safety-net fallback for terms with no matching period derives `12 × N` from the legacy ONE_YEAR matrix lookup.)
   - **Payment method choice** — member picks **Card** (Stripe, default) or **Direct deposit / bank transfer** (no Stripe, no surcharge). Bank transfer path: calls `/api/payments/membership-intent` with `payment_method=bank_transfer`, creates the pending orders with no PaymentIntent, redirects to the billing page which then shows the bank details from the pending order. Card path continues as below.
   - Builds one combined `StripeService::createCheckoutSessionWithLineItems()` call with one `price_data` line item per renewer (so a member + partner renewal pays for both in one Stripe session).
   - Acknowledgement is server-enforced — missing `acknowledged=1` aborts with an error.

Member clicks, pays (card). The Stripe webhook ([Chapter 16](view.php?slug=16-webhooks-idempotency)) calls `MembershipService::markPaid($periodId, $paymentId)` — new period `ACTIVE`, `members.status = 'ACTIVE'`. Old period stays with its original expiry. Bank-transfer renewals stay `PENDING_PAYMENT` until the Treasurer marks payment received.

Renewal **end dates** are derived at activation in `MembershipOrderService::activateMembershipForOrder()`: still-active cover stacks the term on top of the existing end date; lapsed/expired renewals run the term from `MembershipService::lapsedRenewalAnchor()` — the 31 July that just *passed* while inside the renewal grace window (`renewal_grace_months`, default 3 → through 31 Oct), or the *coming* 31 July after the window (never short). The one-shot `fix_short_renewal_dates.php` tool replays these same rules.

**Orders with no period (Aug 2026).** A membership order can exist with `membership_period_id` NULL — the admin **Request payment** top-up creates one deliberately, and a signup order carries none until approval. When such an order was paid by card, `activateMembershipForOrder()` returned `false` and `markMembershipPaid()` did nothing at all, silently: the order read *paid* in admin while the member had no membership period and so **no renewal date**. Activation now mints the missing period itself (`createPeriodForOrphanOrder()`), taking the term off the order's line items (`termFromOrderItems()` — a period key like `3Y` / `JOIN_P_3Y` wins, else the duration is read out of the prose, else `1Y`), then calculates the end date exactly as above. Three cases still return 0 rather than minting: a `PENDING` applicant (approval owns their period), a life member, and an order whose items don't mention membership/renewal/join (the Request-payment box is free text — a one-off charge must not extend cover). Members already stuck undated are repaired by the one-shot `fix_missing_renewal_dates.php`, which replays their latest **paid** membership order through the same path; the dry-run runs for real inside a rolled-back transaction, so the preview is the exact result.

#### 6a. Member cancellation request

The same lightbox has a small **Cancel my membership instead** link. It opens a confirm modal with an optional "reason" textarea and POSTs `action=membership_cancel_request`. The handler:

- Sets `members.do_not_renew = 1` and `members.do_not_renew_at = NOW()`.
- Logs `membership.cancel_requested` via `ActivityLogger` (or `membership.cancel_request_withdrawn` if `undo=1`).
- Emails the committee at `site.support_email` (or `mail.support_email`).

The member keeps access until their current `membership_periods.end_date`. Nothing is auto-terminated — staff follow up before expiry. Withdrawable (`undo=1` flips the flag back to 0).

#### 7. Grace period + Expiry (`cron/expire_memberships.php`)

When `end_date` passes the member's status badge and all in-app labels immediately switch to **Lapsed**, but `MembershipAccessService` grants a **2-month grace window** before any content is locked. During grace, `membership_periods.status` remains `ACTIVE`; the member sees an amber banner showing the lockoff date. The cron runs daily:

`SELECT … FROM membership_periods WHERE status = 'ACTIVE' AND end_date < (CURDATE() - INTERVAL 2 MONTH)`

After that interval each match: period → `LAPSED`, and member → `LAPSED` **only if no other `ACTIVE` period still covers them** — a renewal adds a new period and leaves the old one `ACTIVE`, so an already-renewed member just has the stale row closed. Writes `last_expire_run` into `system_settings`. The grace period constant lives in `MembershipAccessService::GRACE_MONTHS` — the cron reads it so both stay in sync.

The `in_grace` flag is computed in `MembershipAccessService::state()` (`!lapsed && end_date < today`). The member-area pages check `$gwInGrace` to show the Lapsed badge/dot while keeping feature gates open.

#### 8. Lapsed → Reactivation

`LAPSED` members can still log in (`users.is_active = 1`); member-only gating is what refuses content. Reactivation = pay → webhook → `markPaid()` → `ACTIVE`.

#### Life members

`member_type = 'LIFE'`, `term = 'LIFE'`, `end_date = NULL`. The reminder cron `continue`s on LIFE; expiry's `end_date < CURDATE()` never matches NULL. Both jobs ignore them.

#### Associate life members (Aug 2026)

A linked associate can also hold life membership (member 950.1 was the first). `member_type` **stays `ASSOCIATE`** — the household link (`full_member_id`) and `.1` member number depend on it — and the life status lives in `members.is_life_member = 1` (Migration 049). Every "never lapses / no renewal" rule must treat `member_type = 'LIFE'` **or** `is_life_member = 1` as life: use `MemberRepository::isLifeMember($member)` in PHP and `MemberRepository::notLifeSql($pdo)` in SQL (`m` alias, pre-migration safe). Both crons, the lapsed lockdown (`MembershipAccessService`), the member-portal renew/upgrade prompts, and the partner add-on in the renewal drawer already do. Set it from the member view's **Membership type** dropdown ("Associate Life") or a manual membership order with the "Associate Life" type — both write the flag and a `LIFE`-term period.

### Where to change it

- **Wizard** — `public_html/apply.php`; pricing matrix in `MembershipPricingService`.
- **Approve / Reject** — `public_html/admin/index.php` (~L220 approve, ~L651 reject); review screen `/admin/applications/view.php`.
- **Lifecycle code** — `app/Services/MembershipService.php` (`createMembershipPeriod`, `calculateExpiry`, `markPaid`).
- **Member admin** — `/admin/members/` (see [Chapter 20](view.php?slug=20-members-admin)).
- **Cron schedule** — cPanel → Cron Jobs, pointing at `cron/expire_memberships.php` and `cron/send_renewal_reminders.php`. See [Chapter 34](view.php?slug=34-cron-jobs).

### Settings

All `settings_global` unless noted.

| Key | What it does |
|---|---|
| `membership.member_number_start` | First base number (default 1000). |
| `membership.associate_suffix_start` | First associate suffix (default 1). |
| `membership.member_number_format_full` / `…_associate` | Display templates (defaults `{base}`, `{base}.{suffix}`). |
| `membership.member_number_base_padding` / `…_suffix_padding` | Zero-padding. |
| `payments.bank_transfer_instructions` | Text on the wizard's bank-transfer panel. |
| `membership.pricing.config` | The current pricing config (`MembershipPricingService`). Holds the membership-year anchor, the renewal periods list, the renewal price matrix, and the pro-rata annual base prices. Edited at `/admin/settings/index.php?section=membership_pricing` and read by `/apply`, the renewal lightbox, the API, and the upgrade flow. |
| `membership.pricing_matrix` | **Legacy 24-row matrix.** Read once on first migration into `membership.pricing.config`, then inert. Kept in place so older installs don't lose data on the first load. |
| `payments.membership_prices` | Stripe Price IDs keyed `{TYPE}_{12|24|36}` (and legacy `_1Y`/`_3Y`). **No longer used** by the renewal lightbox — left in place for the legacy `/api/index.php` Checkout Session route. |
| `stripe.membership_prices.*` (`config/app.php`) | Stripe Price IDs the renewal cron `send_renewal_reminders.php` looks up by `{TYPE}_1Y` to build reminder-email links. |
| `members.do_not_renew` / `members.do_not_renew_at` | Set to `1` + timestamp when a member submits the in-modal "Cancel my membership" request. Used by staff during renewal follow-up; not yet read by the reminder cron. |

Full pricing matrix lives in `MembershipPricingService` — see [Chapter 14](view.php?slug=14-membership-pricing). Reminder windows (60, 30 days) are hard-coded in `cron/send_renewal_reminders.php`'s `$intervals` array.

### Gotchas

- **Partner data is loaded LATE in `member/index.php`.** `$associates` and `$fullMember` get populated around line 1220, but the POST handler runs at line 239. Any handler that needs to read the partner relationship must re-query inline — the renewal handler does this for the "include partner" toggle. If you ever rely on `$associates` / `$fullMember` from a POST handler without an inline reload, the partner will silently be missing and bundled renewals will only charge the self total.
- **The renewal lightbox is gated on the pricing config, not the Stripe Price IDs.** Greyed-out terms in the modal mean the AUD amount in `membership.pricing.config.renewal_prices` is zero (or the period is inactive) for that magazine/type/period — fix at `/admin/settings/index.php?section=membership_pricing`. Earlier versions of this code gated on `payments.membership_prices` (Stripe Price IDs, a separate page) which confusingly greyed everything out unless that secondary setting was also populated; that coupling has been removed.
- **Renewal terms come from admin, not from a hardcoded list.** The 12 / 24 / 36 month options that used to be hardcoded are gone. The renewal modal renders one option per active period in `membership.pricing.config.renewal_periods`. Add a "2 Years" or "5 Years" period at `/admin/settings/index.php?section=membership_pricing` and it appears in the modal on next page load. If admins disable every period (an unlikely accident), `member/index.php` falls back to a single 12-month option so renewals don't break.
- **Renewal reminder cron does not yet honour `do_not_renew`.** Members who request cancellation will still receive the 60/30-day reminder emails until staff manually intervene. Follow-up is human-driven for now.
- **Expiry is timezone-driven, cron runs in the server TZ.** Bootstrap sets `date_default_timezone_set(site.timezone ?? 'Australia/Sydney')`. If you change `site.timezone` mid-day, a membership expiring "today" can tip over an hour earlier or later than you'd guess.
- **Email failure means no second chance.** If SMTP / Resend is down when `send_renewal_reminders.php` runs, the `renewal_reminders` row is *still* inserted — the member never gets that window again. The 30-day reminder is the safety net; if both fail, the member only learns at lapse. Watch `app/storage/logs/` and [Chapter 22](view.php?slug=22-notifications-email).
- **Changing a member's status in the single-member view locks them immediately.** `App\Services\MembershipAccessService::effectiveStatusFrom()` makes `members.status` authoritative for the locked states (`LAPSED`/`INACTIVE` — i.e. admin "Expired"/"Cancelled"/"Suspended", which `MemberRepository::normalizeStatus` maps to those legacy values) and only falls back to the live `membership_periods.status` for active/pending members. So an admin setting Expired/Cancelled/Suspended locks the member even while their period row still reads ACTIVE, but a freshly *renewed* member (already `members.status` ACTIVE) is never false-locked. Set them back to Active to restore access.
- **Lapsed lockdown is a UI gate, not a hard server gate.** A lapsed member (effective status `LAPSED`/`INACTIVE`/expired/cancelled/suspended, non-LIFE, no payment in flight) gets a red banner, a once-per-login lightbox, and — on community pages — a heavy blur overlay, all driven by `App\Services\MembershipAccessService` and the `app/Views/partials/member_lockdown.php` partial. The dashboard itself stays open, but its preview widgets for locked features (Wings, Upcoming Rides, AGM Awards, Notice Board, and the Members-directory quick action) each get their own small lock overlay via the `gw_dashboard_lock_overlay()` helper in `member/index.php` (CSS `.gw-lock-card-*` in the lockdown partial), so they can't be clicked through. Locked vs open is decided by `MembershipAccessService::LOCKED_PAGES` / `OPEN_PAGES` (open = dashboard, billing, profile, history, settings, help; everything else community/store locks). The partial is included right after the mobile-topbar include in each member entry point, keyed by `$lockdownPageKey`; the sidebar greys locked items but keeps them clickable on purpose. **The overlay is cosmetic — the page HTML still renders underneath.** For pages exposing other members' personal data (the directory especially) a lapsed member can still read it via view-source. If you need a *hard* block, render the overlay instead of the data, or use `AdminMemberAccess::requireActiveMember()` on that page. `require_login()` alone still lets a lapsed member in.
- **The members directory lists ACTIVE members only.** The in-portal directory (`/member/index.php?page=directory`) filters on `members.status = ACTIVE`, so expired (`LAPSED`), pending, inactive and cancelled members drop out of it automatically — no admin action needed. Because the expiry cron leaves members ACTIVE through the grace window, someone whose membership has just ended stays listed until the cron flips them to `LAPSED`; renewing puts them straight back. The per-member opt-outs (privacy dropdown "Exclude from directory" and the "Exclude Electronic Directory" flag) still apply on top of this.
- **The Life Members page = the `life_members` roll + every active member flagged life.** `/member/index.php?page=life-members` shows the roll (Migrations 053–054): names grouped by year awarded, `(Deceased)` beside those who have passed, honorary members in their own section. It then adds, by name and with no year, every ACTIVE member whose `member_type` is `LIFE` or whose `is_life_member` flag is set (the `MemberRepository::notLifeSql` test) who isn't already on the roll — so **flagging someone as a life member in their record is enough to make them appear**. Roll rows carry a `member_id` link so a member is never listed twice; in **Admin → Recognition → Life Members** (`/admin/life-members/`, view = `admin.pages.view`, change = `admin.pages.edit`) the amber "Flagged as life members, no year recorded yet" box lists those members with a year box — adding one puts them in their year group and links the row. The same screen adds, marks deceased/living, or removes entries for people with no member record (deceased, honorary). Inactive/lapsed-status flagged members don't appear unless they're on the roll. It locks for lapsed members like the other community pages (`LOCKED_PAGES`) and is not in the Role Builder's Member Portal Pages list, so every member sees it.
- **Approval needs a real email.** The user-creation step bails on empty `members.email`, leaving a period but no `users` row. Approve is then idempotent (already-approved), so you'll have to create the user manually.
- **Associate suffix can collide.** If `full_member_id` doesn't point at a valid full when an associate is approved manually, suffix allocation falls back to 0 and trips `uniq_member_number`. The wizard catches this; manual admin entry doesn't.
- **One associate per member.** `MemberRepository::activeAssociateFor($fullMemberId, $excludeId = null)` returns the associate holding a member's household slot, ignoring rows whose status is inactive / cancelled / archived (status is matched case-insensitively — the live column carries the legacy UPPERCASE values). Every path that attaches an associate checks it first: the add-member wizard (`create_member`), `link_associate_member`, `check_member_email` (drives the wizard's shared-email prompt), the application/renewal approval in `admin/index.php`, and the member-facing `/api/create-subscription`. Archiving an associate frees the slot; otherwise unlink them from the member's Overview tab. **The rule is enforced in application code only — there is no DB constraint**, so bulk imports and direct SQL can still create a second one, and pre-existing duplicates stay put until someone unlinks them.
- **Member number is recorded twice** — `member_number_base` / `_suffix` (numeric, sortable) and `member_number` (display string). Both are kept in sync on insert; backfills must write both.

</details>

<!-- SCREENSHOT: /admin/index.php?page=applications, Pending tab. Save as 19-applications-list.png. -->
<!-- ![Applications queue](../images/19-applications-list.png) -->

<!-- SCREENSHOT: /admin/applications/view.php?id=… for a pending application. Save as 19-application-detail.png. -->
<!-- ![Application detail](../images/19-application-detail.png) -->

<!-- SCREENSHOT: /admin/members/view.php for an active member, current period visible. Save as 19-member-detail.png. -->
<!-- ![Member detail](../images/19-member-detail.png) -->

<!-- SCREENSHOT: A delivered renewal reminder email. Save as 19-renewal-email.png. -->
<!-- ![Renewal email](../images/19-renewal-email.png) -->

## Related chapters

- [13 — Stripe integration overview](view.php?slug=13-stripe-overview)
- [14 — Membership pricing matrix](view.php?slug=14-membership-pricing)
- [15 — Orders & checkout flow](view.php?slug=15-orders-checkout)
- [16 — Webhooks & idempotency](view.php?slug=16-webhooks-idempotency)
- [18 — Invoices](view.php?slug=18-invoices)
- [20 — Members admin console](view.php?slug=20-members-admin) — including profile/chapter change requests via `PendingRequestsService`.
- [21 — Chapters & area reps](view.php?slug=21-chapters-area-reps)
- [22 — Notifications & email](view.php?slug=22-notifications-email)
- [34 — Cron jobs](view.php?slug=34-cron-jobs) — schedule + the `last_*_run` system_settings markers.
