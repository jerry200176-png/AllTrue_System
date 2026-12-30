# Full-stack browser acceptance (#6866)

A real browser logs in as a director and clicks the real app, which talks to a real Laravel and a real MySQL
filled with made-up data. Nothing is faked. It exists for fixes that live only in the backend: the other PR
screen checks use a fake backend, so removing such a fix did not turn any screen check red.

| Piece | File |
|---|---|
| CI job (advisory, not a required check) | `fullstack_acceptance` in `.github/workflows/ci.yml` |
| Synthetic data | `backend/tests/Acceptance/fullstack_seed.php` |
| Servers and browser settings | `frontend/playwright.fullstack-acceptance.config.js`, `frontend/vite.fullstack-acceptance.config.js` |
| Cases | `frontend/e2e-fullstack/*.fullstack.js` |

## Rules for a new case

1. Name it after the report it protects (`in-app 698: ...`) and do what the director does: click, type, read the screen.
2. Prove it before you add it: remove the fix in your working tree (do not commit that), run, see it fail on the
   line that checks the behaviour; restore, see it pass. Write "removed which file -> failed on which line" in the PR.
   A case that cannot be made to fail is not added.
3. Add its data to the seed with made-up names only. Dates must be relative to today (the server uses the real clock).
4. Each case may change the data once. Give a new case its own student, so cases do not depend on each other's order.

## What must not change

- The specs stay out of `frontend/e2e/`. `playwright.config.js` scans that folder for the production smoke, and
  these cases write data.
- The job stays inside `ci.yml`. The risk classifier (`scripts/governance/autonomy_gate.py`) treats every other
  workflow that runs Playwright as a production one; a separate workflow file made it count all of `frontend/e2e`
  as production-facing (seen on the first version of #6868).
- Loopback only: no remote host, no secret, no `.env`, no real data, in any of the files above.
- No `page.route()` fakes, retries or skipped cases to get green.

## Run it locally

Needs PHP, Composer packages, a local MySQL 8 with an empty `AllTrue_e2e` database for user `admin` /
`ci-ephemeral` (the same throwaway values CI uses), and `npm ci` in `frontend/`.

```bash
cd backend
export APP_ENV=testing DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_DATABASE=AllTrue_e2e DB_USERNAME=admin DB_PASSWORD=ci-ephemeral
export APP_KEY="$(php artisan key:generate --show)"
php artisan migrate --database=mysql
php tests/Acceptance/fullstack_seed.php
cd ../frontend && npx playwright test -c playwright.fullstack-acceptance.config.js
```

The seed refuses a database that already has users. To run again, drop and recreate `AllTrue_e2e` first.
