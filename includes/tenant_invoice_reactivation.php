<?php

/** Restore a tenant after its invoices are cleared; renew an expired clock by one month. */
function reactivateTenantAfterInvoicePayment(PDO $pdo,int $tenantId): bool {
    $open=$pdo->prepare("SELECT COUNT(*) FROM platform_invoices WHERE tenant_id=?
        AND (status='overdue' OR (status='pending' AND due_date<CURDATE()))
        AND total_due>COALESCE(amount_paid,0)");
    $open->execute([$tenantId]);
    if((int)$open->fetchColumn()>0)return false;
    $st=$pdo->prepare("UPDATE tenants SET
        subscription_ends_at=CASE WHEN status IN ('suspended','expired')
                THEN DATE_ADD(GREATEST(COALESCE(subscription_ends_at,NOW()),NOW()),INTERVAL 1 MONTH)
            WHEN subscription_ends_at<=NOW()
                THEN DATE_ADD(NOW(),INTERVAL 1 MONTH) ELSE subscription_ends_at END,
        status='active',suspended_at=NULL,suspended_reason=NULL
        WHERE id=? AND (status IN ('suspended','expired') OR (status='active' AND subscription_ends_at IS NOT NULL AND subscription_ends_at<=NOW()))");
    $st->execute([$tenantId]);
    return $st->rowCount()>0;
}
