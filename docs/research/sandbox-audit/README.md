# Sandbox corpus fixtures

These records pin the Sandbox source files and reviewed diagnostics used by
`SandboxAuditCorpusTest`. They describe that source version and rule selection,
not the latest upstream project.

- `sources.json`: file paths, SHA-256 hashes and the parent Eloquent contract.
- `findings.json`: diagnostic records and source evidence.
- `resolved.json`: corrected false positives and their regression coverage.
- `policy-changes.json`: findings removed by a change of standard policy.
- `module-edges.json`: type references supporting namespace dependency cycles.

## Reproduce

For an exact replay, use [the recorded analyzer and tests](https://github.com/cosmira/soda/tree/7ea487e394e1fb6842b5c8085eda1aa2c795300a) with the pinned sources. Keep Laravel Framework 13.18.1 discoverable through Composer's `vendor/composer/installed.json` and PSR-4 paths. Source hashes alone cannot reproduce inherited contracts when the framework is missing.

The current test verifies the historical records against the source manifest. It then compares the installed sources with the [reviewed Soda 2.3 diagnostics](../standard-2.3/README.md). The original ledger remains available for the recorded analyzer. Use the [paired comparison](../laravel-changes/README.md) to study changes across releases.

Provide the exact Sandbox checkout described by `sources.json`. From the
repository root:

```sh
SODA_SANDBOX_ROOT=/absolute/sandbox \
  vendor/bin/phpunit --filter SandboxAuditCorpusTest
```

The test verifies the file set, source hashes and diagnostic records. Without the
checkout, only the external-corpus comparison is explicitly skipped; record
integrity and standalone regression cases still run. Findings in this corpus
are expected policy violations, so a nonzero quality result is not itself a test
failure.

See [Laravel corpus fixtures](../laravel-audit/README.md) for package mappings and
[Analysis evidence](../../ANALYSIS_EVIDENCE.md) for evidence requirements.
