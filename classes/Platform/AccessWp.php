<?php

namespace GlobalPayments\PaymentGatewayProvider\Platform;

use Db;
use PrestaShopDatabaseException;
use PrestaShopException;
use RuntimeException;

if (!defined('_PS_VERSION_')) {
    exit;
}

class AccessWp
{
    private const TABLE = 'globalpayments_access_wp';

    /**
     * Create the attempt ledger when it does not already exist.
     *
     * @return bool Whether the database accepted the table definition.
     * @throws PrestaShopException
     */
    public function installTable(): bool
    {
        return (bool) Db::getInstance()->execute(
            'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . self::TABLE . '` (
                `id_shop` INT UNSIGNED NOT NULL,
                `id_cart` INT UNSIGNED NOT NULL,
                `id_order` INT UNSIGNED NOT NULL DEFAULT 0,
                `reference` VARCHAR(64) NOT NULL,
                `return_hash` CHAR(64) NOT NULL,
                `success_guid` CHAR(36) NULL,
                `failure_guid` CHAR(36) NULL,
                `state` VARCHAR(16) NOT NULL,
                `self_link` TEXT NULL,
                PRIMARY KEY (`id_shop`, `id_cart`),
                UNIQUE KEY `reference` (`reference`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8'
        );
    }

    /**
     * Atomically claim a cart and store its return-correlation values.
     *
     * @param int $shopId Originating shop ID.
     * @param int $cartId Originating cart ID.
     * @param string $reference Initial transaction reference.
     * @param string $token Neutral return token; only its hash is stored.
     * @param string $successGuid Success return correlation GUID.
     * @param string $failureGuid Unsuccessful return correlation GUID.
     *
     * @return void
     * @throws RuntimeException If the attempt cannot be claimed.
     * @throws PrestaShopException
     * @throws PrestaShopDatabaseException
     */
    public function claim(int $shopId, int $cartId, string $reference, string $token, string $successGuid, string $failureGuid): void
    {
        if (
            ! Db::getInstance()->insert(self::TABLE, [
            'id_shop' => $shopId,
            'id_cart' => $cartId,
            'reference' => pSQL($reference),
            'return_hash' => hash('sha256', $token),
            'success_guid' => pSQL($successGuid),
            'failure_guid' => pSQL($failureGuid),
            'state' => 'claimed',
            ])
        ) {
            throw new RuntimeException('Unable to claim checkout attempt.');
        }
    }

    /**
     * Associate the order and final reference before request dispatch.
     *
     * @param int $shopId Originating shop ID.
     * @param int $cartId Originating cart ID.
     * @param int $orderId Created waiting order ID.
     * @param string $reference Final transaction reference.
     *
     * @return void
     * @throws RuntimeException If the claimed attempt cannot be updated.
     * @throws PrestaShopException If the database update fails.
     */
    public function setOrder(int $shopId, int $cartId, int $orderId, string $reference): void
    {
        $this->update($shopId, $cartId, [
            'id_order' => $orderId,
            'reference' => pSQL($reference),
            'state' => 'inflight',
        ], 'claimed');
    }

    /**
     * Store the session query link and mark an in-flight attempt as created.
     *
     * @param int $shopId Originating shop ID.
     * @param int $cartId Originating cart ID.
     * @param string|null $selfLink Optional provider payment-query link.
     *
     * @return void
     * @throws RuntimeException If the link is too long or the attempt cannot be updated.
     * @throws PrestaShopException If the database update fails.
     */
    public function complete(int $shopId, int $cartId, ?string $selfLink): void
    {
        if ($selfLink !== null && strlen($selfLink) > 4000) {
            throw new RuntimeException('Invalid session association.');
        }
        $this->update($shopId, $cartId, [
            'state' => 'created',
            'self_link' => $selfLink === null ? null : pSQL($selfLink),
        ], 'inflight');
    }

    /**
     * Find the existing attempt for a shop and cart.
     *
     * @param int $shopId Originating shop ID.
     * @param int $cartId Originating cart ID.
     *
     * @return array|null Attempt data, or null when no row is returned.
     * @throws PrestaShopException
     */
    public function find(int $shopId, int $cartId): ?array
    {
        $row = Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE `id_shop`=' . $shopId
            . ' AND `id_cart`=' . $cartId,
            false
        );
        return is_array($row) ? $row : null;
    }

    /**
     * Update an attempt only when its current state matches the expected state.
     *
     * @param int $shopId Originating shop ID.
     * @param int $cartId Originating cart ID.
     * @param array $values Fields to update.
     * @param string $state Required current state.
     *
     * @return void
     * @throws RuntimeException If the update fails or does not affect exactly one row.
     * @throws PrestaShopException If the database update fails.
     */
    private function update(int $shopId, int $cartId, array $values, string $state): void
    {
        $db = Db::getInstance();
        if (
            !$db->update(
                self::TABLE,
                $values,
                '`id_shop`=' . $shopId . ' AND `id_cart`=' . $cartId . " AND `state`='" . pSQL($state) . "'"
            ) || $db->Affected_Rows() !== 1
        ) {
            throw new RuntimeException('Unable to save checkout attempt.');
        }
    }
}
