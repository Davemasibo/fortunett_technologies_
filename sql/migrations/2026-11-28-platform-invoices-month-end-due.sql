-- Align all platform invoice due dates to the last calendar day in their
-- billing month. Recalculate only open invoice states; paid/waived/cancelled
-- states are preserved.
UPDATE platform_invoices
SET due_date = LAST_DAY(billing_period);

UPDATE platform_invoices
SET status = CASE
    WHEN due_date < DATE_SUB(CURDATE(), INTERVAL 7 DAY) THEN 'overdue'
    ELSE 'pending'
END
WHERE status IN ('pending', 'overdue')
  AND total_due > COALESCE(amount_paid, 0);

-- Reopen accounts suspended solely for an invoice that is no longer overdue.
-- Keep trial-expiry suspensions and all other suspension reasons untouched.
UPDATE tenants AS t
SET status = 'active', suspended_at = NULL, suspended_reason = NULL
WHERE t.status = 'suspended'
  AND t.suspended_reason LIKE '%Overdue platform invoice%'
  AND NOT EXISTS (
      SELECT 1 FROM platform_invoices pi
      WHERE pi.tenant_id = t.id AND pi.status IN ('pending','overdue')
  );
