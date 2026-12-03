# Security & RBAC Implementation Checklist

## 1. Environment & Secrets Hygiene

- `AUTH_SECRET`: minimum 32 random bytes (`openssl rand -base64 32`).
- Never prefix secret keys with `NEXT_PUBLIC_`.
- Never log `password`, `password_hash`, `AUTH_SECRET`, session tokens, or full `DATABASE_URL` strings.

## 2. Permission Matrix (Recommended Baseline)

| Permission | `CUSTOMER` | `OPERATOR` | `AUDITOR` | `ADMIN` |
| :--- | :---: | :---: | :---: | :---: |
| `wallet:read:own` | Yes | Yes | Yes | Yes |
| `wallet:read:any` | No | Yes | Yes | Yes |
| `wallet:redeem:own` | Yes | No | No | No |
| `wallet:credit:loyalty` | No | Yes | No | Yes |
| `wallet:redeem:assisted` | No | Yes | No | Yes |
| `wallet:adjust` | No | No | No | Yes |
| `wallet:freeze` | No | No | No | Yes |
| `audit:read` | No | No | Yes | Yes |
| `reconcile:run` | No | No | Read-only | Yes |
| `users:manage` | No | No | No | Yes |

## 3. HTTP Security Headers (`next.config`)

Configure response headers for production:
- `X-Content-Type-Options: nosniff`
- `X-Frame-Options: DENY`
- `Referrer-Policy: strict-origin-when-cross-origin`
- `Permissions-Policy: camera=(), microphone=(), geolocation=()`
- `Strict-Transport-Security` (when served behind HTTPS on Hostinger)

## 4. Preventing Common Wallet/Auth Pitfalls

- **IDOR**: Never trust `userId` or `walletId` from the request body for customer endpoints — always derive from the verified server session (`session.userId`).
- **Mass Assignment**: Pick explicit fields after Zod `.parse()`; never spread `req.json()` into ORM `.create()` or `.update()`.
- **Privilege Escalation**: Public signup must hardcode role `CUSTOMER`; only `ADMIN` can assign `OPERATOR`, `AUDITOR`, or `ADMIN`.
