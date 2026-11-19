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
 * @copyright Since 2025 GlobalPayments
 * @license   LICENSE
 */

namespace GlobalPayments\PaymentGatewayProvider\Requests\HostedPaymentPages;

use GlobalPayments\Api\Builders\HPPBuilder;
use GlobalPayments\Api\Entities\Address;
use GlobalPayments\Api\Entities\Customer;
use GlobalPayments\Api\Entities\InstallmentData;
use GlobalPayments\Api\Entities\InstallmentTerms;
use GlobalPayments\Api\Entities\Enums\CaptureMode;
use GlobalPayments\Api\Entities\Enums\CashpressoPaymentPlan;
use GlobalPayments\Api\Entities\Enums\CashpressoShippingMethod;
use GlobalPayments\Api\Entities\Enums\ChallengeRequestIndicator;
use GlobalPayments\Api\Entities\Enums\Channel;
use GlobalPayments\Api\Entities\Enums\ExemptStatus;
use GlobalPayments\Api\Entities\Enums\InstallmentsFundingMode;
use GlobalPayments\Api\Entities\Enums\HPPAllowedPaymentMethods;
use GlobalPayments\Api\Entities\Enums\PaymentMethodUsageMode;
use GlobalPayments\Api\Entities\Enums\PhoneNumberType;
use GlobalPayments\Api\Entities\PayerDetails;
use GlobalPayments\Api\Entities\PhoneNumber;
use GlobalPayments\Api\Utils\CountryUtils;
use GlobalPayments\Api\Utils\StringUtils;
use GlobalPayments\PaymentGatewayProvider\Platform\Helper\CustomerHelper;
use GlobalPayments\PaymentGatewayProvider\Requests\AbstractRequest;
use GlobalPayments\PaymentGatewayProvider\Requests\RequestArg;
use GlobalPayments\PaymentGatewayProvider\Requests\TransactionType;

if (!defined('_PS_VERSION_')) {
    exit;
}

class InitiatePaymentRequest extends AbstractRequest
{
    /**
     * Get transaction type
     *
     * @return string Transaction type constant
     */
    public function getTransactionType(): string
    {
        return TransactionType::HPP_TRANSACTION;
    }

    /**
     * Execute HPP initiate payment request
     *
     * @return \GlobalPayments\Api\Entities\Transaction Transaction with redirect URL
     * @throws \Exception If required data is missing or invalid
     */
    public function doRequest(): \GlobalPayments\Api\Entities\Transaction
    {

        $providerData = $this->getArgument(RequestArg::ASYNC_PAYMENT_DATA);

        // Validate provider data
        if (empty($providerData) || !is_array($providerData)) {
            $this->logError('HPP provider data is missing or invalid');
            throw new \Exception('HPP provider data is missing or invalid');
        }

        // Get required data from arguments
        $orderId = $this->getArgument(RequestArg::ORDER_ID);
        $cartId = $this->getArgument(RequestArg::CART_ID);
        $amount = $this->getArgument(RequestArg::AMOUNT);
        $currency = $this->getArgument(RequestArg::CURRENCY);

        $dcc = $this->getArgument(RequestArg::DCC);
        $billingAddress = $this->getArgument(RequestArg::BILLING_ADDRESS);
        $shippingAddress = $this->getArgument(RequestArg::SHIPPING_ADDRESS);

        // Validate and get URLs with fallbacks
        $context = \Context::getContext();

        $returnUrl = $context->link->getModuleLink('globalpayments', 'hppReturn', [], true);
        $statusUrl = $context->link->getModuleLink('globalpayments', 'hppStatus', [], true);
        $cancelUrl = $context->link->getPageLink('order', true);

        //Convert accesnted Characters to plain text equivalents, to prevent invaild URL error
        
        if (!mb_check_encoding($returnUrl, 'ASCII')) {
            $returnUrl = $context->link->getModuleLink('globalpayments', 'hppReturn',
             $this->getSanitizedNotificationUrl($returnUrl), true);
        }

        if (!mb_check_encoding($statusUrl, 'ASCII')) {
            $statusUrl = $context->link->getModuleLink('globalpayments', 'hppStatus',
             $this->getSanitizedNotificationUrl($statusUrl), true);
        }

        if (!mb_check_encoding($cancelUrl, 'ASCII')) {
            $cancelUrl = $this->getSanitizedNotificationUrl($cancelUrl);
        }

        // Ensure URLs are valid
        if (empty($returnUrl) || empty($statusUrl) || empty($cancelUrl)) {
            $this->logError('HPP URLs are missing', [
                'return_url' => $returnUrl,
                'status_url' => $statusUrl,
                'cancel_url' => $cancelUrl
            ]);
            throw new \Exception('HPP return and status URLs are required');
        }

        // Get customer data
        $customerHelper = new CustomerHelper();
        $customerData = $customerHelper->getCustomerDataByCartId($cartId);

        // Get store country code
        $storeCountryCode = $billingAddress['countryCode'] ?? 'US';

        // Create reference text
        $shopName = \Configuration::get('PS_SHOP_NAME') ?: 'PrestaShop Store';
        $refText = $this->limitRefText($shopName . ' Order #' . $orderId);

        // Create payer details
        $payer = $this->createPayerDetails($customerData, $billingAddress, $shippingAddress);

        // Build HPP payment methods array
        $hppPaymentMethods = [HPPAllowedPaymentMethods::CARD];

        // Create HPP builder
        $hppBuilder = HPPBuilder::create()
            ->withName($refText)
            ->withDescription('Payment for Order #' . $orderId)
            ->withReference($refText)
            ->withAmount(StringUtils::toNumeric($amount, $currency))
            ->withPayer($payer)
            ->withCurrency($currency)
            ->withOrderReference($refText)
            ->withNotifications(
                $returnUrl,
                $statusUrl,
                $cancelUrl
            )
            ->withBillingAddress($payer->billingAddress)
            ->withShippingAddress($payer->shippingAddress)
            ->withAddressMatchIndicator($payer->billingAddress == $payer->shippingAddress)
            ->withAuthentication(
                ChallengeRequestIndicator::CHALLENGE_PREFERRED,
                ExemptStatus::LOW_VALUE,
                true
            );

        // Add shipping phone if available, allways check for null on this property
        if (property_exists($payer, 'shippingPhone') && $payer->shippingPhone !== null && $payer->shippingPhone !== '') {
            $hppBuilder->withShippingPhone($payer->shippingPhone);
        }

        // Add digital wallets if enabled
        $enabledWallets = $this->getDigitalWallets();
        if (!empty($enabledWallets)) {
            $hppBuilder->withDigitalWallets($enabledWallets);
        }

        if ($this->isHPPInstallmentsEligible()) {
            $fundingMode = InstallmentsFundingMode::ANY;
            $maxMonths   = 32;
            $threshold   = null;

            // Funding mode
            $planType = \Configuration::get('globalpayments_ucp_hppInstallmentsFundingMode') ?? null;

            if ( !empty( $planType ) && $planType !== 'any' ) {
                $planType =  strtoupper( $planType );
                $InstallmentsFundingModeReflection = new \ReflectionClass( InstallmentsFundingMode::class );
                $InstallmentsFundingModeConsts = $InstallmentsFundingModeReflection->getConstants();
                
                if ( isset( $InstallmentsFundingModeConsts[$planType] ) ) {
                    $fundingMode = $InstallmentsFundingModeConsts[$planType];
                } else {
                    $fundingMode = InstallmentsFundingMode::ANY;
                }
            }
            
            // Max months (only relevant for merchant funded)
            if (
                $fundingMode === InstallmentsFundingMode::MERCHANT_FUNDED &&
                !empty( \Configuration::get('globalpayments_ucp_installmentsMaxMonths') ) ) {
                $months = ( int ) \Configuration::get('globalpayments_ucp_installmentsMaxMonths');

                if ( $months > 0 ) {
                    $maxMonths = $months;
                }
            }

            // Threshold
            $rawThreshold = \Configuration::get('globalpayments_ucp_hppInstallmentsMaxValue') ?? null;

            if ( $rawThreshold !== null && $rawThreshold !== '0' ) {
                $thresholdValue = ( int ) $rawThreshold;
                if ( $thresholdValue > 0 && strlen( ( string ) $rawThreshold) < 16 ) {
                    $threshold = $thresholdValue;
                }
            }

		 	$hppBuilder->withInstallments( $fundingMode, $maxMonths, $threshold );
        }
       
        // Add alternative payment methods
        // Pass billing country and currency for eligibility checks (e.g., eRaty requires PL + PLN)
        $billingCountryCode = $billingAddress['countryCode'] ?? null;
        $enabledAlternativePayments = $this->getAlternativePaymentMethods($billingCountryCode, $currency);
        if (!empty($enabledAlternativePayments)) {
            $hppPaymentMethods = array_merge($hppPaymentMethods, $enabledAlternativePayments);

            // CASHPRESSO requires order.shipping_method in HPP payload.
            if (in_array(HPPAllowedPaymentMethods::CASHPRESSO, $enabledAlternativePayments, true)) {
                $hppBuilder->withCashpressoPaymentPlans([
                    CashpressoPaymentPlan::PAY_30_DAYS,
                    CashpressoPaymentPlan::PAY_IN_3_INSTALLMENTS,
                ]);
                $hppBuilder->withOrderShippingMethod(CashpressoShippingMethod::DELIVERY);
                $cashpressoShippingDate = (new \DateTimeImmutable('tomorrow', new \DateTimeZone('UTC')))
                    ->format('Y-m-d');
                $hppBuilder->withOrderShippingDate($cashpressoShippingDate);

                $cashpressoOrderItems = $this->buildCashpressoOrderItems($cartId, $currency);
                if (!empty($cashpressoOrderItems)) {
                    $hppBuilder->withOrderItems($cashpressoOrderItems);
                }
            }
        }

        // Determine capture mode based on payment action setting from admin config
        $paymentAction = \Configuration::get('globalpayments_ucp_paymentAction');
        $captureMode = ($paymentAction === TransactionType::AUTHORIZE)
            ? CaptureMode::LATER
            : CaptureMode::AUTO;

        // Configure transaction settings
        $hppBuilder->withTransactionConfig(
            Channel::CardNotPresent,
            $storeCountryCode,
            $captureMode,
            $hppPaymentMethods,
            PaymentMethodUsageMode::SINGLE
        );

        $hppBuilder->withCurrencyConversionMode(((int) ($dcc ?? 0)) === 1);
        $transaction = $hppBuilder->execute();

        return $transaction;
    }

    /**
     * Create payer details from customer data and addresses
     *
     * @param object $customerData Customer data
     * @param array $billingAddress Billing address
     * @param array $shippingAddress Shipping address
     * @return PayerDetails Payer details with addresses and contact info
     */
    protected function createPayerDetails(
        object $customerData,
        array $billingAddress,
        array $shippingAddress
    ): PayerDetails {

        $payer = new PayerDetails();
        $payer->firstName = $customerData->firstName ?? '';
        $payer->lastName = $customerData->lastName ?? '';
        $payer->email = $customerData->email ?? '';
        $payer->status = 'NEW';
        //This dictates the external HPP page language
        $payer->language = strtoupper(\Context::getContext()->language->iso_code) ?? 'EN';

        // Get country info for phone number
        $payerCountryInfo = CountryUtils::getCountryInfo($billingAddress['countryCode'] ?? 'US');

        // Set mobile phone if available
        $billingPhone = $billingAddress['phone'] ?? '';
        $shippingPhone = $shippingAddress['phone'] ?? '';

        if (!empty($billingPhone) || !empty($shippingPhone)) {
            $phoneNumber = !empty($billingPhone) ? $billingPhone : $shippingPhone;
            $phoneNumber = $this->stripPhoneNumberAreaCode($phoneNumber, $payerCountryInfo['phoneCode'][0]);
            $payer->mobilePhone = new PhoneNumber(
                $payerCountryInfo['phoneCode'][0],
                $phoneNumber,
                PhoneNumberType::MOBILE
            );
        }

        // Set billing address
        $billingAddr = new Address();
        $billingAddr->streetAddress1 = $billingAddress['streetAddress1'] ?? '';
        $billingAddr->streetAddress2 = $billingAddress['streetAddress2'] ?? '';
        $billingAddr->city = $billingAddress['city'] ?? '';
        // Only set the state if provided, cannot be an empty string
        if(isset($billingAddress['state']) &&
           !empty($billingAddress['state']) &&
           strlen($billingAddress['state']) < 4
           ){
             $billingAddr->state = $billingAddress['state'];
        }
        $billingAddr->postalCode = $billingAddress['postalCode'] ?? '';
        $billingAddr->countryCode = $billingAddress['countryCode'] ?? '';
        $billingAddr->country = $billingAddress['countryCode'] ?? '';

        $payer->billingAddress = $billingAddr;

        // Set shipping address
        if (!empty($shippingAddress) && isset($shippingAddress['streetAddress1'])) {
            $shippingAddr = new Address();
            $shippingAddr->streetAddress1 = $shippingAddress['streetAddress1'] ?? '';
            $shippingAddr->streetAddress2 = $shippingAddress['streetAddress2'] ?? '';
            $shippingAddr->city = $shippingAddress['city'] ?? '';

             // Only set the state if provided, cannot be an empty string
            if (isset($shippingAddress['state']) &&
                !empty($shippingAddress['state']) &&
                strlen($shippingAddress['state']) < 4
            ) {
                $shippingAddr->state = $shippingAddress['state'];
            }
            $shippingAddr->postalCode = $shippingAddress['postalCode'] ?? '';
            $shippingAddr->countryCode = $shippingAddress['countryCode'] ?? '';
            $shippingAddr->country = $shippingAddress['countryCode'] ?? '';
            $payer->shippingAddress = $shippingAddr;

            // Set shipping phone if available
            if (!empty($billingPhone) || !empty($shippingPhone)) {
                $phoneNumber = !empty($shippingPhone) ? $shippingPhone : $billingPhone;
                $phoneNumber = $this->stripPhoneNumberAreaCode($phoneNumber, $payerCountryInfo['phoneCode'][0]);
                $payer->shippingPhone = new PhoneNumber(
                    $payerCountryInfo['phoneCode'][0],
                    $phoneNumber,
                    PhoneNumberType::SHIPPING
                );
            }
        } else {
            $payer->shippingAddress = $billingAddr;
            if (!empty($billingPhone) || !empty($shippingPhone)) {
                $phoneNumber = !empty($billingPhone) ? $billingPhone : $shippingPhone;
                $phoneNumber = $this->stripPhoneNumberAreaCode($phoneNumber, $payerCountryInfo['phoneCode'][0]);

                $payer->shippingPhone = new PhoneNumber(
                    $payerCountryInfo['phoneCode'][0],
                    $phoneNumber,
                    PhoneNumberType::SHIPPING
                );
            }
        }

        return $payer;
    }

    /**
     * Get enabled digital wallets from configuration
     *
     * @return array Array of enabled wallet identifiers
     */
    protected function getDigitalWallets(): array
    {
        $enabledWallets = [];
        // Check configuration for enabled wallets
        if (\Configuration::get('globalpayments_ucp_hppEnableGooglePay')) {
            $enabledWallets[] = 'googlepay';
        }

        if (\Configuration::get('globalpayments_ucp_hppEnableApplePay')) {
            $enabledWallets[] = 'applepay';
        }

        if (\Configuration::get('globalpayments_ucp_hppEnableClickToPay')) {
            $enabledWallets[] = 'CLICK_TO_PAY';
        }

        return $enabledWallets;
    }

    /**
     * Get enabled alternative payment methods from configuration
     *
     * @param string|null $billingCountryCode The billing country code (ISO 2-letter)
     * @param string|null $currency The transaction currency code (ISO 3-letter)
     * @return array Array of enabled payment method constants
     */
    protected function getAlternativePaymentMethods(?string $billingCountryCode = null, ?string $currency = null): array
    {
        $enabledAlternativePayments = [];

        // Check configuration for enabled APMs
        if (\Configuration::get('globalpayments_ucp_hppEnableBlik')) {
            $enabledAlternativePayments[] = HPPAllowedPaymentMethods::BLIK;
        }

        if (\Configuration::get('globalpayments_ucp_hppEnableOpenBanking')) {
            $enabledAlternativePayments[] = HPPAllowedPaymentMethods::BANK_PAYMENT;
        }
        if (\Configuration::get('globalpayments_ucp_hppEnablePayu')) {
            $enabledAlternativePayments[] = HPPAllowedPaymentMethods::PAYU;
        }

        // eRaty is automatically enabled when eligibility conditions are met:
        // - Billing country must be Poland (PL)
        // - Transaction currency must be PLN
        // Availability is controlled at the gateway/account level, not via plugin configuration
        if ($this->isEratyEligible($billingCountryCode, $currency)) {
            $enabledAlternativePayments[] = HPPAllowedPaymentMethods::ERATY;
        }

        if ($this->isCashpressoEligible($billingCountryCode)) {
            $enabledAlternativePayments[] = HPPAllowedPaymentMethods::CASHPRESSO;
        }

        return $enabledAlternativePayments;
    }

    /**
     * Check if eRaty payment method is eligible based on billing country and currency
     *
     * eRaty is only available when:
     * - Billing country = Poland (PL)
     * - Transaction currency = PLN
     *
     * @param string|null $billingCountryCode The billing country code (ISO 2-letter)
     * @param string|null $currency The transaction currency code (ISO 3-letter)
     * @return bool True if eRaty is eligible for this transaction
     */
    protected function isEratyEligible(?string $billingCountryCode, ?string $currency): bool
    {
        if (empty($billingCountryCode) || empty($currency)) {
            return false;
        }

        $countryCode = strtoupper($billingCountryCode);
        $currencyCode = strtoupper($currency);

        return ($countryCode === 'PL' && $currencyCode === 'PLN');
    }

    protected function isCashpressoEligible(?string $billingCountryCode): bool
    {
        if (!\Configuration::get('globalpayments_ucp_hppEnableCashpresso')) {
            return false;
        }

        if (empty($billingCountryCode)) {
            return false;
        }

        $countryCode = strtoupper($billingCountryCode);

        return ($countryCode === 'DE');
    }

    /**
     * Sanitize notification URL by encoding special characters
     *
     * @return array Array of enabled payment method constants
     */
    function getSanitizedNotificationUrl($url) {
        // Ensure UTF-8 encoding
        $utf8Url = mb_convert_encoding($url, 'UTF-8', mb_detect_encoding($url));

        // Parse URL into components
        $parts = parse_url($utf8Url);

        $encodedUrl = '';

        // Scheme and host
        if (isset($parts['scheme'])) {
            $encodedUrl .= $parts['scheme'] . '://';
        }
        if (isset($parts['host'])) {
            $encodedUrl .= $parts['host'];
        }

        // Path
        if (isset($parts['path'])) {
            $segments = explode('/', $parts['path']);
            $segments = array_map('rawurlencode', $segments);
            $encodedUrl .= implode('/', $segments);
        }

        // Query
        if (isset($parts['query'])) {
            parse_str($parts['query'], $queryArray);
            $encodedQuery = http_build_query($queryArray, '', '&', PHP_QUERY_RFC3986);
            $encodedUrl .= '?' . $encodedQuery;
        }

        // Fragment
        if (isset($parts['fragment'])) {
            $encodedUrl .= '#' . rawurlencode($parts['fragment']);
        }

        return $encodedUrl;
    }

    /**
     * Strip area code prefix from phone number
     *
     * @return array Array of enabled payment method constants
     */
    function stripPhoneNumberAreaCode(string $phoneNumber, string $areaCodePrefix): string {
        if (empty($areaCodePrefix)) {
            return $phoneNumber;
        }

        $originalHasLeadingZero = preg_match('/^\s*\(?0/', $phoneNumber);
        $escapedPrefix = preg_quote($areaCodePrefix, '/');
        $pattern = '/^(?:\+|00)?' . $escapedPrefix . '[\s()-]*/';
        $cleaned = preg_replace($pattern, '', $phoneNumber);
        $cleaned = preg_replace('/[\s()-]/', '', $cleaned);

        if ($originalHasLeadingZero && !str_starts_with($cleaned, '0')) {
            $cleaned = '0' . $cleaned;
        }

        return $cleaned;
    }

    /**
     * Limits the payment referance text to 50 characters 
     * @param string Referance text
     * @return string Either the original text or the last 50 characters of 
     * the referance text
     */
    protected function limitRefText($refText): string
    {
        if (mb_strlen($refText) > 50) {
            //Return the last 50 characters of the text
            //This will retain the order ID
            return mb_substr($refText, -50);
        }

        return $refText;
    }

    /**
     * Build Cashpresso order items from cart products.
     *
     * @param int|string|null $cartId
     * @param string|null $currency
     * @return array
     */
    private function buildCashpressoOrderItems($cartId, ?string $currency): array
    {
        if (empty($cartId) || empty($currency)) {
            return [];
        }

        $cart = new \Cart((int) $cartId);
        if (!\Validate::isLoadedObject($cart)) {
            return [];
        }

        $products = $cart->getProducts();
        if (empty($products) || !is_array($products)) {
            return [];
        }

        $items = [];
        // Cashpresso accepts at most 10 item lines in the request payload.
        $cashpressoMaxItems = 10;
        foreach (array_slice($products, 0, $cashpressoMaxItems) as $product) {
            $label = trim((string) ($product['name'] ?? ''));
            $productCode = trim((string) ($product['reference'] ?? ''));
            $quantity = (int) ($product['cart_quantity'] ?? 1);

            $netUnitPrice = (float) ($product['price'] ?? $product['price_wt'] ?? 0);
            $unitTax = isset($product['price_wt'], $product['price'])
                ? max(0, (float) $product['price_wt'] - (float) $product['price'])
                : 0.0;

            $items[] = [
                'label' => $label !== '' ? $label : ('Product #' . (string) ($product['id_product'] ?? '')),
                'product_code' => $productCode !== '' ? $productCode : ('PS-' . (string) ($product['id_product'] ?? '')),
                'quantity' => (string) max(1, $quantity),
                'unit_amount' => StringUtils::toNumeric($netUnitPrice, $currency),
                'tax_amount' => StringUtils::toNumeric($unitTax, $currency),
            ];
        }

        return $items;
    }

    /**
     * Get list of required arguments
     *
     * @return array Array of required argument constants
     */
    public function getArgumentList(): array
    {
        return [
            RequestArg::ORDER_ID,
            RequestArg::CART_ID,
            RequestArg::AMOUNT,
            RequestArg::CURRENCY,
            RequestArg::BILLING_ADDRESS,
            RequestArg::SHIPPING_ADDRESS,
            RequestArg::ASYNC_PAYMENT_DATA,
        ];
    }

    /**
     * Log error message
     *
     * @param string $message Log message
     * @param array $context Additional context
     * @return void
     */
    private function logError(string $message, array $context = []): void
    {
        $this->log($message, \PrestaShopLogger::LOG_SEVERITY_LEVEL_ERROR, $context);
    }

    /**
     * Log message with context
     *
     * @param string $message Log message
     * @param int $severity Severity level
     * @param array $context Additional context
     * @return void
     */
    private function log(string $message, int $severity, array $context = []): void
    {
        $logMessage = sprintf('HPP InitiatePaymentRequest: %s', $message);

        if (!empty($context)) {
            $logMessage .= ' | ' . json_encode($context);
        }

        \PrestaShopLogger::addLog(
            $logMessage,
            $severity,
            null,
            'GlobalPayments'
        );
    }

    /**
     * Returns true if shop country and currency is either:
     * UK and GBP
     * or
     * Canada and CAD
     *
     * @return bool
    */
    private function isHPPInstallmentsEligible(): bool
    {
        $countryId = (int) \Configuration::get('PS_COUNTRY_DEFAULT');
        $currencyId = (int) \Configuration::get('PS_CURRENCY_DEFAULT');

        $country = new \Country($countryId);
        $currency = new \Currency($currencyId);

        $countryIso = strtoupper($country->iso_code);
        $currencyIso = strtoupper($currency->iso_code);

        return (
            ($countryIso === 'GB' && $currencyIso === 'GBP') ||
            ($countryIso === 'CA' && $currencyIso === 'CAD')
        );
    }
}
