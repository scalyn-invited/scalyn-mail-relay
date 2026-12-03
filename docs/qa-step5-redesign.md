# Setup wizard Step 5 redesign

Reference: Figma `nf7bAzJFhNMnDPw6XIPoDi`, frame `6931:3383`.

Step 5 now groups the recipient field and explicit send action, explains that sending creates a real email, and shows a dedicated empty or provider-result panel. Submission feedback disables repeated clicks while the POST is pending and restores controls on browser history navigation. Provider acceptance remains distinct from recipient delivery. Continue remains available without sending, as before.

The existing controller, nonce, configuration revision guard, recipient validation, and capability checks are preserved. There are no schema, retention, provider, or service-contract changes. Changes are local on `ui/setup-wizard`; no commit, push, or release was performed.

## Validation — 2026-12-03

- Focused wizard PHPUnit tests: 84 tests, 644 assertions passed.
- PHP lint: 406 source and test files passed.
- Full WPCS check, JavaScript syntax check, and `git diff --check`: passed.
- Full PHPUnit run: 2,200 tests; 37 errors, 14 failures, 18 warnings, one deprecation. Errors and failures involve credential-storage tests. An outside-sandbox rerun reproduced the same counts; the cause is not established by this UI change.
- Desktop (1440px) and mobile (390px) visual inspection used the real PHP view rendered with synthetic test data and project styles. The input padding conflict found during inspection was corrected. Figma icons are stored locally at their intrinsic dimensions.
- Logged-in WordPress QA and real-provider sending remain pending: the local browser redirected to login. No real email was sent. Jay's acceptance remains pending.

Rollback: revert the Step 5 view, scoped styles, submission-feedback handler, icon assets, and associated view tests together. No data migration is needed.
