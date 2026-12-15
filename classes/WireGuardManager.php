<?php
/**
 * WireGuardManager
 *
 * Manages the VPS-side WireGuard server (wg0) for router VPN tunnels.
 * Each MikroTik router behind NAT connects OUT to the VPS on UDP 51820.
 * The VPS can then reach every router via its assigned VPN IP (10.200.200.x).
 *
 * Requirements on the VPS:
 *   apt install wireguard
 *   # wg0 interface must be running (see scripts/setup_wireguard_server.sh)
 *   # PHP must be able to run: wg, wg-quick  (via sudo or cap_net_admin)
 */
class WireGuardManager
{
    const WG_INTERFACE = 'wg0';
    const WG_PORT      = 51820;
    const VPN_SUBNET   = '10.200.200';
    const VPS_VPN_IP   = '10.200.200.1';

    // ── Key generation ─────────────────────────────────────────────────────────

    /**
     * Generate a WireGuard key pair using the wg CLI tool.
     * Returns ['private' => '...', 'public' => '...']
     */
    public static function generateKeyPair(): array
    {
        // wg genkey/pubkey don't touch the kernel interface — no sudo needed
        $private = trim(shell_exec('wg genkey 2>/dev/null') ?: '');
        if (empty($private)) {
            throw new \RuntimeException(
                'wg command unavailable. Install: apt install wireguard-tools'
            );
        }
        $public = trim(shell_exec('echo ' . escapeshellarg($private) . ' | wg pubkey 2>/dev/null') ?: '');
        if (empty($public)) {
            throw new \RuntimeException('Failed to derive WireGuard public key');
        }
        return ['private' => $private, 'public' => $public];
    }

    // ── VPN IP assignment ──────────────────────────────────────────────────────

    /**
     * Compute the deterministic VPN IP for a router.
     * router_id = 7  →  10.200.200.7
     * Supports up to 253 routers per VPS (IDs 2–254).
     */
    public static function vpnIp(int $routerId): string
    {
        if ($routerId < 2 || $routerId > 254) {
            throw new \RuntimeException("Router ID $routerId out of VPN range (2–254)");
        }
        return self::VPN_SUBNET . '.' . $routerId;
    }

    // ── VPS peer management ────────────────────────────────────────────────────

    /**
     * Get the VPS WireGuard public key from the running wg0 interface.
     */
    public static function getVpsPublicKey(): string
    {
        $key = trim(shell_exec('sudo wg show ' . escapeshellarg(self::WG_INTERFACE) . ' public-key 2>/dev/null') ?: '');
        if (empty($key)) {
            throw new \RuntimeException(
                'WireGuard interface ' . self::WG_INTERFACE . ' is not running. ' .
                'Run: systemctl start wg-quick@wg0'
            );
        }
        return $key;
    }

    /**
     * Add (or update) a router peer to the running wg0 instance and persist to config file.
     */
    public static function addPeer(string $publicKey, string $vpnIp): void
    {
        $allowed = $vpnIp . '/32';
        $confPath = '/etc/wireguard/' . self::WG_INTERFACE . '.conf';
        if (!is_readable($confPath)) {
            throw new \RuntimeException('Cannot read ' . $confPath . '; refusing to add a runtime-only WireGuard peer.');
        }
        $existing = file_get_contents($confPath);
        if ($existing === false) {
            throw new \RuntimeException('Failed reading ' . $confPath . '; refusing to add a runtime-only WireGuard peer.');
        }
        $needsPersist = strpos($existing, $publicKey) === false;
        if ($needsPersist && !is_writable($confPath)) {
            throw new \RuntimeException('WireGuard peer is not persisted: PHP cannot write ' . $confPath . '. Fix its deployment permissions, then retry setup.');
        }

        // WireGuard silently takes an AllowedIPs route away from its existing
        // peer when a different key is assigned the same address. Generating a
        // setup script must not disconnect the router before it runs that script.
        self::assertPeerAddressAvailable($publicKey, $vpnIp, self::peerStatus());
        // Add to running instance
        $cmd = sprintf(
            'sudo wg set %s peer %s allowed-ips %s persistent-keepalive 25 2>&1',
            escapeshellarg(self::WG_INTERFACE),
            escapeshellarg($publicKey),
            escapeshellarg($allowed)
        );
        $out = shell_exec($cmd);
        if ($out) error_log('[WireGuard] addPeer: ' . trim($out));

        // Persist the peer so it survives reboot. Never report setup success if
        // the kernel accepted the peer but the config write silently failed.
        if ($needsPersist) {
            $peerConf = "\n[Peer]\n# added by Fortunett\nPublicKey = $publicKey\nAllowedIPs = $allowed\nPersistentKeepalive = 25\n";
            $written = file_put_contents($confPath, $peerConf, FILE_APPEND | LOCK_EX);
            if ($written !== strlen($peerConf) || !self::peerPersisted($publicKey)) {
                throw new \RuntimeException('WireGuard peer was added to running wg0 but could not be verified in ' . $confPath . '. Repair the config file before rebooting the VPS.');
            }
        }
    }

    public static function assertPeerAddressAvailable(string $publicKey, string $vpnIp, array $peers): void
    {
        foreach ($peers as $key => $peer) {
            if ($key === $publicKey) continue;
            $addresses = preg_split('/[\s,]+/', trim((string)($peer['allowed_ips'] ?? '')));
            if (in_array($vpnIp . '/32', $addresses, true) || in_array($vpnIp, $addresses, true)) {
                throw new \RuntimeException(
                    'VPN address ' . $vpnIp . ' already belongs to a different WireGuard key. '
                    . 'No VPN changes were applied. Verify the public key on this router and reconcile its saved keys before retrying setup.'
                );
            }
        }
    }

    /**
     * Remove a router peer from the running wg0 instance and config file.
     */
    public static function removePeer(string $publicKey): void
    {
        shell_exec(sprintf(
            'sudo wg set %s peer %s remove 2>/dev/null',
            escapeshellarg(self::WG_INTERFACE),
            escapeshellarg($publicKey)
        ));
        // Remove from config file
        $confPath = '/etc/wireguard/' . self::WG_INTERFACE . '.conf';
        $conf = file_get_contents($confPath) ?: '';
        // Strip the [Peer] block containing this public key
        $conf = preg_replace(
            '/\n\[Peer\][^\[]*' . preg_quote($publicKey, '/') . '[^\[]*/s',
            '',
            $conf
        );
        file_put_contents($confPath, $conf, LOCK_EX);
    }

    /**
     * Live status of every peer on wg0, keyed by public key.
     *
     * Parses `wg show wg0 dump`, whose peer lines are:
     *   publickey  presharedkey  endpoint  allowed-ips  latest-handshake
     *   rx-bytes   tx-bytes      persistent-keepalive
     *
     * latest-handshake is a unix timestamp, or 0 when the peer has never
     * completed one. That single number is what separates "configured" from
     * "actually connected" — an interface can sit in `running` state forever
     * with a peer that has never handshaked.
     *
     * @return array<string, array{endpoint:string, allowed_ips:string, handshake:int,
     *                             handshake_age:?int, rx:int, tx:int, keepalive:string}>
     */
    public static function peerStatus(): array
    {
        $dump = shell_exec('sudo wg show ' . escapeshellarg(self::WG_INTERFACE) . ' dump 2>/dev/null');
        if (!$dump) return [];

        $peers = [];
        $lines = preg_split('/\r?\n/', trim($dump));
        // Line 0 is the interface itself (private, public, listen-port, fwmark)
        foreach (array_slice($lines, 1) as $line) {
            $f = preg_split('/\t/', trim($line));
            if (count($f) < 8) continue;
            $handshake = (int)$f[4];
            $peers[$f[0]] = [
                'endpoint'      => $f[2] === '(none)' ? '' : $f[2],
                'allowed_ips'   => $f[3],
                'handshake'     => $handshake,
                'handshake_age' => $handshake > 0 ? max(0, time() - $handshake) : null,
                'rx'            => (int)$f[5],
                'tx'            => (int)$f[6],
                'keepalive'     => $f[7],
            ];
        }
        return $peers;
    }

    /**
     * Is the VPS listening for WireGuard traffic on the expected UDP port?
     * A tunnel cannot form if the port is closed or bound elsewhere, and this is
     * invisible from the router's side — it just never handshakes.
     */
    public static function isListening(): bool
    {
        $out = shell_exec('ss -lun 2>/dev/null | grep -c ":' . self::WG_PORT . ' " 2>/dev/null');
        return (int)trim((string)$out) > 0;
    }

    /**
     * Does the on-disk config carry this peer? Peers added with `wg set` alone
     * vanish on reboot, so a tunnel that works today can be gone tomorrow.
     */
    public static function peerPersisted(string $publicKey): bool
    {
        return self::peerPersistenceStatus($publicKey) === 'present';
    }

    /** Distinguish a missing peer from a config that PHP cannot inspect. */
    public static function peerPersistenceStatus(string $publicKey): string
    {
        $confPath = '/etc/wireguard/' . self::WG_INTERFACE . '.conf';
        // Without execute permission on the directory, PHP's is_file() reports
        // false even when the root-owned config exists. Do not mislabel that as
        // a missing peer or file.
        if (!is_executable(dirname($confPath))) return 'inaccessible';
        if (!is_file($confPath)) return 'missing_file';
        if (!is_readable($confPath)) return 'unreadable';
        $contents = file_get_contents($confPath);
        if ($contents === false) return 'unreadable';
        return strpos($contents, $publicKey) !== false ? 'present' : 'missing_peer';
    }

    /**
     * Check whether WireGuard is available and wg0 is running.
     */
    public static function isAvailable(): bool
    {
        try {
            self::getVpsPublicKey();
            return true;
        } catch (\RuntimeException $e) {
            return false;
        }
    }
}
