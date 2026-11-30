<?php

declare(strict_types=1);
/**
 * Copyright 2026 NovaPanel
 * SPDX-License-Identifier: Apache-2.0.
 */

namespace Box\Mod\Novapanelvps\Api;

/**
 * The signed-in client's NovaPanel VPS servers.
 *
 * overview() never throws: it's called while the service page renders, and
 * Twig can't catch an exception, so a panel that's down for a minute would
 * take the whole page with it. A failure comes back as data instead.
 */
class Client extends \FOSSBilling\Api\AbstractApi
{
    /** @return array<string,mixed> `applies` false when the order isn't a VPS */
    public function overview(array $data): array
    {
        try {
            $vps = $this->vps($data);
            if ($vps === null) {
                return ['applies' => false];
            }
            [$adapter, $account, $status] = $vps;
            $out = $adapter->vpsOverview($account);
            $out['applies'] = true;
            $out['order_status'] = $status;

            return $out;
        } catch (\Throwable $e) {
            error_log('NovaPanel VPS overview failed: ' . $e->getMessage());

            return ['applies' => true, 'error' => true];
        }
    }

    /** @return array<int,array<string,mixed>> */
    public function metrics(array $data): array
    {
        [$adapter, $account] = $this->requireVps($data);

        return $adapter->vpsMetrics($account, (string) ($data['range'] ?? 'day'));
    }

    public function root_password(array $data): string
    {
        [$adapter, $account, $status] = $this->requireVps($data);
        if ($status !== 'active') {
            throw new \FOSSBilling\InformationException('This service is not active.');
        }

        return $adapter->vpsRootPassword($account);
    }

    public function power(array $data): bool
    {
        [$adapter, $account, $status] = $this->requireVps($data);
        if ($status !== 'active') {
            throw new \FOSSBilling\InformationException('This service is not active.');
        }

        return $adapter->vpsPower($account, (string) ($data['action'] ?? ''));
    }

    private function vps(array $data): ?array
    {
        if (empty($data['order_id'])) {
            throw new \FOSSBilling\InformationException('Order ID is required');
        }

        return $this->getService()->vpsForOrder((int) $data['order_id'], $this->clientId());
    }

    private function requireVps(array $data): array
    {
        return $this->vps($data) ?? throw new \FOSSBilling\InformationException('This order is not a NovaPanel VPS server');
    }

    /** The signed-in client's id, across FOSSBilling versions. */
    private function clientId(): int
    {
        $identity = $this->getIdentity();
        if (is_object($identity) && method_exists($identity, 'getId')) {
            return (int) $identity->getId();
        }

        return (int) ($identity->id ?? 0);
    }
}
