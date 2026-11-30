<?php
/**
 * Inspect or repair the FortuNett WireGuard watchdog on every VPN-configured
 * router that currently accepts the RouterOS API over its unique VPN address.
 *
 *   php tools/repair_wireguard_watchdogs.php                 # read-only report
 *   php tools/repair_wireguard_watchdogs.php --apply         # update reachable routers
 *   php tools/repair_wireguard_watchdogs.php --apply --router=12
 *
 * Unreachable routers are reported for local/ISP access. This tool never falls
 * back to a shared public WAN address and never resets wg0 or changes keys.
 */
define('CRON_MODE', true);
chdir(dirname(__DIR__));
require_once __DIR__ . '/../includes/db_master.php';
require_once __DIR__ . '/../includes/cron_heartbeat.php';
require_once __DIR__ . '/../classes/MikrotikAPI.php';

$apply = in_array('--apply', $argv, true);
$routerFilter = null;
foreach ($argv as $arg) {
    if (preg_match('/^--router=(\d+)$/', $arg, $m)) $routerFilter = (int)$m[1];
}

$endpoint = trim((string)($pdo->query("SELECT setting_value FROM platform_settings WHERE setting_key='server_external_ip' LIMIT 1")->fetchColumn() ?: ''));
if (!filter_var($endpoint, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
    fwrite(STDERR, "Missing or invalid public server_external_ip; no router changes made.\n");
    exit(2);
}

$sql = "SELECT r.id,r.tenant_id,r.name,r.ip_address,r.vpn_ip,r.wg_public_key,r.username,r.password,r.api_port,
               t.company_name,t.subdomain,u.username AS tenant_admin,u.email AS tenant_admin_email
        FROM mikrotik_routers r
        LEFT JOIN tenants t ON t.id=r.tenant_id
        LEFT JOIN users u ON u.id=t.admin_user_id
        WHERE r.vpn_ip IS NOT NULL AND r.vpn_ip<>'' AND r.wg_public_key IS NOT NULL AND r.wg_public_key<>''";
$params = [];
    if ($routerFilter !== null) { $sql .= ' AND r.id=?'; $params[] = $routerFilter; }
$sql .= ' ORDER BY r.id';
$st = $pdo->prepare($sql);
$st->execute($params);
$routers = $st->fetchAll(PDO::FETCH_ASSOC);

$watchdog = ':if ([/ping 10.200.200.1 count=3 interval=200ms]=0) do={'
    . ':log warning "[Fortunett] WireGuard unreachable - re-arming tunnel";'
    . ':do {/interface/wireguard/set [find name="wg-fortunett"] disabled=yes} on-error={};'
    . ':delay 2s;'
    . ':do {/interface/wireguard/set [find name="wg-fortunett"] disabled=no} on-error={};'
    . ':do {/interface/wireguard/peers/set [find interface="wg-fortunett"] endpoint-address=' . $endpoint . ' endpoint-port=51820} on-error={};'
    . '}';

$unreachable = [];
$changed = 0;
echo $apply ? "Mode: APPLY — reachable router schedulers may be changed.\n" : "Mode: DRY RUN — no router configuration will be changed.\n";
echo "Checking " . count($routers) . " configured routers via their VPN IPs.\n\n";

foreach ($routers as $router) {
    $id = (int)$router['id'];
    $name = (string)$router['name'];
    $ip = trim((string)$router['vpn_ip']);
    if (!preg_match('/^10\.200\.200\.(?:[1-9][0-9]{0,2})$/D', $ip)) {
        echo "[SKIP] Router #{$id} {$name}: invalid VPN IP {$ip}.\n";
        continue;
    }

    $api = new MikrotikAPI($ip, $router['username'], $router['password'], (int)($router['api_port'] ?: 8728));
    try {
        $api->connect();
        $interfaces = routerWatchdogCommand($api, '/interface/wireguard/print');
        $hasInterface = false;
        foreach ($interfaces as $row) if (($row['name'] ?? '') === 'wg-fortunett') $hasInterface = true;
        if (!$hasInterface) {
            echo "[REVIEW] Router #{$id} {$name} ({$ip}): API reachable, but wg-fortunett interface is missing.\n";
            $api->disconnect();
            continue;
        }

        $peers = routerWatchdogCommand($api, '/interface/wireguard/peers/print');
        $peerCount = 0;
        foreach ($peers as $row) if (($row['interface'] ?? '') === 'wg-fortunett') $peerCount++;
        if ($peerCount !== 1) {
            echo "[REVIEW] Router #{$id} {$name} ({$ip}): expected one wg-fortunett peer; found {$peerCount}. No scheduler change.\n";
            $api->disconnect();
            continue;
        }

        $schedulers = routerWatchdogCommand($api, '/system/scheduler/print');
        $matches = array_values(array_filter($schedulers, fn($row) => ($row['name'] ?? '') === 'fortunett_wg_watchdog'));
        if (count($matches) > 1) {
            echo "[REVIEW] Router #{$id} {$name} ({$ip}): duplicate watchdog schedulers found. No scheduler change.\n";
            $api->disconnect();
            continue;
        }

        $scheduler = $matches[0] ?? null;
        $idParam = $scheduler['.id'] ?? null;
        $alreadyCorrect = $scheduler && routerWatchdogIsHealthy($scheduler, $endpoint);
        if ($scheduler && !$idParam) {
            echo "[REVIEW] Router #{$id} {$name} ({$ip}): scheduler ID unavailable. No scheduler change.\n";
        } elseif ($alreadyCorrect) {
            echo "[OK] Router #{$id} {$name} ({$ip}): watchdog already correct and enabled.\n";
        } elseif (!$apply) {
            echo "[READY] Router #{$id} {$name} ({$ip}): API reachable; "
                . ($scheduler ? 'watchdog needs correction' : 'watchdog is missing')
                . '; run with --apply to fix it.' . "\n";
        } else {
            $params = [
                '=name=fortunett_wg_watchdog',
                '=interval=2m',
                '=start-time=startup',
                '=on-event=' . $watchdog,
                '=disabled=no',
            ];
            if ($scheduler) {
                array_unshift($params, '=.id=' . $idParam);
                routerWatchdogCommand($api, '/system/scheduler/set', $params);
            } else {
                routerWatchdogCommand($api, '/system/scheduler/add', $params);
            }

            $verifyRows = routerWatchdogCommand($api, '/system/scheduler/print');
            $verified = array_values(array_filter($verifyRows, fn($row) => ($row['name'] ?? '') === 'fortunett_wg_watchdog'));
            if (count($verified) === 1
                && routerWatchdogIsHealthy($verified[0], $endpoint)) {
                $changed++;
                echo "[FIXED] Router #{$id} {$name} ({$ip}): watchdog enabled, 2-minute interval, corrected recovery script verified.\n";
            } else {
                echo "[ERROR] Router #{$id} {$name} ({$ip}): scheduler write returned but verification did not match.\n";
            }
        }
        $api->disconnect();
    } catch (Throwable $e) {
        $api->disconnect();
        $unreachable[] = $router;
        echo "[LOCAL ACCESS NEEDED] Router #{$id} {$name} (tenant #{$router['tenant_id']}, VPN {$ip}): "
            . preg_replace('/[\r\n]+/', ' ', $e->getMessage()) . "\n";
    }
}

echo "\nSummary: " . ($apply ? "{$changed} watchdog(s) repaired and verified" : 'dry run complete')
    . '; ' . count($unreachable) . " router(s) need local/ISP access.\n";
if ($unreachable) {
    $path = sys_get_temp_dir() . '/fortunett-wireguard-local-access.csv';
    $fp = fopen($path, 'wb');
    fputcsv($fp, ['router_id','tenant_id','tenant_name','tenant_subdomain','tenant_admin','tenant_admin_email','router_name','vpn_ip','public_ip']);
    foreach ($unreachable as $router) {
        fputcsv($fp, [$router['id'],$router['tenant_id'],$router['company_name'] ?? '',$router['subdomain'] ?? '',
            $router['tenant_admin'] ?? '',$router['tenant_admin_email'] ?? '',$router['name'],$router['vpn_ip'],$router['ip_address'] ?? '']);
    }
    fclose($fp);
    echo "Local-access roster: {$path}\n";
} else {
    @unlink(sys_get_temp_dir() . '/fortunett-wireguard-local-access.csv');
}
cron_heartbeat($pdo, 'repair_wireguard_watchdogs', $apply
    ? "{$changed} watchdog(s) verified/repaired; " . count($unreachable) . ' need local access'
    : 'dry run; no router settings changed');

function routerWatchdogCommand(MikrotikAPI $api, string $path, array $params = []): array
{
    $rows = $api->comm($path, $params);
    foreach ((array)$rows as $row) {
        if (isset($row['!trap']) || isset($row['!fatal'])) {
            throw new RuntimeException($path . ': ' . ($row['message'] ?? 'Router rejected command'));
        }
    }
    return (array)$rows;
}

function routerWatchdogIsHealthy(array $scheduler, string $endpoint): bool
{
    $event = (string)($scheduler['on-event'] ?? '');
    return ($scheduler['disabled'] ?? 'true') === 'false'
        && ($scheduler['interval'] ?? '') === '2m'
        && ($scheduler['start-time'] ?? '') === 'startup'
        && preg_match('/:\s*if\s*\(\s*\[\/ping\s+10\.200\.200\.1\s+count=3\s+interval=200ms\]\s*=\s*0\s*\)\s*do\s*=/', $event) === 1
        && strpos($event, 'wg-fortunett') !== false
        && strpos($event, 'disabled=yes') !== false
        && strpos($event, 'disabled=no') !== false
        && strpos($event, 'endpoint-address=' . $endpoint) !== false
        && strpos($event, 'endpoint-port=51820') !== false;
}
