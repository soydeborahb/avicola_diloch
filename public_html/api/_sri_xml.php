<?php
declare(strict_types=1);

if (basename((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === '_sri_xml.php') {
    http_response_code(403);
    exit('Acceso denegado.');
}

require_once __DIR__ . '/_google_wallet.php';

/**
 * Parsea un comprobante XML electrónico oficial del SRI Ecuador (<autorizacion> o <factura>).
 * Protegido contra XXE usando LIBXML_NONET.
 */
function parse_sri_invoice_xml(string $xmlContent): array
{
    $trimmed = trim($xmlContent);
    if ($trimmed === '') {
        throw new InvalidArgumentException('El archivo XML está vacío.');
    }
    if (strlen($trimmed) > 2_000_000) {
        throw new InvalidArgumentException('El XML supera el tamaño máximo permitido (2 MB).');
    }

    $prevErrors = libxml_use_internal_errors(true);
    libxml_clear_errors();

    $root = simplexml_load_string($trimmed, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
    if ($root === false) {
        libxml_use_internal_errors($prevErrors);
        throw new InvalidArgumentException('El archivo no es un XML válido.');
    }

    $factura = null;
    $numeroAutorizacion = '';

    if ($root->getName() === 'autorizacion') {
        $numeroAutorizacion = trim((string)($root->numeroAutorizacion ?? ''));
        $inner = trim((string)($root->comprobante ?? ''));
        if ($inner === '') {
            libxml_use_internal_errors($prevErrors);
            throw new InvalidArgumentException('El XML autorizado del SRI no contiene <comprobante>.');
        }
        // Algunos sistemas guardan entidades escapadas dentro de <comprobante>
        if (str_contains($inner, '&lt;factura')) {
            $inner = html_entity_decode($inner, ENT_QUOTES | ENT_XML1, 'UTF-8');
        }
        $factura = simplexml_load_string($inner, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
    } elseif ($root->getName() === 'factura') {
        $factura = $root;
    }

    libxml_use_internal_errors($prevErrors);

    if (!$factura instanceof SimpleXMLElement || $factura->getName() !== 'factura') {
        throw new InvalidArgumentException('El XML no corresponde a una factura electrónica del SRI (<factura>).');
    }

    $infoTrib = $factura->infoTributaria;
    $infoFact = $factura->infoFactura;
    if (!$infoTrib || !$infoFact) {
        throw new InvalidArgumentException('Faltan nodos <infoTributaria> o <infoFactura> en el XML.');
    }

    $claveAcceso = trim((string)($infoTrib->claveAcceso ?? $numeroAutorizacion));
    if ($claveAcceso === '') {
        throw new InvalidArgumentException('La factura XML no contiene <claveAcceso>.');
    }

    $estab = trim((string)($infoTrib->estab ?? '001'));
    $ptoEmi = trim((string)($infoTrib->ptoEmi ?? '001'));
    $sec = trim((string)($infoTrib->secuencial ?? '000000001'));
    $invoiceNumber = "{$estab}-{$ptoEmi}-{$sec}";

    $rawDate = trim((string)($infoFact->fechaEmision ?? ''));
    $issueDate = gmdate('Y-m-d');
    if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $rawDate, $m)) {
        $issueDate = "{$m[3]}-{$m[2]}-{$m[1]}";
    } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDate)) {
        $issueDate = $rawDate;
    }

    $buyerTaxId = trim((string)($infoFact->identificacionComprador ?? ''));
    $buyerName = trim((string)($infoFact->razonSocialComprador ?? ''));
    $totalFloat = (float)str_replace(',', '.', (string)($infoFact->importeTotal ?? '0'));
    $totalCents = (int)round($totalFloat * 100);

    if ($totalCents <= 0) {
        throw new InvalidArgumentException('El importeTotal de la factura SRI debe ser mayor a $0.00.');
    }

    $items = [];
    if ($factura->detalles && $factura->detalles->detalle) {
        foreach ($factura->detalles->detalle as $det) {
            $qty = (float)str_replace(',', '.', (string)($det->cantidad ?? '1'));
            $unitPrice = (float)str_replace(',', '.', (string)($det->precioUnitario ?? '0'));
            $lineTotal = (float)str_replace(',', '.', (string)($det->precioTotalSinImpuesto ?? ($qty * $unitPrice)));
            $items[] = [
                'code' => mb_substr(trim((string)($det->codigoPrincipal ?? '')), 0, 48),
                'name' => mb_substr(trim((string)($det->descripcion ?? 'Producto')), 0, 160),
                'quantity' => $qty > 0 ? $qty : 1.0,
                'unitPriceCents' => max(0, (int)round($unitPrice * 100)),
                'totalCents' => max(0, (int)round($lineTotal * 100)),
            ];
        }
    }

    if ($items === []) {
        $items[] = [
            'code' => 'SRI',
            'name' => 'Factura SRI ' . $invoiceNumber,
            'quantity' => 1.0,
            'unitPriceCents' => $totalCents,
            'totalCents' => $totalCents,
        ];
    }

    return [
        'claveAcceso' => substr($claveAcceso, 0, 49),
        'invoiceNumber' => substr($invoiceNumber, 0, 32),
        'issueDate' => $issueDate,
        'buyerTaxId' => substr($buyerTaxId, 0, 20),
        'buyerName' => mb_substr($buyerName, 0, 140),
        'totalCents' => $totalCents,
        'items' => $items,
    ];
}

function tax_id_base(string $raw): string
{
    $d = preg_replace('/\D+/', '', $raw) ?? '';
    if (strlen($d) === 13 && str_ends_with($d, '001')) {
        return substr($d, 0, 10);
    }
    return $d;
}

function tax_ids_match(string $a, string $b): bool
{
    $ba = tax_id_base($a);
    $bb = tax_id_base($b);
    return $ba !== '' && $ba === $bb;
}

function is_consumidor_final(string $raw): bool
{
    $d = preg_replace('/\D+/', '', $raw) ?? '';
    return $d === '' || $d === '9999999999999' || $d === '9999999999';
}

/**
 * Registra atómicamente una factura XML del SRI en MySQL (compras, ítems, puntos e ingreso contable).
 */
function commit_sri_invoice(
    PDO $pdo,
    array $parsed,
    int $branchId,
    int $actorUserId,
    ?string $overrideCustomerCode,
    int $minPurchaseCents,
    int $pointsPerCard
): array {
    $clave = $parsed['claveAcceso'];
    $idempotencyKey = 'SRI:' . $clave;

    $pdo->beginTransaction();
    try {
        // 1. Idempotencia estricta por clave de acceso SRI (evita subir la misma factura 2 veces)
        $dupSt = $pdo->prepare('SELECT id, wallet_id, points_awarded, note, amount_cents FROM purchases WHERE sri_access_key = ? OR idempotency_key = ? LIMIT 1');
        $dupSt->execute([$clave, $idempotencyKey]);
        $existing = $dupSt->fetch();
        if ($existing) {
            $wBal = $pdo->prepare('SELECT current_balance, account_code FROM wallet_accounts WHERE id = ? LIMIT 1');
            $wBal->execute([(int)$existing['wallet_id']]);
            $wRow = $wBal->fetch();
            $pdo->commit();
            return [
                'replayed' => true,
                'invoiceNumber' => $parsed['invoiceNumber'],
                'claveAcceso' => $clave,
                'accountCode' => $wRow ? $wRow['account_code'] : null,
                'pointsAwarded' => (int)$existing['points_awarded'],
                'pointsAfter' => $wRow ? (int)$wRow['current_balance'] : 0,
                'note' => 'Factura SRI ya registrada anteriormente',
                'totalCents' => (int)$existing['amount_cents'],
            ];
        }

        // 2. Verificar sucursal activa
        $bSt = $pdo->prepare('SELECT id, name FROM branches WHERE id = ? AND is_active = 1 LIMIT 1');
        $bSt->execute([$branchId]);
        $branch = $bSt->fetch();
        if (!$branch) {
            $pdo->rollBack();
            throw new RuntimeException('Sucursal no encontrada o inactiva.', 404);
        }

        // 3. Localizar cliente: primero por código QR si fue provisto; si no, por Cédula/RUC del XML (<identificacionComprador>)
        $wallet = null;
        $usedQrOverride = ($overrideCustomerCode !== null && trim($overrideCustomerCode) !== '');
        if ($usedQrOverride) {
            $code = normalize_customer_code($overrideCustomerCode);
            $wSt = $pdo->prepare(
                'SELECT w.id, w.user_id, w.account_code, w.current_balance, w.version, w.status,
                        u.tax_id AS user_tax_id, u.full_name AS user_full_name
                 FROM wallet_accounts w
                 INNER JOIN users u ON u.id = w.user_id
                 WHERE w.account_code = ?
                 FOR UPDATE'
            );
            $wSt->execute([$code]);
            $wallet = $wSt->fetch();
        } elseif (!is_consumidor_final($parsed['buyerTaxId'])) {
            $baseTax = tax_id_base($parsed['buyerTaxId']);
            $rucTax = strlen($baseTax) === 10 ? ($baseTax . '001') : $baseTax;
            $wSt = $pdo->prepare(
                'SELECT w.id, w.user_id, w.account_code, w.current_balance, w.version, w.status,
                        u.tax_id AS user_tax_id, u.full_name AS user_full_name
                 FROM wallet_accounts w
                 INNER JOIN users u ON u.id = w.user_id
                 WHERE u.tax_id IN (?, ?, ?)
                 LIMIT 1
                 FOR UPDATE'
            );
            $wSt->execute([$parsed['buyerTaxId'], $baseTax, $rucTax]);
            $wallet = $wSt->fetch();
        }

        if (!$wallet) {
            $pdo->rollBack();
            $hint = $parsed['buyerTaxId'] !== '' ? "cédula/RUC {$parsed['buyerTaxId']}" : 'consumidor final';
            throw new RuntimeException("No se encontró tarjeta Diloch asociada ({$hint}). Escanea el QR del cliente para asociar esta factura.", 404);
        }

        // Validación antifraude: si se escaneó un QR y la factura trae cédula/RUC real, debe coincidir con la tarjeta
        if ($usedQrOverride && !is_consumidor_final($parsed['buyerTaxId'])) {
            $walletTax = trim((string)($wallet['user_tax_id'] ?? ''));
            if ($walletTax === '') {
                $pdo->rollBack();
                write_audit_log(
                    $actorUserId,
                    'SRI_XML_TAX_MISSING',
                    'PURCHASE',
                    $parsed['invoiceNumber'],
                    ['accountCode' => $wallet['account_code'], 'xmlTaxId' => $parsed['buyerTaxId'], 'xmlBuyer' => $parsed['buyerName']],
                    'SECURITY',
                    "Bloqueado XML {$parsed['invoiceNumber']}: tarjeta {$wallet['account_code']} sin cédula para validar {$parsed['buyerTaxId']}",
                    $branchId
                );
                throw new RuntimeException(
                    "La tarjeta {$wallet['account_code']} ({$wallet['user_full_name']}) no tiene cédula/RUC registrada en su perfil para validar esta factura de {$parsed['buyerName']} ({$parsed['buyerTaxId']}). Pídele que registre su cédula en Mi perfil; no se agregó punto.",
                    409
                );
            }
            if (!tax_ids_match($walletTax, $parsed['buyerTaxId'])) {
                $pdo->rollBack();
                write_audit_log(
                    $actorUserId,
                    'SRI_XML_TAX_MISMATCH',
                    'PURCHASE',
                    $parsed['invoiceNumber'],
                    ['accountCode' => $wallet['account_code'], 'walletTaxId' => $walletTax, 'xmlTaxId' => $parsed['buyerTaxId'], 'xmlBuyer' => $parsed['buyerName']],
                    'SECURITY',
                    "Bloqueado XML {$parsed['invoiceNumber']}: cédula {$parsed['buyerTaxId']} no coincide con {$wallet['account_code']} ({$walletTax})",
                    $branchId
                );
                throw new RuntimeException(
                    "La cédula/RUC de la factura ({$parsed['buyerTaxId']} · {$parsed['buyerName']}) NO coincide con la registrada en la tarjeta {$wallet['account_code']} ({$walletTax}). No se acreditó ningún punto.",
                    409
                );
            }
        }

        if ($wallet['status'] !== 'ACTIVE') {
            $pdo->rollBack();
            throw new RuntimeException("La tarjeta {$wallet['account_code']} está {$wallet['status']}.", 409);
        }

        $walletId = (int)$wallet['id'];
        $balanceBefore = (int)$wallet['current_balance'];
        $balanceAfter = $balanceBefore;

        $pChk = $pdo->prepare('SELECT id FROM redemptions WHERE wallet_id = ? AND status = "PENDING_PICKUP" LIMIT 1');
        $pChk->execute([$walletId]);
        $hasPending = (bool)$pChk->fetch();

        $pointsAwarded = 0;
        $note = '';
        $ledgerEntryId = null;
        $amountCents = (int)$parsed['totalCents'];

        if ($balanceBefore >= $pointsPerCard || $hasPending) {
            $note = 'Tarjeta llena: canjea tu premio';
        } elseif ($amountCents >= $minPurchaseCents) {
            $pointsAwarded = 1;
            $balanceAfter = $balanceBefore + 1;

            $insL = $pdo->prepare(
                'INSERT INTO ledger_entries (wallet_id, direction, entry_type, amount, balance_before, balance_after, idempotency_key, reference_type, reference_id, description, actor_user_id, metadata)
                 VALUES (?, "CREDIT", "LOYALTY_EARN", 1, ?, ?, ?, "SRI_INVOICE", ?, ?, ?, ?)'
            );
            $insL->execute([
                $walletId,
                $balanceBefore,
                $balanceAfter,
                $idempotencyKey,
                $parsed['invoiceNumber'],
                sprintf('Factura SRI %s en %s ($%.2f)', $parsed['invoiceNumber'], $branch['name'], $amountCents / 100),
                $actorUserId,
                json_encode(['claveAcceso' => $clave, 'branchId' => $branchId, 'amountCents' => $amountCents], JSON_UNESCAPED_UNICODE),
            ]);
            $ledgerEntryId = (int)$pdo->lastInsertId();

            $pdo->prepare('UPDATE wallet_accounts SET current_balance = ?, version = version + 1 WHERE id = ? AND version = ?')
                ->execute([$balanceAfter, $walletId, (int)$wallet['version']]);
        } else {
            $note = 'Menos de $' . number_format($minPurchaseCents / 100, 0);
        }

        $mainItem = $parsed['items'][0];
        $summaryProd = count($parsed['items']) > 1
            ? mb_substr($mainItem['name'] . ' (+' . (count($parsed['items']) - 1) . ' más)', 0, 120)
            : mb_substr($mainItem['name'], 0, 120);
        $totalUnits = 0;
        foreach ($parsed['items'] as $it) {
            $totalUnits += max(1, (int)round($it['quantity']));
        }

        $insP = $pdo->prepare(
            'INSERT INTO purchases (wallet_id, branch_id, product_id, product_name, quantity, amount_cents, points_awarded, note, source, sri_access_key, invoice_number, customer_tax_id, idempotency_key, ledger_entry_id, processed_by_user_id)
             VALUES (?, ?, NULL, ?, ?, ?, ?, ?, "XML_SRI", ?, ?, ?, ?, ?, ?)'
        );
        $insP->execute([
            $walletId,
            $branchId,
            $summaryProd,
            max(1, $totalUnits),
            $amountCents,
            $pointsAwarded,
            $note,
            $clave,
            $parsed['invoiceNumber'],
            $parsed['buyerTaxId'] ?: null,
            $idempotencyKey,
            $ledgerEntryId,
            $actorUserId,
        ]);
        $purchaseId = (int)$pdo->lastInsertId();

        $insItem = $pdo->prepare(
            'INSERT INTO purchase_items (purchase_id, product_code, product_name, quantity, unit_price_cents, total_cents)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        foreach ($parsed['items'] as $it) {
            $insItem->execute([
                $purchaseId,
                $it['code'],
                $it['name'],
                $it['quantity'],
                $it['unitPriceCents'],
                $it['totalCents'],
            ]);
        }

        // Asiento contable automático con la fecha y total real de la factura SRI
        $accRows = $pdo->query('SELECT id, code FROM accounting_accounts WHERE code IN ("101", "401")')->fetchAll();
        $accMap = [];
        foreach ($accRows as $ar) {
            $accMap[$ar['code']] = (int)$ar['id'];
        }
        if (isset($accMap['101'], $accMap['401'])) {
            $insJ = $pdo->prepare(
                'INSERT INTO journal_entries (entry_date, entry_kind, branch_id, reference, description, amount_cents, status, created_by_user_id)
                 VALUES (?, "INCOME", ?, ?, ?, ?, "POSTED", ?)'
            );
            $jDesc = sprintf('Factura SRI %s (%s) - %s', $parsed['invoiceNumber'], $wallet['account_code'], $summaryProd);
            $insJ->execute([$parsed['issueDate'], $branchId, $parsed['invoiceNumber'], mb_substr($jDesc, 0, 255), $amountCents, $actorUserId]);
            $jId = (int)$pdo->lastInsertId();

            $insJL = $pdo->prepare('INSERT INTO journal_lines (journal_entry_id, account_id, debit_cents, credit_cents, memo) VALUES (?, ?, ?, ?, ?)');
            $insJL->execute([$jId, $accMap['101'], $amountCents, 0, 'Ingreso Factura SRI ' . $parsed['invoiceNumber']]);
            $insJL->execute([$jId, $accMap['401'], 0, $amountCents, mb_substr($summaryProd, 0, 160)]);
        }

        $pdo->commit();

        // Si el cliente se registró rápido solo con Cédula + Correo, enriquecer su nombre desde la factura SRI
        try {
            $buyerName = trim((string)($parsed['buyerName'] ?? ''));
            if ($buyerName !== '' && stripos($buyerName, 'CONSUMIDOR FINAL') === false) {
                $uSt = $pdo->prepare('SELECT id, full_name FROM users WHERE id = ? LIMIT 1');
                $uSt->execute([(int)$wallet['user_id']]);
                $uRow = $uSt->fetch();
                if ($uRow && str_starts_with((string)$uRow['full_name'], 'Cliente ')) {
                    $formattedName = mb_convert_case(mb_strtolower($buyerName, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
                    $pdo->prepare('UPDATE users SET full_name = ? WHERE id = ?')
                        ->execute([mb_substr($formattedName, 0, 140), (int)$uRow['id']]);
                }
            }
        } catch (Throwable) {
            // No bloquear la acreditación si falla el enriquecimiento de nombre
        }

        gw_sync_wallet_pass($pdo, $walletId, false);
        if ($pointsAwarded > 0) {
            notify_customer_point_earned($pdo, $walletId, $pointsAwarded, $balanceAfter, $pointsPerCard, (string)$branch['name'], $amountCents);
            process_pending_referral_bonus($pdo, $walletId, $purchaseId, $actorUserId, $pointsPerCard);
        }

        write_audit_log(
            $actorUserId,
            'SRI_XML_IMPORTED',
            'PURCHASE',
            (string)$purchaseId,
            [
                'invoiceNumber' => $parsed['invoiceNumber'],
                'claveAcceso' => $clave,
                'amountCents' => $amountCents,
                'pointsAwarded' => $pointsAwarded,
                'itemsCount' => count($parsed['items']),
            ],
            'TRANSACTION',
            sprintf('Importó XML SRI %s ($%.2f) -> %s (+%d pt)', $parsed['invoiceNumber'], $amountCents / 100, $wallet['account_code'], $pointsAwarded),
            $branchId
        );

        return [
            'replayed' => false,
            'purchaseId' => $purchaseId,
            'invoiceNumber' => $parsed['invoiceNumber'],
            'claveAcceso' => $clave,
            'accountCode' => $wallet['account_code'],
            'pointsAwarded' => $pointsAwarded,
            'pointsAfter' => $balanceAfter,
            'note' => $note,
            'totalCents' => $amountCents,
            'itemsCount' => count($parsed['items']),
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
