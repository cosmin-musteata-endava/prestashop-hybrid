<?php

namespace GlobalPayments\PaymentGatewayProvider\Platform\Helper;

use Address;
use Cart;
use Context;
use Currency;
use GlobalPayments;
use GlobalPayments\PaymentGatewayProvider\Gateways\AccessWpGateway;
use GlobalPayments\PaymentGatewayProvider\Requests\TransactionType;
use InvalidArgumentException;
use Order;
use PrestaShopDatabaseException;
use PrestaShopException;
use Validate;

if (!defined('_PS_VERSION_')) {
    exit;
}

class AccessWpCheckoutData
{
    public const MISSING_BILLING_ADDRESS = 1;

    /**
     * Collects and validates checkout data before creating an order.
     *
     * @param GlobalPayments $module Active module.
     * @param AccessWpGateway $gateway Selected gateway and configuration.
     * @param Context $context Server-side checkout context.
     *
     * @return array<string, mixed> Validated request data.
     * @throws InvalidArgumentException If checkout or gateway data is invalid.
     * @throws PrestaShopDatabaseException If a required database operation fails.
     * @throws PrestaShopException If PrestaShop cannot load required checkout data.
     */
    public function collect(GlobalPayments $module, AccessWpGateway $gateway, Context $context): array
    {
        $cart = $context->cart;
        if ( ! Validate::isLoadedObject($cart) || !$module->active || !$gateway->enabled) {
            throw new InvalidArgumentException('Invalid checkout context.');
        }

        $checkout = new CheckoutHelper($module, $cart);
        if (!$this->isValidCheckout($checkout, $context)) {
            throw new InvalidArgumentException('Invalid checkout context.');
        }

        $billing = !empty($cart->id_address_invoice) ? new Address((int) $cart->id_address_invoice) : null;
        if ($billing !== null && !$this->isCustomerAddress($billing, $cart)) {
            throw new InvalidArgumentException('Missing billing address.', self::MISSING_BILLING_ADDRESS);
        }

        $shipping = !empty($cart->id_address_delivery) ? new Address((int) $cart->id_address_delivery) : null;
        if ($shipping !== null && !$this->isCustomerAddress($shipping, $cart)) {
            throw new InvalidArgumentException('Invalid delivery address.');
        }

        $currency = new Currency((int) $cart->id_currency);
        $amount = $cart->getOrderTotal(true, Cart::BOTH);
        if (!$this->hasValidAmountAndCurrency($amount, $currency)) {
            throw new InvalidArgumentException('Invalid checkout amount or currency.');
        }

        if (!$this->hasRequiredGatewaySettings($gateway)) {
            throw new InvalidArgumentException('Gateway configuration is incomplete.');
        }

        $paymentAction = $this->getPaymentAction($gateway);
        $addresses = new AddressHelper();

        return [
            'cartId' => (int) $cart->id,
            'amount' => $amount,
            'currency' => $currency->iso_code,
            'customer' => [
                'firstName' => $billing->firstname ?? $context->customer->firstname ?? '',
                'lastName' => $billing->lastname ?? $context->customer->lastname ?? '',
                'email' => $context->customer->email,
            ],
            'billingAddress' => $billing !== null ? $addresses->getBillingAddress() : null,
            'shippingAddress' => !$cart->isVirtualCart() && $shipping !== null ? $addresses->getShippingAddress() : null,
            'merchantEntity' => $gateway->merchantEntity,
            'merchantNarrative' => $gateway->merchantNarrative,
            'merchantDescription' => $gateway->merchantDescription,
            'isProduction' => $gateway->isProduction,
            'enableThreeDSecure' => $gateway->enableThreeDSecure,
            'paymentAction' => $paymentAction,
        ];
    }

    /**
     * Validate the merchant's payment action before an order is created.
     *
     * @param AccessWpGateway $gateway Gateway configuration.
     *
     * @return string Validated payment action.
     * @throws InvalidArgumentException If the saved action is not supported.
     */
    private function getPaymentAction(AccessWpGateway $gateway): string
    {
        if (!in_array($gateway->paymentAction, [TransactionType::SALE, TransactionType::AUTHORIZE], true)) {
            throw new InvalidArgumentException('Invalid payment action configuration.');
        }

        return $gateway->paymentAction;
    }

    /**
     * Check cart validity, ownership, shop association and existing orders.
     *
     * @param CheckoutHelper $checkout Existing checkout validator.
     * @param Context $context Current checkout context.
     *
     * @return bool Whether checkout can proceed.
     */
    private function isValidCheckout(CheckoutHelper $checkout, Context $context): bool
    {
        $cart = $context->cart;

        return !empty($cart->id_customer) && $checkout->validateCustomer()
            && Validate::isLoadedObject($context->customer)
            && (int) $context->customer->id === (int) $cart->id_customer
            && (int) $context->shop->id === (int) $cart->id_shop
            && !Order::getIdByCartId((int) $cart->id)
            && (bool) $cart->getProducts();
    }

    /**
     * Check that a loaded, non-deleted address belongs to the cart customer.
     *
     * @param Address $address Address to validate.
     * @param Cart $cart Current cart.
     *
     * @return bool Whether the address belongs to the customer.
     */
    private function isCustomerAddress(Address $address, Cart $cart): bool
    {
        return Validate::isLoadedObject($address) && !$address->deleted
            && (int) $address->id_customer === (int) $cart->id_customer;
    }

    /**
     * Check the selected environment credentials and merchant identifiers.
     *
     * @param AccessWpGateway $gateway Gateway configuration.
     *
     * @return bool Whether required settings are present.
     */
    private function hasRequiredGatewaySettings(AccessWpGateway $gateway): bool
    {
        return !empty($gateway->getCredentialSetting('username'))
            && !empty($gateway->getCredentialSetting('password'))
            && !empty($gateway->merchantEntity)
            && !empty($gateway->merchantNarrative);
    }

    /**
     * Check that checkout has a positive finite amount and loaded currency.
     *
     * @param mixed $amount Server-side cart total.
     * @param Currency $currency Cart currency.
     *
     * @return bool Whether amount and currency are usable.
     */
    private function hasValidAmountAndCurrency($amount, Currency $currency): bool
    {
        return Validate::isLoadedObject($currency) && !empty($currency->iso_code)
            && is_numeric($amount) && is_finite((float) $amount) && (float) $amount > 0;
    }
}
