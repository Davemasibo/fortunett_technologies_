<?php
/**
 * CLI-only migration for calendar-month platform invoice due dates.
 * Dry-run by default. Apply requires --apply and an exact --confirm-db match.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once __DIR__ . '/../includes/db_master.php';

global $DB_HOST, $DB_NAME;
$apply = in_array('--apply', $argv, true);
$confirmDb = '';
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--confirm-db=')) {
        $confirmDb = substr($arg, strlen('--confirm-db='));
    }
}

if ($apply && ($confirmDb === '' || !hash_equals((string)$DB_NAME, $confirmDb))) {
    fwrite(STDERR, "Refusing to apply: pass --confirm-db=<exact DB_NAME from .env>.\n");
    exit(2);
}

echo 'Database: ' . $DB_NAME . ' on ' . $DB_HOST . PHP_EOL;
echo 'Mode: ' . ($apply ? 'APPLY' : 'DRY RUN') . PHP_EOL;

$invoiceDueChanges = (int)$pdo->query("SELECT COUNT(*) FROM platform_invoices
    WHERE due_date IS NULL OR due_date <> LAST_DAY(billing_period)")->fetchColumn();
$invoiceStatusChanges = (int)$pdo->query("SELECT COUNT(*) FROM platform_invoices
    WHERE status IN ('pending','overdue')
      AND total_due > COALESCE(amount_paid,0)
      AND status <> CASE
          WHEN LAST_DAY(billing_period) < DATE_SUB(CURDATE(), INTERVAL 7 DAY) THEN 'overdue'
          ELSE 'pending'
      END")->fetchColumn();
$tenantsToReactivate = (int)$pdo->query("SELECT COUNT(*) FROM tenants t
    WHERE t.status='suspended'
      AND t.suspended_reason LIKE '%Overdue platform invoice%'
      AND NOT EXISTS (
          SELECT 1 FROM platform_invoices pi
          WHERE pi.tenant_id=t.id
            AND (
                CASE
                    WHEN pi.status IN ('pending','overdue')
                         AND pi.total_due > COALESCE(pi.amount_paid,0)
                    THEN CASE
                        WHEN LAST_DAY(pi.billing_period) < DATE_SUB(CURDATE(), INTERVAL 7 DAY) THEN 'overdue'
                        ELSE 'pending'
                    END
                    ELSE pi.status
                END
            ) IN ('pending','overdue')
      )")->fetchColumn();

echo "Invoices with due dates to align: $invoiceDueChanges" . PHP_EOL;
echo "Open invoices whose status will change: $invoiceStatusChanges" . PHP_EOL;
echo "Overdue-invoice suspensions eligible for reactivation: $tenantsToReactivate" . PHP_EOL;

$sample = $pdo->query("SELECT id,tenant_id,billing_period,due_date,LAST_DAY(billing_period) AS new_due_date,status
    FROM platform_invoices
    WHERE due_date IS NULL OR due_date <> LAST_DAY(billing_period)
       OR (status IN ('pending','overdue') AND total_due > COALESCE(amount_paid,0)
           AND status <> CASE WHEN LAST_DAY(billing_period) < DATE_SUB(CURDATE(), INTERVAL 7 DAY)
                              THEN 'overdue' ELSE 'pending' END)
    ORDER BY tenant_id,billing_period DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
foreach ($sample as $row) {
    echo sprintf("Invoice #%d tenant #%d period %s: due %s -> %s; status %s\n",
        $row['id'], $row['tenant_id'], $row['billing_period'], $row['due_date'],
        $row['new_due_date'], $row['status']);
}

if (!$apply) {
    echo "Dry run only. To apply, rerun with --apply --confirm-db=" . $DB_NAME . PHP_EOL;
    exit(0);
}

$lockName = 'fortunett_platform_month_end_invoice_migration';
$lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
$lock->execute([$lockName]);
if ((int)$lock->fetchColumn() !== 1) {
    fwrite(STDERR, "Another copy of this migration is already running.\n");
    exit(3);
}

try {
    $pdo->beginTransaction();
    $dueUpdate = $pdo->exec('UPDATE platform_invoices SET due_date=LAST_DAY(billing_period)');
    $statusUpdate = $pdo->exec("UPDATE platform_invoices
        SET status=CASE
            WHEN due_date < DATE_SUB(CURDATE(), INTERVAL 7 DAY) THEN 'overdue'
            ELSE 'pending'
        END
        WHERE status IN ('pending','overdue')
          AND total_due > COALESCE(amount_paid,0)");
    $tenantUpdate = $pdo->exec("UPDATE tenants AS t
        SET status='active',suspended_at=NULL,suspended_reason=NULL
        WHERE t.status='suspended'
          AND t.suspended_reason LIKE '%Overdue platform invoice%'
          AND NOT EXISTS (
              SELECT 1 FROM platform_invoices pi
              WHERE pi.tenant_id=t.id AND pi.status IN ('pending','overdue')
          )");
    $badDueDates = (int)$pdo->query("SELECT COUNT(*) FROM platform_invoices
        WHERE due_date IS NULL OR due_date <> LAST_DAY(billing_period)")->fetchColumn();
    if ($badDueDates !== 0) {
        throw new RuntimeException("Post-migration check failed: $badDueDates invoice due date(s) do not match month end.");
    }
    $badOpenStatuses = (int)$pdo->query("SELECT COUNT(*) FROM platform_invoices
        WHERE status IN ('pending','overdue')
          AND total_due > COALESCE(amount_paid,0)
          AND status <> CASE
              WHEN due_date < DATE_SUB(CURDATE(), INTERVAL 7 DAY) THEN 'overdue'
              ELSE 'pending'
          END")->fetchColumn();
    if ($badOpenStatuses !== 0) {
        throw new RuntimeException("Post-migration check failed: $badOpenStatuses open invoice status(es) do not match the seven-day grace rule.");
    }
    $pdo->commit();

    echo "Applied successfully. Rows changed — invoice dates: $dueUpdate; invoice statuses: $statusUpdate; tenants reactivated: $tenantUpdate." . PHP_EOL;
    echo "Verification passed: all invoice due dates and open invoice statuses match the month-end policy." . PHP_EOL;
    $currentMonth = $pdo->query("SELECT COUNT(*) AS invoice_count,
            MIN(due_date) AS earliest_due_date, MAX(due_date) AS latest_due_date
        FROM platform_invoices WHERE billing_period=DATE_FORMAT(CURDATE(), '%Y-%m-01')")->fetch(PDO::FETCH_ASSOC);
    echo sprintf("Current-month invoices: %d; due date range: %s to %s\n",
        (int)$currentMonth['invoice_count'], $currentMonth['earliest_due_date'] ?? 'none',
        $currentMonth['latest_due_date'] ?? 'none');
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
} finally {
    $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
    $release->execute([$lockName]);
}
