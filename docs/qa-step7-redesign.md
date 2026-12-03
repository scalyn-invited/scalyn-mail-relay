# Setup wizard Step 7 redesign

Reference: Figma `nf7bAzJFhNMnDPw6XIPoDi`, frame `6931:4501`.

Step 7 presents recorded provider, connection, test-email acceptance, and health-check state in four summary rows. The health label is derived from the existing current-configuration diagnostic snapshot, distinguishes missing/restricted/unknown/unavailable/failed/warning states, and says only that recorded checks passed when all supplied outcomes pass. No score, check, or inbox delivery is inferred from reaching this step.

Recommended next steps link to Diagnostics and Email Logs subject to their existing capabilities. The receiving-inbox row expands into instructions and a return link to Step 5: there is no known mailbox URL to open. The dashboard action is in the footer and respects dashboard permission. The final rail label reads Final step.

The design's one-time-setup note was adapted to current behavior: the wizard remains revisitable, and provider management lives at Mail Relay → Providers, not Settings → Mail provider. No configuration, schema, retention, provider, or REST contracts changed. Step 7 no longer embeds the Step 6 run/checklist interface; Diagnostics remains the detailed findings destination.

Step 6 was committed as `d08b4f6`. Step 7 remains uncommitted on `ui/setup-wizard` for review. Nothing was pushed.

## Validation — 2026-12-03

- Wizard tests: 86 passed, 709 assertions. Coverage includes current connection evidence, recorded acceptance, health-state variants, escaped provider labels, restricted navigation, and no provider calls during completion rendering.
- PHP lint: 408 files passed. Full WPCS and diff checks passed.
- Full PHPUnit: 2,202 tests, 9,041 assertions, 37 errors, 14 failures, 18 warnings, one deprecation. Credential-storage error/failure counts match the preceding runs; the full suite is not green.
- Real PHP view with synthetic state inspected at 1440px and 390px. Corrected an inherited description-list grid conflict. Mobile overflow check passed; inbox disclosure opened by click and closed with Enter.
- Figma SVG assets are local, non-empty, and rendered at intrinsic dimensions.
- Logged-in WordPress acceptance and Jay's review remain pending. No real mail send, provider connection, or diagnostic run was triggered.

Rollback: revert the completion partial, Step 7 routing/footer changes, scoped styles, completion icons, and associated test changes together. No migration is required.
