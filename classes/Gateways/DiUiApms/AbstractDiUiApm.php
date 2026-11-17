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

use GlobalPayments\Api\Entities\Enums\Environment;
use GlobalPayments\Api\Entities\Enums\ServiceEndpoints;
use GlobalPayments\Api\Entities\GpApi\AccessTokenInfo;
use GlobalPayments\Api\PaymentMethods\AlternativePaymentMethod;
use GlobalPayments\Api\ServiceConfigs\Gateways\GpApiConfig;
use GlobalPayments\Api\ServicesContainer;
use GlobalPayments\PaymentGatewayProvider\Gateways\GpApiGateway;

// GlobalPayments Helper classes
use GlobalPayments\PaymentGatewayProvider\Platform\Helper\CheckoutHelper;
use GlobalPayments\PaymentGatewayProvider\Platform\ApmCallbackLog;
use GlobalPayments\PaymentGatewayProvider\Platform\TransactionHistory;
use GlobalPayments\PaymentGatewayProvider\Platform\TransactionManagement;
use GlobalPayments\PaymentGatewayProvider\Platform\Utils;
use GlobalPayments\PaymentGatewayProvider\Requests\TransactionType;
use Order;

/**
 * Shared behaviour for DiUi/PayU Alternative Payment Methods (BLIK and Bank
 * Select / Open Banking).
 *
 * @package GlobalPayments\PaymentGatewayProvider\Gateways\DiUiApms
 */
abstract class AbstractDiUiApm
{
    /**
     * The GlobalPayments SDK AlternativePaymentType for this gateway.
     *
     * @return string
     */
    abstract protected static function getApmType(): string;

    /**
     * The OrderPayment::payment_method code stored for this gateway.
     *
     * @return string
     */
    abstract protected static function getPaymentMethodCode(): string;

    /**
     * The redirect controller action for this gateway.
     *
     * @return string
     */
    abstract protected static function getRedirectAction(): string;

    /**
     * The webhook/status controller action for this gateway.
     *
     * @return string
     */
    abstract protected static function getStatusAction(): string;

    /**
     * The human-readable label used in log messages.
     *
     * @return string
     */
    abstract protected static function getLogLabel(): string;

    /**
     * Initiate an APM sale and return the gateway redirect information.
     *
     * @param GpApiGateway $gateway
     * @param int          $orderId
     * @param string|null  $bank    Optional bank identifier (Bank Select only).
     *
     * @return array
     */
    protected static function processSale(GpApiGateway $gateway, $orderId, $bank = null): array
    {
        $label = static::getLogLabel();
        $order = new \Order($orderId);
        $settings = $gateway->getBackendGatewayOptions();

        $config = new GpApiConfig();
        $country = new \Country(\Configuration::get('PS_COUNTRY_DEFAULT'));
        $config->country = $country->iso_code;
        $config->appId = $settings["appId"];
        $config->appKey = $settings["appKey"];
        $config->serviceUrl = $settings["environment"] === Environment::PRODUCTION ?
            ServiceEndpoints::GP_API_PRODUCTION : ServiceEndpoints::GP_API_TEST;
        $config->channel = $settings["channel"];

        $accessTokenInfo = new AccessTokenInfo();
        $sandboxAccountName = null;
        if (isset($settings["accountName"])) {
            $sandboxAccountName = $settings["accountName"];
        }
        $accessTokenInfo->transactionProcessingAccountName = $sandboxAccountName;

        $config->accessTokenInfo = $accessTokenInfo;

        ServicesContainer::configureService($config);

        $paymentMethod = new AlternativePaymentMethod(static::getApmType());
        $address = new \Address($order->id_address_invoice);
        $customer = new \Customer($order->id_customer);
        $country = new \Country($address->id_country);

        $paymentMethod->descriptor = 'ORD' . $order->id;
        $paymentMethod->country = $country->iso_code;
        $paymentMethod->accountHolderName = $customer->firstname . ' ' . $customer->lastname;

        if ($bank !== null) {
            $paymentMethod->bank = $bank;
        }

        $paymentMethod->returnUrl = \Context::getContext()->link->getModuleLink(
            'globalpayments',
            'redirect',
            ['action' => static::getRedirectAction(), 'order_id' => $order->id]
        );
        $paymentMethod->statusUpdateUrl = \Context::getContext()->link->getModuleLink(
            'globalpayments',
            'webhook',
            ['action' => static::getStatusAction()]
        );
        // currently not supported by gateway
        $paymentMethod->cancelUrl = \Context::getContext()->link->getPageLink('order');

        $apmResponse = null; // Initialize variable

        try {
            // Get order details
            $orderTotal = $order->total_paid_tax_incl;
            $currency = new \Currency($order->id_currency);
            $currencyCode = $currency->iso_code ?: 'PLN';

            $apmResponse = $paymentMethod->charge($orderTotal)
                ->withClientTransactionId('PrestaShop_Order_' . $order->id)
                ->withCurrency($currencyCode)
                ->execute();
        } catch (\Exception $e) {
            return [
                'result' => 'error',
                'message' => $e->getMessage(),
            ];
        }

        // Check if payment response is valid
        if (!$apmResponse || !isset($apmResponse->transactionId)) {
            return [
                'result' => 'error',
                'message' => 'Invalid payment response received',
            ];
        }

        // Update the existing order payment record (created during order generation)
        $orderPayments = \OrderPayment::getByOrderReference($order->reference);

        if (!empty($orderPayments)) {
            // Update existing payment record
            $orderPayment = $orderPayments[0];
            $orderPayment->payment_method = static::getPaymentMethodCode();
            $orderPayment->transaction_id = $apmResponse->transactionId;
            $orderPayment->save();
        } else {
            // Create new payment record if none exists
            $orderPayment = new \OrderPayment();
            $orderPayment->order_reference = $order->reference;
            $orderPayment->id_currency = $order->id_currency;
            $orderPayment->amount = $order->total_paid_tax_incl;
            $orderPayment->payment_method = static::getPaymentMethodCode();
            $orderPayment->transaction_id = $apmResponse->transactionId;
            $orderPayment->conversion_rate = 1;
            $orderPayment->date_add = date('Y-m-d H:i:s');
            $orderPayment->add();
        }

        // Set order state to generic 'Waiting for payment' (if available)
        $waitingPaymentStateId = null;
        // Try to find a generic 'Waiting for payment' state
        $states = \OrderState::getOrderStates((int)\Context::getContext()->language->id);
        foreach ($states as $state) {
            if (stripos($state['name'], 'Waiting for payment') !== false) {
                $waitingPaymentStateId = $state['id_order_state'];
                break;
            }
        }
        if ($waitingPaymentStateId) {
            $order->setCurrentState($waitingPaymentStateId);
        }

        // Use PrestaShop's built-in helpers for transaction management
        $module = \GlobalPayments::getModuleInstance();
        $transactionManagement = new TransactionManagement($module);

        // Create transaction record using proper PrestaShop helper
        $transactionManagement->createTransaction(
            $order->id,
            $order->total_paid_tax_incl,
            $currencyCode,
            $apmResponse->transactionId,
            TransactionType::INITIATE_PAYMENT,
            1 // success
        );

        // Use PrestaShop's built-in logger instead of manual messages
        \PrestaShopLogger::addLog(
            sprintf(
                '%s payment initiated for order %d. Amount: %s%s, Transaction ID: %s',
                $label,
                $order->id,
                $currency->sign,
                $order->total_paid_tax_incl,
                $apmResponse->transactionId
            ),
            1, // LOG_SEVERITY_LEVEL_INFORMATIVE
            null,
            'GlobalPayments'
        );

        return [
            'result' => 'success',
            'redirect' => $apmResponse->alternativePaymentResponse->redirectUrl,
        ];
    }

    /**
     * Handle the payment status callback (server-to-server webhook).
     *
     * @return void
     */
    protected static function handleStatusNotification(): void
    {
        Utils::validateSignature();

        $label = static::getLogLabel();

        \PrestaShopLogger::addLog($label . ' status notification received', 1, null, 'GlobalPayments');

        // Use ONLY the signed request body. Unsigned GET/POST params must never
        // override the signed callback payload.
        $requestData = Utils::getSignedRequestData();

        // Extract transaction details using the real callback structure
        $transactionId = self::extractTransactionId($requestData);
        $paymentStatus = self::extractPaymentStatus($requestData);
        $reference = self::extractReference($requestData);

        Utils::logCallbackEvent('status_notification_received', [
            'gateway' => $label,
            'transaction_id' => $transactionId,
            'status' => $paymentStatus,
            'reference' => $reference,
            'callback_action_type' => isset($requestData['action']['type']) ? $requestData['action']['type'] : null,
        ]);

        $processed = false;

        if ($transactionId === null || Utils::getSignedString($requestData, 'status') === null) {
            Utils::logCallbackEvent('status_notification_rejected', [
                'gateway' => $label,
                'reason' => $transactionId === null
                    ? 'missing_or_non_string_transaction_id'
                    : 'missing_or_non_string_status',
                'transaction_id' => $transactionId,
                'reference' => $reference,
            ], 2);
            http_response_code(400);
            echo 'Bad Request';
            exit;
        }

        // Try to find order by reference field (your callback: "reference": "202412191212769")
        if (!empty($reference)) {
            $orderId = self::extractOrderIdFromReference($reference);

            if ($orderId) {
                $order = new \Order($orderId);
                if (
                    \Validate::isLoadedObject($order)
                    && self::callbackMatchesOrder($order, $transactionId)
                ) {
                    self::updateOrderStatusFromNotification(
                        $order,
                        $paymentStatus,
                        $transactionId,
                        $requestData
                    );
                    $processed = true;
                } else {
                    Utils::logCallbackEvent('callback_order_mismatch', [
                        'gateway' => $label,
                        'source' => 'status_notification',
                        'order_id' => (int) $orderId,
                        'order_loaded' => \Validate::isLoadedObject($order),
                        'transaction_id' => $transactionId,
                        'reference' => $reference,
                    ], 2);
                }
            }
        }

        // Fallback: try to find by platforms array (your callback has platforms[0].order_id)
        if (!$processed && isset($requestData['platforms']) && is_array($requestData['platforms'])) {
            foreach ($requestData['platforms'] as $platform) {
                if (is_array($platform) && isset($platform['order_id']) && is_string($platform['order_id'])) {
                    $orderId = self::extractOrderIdFromPlatform($platform['order_id']);

                    if ($orderId) {
                        $order = new \Order($orderId);
                        if (
                            \Validate::isLoadedObject($order)
                            && self::callbackMatchesOrder($order, $transactionId)
                        ) {
                            self::updateOrderStatusFromNotification(
                                $order,
                                $paymentStatus,
                                $transactionId,
                                $requestData
                            );
                            $processed = true;
                            break;
                        }
                    }
                }
            }
        }

        // Send appropriate HTTP response
        if ($processed) {
            http_response_code(200);
            echo 'OK';
        } else {
            Utils::logCallbackEvent('status_notification_unmatched', [
                'gateway' => $label,
                'transaction_id' => $transactionId,
                'status' => $paymentStatus,
                'reference' => $reference,
            ], 2);
            http_response_code(400);
            echo 'Bad Request';
        }

        // Important: Exit to prevent further output
        exit;
    }

    /**
     * Handle the payment redirect back to the shop (browser GET).
     *
     * @return void
     */
    protected static function handleRedirect(): void
    {
        Utils::validateSignature();

        $label = static::getLogLabel();

        // Redirects are GET; read ONLY from the signed parameters. The order is
        // resolved from the signed `reference` (PrestaShop_Order_<id>), never from
        // the unsigned `order_id` in the merchant return URL.
        $signed = Utils::getSignedRequestData();
        $status = (string) Utils::getSignedString($signed, 'status');
        $orderId = self::extractOrderIdFromSignedReference($signed);
        $callbackTransactionId = (string) Utils::getSignedString($signed, 'id');

        Utils::logCallbackEvent('redirect_received', [
            'gateway' => $label,
            'transaction_id' => $callbackTransactionId,
            'status' => $status,
            'order_id' => $orderId,
        ]);

        // Get module instance and create CheckoutHelper
        $module = \GlobalPayments::getModuleInstance();
        $checkoutHelper = new CheckoutHelper($module);

        if ($status !== "PENDING" && $status !== "CAPTURED" && $status !== "DECLINED") {
            // Payment failed or cancelled, redirect to checkout using PrestaShop's built-in method
            \PrestaShopLogger::addLog(
                $label . ' payment failed/cancelled, status: ' . $status,
                2,
                null,
                'GlobalPayments'
            );
            $checkoutHelper->redirectToCartPage();
            exit; // Ensure clean exit after redirect
        } else {
            // Payment successful or pending, redirect to success page
            \PrestaShopLogger::addLog(
                $label . ' payment successful/pending, status: ' . $status,
                1,
                null,
                'GlobalPayments'
            );

            if ($orderId > 0) {
                $order = new \Order($orderId);
                if (\Validate::isLoadedObject($order)) {
                    // ignore callbacks whose transaction id does not match the one stored on this order.
                    if (!self::callbackMatchesOrder($order, $callbackTransactionId)) {
                        Utils::logCallbackEvent('callback_order_mismatch', [
                            'gateway' => $label,
                            'source' => 'redirect',
                            'order_id' => (int) $order->id,
                            'transaction_id' => $callbackTransactionId,
                            'status' => $status,
                        ], 2);
                        $checkoutHelper->redirectToCartPage();
                        exit;
                    }

                    // Handle CAPTURED status - update order status and add transaction history
                    if (strtoupper($status) === 'CAPTURED') {
                        // Retry-safe terminal-outcome guard: apply the paid mutation
                        // (and record history) only the first time this transaction's
                        // PAID outcome is processed. Replays still fall through to the
                        // confirmation page below without resetting the order or
                        // duplicating history.
                        $captureLog = new ApmCallbackLog();
                        $claimResult = $captureLog->claim($callbackTransactionId, 'PAID', (int) $order->id);
                        if ($claimResult === ApmCallbackLog::CLAIM_OWNED) {
                            $order = self::reloadOrderForCallback($order);

                            // Update order status to paid only if it has never been paid
                            // (by current state or history), so a replayed capture cannot
                            // reset an already-paid order that lacks a ledger entry.
                            if (!self::orderHasBeenPaid($order)) {
                                $order->setCurrentState(\Configuration::get('PS_OS_PAYMENT'));

                                \PrestaShopLogger::addLog(
                                    $label . ' payment captured - Order ID: ' . $order->id . ' marked as paid',
                                    1,
                                    null,
                                    'GlobalPayments'
                                );
                            }

                            // Get transaction ID from order payments
                            $transactionId = null;
                            $orderPayments = \OrderPayment::getByOrderReference($order->reference);
                            if (!empty($orderPayments)) {
                                $transactionId = $orderPayments[0]->transaction_id;
                            }

                            // Add transaction history for CAPTURED status. The claim is
                            // only completed when this write succeeds, so a failure leaves
                            // the claim open for a later retry (e.g. the status webhook) to
                            // repair the missing history.
                            $historyOk = true;
                            if ($transactionId) {
                                $historyOk = false;
                                try {
                                    $transactionHistory = new TransactionHistory();
                                    $currency = new \Currency($order->id_currency);

                                    $saved = $transactionHistory->saveTerminalResultIfMissing(
                                        $order->id,
                                        'PAID',
                                        'charge',
                                        $order->total_paid_tax_incl,
                                        $currency->iso_code ?: 'PLN',
                                        $transactionId,
                                        1,
                                        $label . ' Payment Captured via redirect'
                                    );

                                    if ($saved === false) {
                                        \PrestaShopLogger::addLog(
                                            'Error adding ' . $label . ' transaction history: database write failed'
                                            . ' - Order ID: ' . $order->id,
                                            3,
                                            null,
                                            'GlobalPayments'
                                        );
                                    } else {
                                        $historyOk = true;
                                        \PrestaShopLogger::addLog(
                                            $label . ' transaction history added for CAPTURED status - Order ID: ' .
                                            $order->id . ', Transaction ID: ' . $transactionId,
                                            1,
                                            null,
                                            'GlobalPayments'
                                        );
                                    }
                                } catch (\Exception $e) {
                                    \PrestaShopLogger::addLog(
                                        'Error adding ' . $label . ' transaction history: ' . $e->getMessage() .
                                        ' - Order ID: ' . $order->id,
                                        3,
                                        null,
                                        'GlobalPayments'
                                    );
                                }
                            }

                            if ($historyOk) {
                                // All required writes succeeded: promote the claim so
                                // later replays are rejected as duplicates.
                                $captureLog->markCompleted($callbackTransactionId, 'PAID');

                                Utils::logCallbackEvent('callback_outcome_applied', [
                                    'gateway' => $label,
                                    'source' => 'redirect',
                                    'order_id' => (int) $order->id,
                                    'transaction_id' => $callbackTransactionId,
                                    'outcome' => 'PAID',
                                    'order_state' => (int) $order->getCurrentState(),
                                ]);
                            } else {
                                // Leave the claim open so a retry (e.g. the status webhook)
                                // can repair the history. The order state is already paid,
                                // so the shopper still reaches the confirmation page below.
                                \PrestaShopLogger::addLog(
                                    $label . ' redirect: capture history not persisted for order ' . $order->id
                                    . '; claim left open for retry.',
                                    2,
                                    null,
                                    'GlobalPayments'
                                );
                            }
                        } else {
                            // CLAIM_DUPLICATE or CLAIM_IN_PROGRESS: another path has
                            // handled or is handling this capture. Skip the mutation but
                            // still let the shopper reach the confirmation page.
                            Utils::logCallbackEvent('callback_replay_skipped', [
                                'gateway' => $label,
                                'source' => 'redirect',
                                'order_id' => (int) $order->id,
                                'transaction_id' => $callbackTransactionId,
                                'outcome' => 'PAID',
                                'claim' => $claimResult,
                            ]);
                        }
                    }

                    // Handle DECLINED status - update order status and add transaction history
                    if (strtoupper($status) === 'DECLINED') {
                        // Log current order state for debugging
                        \PrestaShopLogger::addLog(
                            $label . ' DECLINED - Current order state: ' . $order->getCurrentState() .
                            ' - Order ID: ' . $order->id,
                            1,
                            null,
                            'GlobalPayments'
                        );

                        // Apply the cancellation outcome only once per transaction, even
                        // when both the redirect and webhook report the same decline.
                        $declineLog = new ApmCallbackLog();
                        $claimResult = $declineLog->claim($callbackTransactionId, 'CANCELLED', (int) $order->id);
                        if ($claimResult === ApmCallbackLog::CLAIM_OWNED) {
                            $order = self::reloadOrderForCallback($order);

                            // Only cancel an order that has never been paid (by current
                            // state or history): a paid order that has since advanced
                            // (e.g. shipped/delivered) no longer matches a paid state.
                            if (!self::orderHasBeenPaid($order)
                                && $order->getCurrentState() != \Configuration::get('PS_OS_CANCELED')) {
                                $order->setCurrentState(\Configuration::get('PS_OS_CANCELED'));
                                \PrestaShopLogger::addLog(
                                    $label . ' payment declined - Order status updated to Cancelled - Order ID: ' . $order->id,
                                    1,
                                    null,
                                    'GlobalPayments'
                                );
                            }

                            // Get transaction ID from order payments
                            $transactionId = null;
                            $orderPayments = \OrderPayment::getByOrderReference($order->reference);
                            if (!empty($orderPayments)) {
                                $transactionId = $orderPayments[0]->transaction_id;
                            }

                            // Add transaction history for DECLINED status
                            $historyOk = true;
                            if ($transactionId) {
                                try {
                                    $transactionHistory = new TransactionHistory();
                                    $currency = new \Currency($order->id_currency);

                                    $saved = $transactionHistory->saveTerminalResultIfMissing(
                                        $order->id,
                                        'CANCELLED',
                                        'decline/cancel',
                                        $order->total_paid_tax_incl,
                                        $currency->iso_code ?: 'PLN',
                                        $transactionId,
                                        0, // failure
                                        $label . ' Payment Declined'
                                    );
                                    $historyOk = ($saved !== false);
                                } catch (\Exception $e) {
                                    $historyOk = false;
                                    \PrestaShopLogger::addLog(
                                        'Error adding ' . $label . ' transaction history: ' . $e->getMessage() .
                                        ' - Order ID: ' . $order->id,
                                        3,
                                        null,
                                        'GlobalPayments'
                                    );
                                }
                            }

                            if ($historyOk) {
                                $declineLog->markCompleted($callbackTransactionId, 'CANCELLED');

                                Utils::logCallbackEvent('callback_outcome_applied', [
                                    'gateway' => $label,
                                    'source' => 'redirect',
                                    'order_id' => (int) $order->id,
                                    'transaction_id' => $callbackTransactionId,
                                    'outcome' => 'CANCELLED',
                                    'order_state' => (int) $order->getCurrentState(),
                                ]);
                            } else {
                                \PrestaShopLogger::addLog(
                                    $label . ' redirect: decline history not persisted for order ' . $order->id
                                    . '; claim left open for retry.',
                                    2,
                                    null,
                                    'GlobalPayments'
                                );
                            }
                        } else {
                            Utils::logCallbackEvent('callback_replay_skipped', [
                                'gateway' => $label,
                                'source' => 'redirect',
                                'order_id' => (int) $order->id,
                                'transaction_id' => $callbackTransactionId,
                                'outcome' => 'CANCELLED',
                                'claim' => $claimResult,
                            ]);
                        }

                        // For DECLINED status, redirect to cart page without clearing cart
                        \PrestaShopLogger::addLog(
                            $label . ' payment declined (order cancelled, transaction history updated, user redirected to cart) - '
                            . 'Order ID: ' . $order->id
                            . (isset($transactionId) ? ', Transaction ID: ' . $transactionId : ''),
                            2,
                            null,
                            'GlobalPayments'
                        );
                        $checkoutHelper->redirectToCartPage();
                        exit; // Ensure clean exit after redirect
                    }

                    // For CAPTURED and PENDING status, use CheckoutHelper for proper cart clearing and redirection
                    $context = \Context::getContext();
                    $currentCart = $context->cart;

                    // Create CheckoutHelper with current cart context
                    $checkoutHelper = new CheckoutHelper($module, $currentCart);

                    // Clear the cart using CheckoutHelper's built-in method
                    $checkoutHelper->clearCart();

                    // Redirect to success page
                    $checkoutHelper->redirectToSuccessPage($order->id);
                    exit; // Ensure clean exit after redirect
                }
            }

            Utils::logCallbackEvent('callback_order_not_found', [
                'gateway' => $label,
                'source' => 'redirect',
                'order_id' => $orderId,
                'transaction_id' => $callbackTransactionId,
                'status' => $status,
            ], 2);

            // Fallback redirect using PrestaShop's built-in method
            $checkoutHelper->redirectToCartPage();
            exit; // Ensure clean exit after redirect
        }
    }

    /**
     * Static entry point for redirect handling - can be called directly or via controller.
     *
     * @param array $params Optional parameters (order_id, status, etc.)
     */
    public static function handleRedirectRequest($params = [])
    {
        Utils::validateSignature();

        // Merge with request data if params not provided
        if (empty($params)) {
            $params = Utils::getSignedRequestData();
        }

        $orderId = self::extractOrderIdFromSignedReference($params);
        $status = (string) Utils::getSignedString($params, 'status');

        \PrestaShopLogger::addLog(
            sprintf('%s redirect request: order_id=%d, status=%s', static::getLogLabel(), $orderId, $status),
            1,
            null,
            'GlobalPayments'
        );

        return static::handleRedirect();
    }

    /**
     * Static entry point for webhook handling - can be called directly or via controller.
     *
     * @param array $params Optional parameters
     */
    public static function handleWebhookRequest($params = [])
    {
        Utils::validateSignature();

        // Log incoming webhook
        \PrestaShopLogger::addLog(static::getLogLabel() . ' webhook request received', 1, null, 'GlobalPayments');

        return static::handleStatusNotification();
    }

    /**
     * Extract the gateway transaction id from signed callback data.
     *
     * @param array $data
     * @return null|string
     */
    protected static function extractTransactionId(array $data): ?string
    {
        // Callback structure: {"id": "TRN_sZGlrL8M7fJy0YlouMFTnqiubJmpsS_hop_Order_28", ...}
        return Utils::getSignedString($data, 'id');
    }

    /**
     * Extract payment status from signed callback.
     *
     * @param array $data
     * @return string
     */
    protected static function extractPaymentStatus(array $data): string
    {
        $status = Utils::getSignedString($data, 'status');

        return $status === null ? 'UNKNOWN' : $status;
    }

    /**
     * Extract reference from signed callback data .
     *
     * @param array $data
     * @return null|string
     */
    protected static function extractReference(array $data): ?string
    {
        // Your callback structure: {"reference": "202412191212769", ...}
        return Utils::getSignedString($data, 'reference');
    }

    /**
     * Resolve the order id from the signed `reference` set at sale time
     * (`PrestaShop_Order_<id>`). Returns 0 if absent or malformed.
     *
     * @param array $signed
     * @return int
     */
    protected static function extractOrderIdFromSignedReference(array $signed): int
    {
        $reference = (string) Utils::getSignedString($signed, 'reference');
        if (preg_match('/^PrestaShop_Order_(\d+)$/', $reference, $matches)) {
            return (int) $matches[1];
        }

        return 0;
    }

    /**
     * Extract order ID from reference field
     *
     * @param string $reference
     * @return null|int
     */
    protected static function extractOrderIdFromReference(string $reference): ?int
    {
        // Your callback has reference: "202412191212769"
        // This might be the order ID directly, or we need to map it
        if (is_numeric($reference)) {
            return (int)$reference;
        }

        // Try to extract numeric part if it contains other text
        if (preg_match('/(\d+)/', $reference, $matches)) {
            return (int)$matches[1];
        }

        return null;
    }

    /**
     * Extract order ID from platform order_id field
     *
     * @param string $platformOrderId
     * @return null|int
     */
    protected static function extractOrderIdFromPlatform(string $platformOrderId): ?int
    {
        // Your callback has platforms[0].order_id: "TRN_sZGlrL8M7fJy0YlouMFTnqiubJmpsS_hop_Order_28"
        // Look for pattern like "_Order_28" or "Order_28"
        if (preg_match('/_Order_(\d+)$/', $platformOrderId, $matches)) {
            return (int)$matches[1];
        }

        // Fallback: look for any number at the end
        if (preg_match('/(\d+)$/', $platformOrderId, $matches)) {
            return (int)$matches[1];
        }

        return null;
    }

    /**
     * A callback may only mutate an order when it carries a non-empty transaction id
     * that matches the transaction id stored on that order at sale time
     * (OrderPayment::transaction_id).
     *
     * @param \Order $order
     * @param string $callbackTransactionId
     * @return bool
     */
    protected static function callbackMatchesOrder(\Order $order, $callbackTransactionId): bool
    {
        if (!is_string($callbackTransactionId) || $callbackTransactionId === '') {
            return false;
        }

        foreach (\OrderPayment::getByOrderReference($order->reference) as $payment) {
            if (
                is_string($payment->transaction_id) && $payment->transaction_id !== ''
                && hash_equals($payment->transaction_id, $callbackTransactionId)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the order has ever reached a paid state, determined from its current
     * state or its state history.
     *
     * This must not rely on the replay ledger: orders paid before the ledger
     * existed (or otherwise without a completed PAID claim) still need protection
     * from replayed CAPTURED callbacks that would reset an already-paid, possibly
     * shipped/delivered order back to a paid state.
     *
     * @param \Order $order
     * @return bool
     */
    protected static function orderHasBeenPaid(\Order $order): bool
    {
        $paidStates = array(
            \Configuration::get('PS_OS_PAYMENT'),
            \Configuration::get('PS_OS_WS_PAYMENT')
        );

        if (in_array($order->getCurrentState(), $paidStates)) {
            return true;
        }

        foreach ($order->getHistory($order->id_lang) as $entry) {
            if (in_array($entry['id_order_state'], $paidStates)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reload an order after acquiring its transaction-wide callback lock so state
     * checks account for mutations made by a preceding callback.
     *
     * @param \Order $order
     * @return \Order
     *
     * @throws \PrestaShopException
     */
    protected static function reloadOrderForCallback(\Order $order): \Order
    {
        $freshOrder = new \Order((int) $order->id);
        if (!\Validate::isLoadedObject($freshOrder)) {
            throw new \PrestaShopException(
                'Unable to reload order ' . $order->id . ' while processing payment callback.'
            );
        }

        return $freshOrder;
    }

    /**
     * Collapse a gateway payment status into a canonical terminal outcome used as
     * the single-use idempotency key. Non-terminal statuses (e.g. PENDING) return
     * a value that is never recorded.
     *
     * @param string $status
     * @return string
     */
    protected static function canonicalCallbackOutcome(string $status): string
    {
        switch (strtoupper((string) $status)) {
            case 'CAPTURED':
            case 'COMPLETED':
                return 'PAID';
            case 'DECLINED':
            case 'FAILED':
            case 'CANCELLED':
                return 'CANCELLED';
            default:
                return 'PENDING';
        }
    }

    /**
     * Update order status based on payment notification.
     *
     * @param Order  $order
     * @param string $paymentStatus
     * @param string $transactionId
     * @param array  $callbackData
     *
     * @return void
     */
    protected static function updateOrderStatusFromNotification(
        Order $order,
        $paymentStatus,
        $transactionId,
        $callbackData
    ): void {
        $label = static::getLogLabel();

        // Only mutate the order when the callback transaction id matches the one stored on this order.
        if (!self::callbackMatchesOrder($order, (string) $transactionId)) {
            \PrestaShopLogger::addLog(
                $label . ' notification: transaction id does not match order ' . $order->id . '; ignoring.',
                2,
                null,
                'GlobalPayments'
            );
            return;
        }

        // Replay/idempotency guard: a terminal outcome may be applied to an order
        // only once per transaction id. The claim is only promoted to "completed"
        // after the state transition succeeds (see markCompleted below), so a
        // mid-processing failure stays retryable instead of being dropped.
        $outcome = self::canonicalCallbackOutcome($paymentStatus);
        $isTerminalOutcome = in_array($outcome, array('PAID', 'CANCELLED'), true);
        $callbackLog = null;
        if ($isTerminalOutcome) {
            $callbackLog = new ApmCallbackLog();
            $claimResult = $callbackLog->claim((string) $transactionId, $outcome, (int) $order->id);

            if ($claimResult === ApmCallbackLog::CLAIM_DUPLICATE) {
                Utils::logCallbackEvent('callback_replay_skipped', [
                    'gateway' => $label,
                    'source' => 'status_notification',
                    'order_id' => (int) $order->id,
                    'transaction_id' => $transactionId,
                    'outcome' => $outcome,
                    'claim' => $claimResult,
                ], 2);
                return;
            }

            if ($claimResult === ApmCallbackLog::CLAIM_IN_PROGRESS) {
                // Another request currently owns this outcome. Surface a retryable
                // error so the gateway resends instead of us processing it twice.
                throw new \PrestaShopException(
                    $label . ' notification: ' . $outcome . ' for order ' . $order->id
                    . ' (transaction ' . $transactionId . ') is already being processed; retry later.'
                );
            }

            $order = self::reloadOrderForCallback($order);
        }

        $statusUpper = strtoupper($paymentStatus);

        \PrestaShopLogger::addLog(
            'Updating ' . $label . ' order status - Order ID: ' . $order->id . ', Status: ' . $statusUpper,
            1,
            null,
            'GlobalPayments'
        );

        // Create order note with callback details
        $callbackSummary = "Status: $paymentStatus, Transaction ID: $transactionId";
        if (isset($callbackData['amount'])) {
            $callbackSummary .= ", Amount: " . $callbackData['amount'];
        }

        // Tracks whether every required persistence write succeeded. The claim is
        // only completed when this stays true, so a failed write leaves the outcome
        // re-processable (the state transition is idempotent and will not be
        // reapplied on retry, but the missing history can still be repaired).
        $historyOk = true;

        switch ($statusUpper) {
            case 'CAPTURED':
            case 'COMPLETED':
                // Apply the state transition only if the order has never been paid
                // (by current state or history).
                if (!self::orderHasBeenPaid($order)) {
                    // Use PrestaShop's built-in logger
                    \PrestaShopLogger::addLog(
                        sprintf('%s payment completed via status notification. %s', $label, $callbackSummary),
                        1,
                        null,
                        'GlobalPayments'
                    );

                    // Update order state to paid
                    $order->setCurrentState(\Configuration::get('PS_OS_PAYMENT'));

                    \PrestaShopLogger::addLog(
                        $label . ' order marked as paid - Order ID: ' . $order->id,
                        1,
                        null,
                        'GlobalPayments'
                    );
                }

                // Record the charge history outside the state guard so a retry can
                // repair it even when the order is already paid.
                $historyOk = self::createTransactionHistory($order->id, $transactionId, $paymentStatus, $callbackData);
                break;

            case 'DECLINED':
            case 'FAILED':
            case 'CANCELLED':
                // Cancel only if the order is still pending.
                if (!self::orderHasBeenPaid($order) && in_array(
                    $order->getCurrentState(),
                    [
                        \Configuration::get('PS_OS_PREPARATION'),
                        \Configuration::get('PS_OS_BANKWIRE')
                    ]
                )) {
                    // Use PrestaShop's built-in logger
                    \PrestaShopLogger::addLog(
                        sprintf('%s payment failed/declined via status notification. %s', $label, $callbackSummary),
                        2,
                        null,
                        'GlobalPayments'
                    );

                    // Update order state to cancelled
                    $order->setCurrentState(\Configuration::get('PS_OS_CANCELED'));

                    \PrestaShopLogger::addLog(
                        $label . ' order marked as cancelled - Order ID: ' . $order->id,
                        2,
                        null,
                        'GlobalPayments'
                    );
                }

                // Record the history outside the state guard so a retry can repair it
                // even when the order is already cancelled.
                $historyOk = self::createTransactionHistory($order->id, $transactionId, $paymentStatus, $callbackData);
                break;

            case 'PENDING':
                // Use PrestaShop's built-in logger
                \PrestaShopLogger::addLog(
                    sprintf('%s payment is pending. %s', $label, $callbackSummary),
                    1,
                    null,
                    'GlobalPayments'
                );

                // Create transaction history entry for pending status
                $historyOk = self::createTransactionHistory($order->id, $transactionId, $paymentStatus, $callbackData);

                \PrestaShopLogger::addLog(
                    $label . ' order pending - Order ID: ' . $order->id,
                    1,
                    null,
                    'GlobalPayments'
                );
                break;
        }

        if (!$historyOk) {
            // A required persistence write failed. Surface a retryable error so the
            // gateway resends, and leave any claim un-completed so the retry can
            // repair the missing history without reapplying the state transition.
            throw new \PrestaShopException(
                $label . ' notification: failed to persist transaction history for order ' . $order->id
                . ' (transaction ' . $transactionId . '); retry later.'
            );
        }

        // All required writes succeeded: promote the claim so later replays of this
        // terminal outcome are rejected as duplicates.
        if ($callbackLog !== null) {
            $callbackLog->markCompleted((string) $transactionId, $outcome);

            Utils::logCallbackEvent('callback_outcome_applied', [
                'gateway' => $label,
                'source' => 'status_notification',
                'order_id' => (int) $order->id,
                'transaction_id' => $transactionId,
                'outcome' => $outcome,
                'order_state' => (int) $order->getCurrentState(),
            ]);
        }
    }

    /**
     * Create a transaction history entry for status updates.
     *
     * @param int    $orderId
     * @param string $transactionId
     * @param string $paymentStatus
     * @param array  $callbackData
     *
     * @return bool Whether the history row was persisted.
     */
    protected static function createTransactionHistory($orderId, $transactionId, $paymentStatus, $callbackData): bool
    {
        $label = static::getLogLabel();

        try {
            $transactionHistory = new TransactionHistory();

            // Determine amount and currency from callback data
            $amount = isset($callbackData['amount']) ? floatval($callbackData['amount']) : 0.0;
            $currency = isset($callbackData['currency']) ? $callbackData['currency'] : 'PLN';

            // Map status to transaction action
            $action = 'initiate payment'; // Default action
            $success = 0; // Default to failure

            switch (strtoupper($paymentStatus)) {
                case 'CAPTURED':
                case 'COMPLETED':
                    $action = 'charge';
                    $success = 1;
                    break;
                case 'DECLINED':
                case 'FAILED':
                    $action = 'decline/cancel';
                    $success = 0;
                    break;
                case 'CANCELLED':
                    $action = 'customer cancel';
                    $success = 0;
                    break;
                case 'PENDING':
                    $action = 'initiate payment';
                    $success = 0;
                    break;
            }

            // Create a result message with callback details
            $resultMessage = sprintf(
                '%s Status Update: %s (Transaction ID: %s)',
                $label,
                $paymentStatus,
                $transactionId
            );

            // Terminal rows are keyed by order, transaction, and canonical outcome,
            // so retries do not duplicate them and can still repair missing history.
            $outcome = self::canonicalCallbackOutcome($paymentStatus);
            if (in_array($outcome, ['PAID', 'CANCELLED'], true)) {
                $saved = $transactionHistory->saveTerminalResultIfMissing(
                    $orderId,
                    $outcome,
                    $action,
                    $amount,
                    $currency,
                    $transactionId,
                    $success,
                    $resultMessage
                );
            } else {
                $saved = $transactionHistory->saveResult(
                    $orderId,
                    $action,
                    $amount,
                    $currency,
                    $transactionId,
                    $success,
                    $resultMessage
                );
            }

            if ($saved === false) {
                \PrestaShopLogger::addLog(
                    'Error creating ' . $label . ' transaction history: database write failed - Order ID: ' . $orderId,
                    3,
                    null,
                    'GlobalPayments'
                );

                return false;
            }

            \PrestaShopLogger::addLog(
                $label . ' transaction history created - Order ID: ' . $orderId .
                ', Transaction ID: ' . $transactionId . ', Status: ' . $paymentStatus,
                1,
                null,
                'GlobalPayments'
            );

            return true;
        } catch (\Exception $e) {
            \PrestaShopLogger::addLog(
                'Error creating ' . $label . ' transaction history: ' . $e->getMessage() . ' - Order ID: ' . $orderId,
                3,
                null,
                'GlobalPayments'
            );

            return false;
        }
    }
}
