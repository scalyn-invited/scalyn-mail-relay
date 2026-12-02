# Audit filter bounded-read review evidence

PR #85 follow-up to review of `5c3ca086dce7c64370fab427c394095810483b65`.

Filtered pages examine at most ten batches of 100 candidates per request. SQL
first narrows stored columns; source/outcome still use the allowlisted projection.
A budget stop returns the last examined ID as an exclusive continuation cursor,
even when the page is empty or short. A full page with a matching lookahead keeps
the last displayed ID as its cursor so no matching row is skipped. A short batch
proves exhaustion. A nonzero cursor means older candidates may remain, not that
another match is guaranteed. Use Older events to continue; an empty page does not
claim that the entire retained history has no matches.

Filtered reads check native query() for false before reading last_result, reject
non-descending/invalid IDs, and restore the caller's error suppression policy in
finally. Public errors have fixed text and no private exception chain. The
unfiltered single-page reader remains outside this focused correction.

Focused regressions in `tests/unit/AuditBoundedReadTest.php` cover 100,000
nonmatches (10 SELECTs / 1,000 fetched candidates), sparse matches across budget
boundaries, exactly 200 combined-filter matches across 20 pages, stale matching
and nonmatching results, invalid cursor progress, exceptions and suppression.
`tests/integration/audit-filter-read-wpdb.php` additionally uses native wpdb's
no-connect early-false path, get-result state and print_error/suppress_errors:

    php -n tests/integration/audit-filter-read-wpdb.php WORDPRESS_ROOT

Preparation and successful driver results are shims. No SQL connection, live
WordPress acceptance, provider requests, mail or deployment are part of these
regressions. Query counts are bounds in synthetic fixtures, not latency claims.

Audit repository and one empty-state sentence are affected. No schema, shared
interface, capability, dependency, retention or mail lifecycle changes. Jay owns
review/acceptance. Revert this follow-up commit to roll back; no data migration.
