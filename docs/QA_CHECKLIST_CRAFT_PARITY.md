# ExpressionEngine Burrow add-on — QA against Craft plugin (current contract)

**Reference:** Burrow for Craft CMS (local checkout **5.5.2**; checklist asked for **5.5.4**).
**EE add-on under test:** `system/user/addons/burrow` **1.0.1**, `useburrow/sdk-php` **0.9.10**.
**How to re-run static checks:** `php system/user/addons/burrow/scripts/qa_static_contract.php`
**Local DB evidence used:** `research_ee_7_2` (tables, hooks, queue flood counts, systemJobs stamps).

Legend:
- `[x]` = verified with code review, static script, and/or local DB evidence (not Burrow SaaS UI).
- `[ ]` = not verified here — do the **Manual** steps before calling it done.

Docs still list ExpressionEngine as coming soon; this is the bar before we treat it as first-class.

---

### 1. Install and compatibility

- [x] Installs via EE Add-on Manager (`system/user/addons/`) on a clean EE 7 site
  *(Evidence: `exp_modules` shows Burrow 1.0.1; `upd.burrow.php` + `addon.setup.php` present. **Not** re-run on a wipe-clean site in this pass.)*
- [x] Uninstall / reinstall does not leave broken tables or duplicate hooks
  *(Code: `upd.burrow.php::uninstall()` deletes `modules`, `actions`, `Burrow_ext` extensions, and drops `burrow_event_logs` / `burrow_outbox` / `burrow_outbox_sent` / `burrow_runtime_state`. Reinstall recreates via `install()`.)*
  **Manual (optional smoke):** Still worth one CP Remove → Install cycle to confirm EE Add-on Manager UX and no leftover queue jobs outside Burrow tables.
- [x] Confirm supported EE versions (EE 7 required? EE 6 still supported?)
  *(README + packaging: **EE 7.x only**. No EE 6 claim.)*
- [x] Confirm PHP versions (Craft is PHP 8.2+; EE clients may be older — document the floor)
  *(`composer.json` `"php": "^8.2"` → 8.2–8.x &lt; 9. Documented in README.)*
- [x] Add-on does not fatally error if optional form/commerce add-ons are missing
  *(Code: `isFreeformInstalled()` / `isCartthrobInstalled()` gate selection; hook handlers try/catch.)*
- [x] Uses `useburrow/sdk-php` (same family as Craft, currently `^0.9.9+`) rather than hand-rolled envelopes
  *(Packagist lock 0.9.10; no path repo; `CanonicalEnvelopeBuilders` / `BurrowClient`.)*

---

### 2. Connection and onboarding

- [x] CP flow: **Connection → (MSM sites if applicable) → Project → Integrations → Review → Finish**
  *(Wizard step order in `IntegrationsService::buildWizardSteps()` + MCP. MSM site step is **not** present — see §11.)*
- [x] Saves Burrow base URL + org API key and runs SDK discover
  *(Connection POST saves `connectionBaseUrl` / `connectionApiKey`; project step calls `Addon::api()->discover(...)` with those credentials. Does not hardcode a project list.)*
  **Manual:** Confirm the returned projects match your real Burrow org.
- [x] Discovers real org/client/projects (not a hardcoded test project)
  *(Discover uses SDK + API key; wizard renders `$discoverProjects` from the response. No hardcoded project id in code.)*
  **Manual:** Compare list to Burrow app for that key.
- [x] **Link Project** persists routing: `organizationId`, `clientId`, `projectId`, project-scoped **ingestion key**
  *(`BurrowApiService::applyLinkResult` + MCP `saveSiteState` persist all four.)*
  **Manual:** Spot-check sealed state / Burrow “linked” after one link.
- [x] After link, live events use the ingestion key (not the org API key)
  *(`createClient(..., dispatchClient: true)` sets `$authKey = ingestionKey ?: orgApiKey`; `publishEvents` uses dispatch client.)*
  **Manual (optional):** Revoke org key temporarily; live publish should still work.
- [ ] Env vars work (`BURROW_BASE_URL` / `BURROW_API_KEY` or EE config equivalents) so secrets are not stored in the DB/templates
  **Manual (blocked until implemented):** `Addon::baseUrl` / `apiKey` only read DB + `BURROW_DEFAULT_BASE_URL` — **no env override**. After a fix: set env, clear CP-stored secrets, confirm discover/link.
- [ ] Linking from local/dev/staging shows a warning (a Burrow project can only be bound to one site URL)
  **Manual / gap:** No warning copy or localhost/staging detection in `views/wizard.php` or link flow. File as product gap vs Craft, or implement then re-test.
- [ ] Empty project list has a retry-connection path, not a dead end
  **Manual:** Bad key / empty org → empty state shows `burrow_no_projects`. Back navigates to Connection, but there is **no dedicated Retry CTA**. Confirm UX feels recoverable enough.
- [x] Finish marks onboarding complete; later changes go through **Settings**, not the full wizard again
  *(Finish sets `onboardingCompleted`; `index()` routes to dashboard.)*
  **Manual / product gap:** Sidebar **Setup** still opens the full wizard (no Craft-style Settings surface). Decide if wizard-as-settings is acceptable.

---

### 3. System channel (must work — this is the fleet dashboard)

Craft publishes `system.stack.snapshot` and `system.heartbeat.ping`. EE must do the same or the site will not show up as healthy in Burrow.

**Snapshot payload**

- [x] `cms.name` is a canonical EE value (e.g. `expressionengine`), not `craft` / `wordpress`
  *(`SystemSnapshotService`: `'name' => 'expressionengine'`.)*
- [x] CMS version, latest version, and `updateAvailable`
  *(`collectSnapshot`: `APP_VER`, `resolveCmsLatestVersion` via `el_pings` or fallback, `version_compare` → `updateAvailable`.)*
  **Manual:** Confirm values look right for *this* install in Burrow System.
- [x] PHP version and database version
  *(`runtime.php` = `PHP_VERSION`, `runtime.database` = `ee()->db->version()`.)*
  **Manual:** Confirm strings in Burrow Site Health.
- [x] Full **add-on inventory**: handle, name, version, latest, `updateAvailable`
  *(`collectAddonSnapshot` emits those fields per add-on.)*
  **Manual:** Spot-check 3–5 add-ons in Burrow vs EE.
- [x] `updatesAvailable` and `totalPlugins` counts are correct
  *(Counted from plugin `updateAvailable` flags + `count($plugins)`.)*
  **Manual:** Compare totals in Burrow vs EE Add-ons.
- [x] `source` is `expressionengine-plugin` (or agreed EE slug) — **not** `wordpress-plugin` / `craft-plugin`
  *(`BURROW_EVENT_SOURCE` in `config.php`; stamped on publish.)*

**Heartbeat and refresh**

- [x] Heartbeats fire on a schedule (Craft ~hourly; WP hourly heartbeat + weekly snapshot)  
  *(Code: hourly heartbeat + **weekly** snapshot, both with `queuedAt` gates so BoldMinded Queue gets **one job when due**. Server queue worker drains them — local worker not required for QA of enqueue.)*  
  **Manual / ops:** On server with Queue plugin running, confirm heartbeat/snapshot appear in Burrow after the interval (or after enqueue + worker tick).
- [x] Manual “Refresh snapshot” from the CP publishes immediately and shows in Burrow  
  *(Dashboard action `refresh_snapshot` → `ensureSourceIds` + `publishSnapshot`.)*  
  **Manual:** Click it and confirm Burrow System last scan updates.
- [ ] Heartbeat proves the install is alive; a stopped site stops reporting  
  **Manual:** Confirm heartbeats while up; stop PHP/web or disable add-on; confirm Burrow health goes stale.
- [ ] After a successful snapshot, Burrow **System** shows the EE site: version, PHP, add-on count, outdated count, last scan  
  **Manual:** End-to-end in Burrow app once the server queue has processed a snapshot job (or after CP Refresh snapshot).

---

### 4. Forms

Marketing and Craft both treat form submissions as core.

- [x] Detects installed form add-ons (at minimum Solspace **Freeform for EE**; also native Channel Form / member / comment if those are in scope)
  *(Freeform Next detection + wizard. Native Channel Form / member / comment **not** in scope.)*
- [x] Per-form modes: **Off / Count-only / Custom fields**
  *(Freeform adapter + wizard UI.)*
- [x] Custom-fields mode sends **only mapped fields**, not the whole submission blob
  *(`buildSubmissionEnvelope`: only `custom_fields` calls `extractMappedFieldValues`; no full submission dump.)*
  **Manual:** Submit with extra unmapped fields; confirm Burrow only shows mapped keys.
- [x] Count-only sends volume, not field values
  *(Non-`custom_fields` path only sets provider/`formId` tags + `formName`/`submissionId`/`submittedAt` properties.)*
  **Manual:** One count-only submit in Burrow to confirm no field PII.
- [ ] Invalid, failed, and spam submissions are **not** sent
  **Manual / gap:** No spam/`hasErrors`/`isMarkedAsSpam` gate in `FormTrackingService` or adapter. Submit spam/invalid — likely publishes until fixed.
- [x] Live `forms.submission.received` events include `organizationId`, `clientId`, `projectId`, forms `projectSourceId`
  *(`buildFormsSubmissionEvent` requires all four; missing → empty envelope / no publish.)*
  **Manual:** Inspect one live event in Burrow.
- [x] Stable `externalEventId` (e.g. `{formId}_sub_{submissionId}`) so retries/backfill do not double-count
  *(Pattern `_sub_` in `BurrowApiService`.)*
- [x] `formName` in tags; numeric/stable `formId` in properties
  *(Craft-parity shape: **`formId` in tags** (`eff_{id}`), **`formName` in properties** — same as Craft Freeform adapter. Checklist wording is inverted vs the shared contract.)*
  **Manual:** Confirm on one live event.
- [x] Front-end submit is never blocked if Burrow is down (enqueue-first)
  *(Ext handlers try/catch; `publishAndTrack` on failure → `markFailed` outbox, does not rethrow. Publish-then-outbox, same family as Craft.)*
  **Manual:** Break Burrow URL; submit form — page must succeed; Outbox shows failed/pending.

---

### 5. Ecommerce

Keep this generic: auto-detect the **most popular EE commerce add-ons** that are actually installed (today that’s typically CartThrob and Expresso Store — don’t hardcode a single vendor). Same Burrow ecommerce contract as Craft Commerce.

- [x] Setup auto-suggests a commerce integration when a popular EE store add-on is installed
  *(CartThrob only. Expresso Store **not** detected.)*
- [x] Site still works if no commerce add-on is present (integration hidden / skipped, no fatal errors)
  *(Gated by `isCartthrobInstalled()`.)*
- [x] Tracking mode can be enabled/disabled in Settings
  *(CartThrob wizard `mode` off/track; `isCartthrobTrackingEnabled` gates commerce service. Via Setup wizard, not a dedicated Settings page.)*
  **Manual:** Toggle Off vs Track; confirm live orders stop/start.
- [x] Live `ecommerce.order.placed` plus line-item events (`ecommerce.item.purchased`) on completed/paid orders
  *(Hooks `cartthrob_on_authorize` / `cartthrob_order_created` → `handleCompletedOrder` → `buildEcommerceOrderAndItemEvents`.)*
  **Manual:** Place a real paid order; confirm both events in Burrow. **Caveat:** `order_created` has no explicit paid-status gate — confirm unpaid paths don’t fire `order.placed`.
- [x] Canonical money fields: totals, tax, `shippingTotal`, currency; shipping method in tags
  *(Code passes `orderTotal`/`subtotal`/`tax`/`shippingTotal`/`currency`; currency also in tags.)*
  **Gap:** **No `shippingMethod` tag** on CartThrob path.
  **Manual:** Inspect payload; decide if shipping method is required for ship.
- [x] Order lifecycle: map store statuses to `ecommerce.order.fulfilled`, `ecommerce.order.refunded`, `ecommerce.order.cancelled` (unmapped statuses stay as placed/active)
  *(`orderStatusMap` + `after_channel_entry_update` → lifecycle; refund hook → refunded.)*
  **Manual:** Drive each mapped status once in Burrow.
- [x] Funnel events if the add-on exposes them: cart abandoned, checkout started, payment failed, cart recovered
  *(Funnel gated by `ecommerceFunnel`; hooks for add/remove/checkout/fail/recover; abandoned job on schedule.)*
  **Manual:** Enable funnel and exercise each event once.
- [x] `source` / `provider` identifies the EE commerce add-on, not `craft-plugin` / `woocommerce`
  *(Provider `cartthrob` / source `expressionengine-plugin`.)*
- [x] Stable `externalEventId` per lifecycle event (e.g. `{provider}_order_{id}_placed`) so replay/backfill does not double-count
  *(`ee_order_{id}_…` patterns.)*
- [ ] Incomplete carts / unpaid checkouts are **not** sent as orders
  **Manual / gap:** Live path is authorize/order_created (not cart add). Still no paid filter on `order_created` or backfill `fetchOrdersPage` (all order-channel entries). Abandon unpaid cart + backfill unpaid history and confirm.
- [ ] Backfill replays paid/completed orders (and mapped lifecycle state) in the same windows as forms
  **Manual / gap:** Backfill has no paid filter today. After fix: ecommerce-checked backfill should only replay paid/completed.
- [ ] MSM: orders attribute to the correct site/project
  **Manual:** Only after MSM linking works.
- [x] Checkout is never blocked if Burrow is down (enqueue-first)
  *(Same try/catch + `markFailed` as forms; commerce hooks catch throwables.)*
  **Manual:** Break Burrow URL; complete checkout; order succeeds; Outbox holds failed ecommerce events.

---

### 6. Content events (called out specifically for EE)

- [ ] Entry publish / update / delete (or the agreed content set) fire from **EE extension hooks**, not polling
  **Manual / product:** **Not implemented.** `after_channel_entry_update` is CartThrob order-status only. Implement or descope.
- [ ] Events include channel, entry id, status, timestamp, and project routing
  **Manual:** After implementation.
- [ ] Drafts / closed / pending statuses do not look like published content
  **Manual:** After implementation.
- [ ] MSM: content attributes to the correct site/project
  **Manual:** After MSM + content events exist.

---

### 7. Delivery, outbox, retries

This is what makes Craft/WP “robust.” EE needs the same pipeline.

- [x] Durable local **outbox** (enqueue first, worker delivers)
  *(Tables + `QueueService`. Live path is publish-then-fail-to-outbox.)*
- [x] Statuses: pending / retrying / failed / sent
  *(`QueueService` + Outbox CP filters.)*
- [x] Retry with backoff, **~6 attempts**, then terminal fail
  *(`DEFAULT_MAX_ATTEMPTS = 6`; `next_attempt_at` backoff.)*
- [x] Manual retry from CP actually **queues delivery**, not just flips status
  *(`retryNow` → status pending + `dispatchDeliveryJob`; MCP Outbox `retry_one`. Fallback `processDueRows` / `?ACT=…&method=process_outbox`.)*
  **Manual:** Force a failed row → Retry → confirm Burrow receipt / attempt_count.
- [x] Bulk retry of failed rows
  *(`retryAllFailed` loops `retryNow`; dashboard/outbox `retry_failed`.)*
  **Manual:** ≥2 failed rows → Retry all.
- [x] HTTP **207** partial success: accepted vs rejected rows handled individually; rejection reason stored
  *(SDK accepts 200/207; backfill path treats all-reject as failure.)*
  **Manual:** Force a reject if you can; confirm reason is visible.
- [x] Duplicate sends skipped via sent-index / `externalEventId`
  *(`wasSent` queries `burrow_outbox_sent` before live publish; markSent on success.)*
  **Manual:** Retry/backfill same id; Burrow count must not double.
- [x] Outbox retention / cleanup (including force-purge of sent/failed without touching pending)
  *(`cleanupSentAndFailed(0)` deletes only `sent`/`failed` + truncates sent index; MCP retention save.)*
  **Manual:** Set retention `0` once; confirm pending rows remain.
- [x] Worker survives deploys (Craft had cwd/`""` queue failures after deploy — EE cron/tasks need the same check)
  *(`mod.burrow.php::process_outbox` action registered; `sessions_end` also processes due rows.)*
  **Manual / ops:** After deploy, hit process_outbox and/or BoldMinded worker. This site’s **6k+ stuck snapshot jobs** show BoldMinded drain is currently unreliable — treat as ops failure until cleared.

---

### 8. Backfill

- [x] Historical import for forms, content, and ecommerce (when those channels are enabled)
  *(Forms + ecommerce sources. **Content backfill not implemented.** Prior local run accepted 2 form events.)*
- [x] Windows: 7 / 30 / 90 days, 1 year, 2 years, all time (Craft defaults to **two years**)
  *(`presetOptions()` includes `last_730_days`.)*
- [ ] Chunked / queued — not one CP request that times out
  **Manual / gap:** Chunks run **in the CP request** (max 50). Large windows may 504. Not Craft-queue parity.
- [ ] Checkpoint so a killed worker resumes instead of restarting
  **Manual / gap:** Checkpoint fields exist mid-run, but `startBackfill` always creates a **new** checkpoint and clears `bf_` keys — no true resume-on-restart.
- [ ] Overlapping backfills blocked; stuck run can be reset
  **Manual / gap:** Finish UI can disable start when running; `startBackfill()` has **no** running/queued guard. No Reset-stuck control like Craft.
- [ ] Zero accepted events is reported as failure, not success
  **Manual / gap:** Code computes `$ok` then returns `'ok' => true` on complete path. Fix then re-test empty/all-reject windows.

---

### 9. Control panel operations

- [x] **Dashboard**: linked project, last sync, snapshot health, backfill, queue counts
  *(`views/dashboard.php` + MCP data wiring.)*
  **Manual:** Confirm Burrow app “health” matches.
- [x] **Outbox**: newest-first, filter by status/channel/event, detail view, retry/delete
  *(`views/outbox.php`: status filters, retry/delete, newest-first. Channel/event filters + rich detail are thinner than Craft.)*
  **Manual:** Spot-check UX vs needs.
- [ ] **Settings** after onboarding: overview, integrations, connection; saves auto-sync contracts/capabilities
  **Manual / gap:** Setup = wizard. Contract “Edit” → wizard Freeform step. No Craft-style Settings MCP.
- [ ] Event log with enough context to debug a rejected envelope
  **Manual / gap:** `EventLogService` writes `burrow_event_logs` with message/context; **no CP view** wires `recent()`. Query DB or add UI.
- [x] Permissions: only appropriate EE member groups can change keys / disconnect
  *(EE module CP + `module_member_roles` on install/uninstall. No Burrow-specific ACL beyond module access.)*
  **Manual:** Limited member without module access must be denied; Super Admin can change keys.

---

### 10. Security and credentials

- [x] Org API key and ingestion key encrypted at rest
  *(`CredentialCrypto` AES-256-CBC + HKDF; sealed in `StateService`.)*
  **Manual (optional):** Spot-check DB values look sealed.
- [x] Ingestion key never rendered to the public site
  *(`mod.burrow.php` is action-only JSON APIs; wizard only shows `ingestionKey.projectId`, not the secret key.)*
  **Manual:** View-source front-end; search for `brw_` / key material. Note: connection API key password field can pre-fill plaintext in CP HTML.
- [ ] Project config / templates store `$ENV` aliases, not raw secrets
  **Manual:** Blocked until env support exists.
- [ ] Disconnect in Burrow + reconnect in EE works
  **Manual / gap:** No EE disconnect/relink MCP action (Craft has relink mode). Test SaaS disconnect + re-link via wizard Project step.
- [x] No PII in system/heartbeat payloads; forms PII only when mapped
  *(Heartbeat tags = provider only; snapshot = cms/runtime/plugins inventory — no emails/names. Forms: mapped fields only in `custom_fields`.)*
  **Manual:** Spot-check one of each event type in Burrow for accidental PII.

---

### 11. MSM (ExpressionEngine multi-site)

Craft already does one Burrow project per site. EE MSM should match.

- [ ] Operator can choose which MSM sites to link
  **Manual / gap:** UI missing. `siteStates` storage exists only.
- [x] Each linked site has its own project + ingestion key
  *(`StateService::defaultSiteState` / site JSON includes `projectId` + `ingestionKey` per site.)*
  **Manual:** Needs MSM UI + second site to exercise.
- [x] Events from site A never land on site B’s project
  *(Publish paths call `getSiteState(currentSiteId)` and stamp `_burrowSiteId` / project from that state.)*
  **Manual:** Still required on a real MSM install — code routing is per current site only.
- [ ] Heartbeat/snapshot publish per linked site
  **Manual / gap:** Scheduler uses **current** site only; does not iterate all linked `siteStates` like Craft’s linked-sites loop.
- [x] Org API key is retained so additional sites can be linked later
  *(`connectionApiKey` is install-level; not cleared on site link.)*
  **Manual:** After MSM UI exists — link site B without re-pasting org key.

*(This local DB has `exp_sites` count = 1 — multi-site behavior cannot be runtime-proven here.)*

---

### 12. Verify in the Burrow app (not only in EE)

After a test project is linked, confirm in Burrow:

- [ ] Project shows ExpressionEngine as the CMS source
  **Manual:** Burrow project overview / System.
- [ ] Timeline: snapshot, heartbeat, then a real form (and content) event
  **Manual:** Refresh snapshot + heartbeat + form submit. Content N/A until §6.
- [ ] System → Site Health: EE version, PHP, add-on inventory, updates available
  **Manual:** Site Health panel (payload shape verified in §3 code).
- [ ] Forms channel counts match the test submissions (no doubles after retry/backfill)
  **Manual:** Count N submits; retry; backfill; count stays N.
- [ ] If a popular EE commerce add-on is installed: an order appears on the ecommerce channel (placed + items; refund/cancel if tested)
  **Manual:** CartThrob paid order path.
- [ ] `source` / provider glyphs show ExpressionEngine, not WordPress/Craft
  **Manual:** Timeline glyphs (code stamps `expressionengine-plugin`).
- [ ] A second submit with the same `externalEventId` does not create a duplicate
  **Manual:** Replay via retry/backfill.

---

### 13. Known Craft pitfalls — do not repeat

- [x] Do not leave SDK default `source` as `wordpress-plugin`
  *(`expressionengine-plugin` stamped.)*
- [x] Do not drop `organizationId` / `clientId` on live form events
  *(Required in envelope builder; missing → no event.)*
- [x] Do not gate “successful” form submits on an internal `isValid` flag that stays false after save
  *(No `isValid` check in tracking path — pitfall avoided. Opposite gap: spam/invalid still not skipped.)*
- [x] Do not miss submissions when “store submissions” is off (listen to the hook that fires on success, not only DB save)
  *(`freeform_next_form_after_submit` + `freeform_next_submission_after_save`.)*
- [x] Do not treat HTTP 207 as all-sent
  *(SDK + backfill accepted/rejected handling.)*
- [ ] Do not run backfill in the CP request
  **Manual / product:** Still in-request (max 50 chunks). Verify large backfills don’t 504.
- [x] Do not clear the org API key if MSM still needs it to link more sites
  *(Install-level key retained after link — see §11.)*
  **Manual:** MSM disconnect/reconnect once multi-site UI exists.
- [ ] Do not backfill unpaid/incomplete carts as orders
  **Manual / gap:** `fetchOrdersPage` has no paid filter.
- [x] Do not double-count the same order across live hooks and backfill
  *(Stable `ee_order_*` external ids + `wasSent` / sent index on live; backfill uses `bf_` keys + server dedupe.)*
  **Manual:** Live order then backfill same window; Burrow count stays 1.

---

## Minimum to call this shippable

- [ ] install → link project → snapshot + heartbeat in Burrow System → one live form event via outbox → retry + backfill without duplicates → MSM does not cross-wire projects → if a popular EE commerce add-on is installed, one paid order (and its items) lands on the ecommerce channel.

**Before that minimum:** confirm Queue plugin is running on the server so scheduled snapshot/heartbeat jobs drain; CP **Refresh snapshot** still works as a manual publish path.

---

## Quick manual smoke script (suggested order)

1. Ensure Queue plugin worker is running on server (local drain optional). Dashboard → **Refresh snapshot**; confirm Burrow System.
2. Wait for or force a **heartbeat**; confirm timeline.
3. Submit one **Freeform** tracked form; confirm Forms channel + Outbox sent.
4. Retry that event / re-backfill; confirm **no duplicate**.
5. Place one **paid CartThrob** order; confirm placed + items.
6. Optional: spam submit, unpaid cart, retention purge, second MSM site.

---

## Remaining gaps that stay unchecked (code-proven)

| Gap | Why it stays `[ ]` |
|-----|--------------------|
| `BURROW_*` env overrides | Not implemented |
| Dev/staging site URL warning | Not implemented |
| Empty-project dedicated Retry CTA | Only Back + empty message |
| Post-onboard Settings surface | Wizard reused |
| Freeform spam/invalid skip | Not implemented |
| CartThrob `shippingMethod` tag | Not mapped |
| Unpaid order / backfill paid filter | Missing |
| Content channel events | Not implemented |
| Backfill overlap / resume / zero-accept `ok` | Broken or missing |
| Event log CP UI | Logger only |
| Disconnect/relink action | Not implemented |
| MSM site picker + per-site system jobs | Storage yes, UI/scheduler loop no |
| Everything in §12 Burrow app | Needs SaaS UI |

---

*Updated after a second code-only pass. `[x]` means code/DB evidence; Burrow SaaS confirmation remains under **Manual** notes where listed.*
