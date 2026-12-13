<?php

declare(strict_types=1);
/**
 * NovaPanel VPS server manager for FOSSBilling.
 *
 * Copyright 2026 NovaPanel
 * SPDX-License-Identifier: Apache-2.0
 *
 * Install: copy this file to src/library/Server/Manager/NovapanelVps.php in
 * your FOSSBilling installation, then add a server of type "NovaPanel VPS"
 * under System > Servers.
 *
 * Sells NovaPanel VPS servers through FOSSBilling's hosting products. The
 * hosting vocabulary maps like this:
 *
 *   hosting plan (package)  ->  the panel plan with the same name
 *   order's domain          ->  the server's hostname
 *   order's username        ->  the server's billing reference, so the
 *                               server is found again even after the
 *                               customer renames it in the panel
 *   customer's email        ->  the customer account in the panel (made on
 *                               the first order, reused after that)
 *
 * Talks to the panel's API at https://<panel>/api/v1 with an admin API token
 * (panel: Integrations > API tokens), sent as a bearer token.
 */
class Server_Manager_NovapanelVps extends Server_Manager
{
    /** Prefix of every billing reference this module writes. */
    private const REF_PREFIX = 'fossbilling:';

    public static function getForm(): array
    {
        return [
            'label' => 'NovaPanel VPS',
            'form' => [
                'credentials' => [
                    'fields' => [
                        [
                            'name' => 'accesshash',
                            'type' => 'text',
                            'label' => 'API token',
                            'placeholder' => 'Create one in the panel under Integrations > API tokens (starts with npv_)',
                            'required' => true,
                            'secret' => true,
                        ],
                    ],
                ],
            ],
        ];
    }

    public function init(): void
    {
        if (empty($this->_config['host'])) {
            throw new Server_Exception('The :type: server manager needs the panel\'s hostname.', [':type:' => 'NovaPanel VPS']);
        }
        if (empty($this->_config['accesshash'])) {
            throw new Server_Exception('The :type: server manager needs an API token. Create one in the panel under Integrations > API tokens.', [':type:' => 'NovaPanel VPS']);
        }
    }

    /**
     * The panel serves its API and its web pages on one port: 443 once it has
     * a certificate for its hostname, 8443 before that.
     */
    public function getPort(): int
    {
        return FOSSBilling\Tools::normalizePort($this->_config['port'] ?? null, 443);
    }

    /**
     * "Log in to control panel" in the client area: a single-use link that
     * signs the customer in and opens this server. Falls back to the sign-in
     * page rather than showing the customer an error.
     */
    public function getLoginUrl(?Server_Account $account = null): string
    {
        $fallback = $this->panelUrl() . '/login';
        if (!$account instanceof Server_Account) {
            return $fallback;
        }

        try {
            $email = $this->clientEmail($account);
            $client = $this->findClient($email);
            if ($client === null) {
                return $fallback;
            }
            $body = ['email' => $email];
            $server = $this->findServer($account);
            if ($server !== null) {
                $body['serverId'] = (string) $server['id'];
            }
            $link = $this->request('POST', '/clients/' . rawurlencode((string) $client['id']) . '/login-link', $body);

            return (string) ($link['url'] ?? $fallback);
        } catch (Throwable $e) {
            $this->getLog()?->info('NovaPanel VPS: no sign-in link, sending the customer to the sign-in page: ' . $e->getMessage());

            return $fallback;
        }
    }

    public function getResellerLoginUrl(?Server_Account $account = null): string
    {
        return $this->panelUrl() . '/login';
    }

    public function testConnection(): bool
    {
        // Proves host, port, TLS and an admin token in one call.
        $this->request('GET', '/clients', ['email' => 'connection-test@example.invalid']);

        return true;
    }

    /**
     * Provision: the customer's account (made on their first order), then the
     * server on the plan named like the order's hosting plan.
     *
     * Safe to retry: a server already made for this order is found by its
     * billing reference and nothing new is made.
     */
    public function createAccount(Server_Account $account): bool
    {
        if ($this->findServer($account) !== null) {
            $this->getLog()?->info('NovaPanel VPS: the server for ' . $account->getUsername() . ' already exists, nothing to do');

            return true;
        }

        $planId = $this->planId($account->getPackage());
        $client = $this->ensureClient($account);

        $payload = [
            'name' => $this->hostname($account),
            'clientId' => (string) $client['id'],
            'planId' => $planId,
            'billingRef' => $this->ref($account),
        ];

        $package = $account->getPackage();
        if ($image = $this->custom($package, 'image')) {
            $payload['image'] = $image;
        }
        if ($location = $this->custom($package, 'location')) {
            $payload['groupId'] = $this->locationId($location);
        }
        if ($network = $this->custom($package, 'network')) {
            if (!in_array($network, ['nat', 'public'], true)) {
                throw new Server_Exception('The hosting plan\'s "network" setting must be nat or public, not ":v:".', [':v:' => $network]);
            }
            $payload['networkMode'] = $network;
        }

        $this->request('POST', '/servers', $payload);

        return true;
    }

    public function suspendAccount(Server_Account $account): bool
    {
        $server = $this->requireServer($account);
        $this->request('POST', '/servers/' . rawurlencode((string) $server['id']) . '/suspend', ['reason' => 'Suspended by billing']);

        return true;
    }

    public function unsuspendAccount(Server_Account $account): bool
    {
        $server = $this->requireServer($account);
        $id = rawurlencode((string) $server['id']);
        $this->request('POST', '/servers/' . $id . '/unsuspend');

        // Suspending powered it off; the customer has just paid and expects
        // it back. Best effort: an unsuspend right after a suspend finds it
        // still stopping, so a busy server is asked again for half a minute;
        // after that it's the customer's to start, not a failed unsuspend.
        for ($try = 1; $try <= 4; ++$try) {
            try {
                $this->request('POST', '/servers/' . $id . '/power', ['action' => 'start']);

                break;
            } catch (Server_Exception $e) {
                if ($try === 4 || !str_contains($e->getMessage(), 'try again when that')) {
                    $this->getLog()?->info('NovaPanel VPS: unsuspended ' . $account->getUsername() . ' but could not start it: ' . $e->getMessage());

                    break;
                }
                sleep(10);
            }
        }

        return true;
    }

    /**
     * Terminate: the server and its disks are deleted. The customer account
     * stays (it may have other servers, and it holds their sign-in).
     */
    public function cancelAccount(Server_Account $account): bool
    {
        $server = $this->findServer($account);
        if ($server === null) {
            // Already gone: failing here would leave the order stuck for ever.
            $this->getLog()?->info('NovaPanel VPS: no server for ' . $account->getUsername() . ' on termination, treating as done');

            return true;
        }
        $this->request('DELETE', '/servers/' . rawurlencode((string) $server['id']));

        return true;
    }

    /**
     * The customer's panel sign-in password (every session of theirs ends).
     */
    public function changeAccountPassword(Server_Account $account, string $newPassword): bool
    {
        $email = $this->clientEmail($account);
        $users = $this->request('GET', '/users');
        foreach ($users['data'] ?? $users as $user) {
            if (is_array($user) && strcasecmp((string) ($user['email'] ?? ''), $email) === 0) {
                $this->request('POST', '/users/' . rawurlencode((string) $user['id']) . '/password', ['password' => $newPassword],
                    'This panel is too old to change a password from billing. Update it to 0.2.8 or newer.');

                return true;
            }
        }

        throw new Server_Exception('The panel has no sign-in for :email:.', [':email:' => $email]);
    }

    /**
     * The username is the server's billing reference here, so a new username
     * moves the reference with it.
     */
    public function changeAccountUsername(Server_Account $account, string $newUsername): bool
    {
        $server = $this->requireServer($account);
        $this->request('PATCH', '/servers/' . rawurlencode((string) $server['id']), ['billingRef' => self::REF_PREFIX . $newUsername]);

        return true;
    }

    /** The domain is the server's hostname. */
    public function changeAccountDomain(Server_Account $account, string $newDomain): bool
    {
        $server = $this->requireServer($account);
        $this->request('PATCH', '/servers/' . rawurlencode((string) $server['id']), ['name' => $newDomain]);

        return true;
    }

    /**
     * Addresses are the panel's to give out (IP blocks, NAT); billing has no
     * say in them. Nothing to do, and not an error.
     */
    public function changeAccountIp(Server_Account $account, string $newIp): bool
    {
        return true;
    }

    /** Moves the server to the plan named like the new hosting plan. */
    public function changeAccountPackage(Server_Account $account, Server_Package $package): bool
    {
        $server = $this->requireServer($account);
        $this->request('POST', '/servers/' . rawurlencode((string) $server['id']) . '/resize', ['planId' => $this->planId($package)]);

        return true;
    }

    /** Reports the server's real suspension state back to billing. */
    public function synchronizeAccount(Server_Account $account): Server_Account
    {
        $server = $this->requireServer($account);
        $updated = clone $account;
        if (method_exists($updated, 'setSuspended')) {
            $updated->setSuspended(!empty($server['suspended']));
        }

        return $updated;
    }

    // ── client area (the Novapanelvps module) ───────────────────────────────
    //
    // Not part of the Server_Manager contract; FOSSBilling never calls these.
    // The Novapanelvps module reaches them through this class, so the
    // panel's address and API token stay configured in one place.

    /**
     * What the customer's service page shows: the server, its addresses, its
     * plan and this month's traffic. No passwords (see vpsRootPassword).
     *
     * @return array<string,mixed>
     */
    public function vpsOverview(Server_Account $account): array
    {
        $server = $this->requireServer($account);
        $id = rawurlencode((string) $server['id']);

        $planName = '';
        foreach ($this->request('GET', '/plans')['data'] ?? [] as $plan) {
            if (is_array($plan) && ($plan['id'] ?? '') === ($server['planId'] ?? null)) {
                $planName = (string) ($plan['name'] ?? '');
            }
        }

        $ipv6 = [];
        $extra = [];
        $forwards = [];
        $bandwidth = [];
        // Each optional: a part the panel can't answer just isn't shown.
        try {
            $ips = $this->request('GET', '/servers/' . $id . '/ips');
            foreach ($ips['ipv6'] ?? [] as $ip) {
                $ipv6[] = is_array($ip) ? (string) ($ip['ip'] ?? '') : (string) $ip;
            }
            foreach ($ips['extra'] ?? [] as $ip) {
                $extra[] = is_array($ip) ? (string) ($ip['ip'] ?? '') : (string) $ip;
            }
        } catch (Server_Exception) {
        }
        try {
            $bw = $this->request('GET', '/servers/' . $id . '/bandwidth');
            $bandwidth = [
                'used_bytes' => (int) ($bw['totalBytes'] ?? 0),
                'limit_bytes' => (int) ($bw['limitBytes'] ?? 0),
                'state' => (string) ($bw['overageState'] ?? 'none'),
                'period_start' => (string) ($bw['periodStart'] ?? ''),
            ];
        } catch (Server_Exception) {
        }
        if (($server['networkMode'] ?? '') === 'nat') {
            try {
                $pf = $this->request('GET', '/servers/' . $id . '/port-forwards');
                foreach ($pf['data'] ?? [] as $f) {
                    if (is_array($f)) {
                        $forwards[] = [
                            'host' => (string) ($pf['hostAddress'] ?? ''),
                            'host_port' => (int) ($f['hostPort'] ?? 0),
                            'guest_port' => (int) ($f['guestPort'] ?? 0),
                            'protocol' => (string) ($f['protocol'] ?? 'tcp'),
                        ];
                    }
                }
            } catch (Server_Exception) {
            }
        }

        return [
            'hostname' => (string) ($server['name'] ?? ''),
            'state' => (string) ($server['state'] ?? ''),
            'suspended' => !empty($server['suspended']),
            'image' => (string) ($server['image'] ?? ''),
            'plan' => $planName,
            'vcpus' => (int) ($server['vcpus'] ?? 0),
            'mem_mb' => (int) ($server['memMb'] ?? 0),
            'disk_gb' => (int) ($server['diskGb'] ?? 0),
            'network' => (string) ($server['networkMode'] ?? ''),
            'ipv4' => (string) ($server['ipv4'] ?? ''),
            'ipv4_extra' => array_values(array_filter($extra)),
            'ipv6' => array_values(array_filter($ipv6)),
            'forwards' => $forwards,
            'bandwidth' => $bandwidth,
            'created_at' => (string) ($server['createdAt'] ?? ''),
        ];
    }

    /** The server's root password, asked for only when the customer reveals it. */
    public function vpsRootPassword(Server_Account $account): string
    {
        $server = $this->requireServer($account);
        $full = $this->request('GET', '/servers/' . rawurlencode((string) $server['id']));

        return (string) ($full['rootPassword'] ?? '');
    }

    /**
     * CPU, memory and network over a day or a week, for the graphs.
     *
     * @return array<int,array<string,float|string>>
     */
    public function vpsMetrics(Server_Account $account, string $range): array
    {
        $range = in_array($range, ['day', 'week', 'month'], true) ? $range : 'day';
        $server = $this->requireServer($account);
        $history = $this->request('GET', '/servers/' . rawurlencode((string) $server['id']) . '/metrics/history', ['range' => $range]);

        $out = [];
        foreach ($history['data'] ?? [] as $p) {
            if (!is_array($p)) {
                continue;
            }
            $memTotal = (float) ($p['memTotal'] ?? 0);
            $out[] = [
                't' => (string) ($p['t'] ?? ''),
                'cpu' => round((float) ($p['cpu'] ?? 0), 2),
                'mem' => $memTotal > 0 ? round((float) ($p['memUsed'] ?? 0) / $memTotal * 100, 2) : 0.0,
                'rx' => round((float) ($p['netRx'] ?? 0)),
                'tx' => round((float) ($p['netTx'] ?? 0)),
            ];
        }

        return $out;
    }

    /**
     * Start, stop, restart or force stop the server. forcestop turns it off at
     * once, as if its power were cut (NovaPanel VPS 0.2.14 or newer; an older
     * panel answers that it doesn't know it).
     */
    public function vpsPower(Server_Account $account, string $action): bool
    {
        if (!in_array($action, ['start', 'stop', 'restart', 'forcestop'], true)) {
            throw new Server_Exception('Unknown power action.');
        }
        $server = $this->requireServer($account);
        $this->request('POST', '/servers/' . rawurlencode((string) $server['id']) . '/power', ['action' => $action]);

        return true;
    }

    // ── internals ───────────────────────────────────────────────────────────

    private function ref(Server_Account $account): string
    {
        return self::REF_PREFIX . $account->getUsername();
    }

    /** @return array<string,mixed>|null */
    private function findServer(Server_Account $account): ?array
    {
        $found = $this->request('GET', '/servers', ['billingRef' => $this->ref($account)]);
        foreach ($found['data'] ?? [] as $server) {
            if (is_array($server) && ($server['billingRef'] ?? '') === $this->ref($account)) {
                return $server;
            }
        }

        return null;
    }

    /** @return array<string,mixed> */
    private function requireServer(Server_Account $account): array
    {
        $server = $this->findServer($account);
        if ($server === null) {
            throw new Server_Exception('The panel has no server for this order (billing reference ":ref:").', [':ref:' => $this->ref($account)]);
        }

        return $server;
    }

    private function clientEmail(Server_Account $account): string
    {
        $client = $account->getClient();
        $email = ($client && method_exists($client, 'getEmail')) ? (string) $client->getEmail() : '';
        if ($email === '') {
            throw new Server_Exception('This order\'s customer has no email address, which the panel account is matched on.');
        }

        return $email;
    }

    /** @return array<string,mixed>|null */
    private function findClient(string $email): ?array
    {
        $found = $this->request('GET', '/clients', ['email' => $email]);
        foreach ($found['data'] ?? [] as $client) {
            if (is_array($client) && strcasecmp((string) ($client['email'] ?? ''), $email) === 0) {
                return $client;
            }
        }

        return null;
    }

    /**
     * The customer's panel account: found by email, or made with their sign-in
     * (the order's password) on their first order.
     *
     * @return array<string,mixed>
     */
    private function ensureClient(Server_Account $account): array
    {
        $email = $this->clientEmail($account);
        if ($client = $this->findClient($email)) {
            if (($client['status'] ?? '') === 'suspended') {
                throw new Server_Exception('The customer account for :email: is suspended in the panel. Reactivate it there first.', [':email:' => $email]);
            }

            return $client;
        }

        $c = $account->getClient();
        $name = '';
        foreach (['getFullName', 'getCompany'] as $getter) {
            if ($name === '' && $c && method_exists($c, $getter)) {
                $name = trim((string) $c->$getter());
            }
        }

        return $this->request('POST', '/clients', [
            'name' => $name !== '' ? $name : $email,
            'email' => $email,
            'password' => (string) $account->getPassword(),
        ]);
    }

    /** The panel plan named like the hosting plan (case does not matter). */
    private function planId(?Server_Package $package): string
    {
        if (!$package instanceof Server_Package) {
            throw new Server_Exception('This order has no hosting plan. Give the product a hosting plan named like a panel plan.');
        }
        $plans = $this->request('GET', '/plans');
        foreach ($plans['data'] ?? [] as $plan) {
            if (is_array($plan) && strcasecmp((string) ($plan['name'] ?? ''), $package->getName()) === 0) {
                return (string) $plan['id'];
            }
        }

        throw new Server_Exception('The panel has no plan named ":name:". Name the hosting plan exactly like a plan under Plans in the panel.', [':name:' => $package->getName()]);
    }

    private function locationId(string $name): string
    {
        $locations = $this->request('GET', '/locations');
        foreach ($locations['data'] ?? [] as $loc) {
            if (is_array($loc) && (strcasecmp((string) ($loc['name'] ?? ''), $name) === 0 || ($loc['id'] ?? '') === $name)) {
                return (string) $loc['id'];
            }
        }

        throw new Server_Exception('The panel has no open location called ":name:".', [':name:' => $name]);
    }

    /**
     * The server's hostname: the order's domain when it is a valid hostname,
     * else the order's username.
     */
    private function hostname(Server_Account $account): string
    {
        $domain = strtolower(trim((string) $account->getDomain()));
        if ($domain !== '' && strlen($domain) <= 63 && preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $domain)) {
            return $domain;
        }

        return preg_replace('/[^a-z0-9-]/', '-', strtolower($account->getUsername())) ?: 'vps';
    }

    /** A hosting plan's custom value (the plan's "Custom values" in FOSSBilling). */
    private function custom(?Server_Package $package, string $key): string
    {
        if ($package instanceof Server_Package && method_exists($package, 'getCustomValue')) {
            return trim((string) ($package->getCustomValue($key) ?? ''));
        }

        return '';
    }

    private function panelUrl(): string
    {
        $scheme = ($this->_config['secure'] ?? true) ? 'https' : 'http';
        $port = $this->getPort();
        $default = $scheme === 'https' ? 443 : 80;

        return $scheme . '://' . $this->_config['host'] . ($port === $default ? '' : ':' . $port);
    }

    /**
     * Every call goes through here, so authentication, TLS, timeouts and
     * error wording can't differ between them.
     *
     * @param array<string,mixed> $params      query string for GET, JSON body otherwise
     * @param string|null         $notFoundMsg shown instead of the panel's words on a 404
     *
     * @return array<mixed>
     */
    private function request(string $method, string $path, array $params = [], ?string $notFoundMsg = null): array
    {
        $token = (string) ($this->_config['accesshash'] ?? '');
        if ($token === '') {
            throw new Server_Exception('No panel API token is set for this server. Add one under System > Servers.');
        }
        // normalizeBoolean, not a cast: "false" from the free-text config is true as a cast.
        $verifyTls = FOSSBilling\Tools::normalizeBoolean($this->_config['config']['tls_verify'] ?? true, true);

        $options = [
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/json',
            ],
            'verify_peer' => $verifyTls,
            'verify_host' => $verifyTls,
            'timeout' => 60,
        ];
        if ($params !== []) {
            if ($method === 'GET') {
                $options['query'] = $params;
            } else {
                $options['json'] = $params;
            }
        } elseif ($method !== 'GET' && $method !== 'DELETE') {
            $options['json'] = new stdClass();
        }

        $url = $this->panelUrl() . '/api/v1' . $path;
        try {
            $response = $this->getHttpClient()->request($method, $url, $options);
            $status = $response->getStatusCode();
            $body = $response->getContent(false); // a non-2xx is read: the reason is in the body
        } catch (Throwable $e) {
            throw new Server_Exception('Could not reach the panel at :url: — :error:', [':url:' => $this->panelUrl(), ':error:' => $e->getMessage()]);
        }

        $decoded = json_decode($body, true);
        if ($status >= 400) {
            $message = is_array($decoded) ? (string) ($decoded['message'] ?? $decoded['error'] ?? '') : '';
            if ($status === 404 && $notFoundMsg !== null) {
                throw new Server_Exception($notFoundMsg);
            }
            if ($status === 401) {
                throw new Server_Exception('The panel refused the API token — check it under System > Servers (it may have been revoked or expired).');
            }
            throw new Server_Exception('The panel said: :message:', [':message:' => $message !== '' ? $message : 'HTTP ' . $status]);
        }
        if (!is_array($decoded)) {
            throw new Server_Exception('The panel at :url: answered with something that is not JSON. Is it a NovaPanel VPS panel?', [':url:' => $this->panelUrl()]);
        }

        return $decoded;
    }
}
