<?php
require_once __DIR__ . '/includes/db_master.php';
require_once __DIR__ . '/includes/auth.php';
redirectIfNotLoggedIn();

// Get tenant context
if (session_status() === PHP_SESSION_NONE) session_start();
$user_id = $_SESSION['user_id'] ?? 0;
$stmt = $pdo->prepare("SELECT tenant_id,role FROM users WHERE id = ?");
$stmt->execute([$user_id]);
$billingUser=$stmt->fetch(PDO::FETCH_ASSOC) ?: [];
$tenant_id = $billingUser['tenant_id'] ?? 0;

// --- Fetch Tenant & Admin User Details ---
$tenantStmt = $pdo->prepare("
    SELECT t.*, u.username AS admin_username, u.email AS admin_email
    FROM tenants t
    LEFT JOIN users u ON t.admin_user_id = u.id
    WHERE t.id = ? LIMIT 1
");
$tenantStmt->execute([$tenant_id]);
$tenant = $tenantStmt->fetch(PDO::FETCH_ASSOC) ?: [];

$orgName     = $tenant['company_name'] ?? ($_SESSION['business_name'] ?? 'Your Company');
$adminEmail  = $tenant['admin_email']  ?? ($_SESSION['user_email'] ?? '');
$adminPhone  = ''; // phone not stored in users table
$orgSlug     = strtoupper(preg_replace('/[^a-z0-9]/i', '', $orgName));

// --- Billing Period ---
$currentMonthStart = date('Y-m-01');
$currentMonthEnd   = date('Y-m-t');

// --- Active PPPoE users (same basis as the invoice engine) ---
try {
    $pppoeStmt=$pdo->prepare("SELECT COUNT(*) FROM clients WHERE tenant_id=? AND status='active' AND connection_type='pppoe'");
    $pppoeStmt->execute([$tenant_id]);$pppoeCount=(int)$pppoeStmt->fetchColumn();
} catch(Exception $e){$pppoeCount=0;}

// --- Revenue ---
try {
$revStmt = $pdo->prepare("SELECT COALESCE(SUM(p.amount),0) FROM payments p JOIN clients c ON c.id=p.client_id AND c.tenant_id=p.tenant_id WHERE p.tenant_id = ? AND p.status = 'completed' AND c.connection_type='hotspot' AND p.payment_date BETWEEN ? AND ?");
    $revStmt->execute([$tenant_id, $currentMonthStart . ' 00:00:00', $currentMonthEnd . ' 23:59:59']);
    $currentRevenue = (float)$revStmt->fetchColumn();
} catch (Exception $e) { $currentRevenue = 0; }

require_once __DIR__.'/includes/platform_billing.php';
// --- Billing Calculation ---
// Fetch rates from the tenant's assigned subscription plan
$pppoeRate   = 25.00;
$hotspotRate = 0.03;
$baseMonthlyFee = 0.00;
try {
    $rateStmt = $pdo->prepare("
        SELECT p.pppoe_fee_per_user, p.hotspot_commission_rate, p.base_monthly_fee
        FROM platform_subscription_plans p
        JOIN tenants t ON t.subscription_plan_id = p.id
        WHERE t.id = ? LIMIT 1
    ");
    $rateStmt->execute([$tenant_id]);
    $rateRow = $rateStmt->fetch(PDO::FETCH_ASSOC);
    if ($rateRow) {
        $pppoeRate   = (float)$rateRow['pppoe_fee_per_user'];
        $hotspotRate = (float)$rateRow['hotspot_commission_rate'];
        $baseMonthlyFee = (float)$rateRow['base_monthly_fee'];
    }
} catch (Exception $e) {}

$routerBase=platformRouterBaseCharge($tenant['status']??'',platformConfiguredRouterCount($pdo,(int)$tenant_id),(float)$baseMonthlyFee);
$baseMonthlyFee=$routerBase['base_fee'];
$showBaseFees=($tenant['status']??'')!=='trial' && $routerBase['router_count']>0;

$pppoeSubtotal = $pppoeCount * $pppoeRate;
$hotspotFee    = $currentRevenue * $hotspotRate;

$serviceSubtotal = $baseMonthlyFee + $pppoeSubtotal + $hotspotFee;
$totalDue        = $serviceSubtotal;

// Invoice number
$invoiceDate   = date('Ymd');
$invoiceNumber = 'INV-' . $orgSlug . '/' . $invoiceDate;
$dueDate       = date('d M Y', strtotime($currentMonthStart . ' +1 month -1 day'));
$issueDate     = date('d M Y');

// --- Bills come from platform_invoices, the same rows the super admin sees ---
// This page used to compute its own figures into tenant_bills on every view.
// That table is invisible to cron/check_suspensions.php, so a tenant could pay
// here, see "Paid", and still be suspended overnight against an unpaid
// platform_invoices row they were never shown. One table now, one truth.
require_once __DIR__ . '/includes/platform_billing.php';
ensureCurrentPlatformInvoice($pdo, $tenant_id);
$smsUsageStatement = $pdo->prepare("SELECT COUNT(*) AS messages,COALESCE(SUM(sms_units),0) AS units,COALESCE(SUM(amount),0) AS amount FROM platform_sms_usage WHERE tenant_id=? AND status='accepted' AND created_at>=? AND created_at<?");
$smsUsageStatement->execute([$tenant_id,$currentMonthStart,date('Y-m-01',strtotime($currentMonthStart.' +1 month'))]);
$smsMonthUsage=$smsUsageStatement->fetch(PDO::FETCH_ASSOC);

if (($tenant['status'] ?? '') === 'trial') {
    $baseMonthlyFee = 0;
    $pppoeSubtotal = 0;
    $hotspotFee = 0;
    $serviceSubtotal = 0;
    $totalDue = 0;
}

// Live collections are independent of an invoice's frozen billing snapshot.
require_once __DIR__ . '/includes/disbursements.php';
$collectionMonths = [];
$outstandingPayout = null;
$disbursementHistory = [];
$monthlyDisbursed = 0;
$collectionError = false;
try {
    ensureDisbursementSchema($pdo);
    $st = $pdo->prepare("SELECT DATE_FORMAT(payment_date, '%Y-%m-01') AS month,
        SUM(amount) AS collected,
        SUM(CASE WHEN collection_type = 'platform' THEN amount ELSE 0 END) AS platform_collected
        FROM payments WHERE tenant_id = ? AND status = 'completed'
        GROUP BY DATE_FORMAT(payment_date, '%Y-%m-01')");
    $st->execute([$tenant_id]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) $collectionMonths[$row['month']] = $row;
    $st = $pdo->prepare("SELECT COALESCE(SUM(amount - disbursed_amount),0) FROM payments
        WHERE tenant_id = ? AND status = 'completed' AND collection_type = 'platform' AND released_at IS NULL");
    $st->execute([$tenant_id]);
    $outstandingPayout = (float)$st->fetchColumn();
    $st = $pdo->prepare('SELECT * FROM tenant_disbursements WHERE tenant_id = ? ORDER BY disbursed_at DESC, id DESC LIMIT 100');
    $st->execute([$tenant_id]);
    $disbursementHistory = $st->fetchAll(PDO::FETCH_ASSOC);
    $st = $pdo->prepare('SELECT COALESCE(SUM(cash_amount),0) FROM tenant_disbursements WHERE tenant_id = ? AND disbursed_at >= ? AND disbursed_at < ?');
    $st->execute([$tenant_id, $currentMonthStart, date('Y-m-01', strtotime($currentMonthStart . ' +1 month'))]);
    $monthlyDisbursed = (float)$st->fetchColumn();
} catch (Throwable $e) {
    error_log('Billing collections: ' . $e->getMessage());
    $collectionError = true;
}

// Aliased to the column names this page's markup already expects, so the
// existing UI keeps working against the new source.
$billsStmt = $pdo->prepare("
    SELECT id,
           invoice_number,
           billing_period,
           hotspot_collections            AS total_collections,
           base_fee, router_count, router_fee_per_router, sms_message_count, sms_units, sms_amount, sms_rate, carryover_amount,
           pppoe_subtotal,
           pppoe_user_count AS pppoe_count,
           pppoe_fee_per_user AS pppoe_rate,
           due_date,
           hotspot_commission_rate        AS commission_rate,
           hotspot_commission             AS commission_amount,
           total_due,
           COALESCE(amount_paid, 0)       AS amount_paid,
           GREATEST(total_due - COALESCE(amount_paid,0), 0) AS balance_due,
           status,
           paid_at,
           transaction_ref
    FROM platform_invoices
    WHERE tenant_id = ?
    ORDER BY billing_period DESC
");
$billsStmt->execute([$tenant_id]);
$bills = $billsStmt->fetchAll(PDO::FETCH_ASSOC);

// The tenant's permanent paybill reference, shown alongside the manual option
$platformBillingCode = platformBillingCode($pdo, $tenant_id);

// Current pending bill
$currentBill = null;
foreach ($bills as $b) {
    if ($b['billing_period'] === $currentMonthStart) {
        $currentBill = $b;
        break;
    }
}

// Display the invoice's stored figures rather than the values recomputed above.
// The two are calculated the same way, but only the stored row is what the
// tenant is actually charged and what the suspension engine enforces — showing
// anything else means the amount on screen can drift from the amount owed.
if ($currentBill) {
    $baseMonthlyFee = (float)$currentBill['base_fee'];
    $pppoeSubtotal = (float)$currentBill['pppoe_subtotal'];
    $pppoeRate = (float)$currentBill['pppoe_rate'];
    $serviceSubtotal = (float)$currentBill['total_due'];
    $hotspotFee    = (float)$currentBill['commission_amount'];
    $currentRevenue = (float)$currentBill['total_collections'];
    $hotspotRate   = (float)$currentBill['commission_rate'];
    $totalDue      = (float)$currentBill['balance_due'];   // what is still owed
    $pppoeCount    = (int)$currentBill['pppoe_count'];
}

require_once __DIR__ . '/includes/credential_helper.php';

// M-Pesa config — prefer tenant's own gateway, fall back to platform
$mpesaConfig = ['shortcode' => '', 'env' => 'sandbox', 'using_own' => false];
try {
    $gwStmt = $pdo->prepare(
        "SELECT credentials FROM payment_gateways
         WHERE tenant_id = ? AND gateway_type = 'mpesa_api' AND is_active = 1
         ORDER BY is_default DESC LIMIT 1"
    );
    $gwStmt->execute([$tenant_id]);
    $tenantGw = $gwStmt->fetch(PDO::FETCH_ASSOC);
    if ($tenantGw) {
        $gwCreds = decrypt_gateway_credentials($tenantGw['credentials']);
        if (!empty($gwCreds['shortcode']) && !empty($gwCreds['consumer_key'])) {
            $mpesaConfig = [
                'shortcode'  => $gwCreds['shortcode'],
                'env'        => $gwCreds['environment'] ?? 'sandbox',
                'using_own'  => true,
            ];
        }
    }
    if (!$mpesaConfig['using_own']) {
        require_once __DIR__ . '/config/mpesa.php';
        $mpesaConfig = [
            'shortcode' => defined('MPESA_SHORTCODE') ? MPESA_SHORTCODE : '',
            'env'       => defined('MPESA_ENV') ? MPESA_ENV : 'sandbox',
            'using_own' => false,
        ];
    }
} catch (Exception $e) {}

require_once __DIR__.'/includes/tenant_payouts.php';
require_once __DIR__.'/includes/payment_routing.php';
$collectionRoute=tenantCollectionProfile($pdo,(int)$tenant_id);
$withdrawal=null;$payoutBatches=[];
$canWithdraw=(int)($tenant['admin_user_id'] ?? 0)===(int)$user_id || ($billingUser['role'] ?? '')==='admin';
try {
    $withdrawal=tenantWithdrawalState($pdo,(int)$tenant_id);
    $st=$pdo->prepare('SELECT id,sent_amount,status,created_at,transaction_id,payout_method,payout_reference,payout_phone FROM isp_payout_batches WHERE tenant_id=? ORDER BY id DESC LIMIT 10');$st->execute([$tenant_id]);$payoutBatches=$st->fetchAll(PDO::FETCH_ASSOC);
    $st=$pdo->prepare("SELECT COALESCE(SUM(sent_amount),0) FROM isp_payout_batches WHERE tenant_id=? AND status='paid' AND completed_at>=? AND completed_at<?");$st->execute([$tenant_id,$currentMonthStart,date('Y-m-01',strtotime($currentMonthStart.' +1 month'))]);$monthlyDisbursed+=(float)$st->fetchColumn();
}catch(Throwable $e){error_log('Billing withdrawal state: '.$e->getMessage());}
$_SESSION['billing_csrf'] ??= bin2hex(random_bytes(24));
$payoutRequest=bin2hex(random_bytes(16));$_SESSION['payout_requests'][$payoutRequest]=['amount'=>$withdrawal['send_amount'] ?? 0,'phone'=>$withdrawal['phone'] ?? '', 'destination_key'=>$withdrawal['destination_key'] ?? ''];
$_SESSION['payout_requests']=array_slice($_SESSION['payout_requests'],-10,null,true);
include 'includes/header.php';
include 'includes/sidebar.php';
?>

<style>
/* ===================== BILLING PAGE STYLES ===================== */
.billing-wrapper { background: #141414 !important; }
.billing-container { padding: 24px 32px; max-width: 1400px; margin: 0 auto; }

.billing-header h2 { font-size: 28px; font-weight: 700; color: #e2e2e0; margin: 0 0 4px 0; }
.billing-header p  { font-size: 14px; color: #9a9a95; margin: 0 0 24px 0; }
.collection-grid { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:16px; margin-bottom:24px; }
.collection-stat { padding:20px; border:1px solid rgba(255,255,255,.08); border-radius:12px; background:#222221; }
.collection-stat span { display:block; font-size:13px; color:#9a9a95; margin-bottom:10px; }
.collection-stat strong { display:block; font-size:24px; color:#e2e2e0; font-variant-numeric:tabular-nums; }
.billing-details { margin-bottom:24px; }
.billing-details summary { cursor:pointer; padding:18px 20px; color:#d4d4d2; font-weight:600; }
.billing-details .history-card-header { border-top:1px solid rgba(255,255,255,.06); }
.withdrawal-card { display:flex; align-items:center; justify-content:space-between; gap:20px; padding:20px; margin-bottom:24px; background:#222221; border:1px solid rgba(255,255,255,.08); border-radius:12px; }
.withdrawal-card h3 { margin:0 0 6px; font-size:16px; color:#e2e2e0; }
.withdrawal-card p { margin:0; color:#9a9a95; font-size:13px; }
.withdrawal-card button:disabled { opacity:.5; cursor:default; }
#withdrawalDialog { width:min(420px,calc(100% - 32px)); box-sizing:border-box; color:#e2e2e0; background:#222221; border:1px solid #454545; border-radius:14px; padding:24px; }
#withdrawalDialog::backdrop { background:rgba(0,0,0,.65); }
#withdrawalDialog p { color:#aaa; line-height:1.6; }
.withdrawal-actions { display:flex; gap:12px; margin-top:24px; }
@media(max-width:640px) { .collection-grid {grid-template-columns:1fr;} .collection-stat {padding:16px;} }
@media(max-width:640px) { .withdrawal-card {flex-direction:column;align-items:stretch;} }

/* Current bill card */
.bill-summary-card { background: #222221; border-radius: 12px; border: 1px solid rgba(255,255,255,.06); padding: 24px 28px; margin-bottom: 24px; display: flex; align-items: center; justify-content: space-between; gap: 20px; box-shadow: 8px 8px 20px rgba(0,0,0,.4), -4px -4px 10px rgba(255,255,255,.03); }
.bill-icon-wrap { width: 56px; height: 56px; border-radius: 14px; background: linear-gradient(135deg, var(--primary-dark, #1E3A8A), var(--primary-color, #3B82F6)); display: flex; align-items: center; justify-content: center; color: white; font-size: 22px; flex-shrink: 0; }
.bill-info h3 { font-size: 18px; font-weight: 700; color: #e2e2e0; margin: 0 0 4px 0; }
.bill-info p  { color: #9a9a95; font-size: 14px; margin: 0; word-break: break-word; }
.bill-amount-wrap { text-align: right; }
.bill-amount      { font-size: 32px; font-weight: 800; color: #fff; }
.bill-amount span { font-size: 16px; font-weight: 500; color: #9a9a95; }
.view-invoice-btn { padding: 12px 24px; background: var(--primary-color, #3B6EA5); color: white; border: none; border-radius: 8px; font-size: 14px; font-weight: 600; cursor: pointer; display: flex; align-items: center; gap: 8px; transition: opacity 0.2s; white-space: nowrap; }
.view-invoice-btn:hover { opacity: 0.88; }

/* History table card */
.history-card { background: #222221; border-radius: 12px; border: 1px solid rgba(255,255,255,.06); overflow: hidden; box-shadow: 8px 8px 20px rgba(0,0,0,.4), -4px -4px 10px rgba(255,255,255,.03); }
.history-card-header { padding: 16px 24px; border-bottom: 1px solid rgba(255,255,255,.07); font-size: 15px; font-weight: 700; color: #e2e2e0; }

/* Dark history table (matching clients.php style) */
.billing-history-table { width: 100%; min-width: 700px; border-collapse: collapse; }
.billing-history-table thead { background: rgba(255,255,255,.04); border-bottom: 1px solid rgba(255,255,255,.07); }
.billing-history-table th { padding: 12px 16px; text-align: left; font-size: 11px; font-weight: 600; color: rgba(255,255,255,.4); text-transform: uppercase; letter-spacing: .05em; }
.billing-history-table th.text-end { text-align: right; }
.billing-history-table th.text-center { text-align: center; }
.billing-history-table td { padding: 14px 16px; border-bottom: 1px solid rgba(255,255,255,.04); font-size: 14px; color: #d4d4d2; }
.billing-history-table td.text-end { text-align: right; }
.billing-history-table td.text-center { text-align: center; }
.billing-history-table tbody tr:hover { background: rgba(255,255,255,.03); }
.billing-history-table tbody tr:last-child td { border-bottom: none; }

/* ===================== INVOICE MODAL ===================== */
.inv-overlay {
    display: none; position: fixed; inset: 0;
    background: rgba(0,0,0,0.6);
    backdrop-filter: blur(3px);
    -webkit-backdrop-filter: blur(3px);
    z-index: 1050;
    align-items: center; justify-content: center;
    padding: 20px;
}
.inv-box {
    background: #1e1e1d; width: 100%; max-width: 720px;
    border-radius: 16px; overflow: hidden;
    box-shadow: 0 32px 80px rgba(0,0,0,0.35);
    display: flex; flex-direction: column;
    max-height: 92vh;
    animation: modalSlideIn .22s cubic-bezier(.34,1.26,.64,1);
}
@keyframes modalSlideIn {
    from { opacity:0; transform: scale(.95) translateY(16px); }
    to   { opacity:1; transform: scale(1) translateY(0); }
}
.inv-modal-header {
    padding: 14px 20px;
    background: linear-gradient(135deg, var(--primary-dark,#2C5282) 0%, var(--primary-color,#3B6EA5) 100%);
    display: flex; align-items: center; justify-content: space-between;
    flex-shrink: 0;
}
.inv-modal-header-left { display: flex; align-items: center; gap: 10px; }
.inv-modal-header-icon { width: 32px; height: 32px; background: rgba(255,255,255,.2); border-radius: 8px; display: flex; align-items: center; justify-content: center; color: #fff; font-size: 14px; }
.inv-modal-header-title { font-size: 14px; font-weight: 700; color: #fff; }
.inv-modal-header-sub   { font-size: 11px; color: rgba(255,255,255,.7); margin-top: 1px; }
.inv-close {
    width: 30px; height: 30px; background: rgba(255,255,255,.15);
    border: none; border-radius: 8px; cursor: pointer;
    color: rgba(255,255,255,.9); font-size: 16px;
    display: flex; align-items: center; justify-content: center;
    transition: background .15s;
}
.inv-close:hover { background: rgba(255,255,255,.25); }

/* Invoice paper section */
.inv-paper { padding: 32px 36px; overflow-y: auto; flex: 1; background: #1e1e1d; }
.inv-top { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 28px; }
.inv-brand h2 { font-size: 22px; font-weight: 800; color: #e2e2e0; margin: 0 0 6px 0; }
.inv-brand-details { font-size: 12.5px; color: #9a9a95; line-height: 1.7; }
.inv-label { font-size: 11px; font-weight: 700; color: #9a9a95; text-transform: uppercase; letter-spacing: 1px; margin-bottom: 4px; }
.inv-number-block { text-align: right; }
.inv-number-block .inv-num { font-size: 18px; font-weight: 800; color: #e2e2e0; word-break: break-all; }
.inv-number-block .inv-dates { font-size: 12.5px; color: #9a9a95; line-height: 1.8; }

.inv-divider        { border: none; border-top: 1px solid rgba(255,255,255,.08); margin: 0 0 24px 0; }
.inv-divider-accent { border: none; border-top: 2px solid var(--primary-color,#3B6EA5); margin: 0 0 24px 0; }

/* Bill To & Status */
.inv-bill-status { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 28px; }
.inv-bill-to-label   { font-size: 11px; font-weight: 700; color: var(--primary-light,#5b8fc9); text-transform: uppercase; letter-spacing: 1px; margin-bottom: 8px; }
.inv-bill-to-name    { font-size: 16px; font-weight: 700; color: #e2e2e0; margin-bottom: 2px; }
.inv-bill-to-details { font-size: 13px; color: #9a9a95; line-height: 1.6; }
.inv-status-badge { padding: 6px 14px; border-radius: 20px; font-size: 12px; font-weight: 700; }
.inv-status-badge.pending { background: rgba(245,158,11,.15); color: #fcd34d; border: 1px solid rgba(245,158,11,.25); }
.inv-status-badge.paid    { background: rgba(16,185,129,.15);  color: #6ee7b7; border: 1px solid rgba(16,185,129,.25); }

/* Line Items */
.inv-table { width: 100%; border-collapse: collapse; margin-bottom: 20px; }
.inv-table thead tr { background: rgba(255,255,255,.05); }
.inv-table th { padding: 10px 14px; text-align: left; font-size: 11px; font-weight: 700; color: #9a9a95; text-transform: uppercase; letter-spacing: 0.5px; }
.inv-table th:not(:first-child) { text-align: right; }
.inv-table td { padding: 14px; border-bottom: 1px solid rgba(255,255,255,.06); font-size: 14px; color: #e2e2e0; }
.inv-table td:not(:first-child) { text-align: right; }
.inv-table .desc-main { font-weight: 600; color: #fff; }
.inv-table .desc-sub  { font-size: 12px; color: #9a9a95; margin-top: 2px; }
.inv-table tr.subtotal-row td { border-bottom: none; padding-top: 10px; padding-bottom: 4px; color: #9a9a95; font-size: 13px; }
.inv-table tr.total-row td { font-size: 18px; font-weight: 800; color: #e2e2e0; padding-top: 14px; border-top: 1px solid rgba(255,255,255,.15); }

/* Pay Now Bar — sticky at modal bottom */
.inv-pay-bar { background: linear-gradient(135deg, var(--primary-dark, #1E3A8A), var(--primary-color, #3B82F6)); padding: 18px 32px; display: flex; align-items: center; justify-content: space-between; gap: 20px; flex-shrink: 0; }
.inv-pay-bar-text { color: rgba(255,255,255,0.8); font-size: 13px; }
.inv-pay-bar-amount { color: white; font-size: 20px; font-weight: 800; }
.inv-pay-bar-methods { display: flex; gap: 8px; align-items: center; }
.inv-pay-method-icon { font-size: 11px; background: rgba(255,255,255,0.15); color: white; padding: 4px 8px; border-radius: 4px; }
.inv-pay-now-btn { background: rgba(255,255,255,.92); color: #1E3A5F; border: none; padding: 12px 28px; border-radius: 8px; font-size: 15px; font-weight: 800; cursor: pointer; white-space: nowrap; }
.inv-pay-now-btn:hover { background: #fff; }

/* ===================== RESPONSIVE ===================== */
@media (max-width: 768px) {
    .billing-container { padding: 16px; }
    .billing-header h2 { font-size: 22px; }
    .billing-header p  { margin-bottom: 16px; }

    /* Bill summary card: wrap so icon+info stay on one row,
       amount and button each get their own row */
    .bill-summary-card {
        flex-wrap: wrap;
        padding: 18px;
        gap: 14px;
    }
    .bill-icon-wrap { flex-shrink: 0; }
    .bill-info      { flex: 1 1 0; min-width: 0; }
    .bill-info h3   { font-size: 15px; }
    .bill-info p    { font-size: 13px; white-space: normal; }
    .bill-amount-wrap {
        width: 100%;
        text-align: left;
        border-top: 1px solid rgba(255,255,255,.06);
        padding-top: 12px;
    }
    .bill-amount      { font-size: 26px; }
    .view-invoice-btn { width: 100%; justify-content: center; }

    /* Invoice modal */
    .inv-paper { padding: 20px 16px; }
    .inv-top {
        flex-direction: column;
        align-items: flex-start;
        gap: 14px;
        margin-bottom: 20px;
    }
    .inv-number-block { text-align: left; }
    .inv-bill-status {
        flex-direction: column;
        align-items: flex-start;
        gap: 10px;
        margin-bottom: 20px;
    }
    .inv-pay-bar {
        flex-direction: column;
        align-items: stretch;
        padding: 16px;
        gap: 12px;
    }
    .inv-pay-bar > div { display: flex; justify-content: space-between; align-items: center; }
    .inv-pay-bar-methods { justify-content: flex-end; }
    .inv-pay-now-btn { width: 100%; padding: 14px; text-align: center; }

    /* M-Pesa + Paystack modals */
    .mpesa-topbar { padding: 12px 16px; }
    .mpesa-body   { padding: 20px 16px; }
    .mpesa-footer { padding: 12px 16px; flex-wrap: wrap; }
}

@media (max-width: 480px) {
    .billing-container { padding: 12px; }
    .billing-header h2 { font-size: 19px; }
    .bill-amount       { font-size: 22px; }
    .bill-info h3      { font-size: 14px; }

    /* Invoice modal: hide Price + Qty columns so only Description + Total remain.
       The elements stay in the DOM for JS; they're just not visible. */
    .inv-table th:nth-child(2),
    .inv-table th:nth-child(3),
    .inv-table td:nth-child(2),
    .inv-table td:nth-child(3) { display: none; }

    .inv-brand h2 { font-size: 17px; }
    .inv-brand-details { font-size: 12px; }
    .inv-num  { font-size: 14px; }

    /* Suspended banner: tighten up */
    .billing-wrapper [style*="display:flex"] { flex-wrap: wrap; }
}

/* ===================== PAYSTACK CHECKOUT MODAL ===================== */
.pst-overlay { display: none; position: fixed; inset: 0; background: rgba(0,0,0,0.6); z-index: 1100; align-items: center; justify-content: center; }
.pst-box { background: #222221; width: 100%; max-width: 420px; border-radius: 12px; overflow: hidden; box-shadow: 0 24px 64px rgba(0,0,0,.6); border: 1px solid rgba(255,255,255,.07); }
.pst-header { background: rgba(255,255,255,.04); padding: 18px 24px; border-bottom: 1px solid rgba(255,255,255,.07); }
.pst-brand { font-size: 11px; font-weight: 700; color: #00C3F7; letter-spacing: 1.5px; text-transform: uppercase; margin-bottom: 4px; }
.pst-tagline { font-size: 13px; color: #9a9a95; }
.pst-tagline strong { color: #e2e2e0; font-weight: 700; }
.pst-options { padding: 8px 0; }
.pst-option { display: flex; align-items: center; gap: 14px; padding: 16px 24px; border-bottom: 1px solid rgba(255,255,255,.05); cursor: pointer; transition: background 0.15s; }
.pst-option:hover { background: rgba(255,255,255,.05); }
.pst-option-icon { width: 36px; height: 36px; border-radius: 8px; display: flex; align-items: center; justify-content: center; font-size: 14px; flex-shrink: 0; }
.pst-option-icon.mpesa  { background: rgba(16,185,129,.15); color: #6ee7b7; }
.pst-option-icon.airtel { background: rgba(239,68,68,.15);  color: #fca5a5; }
.pst-option-icon.card   { background: rgba(59,130,246,.15); color: #93c5fd; }
.pst-option-text { font-size: 15px; font-weight: 600; color: #e2e2e0; flex: 1; }
.pst-option-arrow { font-size: 12px; color: #9a9a95; }
.pst-footer { padding: 14px 24px; text-align: center; font-size: 11px; color: #9a9a95; border-top: 1px solid rgba(255,255,255,.05); }
.pst-footer i { color: #9a9a95; margin-right: 4px; }
.pst-cancel-btn { background: none; border: 1px solid rgba(255,255,255,.1); border-radius: 8px; padding: 8px 18px; color: #9a9a95; font-size: 13px; cursor: pointer; }
.pst-cancel-btn:hover { background: rgba(255,255,255,.07); color: #e2e2e0; }

/* ===================== MPESA STEP MODAL ===================== */
.mpesa-overlay {
    display: none; position: fixed; inset: 0;
    background: rgba(0,0,0,0.65);
    backdrop-filter: blur(4px); -webkit-backdrop-filter: blur(4px);
    z-index: 1200; align-items: center; justify-content: center;
}
.mpesa-box {
    background: #222221; width: 100%; max-width: 400px;
    border-radius: 16px; overflow: hidden;
    box-shadow: 0 32px 80px rgba(0,0,0,0.4);
    animation: modalSlideIn .2s ease;
}
.mpesa-topbar { background: rgba(255,255,255,.04); padding: 14px 20px; border-bottom: 1px solid rgba(255,255,255,.07); display: flex; justify-content: space-between; align-items: flex-start; }
.mpesa-topbar-left { display: flex; align-items: center; gap: 10px; }
.mpesa-topbar-logo { font-size: 18px; font-weight: 800; color: #00C3F7; }
.mpesa-topbar-type { font-size: 10px; text-transform: uppercase; letter-spacing: 1px; color: #9a9a95; }
.mpesa-topbar-right { text-align: right; font-size: 12px; color: #9a9a95; }
.mpesa-topbar-right strong { display: block; font-size: 14px; color: #e2e2e0; font-weight: 700; }
.mpesa-body { padding: 28px 24px; text-align: center; background: #222221; }
.mpesa-logo-badge { font-size: 24px; font-weight: 900; letter-spacing: -1px; margin-bottom: 18px; }
.mpesa-logo-badge span.m { color: #e2162d; }
.mpesa-logo-badge span.p { color: #138a36; }
.mpesa-logo-badge span.dot { color: #138a36; font-size: 14px; vertical-align: super; }
.mpesa-body h4 { font-size: 14px; color: #9a9a95; margin: 0 0 18px 0; font-weight: 400; line-height: 1.5; }

/* ── Phone input ─── */
.mpesa-phone-wrap { margin-bottom: 6px; }
.mpesa-phone-group {
    display: flex; align-items: stretch; border: 2px solid rgba(255,255,255,.1);
    border-radius: 12px; overflow: hidden; transition: border-color .2s; background: #1a1a19;
}
.mpesa-phone-group:focus-within { border-color: #138a36; box-shadow: 0 0 0 3px rgba(19,138,54,.18); }
.mpesa-phone-group.invalid { border-color: #DC2626; box-shadow: 0 0 0 3px rgba(220,38,38,.15); }
.mpesa-phone-group.valid   { border-color: #138a36; box-shadow: 0 0 0 3px rgba(19,138,54,.18); }
.mpesa-phone-prefix {
    background: rgba(255,255,255,.06); padding: 12px 12px 12px 14px;
    font-size: 16px; font-weight: 700; color: #e2e2e0;
    display: flex; align-items: center; gap: 6px;
    border-right: 1px solid rgba(255,255,255,.08); white-space: nowrap;
}
.mpesa-phone-prefix .flag { font-size: 18px; }
#mpesaPhone {
    flex: 1; padding: 12px 14px; border: none; outline: none;
    font-size: 20px; font-weight: 700; color: #e2e2e0;
    letter-spacing: 1.5px; background: transparent;
    min-width: 0;
}
#mpesaPhone::placeholder { font-weight: 400; letter-spacing: 0; color: rgba(255,255,255,.25); font-size: 16px; }
.mpesa-phone-status {
    width: 40px; display: flex; align-items: center; justify-content: center;
    font-size: 16px; flex-shrink: 0;
}
.mpesa-phone-hint { font-size: 11.5px; color: #9a9a95; margin-bottom: 16px; text-align: left; padding: 0 2px; min-height: 16px; }
.mpesa-phone-hint.err { color: #fca5a5; }
.mpesa-phone-hint.ok  { color: #6ee7b7; }

.mpesa-pay-btn {
    width: 100%; padding: 15px; background: #138a36; color: white;
    border: none; border-radius: 10px; font-size: 16px; font-weight: 800;
    cursor: pointer; margin-bottom: 14px; transition: background .15s, transform .1s;
    display: flex; align-items: center; justify-content: center; gap: 8px;
}
.mpesa-pay-btn:hover:not(:disabled) { background: #0f7a2e; transform: translateY(-1px); }
.mpesa-pay-btn:disabled { opacity: 0.65; cursor: not-allowed; transform: none; }
.mpesa-alt { font-size: 13px; color: #9a9a95; margin-bottom: 6px; }
.mpesa-alt a { color: #138a36; font-weight: 600; cursor: pointer; text-decoration: none; }
.mpesa-footer { padding: 14px 20px; border-top: 1px solid rgba(255,255,255,.06); display: flex; gap: 10px; justify-content: center; }

/* ── STK Waiting State ─── */
.stk-waiting { text-align: center; padding: 20px 0; }
.stk-phone-ring { font-size: 52px; display: inline-block; animation: phoneRing .9s ease-in-out infinite alternate; }
@keyframes phoneRing { from { transform: rotate(-12deg) scale(1); } to { transform: rotate(12deg) scale(1.05); } }
.stk-progress { width: 100%; height: 4px; background: rgba(255,255,255,.1); border-radius: 2px; margin: 18px 0; overflow: hidden; }
.stk-progress-bar { height: 100%; background: #138a36; border-radius: 2px; animation: stkLoad 2.5s ease-in-out infinite; }
@keyframes stkLoad { 0%{width:10%;margin-left:0} 50%{width:60%;margin-left:20%} 100%{width:10%;margin-left:80%} }
.stk-cb-note {
    background: rgba(16,185,129,.1); border: 1px solid rgba(16,185,129,.25); border-radius: 8px;
    padding: 10px 14px; font-size: 12px; color: #6ee7b7; text-align: left;
    margin-top: 14px; line-height: 1.6;
}
.stk-cb-note.warn { background: rgba(245,158,11,.1); border-color: rgba(245,158,11,.3); color: #fcd34d; }
</style>

<div class="main-content-wrapper billing-wrapper">
<div class="billing-container">

    <?php
    // Dunning walled garden — driven by actual DB status, not URL param alone.
    // URL params from requireTenantActive() are kept as a hint but DB is the authority.
    $dunningState = null;
    if (($tenant['status'] ?? '') === 'suspended') {
        $dunningState = 'suspended';
    } elseif (
        ($tenant['status'] ?? '') === 'trial' &&
        tenantExpiryPassed($tenant['trial_ends_at'] ?? null)
    ) {
        $dunningState = 'trial_expired';
    } elseif (
        ($tenant['status'] ?? '') === 'active' &&
        tenantExpiryPassed($tenant['subscription_ends_at'] ?? null)
    ) {
        $dunningState = 'subscription_expired';
    } elseif (empty($tenant)) {
        // Tenant row unreadable — fall back to whatever requireTenantActive() said.
        // Once the row does load the checks above are the authority: after a super
        // admin extends the expiry, a stale ?subscription_expired=1 sitting in an
        // open tab or a bookmark must not re-raise the wall.
        if (!empty($_GET['suspended']))            $dunningState = 'suspended';
        elseif (!empty($_GET['trial_expired']))    $dunningState = 'trial_expired';
        elseif (!empty($_GET['subscription_expired'])) $dunningState = 'subscription_expired';
    }

    if ($dunningState): ?>
    <div id="dunning-wall" style="
        position:fixed;inset:0;z-index:9999;
        background:rgba(10,10,9,0.92);backdrop-filter:blur(6px);-webkit-backdrop-filter:blur(6px);
        display:flex;align-items:center;justify-content:center;padding:20px;
    ">
        <div style="
            background:#1c1c1b;border-radius:20px;max-width:500px;width:100%;
            box-shadow:0 32px 80px rgba(0,0,0,.5),0 0 0 1px rgba(255,255,255,.06);
            overflow:hidden;text-align:center;
        ">
            <?php if ($dunningState === 'suspended'): ?>
            <div style="background:linear-gradient(135deg,#7f1d1d,#dc2626);padding:28px 24px;">
                <div style="font-size:40px;margin-bottom:10px;">🔒</div>
                <div style="font-size:20px;font-weight:800;color:#fff;margin-bottom:6px;">Account Suspended</div>
                <div style="font-size:13px;color:rgba(255,255,255,.75);">Your FortuNett platform access has been paused</div>
            </div>
            <div style="padding:28px 32px;">
                <p style="color:#d4d4d2;font-size:14px;line-height:1.7;margin-bottom:20px;">
                    An overdue platform invoice has put your account on hold. Your ISP dashboard and all features are currently inaccessible to your team.<br><br>
                    <strong style="color:#fca5a5;">Good news:</strong> Your account reactivates <em>automatically within minutes</em> of payment confirmation.
                </p>
                <button onclick="document.getElementById('dunning-wall').style.display='none';document.querySelector('.view-invoice-btn')?.click()" style="width:100%;padding:14px;background:linear-gradient(135deg,#b91c1c,#ef4444);color:#fff;border:none;border-radius:10px;font-size:15px;font-weight:700;cursor:pointer;margin-bottom:10px;">
                    View Invoice &amp; Pay Now
                </button>
                <div style="font-size:12px;color:#6b7280;">Pay via M-Pesa Paybill <strong style="color:#9ca3af;">400200</strong> &nbsp;|&nbsp; Support: <a href="mailto:support@fortunetttech.site" style="color:#60a5fa;text-decoration:none;">support@fortunetttech.site</a></div>
            </div>
            <?php elseif ($dunningState === 'subscription_expired'): ?>
            <div style="background:linear-gradient(135deg,#92400e,#d97706);padding:28px 24px;">
                <div style="font-size:40px;margin-bottom:10px;">📅</div>
                <div style="font-size:20px;font-weight:800;color:#fff;margin-bottom:6px;">Subscription Expired</div>
                <div style="font-size:13px;color:rgba(255,255,255,.75);">Your platform subscription period has ended</div>
            </div>
            <div style="padding:28px 32px;">
                <p style="color:#d4d4d2;font-size:14px;line-height:1.7;margin-bottom:20px;">
                    Your FortuNett subscription has expired. Please pay your outstanding invoice to restore full access to your ISP dashboard and all features.<br><br>
                    <strong style="color:#fcd34d;">Instant reactivation</strong> — your account is restored automatically within minutes of payment.
                </p>
                <button onclick="document.getElementById('dunning-wall').style.display='none';document.querySelector('.view-invoice-btn')?.click()" style="width:100%;padding:14px;background:linear-gradient(135deg,#b45309,#d97706);color:#fff;border:none;border-radius:10px;font-size:15px;font-weight:700;cursor:pointer;margin-bottom:10px;">
                    View Invoice &amp; Renew
                </button>
                <div style="font-size:12px;color:#6b7280;">Pay via M-Pesa Paybill <strong style="color:#9ca3af;">400200</strong> &nbsp;|&nbsp; Support: <a href="mailto:support@fortunetttech.site" style="color:#60a5fa;text-decoration:none;">support@fortunetttech.site</a></div>
            </div>
            <?php else: ?>
            <div style="background:linear-gradient(135deg,#4c1d95,#7c3aed);padding:28px 24px;">
                <div style="font-size:40px;margin-bottom:10px;">⏳</div>
                <div style="font-size:20px;font-weight:800;color:#fff;margin-bottom:6px;">Free Trial Ended</div>
                <div style="font-size:13px;color:rgba(255,255,255,.75);">Your 14-day trial period has expired</div>
            </div>
            <div style="padding:28px 32px;">
                <p style="color:#d4d4d2;font-size:14px;line-height:1.7;margin-bottom:20px;">
                    To continue managing your ISP and serving your customers, please pay your first platform invoice.<br><br>
                    <strong style="color:#c4b5fd;">Instant reactivation</strong> — your account is restored automatically within minutes of payment.
                </p>
                <button onclick="document.getElementById('dunning-wall').style.display='none';document.querySelector('.view-invoice-btn')?.click()" style="width:100%;padding:14px;background:linear-gradient(135deg,#6d28d9,#7c3aed);color:#fff;border:none;border-radius:10px;font-size:15px;font-weight:700;cursor:pointer;margin-bottom:10px;">
                    View Invoice &amp; Subscribe
                </button>
                <div style="font-size:12px;color:#6b7280;">Pay via M-Pesa Paybill <strong style="color:#9ca3af;">400200</strong> &nbsp;|&nbsp; Support: <a href="mailto:support@fortunetttech.site" style="color:#60a5fa;text-decoration:none;">support@fortunetttech.site</a></div>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- Header -->
    <div class="billing-header">
        <h2>Billing</h2>
        <p><?php echo date('F Y'); ?></p>
    </div>

    <div class="bill-summary-card">
        <div class="bill-icon-wrap"><i class="fas fa-file-invoice-dollar"></i></div>
        <div class="bill-info" style="flex:1;">
            <h3>Current Month – <?php echo date('F Y'); ?></h3>
            <p><?php echo $currentBill && $currentBill['due_date'] ? 'Due '.htmlspecialchars(date('d M Y',strtotime($currentBill['due_date']))) : 'Your platform subscription'; ?></p>
        </div>
        <div class="bill-amount-wrap">
            <div class="bill-amount"><span>KES </span><?php echo number_format($totalDue, 2); ?></div>
            <div style="font-size:12px; color:#9CA3AF; margin-top:4px;">Total Due</div>
        </div>
        <?php
        // Figures come from the stored invoice (see above) so the modal, the
        // STK amount and the super admin's view can never disagree.
        $viewBill = [
            'id'                => $currentBill['id'] ?? 0,
            'invoice_number'    => $currentBill['invoice_number'] ?? '',
            'billing_period'    => $currentMonthStart,
            'total_collections' => $currentRevenue,
            'base_fee'          => $baseMonthlyFee,
            'router_count'      => $currentBill ? $currentBill['router_count'] : $routerBase['router_count'],
            'router_fee_per_router' => $currentBill ? $currentBill['router_fee_per_router'] : $routerBase['router_fee_per_router'],
            'show_router_fee'   => $showBaseFees,
            'sms_message_count' => (int)($currentBill['sms_message_count'] ?? 0),
            'sms_units' => (int)($currentBill['sms_units'] ?? 0),
            'sms_amount' => (float)($currentBill['sms_amount'] ?? 0),
            'sms_rate' => (float)($currentBill['sms_rate'] ?? 0),
            'carryover_amount' => (float)($currentBill['carryover_amount'] ?? 0),
            'pppoe_subtotal'    => $pppoeSubtotal,
            'total_due'         => $serviceSubtotal,
            'due_date'          => $currentBill['due_date'] ?? null,
            'commission_rate'   => $hotspotRate,
            'commission_amount' => $hotspotFee,
            'pppoe_count'       => $pppoeCount,
            'pppoe_rate'        => $pppoeRate,
            'amount_paid'       => (float)($currentBill['amount_paid'] ?? 0),
            'balance_due'       => (float)($currentBill['balance_due'] ?? $totalDue),
            'status'            => $currentBill['status'] ?? 'pending',
            'billing_code'      => $platformBillingCode,
        ];
        ?>
        <button class="view-invoice-btn" onclick='openInvoiceModal(<?php echo json_encode($viewBill); ?>)'>
            <i class="fas fa-file-invoice"></i> <?php echo $totalDue>0 ? 'View & pay' : 'View invoice'; ?>
        </button>
    </div>

    <!-- Invoice History -->
        <?php if ($collectionError): ?>
            <p role="status">Collections are temporarily unavailable. Please refresh later.</p>
        <?php else: ?>
        <div class="collection-grid">
            <div class="collection-stat"><span>Collected this month</span><strong>KES <?php echo number_format($collectionMonths[$currentMonthStart]['collected'] ?? 0, 2); ?></strong></div>
            <div class="collection-stat"><span>Held by platform · before fees</span><strong>KES <?php echo number_format($outstandingPayout, 2); ?></strong></div>
            <div class="collection-stat"><span>Paid out this month</span><strong>KES <?php echo number_format($monthlyDisbursed, 2); ?></strong></div>
        </div>
        <?php endif; ?>
    <div class="withdrawal-card">
        <div>
            <h3>M-Pesa payout · KES <?= number_format($withdrawal['send_amount'] ?? 0,2) ?></h3>
            <p><?= htmlspecialchars($withdrawal ? ($withdrawal['reason'] ?: 'Send your available balance to '.($withdrawal['destination_display'] ?? $withdrawal['phone']).'.') : 'Payouts are temporarily unavailable.') ?></p>
        </div>
        <?php if($canWithdraw): ?><button type="button" class="view-invoice-btn" <?= empty($withdrawal['ready'])?'disabled':'' ?> onclick="document.getElementById('withdrawalDialog').showModal()">Withdraw</button><?php endif; ?>
    </div>
    <p id="payoutFeedback" role="status" style="color:#d4d4d2;"></p>
    <details class="history-card billing-details">
        <summary>Collection &amp; payout details</summary>
        <div style="padding:0 20px 16px;color:#9a9a95;font-size:13px;line-height:1.8;">
            Customer payments: <?= $collectionRoute['stk_own'] ? 'Direct to your M-Pesa account' : 'Collected through the platform' ?> · <a href="settings.php#payments">Payment settings</a><br>
            Platform collections this month: <strong><?php echo $collectionError ? 'Unavailable' : 'KES '.number_format($collectionMonths[$currentMonthStart]['platform_collected'] ?? 0, 2); ?></strong><br>
            SMS this month: <?= (int)$smsMonthUsage['units'] ?> units · KES <?= number_format($smsMonthUsage['amount'],2) ?>
        </div>
        <div class="history-card-header">Payout history</div>
        <div style="overflow-x:auto;"><table class="billing-history-table"><thead><tr><th>Date</th><th>Transfer reference</th><th>Collections settled</th><th>Cash received</th><th>Fees / invoice deduction</th><th>Notes</th></tr></thead><tbody>
        <?php foreach ($disbursementHistory as $disbursement): ?>
            <tr><td><?php echo htmlspecialchars($disbursement['disbursed_at']); ?></td><td><?php echo htmlspecialchars($disbursement['reference']); ?></td><td><?php echo number_format($disbursement['gross_amount'], 2); ?></td><td><?php echo number_format($disbursement['cash_amount'], 2); ?></td><td><?php echo number_format($disbursement['fees_amount'], 2); ?></td><td><?php echo htmlspecialchars($disbursement['notes']); ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$disbursementHistory): ?><tr><td colspan="6">No payouts yet.</td></tr><?php endif; ?>
        </tbody></table></div>
        <?php if($payoutBatches): ?>
        <div class="history-card-header">M-Pesa payouts</div>
        <div style="overflow-x:auto;"><table class="billing-history-table"><thead><tr><th>Date</th><th>Amount</th><th>Status</th><th>Reference</th></tr></thead><tbody>
        <?php foreach($payoutBatches as $batch): ?><tr><td><?= htmlspecialchars($batch['created_at']) ?></td><td>KES <?= number_format($batch['sent_amount'],2) ?></td><td><?= htmlspecialchars(match($batch['status']){'paid'=>'Paid','failed'=>'Failed','unknown'=>'Awaiting confirmation',default=>'Processing'}) ?></td><td><?= htmlspecialchars(($batch['transaction_id'] ?: '#'.$batch['id']).' · '.strtoupper($batch['payout_method']??'mpesa')) ?></td></tr><?php endforeach; ?>
        </tbody></table></div>
        <?php endif; ?>
    </details>
    <div class="history-card">
        <div class="history-card-header">Invoice History</div>
        <div style="overflow-x:auto;-webkit-overflow-scrolling:touch;">
            <table class="billing-history-table">
                <thead>
                    <tr>
                        <th>Period</th>
                        <th class="text-end">Amount</th>
                        <th class="text-center">Status</th>
                        <th class="text-end">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($bills as $bill):
                        $bill['show_router_fee']=$showBaseFees;
                        $bTotal = $bill['total_due'];
                        $isPaid = $bill['status'] === 'paid';
                    ?>
                    <tr>
                        <td style="font-weight:600; color:#e2e2e0;"><?php echo date('F Y', strtotime($bill['billing_period'])); ?></td>
                        <td class="text-end" style="font-weight:700; color:#e2e2e0;">KES <?php echo number_format($bTotal, 2); ?></td>
                        <td class="text-center">
                            <span style="display:inline-flex;align-items:center;gap:5px;padding:4px 10px;border-radius:20px;font-size:12px;font-weight:600;
                                background:<?php echo $isPaid ? 'rgba(16,185,129,.15)' : 'rgba(245,158,11,.15)'; ?>;
                                color:<?php echo $isPaid ? '#6ee7b7' : '#fcd34d'; ?>;
                                border:1px solid <?php echo $isPaid ? 'rgba(16,185,129,.25)' : 'rgba(245,158,11,.25)'; ?>;">
                                <?php if ($isPaid): ?><span style="width:6px;height:6px;border-radius:50%;background:#10b981;"></span><?php endif; ?>
                                <?php echo ucfirst($bill['status']); ?>
                            </span>
                        </td>
                        <td class="text-end" style="padding-right:20px;">
                            <button style="background:rgba(255,255,255,.07);border:1px solid rgba(255,255,255,.12);color:#e2e2e0;padding:5px 14px;border-radius:6px;font-size:13px;cursor:pointer;transition:background .15s;"
                                onmouseover="this.style.background='rgba(255,255,255,.12)'"
                                onmouseout="this.style.background='rgba(255,255,255,.07)'"
                                onclick='openInvoiceModal(<?php echo json_encode($bill); ?>)'>View</button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
</div>

<!-- ========================= INVOICE MODAL ========================= -->
<dialog id="withdrawalDialog" aria-labelledby="withdrawalTitle">
    <h3 id="withdrawalTitle">Confirm M-Pesa payout</h3>
    <p>Send <strong>KES <?= number_format($withdrawal['send_amount'] ?? 0,2) ?></strong> to <strong><?= htmlspecialchars($withdrawal['destination_display'] ?? $withdrawal['phone'] ?? '') ?></strong> using <?= ($withdrawal['method'] ?? 'mpesa') === 'bank' ? 'B2B bank settlement' : 'M-Pesa' ?>?</p>
    <p>Platform commission is already deducted. Any balance below KES 1 stays available for your next payout.</p>
    <div class="withdrawal-actions"><button type="button" class="view-invoice-btn" id="confirmWithdrawal">Confirm payout</button><button type="button" onclick="document.getElementById('withdrawalDialog').close()">Cancel</button></div>
</dialog>
<script>
document.getElementById('confirmWithdrawal').addEventListener('click',async function(){
    const feedback=document.getElementById('payoutFeedback');this.disabled=true;
    feedback.textContent='Submitting your payout…';
    const body=new FormData();body.append('csrf',<?= json_encode($_SESSION['billing_csrf']) ?>);body.append('request_id',<?= json_encode($payoutRequest) ?>);body.append('confirmed','1');
    try {
        const response=await fetch('api/tenant_payout.php',{method:'POST',body});const data=await response.json();
        feedback.textContent=data.message || 'Could not read payout status. Refresh billing before trying again.';
        document.getElementById('withdrawalDialog').close();
        if(data.success)setTimeout(()=>location.reload(),4000);
        else this.disabled=false;
    }catch(error){feedback.textContent='Confirmation is delayed. Refresh billing to check payout history before trying again.';document.getElementById('withdrawalDialog').close();}
});
</script>
<div class="inv-overlay" id="invoiceModal" onclick="closeIfBg(event, 'invoiceModal')">
<div class="inv-box">
    <!-- Modal Header -->
    <div class="inv-modal-header">
        <div class="inv-modal-header-left">
            <div class="inv-modal-header-icon"><i class="fas fa-file-invoice-dollar"></i></div>
            <div>
                <div class="inv-modal-header-title">Platform Invoice</div>
                <div class="inv-modal-header-sub" id="invHeaderSub">FortuNett Technologies</div>
            </div>
        </div>
        <button class="inv-close" onclick="closeModal('invoiceModal')" title="Close">
            <i class="fas fa-times"></i>
        </button>
    </div>

    <!-- Invoice Paper (scrollable) -->
    <div class="inv-paper">
        <!-- TOP: FortuNett (left) | INVOICE # (right) -->
        <div class="inv-top">
            <div class="inv-brand">
                <h2>FortuNett Technologies Ltd.</h2>
                <div class="inv-brand-details">
                    fortunettech1@gmail.com<br>
                    0729909387<br>
                    Thika Kiambu County<br>
                    <em style="font-size:11px; color:#9CA3AF;">Your Trusted ISP Management Platform</em>
                </div>
            </div>
            <div class="inv-number-block">
                <div class="inv-label">Invoice</div>
                <div class="inv-num" id="invNumber"><?php echo htmlspecialchars($invoiceNumber); ?></div>
                <div class="inv-dates">
                    <strong>Date:</strong> <span id="invDate"><?php echo $issueDate; ?></span><br>
                    <strong>Due:</strong> <span id="invDue"><?php echo $dueDate; ?></span>
                </div>
            </div>
        </div>

        <hr class="inv-divider-accent">

        <!-- BILL TO & STATUS -->
        <div class="inv-bill-status">
            <div class="inv-bill-to">
                <div class="inv-bill-to-label">Bill To</div>
                <div class="inv-bill-to-name" id="invBillName"><?php echo htmlspecialchars($orgName); ?></div>
                <div class="inv-bill-to-details">
                    <?php echo htmlspecialchars($adminEmail); ?><br>
                    <?php if ($adminPhone): ?><?php echo htmlspecialchars($adminPhone); ?><?php endif; ?>
                </div>
            </div>
            <div>
                <span class="inv-status-badge pending" id="invStatusBadge">PENDING</span>
            </div>
        </div>

        <!-- LINE ITEMS TABLE -->
        <table class="inv-table" id="invLineItems">
            <thead>
                <tr>
                    <th>Description</th>
                    <th>Price</th>
                    <th>Qty</th>
                    <th>Total</th>
                </tr>
            </thead>
            <tbody>
                <tr id="invRouterFeeRow" style="display:none">
                    <td><div class="desc-main" id="invRouterFeeLabel">Monthly Router Fee</div><div class="desc-sub" id="invRouterFeeDescription">Monthly fee per configured MikroTik</div></td>
                    <td id="invMonthlyRate">KES <?php echo number_format($baseMonthlyFee, 2); ?></td>
                    <td id="invRouterQty">0 routers</td>
                    <td id="invMonthlyFee">KES <?php echo number_format($baseMonthlyFee, 2); ?></td>
                </tr>
                <tr id="invPppoeFeeRow" style="display:none">
                    <td>
                        <div class="desc-main">Platform Fee</div>
                        <div class="desc-sub">Monthly ISP management fee — per active user</div>
                    </td>
                    <td id="invPppoeRate">KES <?php echo number_format($pppoeRate, 2); ?>/user</td>
                    <td id="invPppoeQty"><?php echo $pppoeCount; ?> user<?php echo $pppoeCount !== 1 ? 's' : ''; ?></td>
                    <td id="invBaseFee">KES <?php echo number_format($pppoeSubtotal, 2); ?></td>
                </tr>
                <tr>
                    <td>
                        <div class="desc-main">Hotspot Commission</div>
                        <div class="desc-sub">Commission on customer collections this month (KES <?php echo number_format($currentRevenue, 2); ?>)</div>
                    </td>
                    <td id="invCommRate"><?php echo round($hotspotRate * 100, 2); ?>%</td>
                    <td>1</td>
                    <td id="invCommAmt">KES <?php echo number_format($hotspotFee, 2); ?></td>
                </tr>
                <tr id="invCarryoverRow"><td><div class="desc-main">Prior-period collections commission</div><div class="desc-sub">Unbilled commission carried from earlier months</div></td><td>?</td><td>1</td><td id="invCarryoverAmount">KES 0.00</td></tr>
                <tr id="invSmsRow">
                    <td><div class="desc-main">Platform SMS</div><div class="desc-sub" id="invSmsDescription">Accepted customer messages</div></td>
                    <td id="invSmsRate">KES 0.00/unit</td><td id="invSmsQty">0 units</td><td id="invSmsAmount">KES 0.00</td>
                </tr>
            </tbody>
            <tfoot>
                <tr class="subtotal-row">
                    <td colspan="3" style="text-align:right;">Service Subtotal</td>
                    <td id="invServiceSubtotal">KES <?php echo number_format($serviceSubtotal, 2); ?></td>
                </tr>
                <tr class="subtotal-row">
                    <td colspan="3" style="text-align:right;">Amount Paid</td>
                    <td id="invAmountPaid">KES <?php echo number_format((float)($currentBill['amount_paid'] ?? 0), 2); ?></td>
                </tr>
                <tr class="total-row">
                    <td colspan="3" style="text-align:right; font-weight:800;">Total Due</td>
                    <td id="invTotalDue">KES <?php echo number_format($totalDue, 2); ?></td>
                </tr>
            </tfoot>
        </table>

        <!-- Footer note -->
        <div style="text-align:center; font-size:11px; color:#9CA3AF; margin-top:8px;">
            Thank you for your business! For billing inquiries, contact fortunettech1@gmail.com<br>
            Access your account at <a href="#" style="color:#3B6EA5;">fortunetttech.site</a> &nbsp;|&nbsp; © <?php echo date('Y'); ?> FortuNett Technologies Ltd. All rights reserved.
        </div>
    </div>

    <!-- PAY NOW BAR -->
    <div class="inv-pay-bar" id="invPayBar">
        <div>
            <div class="inv-pay-bar-text">Payment methods accepted</div>
            <div class="inv-pay-bar-methods">
                <span class="inv-pay-method-icon">M-Pesa</span>
                <span class="inv-pay-method-icon">Airtel</span>
                <span class="inv-pay-method-icon">Card</span>
            </div>
        </div>
        <div>
            <div class="inv-pay-bar-text">Amount due</div>
            <div class="inv-pay-bar-amount" id="invPayBarAmt">KES <?php echo number_format($totalDue, 2); ?></div>
        </div>
        <button class="inv-pay-now-btn" id="invPayNowBtn" onclick="openPaystackModal()">
            Pay Now <i class="fas fa-arrow-right"></i>
        </button>
    </div>
</div>
</div>

<!-- ========================= PAYSTACK CHECKOUT MODAL ========================= -->
<div class="pst-overlay" id="paystackModal" onclick="closeIfBg(event, 'paystackModal')">
<div class="pst-box">
    <div class="pst-header">
        <div class="pst-brand">Paystack Checkout</div>
        <div class="pst-tagline">Use one of the payment methods below to pay <strong id="pstAmount">KES 0</strong> to FortuNett Technologies</div>
    </div>
    <div class="pst-options">
        <div class="pst-option" onclick="openMpesaStep('stk')">
            <div class="pst-option-icon mpesa"><i class="fas fa-mobile-alt"></i></div>
            <div class="pst-option-text">Pay with M-PESA</div>
            <div class="pst-option-arrow"><i class="fas fa-chevron-right"></i></div>
        </div>
        <div class="pst-option" onclick="openMpesaStep('till')">
            <div class="pst-option-icon mpesa"><i class="fas fa-store"></i></div>
            <div class="pst-option-text">Pay with M-PESA Till</div>
            <div class="pst-option-arrow"><i class="fas fa-chevron-right"></i></div>
        </div>
        <div class="pst-option" onclick="openMpesaStep('airtel')">
            <div class="pst-option-icon airtel"><i class="fas fa-sim-card"></i></div>
            <div class="pst-option-text">Pay with Airtel Money</div>
            <div class="pst-option-arrow"><i class="fas fa-chevron-right"></i></div>
        </div>
        <div class="pst-option" onclick="openMpesaStep('card')">
            <div class="pst-option-icon card"><i class="fas fa-credit-card"></i></div>
            <div class="pst-option-text">Pay with Card</div>
            <div class="pst-option-arrow"><i class="fas fa-chevron-right"></i></div>
        </div>
    </div>
    <div class="pst-footer">
        <button class="pst-cancel-btn" onclick="closeModal('paystackModal')">&times; Cancel Payment</button>
        <br><br>
        <i class="fas fa-lock"></i> Secured by <strong>paystack</strong>
    </div>
</div>
</div>

<!-- ========================= M-PESA STK MODAL ========================= -->
<div class="mpesa-overlay" id="mpesaModal" onclick="closeIfBg(event, 'mpesaModal')">
<div class="mpesa-box">
    <!-- Top bar: Logo + email + amount -->
    <div class="mpesa-topbar">
        <div class="mpesa-topbar-left">
            <div>
                <div class="mpesa-topbar-logo">paystack</div>
                <div class="mpesa-topbar-type" id="mpesaMethodLabel">Pay with M-PESA</div>
            </div>
        </div>
        <div class="mpesa-topbar-right">
            <span><?php echo htmlspecialchars($adminEmail ?: 'fortunettech1@gmail.com'); ?></span>
            <strong id="mpesaTopAmt">Pay KES 0</strong>
        </div>
    </div>

    <!-- Body -->
    <div class="mpesa-body" id="mpesaInputSection">
        <!-- M-Pesa Logo -->
        <div class="mpesa-logo-badge">
            <span class="m">M</span><span class="dot">-</span><span class="p">PESA</span>
        </div>

        <h4>Enter your M-Pesa number to receive<br>the payment prompt on your phone</h4>

        <!-- Smart phone input -->
        <div class="mpesa-phone-wrap">
            <div class="mpesa-phone-group" id="mpesaPhoneGroup">
                <div class="mpesa-phone-prefix">
                    <span class="flag">🇰🇪</span> +254
                </div>
                <input type="tel" id="mpesaPhone" maxlength="9"
                       placeholder="7XX XXX XXX"
                       oninput="onPhoneInput(this)"
                       onkeypress="return event.charCode>=48&&event.charCode<=57">
                <div class="mpesa-phone-status" id="mpesaPhoneStatus"></div>
            </div>
            <div class="mpesa-phone-hint" id="mpesaPhoneHint">e.g. 0712 345 678 or 0700 000 000</div>
        </div>

        <button class="mpesa-pay-btn" id="mpesaPayBtn" onclick="submitMpesaPayment()" disabled>
            <i class="fas fa-lock" style="font-size:14px;opacity:.8;"></i>
            Pay KES <span id="mpesaPayBtnAmt">0</span>
        </button>

        <div class="mpesa-alt">No STK Push? <a onclick="switchToPaybill()">Pay via Paybill manually</a></div>
    </div>

    <!-- Waiting for PIN Section (hidden initially) -->
    <div class="mpesa-body stk-waiting" id="mpesaWaitSection" style="display:none;">
        <div class="stk-phone-ring">📱</div>
        <h4 style="font-size:17px; font-weight:700; color:#111827; margin:14px 0 8px;">Check your phone!</h4>
        <p style="color:#6B7280; font-size:13px; line-height:1.6;">
            An M-Pesa prompt has been sent to<br>
            <strong id="mpesaPhoneDisplay" style="color:#111827; font-size:15px;"></strong><br>
            Enter your <strong>M-Pesa PIN</strong> to complete payment.
        </p>
        <div class="stk-progress"><div class="stk-progress-bar"></div></div>
        <div id="stkCallbackNote" class="stk-cb-note">
            <strong>✅ Payment will auto-confirm</strong> once you enter your PIN —
            your callback URL is configured and Safaricom will notify the system automatically.
        </div>
        <p style="font-size:12px; color:#9CA3AF; margin-top:12px;">
            Didn't get the prompt?
            <a href="#" onclick="resetToPhoneInput()" style="color:#138a36;font-weight:600;">Try again</a>
            &nbsp;·&nbsp;
            <a href="payments.php" style="color:#6B7280;">Verify manually in Payments</a>
        </p>
    </div>

    <!-- Footer buttons -->
    <div class="mpesa-footer" id="mpesaFooter">
        <button class="pst-cancel-btn" onclick="closeModal('mpesaModal'); document.getElementById('paystackModal').style.display='flex';">
            ⇐ Change Payment Method
        </button>
        <button class="pst-cancel-btn" onclick="closeModal('mpesaModal')">
            &times; Cancel Payment
        </button>
    </div>
</div>
</div>

<style>
@keyframes loadbar {
    0%   { width: 20px; opacity: 0.4; }
    50%  { width: 100px; opacity: 1; }
    100% { width: 20px; opacity: 0.4; }
}
</style>

<script>
let currentInvoiceAmount = <?php echo $totalDue; ?>;
let currentBillId        = <?php echo (int)($viewBill['id'] ?? 0); ?>;
let currentMpesaMethod   = 'stk';
const isSandbox          = <?php echo MPESA_ENV === 'sandbox' ? 'true' : 'false'; ?>;

// ════════════════════════════════════════
// Invoice Modal
// ════════════════════════════════════════
function openInvoiceModal(bill) {
    const base       = parseFloat(bill.base_fee || 0);
    const pppoe      = parseFloat(bill.pppoe_subtotal || 0);
    const comm       = parseFloat(bill.commission_amount || 0);
    const sms = Number(bill.sms_amount || 0);
    const carryover = Number(bill.carryover_amount || 0);
    document.getElementById('invCarryoverAmount').textContent = 'KES ' + fmt(carryover);
    document.getElementById('invCarryoverRow').style.display = carryover > 0 ? '' : 'none';
    const total      = Number(bill.total_due ?? (base + pppoe + comm + sms + carryover));
    const smsUnits = Number(bill.sms_units || 0);
    document.getElementById("invSmsQty").textContent = smsUnits + (smsUnits === 1 ? " unit" : " units");
    const smsRate = Number(bill.sms_rate ?? (smsUnits ? sms / smsUnits : 0));
    document.getElementById("invSmsRate").textContent = 'KES ' + smsRate.toFixed(4) + '/unit';
    document.getElementById("invSmsAmount").textContent = "KES " + fmt(sms);
    document.getElementById("invSmsDescription").textContent = "Accepted customer messages using platform SMS";
    const paid       = Number(bill.amount_paid ?? 0);
    const balance    = Number(bill.balance_due ?? Math.max(total - paid, 0));
    const rate       = Number(bill.commission_rate ?? 0.03) * 100;
    const pppoeRate  = Number(bill.pppoe_rate ?? 25);
    const pppoeCount = parseInt(bill.pppoe_count || 0);

    document.getElementById('invPppoeRate').textContent       = 'KES ' + fmt(pppoeRate) + '/user';
    document.getElementById('invPppoeQty').textContent        = pppoeCount + ' user' + (pppoeCount !== 1 ? 's' : '');
    document.getElementById('invBaseFee').textContent         = 'KES ' + fmt(pppoe);
    document.getElementById('invPppoeFeeRow').style.display   = pppoe > 0 ? '' : 'none';
    const hasRouterSnapshot = bill.router_count != null;
    const routerQty = hasRouterSnapshot ? Number(bill.router_count) : 1;
    const routerRate = bill.router_fee_per_router == null ? base : Number(bill.router_fee_per_router);
    document.getElementById('invRouterFeeRow').style.display = base > 0 && bill.show_router_fee !== false ? '' : 'none';
    document.getElementById('invRouterFeeLabel').textContent = bill.router_count == null ? 'Monthly fee (previous billing)' : 'Monthly Router Fee';
    document.getElementById('invRouterQty').textContent = hasRouterSnapshot ? routerQty + ' router' + (routerQty !== 1 ? 's' : '') : '1 month';
    document.getElementById('invRouterFeeDescription').textContent = hasRouterSnapshot ? 'Monthly fee per configured MikroTik' : 'Previous monthly subscription fee';
    document.getElementById('invMonthlyRate').textContent = 'KES ' + fmt(routerRate) + (hasRouterSnapshot ? '/router' : '/month');
    document.getElementById('invMonthlyFee').textContent      = 'KES ' + fmt(base);
    document.getElementById('invAmountPaid').textContent      = 'KES ' + fmt(paid);
    document.getElementById('invCommRate').textContent        = rate.toFixed(2) + '%';
    document.getElementById('invCommAmt').textContent         = 'KES ' + fmt(comm);
    document.getElementById('invServiceSubtotal').textContent = 'KES ' + fmt(total);
    document.getElementById('invTotalDue').textContent        = 'KES ' + fmt(balance);
    document.getElementById('invPayBarAmt').textContent       = 'KES ' + fmt(balance);
    currentInvoiceAmount = balance;
    currentBillId        = parseInt(bill.id || 0);

    // Period + due date + invoice number
    if (bill.billing_period) {
        const d = new Date(bill.billing_period + 'T00:00:00');
        document.getElementById('invDate').textContent = d.toLocaleDateString('en-GB', {day:'2-digit',month:'short',year:'numeric'});
        const due = new Date(d.getFullYear(), d.getMonth() + 1, 0);
        if (bill.due_date) due.setTime(new Date(bill.due_date + 'T00:00:00').getTime());
        document.getElementById('invDue').textContent = due.toLocaleDateString('en-GB', {day:'2-digit',month:'short',year:'numeric'});

        // Reconstruct invoice number from billing period (format: INV-ORGSLUG/YYYYMMDD)
        const y   = d.getFullYear();
        const mo  = String(d.getMonth() + 1).padStart(2, '0');
        const day = String(d.getDate()).padStart(2, '0');
        document.getElementById('invNumber').textContent = bill.invoice_number || ('INV-<?php echo htmlspecialchars($orgSlug); ?>/' + y + mo + day);

        // Header subtitle
        const sub = document.getElementById('invHeaderSub');
        if (sub) sub.textContent = d.toLocaleDateString('en-GB', {month:'long', year:'numeric'});
    }

    const badge  = document.getElementById('invStatusBadge');
    const isPaid = bill.status === 'paid';
    badge.textContent = isPaid ? '✅ PAID' : '⏳ PENDING';
    badge.className   = 'inv-status-badge ' + (isPaid ? 'paid' : 'pending');

    document.getElementById('invPayBar').style.display = isPaid ? 'none' : 'flex';
    document.getElementById('invoiceModal').style.display = 'flex';
}

// ════════════════════════════════════════
// Checkout flow
// ════════════════════════════════════════
function openPaystackModal() {
    closeModal('invoiceModal');
    document.getElementById('pstAmount').textContent = 'KES ' + fmt(currentInvoiceAmount);
    document.getElementById('paystackModal').style.display = 'flex';
}

function openMpesaStep(method) {
    currentMpesaMethod = method;
    closeModal('paystackModal');

    const labels = { stk:'Pay with M-PESA', till:'Pay via Paybill', airtel:'Pay with Airtel Money', card:'Pay via Bank/Card' };
    document.getElementById('mpesaMethodLabel').textContent = labels[method] || 'Pay';
    document.getElementById('mpesaTopAmt').textContent      = 'Pay KES ' + fmt(currentInvoiceAmount);
    document.getElementById('mpesaPayBtnAmt').textContent   = fmt(currentInvoiceAmount);

    document.getElementById('mpesaWaitSection').style.display = 'none';
    document.getElementById('mpesaFooter').style.display      = 'flex';

    if (method === 'stk') {
        resetToPhoneInput();
    } else if (method === 'till') {
        showTillPayment();
    } else if (method === 'airtel') {
        showAirtelPayment();
    } else if (method === 'card') {
        showCardPayment();
    }
    document.getElementById('mpesaModal').style.display = 'flex';
}

function showTillPayment() {
    const shortcode = <?php echo json_encode($mpesaConfig['shortcode'] ?: 'Contact support for paybill'); ?>;
    const invNo = (document.getElementById('invNumber')?.textContent || '').trim() || 'INV-FORTUNETT';
    document.getElementById('mpesaInputSection').style.display = 'block';
    document.getElementById('mpesaInputSection').innerHTML = `
        <div class="mpesa-logo-badge"><span class="m">M</span><span class="dot">-</span><span class="p">PESA</span></div>
        <h4 style="font-weight:700;color:#111827;margin-bottom:12px;">Pay via M-PESA Paybill</h4>
        <div style="background:#F0FDF4;border:1px solid #BBF7D0;border-radius:10px;padding:16px;margin-bottom:16px;text-align:left;font-size:13px;line-height:2.1;">
            1. Open M-PESA → <strong>Lipa na M-PESA → Pay Bill</strong><br>
            2. Business No: <strong style="font-size:16px;color:#065F46;">${shortcode}</strong><br>
            3. Account No: <strong>${invNo}</strong><br>
            4. Amount: <strong>KES ${fmt(currentInvoiceAmount)}</strong><br>
            5. Enter your M-PESA PIN and confirm
        </div>
        <button onclick="promptManualRef('mpesa')" style="width:100%;padding:13px;background:#138a36;color:#fff;border:none;border-radius:8px;font-size:15px;font-weight:700;cursor:pointer;">
            <i class="fas fa-check" style="margin-right:6px;"></i>I've Paid — Enter Reference
        </button>`;
}

function showAirtelPayment() {
    document.getElementById('mpesaInputSection').style.display = 'block';
    document.getElementById('mpesaInputSection').innerHTML = `
        <div style="text-align:center;margin-bottom:12px;">
            <div style="width:52px;height:52px;background:rgba(239,68,68,.12);border-radius:14px;display:inline-flex;align-items:center;justify-content:center;font-size:22px;">📱</div>
        </div>
        <h4 style="font-weight:700;color:#111827;margin-bottom:12px;">Pay via Airtel Money</h4>
        <div style="background:#FFF7ED;border:1px solid #FED7AA;border-radius:10px;padding:16px;margin-bottom:16px;text-align:left;font-size:13px;line-height:2.1;">
            1. Dial <strong>*334#</strong> on your Airtel line<br>
            2. Select <strong>Make Payments → Pay Bill</strong><br>
            3. Business No: <strong>FortuNett Technologies</strong><br>
            4. Account No: <strong>${(document.getElementById('invNumber')?.textContent || '').trim()}</strong><br>
            5. Amount: <strong>KES ${fmt(currentInvoiceAmount)}</strong><br>
            6. Confirm with your Airtel PIN
        </div>
        <button onclick="promptManualRef('airtel')" style="width:100%;padding:13px;background:#DC2626;color:#fff;border:none;border-radius:8px;font-size:15px;font-weight:700;cursor:pointer;">
            <i class="fas fa-check" style="margin-right:6px;"></i>I've Paid — Enter Reference
        </button>`;
}

function showCardPayment() {
    document.getElementById('mpesaInputSection').style.display = 'block';
    document.getElementById('mpesaInputSection').innerHTML = `
        <h4 style="font-weight:700;color:#111827;margin-bottom:12px;"><i class="fas fa-university" style="margin-right:8px;color:#3B82F6;"></i>Pay via Bank Transfer</h4>
        <div style="background:#EFF6FF;border:1px solid #BFDBFE;border-radius:10px;padding:16px;margin-bottom:16px;text-align:left;font-size:13px;line-height:2.1;">
            Bank: <strong>Equity Bank Kenya</strong><br>
            Account Name: <strong>FortuNett Technologies Ltd</strong><br>
            Account No: <strong>0111234567890</strong><br>
            Branch: <strong>Upper Hill, Nairobi</strong><br>
            Amount: <strong>KES ${fmt(currentInvoiceAmount)}</strong><br>
            Reference: <strong>${(document.getElementById('invNumber')?.textContent || '').trim()}</strong>
        </div>
        <button onclick="promptManualRef('bank')" style="width:100%;padding:13px;background:#1E3A8A;color:#fff;border:none;border-radius:8px;font-size:15px;font-weight:700;cursor:pointer;">
            <i class="fas fa-check" style="margin-right:6px;"></i>I've Paid — Enter Reference
        </button>`;
}

function promptManualRef(method) {
    const ref = prompt('Enter your payment reference (M-Pesa code, Airtel ref, or bank transaction ID):');
    if (!ref || ref.trim().length < 4) return;
    submitManualPayment(ref.trim(), method);
}

function submitManualPayment(ref, method) {
    const fd = new FormData();
    fd.append('bill_id',   currentBillId);
    fd.append('reference', ref);
    fd.append('method',    method || currentMpesaMethod);
    fd.append('amount',    currentInvoiceAmount);
    fetch('api/billing/mark_bill_paid.php', { method:'POST', body:fd })
        .then(r => r.json())
        .then(d => {
            if (d.success) {
                closeModal('mpesaModal');
                showBillingToast('Payment recorded! Invoice marked as paid.', 'success');
                setTimeout(() => location.reload(), 1800);
            } else {
                showBillingToast(d.message || 'Could not record payment', 'error');
            }
        })
        .catch(() => showBillingToast('Network error. Please try again.', 'error'));
}

let stkPollTimer = null;
function pollInvoicePaid(checkoutId, billId) {
    let attempts = 0;
    stkPollTimer = setInterval(() => {
        attempts++;
        const fd = new FormData();
        fd.append('bill_id',     billId);
        fd.append('checkout_id', checkoutId);
        fetch('api/billing/check_bill_status.php', { method:'POST', body:fd })
            .then(r => r.json())
            .then(d => {
                if (d.paid) {
                    clearInterval(stkPollTimer);
                    showBillingToast('✅ Payment confirmed! Invoice marked as paid.', 'success');
                    setTimeout(() => location.reload(), 1500);
                }
            })
            .catch(() => {});
        if (attempts >= 24) clearInterval(stkPollTimer); // 24 × 5s = 2 min
    }, 5000);
}

function resetToPhoneInput() {
    document.getElementById('mpesaInputSection').style.display = 'block';
    document.getElementById('mpesaWaitSection').style.display  = 'none';
    document.getElementById('mpesaFooter').style.display       = 'flex';
    // Re-enable button, re-validate phone
    const ph = document.getElementById('mpesaPhone');
    if (ph) onPhoneInput(ph);
}

function switchToPaybill() {
    closeModal('mpesaModal');
    const usingOwn  = <?php echo $mpesaConfig['using_own'] ? 'true' : 'false'; ?>;
    const shortcode = <?php echo json_encode($mpesaConfig['shortcode']); ?>;
    const scLabel   = shortcode || (usingOwn ? 'Your M-Pesa Shortcode' : 'FortuNett Paybill');
    const note      = usingOwn
        ? '<div style="background:rgba(16,185,129,.12);border:1px solid rgba(16,185,129,.25);color:#6ee7b7;border-radius:8px;padding:10px 14px;font-size:12px;margin-bottom:12px;"><i class="fas fa-check-circle" style="margin-right:6px;"></i>Using <strong>your own M-Pesa shortcode</strong></div>'
        : '<div style="background:rgba(59,130,246,.1);border:1px solid rgba(59,130,246,.2);color:#93c5fd;border-radius:8px;padding:10px 14px;font-size:12px;margin-bottom:12px;"><i class="fas fa-info-circle" style="margin-right:6px;"></i>Using FortuNett platform paybill — configure your own in <a href="settings.php#payments" style="color:#93c5fd;font-weight:600;">Settings → Payments</a></div>';
    document.getElementById('mpesaInputSection').innerHTML = `
        <div class="mpesa-logo-badge"><span class="m">M</span><span class="dot">-</span><span class="p">PESA</span></div>
        <h4 style="font-weight:700;color:#111827;">Pay via M-PESA Paybill</h4>
        ${note}
        <div style="background:#F0FDF4;border-radius:10px;padding:16px;margin-bottom:16px;text-align:left;font-size:13px;line-height:1.9;">
            <strong>Steps:</strong><br>
            1. Open <b>M-PESA</b> on your phone<br>
            2. Select <b>Lipa na M-PESA → Pay Bill</b><br>
            3. Business No: <b>${scLabel}</b><br>
            4. Account No: <b><?php echo htmlspecialchars($orgName); ?></b><br>
            5. Amount: <b>KES ${fmt(currentInvoiceAmount)}</b><br>
            6. Enter your M-PESA PIN and confirm
        </div>
        <p style="font-size:12px;color:#6B7280;">Once paid, record the reference code in the
            <a href="payments.php" style="color:#138a36;font-weight:600;">Payments page</a>.</p>
    `;
    document.getElementById('mpesaModal').style.display = 'flex';
}

// ════════════════════════════════════════
// Phone input: live formatting & validation
// ════════════════════════════════════════
function onPhoneInput(el) {
    // Strip non-digits
    let raw = el.value.replace(/\D/g, '');
    // Max 9 digits after the +254 prefix (7XXXXXXXX)
    if (raw.length > 9) raw = raw.slice(0, 9);
    el.value = raw;

    const group  = document.getElementById('mpesaPhoneGroup');
    const hint   = document.getElementById('mpesaPhoneHint');
    const status = document.getElementById('mpesaPhoneStatus');
    const btn    = document.getElementById('mpesaPayBtn');

    if (raw.length === 0) {
        group.className  = 'mpesa-phone-group';
        hint.textContent = 'e.g. 0712 345 678 or 0700 000 000';
        hint.className   = 'mpesa-phone-hint';
        status.textContent = '';
        if (btn) btn.disabled = true;
        return;
    }

    // Must start with 7 (Safaricom) or some valid prefix
    const valid = raw.length === 9 && /^[17]/.test(raw);

    if (raw.length < 9) {
        group.className  = 'mpesa-phone-group';
        hint.textContent = `${9 - raw.length} more digits needed`;
        hint.className   = 'mpesa-phone-hint';
        status.textContent = '';
        if (btn) btn.disabled = true;
    } else if (!valid) {
        group.className  = 'mpesa-phone-group invalid';
        hint.textContent = 'Number should start with 07XX... (Safaricom) or 01XX...';
        hint.className   = 'mpesa-phone-hint err';
        status.innerHTML = '<span style="color:#DC2626">✕</span>';
        if (btn) btn.disabled = true;
    } else {
        group.className  = 'mpesa-phone-group valid';
        hint.textContent = 'Sending prompt to: +254 ' + raw.slice(0,3) + ' ' + raw.slice(3,6) + ' ' + raw.slice(6);
        hint.className   = 'mpesa-phone-hint ok';
        status.innerHTML = '<span style="color:#059669">✓</span>';
        if (btn) btn.disabled = false;
    }
}

// ════════════════════════════════════════
// Submit STK Push
// ════════════════════════════════════════
function submitMpesaPayment() {
    const rawDigits = document.getElementById('mpesaPhone')?.value?.replace(/\D/g,'') || '';
    if (rawDigits.length !== 9) {
        showBillingToast('Please enter a valid 9-digit number after +254', 'error');
        return;
    }

    // Always send as 254XXXXXXXXX (full international format)
    const phone = '254' + rawDigits;

    const btn = document.getElementById('mpesaPayBtn');
    const origHtml = btn.innerHTML;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Sending prompt…';
    btn.disabled  = true;

    const fd = new FormData();
    fd.append('phone',       phone);
    fd.append('amount',      currentInvoiceAmount);
    fd.append('bill_id',     currentBillId);
    fd.append('account_ref', 'INV-<?php echo htmlspecialchars($orgSlug); ?>');

    fetch('api/payment/stk_push.php', { method:'POST', body:fd })
        .then(r => { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
        .then(data => {
            btn.innerHTML = origHtml;
            btn.disabled  = false;

            if (data.success) {
                if (data.sandbox) {
                    showSandboxWarning();
                } else {
                    showStkWaiting(phone, data);
                    if (currentBillId && data.checkout_request_id) {
                        pollInvoicePaid(data.checkout_request_id, currentBillId);
                    }
                }
            } else {
                const errMsg = data.message || 'M-Pesa request failed';
                showBillingToast(errMsg, 'error');
                // Auto-switch to manual paybill after a short delay
                setTimeout(() => {
                    currentMpesaMethod = 'till';
                    document.getElementById('mpesaMethodLabel').textContent = 'Pay via Paybill';
                    showTillPayment();
                }, 2500);
            }
        })
        .catch(() => {
            btn.innerHTML = origHtml;
            btn.disabled  = false;
            showBillingToast('Connection error. Please try again.', 'error');
        });
}

function showStkWaiting(phone, data) {
    document.getElementById('mpesaInputSection').style.display = 'none';
    document.getElementById('mpesaWaitSection').style.display  = 'block';
    document.getElementById('mpesaFooter').style.display       = 'none';

    // Format display number
    const digits  = (phone || '').replace(/\D/g,'').replace(/^254/, '');
    const display = '+254 ' + digits.slice(0,3) + ' ' + digits.slice(3,6) + ' ' + digits.slice(6);
    document.getElementById('mpesaPhoneDisplay').textContent = display;

    // Callback note
    const note = document.getElementById('stkCallbackNote');
    const env  = data.environment || 'production';
    const sc   = data.shortcode   || '';
    const phoneSent = data.phone_sent || phone;

    if (data.using_platform) {
        note.className = 'stk-cb-note';
        note.innerHTML = '<strong>✅ Request accepted by Safaricom</strong> via FortuNett shared paybill' + (sc ? ' (' + sc + ')' : '') + '.'
            + '<br><small style="opacity:.8;">If no M-Pesa prompt appeared on the phone within 30 seconds, the platform shortcode may not be enrolled for Lipa Na M-Pesa Online (STK Push). Contact your FortuNett admin to verify the platform Daraja configuration.</small>';
    } else {
        note.className = 'stk-cb-note';
        note.innerHTML = '✅ STK prompt sent to <strong>' + phoneSent + '</strong>'
            + (sc ? ' via shortcode <strong>' + sc + '</strong>' : '')
            + '. Enter your M-Pesa PIN on the phone.'
            + '<br><small style="opacity:.8;">If no prompt appeared after 30 seconds: check that the shortcode is enrolled for Lipa Na M-Pesa Online in your Daraja portal, and that the passkey matches the production environment.'
            + ' <a href="settings.php#payments" style="color:inherit;font-weight:600;">Check gateway settings →</a></small>';
    }
}

function showSandboxWarning() {
    const section = document.getElementById('mpesaInputSection');
    section.innerHTML = `
        <div style="text-align:center;padding:10px 0;">
            <div style="font-size:44px;margin-bottom:16px;">🧪</div>
            <h4 style="font-size:16px;font-weight:700;color:#92400E;margin-bottom:12px;">Sandbox Mode Active</h4>
            <div style="background:#FEF3C7;border:1px solid #FCD34D;border-radius:10px;padding:14px 16px;text-align:left;font-size:13px;color:#92400E;line-height:1.7;margin-bottom:16px;">
                <strong>Your credentials are currently in Sandbox.</strong> Safaricom accepted the request
                but <strong>no real phone prompt was sent</strong> — sandbox does not ring real phones.<br><br>
                <strong>To go live:</strong><br>
                1. Go to <a href="settings.php#payments" style="color:#92400E;font-weight:700;">Settings → Payments</a><br>
                2. Edit your M-Pesa API gateway<br>
                3. Change <strong>Environment → Production</strong><br>
                4. Enter your live Consumer Key, Secret &amp; Passkey from Safaricom Daraja
            </div>
            <button class="mpesa-pay-btn" style="background:#92400E;" onclick="resetToPhoneInput()">
                <i class="fas fa-arrow-left"></i> Go Back
            </button>
        </div>`;
}

// ════════════════════════════════════════
// Helpers
// ════════════════════════════════════════
function showBillingToast(msg, type, dur) {
    if (typeof showToast === 'function') { showToast(msg, type || 'info', dur || 5000); return; }
    // Fallback inline alert banner
    const el = document.createElement('div');
    el.style.cssText = 'position:fixed;top:16px;right:16px;z-index:9999;background:'+(type==='error'?'#DC2626':'#D97706')+';color:#fff;padding:12px 20px;border-radius:10px;font-size:13px;font-weight:600;max-width:360px;box-shadow:0 8px 24px rgba(0,0,0,.2);';
    el.textContent = msg;
    document.body.appendChild(el);
    setTimeout(() => el.remove(), dur || 5000);
}

function fmt(n) {
    return parseFloat(n).toLocaleString('en-KE', { minimumFractionDigits:2, maximumFractionDigits:2 });
}
function closeModal(id) { const el = document.getElementById(id); if (el) el.style.display = 'none'; }
function closeIfBg(e, id) { if (e.target === document.getElementById(id)) closeModal(id); }
</script>

<?php include 'includes/footer.php'; ?>
