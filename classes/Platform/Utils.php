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

namespace GlobalPayments\PaymentGatewayProvider\Platform;

use GlobalPayments\Api\Entities\Enums\ShaHashType;
use GlobalPayments\Api\Entities\Enums\TransactionStatus;
use GlobalPayments\PaymentGatewayProvider\Gateways\GpApiGateway;
use LogicException;
use PrestaShopBundle\Translation\TranslatorComponent as Translator;

if (!defined('_PS_VERSION_')) {
    exit;
}

class Utils
{
    /**
     * @var Translator
     */
    protected $translator;

    /**
     * Utils constructor.
     */
    public function __construct()
    {
        $this->translator = \Context::getContext()->getTranslator();
    }

    /**
     * Get the text for the card storage page.
     *
     * @return string
     */
    public function getCardStorageText()
    {
        return $this->translator->trans('My Cards - Global Payments', [], 'Modules.Globalpayments.Shop');
    }

    /**
     * Get the currency iso code by currency id.
     *
     * @param int $currencyId
     *
     * @return string
     */
    public function getCurrencyIsoCode($currencyId)
    {
        return (new \Currency($currencyId))->iso_code;
    }

    /**
     * Get the currently used globalpayments.js version
     *
     * @return string
     */
    public static function getJsLibVersion()
    {
        return '5.0.1';
    }

    /**
     * Get translator.
     *
     * @return Translator|null
     */
    public function getTranslator()
    {
        return $this->translator;
    }

    /**
     * Format number to 2 decimal places.
     *
     * @param float $number
     *
     * @return string
     */
    public function formatNumberToTwoDecimalPlaces($number)
    {
        return number_format($number, 2, '.', '');
    }

    /**
     * Converts API response code to user friendly message.
     *
     * @param string $responseCode
     *
     * @return string
     */
    public function mapResponseCodeToFriendlyMessage($responseCode = '')
    {
        switch ($responseCode) {
            case TransactionStatus::DECLINED:
            case 'FAILED':
                return $this->translator->trans(
                    'Your payment was unsuccessful. Please try again or use a different payment method.',
                    [],
                    'Modules.Globalpayments.Shop'
                );
            default:
                return $this->translator->trans(
                    'An error occurred while processing the payment. Please try again or use a different payment method.',
                    [],
                    'Modules.Globalpayments.Shop'
                );
        }
    }

    /**
     * Sanitize string.
     *
     * @param string $string
     *
     * @return string
     */
    public function sanitizeString($string)
    {
        $string = \Tools::replaceAccentedChars($string);

        return preg_replace('/[^a-zA-Z-_.]/', '', $string);
    }

    /**
     * Validate that the request carries a genuine gateway signature.
     *
     * The X-GP-Signature is computed by the gateway over the exact bytes it sent,
     * minus the signature parameter itself (confirmed against live GP-API APM
     * callbacks). Verification MUST reproduce that scope precisely, and the scope
     * is chosen by the HTTP method so GET and POST bodies stay strictly isolated:
     *   - GET  (redirect): the raw parameters the gateway appended AFTER the
     *          `X-GP-Signature=...` parameter, in their original order/encoding.
     *   - POST (status notification): the raw request body (the routing query
     *          string such as `action=...` is NOT part of the signed scope).
     *
     * Do NOT rebuild the query with http_build_query(): PHP mangles dotted
     * parameter names (e.g. `payment_method.result`) and re-encodes values, which
     * breaks the HMAC.
     *
     * @return void
     * @throws LogicException
     */
    public static function validateSignature(): void
    {
        $gateway = new GpApiGateway();

        $appKey = $gateway->getCredentialSetting('appKey');
        if (!is_string($appKey) || $appKey === '') {
            self::rejectSignature('missing_app_key');
        }

        $signature = self::getRequestSignature();
        if ($signature === '') {
            self::rejectSignature('missing_signature');
        }

        $toHash = self::getSignedPayload();
        if ($toHash === '') {
            self::rejectSignature('empty_signed_payload');
        }

        $calculatedSignature = hash(ShaHashType::SHA512, $toHash . $appKey);

        if (!hash_equals($calculatedSignature, $signature)) {
            self::rejectSignature('signature_mismatch');
        }
    }

    /**
     * Record a forensic audit entry for a rejected signature, then throw a
     * generic error (the specific reason is only written to the log).
     *
     * @param string $reason
     *
     * @return void
     * @throws LogicException
     */
    private static function rejectSignature(string $reason): void
    {
        $signed = self::getSignedRequestData();

        self::logCallbackEvent('signature_rejected', [
            'reason' => $reason,
            'claimed_transaction_id' => self::getSignedString($signed, 'id'),
            'claimed_reference' => self::getSignedString($signed, 'reference'),
            'claimed_status' => self::getSignedString($signed, 'status'),
        ], 3);

        throw new LogicException('Invalid request signature.');
    }

    /**
     * Write a structured (JSON) forensic audit entry for APM callback processing.
     * Request metadata (event, method, remote IP, routing action) is always
     * included; values are length-limited and the app key / signature are never
     * logged.
     *
     * @param string $event    Short machine-readable event name.
     * @param array  $context  Additional scalar context values.
     * @param int    $severity PrestaShopLogger severity (1 info, 2 warning, 3 error).
     *
     * @return void
     */
    public static function logCallbackEvent(string $event, array $context = [], int $severity = 1): void
    {
        $action = isset($_GET['action']) && is_string($_GET['action']) ? $_GET['action'] : null;

        $entry = array_merge([
            'event' => $event,
            'method' => isset($_SERVER['REQUEST_METHOD']) ? (string) $_SERVER['REQUEST_METHOD'] : null,
            'remote_ip' => \Tools::getRemoteAddr(),
            'action' => $action,
        ], $context);

        foreach ($entry as $key => $value) {
            if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
                continue;
            }
            $entry[$key] = is_scalar($value)
                ? substr((string) $value, 0, 255)
                : '[' . gettype($value) . ']';
        }

        \PrestaShopLogger::addLog(
            'GP APM callback: ' . json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
            $severity,
            null,
            'GlobalPayments'
        );
    }

    /**
     * Return a signed callback field only when it is a non-empty string. Any other
     * type (array, number, null) is rejected to defeat type-juggling / array
     * injection.
     *
     * @param array  $data
     * @param string $key
     *
     * @return string|null
     */
    public static function getSignedString(array $data, string $key): ?string
    {
        if (!isset($data[$key]) || !is_string($data[$key]) || $data[$key] === '') {
            return null;
        }

        return $data[$key];
    }

    /**
     * The exact byte string the gateway signed, selected by HTTP method so that
     * GET (query string) and POST (raw body) scopes never overlap.
     *
     * @return string
     */
    private static function getSignedPayload(): string
    {
        if (self::isPostRequest()) {
            // Status notifications are signed over the exact raw request body.
            return (string) file_get_contents('php://input');
        }

        return self::getSignedQueryString();
    }

    /**
     * The raw portion of the query string the gateway signed on a redirect: every
     * parameter appended after `X-GP-Signature=...`, preserving original
     * order/encoding. Returns an empty string if the signature param is absent.
     *
     * @return string
     */
    private static function getSignedQueryString(): string
    {
        $parts = self::splitSignedQuery();

        return $parts === null ? '' : $parts['payload'];
    }

    /**
     * Locate the first `X-GP-Signature=` parameter in the raw query string and
     * split it into the signature value and the signed payload that follows it.
     * Using the same occurrence for both prevents a prepended duplicate signature
     * parameter from desynchronising the value and the signed scope.
     *
     * @return array{signature: string, payload: string}|null
     */
    private static function splitSignedQuery(): ?array
    {
        $queryString = isset($_SERVER['QUERY_STRING']) && is_string($_SERVER['QUERY_STRING'])
            ? $_SERVER['QUERY_STRING']
            : '';
        if (trim($queryString) === '') {
            return null;
        }

        if (!preg_match('/(?:^|&)X-GP-Signature=([^&]*)(?:&|$)/', $queryString, $match, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        return [
            'signature' => rawurldecode($match[1][0]),
            'payload' => (string) substr($queryString, $match[0][1] + strlen($match[0][0])),
        ];
    }

    /**
     * Return the callback parameters strictly from the signed source for the
     * current request, so unsigned parameters can never override signed ones:
     *   - POST: the parsed raw request body (JSON, then form-encoded fallback).
     *   - GET:  only the signed query parameters (those after X-GP-Signature)
     *
     * @return array
     */
    public static function getSignedRequestData(): array
    {
        if (self::isPostRequest()) {
            $rawInput = (string) file_get_contents('php://input');
            if ($rawInput === '') {
                return [];
            }

            $decoded = json_decode($rawInput, true);
            if (is_array($decoded)) {
                return $decoded;
            }

            $parsed = [];
            parse_str($rawInput, $parsed);

            return is_array($parsed) ? $parsed : [];
        }

        $signedQuery = self::getSignedQueryString();
        if ($signedQuery === '') {
            return [];
        }

        $parsed = [];
        parse_str($signedQuery, $parsed);

        return is_array($parsed) ? $parsed : [];
    }

    /**
     * @return bool
     */
    private static function isPostRequest(): bool
    {
        $method = isset($_SERVER['REQUEST_METHOD'])
            ? strtoupper((string) $_SERVER['REQUEST_METHOD'])
            : 'GET';

        return $method === 'POST';
    }

    /**
     * Retrieve the X-GP-Signature for the current request, from the same source
     * as the signed payload: the query string for GET redirects, the request
     * header for POST notifications. Non-string values are rejected.
     *
     * @return string
     */
    private static function getRequestSignature(): string
    {
        if (!self::isPostRequest()) {
            $parts = self::splitSignedQuery();

            return $parts === null ? '' : $parts['signature'];
        }

        $headers = array_change_key_case(self::getAllRequestHeaders());
        if (isset($headers['x-gp-signature']) && is_string($headers['x-gp-signature'])
            && $headers['x-gp-signature'] !== '') {
            return $headers['x-gp-signature'];
        }

        if (isset($_SERVER['HTTP_X_GP_SIGNATURE']) && is_string($_SERVER['HTTP_X_GP_SIGNATURE'])
            && $_SERVER['HTTP_X_GP_SIGNATURE'] !== '') {
            return $_SERVER['HTTP_X_GP_SIGNATURE'];
        }

        return '';
    }

    /**
     * Best-effort retrieval of all request headers (POST status notifications put
     * the signature in the X-GP-Signature header).
     *
     * @return array
     */
    private static function getAllRequestHeaders(): array
    {
        if (function_exists('getallheaders')) {
            $headers = getallheaders();
            if (is_array($headers)) {
                return $headers;
            }
        }

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (strpos((string) $key, 'HTTP_') === 0) {
                $name = str_replace(
                    ' ',
                    '-',
                    ucwords(strtolower(str_replace('_', ' ', substr((string) $key, 5))))
                );
                $headers[$name] = $value;
            }
        }

        return $headers;
    }

    /**
     * Check if Visa installments is supported for the given country and currency.
     * Visa installments are enabled for GB/GBP and CA/CAD.
     *
     * @param string|null $country
     * @param string|null $currency
     *
     * @return bool
     */
    public static function isVisaInstallmentsSupported(?string $country, ?string $currency): bool
    {
        $supportedCombinations = [
            'GB' => 'GBP',
            'CA' => 'CAD',
        ];

        if (!is_string($country) || !is_string($currency)) {
            return false;
        }

        $countryUpper = strtoupper($country);
        $currencyUpper = strtoupper($currency);

        return isset($supportedCombinations[$countryUpper])
            && $supportedCombinations[$countryUpper] === $currencyUpper;
    }
}
