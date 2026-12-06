## 2026-12-06 — sec(sentry): scrub Telegram bot tokens from HTTP breadcrumbs and spans (#5028)
<!-- release-notes: silent_ship=silent-2026-12-06-5028-sentry-telegram-scrub -->
<!-- silent-reason: internal Sentry telemetry scrubbing only; no user-facing UI or API behavior changes -->

- Add serializable Sentry `before_breadcrumb` and `before_send_transaction` callbacks (`SentryTelegramScrubber`) so Telegram Bot API tokens in `/bot<token>/...` URLs and messages are rewritten to `bot[REDACTED]` before telemetry leaves the backend.
