# Setup wizard Step 6 redesign

Reference: Figma `nf7bAzJFhNMnDPw6XIPoDi`, frame `6931:3942`.

The health-check step now shows the design's DNS checklist, an SMTP connection row for SMTP providers, the explicit Run health check action, and the continuation reminder. Rows use the existing current-configuration diagnostic snapshot: no run is shown as Not run; missing findings within a recorded run and unrecognized statuses remain Unknown. Recorded failures and unavailable checks never become a pass.

Recorded results now show a visible summary with the configuration score, provider/domain attribution, recorded time when available, and a direct findings link. Each checklist row displays its recorded explanation and recommended action, with a truthful fallback for missing explanations. Status-specific icons distinguish recorded results from checks not yet run. The component breakdown and limitations remain in a disclosure. Capability restrictions cover the checklist, results, and run action. The existing nonce-protected REST action still refreshes Step 6 after success. Pending feedback preserves prior results; failure feedback appears next to the action and the button becomes available for retry.

There are no schema, retention, provider, REST-contract, or scoring changes. Step 5 was committed separately as `c336397`. Step 6 remains uncommitted on `ui/setup-wizard` for review.

## Validation — 2026-12-03

- Focused PHP tests: 112 passed, 804 assertions (wizard, health presenter, diagnostics page), including visible result placement, escaped explanations/actions, raw-data exclusion, and capability restrictions.
- Admin JavaScript tests: 15 passed, including explicit POST/nonce, return to Step 6, duplicate-click suppression, pending feedback, escaped failure notice, and retry restoration.
- PHP lint: 407 files passed. Full WPCS, JavaScript syntax, and diff checks passed.
- Full PHPUnit after the collapsible-row update: 2,201 tests, 9,011 assertions, 37 errors, 14 failures, 18 warnings, one deprecation. The error/failure counts match the pre-Step-6 run; credential-storage failures remain unresolved and the full suite is not green.
- The real PHP view with synthetic test data was inspected at 1440px and 390px, both before and after a recorded run. Mobile horizontal overflow checks passed. New icons are non-empty local SVGs with intrinsic 16px dimensions; existing passed/failed icons retain their intrinsic 20px dimensions.
- Logged-in WordPress QA, live DNS/SMTP diagnostics, and Jay's acceptance remain pending. No real diagnostic run or email send was triggered during this redesign.

Rollback: revert the Step 6 view/checklist, scoped styles, pending/error placement changes, three icons, and related tests together. No data migration is needed.

## Independently expandable check rows

Each check now uses a native details/summary control, initially collapsed. Its name, status icon, category, and status remain visible; expanding reveals the recorded explanation and next action. Rows expand independently without JavaScript. The visible overall result summary remains outside these disclosures.

Validation: 22 view tests / 446 assertions passed; full WPCS, changed-file PHP lint, and diff checks passed. A populated mobile browser preview verified mouse expansion, Enter-key collapse, and no horizontal overflow.
