<?php
/**
 * NOTICE OF LICENSE
 *
 * This file is licenced under the Software License Agreement.
 * With the purchase or the installation of the software in your application
 * you accept the licence agreement.
 *
 * You must not modify, adapt or create derivative works of this source code
 *
 * @author    GlobalPayments
 * @copyright Since 2021 GlobalPayments
 * @license   LICENSE
 */

namespace GlobalPayments\PaymentGatewayProvider\Gateways\DiUiApms;

if (!defined('_PS_VERSION_')) {
    exit;
}

use GlobalPayments\Api\Entities\Enums\AlternativePaymentType;
use GlobalPayments\PaymentGatewayProvider\Gateways\GpApiGateway;

/**
 * BLIK APM gateway.
 *
 * All behaviour is inherited from {@see AbstractDiUiApm}; only the gateway
 * specific configuration and the public entry points are declared here.
 *
 * @package GlobalPayments\PaymentGatewayProvider\Gateways\DiUiApms
 */
class Blik extends AbstractDiUiApm
{
    /**
     * {@inheritdoc}
     */
    protected static function getApmType(): string
    {
        return AlternativePaymentType::BLIK;
    }

    /**
     * {@inheritdoc}
     */
    protected static function getPaymentMethodCode(): string
    {
        return 'BLIK';
    }

    /**
     * {@inheritdoc}
     */
    protected static function getRedirectAction(): string
    {
        return 'blik_redirect_handler';
    }

    /**
     * {@inheritdoc}
     */
    protected static function getStatusAction(): string
    {
        return 'blik_status_handler';
    }

    /**
     * {@inheritdoc}
     */
    protected static function getLogLabel(): string
    {
        return 'BLIK';
    }

    /**
     * Initiate a BLIK sale.
     *
     * @param GpApiGateway $gateway
     * @param int          $order_id
     *
     * @return array
     */
    public static function processBlikSale(GpApiGateway $gateway, $order_id): array
    {
        return static::processSale($gateway, $order_id);
    }

    /**
     * Handle the BLIK status notification (webhook).
     *
     * @return void
     */
    public static function handleBlikStatusNotification(): void
    {
        static::handleStatusNotification();
    }

    /**
     * Handle the BLIK redirect back to the shop.
     *
     * @return void
     */
    public static function handleBlikRedirect(): void
    {
        static::handleRedirect();
    }
}
