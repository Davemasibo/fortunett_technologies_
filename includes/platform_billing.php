<?php
/**
 * Platform billing — tenants paying FortuNett.
 *
 * ── The problem this file exists to fix ──────────────────────────────────────
 * There were two disconnected billing systems:
 *
 *   tenant_bills       written and displayed by billing.php (the tenant's own
 *                      page), settled by callback.php after an STK push
 *   platform_invoices  written by cron/monthly_billing.php, displayed by
 *                      super_admin/billing.php, and the ONLY thing
 *                      cron/check_suspensions.php looks at
 *
 * So a tenant could pay by STK, watch their bill go green, and still be
 * suspended that night — because the invoice the suspension engine cares about
 * was never touched. The super admin could not see the payment either, because
 * they were looking at the other table.
 *
 * platform_invoices is now the single source of truth. Everything that settles
 * money goes through applyPlatformPayment() below, whether it arrived by STK
 * push, by paybill C2B, or was marked paid by hand.
 *
 * Every entry point below calls ensurePlatformBillingSchema() first, which
 * repairs the 2026-07-26 platform-collections migration in place if it was
 * never applied. It is called inside the functions rather than at include time
 * because some callers require this file from inside a function body, where the
 * global $pdo is not in scope - passing null to a PDO-typed parameter would
 * turn a missing migration into a TypeError, which is worse than the bug it
 * fixes. The guard is static, so calling it from all three costs one query.
 */

require_once __DIR__ . '/schema_guard.php';
require_once __DIR__ . '/trial_billing.php';
require_once __DIR__.'/router_billing.php';
require_once __DIR__.'/sms_billing.php';
require_once __DIR__.'/invoice_carryovers.php';

/**
 * A tenant's permanent paybill reference, e.g. "FN5".
 * Short on purpose — it gets read out over the phone and typed at a till.
 */
function platformBillingCode(PDO $pdo, int $tenantId): string
{
    ensurePlatformBillingSchema($pdo);

    try {
        $st = $pdo->prepare("SELECT platform_billing_code FROM tenants WHERE id = ? LIMIT 1");
        $st->execute([$tenantId]);
        $code = trim((string)$st->fetchColumn());
        if ($code !== '') {
            return strtoupper($code);
        }
        // Column missing or not back-filled — derive and persist it
        $code = 'FN' . $tenantId;
        try {
            $pdo->prepare("UPDATE tenants SET platform_billing_code = ? WHERE id = ?")->execute([$code, $tenantId]);
        } catch (Throwable $_e) {}
        return $code;
    } catch (Throwable $_e) {
        return 'FN' . $tenantId;
    }
}

/**
 * Does this BillRefNumber belong to platform billing rather than an end
 * customer? Returns the tenant id, or null to let normal client matching run.
 *
 * Accepts the short code ("FN5") or a full invoice number ("INV-2026-07-5"),
 * because operators paste invoice numbers out of habit.
 */
function resolvePlatformBillingRef(PDO $pdo, string $ref): ?int
{
    $ref = strtoupper(trim($ref));
    if ($ref === '') {
        return null;
    }

    try {
        $st = $pdo->prepare("SELECT id FROM tenants WHERE UPPER(platform_billing_code) = ? LIMIT 1");
        $st->execute([$ref]);
        if ($id = $st->fetchColumn()) {
            return (int)$id;
        }
    } catch (Throwable $_e) { /* column may not exist yet */ }

    // Full invoice number
    try {
        $st = $pdo->prepare("SELECT tenant_id FROM platform_invoices WHERE UPPER(invoice_number) = ? LIMIT 1");
        $st->execute([$ref]);
        if ($id = $st->fetchColumn()) {
            return (int)$id;
        }
    } catch (Throwable $_e) {}

    return null;
}

/**
 * Record money received from a tenant and apply it to their invoices.
 *
 * Oldest invoice first, part-payments allowed, surplus left as credit against
 * the next invoice generated. Idempotent on $receipt so a replayed M-Pesa
 * callback cannot double-credit.
 *
 * @return array{ok:bool,message:string,payment_id:?int,allocated:float,reactivated:bool}
 */
function applyPlatformPayment(
    PDO    $pdo,
    int    $tenantId,
    float  $amount,
    string $receipt,
    string $phone   = '',
    string $billRef = '',
    string $source  = 'c2b',
    string $raw     = ''
): array {
    ensurePlatformBillingSchema($pdo);

    $out = ['ok' => false, 'message' => '', 'payment_id' => null, 'allocated' => 0.0, 'reactivated' => false];

    if ($amount <= 0) {
        $out['message'] = 'Amount must be positive';
        return $out;
    }

    // ── Idempotency ───────────────────────────────────────────────────────────
    if ($receipt !== '') {
        try {
            $dup = $pdo->prepare("SELECT id FROM platform_payments WHERE mpesa_receipt = ? LIMIT 1");
            $dup->execute([$receipt]);
            if ($existing = $dup->fetchColumn()) {
                $out['ok']         = true;
                $out['payment_id'] = (int)$existing;
                $out['message']    = 'Already recorded';
                return $out;
            }
        } catch (Throwable $_e) { /* table may not exist yet */ }
    }

    try {
        $ins = $pdo->prepare("
            INSERT INTO platform_payments
                (tenant_id, amount, allocated, phone, mpesa_receipt, bill_ref, source, raw_callback, paid_at)
            VALUES (?, ?, 0, ?, ?, ?, ?, ?, NOW())
        ");
        $ins->execute([
            $tenantId, $amount, $phone ?: null,
            $receipt ?: null, $billRef ?: null, $source, $raw ?: null,
        ]);
        $paymentId = (int)$pdo->lastInsertId();
    } catch (Throwable $e) {
        $out['message'] = 'Could not record payment: ' . $e->getMessage();
        error_log('applyPlatformPayment insert: ' . $e->getMessage());
        return $out;
    }

    $out['payment_id'] = $paymentId;

    // ── Allocate oldest-first ────────────────────────────────────────────────
    $remaining = $amount;
    try {
        $open = $pdo->prepare("
            SELECT id, total_due, COALESCE(amount_paid,0) AS amount_paid
            FROM platform_invoices
            WHERE tenant_id = ? AND status <> 'paid'
            ORDER BY billing_period ASC, id ASC
        ");
        $open->execute([$tenantId]);

        $allocSt = $pdo->prepare("INSERT INTO platform_payment_allocations (payment_id, invoice_id, amount) VALUES (?, ?, ?)");
        $updSt   = $pdo->prepare("
            UPDATE platform_invoices
            SET amount_paid = ?,
                status      = ?,
                paid_at     = CASE WHEN ? = 'paid' THEN NOW() ELSE paid_at END,
                payment_method = ?,
                transaction_ref = COALESCE(NULLIF(transaction_ref,''), ?)
            WHERE id = ?
        ");

        foreach ($open->fetchAll(PDO::FETCH_ASSOC) as $inv) {
            if ($remaining <= 0.004) break;

            $balance = round((float)$inv['total_due'] - (float)$inv['amount_paid'], 2);
            if ($balance <= 0) continue;

            $apply    = min($remaining, $balance);
            $newPaid  = round((float)$inv['amount_paid'] + $apply, 2);
            $isSettled = $newPaid + 0.004 >= (float)$inv['total_due'];
            $status   = $isSettled ? 'paid' : 'pending';

            $updSt->execute([
                $newPaid, $status, $status,
                $source === 'stk' ? 'mpesa_stk' : ($source === 'manual' ? 'manual' : 'mpesa_paybill'),
                $receipt ?: null,
                $inv['id'],
            ]);
            $allocSt->execute([$paymentId, $inv['id'], $apply]);

            $remaining = round($remaining - $apply, 2);
        }

        $allocated = round($amount - $remaining, 2);
        $pdo->prepare("UPDATE platform_payments SET allocated = ? WHERE id = ?")->execute([$allocated, $paymentId]);
        $out['allocated'] = $allocated;

    } catch (Throwable $e) {
        $out['message'] = 'Recorded but allocation failed: ' . $e->getMessage();
        error_log('applyPlatformPayment allocate: ' . $e->getMessage());
        return $out;
    }

    // ── Reactivate if nothing is outstanding any more ────────────────────────
    try {
        $owe = $pdo->prepare("SELECT COUNT(*) FROM platform_invoices WHERE tenant_id = ? AND status <> 'paid'");
        $owe->execute([$tenantId]);
        if ((int)$owe->fetchColumn() === 0) {
            $st = $pdo->prepare("SELECT status FROM tenants WHERE id = ? LIMIT 1");
            $st->execute([$tenantId]);
            if (in_array($st->fetchColumn(), ['suspended', 'expired'], true)) {
                $pdo->prepare("
                    UPDATE tenants SET status = 'active', suspended_at = NULL, suspended_reason = NULL WHERE id = ?
                ")->execute([$tenantId]);
                $out['reactivated'] = true;
            }
        }
    } catch (Throwable $e) {
        error_log('applyPlatformPayment reactivate: ' . $e->getMessage());
    }

    $out['ok'] = true;
    $credit    = round($amount - $out['allocated'], 2);
    $out['message'] = 'KSH ' . number_format($out['allocated'], 2) . ' applied'
                    . ($credit > 0 ? ', KSH ' . number_format($credit, 2) . ' left as credit' : '')
                    . ($out['reactivated'] ? ' — tenant reactivated' : '');
    return $out;
}

/**
 * Make sure the current month's invoice exists in platform_invoices.
 *
 * The tenant billing page used to compute this into tenant_bills on page view,
 * which is why the tenant and the super admin saw different numbers. Both now
 * read the same row. Mirrors cron/monthly_billing.php's calculation so an
 * invoice looks identical whether the cron or a page view created it.
 */
function ensureCurrentPlatformInvoice(PDO $pdo, int $tenantId, ?string $billingPeriod = null): ?array
{
    // billing.php SELECTs amount_paid immediately after calling this, outside
    // any try/catch. Healing the schema here is what stops that query throwing
    // a 1054 and blanking every tenant's billing page with a 500.
    ensurePlatformBillingSchema($pdo);

    $periodStart = $billingPeriod ?? date('Y-m-01');
    ensureSmsInvoiceSchema($pdo);
    ensureInvoiceCarryoverSchema($pdo);
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])-01$/D', $periodStart)) {
        throw new InvalidArgumentException('Invalid billing period');
    }

    try {
        repairUnpaidTrialInvoices($pdo, $tenantId);
        $pdo->beginTransaction();
        $tenantLock=$pdo->prepare('SELECT id FROM tenants WHERE id=? FOR UPDATE');$tenantLock->execute([$tenantId]);
        if(!$tenantLock->fetchColumn())throw new InvalidArgumentException('Tenant not found.');
        $find = $pdo->prepare("SELECT * FROM platform_invoices WHERE tenant_id = ? AND billing_period = ? LIMIT 1 FOR UPDATE");
        $find->execute([$tenantId, $periodStart]);
        $existing = $find->fetch(PDO::FETCH_ASSOC);

        // Never recalculate a settled or part-paid invoice — the amount owed is
        // fixed once money has been applied to it.
        // Keep payment terms aligned even for part-paid invoices, whose charge
        // snapshots below must remain frozen.
        if ($existing && in_array($existing['status'], ['pending', 'overdue'], true)
            && (float)($existing['total_due'] ?? 0) > (float)($existing['amount_paid'] ?? 0)) {
            $calendarDueDate = date('Y-m-t', strtotime($periodStart));
            $graceCutoff = date('Y-m-d', strtotime('-7 days'));
            $calendarStatus = $calendarDueDate < $graceCutoff ? 'overdue' : 'pending';
            if (($existing['due_date'] ?? '') !== $calendarDueDate || $existing['status'] !== $calendarStatus) {
                $pdo->prepare("UPDATE platform_invoices SET due_date=?,status=? WHERE id=? AND status IN ('pending','overdue')")
                    ->execute([$calendarDueDate, $calendarStatus, $existing['id']]);
                $find->execute([$tenantId, $periodStart]);
                $existing = $find->fetch(PDO::FETCH_ASSOC);
            }
        }

        $emptyTrialInvoice = $existing && (float)$existing['total_due'] === 0.0 && (float)($existing['amount_paid'] ?? 0) === 0.0;
        if ($existing && !$emptyTrialInvoice && (!in_array($existing['status'], ['pending', 'overdue'], true) || (float)($existing['amount_paid'] ?? 0) > 0)) {
            $pdo->commit();
            return $existing;
        }
        $carryovers=platformCollectionCarryovers($pdo,$tenantId,$periodStart,$existing?(int)$existing['id']:0);
        $carryoverTotal=round(array_sum(array_column($carryovers,'amount')),2);
        if($existing && !empty($existing['manual_override'])) {
            storePlatformCarryovers($pdo,(int)$existing['id'],$carryovers);
            $find->execute([$tenantId,$periodStart]);$invoice=$find->fetch(PDO::FETCH_ASSOC);
            $pdo->commit();return $invoice;
        }
        repriceCurrentPlatformSmsUsage($pdo, $tenantId, $periodStart);

        // Plan rates
        $rate = $pdo->prepare("
            SELECT COALESCE(p.pppoe_fee_per_user, 25) AS pppoe_fee,
                   COALESCE(p.hotspot_commission_rate, 0.03) AS hotspot_rate,
                   COALESCE(p.base_monthly_fee, 0) AS base_fee,
                   COALESCE(p.sms_rate, 0) AS sms_rate,
                   p.id AS plan_id, t.status AS tenant_status
            FROM tenants t
            LEFT JOIN platform_subscription_plans p ON p.id = t.subscription_plan_id
            WHERE t.id = ? LIMIT 1
        ");
        $rate->execute([$tenantId]);
        $r = $rate->fetch(PDO::FETCH_ASSOC) ?: ['pppoe_fee' => 25, 'hotspot_rate' => 0.03, 'base_fee' => 0, 'plan_id' => null];

        // Active PPPoE users
        $pc = $pdo->prepare("
            SELECT COUNT(*) FROM clients
            WHERE tenant_id = ? AND status = 'active' AND connection_type = 'pppoe'
        ");
        $pc->execute([$tenantId]);
        $pppoeCount = (int)$pc->fetchColumn();

        // Hotspot money collected this period
        $hc = $pdo->prepare("
            SELECT COALESCE(SUM(p.amount), 0)
            FROM payments p
            JOIN clients c ON c.id = p.client_id AND c.tenant_id = p.tenant_id
            WHERE p.tenant_id = ? AND p.status = 'completed'
              AND c.connection_type = 'hotspot'
              AND p.payment_date >= ? AND p.payment_date < ?
        ");
        $hc->execute([$tenantId, $periodStart, date('Y-m-01', strtotime($periodStart . ' +1 month'))]);
        $hotspotCollections = (float)$hc->fetchColumn();

        $collections = $pdo->prepare("SELECT COALESCE(SUM(p.amount),0) AS collected,
            COUNT(DISTINCT CASE WHEN c.connection_type='pppoe' THEN c.id END) AS paying_users
            FROM payments p LEFT JOIN clients c ON c.id=p.client_id AND c.tenant_id=p.tenant_id
            WHERE p.tenant_id=? AND p.status='completed' AND p.amount>0
              AND p.payment_date>=? AND p.payment_date<?");
        $collections->execute([$tenantId, $periodStart, date('Y-m-01', strtotime($periodStart . ' +1 month'))]);
        $collected = $collections->fetch(PDO::FETCH_ASSOC);
        $routerBase=platformRouterBaseCharge($r['tenant_status'] ?? '',
            platformConfiguredRouterCount($pdo,$tenantId,$periodStart),(float)$r['base_fee']);
        $charges = platformTrialCharges($r['tenant_status'] ?? '', (float)$collected['collected'],
            $pppoeCount, (int)$collected['paying_users'], $routerBase['base_fee']);
        $pppoeCount = $charges['users'];
        $r['base_fee'] = $charges['base_fee'];
        $sms = platformSmsMonthUsage($pdo,$tenantId,$periodStart,$existing ? (int)$existing['id'] : null);
        $smsInvoiceRate = $sms['units'] > 0 ? round($sms['amount'] / $sms['units'],4) : (float)($r['sms_rate'] ?? 0);
        $invoiceTotal = $pppoeCount * $r['pppoe_fee'] + $hotspotCollections * $r['hotspot_rate'] + $r['base_fee'] + $sms['amount'] + $carryoverTotal;
        if (((!$charges['eligible'] && $sms['amount'] <= 0 && $carryoverTotal <= 0) || $invoiceTotal <= 0) && !$existing) { $pdo->commit(); return null; }

        // pppoe_subtotal, hotspot_commission and total_due are STORED GENERATED
        // columns — the database derives them from the inputs below. Writing to
        // them explicitly is rejected (or silently ignored, which is worse: the
        // invoice then shows a figure nobody intended). Only the inputs are set.
        $invoiceNumber = 'INV-' . date('Y-m', strtotime($periodStart)) . '-' . $tenantId;
        // All platform invoices share a calendar-month deadline. Trial access
        // is still governed separately by trial_ends_at in check_suspensions.
        $dueDate = date('Y-m-t', strtotime($periodStart));
        $overdueAfter = date('Y-m-d', strtotime('-7 days'));
        $invoiceStatus = $dueDate < $overdueAfter ? 'overdue' : 'pending';

        if ($existing) {
            $pdo->prepare("
                UPDATE platform_invoices
                SET pppoe_user_count = ?, pppoe_fee_per_user = ?,
                    hotspot_collections = ?, hotspot_commission_rate = ?,
                    base_fee = ?, router_count = ?, router_fee_per_router = ?, plan_id = ?, sms_message_count = ?, sms_units = ?, sms_amount = ?, sms_rate = ?, due_date = ?, status = ?
                WHERE id = ? AND (status IN ('pending', 'overdue') OR total_due=0) AND COALESCE(amount_paid, 0) = 0
            ")->execute([
                $pppoeCount, $r['pppoe_fee'],
                $hotspotCollections, $r['hotspot_rate'],
                $r['base_fee'], $routerBase['router_count'], $routerBase['router_fee_per_router'], $r['plan_id'],
                $sms['messages'],$sms['units'],$sms['amount'],$smsInvoiceRate,
                $dueDate,
                $invoiceTotal > 0 ? $invoiceStatus : 'paid',
                $existing['id'],
            ]);
        } else {
            $pdo->prepare("
                INSERT INTO platform_invoices
                    (invoice_number, tenant_id, billing_period, plan_id,
                     pppoe_user_count, pppoe_fee_per_user,
                     hotspot_collections, hotspot_commission_rate,
                     base_fee, router_count, router_fee_per_router, sms_message_count, sms_units, sms_amount, sms_rate, status, due_date)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?)
            ")->execute([
                $invoiceNumber, $tenantId, $periodStart, $r['plan_id'],
                $pppoeCount, $r['pppoe_fee'],
                $hotspotCollections, $r['hotspot_rate'],
                $r['base_fee'], $routerBase['router_count'], $routerBase['router_fee_per_router'], $sms['messages'],$sms['units'],$sms['amount'],$smsInvoiceRate,$dueDate,
            ]);
        }

        $find->execute([$tenantId, $periodStart]);
        $invoice = $find->fetch(PDO::FETCH_ASSOC) ?: null;
        if($invoice) {
            storePlatformCarryovers($pdo,(int)$invoice['id'],$carryovers);
            $find->execute([$tenantId,$periodStart]);$invoice=$find->fetch(PDO::FETCH_ASSOC);
        }
        if ($invoice && $sms['ids']) {
            $bind = $pdo->prepare('UPDATE platform_sms_usage SET invoice_id=? WHERE id=? AND tenant_id=? AND invoice_id IS NULL');
            foreach ($sms['ids'] as $usageId) $bind->execute([$invoice['id'],$usageId,$tenantId]);
        }
        $pdo->commit();
        return $invoice;

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log("ensureCurrentPlatformInvoice($tenantId): " . $e->getMessage());
        return null;
    }
}
