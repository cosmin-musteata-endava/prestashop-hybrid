<?php

use GlobalPayments\Api\Builders\AccessHppCreateTransactionBuilder;
use GlobalPayments\Api\Entities\Exceptions\ApiException;
use GlobalPayments\Api\Entities\Exceptions\ArgumentException;
use GlobalPayments\Api\Entities\Exceptions\BuilderException;
use GlobalPayments\Api\Entities\WpAccess\AccessHPPResponse;
use GlobalPayments\PaymentGatewayProvider\Gateways\AccessWpGateway;
use GlobalPayments\PaymentGatewayProvider\Platform\AccessWp;
use GlobalPayments\PaymentGatewayProvider\Platform\Helper\AccessWpCheckoutData;
use GlobalPayments\PaymentGatewayProvider\Platform\Helper\AccessWpHpp;
use GlobalPayments\PaymentGatewayProvider\Platform\OrderStateInstaller;

if (!defined('_PS_VERSION_')) {
    exit;
}

// PrestaShop discovers module front controllers by their global class name.
// phpcs:ignore PSR1.Classes.ClassDeclaration.MissingNamespace
class GlobalPaymentsAccessWpPreviewModuleFrontController extends ModuleFrontController
{
    /**
     * Initiate a hosted checkout or return a safe error to the shopper.
     *
     * @return void
     */
    public function postProcess(): void
    {
        $claimed = false;
        $orderId = 0;

        try {
            // Validate the submission and reject carts with an existing attempt.
            $gateway = $this->getAccessWpGateway();
            $this->validateSubmission();

            $cart = $this->context->cart;
            $shopId = (int) $this->context->shop->id;
            $cartId = (int) $cart->id;
            $attempts = new AccessWp();
            $this->ensureNoExistingAttempt($attempts, $shopId, $cartId, $claimed);

            // Prepare the request from server-side checkout data before creating an order.
            $sessionData = (new AccessWpCheckoutData())->collect($this->module, $gateway, $this->context);
            $reference = $this->createReferencePrefix();
            $token = bin2hex(random_bytes(32));
            $successGuid = $this->createGuid();
            $failureGuid = $this->createGuid();

            // Return values correlate the browser with the attempt; they do not prove payment.
            $pendingUrl = $this->returnUrl(['cart' => $cartId, 'token' => $token]);
            $successUrl = $this->returnUrl(['cart' => $cartId, 'outcome' => 'success', 'guid' => $successGuid]);
            $failureUrl = $this->returnUrl(['cart' => $cartId, 'outcome' => 'failure', 'guid' => $failureGuid]);
            $hpp = $this->createHpp();
            $builder = $hpp->prepare($sessionData, $gateway, $reference, $successUrl, $failureUrl, $pendingUrl);
            $waiting = $this->getWaitingState();

            // A duplicate or uncertain database result must not invite another payment.
            $claimed = true;
            $attempts->claim($shopId, $cartId, $reference, $token, $successGuid, $failureGuid);

            // Persist the order and final reference before dispatching the session request.
            $this->createPendingOrder($gateway, $sessionData, $waiting, $orderId);
            $reference .= '_' . $orderId;
            $builder->withTransactionReference($reference)->withCorrelationId($reference);
            $attempts->setOrder($shopId, $cartId, $orderId, $reference);

            $this->redirectToHostedPayment($hpp, $builder, $attempts, $shopId, $cartId);
            return;
        } catch (InvalidArgumentException | ArgumentException | BuilderException $e) {
            $message = $this->validationFailureMessage($claimed, $e);
            $this->logFailure('Invalid checkout data', $orderId);
        } catch (Throwable $e) {
            $message = $claimed ? $this->unknownStatusMessage() : $this->trans(
                'Payment service is temporarily unavailable. Please try again or choose another payment method.',
                [],
                'Modules.Globalpayments.Shop'
            );
            $this->logFailure($claimed ? 'Attempt requires review' : 'Payment preparation failed', $orderId);
        }

        $this->errors[] = $message;
        $this->redirectWithNotifications($this->context->link->getPageLink('order', true));
    }

    /**
     * Find the Access WP gateway registered with the module.
     *
     * @return AccessWpGateway Selected gateway.
     * @throws RuntimeException If the gateway is unavailable.
     */
    private function getAccessWpGateway(): AccessWpGateway
    {
        foreach ($this->module->getPaymentMethods() as $paymentMethod) {
            if ($paymentMethod instanceof AccessWpGateway) {
                return $paymentMethod;
            }
        }

        throw new RuntimeException('Access WP gateway is unavailable.');
    }

    /**
     * Require a POST submission with the current checkout token.
     *
     * @return void
     * @throws InvalidArgumentException If the submission or token is invalid.
     */
    private function validateSubmission(): void
    {
        $token = Tools::getValue('access_wp_token');
        if (
            ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !is_string($token)
            || !hash_equals(Tools::getToken(false, $this->context), $token)
        ) {
            throw new InvalidArgumentException('Invalid checkout submission.');
        }
    }

    /**
     * Block a cart that already has an attempt and mark its outcome as uncertain.
     *
     * @param AccessWp $attempts Attempt ledger.
     * @param int $shopId Current shop ID.
     * @param int $cartId Current cart ID.
     * @param bool $claimed Set when an existing attempt is found.
     *
     * @return void
     * @throws RuntimeException If an attempt already exists.
     * @throws PrestaShopException If the attempt cannot be read.
     */
    private function ensureNoExistingAttempt(AccessWp $attempts, int $shopId, int $cartId, bool &$claimed): void
    {
        if ($attempts->find($shopId, $cartId)) {
            $claimed = true;
            throw new RuntimeException('Checkout attempt already exists.');
        }
    }

    /**
     * Build an HTTPS module return URL with checkout correlation parameters.
     *
     * @param array $parameters Return endpoint parameters.
     *
     * @return string Return URL.
     */
    private function returnUrl(array $parameters): string
    {
        return $this->context->link->getModuleLink($this->module->name, 'accesswpreturn', $parameters, true);
    }

    /**
     * Resolve the shared waiting order state and check that it is usable.
     *
     * @return int Waiting state ID.
     * @throws RuntimeException If the state is missing or unsuitable.
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     */
    private function getWaitingState(): int
    {
        $id = (int) Configuration::get(OrderStateInstaller::PAYMENT_WAITING);
        $state = new OrderState($id);

        if (!$this->isUsableWaitingState($state)) {
            throw new RuntimeException('Pending order state is unavailable.');
        }

        return $id;
    }

    /**
     * Check that a waiting state does not indicate payment or fulfilment.
     *
     * @param OrderState $state State to validate.
     *
     * @return bool Whether the state can be used.
     */
    private function isUsableWaitingState(OrderState $state): bool
    {
        return Validate::isLoadedObject($state) && !$state->paid && !$state->invoice
            && !$state->delivery && !$state->shipped && !$state->deleted;
    }

    /**
     * Create a waiting order and verify its association with the current cart.
     *
     * @param AccessWpGateway $gateway Selected gateway.
     * @param array $sessionData Validated checkout data.
     * @param int $waiting Waiting order state ID.
     * @param int $orderId Receives the created order ID for subsequent error logging.
     *
     * @return void
     * @throws RuntimeException If the created order cannot be associated with the cart.
     * @throws PrestaShopException If PrestaShop cannot create or load the order.
     */
    private function createPendingOrder(AccessWpGateway $gateway, array $sessionData, int $waiting, int &$orderId): void
    {
        $cart = $this->context->cart;
        $cartId = (int) $cart->id;

        $this->module->validateOrder(
            $cartId,
            $waiting,
            (float) $sessionData['amount'],
            $gateway->title,
            '',
            [],
            (int) $cart->id_currency,
            false,
            $this->context->customer->secure_key
        );

        // Keep the ID available to error logging even if the cart association is invalid.
        $orderId = (int) $this->module->currentOrder;
        if (!$orderId || (int) Order::getIdByCartId($cartId) !== $orderId) {
            throw new RuntimeException('Pending order creation failed.');
        }
    }

    /**
     * Submit the session, persist its association and redirect to the hosted page.
     *
     * @param AccessWpHpp $hpp SDK adapter.
     * @param AccessHppCreateTransactionBuilder $builder Prepared request.
     * @param AccessWp $attempts Attempt ledger.
     * @param int $shopId Current shop ID.
     * @param int $cartId Current cart ID.
     *
     * @return void
     * @throws RuntimeException If the response, destination or ledger update is invalid.
     * @throws ApiException|PrestaShopException If the SDK request fails.
     */
    private function redirectToHostedPayment(
        AccessWpHpp $hpp,
        AccessHppCreateTransactionBuilder $builder,
        AccessWp $attempts,
        int $shopId,
        int $cartId
    ): void {
        $response = $hpp->execute($builder);
        if (!$response instanceof AccessHPPResponse) {
            throw new RuntimeException('Invalid hosted payment response.');
        }

        // Store the session association before sending the shopper offsite.
        $redirectUrl = $hpp->redirectUrl($response->redirectUrl);
        $attempts->complete($shopId, $cartId, $response->selfLink);
        Tools::redirect($redirectUrl);
    }

    /**
     * Select a safe checkout message for a validation failure.
     *
     * @param bool $claimed Whether an attempt exists or its claim is uncertain.
     * @param Throwable $error Validation error.
     *
     * @return string Translated shopper-facing message.
     */
    private function validationFailureMessage(bool $claimed, Throwable $error): string
    {
        if ($claimed) {
            return $this->unknownStatusMessage();
        }

        if ($error->getCode() === AccessWpCheckoutData::MISSING_BILLING_ADDRESS) {
            return $this->trans(
                'Please add your billing address to continue to payment.',
                [],
                'Modules.Globalpayments.Shop'
            );
        }

        return $this->trans(
            'We couldn’t continue to payment. Please review your order and billing details, then try again.',
            [],
            'Modules.Globalpayments.Shop'
        );
    }

    /**
     * Explain that an uncertain attempt requires merchant review.
     *
     * @return string Translated shopper-facing message.
     */
    private function unknownStatusMessage(): string
    {
        return $this->trans(
            'Your payment status is unknown. Please contact the store before trying again.',
            [],
            'Modules.Globalpayments.Shop'
        );
    }

    /**
     * Create the HPP adapter used to prepare and submit the session.
     *
     * @return AccessWpHpp SDK adapter.
     */
    protected function createHpp(): AccessWpHpp
    {
        return new AccessWpHpp();
    }

    /**
     * Generate the random hexadecimal prefix for an order transaction reference.
     *
     * @param int $length Number of hexadecimal characters to return.
     *
     * @return string Random reference prefix.
     * @throws Exception If a secure random source is unavailable.
     * @throws ValueError If the requested length is invalid.
     */
    private function createReferencePrefix(int $length = 12): string
    {
        return substr(bin2hex(random_bytes($length)), 0, $length);
    }

    /**
     * Generate a random UUIDv4 for return-path correlation.
     *
     * @return string UUIDv4 value.
     * @throws Exception If a secure random source is unavailable.
     */
    private function createGuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
            . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }

    /**
     * Log a non-sensitive failure category and checkout identifiers.
     *
     * @param string $reason Safe diagnostic category.
     * @param int $orderId Created order ID, or zero when unavailable.
     *
     * @return void
     */
    private function logFailure(string $reason, int $orderId): void
    {
        PrestaShopLogger::addLog(
            sprintf(
                'Worldpay Access: %s | cart_id=%d | order_id=%d',
                $reason,
                (int) ($this->context->cart->id ?? 0),
                $orderId
            ),
            PrestaShopLogger::LOG_SEVERITY_LEVEL_WARNING,
            null,
            'GlobalPayments'
        );
    }
}
