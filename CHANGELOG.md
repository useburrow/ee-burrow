# Changelog

## 1.0.0 — 2026-08-26

### Added

- Initial ExpressionEngine 7 Burrow add-on release
- Onboarding wizard (connection → project → integrations → Freeform → CartThrob → review → finish)
- Dashboard with outbox stats, retry, snapshot, backfill, and contract sync actions
- Freeform Next form submission tracking with contract-minimized payloads (`ee-freeform`)
- CartThrob commerce and optional funnel event tracking (`cartthrob`)
- Abandoned cart/checkout detection against CartThrob session carts + cart recovered
- System snapshot and heartbeat publishing
- Durable outbox with retry backoff and BoldMinded Queue integration
- Backfill service for forms and orders
- Bearer-authenticated `stack_snapshot` and cron-friendly `process_outbox` actions
- Credential sealing via EE `encryption_key`
- Event source `expressionengine-plugin` / platform `expressionengine`
