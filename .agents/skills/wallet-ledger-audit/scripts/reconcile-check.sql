-- Wallet Ledger Reconciliation & Integrity Audit Query (MySQL 8+)
-- Expected result in a healthy system: 0 rows returned from both queries.

-- 1. Check cached wallet balance vs. sum of immutable ledger entries
SELECT
  w.id AS wallet_id,
  w.user_id,
  w.current_balance AS cached_balance,
  COALESCE(SUM(
    CASE
      WHEN l.direction = 'CREDIT' THEN l.amount
      WHEN l.direction = 'DEBIT' THEN -l.amount
      ELSE 0
    END
  ), 0) AS computed_balance,
  (w.current_balance - COALESCE(SUM(
    CASE
      WHEN l.direction = 'CREDIT' THEN l.amount
      WHEN l.direction = 'DEBIT' THEN -l.amount
      ELSE 0
    END
  ), 0)) AS discrepancy
FROM wallet_accounts w
LEFT JOIN ledger_entries l ON l.wallet_id = w.id
GROUP BY w.id, w.user_id, w.current_balance
HAVING discrepancy <> 0 OR w.current_balance < 0;

-- 2. Check chain continuity (balance_after of row N == balance_before of row N+1)
WITH ordered_entries AS (
  SELECT
    id,
    wallet_id,
    balance_before,
    balance_after,
    LAG(balance_after) OVER (PARTITION BY wallet_id ORDER BY id ASC) AS prev_balance_after
  FROM ledger_entries
)
SELECT
  id,
  wallet_id,
  prev_balance_after,
  balance_before,
  balance_after
FROM ordered_entries
WHERE prev_balance_after IS NOT NULL
  AND prev_balance_after <> balance_before;
