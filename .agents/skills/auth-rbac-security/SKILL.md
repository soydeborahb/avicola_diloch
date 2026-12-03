---
name: auth-rbac-security
description: >-
  Enforces secure authentication, session/JWT handling, Role-Based Access Control
  (RBAC), input validation, and security audit logging. Use this skill when
  implementing login, registration, middleware, protected API routes, admin panels,
  or user/role management.
---

# Authentication, RBAC & Web Security

Use this skill whenever implementing or reviewing auth flows, session cookies, route guards, role permissions, or API input validation.

## Core Security Standards

1. **Authentication & Password Storage**:
   - Hash passwords using **Node.js `crypto.scrypt`** (per-user random salt + `crypto.timingSafeEqual`) or **Argon2id / bcryptjs** (cost >= 12), avoiding native C++ build tool issues across Windows and Hostinger. Never store plaintext or fast hashes (MD5/SHA).
   - Never leak whether an email exists on login failures (return generic invalid-credentials message).
   - Enforce rate limiting / lockout tracking on login attempts.
2. **Sessions / JWT**:
   - Store session or JWT tokens strictly in **`HttpOnly`, `Secure` (in production), `SameSite=Lax` (or `Strict`)** cookies — never in `localStorage` or `sessionStorage`.
   - Use server-side revocable sessions in MySQL (`user_sessions`) or short-lived signed JWTs (`HS256`/`EdDSA`) backed by `AUTH_SECRET` (>= 32 bytes random) plus session revocation check for privileged roles.
   - Rotate session identifiers upon login and privilege changes.
3. **RBAC Enforcement (Default Deny)**:
   - Every protected API handler and Server Action must verify authentication **and** explicit permission/role on the server — never rely solely on client-side UI hiding or Edge middleware alone.
   - Standard roles for this project:
     - `CUSTOMER`: read own profile, own wallet balance, own ledger history, create own internal redemption requests.
     - `OPERATOR` / `CASHIER`: look up customer wallet by code/email, issue authorized loyalty credits or process in-store redemptions (no manual ledger adjustments or role changes).
     - `AUDITOR`: read-only access to ledger entries, reconciliation runs, and audit logs (zero write mutations).
     - `ADMIN`: manage users/roles, freeze/unfreeze wallets, issue audited adjustments, run reconciliation.
4. **Input Validation & Output Safety**:
   - Validate all request bodies, query params, and route params with **Zod** schemas on the server before touching the database.
   - Reject negative/zero amounts, unexpected fields, or invalid `idempotency_key` formats with `400 Bad Request`.
   - Use parameterized ORM queries exclusively; never interpolate user input into raw SQL.
5. **Security Audit Trail (`audit_logs`)**:
   - Log login success/failure, logout, role changes, wallet freezes, manual adjustments, and permission denials with `actor_user_id`, `action`, `target_type`, `target_id`, `ip_address`, `user_agent`, and `created_at`.

## Reference

- Review [Security & RBAC Checklist](./references/security-checklist.md) before shipping any auth or admin feature.

## Validation Checklist

- [ ] Unauthenticated requests to protected routes return `401 Unauthorized`.
- [ ] Authenticated requests lacking required permission return `403 Forbidden` and write an `audit_logs` entry.
- [ ] Session cookie has `HttpOnly` and `SameSite=Lax` (plus `Secure` when `NODE_ENV=production`).
- [ ] Secrets (`AUTH_SECRET`, `DATABASE_URL`) never appear in client bundles (`NEXT_PUBLIC_*`) or logs.
