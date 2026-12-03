<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

verify_same_origin();

$action = (string)($_GET['action'] ?? 'summary');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$pdo = db();

if ($method === 'GET' && $action === 'summary') {
    require_permission('contabilidad.ver');

    $month = (string)($_GET['month'] ?? gmdate('Y-m'));
    if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
        $month = gmdate('Y-m');
    }
    $branchIdParam = (string)($_GET['branchId'] ?? 'ALL');
    $branchFilter = ctype_digit($branchIdParam) ? (int)$branchIdParam : null;

    $monthStart = $month . '-01';
    $monthEnd = gmdate('Y-m-t', strtotime($monthStart));

    $accounts = $pdo->query(
        'SELECT id, code, name, account_type, normal_balance FROM accounting_accounts WHERE is_active = 1 ORDER BY code ASC'
    )->fetchAll();

    $whereBranch = $branchFilter !== null ? ' AND j.branch_id = ?' : '';
    $paramsMonth = [$monthStart, $monthEnd];
    if ($branchFilter !== null) {
        $paramsMonth[] = $branchFilter;
    }

    $jSt = $pdo->prepare(
        "SELECT j.id, j.entry_date, j.entry_kind, j.branch_id, j.reference, j.description,
                j.amount_cents, j.status, j.created_at, b.name AS branch_name, u.email AS actor_email
         FROM journal_entries j
         LEFT JOIN branches b ON b.id = j.branch_id
         INNER JOIN users u ON u.id = j.created_by_user_id
         WHERE j.entry_date BETWEEN ? AND ?{$whereBranch}
         ORDER BY j.entry_date DESC, j.id DESC
         LIMIT 200"
    );
    $jSt->execute($paramsMonth);
    $entries = $jSt->fetchAll();

    $entryIds = array_map(static fn(array $r): int => (int)$r['id'], $entries);
    $linesByEntry = [];
    if ($entryIds !== []) {
        $placeholders = implode(',', array_fill(0, count($entryIds), '?'));
        $lSt = $pdo->prepare(
            "SELECT l.journal_entry_id, l.account_id, l.debit_cents, l.credit_cents, l.memo,
                    a.code AS account_code, a.name AS account_name
             FROM journal_lines l
             INNER JOIN accounting_accounts a ON a.id = l.account_id
             WHERE l.journal_entry_id IN ({$placeholders})
             ORDER BY l.id ASC"
        );
        $lSt->execute($entryIds);
        foreach ($lSt->fetchAll() as $line) {
            $eid = (int)$line['journal_entry_id'];
            $linesByEntry[$eid][] = $line;
        }
    }

    foreach ($entries as &$entry) {
        $entry['lines'] = $linesByEntry[(int)$entry['id']] ?? [];
    }
    unset($entry);

    // Balance general acumulado hasta fin del mes seleccionado (activos/pasivos/patrimonio) y resultado del mes
    $paramsUntil = [$monthEnd];
    if ($branchFilter !== null) {
        $paramsUntil[] = $branchFilter;
    }
    $balSt = $pdo->prepare(
        "SELECT a.id, a.code, a.name, a.account_type, a.normal_balance,
                COALESCE(SUM(l.debit_cents), 0) AS total_debit,
                COALESCE(SUM(l.credit_cents), 0) AS total_credit
         FROM accounting_accounts a
         LEFT JOIN journal_lines l ON l.account_id = a.id
         LEFT JOIN journal_entries j ON j.id = l.journal_entry_id
           AND j.status = 'POSTED'
           AND j.entry_date <= ?{$whereBranch}
         WHERE a.is_active = 1
         GROUP BY a.id, a.code, a.name, a.account_type, a.normal_balance
         ORDER BY a.code ASC"
    );
    $balSt->execute($paramsUntil);
    $accBalances = $balSt->fetchAll();

    // Resultado del mes (Ingresos vs Egresos del mes)
    $incSt = $pdo->prepare(
        "SELECT a.account_type,
                COALESCE(SUM(l.debit_cents), 0) AS total_debit,
                COALESCE(SUM(l.credit_cents), 0) AS total_credit
         FROM journal_lines l
         INNER JOIN journal_entries j ON j.id = l.journal_entry_id
         INNER JOIN accounting_accounts a ON a.id = l.account_id
         WHERE j.status = 'POSTED'
           AND j.entry_date BETWEEN ? AND ?{$whereBranch}
           AND a.account_type IN ('REVENUE', 'EXPENSE')
         GROUP BY a.account_type"
    );
    $incSt->execute($paramsMonth);
    $monthIncomeCents = 0;
    $monthExpenseCents = 0;
    foreach ($incSt->fetchAll() as $row) {
        if ($row['account_type'] === 'REVENUE') {
            $monthIncomeCents += ((int)$row['total_credit'] - (int)$row['total_debit']);
        } else {
            $monthExpenseCents += ((int)$row['total_debit'] - (int)$row['total_credit']);
        }
    }

    $assets = [];
    $liabilities = [];
    $equity = [];
    $totalAssets = 0;
    $totalLiabilities = 0;
    $totalEquity = 0;
    $accumIncome = 0;
    $accumExpense = 0;

    foreach ($accBalances as $ab) {
        $deb = (int)$ab['total_debit'];
        $cred = (int)$ab['total_credit'];
        $bal = $ab['normal_balance'] === 'DEBIT' ? ($deb - $cred) : ($cred - $deb);
        $item = [
            'code' => $ab['code'],
            'name' => $ab['name'],
            'balanceCents' => $bal,
        ];
        if ($ab['account_type'] === 'ASSET') {
            $assets[] = $item;
            $totalAssets += $bal;
        } elseif ($ab['account_type'] === 'LIABILITY') {
            $liabilities[] = $item;
            $totalLiabilities += $bal;
        } elseif ($ab['account_type'] === 'EQUITY') {
            $equity[] = $item;
            $totalEquity += $bal;
        } elseif ($ab['account_type'] === 'REVENUE') {
            $accumIncome += ($cred - $deb);
        } elseif ($ab['account_type'] === 'EXPENSE') {
            $accumExpense += ($deb - $cred);
        }
    }
    $retainedEarnings = $accumIncome - $accumExpense;
    $totalEquityWithNet = $totalEquity + $retainedEarnings;

    // Cuadro de caja del mes
    $cashInCents = 0;
    $cashOutCents = 0;
    foreach ($entries as $e) {
        if ($e['status'] !== 'POSTED') {
            continue;
        }
        if ($e['entry_kind'] === 'INCOME') {
            $cashInCents += (int)$e['amount_cents'];
        } elseif ($e['entry_kind'] === 'EXPENSE') {
            $cashOutCents += (int)$e['amount_cents'];
        }
    }

    $closuresSql = 'SELECT c.*, b.name AS branch_name, u.full_name AS closed_by_name
                    FROM cash_closures c
                    INNER JOIN branches b ON b.id = c.branch_id
                    INNER JOIN users u ON u.id = c.closed_by_user_id
                    WHERE c.closure_date BETWEEN ? AND ?';
    $cParams = [$monthStart, $monthEnd];
    if ($branchFilter !== null) {
        $closuresSql .= ' AND c.branch_id = ?';
        $cParams[] = $branchFilter;
    }
    $closuresSql .= ' ORDER BY c.closure_date DESC, c.id DESC LIMIT 31';
    $cSt = $pdo->prepare($closuresSql);
    $cSt->execute($cParams);
    $closures = $cSt->fetchAll();

    json_response(200, [
        'month' => $month,
        'accounts' => $accounts,
        'journalEntries' => $entries,
        'cashBox' => [
            'incomeCents' => $cashInCents,
            'expenseCents' => $cashOutCents,
            'netCashCents' => $cashInCents - $cashOutCents,
            'closures' => $closures,
        ],
        'incomeStatement' => [
            'incomeCents' => $monthIncomeCents,
            'expenseCents' => $monthExpenseCents,
            'netProfitCents' => $monthIncomeCents - $monthExpenseCents,
        ],
        'balanceSheet' => [
            'assets' => $assets,
            'liabilities' => $liabilities,
            'equity' => $equity,
            'retainedEarningsCents' => $retainedEarnings,
            'totalAssetsCents' => $totalAssets,
            'totalLiabilitiesCents' => $totalLiabilities,
            'totalEquityCents' => $totalEquityWithNet,
        ],
    ]);
}

if ($method === 'POST' && $action === 'entry') {
    $actor = require_permission('contabilidad.registrar');
    $body = read_json_body();

    $entryDate = trim((string)($body['entryDate'] ?? gmdate('Y-m-d')));
    $kind = strtoupper(trim((string)($body['entryKind'] ?? 'EXPENSE')));
    $branchId = isset($body['branchId']) && (int)$body['branchId'] > 0 ? (int)$body['branchId'] : null;
    $reference = trim((string)($body['reference'] ?? ''));
    $description = trim((string)($body['description'] ?? ''));
    $amountDollars = (float)($body['amountDollars'] ?? 0);
    $amountCents = (int)round($amountDollars * 100);
    $debitCode = trim((string)($body['debitAccountCode'] ?? ''));
    $creditCode = trim((string)($body['creditAccountCode'] ?? ''));

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $entryDate)) {
        json_error(400, 'Fecha contable inválida (YYYY-MM-DD).');
    }
    if (!in_array($kind, ['INCOME', 'EXPENSE', 'ADJUSTMENT'], true)) {
        json_error(400, 'Tipo de asiento inválido.');
    }
    if ($description === '' || $amountCents <= 0) {
        json_error(400, 'Ingresa una descripción y un monto mayor a $0.00.');
    }

    // Valores por defecto inteligentes si usan modo rápido Ingreso/Egreso
    if ($debitCode === '' || $creditCode === '') {
        if ($kind === 'INCOME') {
            $debitCode = '101'; // Caja General
            $creditCode = '402'; // Otros Ingresos
        } elseif ($kind === 'EXPENSE') {
            $debitCode = '502'; // Gastos Operativos
            $creditCode = '101'; // Caja General
        } else {
            json_error(400, 'Para un asiento de ajuste indica cuenta Debe y cuenta Haber.');
        }
    }
    if ($debitCode === $creditCode) {
        json_error(400, 'La cuenta Debe y la cuenta Haber deben ser distintas.');
    }

    $aSt = $pdo->prepare('SELECT id, code FROM accounting_accounts WHERE code IN (?, ?) AND is_active = 1');
    $aSt->execute([$debitCode, $creditCode]);
    $accMap = [];
    foreach ($aSt->fetchAll() as $row) {
        $accMap[$row['code']] = (int)$row['id'];
    }
    if (!isset($accMap[$debitCode], $accMap[$creditCode])) {
        json_error(404, 'Una de las cuentas contables seleccionadas no existe.');
    }

    $pdo->beginTransaction();
    try {
        $insJ = $pdo->prepare(
            'INSERT INTO journal_entries (entry_date, entry_kind, branch_id, reference, description, amount_cents, status, created_by_user_id)
             VALUES (?, ?, ?, ?, ?, ?, "POSTED", ?)'
        );
        $insJ->execute([
            $entryDate,
            $kind,
            $branchId,
            mb_substr($reference, 0, 64),
            mb_substr($description, 0, 255),
            $amountCents,
            $actor['id'],
        ]);
        $journalId = (int)$pdo->lastInsertId();

        $insL = $pdo->prepare(
            'INSERT INTO journal_lines (journal_entry_id, account_id, debit_cents, credit_cents, memo) VALUES (?, ?, ?, ?, ?)'
        );
        $insL->execute([$journalId, $accMap[$debitCode], $amountCents, 0, mb_substr($description, 0, 160)]);
        $insL->execute([$journalId, $accMap[$creditCode], 0, $amountCents, mb_substr($description, 0, 160)]);

        $pdo->commit();

        write_audit_log(
            $actor['id'],
            'ACCOUNTING_ENTRY_POSTED',
            'JOURNAL_ENTRY',
            (string)$journalId,
            ['kind' => $kind, 'amountCents' => $amountCents, 'debit' => $debitCode, 'credit' => $creditCode],
            'ACCOUNTING',
            sprintf('Asiento %s $%.2f: %s', $kind, $amountCents / 100, $description),
            $branchId
        );

        json_response(201, ['id' => $journalId, 'ok' => true]);
    } catch (Throwable) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        json_error(500, 'No se pudo registrar el asiento contable.');
    }
}

if ($method === 'POST' && $action === 'void') {
    $actor = require_permission('contabilidad.registrar');
    $body = read_json_body();
    $entryId = (int)($body['entryId'] ?? 0);
    if ($entryId <= 0) {
        json_error(400, 'Asiento inválido.');
    }

    $st = $pdo->prepare('SELECT id, status, branch_id, description, amount_cents FROM journal_entries WHERE id = ? LIMIT 1');
    $st->execute([$entryId]);
    $entry = $st->fetch();
    if (!$entry) {
        json_error(404, 'Asiento contable no encontrado.');
    }
    if ($entry['status'] === 'VOIDED') {
        json_response(200, ['ok' => true]);
    }

    $pdo->prepare('UPDATE journal_entries SET status = "VOIDED" WHERE id = ?')->execute([$entryId]);
    write_audit_log(
        $actor['id'],
        'ACCOUNTING_ENTRY_VOIDED',
        'JOURNAL_ENTRY',
        (string)$entryId,
        ['amountCents' => (int)$entry['amount_cents']],
        'ACCOUNTING',
        'Anuló asiento #' . $entryId . ': ' . $entry['description'],
        $entry['branch_id'] !== null ? (int)$entry['branch_id'] : null
    );

    json_response(200, ['ok' => true]);
}

if ($method === 'POST' && $action === 'cash_close') {
    $actor = require_permission('contabilidad.registrar');
    $body = read_json_body();

    $closureDate = trim((string)($body['closureDate'] ?? gmdate('Y-m-d')));
    $branchId = (int)($body['branchId'] ?? 0);
    $openingCents = (int)round(((float)($body['openingDollars'] ?? 0)) * 100);
    $countedCents = (int)round(((float)($body['countedDollars'] ?? 0)) * 100);
    $notes = trim((string)($body['notes'] ?? ''));

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $closureDate) || $branchId <= 0) {
        json_error(400, 'Fecha o sucursal inválida para cierre de caja.');
    }

    $sumSt = $pdo->prepare(
        'SELECT entry_kind, COALESCE(SUM(amount_cents), 0) AS total
         FROM journal_entries
         WHERE status = "POSTED" AND entry_date = ? AND branch_id = ?
         GROUP BY entry_kind'
    );
    $sumSt->execute([$closureDate, $branchId]);
    $inCents = 0;
    $outCents = 0;
    foreach ($sumSt->fetchAll() as $row) {
        if ($row['entry_kind'] === 'INCOME') {
            $inCents = (int)$row['total'];
        } elseif ($row['entry_kind'] === 'EXPENSE') {
            $outCents = (int)$row['total'];
        }
    }

    $expectedCents = $openingCents + $inCents - $outCents;
    $diffCents = $countedCents - $expectedCents;

    $ins = $pdo->prepare(
        'INSERT INTO cash_closures (closure_date, branch_id, opening_balance_cents, cash_income_cents, cash_expense_cents, expected_balance_cents, counted_balance_cents, difference_cents, notes, closed_by_user_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $ins->execute([
        $closureDate,
        $branchId,
        $openingCents,
        $inCents,
        $outCents,
        $expectedCents,
        $countedCents,
        $diffCents,
        mb_substr($notes, 0, 255),
        $actor['id'],
    ]);
    $closureId = (int)$pdo->lastInsertId();

    write_audit_log(
        $actor['id'],
        'CASH_CLOSURE_RECORDED',
        'CASH_CLOSURE',
        (string)$closureId,
        ['expectedCents' => $expectedCents, 'countedCents' => $countedCents, 'diffCents' => $diffCents],
        'ACCOUNTING',
        sprintf('Arqueo de caja %s: esperado $%.2f, contado $%.2f', $closureDate, $expectedCents / 100, $countedCents / 100),
        $branchId
    );

    json_response(201, ['id' => $closureId, 'differenceCents' => $diffCents]);
}

json_error(404, 'Acción contable no encontrada.');
