-- Auditoría contable de libro mayor (MySQL 8 / MariaDB 10.6+)
-- Resultado esperado en un sistema sano: 0 filas en ambas consultas.

SELECT
  w.id AS wallet_id,
  w.account_code,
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
GROUP BY w.id, w.account_code, w.current_balance
HAVING discrepancy <> 0 OR w.current_balance < 0;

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
WHERE (prev_balance_after IS NOT NULL AND prev_balance_after <> balance_before)
   OR balance_before < 0
   OR balance_after < 0;
