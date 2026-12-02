# Setup wizard provider configuration

Step 3 provides sender and credential sections for Brevo, SMTP2GO, SendGrid, and
Postmark. Each provider keeps its existing settings handler and provider-specific
guidance. The wizard uses a shared view, with save controls in the footer beside
Back. The standalone Settings forms retain their existing presentation.

The credential status reports stored credential presence. Verification remains a
separate action. Saved keys and tokens never populate the form.

With JavaScript enabled, selecting Add or replace reveals and requires the new
credential field. Remove saved key reveals a required confirmation. Keep saved
key disables the unused replacement and removal inputs. Native POST forms and
server validation continue to work when JavaScript is unavailable.

Continue to verification appears after a sender and encrypted credential are
saved. Editing the form disables Continue and displays a save reminder. Saving
remains an explicit action. Pending saves disable repeated submission and display
Saving feedback.

Brevo, SMTP2GO, and Postmark offer a separate optional webhook disclosure. Its
summary reflects the current Off, On, or Paused collection state. Webhook actions
use their existing forms and permissions. SendGrid has no webhook setup in this
wizard.

The provider form components accept an optional second render argument to defer
their actions to the wizard footer. Existing single-argument callers keep their
actions. Webhook components accept an optional wizard presentation flag. These
changes require no database migration.

## Validation on 2 December 2026

- All 82 focused wizard, provider-save, and webhook tests passed with 432 assertions.
- PHP lint passed for 403 repository files. WPCS, JavaScript syntax, and diff checks passed.
- Browser fixtures passed at 1440 px and 390 px for new and saved configurations
  across all four providers. Eight intercepted submissions preserved the provider
  form markers, key action, and nonce. Browser checks covered credential visibility,
  removal confirmation, unsaved-change handling, and horizontal overflow.
- The full suite ran 2,192 tests and reported 37 errors and 14 failures. A separate
  run of committed baseline 207fd79 reproduced the same 51 failing test cases.
- Browser fixtures used synthetic data and isolated WordPress stubs. Live provider
  acceptance and Jay's WordPress review remain separate acceptance steps.

## Step 4 connection verification

The verification screen summarizes the selected provider and saved credential
presence without rendering stored usernames, passwords, or API tokens. SMTP
shows only the sending domain. API providers list the exact scope and limits of
their existing connection tests, with permission guidance for SMTP2GO and Live
server guidance for Postmark.

Results come from the existing connection-evidence service for the current
configuration. Passed, failed, stale, and unavailable states remain distinct;
legacy timestamps from successful sends are not presented as connection tests.
The latest explicit test result takes precedence over older evidence and is not
assigned an older timestamp. Failure guidance links back to provider settings.

Testing remains a nonce-protected native POST with the existing configuration
revision guard. JavaScript supplies pending feedback and prevents repeated
submission; browser back navigation restores the control. No test runs on page
load and this step sends no email. Continue is disabled until the existing
provider-verification navigation requirement is satisfied. No database,
provider, capability, or retention contracts change.

Step 4 validation: 89 focused tests passed with 663 assertions; PHP lint passed
for 405 source/test files. Full WPCS, JavaScript syntax, and diff checks passed.
Forty isolated browser fixture combinations covered five providers, four result
states, and desktop/mobile widths, plus busy-state and intercepted POST checks.
The full suite ran 2,196 tests with 37 errors and 14 failures; the same 51 failing
case names appear in the recorded baseline. Live WordPress/provider execution
and Jay's acceptance remain unverified.

### Review corrections: wizard initialization and completion evidence

The completion summary reads `ConnectionVerification::current()` for the active
configuration, just as step 4 does. It displays Passed, Failed, Stale (run a new
connection test), or No current verification. A legacy verified flag or accepted
test email alone cannot make this summary say the connection test passed.
Rendering the summary does not run a connection test or send mail.

JavaScript DOM doubles now support the initialization listeners and return only
selector-matching elements. Existing assertions remain intact. Added interaction
coverage exercises credential reveal, deferred initialization, pending feedback,
duplicate submission prevention, browser-back restoration, API credential actions,
and the unsaved-settings continuation guard.

Follow-up local validation: 55 JavaScript tests and 91 wizard/connection-evidence
PHP tests (682 assertions) passed. This supersedes the earlier JavaScript-pass
claim for the pre-fix wizard branch. Browser and live-provider acceptance were
not performed for this correction; isolated DOM and WordPress/database shims do
not establish those acceptance results.
