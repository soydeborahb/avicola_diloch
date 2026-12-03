---
name: wallet-ledger-audit
description: >-
  Enforces strict internal digital wallet rules, atomic MySQL ledger transactions,
  idempotency, balance reconciliation, and audit logging. Use this skill whenever
  designing, modifying, reviewing, or testing wallet schemas, credit/debit/redemption
  endpoints, balance calculations, or reconciliation jobs.
---

# Wallet Ledger & Audit Rules

Use this skill for all internal wallet operations (credits, loyalty rewards, redemptions, and administrative adjustments).

## Non-Negotiable Domain Boundaries

1. **No external top-ups or payment gateways**: Never integrate Stripe, PayPal, MercadoPago, Culqi, Niubiz, card forms, or external deposit webhooks.
2. **No P2P user-to-user transfers**: Never create endpoints or ledger types that move balance directly between two customer wallets.
3. **Append-only ledger (`ledger_entries`)**: Never `UPDATE` or `DELETE` posted ledger rows. Corrections must be explicit compensating entries (`ADJUSTMENT_CREDIT` or `ADJUSTMENT_DEBIT`) referencing the original entry ID and an audit reason.

## Mandatory Execution Procedure

When implementing or modifying any balance-changing operation:

1. **Require an `idempotency_key`**:
   - Every credit, debit, or redemption request must supply a deterministic or client-generated UUID `idempotency_key` (unique per wallet or globally unique in `ledger_entries`).
   - On duplicate key (`ER_DUP_ENTRY` / Prisma `P2002`), return the original recorded transaction safely without applying the delta again.
2. **Execute inside a single MySQL ACID transaction**:
   - Lock the target `wallet_accounts` row first using `SELECT ... FOR UPDATE` inside the database transaction.
   - Verify `wallet_accounts.status = 'ACTIVE'`.
   - For debits/redemptions (`DEBIT`, `REDEEM`, `EXPIRATION`, `ADJUSTMENT_DEBIT`), verify `current_balance >= amount` *after* acquiring the row lock. Never allow negative balances.
   - Insert the immutable row into `ledger_entries` with `balance_before`, `delta`, `balance_after`, `entry_type`, `reference_type`, `reference_id`, `idempotency_key`, `actor_user_id`, and `metadata` JSON.
   - Update `wallet_accounts.current_balance` and `wallet_accounts.version` (optimistic/monotonic version counter) in the same transaction.
3. **Use exact fixed-point arithmetic**:
   - Store monetary/point amounts as `BIGINT` minor units (e.g., cents) or `DECIMAL(14,2)` — never JavaScript `float`/`number` binary math without integer minor-unit conversion.
4. **Log audit & reconciliation evidence**:
   - Record sensitive administrative actions (manual credit/debit, wallet freeze/unfreeze, reconciliation runs) in `audit_logs` / `reconciliation_runs`.

## References & Verification Scripts

- Read [MySQL Ledger Invariants](./references/mysql-ledger-invariants.md) before writing wallet SQL or ORM transactions.
- Run [Reconciliation Check SQL](./scripts/reconcile-check.sql) against the MySQL database to verify that every wallet's `current_balance` equals `SUM(signed_delta)` from `ledger_entries`.

## Validation Checklist

Before marking wallet changes complete:
- [ ] Concurrent debit test confirms `SELECT ... FOR UPDATE` prevents double-spend / negative balance.
- [ ] Replaying the same `idempotency_key` returns the original result and creates zero extra `ledger_entries`.
- [ ] Reconciliation query returns 0 mismatched wallets.
- [ ] Zero external payment or P2P transfer code paths exist.
