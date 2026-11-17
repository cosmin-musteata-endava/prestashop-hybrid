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

use GlobalPayments\PaymentGatewayProvider\Requests\TransactionType;
use PrestaShopBundle\Translation\TranslatorComponent;

if (!defined('_PS_VERSION_')) {
    exit;
}

class TransactionHistory
{
    public const TABLE_NAME = 'globalpayments_transaction_history';

    private const PAYMENT_ACTION_IDS = [
        'charge' => 0,
        'authorize' => 1,
        'refund/reverse' => 2,
        'capture' => 3,
        'initiate payment' => 4,
        'decline/cancel' => 5,
        'customer cancel' => 6,
    ];

    /**
     * @var string
     */
    private $prefixedTableName;

    /**
     * @var TranslatorComponent
     */
    private $translator;

    public function __construct()
    {
        $this->prefixedTableName = _DB_PREFIX_ . self::TABLE_NAME;
        $this->translator = (new Utils())->getTranslator();
    }

    /**
     * Generate the transaction message.
     *
     * @param $amount
     * @param $currency
     * @param $action
     * @param $transactionId
     *
     * @return string
     */
    public function generateTransactionMessage($amount, $currency, $action, $transactionId)
    {
        return $this->translator->trans(
            '%amount% %currency% was %action%. Transaction ID: %trn_id%',
            ['%amount%' => $amount, '%currency%' => $currency, '%action%' => $action, '%trn_id%' => $transactionId],
            'Modules.Globalpayments.Admin'
        );
    }

    /**
     * Get the transaction history for a specific order.
     *
     * @param int $orderId
     *
     * @return array
     *
     * @throws \PrestaShopDatabaseException
     */
    public function getHistory($orderId)
    {
        $query = sprintf(
            'SELECT * FROM %1$s WHERE id_order=%2$d ORDER BY id_globalpayments_transaction_history DESC',
            $this->prefixedTableName,
            (int) $orderId
        );

        $result = \Db::getInstance()->ExecuteS($query);

        foreach ($result as $key => $resultRow) {
            $paymentAction = $this->getPaymentActions()[$resultRow['action']] ?? $resultRow['action'];
            $result[$key]['action'] = $paymentAction['action'];

            if (is_numeric($resultRow['result'])) {
                $result[$key]['result'] = $this->generateTransactionMessage(
                    $resultRow['amount'],
                    $resultRow['currency'],
                    $paymentAction['result'],
                    $resultRow['id_transaction']
                );
            }
        }

        return $result;
    }

    /**
     * Get the available payment actions.
     *
     * @return array[]
     */
    public function getPaymentActions()
    {
        return [
            [
                'action' => $this->translator->trans('charge', [], 'Modules.Globalpayments.Admin'),
                'result' => $this->translator->trans('charged', [], 'Modules.Globalpayments.Admin'),
            ],
            [
                'action' => $this->translator->trans('authorize', [], 'Modules.Globalpayments.Admin'),
                'result' => $this->translator->trans('authorized', [], 'Modules.Globalpayments.Admin'),
            ],
            [
                'action' => $this->translator->trans('refund/reverse', [], 'Modules.Globalpayments.Admin'),
                'result' => $this->translator->trans('reversed or refunded', [], 'Modules.Globalpayments.Admin'),
            ],
            [
                'action' => $this->translator->trans('capture', [], 'Modules.Globalpayments.Admin'),
                'result' => $this->translator->trans('captured', [], 'Modules.Globalpayments.Admin'),
            ],
            [
                'action' => $this->translator->trans('initiate payment', [], 'Modules.Globalpayments.Admin'),
                'result' => $this->translator->trans('initiated', [], 'Modules.Globalpayments.Admin'),
            ],
            [
                'action' => $this->translator->trans('decline/cancel', [], 'Modules.Globalpayments.Admin'),
                'result' => $this->translator->trans('declined or canceled', [], 'Modules.Globalpayments.Admin'),
            ],
            [
                'action' => $this->translator->trans('customer cancel', [], 'Modules.Globalpayments.Admin'),
                'result' => $this->translator->trans('cancelled by customer', [], 'Modules.Globalpayments.Admin'),
            ],
        ];
    }

    /**
     * States whether an order has a payment transaction.
     *
     * @return bool
     */
    public function hasPaymentTransaction($orderId)
    {
        try {
            foreach ($this->getHistory($orderId) as $transaction) {
                if ($transaction['action'] === TransactionType::AUTHORIZE
                    || $transaction['action'] === TransactionType::SALE
                    || $transaction['action'] === TransactionType::CAPTURE) {
                    return true;
                }
            }

            return false;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Map the payment action.
     *
     * @param $paymentAction
     * @return array|null
     */
    public function mapPaymentAction($paymentAction)
    {
        if (!isset(self::PAYMENT_ACTION_IDS[$paymentAction])) {
            return null;
        }

        $actionId = self::PAYMENT_ACTION_IDS[$paymentAction];
        $action = $this->getPaymentActions()[$actionId];
        $action['id'] = $actionId;

        return $action;
    }

    public function installTable()
    {
        if (!\Db::getInstance(_PS_USE_SQL_SLAVE_)->Execute(
            'CREATE TABLE IF NOT EXISTS `' . $this->prefixedTableName . '` (
                `id_globalpayments_transaction_history` INT(11) NOT NULL AUTO_INCREMENT,
                `id_order` INT(11) NOT NULL,
                `action` VARCHAR(50) NOT NULL,
                `amount` DECIMAL(20,2) NOT NULL,
                `currency` VARCHAR(10) NOT NULL,
                `result` VARCHAR(255) NOT NULL,
                `id_transaction` VARCHAR(255) NOT NULL,
                `success` INT(1) NOT NULL DEFAULT "0",
                `date_add` DATETIME NOT NULL,
                PRIMARY KEY (`id_globalpayments_transaction_history`),
                INDEX `id_order` (`id_order`)
            )
            ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8'
        )
        ) {
            return false;
        }

        return true;
    }

    public function updateTable()
    {
        if (!\Db::getInstance(_PS_USE_SQL_SLAVE_)->Execute(
            'ALTER TABLE `' . $this->prefixedTableName . '`
                ADD COLUMN `currency` VARCHAR(10) NOT NULL,
                ADD COLUMN `id_transaction` VARCHAR(255) NOT NULL,
                MODIFY COLUMN `amount` DECIMAL(20,2);'
        )) {
            return false;
        }

        return true;
    }

    /**
     * Add a record to the transaction history.
     *
     * @param int $orderId
     * @param string $action
     * @param float $amount
     * @param string $result
     * @param int $success
     *
     * @return bool Whether the history row was persisted.
     *
     * @throws \PrestaShopDatabaseException
     */
    public function saveResult($orderId, $action, $amount, $currency, $transactionId, $success, $result = '1')
    {
        $actionId = $this->mapPaymentAction($action)['id'] ?? 1;

        return (bool) \Db::getInstance()->insert(self::TABLE_NAME, [
            'id_order' => (int) $orderId,
            'action' => pSQL($actionId),
            'amount' => pSQL($amount),
            'currency' => pSQL($currency),
            'result' => pSQL($result),
            'id_transaction' => pSQL($transactionId),
            'success' => (int) $success,
            'date_add' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Add a terminal transaction history row only when the same canonical outcome
     * has not already been recorded for this order and transaction.
     *
     * @param int    $orderId
     * @param string $outcome
     * @param string $action
     * @param float  $amount
     * @param string $currency
     * @param string $transactionId
     * @param int    $success
     * @param string $result
     *
     * @return bool Whether the history row exists or was persisted.
     */
    public function saveTerminalResultIfMissing(
        $orderId,
        $outcome,
        $action,
        $amount,
        $currency,
        $transactionId,
        $success,
        $result = '1'
    ) {
        $outcome = strtoupper((string) $outcome);
        if ($outcome === 'PAID') {
            $matchingActions = ['charge'];
            $matchingSuccess = 1;
            $legacyResultPatterns = [
                'Payment Captured via redirect',
                'Status Update: CAPTURED',
                'Status Update: COMPLETED',
            ];
        } elseif ($outcome === 'CANCELLED') {
            $matchingActions = ['decline/cancel', 'customer cancel'];
            $matchingSuccess = 0;
            $legacyResultPatterns = [
                'Payment Declined',
                'Status Update: DECLINED',
                'Status Update: FAILED',
                'Status Update: CANCELLED',
            ];
        } else {
            throw new \InvalidArgumentException('Unsupported terminal transaction outcome: ' . $outcome);
        }

        $actionIds = [];
        foreach ($matchingActions as $matchingAction) {
            $actionIds[] = (int) ($this->mapPaymentAction($matchingAction)['id'] ?? 1);
        }

        $legacyResultConditions = [];
        foreach ($legacyResultPatterns as $pattern) {
            $legacyResultConditions[] = '`result` LIKE \'%' . pSQL($pattern) . '%\'';
        }

        $matches = \Db::getInstance()->ExecuteS(
            'SELECT `id_globalpayments_transaction_history` FROM `' . $this->prefixedTableName . '`'
            . ' WHERE `id_order` = ' . (int) $orderId
            . ' AND `id_transaction` = \'' . pSQL((string) $transactionId) . '\''
            . ' AND `success` = ' . $matchingSuccess
            . ' AND (`action` IN (' . implode(',', $actionIds) . ')'
            . ' OR (`action` = ' . self::PAYMENT_ACTION_IDS['authorize']
            . ' AND (' . implode(' OR ', $legacyResultConditions) . ')))'
            . ' LIMIT 1'
        );

        if ($matches === false) {
            throw new \PrestaShopException('Unable to check existing terminal transaction history.');
        }

        if (!empty($matches)) {
            return true;
        }

        return $this->saveResult($orderId, $action, $amount, $currency, $transactionId, $success, $result);
    }
}
