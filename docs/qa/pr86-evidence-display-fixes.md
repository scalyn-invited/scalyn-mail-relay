# PR 86 evidence display fixes

At Jay's request, the Admin wizard now treats current configuration-scoped
connection evidence as authoritative. A per-user POST flash has no revision or
ordering identity: its escaped message appears separately as previous-request
feedback and cannot replace the current status, explanation, or timestamp.
Unknown evidence remains unknown even if a previous request succeeded.

The rail describes navigation position using numbered previous steps, without
Completed labels, green completion styling, or checkmarks. Its percentage says
"through steps". Recorded connection, acceptance, and diagnostic outcomes remain
in the summary. Optional test emails and diagnostics remain optional, including
for users without diagnostics permission.

Scope: Admin presentation and regression tests. No shared service, provider,
REST, permission, schema, retention, or migration changes. Existing backend
revision guards remain intact. Provider acceptance never implies inbox delivery.
Jay owns re-review and acceptance. Rollback is a revert of this focused commit;
no data migration is needed.

## Validation

- PHP 8.2.12 wizard suite: 90 tests / 765 assertions passed with --fail-on-warning.
- Added actual controller-to-redirected-page coverage for a successful old test
  followed by a changed named configuration, with a fresh request container.
- Covered old failure over current pass and old success over unknown, failed,
  and stale evidence, retaining escaped historical feedback and scoped timestamps.
- Actual WizardPage clamp/render test reaches step 7 after verification while
  skipping both optional actions, with and without diagnostics permission.
  The rail contains neither Completed nor checkmarks and the summary retains
  missing/restricted evidence. No provider send or connection runs on the GET.
- All 415 tracked PHP files passed syntax checks. Full WPCS, git diff --check,
  and all 56 JavaScript tests passed.
- Full Windows PHP 8.2.12 suite ran: 2,240 tests / 9,234 assertions, with 37 errors,
  14 failures, 18 warnings and one deprecation in local credential-storage
  coverage. The local key implementation requires Unix ownership primitives;
  unsandboxed execution did not resolve these failures. Linux CI must be checked
  against the pushed head; this local full-suite run is not a pass.
- No installed WordPress/SQL acceptance, real provider requests, real email,
  deployment, or full accessibility acceptance is claimed.
