# Burrow for ExpressionEngine 7

Connect your ExpressionEngine site to [Burrow](https://useburrow.com) for agency-grade event ingestion: forms, ecommerce, system snapshots, and operational outbox visibility.

## Features

- **Onboarding wizard** — connection, project link, integrations, Freeform/CartThrob config, review
- **Forms tracking** — Freeform Next submissions (`off`, `count_only`, `custom_fields`)
- **Commerce tracking** — CartThrob orders, line items, payment failures, refunds
- **Ecommerce funnel** — add/remove cart, checkout started, abandoned cart/checkout, cart recovered (optional)
- **System snapshots** — EE version, PHP, database, installed add-ons
- **Outbox** — durable delivery with retry/backoff and cron/CP processing
- **Backfill** — chunked historical forms and orders via Burrow SDK
- **Stack snapshot action** — Bearer-authenticated `stack_snapshot` endpoint for external triggers

## Requirements

- ExpressionEngine 7.x
- PHP 8.2+
- `useburrow/sdk-php` ^0.9.9 (installed via Composer in this add-on directory)
- Optional: Freeform Next, CartThrob, BoldMinded Queue

## Installation

1. Copy this add-on to `system/user/addons/burrow`
2. Install Composer dependencies:

```bash
cd system/user/addons/burrow
composer install
```

If Packagist is unavailable, the bundled `composer.json` includes a path repository to a local `sdk-php` checkout.

3. In the EE Control Panel, go to **Add-ons** and install **Burrow**
4. Open **Add-ons → Burrow** and complete the setup wizard

## Configuration

### Control Panel

- **Setup wizard** (`Add-ons → Burrow → Setup`) — first-time onboarding
- **Dashboard** — connection status, outbox stats, retry failed, refresh snapshot, backfill, sync contracts

### Cron / queue

Process pending outbox rows on a schedule:

```
https://example.com/?ACT=xxxxx&method=process_outbox
```

Replace `xxxxx` with the `process_outbox` action ID from `exp_actions` after install (`class = Burrow`).

If **BoldMinded Queue** is installed, failed deliveries enqueue `DeliverOutboxRowJob` automatically. System jobs (snapshot, heartbeat, abandoned carts, retention) also prefer the queue and fall back to inline processing.

### Stack snapshot (Bearer)

```
POST https://example.com/?ACT=xxxxx&method=stack_snapshot
Authorization: Bearer <ingestion-key>
```

## Event source

All envelopes use `source: expressionengine-plugin` and platform `expressionengine`.

| Provider tag | Meaning |
|---|---|
| `ee-freeform` | Freeform Next submissions |
| `cartthrob` | CartThrob ecommerce events |

IDs: `eff_{formId}`, `ee_order_{id}`, `ee_cart_{id}`, `ee_cust_{memberId}`, `ee_guest_{hash}`.

## Security

Connection API keys and ingestion keys are sealed at rest with AES-256-CBC + HKDF using the EE `encryption_key`. Never send billing emails or names in event payloads.

## Supported integrations

| Integration | Events |
|---|---|
| Freeform Next | `forms.submission.received` |
| CartThrob | `ecommerce.order.placed`, `ecommerce.item.purchased`, funnel + payment lifecycle |
| ExpressionEngine | `system.stack.snapshot`, `system.heartbeat.ping` |

## Acceptance

See Burrow SaaS docs: `docs/architecture/expressionengine-plugin-acceptance-criteria.md` and `docs/architecture/expressionengine-plugin-handoff.md`.

## License

Proprietary — Burrow Analytics
