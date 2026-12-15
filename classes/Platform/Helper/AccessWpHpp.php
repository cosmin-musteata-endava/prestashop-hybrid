<?php

namespace GlobalPayments\PaymentGatewayProvider\Platform\Helper;

use GlobalPayments\Api\Builders\AccessHppCreateTransactionBuilder;
use GlobalPayments\Api\Entities\Address;
use GlobalPayments\Api\Entities\Customer;
use GlobalPayments\Api\Entities\Exceptions\ArgumentException;
use GlobalPayments\Api\Entities\Exceptions\ApiException;
use GlobalPayments\Api\Entities\WpAccess\ResultUrls;
use GlobalPayments\Api\ServiceConfigs\Gateways\WpAccessConfig;
use GlobalPayments\Api\ServicesContainer;
use GlobalPayments\PaymentGatewayProvider\Gateways\AccessWpGateway;
use GlobalPayments\PaymentGatewayProvider\Requests\TransactionType;
use InvalidArgumentException;
use NumberFormatter;
use RuntimeException;

if (!defined('_PS_VERSION_')) {
    exit;
}

class AccessWpHpp
{
    public const CONFIG = 'prestashop-access-wp-hpp';

    /**
     * Configure and validate an HPP request without submitting it.
     *
     * @param array $data Validated server-side checkout and merchant data.
     * @param AccessWpGateway $gateway Gateway providing environment-specific credentials.
     * @param string $reference Initial transaction reference.
     * @param string $successUrl Success return URL.
     * @param string $failureUrl Return URL for failure, cancellation, error and expiry.
     * @param string $pendingUrl Pending return URL.
     *
     * @return AccessHppCreateTransactionBuilder Prepared request builder.
     * @throws InvalidArgumentException If amount, currency or optional phone is invalid.
     * @throws ArgumentException If an SDK request field is invalid.
     * @throws ApiException If SDK configuration fails.
     */
    public function prepare(array $data, AccessWpGateway $gateway, string $reference, string $successUrl, string $failureUrl, string $pendingUrl): AccessHppCreateTransactionBuilder
    {
        $paymentAction = $data['paymentAction'] ?? '';
        if (!in_array($paymentAction, [TransactionType::SALE, TransactionType::AUTHORIZE], true)) {
            throw new InvalidArgumentException('Invalid payment action configuration.');
        }

        $this->configureService($gateway);
        $customer = $this->createCustomer($data['customer'] ?? []);
        $urls = $this->createResultUrls($successUrl, $failureUrl, $pendingUrl);
        $currency = $data['currency'] ?? '';

        // Let the SDK map checkout details and merchant options to the HPP request.
        $builder = (new AccessHppCreateTransactionBuilder())
            ->withMerchantEntity($data['merchantEntity'] ?? '')
            ->withNarrativeLine1($data['merchantNarrative'] ?? '')
            ->withTransactionReference($reference)
            ->withCorrelationId($reference)
            ->withAmount($this->minorUnits($data['amount'] ?? null, $currency))
            ->withCurrency($currency)
            ->withCustomer($customer)
            ->withResultUrls($urls)
            ->withThreeDS((bool) ($data['enableThreeDSecure'] ?? true))
            ->withAutoSettlement($paymentAction === TransactionType::SALE);

        if (($data['billingAddress'] ?? null) !== null) {
            $builder->withBillingAddress($this->address($data['billingAddress']));
        }
        if (($data['shippingAddress'] ?? null) !== null) {
            $builder->withShippingAddress($this->address($data['shippingAddress']));
        }

        $this->addOptionalFields($builder, $data);
        $builder->validateHppRequest();

        return $builder;
    }

    /**
     * Configure the named SDK service for the selected merchant environment.
     *
     * @param AccessWpGateway $gateway Source of credentials and environment.
     *
     * @return void
     */
    private function configureService(AccessWpGateway $gateway): void
    {
        $settings = $gateway->getBackendGatewayOptions();
        $config = new WpAccessConfig();
        $config->username = $settings['username'] ?? '';
        $config->password = $settings['password'] ?? '';
        $config->environment = $settings['environment'] ?? '';
        $config->timeout = 30;
        ServicesContainer::configureService($config, self::CONFIG);
    }

    /**
     * Map checkout customer details to the SDK customer entity.
     *
     * @param array $data Customer name and email.
     *
     * @return Customer SDK customer.
     */
    private function createCustomer(array $data): Customer
    {
        $customer = new Customer();
        $customer->firstName = ($data['firstName'] ?? '') !== '' ? $data['firstName'] : null;
        $customer->lastName = ($data['lastName'] ?? '') !== '' ? $data['lastName'] : null;
        $customer->email = ($data['email'] ?? '') !== '' ? $data['email'] : null;

        return $customer;
    }

    /**
     * Map checkout correlation URLs to the SDK result URL fields.
     *
     * @param string $successUrl Success return URL.
     * @param string $failureUrl Return URL for unsuccessful outcomes.
     * @param string $pendingUrl Pending return URL.
     *
     * @return ResultUrls SDK return URL configuration.
     */
    private function createResultUrls(string $successUrl, string $failureUrl, string $pendingUrl): ResultUrls
    {
        $urls = new ResultUrls();
        $urls->successUrl = $successUrl;
        $urls->pendingUrl = $pendingUrl;

        // Failure, error, cancellation, and expiry share the same return correlation.
        foreach (['failureUrl', 'errorUrl', 'cancelUrl', 'expiryUrl'] as $name) {
            $urls->$name = $failureUrl;
        }

        return $urls;
    }

    /**
     * Add the optional merchant description and normalized billing phone.
     *
     * @param AccessHppCreateTransactionBuilder $builder Request being prepared.
     * @param array $data Checkout and merchant data.
     *
     * @return void
     * @throws InvalidArgumentException If the normalized billing phone is invalid.
     */
    private function addOptionalFields(AccessHppCreateTransactionBuilder $builder, array $data): void
    {
        $description = $data['merchantDescription'] ?? '';
        if (!empty($description)) {
            $builder->withDescription($description);
        }

        $phone = $data['billingAddress']['phone'] ?? '';
        if (!empty($phone)) {
            $phone = preg_replace('/[^0-9]/', '', $phone);
            if (!is_string($phone) || !preg_match('/^[0-9]{4,20}$/D', $phone)) {
                throw new InvalidArgumentException('Invalid billing phone number.');
            }
            $builder->withCustomerPhoneNumber($phone);
        }
    }

    /**
     * Convert a positive checkout amount to the currency's minor units.
     *
     * @param mixed $amount Checkout amount.
     * @param string $currency Three-letter currency code.
     *
     * @return int Positive amount in minor units.
     * @throws InvalidArgumentException If the amount or currency is invalid or unsupported.
     */
    public function minorUnits($amount, string $currency): int
    {
        if (
            !preg_match('/^[A-Z]{3}$/D', $currency) || !is_numeric($amount)
            || !is_finite((float) $amount) || (float) $amount <= 0
        ) {
            throw new InvalidArgumentException('Invalid amount or currency.');
        }
        $formatter = new NumberFormatter('en', NumberFormatter::CURRENCY);
        if (!$formatter->setTextAttribute(NumberFormatter::CURRENCY_CODE, $currency)) {
            throw new InvalidArgumentException('Invalid currency.');
        }
        $digits = $formatter->getAttribute(NumberFormatter::FRACTION_DIGITS);
        if (!is_int($digits) || $digits < 0 || $digits > 4) {
            throw new InvalidArgumentException('Unsupported currency precision.');
        }
        $integer = ltrim(str_replace('.', '', number_format((float) $amount, $digits, '.', '')), '0');
        $max = (string) PHP_INT_MAX;
        if (!$this->fitsPositiveInteger($integer, $max)) {
            throw new InvalidArgumentException('Invalid amount.');
        }
        return (int) $integer;
    }

    /**
     * Validate the hosted destination returned by the SDK.
     *
     * @param mixed $url Provider response URL.
     *
     * @return string Validated HTTPS URL.
     * @throws RuntimeException If the URL is missing or unsafe.
     */
    public function redirectUrl($url): string
    {
        if (!is_string($url) || !filter_var($url, FILTER_VALIDATE_URL) || preg_match('/[\x00-\x20\x7f]/', $url)) {
            throw new RuntimeException('Invalid hosted payment URL.');
        }
        $parts = parse_url($url);
        if (!$this->isSecureRedirectDestination($parts)) {
            throw new RuntimeException('Invalid hosted payment URL.');
        }
        return $url;
    }

    /**
     * Check that a nonzero digit string fits the platform integer limit.
     *
     * @param string $integer Minor-unit digits without leading zeroes.
     * @param string $max Maximum integer represented as digits.
     *
     * @return bool Whether the value fits.
     */
    private function fitsPositiveInteger(string $integer, string $max): bool
    {
        return $integer !== '' && strlen($integer) <= strlen($max)
            && (strlen($integer) !== strlen($max) || strcmp($integer, $max) <= 0);
    }

    /**
     * Check that parsed URL parts describe an HTTPS destination without credentials.
     *
     * @param array|false $parts Result of parsing the URL.
     *
     * @return bool Whether the destination is allowed.
     */
    private function isSecureRedirectDestination($parts): bool
    {
        return $parts && strtolower($parts['scheme'] ?? '') === 'https' && !empty($parts['host'])
            && !isset($parts['user']) && !isset($parts['pass'])
            && (!isset($parts['port']) || $parts['port'] === 443);
    }

    /**
     * Map checkout address fields to an SDK address.
     *
     * @param array $source Address fields.
     *
     * @return Address SDK address.
     */
    private function address(array $source): Address
    {
        $address = new Address();
        foreach (['streetAddress1', 'streetAddress2', 'city', 'postalCode', 'countryCode'] as $field) {
            $value = $source[$field] ?? '';
            $address->$field = $value !== '' ? $value : null;
        }
        $state = $source['state'] ?? '';
        $address->state = !empty($state) ? $state : null;
        return $address;
    }
}
