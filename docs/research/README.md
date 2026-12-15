# Research

This directory contains studies, pinned source corpora, review records, and
reproduction tools. Their findings describe the recorded versions. Use the
[rule reference](../rules/README.md) for current behavior and configuration.

Research hypotheses are not adopted quality rules. Research checks collect
evidence separately from violations and do not fail the quality check. See the
[research report schema](../QUALITY_REPORT_JSON.md#separate-research-json).

## Studies and corpora

- [Boolean arguments and single-pass loops](boolean-calls-and-loops.md) compares Laravel, Symfony and Orchid.
- [Soda 2.3](standard-2.3/README.md) checks signature ownership and replays seven pinned projects.
- [Standard rules](standard-rules/README.md) checks the 111 rules from 2.1 for conflicting advice and false positives.
- [Laravel changes](laravel-changes/README.md) compares both sides of 18 merged changes across five framework branches.
- [Readability calibration](readability-calibration/README.md) compares policies against Soda and pinned Laravel sources.
- [Explicit behavior](explicit-behavior/README.md) records source cases and counterexamples.
- [Laravel audit](laravel-audit/README.md) records findings reviewed against framework sources.
- [Package audit](laravel-packagist/README.md) records findings across installed packages.
- [Sandbox audit](sandbox-audit/README.md) records a pinned application review.

## Methods

- [Rule research](../RULE_RESEARCH.md) records selection criteria and adoption decisions.
- [Research metrics](../RESEARCH_METRICS.md) describes cognitive complexity, cohesion, and measurement limits.

Pinned corpora, frozen detector snapshots, and reproduction tools support the
verification tests. Preserve their recorded scope and limitations when reviewing
the results.
