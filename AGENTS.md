# FurnishMe engineering rules

- Keep procedural PHP page controllers and HTML in `public/`, shared request and business logic in `app/`, and reusable templates in `components/`. Keep operator commands in `scripts/`, fixtures in `tests/`, and schema and seeds in `database/`.
- Use focused, UTF-8/LF edits. Preserve third-party assets. Explain transaction contracts, lock ordering, retry identity and ambiguous outcomes in comments where the code alone is insufficient.
- Enforce authorization, ownership and CSRF server-side. Use PDO prepared statements, strict SQL and existing time semantics. Keep credentials, live records, uploads, logs and session data out of source packages. Serve only `public/`.
- Preserve exact cents, order snapshots, customer-scoped checkout replay and cart revisions. Keep fulfilment, payments, refunds and inventory independent. Cancellation restores stock atomically. Automatic movement logging is configurable. Cash Activity uses its approved tracking boundary.
- Keep transaction ownership and established lock order. Reconcile uncertain commits using durable identifiers and a fresh read. Preserve retry tokens and potentially referenced uploads. Require evidence before treating an unconfirmed outcome as failed or successful.
- Consult the [testing guide](docs/testing.md) before running commands. Verify the endpoint, canonical data directory, schema and account before any disposable database writes. Use synthetic rows, separate maintenance and runtime accounts, and a distinct observer when lock diagnostics require it.
- Preserve laptop, tablet and mobile layouts, keyboard focus, native form fallbacks and print documents. Check the affected routes and relevant stylesheet versions.
- Separate source inspection, simulations, real HTTP and MariaDB evidence, browser checks and historical results. Record failed or skipped prerequisites and exact changed paths.
- Inspect Git status before changing files. Preserve all unrelated edits. Stage, commit or publish only after explicit authorization and verify the exact approved paths.
