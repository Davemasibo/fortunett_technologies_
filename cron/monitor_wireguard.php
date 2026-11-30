<?php
/**
 * VPS-side WireGuard and API-path monitor. Run every minute.
 * The reconnect action is a bounded ping through wg0, which can prompt a
 * WireGuard handshake without changing the peer or resetting router services.
 */
define('CRON_MODE', true);
chdir(dirname(__DIR__));
set_time_limit(60);

require_once __DIR__ . '/../includes/db_master.php';
require_once __DIR__ . '/../includes/router_health.php';
require_once __DIR__ . '/../includes/cron_heartbeat.php';
require_once __DIR__ . '/../classes/WireGuardManager.php';

$lock = (int)$pdo->query("SELECT GET_LOCK('fortunett_wireguard_monitor', 0)")->fetchColumn();
if ($lock !== 1) {
    echo "WireGuard monitor already running; skipping.\n";
    exit;
}

$now = time();
$staleAfter = 300;
$vpnStates = [];
$reconnectBudget = 10; // Keep one run bounded during a fleet-wide outage.

try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS router_vpn_monitor_state (
        router_id INT NOT NULL PRIMARY KEY,
        vpn_state VARCHAR(32) NOT NULL DEFAULT 'unknown',
        api_state VARCHAR(32) NOT NULL DEFAULT 'not_checked',
        reconnect_attempts INT NOT NULL DEFAULT 0,
        next_reconnect_at DATETIME NULL DEFAULT NULL,
        last_reconnect_at DATETIME NULL DEFAULT NULL,
        outage_started_at DATETIME NULL DEFAULT NULL,
        last_checked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_router_vpn_monitor_state (vpn_state, last_checked_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $healthStorageReady = ensureRouterHealthColumns($pdo);

    try {
        WireGuardManager::getVpsPublicKey();
        $peers = WireGuardManager::peerStatus();
    } catch (Throwable $e) {
        cron_heartbeat($pdo, 'monitor_wireguard', 'WireGuard unavailable: ' . $e->getMessage());
        throw $e;
    }

    $routers = $pdo->query("SELECT id, tenant_id, name, vpn_ip, wg_public_key, api_port
        FROM mikrotik_routers
        WHERE status IN ('active','online','inactive','offline','pending')
          AND vpn_ip IS NOT NULL AND vpn_ip <> ''
          AND wg_public_key IS NOT NULL AND wg_public_key <> ''
        ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);

    $stateQuery = $pdo->prepare('SELECT * FROM router_vpn_monitor_state WHERE router_id=?');
    $saveState = $pdo->prepare("INSERT INTO router_vpn_monitor_state
        (router_id,vpn_state,api_state,reconnect_attempts,next_reconnect_at,last_reconnect_at,outage_started_at,last_checked_at)
        VALUES (?,?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE
        vpn_state=VALUES(vpn_state),api_state=VALUES(api_state),reconnect_attempts=VALUES(reconnect_attempts),
        next_reconnect_at=VALUES(next_reconnect_at),last_reconnect_at=VALUES(last_reconnect_at),
        outage_started_at=VALUES(outage_started_at),last_checked_at=NOW()");

    foreach ($routers as $router) {
        $id = (int)$router['id'];
        $key = trim((string)$router['wg_public_key']);
        $ip = trim((string)$router['vpn_ip']);
        $stateQuery->execute([$id]);
        $previous = $stateQuery->fetch(PDO::FETCH_ASSOC) ?: [];
        $peer = $peers[$key] ?? null;
        $vpnState = 'stale';
        $apiState = 'blocked_by_vpn';
        $attempts = (int)($previous['reconnect_attempts'] ?? 0);
        $nextReconnect = $previous['next_reconnect_at'] ?? null;
        $lastReconnect = $previous['last_reconnect_at'] ?? null;
        $outageStarted = $previous['outage_started_at'] ?? null;

        if (!$peer) {
            $vpnState = 'peer_missing';
            $apiState = 'blocked_by_vpn';
            $nextReconnect = null; // Re-adding a missing peer is an operator action.
        } else {
            $handshake = (int)$peer['handshake'];
            $age = $handshake > 0 ? max(0, $now - $handshake) : PHP_INT_MAX;
            if ($age <= $staleAfter) {
                $vpnState = 'healthy';
                $attempts = 0;
                $nextReconnect = null;
                $lastReconnect = null;
                $outageStarted = null;
                if ($healthStorageReady && $handshake > 0) {
                    $pdo->prepare("UPDATE mikrotik_routers SET last_wg_handshake_at=FROM_UNIXTIME(?) WHERE id=? AND tenant_id=? AND (last_wg_handshake_at IS NULL OR last_wg_handshake_at < FROM_UNIXTIME(?))")
                        ->execute([$handshake, $id, (int)$router['tenant_id'], $handshake]);
                }

                // Probe only the API TCP port here. The existing five-minute router
                // status job performs authenticated RouterOS API checks.
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                    && preg_match('/^10\.200\.200\.(?:[1-9][0-9]{0,2})$/D', $ip)) {
                    $socket = @fsockopen($ip, (int)($router['api_port'] ?: 8728), $errno, $errstr, 1.5);
                    if ($socket) {
                        fclose($socket);
                        $apiState = 'tcp_reachable';
                    } else {
                        $apiState = 'tcp_unreachable';
                    }
                } else {
                    $apiState = 'invalid_vpn_ip';
                }
            } else {
                $vpnState = $handshake > 0 ? 'stale' : 'never_handshaken';
                $outageStarted = $outageStarted ?: date('Y-m-d H:i:s');

                // Exponential cooldown: 1, 2, 4, 8, 15 minutes (then capped).
                // A ping on wg0 triggers outbound WireGuard traffic when possible.
                $due = !$nextReconnect || strtotime((string)$nextReconnect) <= $now;
                if ($due && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                    && preg_match('/^10\.200\.200\.(?:[1-9][0-9]{0,2})$/D', $ip)
                    && !empty($peer['endpoint'])) {
                    if ($reconnectBudget > 0) {
                        $cmd = 'timeout 3 ping -n -c 1 -W 1 -I wg0 ' . escapeshellarg($ip) . ' 2>&1';
                        $probeOutput = @shell_exec($cmd);
                        $waitMinutes = min(15, 2 ** min($attempts, 4));
                        $attempts++;
                        $reconnectBudget--;
                        $lastReconnect = date('Y-m-d H:i:s');
                        $nextReconnect = date('Y-m-d H:i:s', $now + $waitMinutes * 60);
                        error_log("[wireguard_monitor] Router #{$id} stale; probe attempt {$attempts}, next after {$waitMinutes}m. " . trim((string)$probeOutput));
                    } else {
                        // Defer unserved peers so the same first ten do not starve the rest.
                        $nextReconnect = date('Y-m-d H:i:s', $now + 60);
                    }
                }
            }
        }

        if ($vpnState !== 'healthy') {
            $outageStarted = $outageStarted ?: date('Y-m-d H:i:s');
            $vpnStates[] = ['tenant_id'=>(int)$router['tenant_id'],'router_id'=>$id,'name'=>$router['name'],'state'=>$vpnState];
        }
        $saveState->execute([$id,$vpnState,$apiState,$attempts,$nextReconnect,$lastReconnect,$outageStarted]);
        echo "Router #{$id} {$router['name']}: VPN {$vpnState}; API {$apiState}\n";
    }

    monitorWireGuardFleetAlert($pdo, $vpnStates);
    cron_heartbeat($pdo, 'monitor_wireguard', count($routers) . ' routers checked; ' . count($vpnStates) . ' with VPN issues');
} catch (Throwable $e) {
    error_log('[wireguard_monitor] ' . $e->getMessage());
    cron_heartbeat($pdo, 'monitor_wireguard', 'Monitor error: ' . $e->getMessage());
    echo 'Monitor error: ' . $e->getMessage() . "\n";
} finally {
    $pdo->query("SELECT RELEASE_LOCK('fortunett_wireguard_monitor')");
}

/** Alert only when one incident affects at least two distinct tenants. */
function monitorWireGuardFleetAlert(PDO $pdo, array $affected): void
{
    $tenantIds = array_values(array_unique(array_column($affected, 'tenant_id')));
    $incident = count($tenantIds) >= 2;
    $key = 'wireguard_multi_tenant_incident';
    $st = $pdo->prepare('SELECT setting_value FROM platform_settings WHERE setting_key=? LIMIT 1');
    $st->execute([$key]);
    $previous = json_decode((string)$st->fetchColumn(), true) ?: [];
    $wasActive = !empty($previous['active']);
    if ($incident === $wasActive) return;

    $subject = $incident
        ? 'FortuNett alert: WireGuard outage across multiple tenants'
        : 'FortuNett update: multi-tenant WireGuard incident cleared';
    $rows = [];
    foreach ($affected as $router) {
        $rows[] = 'Tenant #' . (int)$router['tenant_id'] . ' — router #' . (int)$router['router_id']
            . ' ' . (string)$router['name'] . ': ' . (string)$router['state'];
    }
    $body = $incident
        ? "WireGuard monitor detected VPN issues across " . count($tenantIds) . " tenants:\n\n" . implode("\n", $rows)
            . "\n\nAPI probes are withheld while the VPN handshake is stale. Bounded reconnection probes use exponential backoff."
        : "The number of affected tenants has fallen below two. Remaining affected routers: " . count($affected) . ".";

    try {
        require_once __DIR__ . '/../includes/email_helper.php';
        $recipients = $pdo->query("SELECT DISTINCT email FROM users WHERE is_super_admin=1 AND email IS NOT NULL AND email<>''")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($recipients as $email) {
            $sent = sendEmail((string)$email, $subject, nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8')));
            if ($sent !== true) error_log('[wireguard_monitor] Alert email failed for ' . $email . ': ' . (string)$sent);
        }
    } catch (Throwable $e) {
        error_log('[wireguard_monitor] Could not send fleet alert: ' . $e->getMessage());
    }

    $payload = json_encode(['active'=>$incident,'at'=>date('c'),'tenant_count'=>count($tenantIds),'router_count'=>count($affected)]);
    $pdo->prepare("INSERT INTO platform_settings (setting_key,setting_value) VALUES (?,?)
        ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)")->execute([$key,$payload]);
    error_log('[wireguard_monitor] ' . $subject . ' (' . count($tenantIds) . ' tenants, ' . count($affected) . ' routers)');
}
