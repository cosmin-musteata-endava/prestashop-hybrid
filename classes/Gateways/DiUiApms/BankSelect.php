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
 * Bank Select / Open Banking (PayU) APM gateway.
 *
 * All behaviour is inherited from {@see AbstractDiUiApm}; only the gateway
 * specific configuration and the public entry points are declared here.
 *
 * @package GlobalPayments\PaymentGatewayProvider\Gateways\DiUiApms
 */
class BankSelect extends AbstractDiUiApm
{
    /**
     * {@inheritdoc}
     */
    protected static function getApmType(): string
    {
        return AlternativePaymentType::OB;
    }

    /**
     * {@inheritdoc}
     */
    protected static function getPaymentMethodCode(): string
    {
        return 'OB';
    }

    /**
     * {@inheritdoc}
     */
    protected static function getRedirectAction(): string
    {
        return 'ob_redirect_handler';
    }

    /**
     * {@inheritdoc}
     */
    protected static function getStatusAction(): string
    {
        return 'ob_status_handler';
    }

    /**
     * {@inheritdoc}
     */
    protected static function getLogLabel(): string
    {
        return 'Open Banking';
    }

    /**
     * Initiate an Open Banking sale.
     *
     * @param GpApiGateway $gateway
     * @param int          $orderId
     * @param string       $bank
     *
     * @return array
     */
    public static function processOpenBankingSale(GpApiGateway $gateway, $orderId, $bank): array
    {
        return static::processSale($gateway, $orderId, $bank);
    }

    /**
     * Handle the Open Banking status notification (webhook).
     *
     * @return void
     */
    public static function handleObStatusNotification(): void
    {
        static::handleStatusNotification();
    }

    /**
     * Handle the Open Banking redirect back to the shop.
     *
     * @return void
     */
    public static function handleObRedirect(): void
    {
        static::handleRedirect();
    }
}
