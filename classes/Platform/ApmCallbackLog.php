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

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Idempotency ledger for Alternative Payment Method (BLIK / Bank Select) callbacks.
 *
 * Each terminal callback outcome (PAID / CANCELLED) is tracked per gateway
 * transaction id using a two-phase record with exclusive ownership:
 *   - claim()         atomically acquires the outcome and reports whether the caller
 *                     owns it (OWNED), it is a finished duplicate (DUPLICATE), or
 *                     another request is actively processing it (IN_PROGRESS).
 *   - markCompleted() promotes an owned claim to `completed` after a successful
 *                     state transition.
 *
 * Ownership is exclusive: only one request can hold a `processing` claim at a time,
 * so concurrent callbacks cannot both mutate the order. A database advisory lock is
 * held throughout processing, preventing a long-running owner from being displaced
 * when its claim timestamp becomes stale. An abandoned claim is reclaimed after the
 * connection releases its lock and the claim goes stale. Genuine duplicates are
 * skipped; real database failures are surfaced so the callback can be retried rather
 * than silently dropped.
 */
class ApmCallbackLog
{
    public const TABLE_NAME = 'globalpayments_apm_callback_log';

    public const STATUS_PROCESSING = 'processing';
    public const STATUS_COMPLETED = 'completed';

    /**
     * Outcome of a claim() attempt.
     */
    public const CLAIM_OWNED = 'owned';
    public const CLAIM_DUPLICATE = 'duplicate';
    public const CLAIM_IN_PROGRESS = 'in_progress';

    /**
     * A `processing` claim older than this many seconds is treated as abandoned and
     * may be reclaimed. Callbacks are expected to complete in seconds, so this is
     * comfortably above normal processing time while still allowing recovery.
     */
    public const CLAIM_STALE_SECONDS = 300;

    /**
     * @var string
     */
    private $prefixedTableName;

    /**
     * @var string|null
     */
    private $lockName;

    public function __construct()
    {
        $this->prefixedTableName = _DB_PREFIX_ . self::TABLE_NAME;
    }

    /**
     * Install the callback idempotency ledger table.
     *
     * The schema write must run on the primary connection: callback processing
     * reads and writes the table through the primary, so creating it on a replica
     * would leave the primary without the table (or fail on a read-only replica).
     *
     * @return bool
     */
    public function installTable(): bool
    {
        return (bool) \Db::getInstance()->Execute(
            'CREATE TABLE IF NOT EXISTS `' . $this->prefixedTableName . '` (
                `id_globalpayments_apm_callback_log` INT(11) NOT NULL AUTO_INCREMENT,
                `transaction_id` VARCHAR(255) NOT NULL,
                `outcome` VARCHAR(64) NOT NULL,
                `status` VARCHAR(32) NOT NULL DEFAULT \'' . self::STATUS_COMPLETED . '\',
                `id_order` INT(11) NOT NULL DEFAULT 0,
                `processed_at` DATETIME NOT NULL,
                PRIMARY KEY (`id_globalpayments_apm_callback_log`),
                UNIQUE KEY `uniq_txn_outcome` (`transaction_id`, `outcome`)
            )
            ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8'
        );
    }

    /**
     * Attempt to exclusively claim processing of a terminal outcome for a
     * transaction id.
     *
     * @param string $transactionId Non-empty gateway transaction id.
     * @param string $outcome       Canonical outcome (e.g. PAID, CANCELLED).
     * @param int    $orderId       Order the callback applies to (for auditing).
     *
     * @return string One of:
     *                - self::CLAIM_OWNED       caller owns the claim and must apply
     *                                          the transition then call markCompleted();
     *                - self::CLAIM_DUPLICATE   already completed, skip;
     *                - self::CLAIM_IN_PROGRESS another request is actively processing
     *                                          this outcome, caller should retry later.
     *
     * @throws \PrestaShopException When the claim cannot be persisted because of a
     *                              real database error (e.g. missing table / write
     *                              failure), so the caller can surface a retryable
     *                              error instead of dropping the callback.
     */
    public function claim($transactionId, $outcome, $orderId): string
    {
        $transactionId = (string) $transactionId;
        $outcome = strtoupper((string) $outcome);

        if ($transactionId === '' || $outcome === '') {
            // Nothing to key the guard on: treat as a duplicate so the caller does
            // not apply an unguarded mutation.
            return self::CLAIM_DUPLICATE;
        }

        // A transaction-wide session lock remains held until processing completes,
        // even if the claim timestamp crosses the stale threshold. This serializes
        // different terminal outcomes for the same transaction and fences every
        // order and history write performed by the owner from a concurrent reclaimer.
        $lockName = $this->getLockName($transactionId);
        $db = \Db::getInstance();
        $lockResult = $db->getValue(
            'SELECT GET_LOCK(\'' . pSQL($lockName) . '\', 0)',
            false
        );
        if ($lockResult === false || $lockResult === null) {
            throw new \PrestaShopException(
                'ApmCallbackLog: unable to acquire callback lock for transaction ' . $transactionId
                . ' (' . $db->getMsgError() . ')'
            );
        }

        if ((int) $lockResult !== 1) {
            return self::CLAIM_IN_PROGRESS;
        }

        $this->lockName = $lockName;
        register_shutdown_function([$this, 'releaseClaim']);

        // Fast path: resolve an already-existing record (completed / active / stale).
        $existing = $this->fetchRow($transactionId, $outcome);
        if ($existing !== null) {
            $result = $this->resolveExisting($existing, $transactionId, $outcome);
            if ($result !== self::CLAIM_OWNED) {
                $this->releaseClaim();
            }

            return $result;
        }

        // No record yet: take ownership by inserting a fresh processing claim. The
        // UNIQUE key makes this atomic against concurrent creators.
        try {
            $inserted = $db->insert(self::TABLE_NAME, [
                'transaction_id' => pSQL($transactionId),
                'outcome' => pSQL($outcome),
                'status' => self::STATUS_PROCESSING,
                'id_order' => (int) $orderId,
                'processed_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\PrestaShopException $e) {
            $inserted = false;
        }

        if ($inserted) {
            return self::CLAIM_OWNED;
        }

        // Insert failed: re-read to tell a genuine conflict from a real failure.
        $existing = $this->fetchRow($transactionId, $outcome);
        if ($existing !== null) {
            $result = $this->resolveExisting($existing, $transactionId, $outcome);
            if ($result !== self::CLAIM_OWNED) {
                $this->releaseClaim();
            }

            return $result;
        }

        // No row exists, so the write genuinely failed (missing table, etc.).
        // Propagate as a retryable error rather than masking it as a duplicate.
        throw new \PrestaShopException(
            'ApmCallbackLog: unable to persist callback claim for transaction ' . $transactionId
            . ' (' . $db->getMsgError() . ')'
        );
    }

    /**
     * Promote a claimed outcome to completed after the state transition succeeded.
     *
     * @param string $transactionId
     * @param string $outcome
     *
     * @return void
     *
     * @throws \PrestaShopException When the completion write fails, so the caller can
     *                              surface a retryable error instead of leaving the
     *                              claim stuck in `processing` while reporting success.
     */
    public function markCompleted($transactionId, $outcome): void
    {
        $transactionId = (string) $transactionId;
        $outcome = strtoupper((string) $outcome);

        if ($transactionId === '' || $outcome === '') {
            return;
        }

        $db = \Db::getInstance();
        if (!$db->update(
            self::TABLE_NAME,
            [
                'status' => self::STATUS_COMPLETED,
                'processed_at' => date('Y-m-d H:i:s'),
            ],
            '`transaction_id` = \'' . pSQL($transactionId) . '\''
            . ' AND `outcome` = \'' . pSQL($outcome) . '\''
        )) {
            throw new \PrestaShopException(
                'ApmCallbackLog: unable to complete callback claim for transaction ' . $transactionId
                . ' (' . $db->getMsgError() . ')'
            );
        }

        $this->releaseClaim();
    }

    /**
     * Release the session-level lock protecting the current claim.
     *
     * Also registered as a shutdown handler so exceptions and early exits cannot
     * leave the lock held after the callback stops processing.
     *
     * @return void
     */
    public function releaseClaim(): void
    {
        if ($this->lockName === null) {
            return;
        }

        $lockName = $this->lockName;
        $this->lockName = null;
        \Db::getInstance()->getValue(
            'SELECT RELEASE_LOCK(\'' . pSQL($lockName) . '\')'
        );
    }

    /**
     * Get a stable lock name within MySQL's 64-character limit.
     *
     * @param string $transactionId
     *
     * @return string
     */
    private function getLockName($transactionId): string
    {
        return 'gpapm_' . substr(
            hash('sha256', _DB_NAME_ . ':' . $this->prefixedTableName . ':' . $transactionId),
            0,
            58
        );
    }

    /**
     * Decide how to treat an existing (transaction_id, outcome) record.
     *
     * @param array  $row           Row with `status` and `processed_at`.
     * @param string $transactionId
     * @param string $outcome
     *
     * @return string One of the self::CLAIM_* outcomes.
     */
    private function resolveExisting(array $row, $transactionId, $outcome): string
    {
        $status = isset($row['status']) ? (string) $row['status'] : '';

        if ($status === self::STATUS_COMPLETED) {
            return self::CLAIM_DUPLICATE;
        }

        if ($status !== self::STATUS_PROCESSING) {
            // Unknown/partial state: treat conservatively as actively processing.
            return self::CLAIM_IN_PROGRESS;
        }

        $processedAt = isset($row['processed_at']) ? strtotime((string) $row['processed_at']) : false;
        $isStale = ($processedAt !== false) && ($processedAt <= (time() - self::CLAIM_STALE_SECONDS));
        if (!$isStale) {
            // A live request owns this claim; the caller should retry later.
            return self::CLAIM_IN_PROGRESS;
        }

        // The claim was abandoned; try to atomically take it over.
        return $this->reclaimStale($transactionId, $outcome);
    }

    /**
     * Atomically reclaim a stale `processing` row. The conditional update only
     * succeeds for the single request that first refreshes the stale timestamp, so
     * two concurrent reclaimers cannot both take ownership.
     *
     * @param string $transactionId
     * @param string $outcome
     *
     * @return string One of the self::CLAIM_* outcomes.
     */
    private function reclaimStale($transactionId, $outcome): string
    {
        $db = \Db::getInstance();
        $staleBefore = date('Y-m-d H:i:s', time() - self::CLAIM_STALE_SECONDS);

        $db->update(
            self::TABLE_NAME,
            ['processed_at' => date('Y-m-d H:i:s')],
            '`transaction_id` = \'' . pSQL($transactionId) . '\''
            . ' AND `outcome` = \'' . pSQL($outcome) . '\''
            . ' AND `status` = \'' . self::STATUS_PROCESSING . '\''
            . ' AND `processed_at` <= \'' . pSQL($staleBefore) . '\''
        );

        if ((int) $db->Affected_Rows() === 1) {
            return self::CLAIM_OWNED;
        }

        // Another request reclaimed or completed it first.
        $row = $this->fetchRow($transactionId, $outcome);
        if ($row !== null && isset($row['status']) && (string) $row['status'] === self::STATUS_COMPLETED) {
            return self::CLAIM_DUPLICATE;
        }

        return self::CLAIM_IN_PROGRESS;
    }

    /**
     * Fetch the status and timestamp for a (transaction_id, outcome) pair, or null
     * when no row exists.
     *
     * @param string $transactionId
     * @param string $outcome
     *
     * @return array|null
     */
    private function fetchRow($transactionId, $outcome)
    {
        $row = \Db::getInstance()->getRow(
            'SELECT `status`, `processed_at` FROM `' . $this->prefixedTableName . '`'
            . ' WHERE `transaction_id` = \'' . pSQL((string) $transactionId) . '\''
            . ' AND `outcome` = \'' . pSQL(strtoupper((string) $outcome)) . '\''
        );

        return (is_array($row) && !empty($row)) ? $row : null;
    }
}
