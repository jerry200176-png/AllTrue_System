## 2026-12-06 — test(telegram): document and pin read-only guardian notification bind policy (#5012)
<!-- release-notes: silent_ship=silent-2026-12-06-5012-telegram-readonly-guardian -->
<!-- silent-reason: docblock and test coverage only; no runtime behavior changes -->

- Documented in `TelegramBindCodeService` that `read_only` guardian links are intentionally allowed to bind outbound Telegram notifications (no write privileges granted), and added a feature test pinning `STATUS_READ_ONLY` allow vs `STATUS_PENDING` 403 refusal.
