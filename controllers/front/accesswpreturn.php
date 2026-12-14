<?php

use GlobalPayments\PaymentGatewayProvider\Platform\AccessWp;

if (!defined('_PS_VERSION_')) {
    exit;
}

// phpcs:ignore PSR1.Classes.ClassDeclaration.MissingNamespace
class GlobalPaymentsAccessWpReturnModuleFrontController extends ModuleFrontController
{
    /**
     * Correlate a browser return and display a neutral pending page.
     *
     * @return void
     */
    public function initContent(): void
    {
        parent::initContent();
        $cartId = (int) Tools::getValue('cart');
        $token = Tools::getValue('token');
        $outcome = Tools::getValue('outcome');
        $guid = Tools::getValue('guid');

        try {
            $attempt = (new AccessWp())->find((int) $this->context->shop->id, $cartId);
            $validToken = $this->matchesReturnToken($attempt, $token, $outcome, $guid);
            $validGuid = $this->matchesReturnGuid($attempt, $outcome, $guid);

            if ((!$validToken && !$validGuid) || (int) $attempt['id_order'] <= 0) {
                throw new RuntimeException('Invalid return.');
            }

            $order = new Order((int) $attempt['id_order']);
            if (!$this->orderMatchesCheckout($order, $cartId)) {
                throw new RuntimeException('Invalid order.');
            }

            // Correlation identifies the checkout, not the payment outcome.
            $this->context->smarty->assign('access_wp_order_reference', $order->reference);
            $this->setTemplate('module:globalpayments/views/templates/front/access_wp_pending.tpl');
        } catch (Throwable $e) {
            PrestaShopLogger::addLog(
                sprintf('Worldpay Access: invalid return | cart_id=%d', $cartId),
                PrestaShopLogger::LOG_SEVERITY_LEVEL_WARNING,
                null,
                'GlobalPayments'
            );
            $this->errors[] = $this->trans(
                'We could not identify your order. Please contact the store.',
                [],
                'Modules.Globalpayments.Shop'
            );
            $this->redirectWithNotifications($this->context->link->getPageLink('order', true));
        }
    }

    /**
     * Validate the neutral or legacy return token against the stored hash.
     *
     * @param array|null $attempt Stored checkout attempt, if found.
     * @param mixed $token Browser return token.
     * @param mixed $outcome Browser return outcome.
     * @param mixed $guid Browser return GUID.
     *
     * @return bool Whether the token matches the attempt.
     */
    private function matchesReturnToken(?array $attempt, $token, $outcome, $guid): bool
    {
        return $outcome === false && $guid === false
            && is_string($token) && (bool) preg_match('/^[a-f0-9]{64}$/D', $token)
            && $attempt !== null && hash_equals($attempt['return_hash'], hash('sha256', $token));
    }

    /**
     * Validate a success or failure GUID against its corresponding attempt field.
     *
     * @param array|null $attempt Stored checkout attempt, if found.
     * @param mixed $outcome Browser return outcome.
     * @param mixed $guid Browser return GUID.
     *
     * @return bool Whether the GUID matches the selected outcome.
     */
    private function matchesReturnGuid(?array $attempt, $outcome, $guid): bool
    {
        $field = $outcome === 'success' ? 'success_guid' : ($outcome === 'failure' ? 'failure_guid' : null);

        return $field !== null && is_string($guid)
            && (bool) preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $guid)
            && $attempt !== null && is_string($attempt[$field] ?? null) && hash_equals($attempt[$field], $guid);
    }

    /**
     * Check that the returned order belongs to the originating cart and shop.
     *
     * @param Order $order Associated order.
     * @param int $cartId Originating cart ID.
     *
     * @return bool Whether the order belongs to this checkout.
     */
    private function orderMatchesCheckout(Order $order, int $cartId): bool
    {
        return Validate::isLoadedObject($order) && (int) $order->id_cart === $cartId
            && (int) $order->id_shop === (int) $this->context->shop->id;
    }
}
