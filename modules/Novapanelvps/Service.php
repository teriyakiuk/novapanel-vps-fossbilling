<?php

declare(strict_types=1);
/**
 * Copyright 2026 NovaPanel
 * SPDX-License-Identifier: Apache-2.0.
 */

namespace Box\Mod\Novapanelvps;

use FOSSBilling\Interfaces\WidgetProviderInterface;

class Service implements \FOSSBilling\InjectionAwareInterface, WidgetProviderInterface
{
    protected ?\Pimple\Container $di = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    /**
     * The VPS panel sits above FOSSBilling's own hosting box on the service
     * page (which it hides for VPS orders): no FOSSBilling file is edited.
     */
    public function getWidgets(): array
    {
        return [
            [
                'slot' => 'client.order.manage.service.before',
                'template' => 'mod_novapanelvps_manage',
                'priority' => 5,
            ],
        ];
    }

    /**
     * The server manager and account behind one of this client's orders, or
     * null when the order isn't a NovaPanel VPS server.
     *
     * Ownership is checked here, not trusted from the caller: the order id
     * comes off a URL, and the answers include a root password.
     *
     * @return array{0:\Server_Manager_NovapanelVps,1:\Server_Account,2:string}|null [manager, account, order status]
     */
    public function vpsForOrder(int $orderId, int $clientId): ?array
    {
        $order = $this->di['db']->getExistingModelById('ClientOrder', $orderId, 'Order not found');
        if ((int) $order->client_id !== $clientId) {
            throw new \FOSSBilling\InformationException('Order not found');
        }
        if ($order->service_type !== 'hosting') {
            return null;
        }
        $model = $this->di['mod_service']('order')->getOrderService($order);
        if (!$model instanceof \Model_ServiceHosting) {
            return null;
        }
        [$adapter, $account] = $this->di['mod_service']('servicehosting')->_getAM($model);
        if (!$adapter instanceof \Server_Manager_NovapanelVps) {
            return null;
        }

        return [$adapter, $account, (string) $order->status];
    }
}
