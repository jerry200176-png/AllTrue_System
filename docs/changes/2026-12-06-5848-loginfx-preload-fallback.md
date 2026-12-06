## 2026-12-06 — fix(login): silently fall back to AuroraBackground when SilkBackground chunk preload fails (#5848)
<!-- release-notes: silent_ship=silent-2026-12-06-5848-loginfx-preload-fallback -->
<!-- silent-reason: silences Sentry preload error for the decorative login WebGL background and falls back to the existing CSS aurora; no visible login flow changes -->

- Catch dynamic import / CSS preload failures inside `LoginFx.vue` so the decorative `SilkBackground` chunk falls back cleanly to `AuroraBackground` instead of throwing an unhandled error, and cancel the deferred start timer on unmount.
