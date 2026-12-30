<?php
/**
 * Ebizmarts_MailChimp Magento Component
 *
 * @category    Ebizmarts
 * @package     Ebizmarts_MailChimp
 * @author      Ebizmarts Team <info@ebizmarts.com>
 * @copyright   Ebizmarts (http://ebizmarts.com)
 * @license     http://opensource.org/licenses/osl-3.0.php  Open Software License (OSL 3.0)
 */

namespace Ebizmarts\MailChimp\Model\Service\Pixel;

use Magento\Framework\App\ResourceConnection;

/**
 * One mark per store view, so the Pixel is turned on for it once.
 *
 * A store view with a mark in state `on` or `off` is never looked at again by
 * the cron job: a merchant who turns the Pixel off after the job turned it on
 * keeps it off. Only `retry` brings a store view back, at `next_attempt_at`.
 *
 * Read from the table on every run rather than from the configuration, which
 * is cached and would answer with whatever it held when the cache was built.
 */
class ProvisionMarks
{
    const TABLE = 'mailchimp_pixel_provision';

    const STATE_ON    = 'on';
    const STATE_OFF   = 'off';
    const STATE_RETRY = 'retry';

    /**
     * @var ResourceConnection
     */
    private $resource;

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(ResourceConnection $resource)
    {
        $this->resource = $resource;
    }

    /**
     * The marks of these store views, keyed by store view id. A store view
     * without one is absent.
     *
     * @param  int[] $storeIds
     * @return array<int, array{state: string, reason: string|null, attempts: int, next_attempt_at: int|null}>
     */
    public function load(array $storeIds): array
    {
        if (!$storeIds) {
            return [];
        }

        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from(
                $this->resource->getTableName(self::TABLE),
                ['store_id', 'state', 'reason', 'attempts', 'next_attempt_at']
            )
            ->where('store_id IN (?)', array_map('intval', $storeIds));

        $marks = [];
        foreach ($connection->fetchAll($select) as $row) {
            $marks[(int)$row['store_id']] = [
                'state'           => (string)$row['state'],
                'reason'          => $row['reason'] === null ? null : (string)$row['reason'],
                'attempts'        => (int)$row['attempts'],
                'next_attempt_at' => $row['next_attempt_at'] === null ? null : (int)$row['next_attempt_at'],
            ];
        }

        return $marks;
    }

    /**
     * @param  int $storeId
     * @param  int $attempts
     * @return void
     */
    public function markOn(int $storeId, int $attempts): void
    {
        $this->write($storeId, self::STATE_ON, null, $attempts, null);
    }

    /**
     * Final: the job will not try this store view again.
     *
     * @param  int    $storeId
     * @param  string $reason
     * @param  int    $attempts
     * @return void
     */
    public function markOff(int $storeId, string $reason, int $attempts): void
    {
        $this->write($storeId, self::STATE_OFF, $reason, $attempts, null);
    }

    /**
     * @param  int    $storeId
     * @param  string $reason
     * @param  int    $attempts
     * @param  int    $nextAttemptAt  unix time
     * @return void
     */
    public function markRetry(int $storeId, string $reason, int $attempts, int $nextAttemptAt): void
    {
        $this->write($storeId, self::STATE_RETRY, $reason, $attempts, $nextAttemptAt);
    }

    /**
     * Drop the mark a No left, so a Yes puts the store view back in the job's
     * hands: if turning the Pixel on fails, the job tries again. A store view
     * marked off for any other reason keeps its mark.
     *
     * @param  int $storeId
     * @return void
     */
    public function clearTurnedOff(int $storeId): void
    {
        $this->resource->getConnection()->delete(
            $this->resource->getTableName(self::TABLE),
            [
                'store_id = ?' => $storeId,
                'state = ?'    => self::STATE_OFF,
                'reason = ?'   => ProvisionResult::TURNED_OFF,
            ]
        );
    }

    /**
     * @param  int         $storeId
     * @param  string      $state
     * @param  string|null $reason
     * @param  int         $attempts
     * @param  int|null    $nextAttemptAt
     * @return void
     */
    private function write(int $storeId, string $state, ?string $reason, int $attempts, ?int $nextAttemptAt): void
    {
        $this->resource->getConnection()->insertOnDuplicate(
            $this->resource->getTableName(self::TABLE),
            [
                'store_id'        => $storeId,
                'state'           => $state,
                'reason'          => $reason,
                'attempts'        => $attempts,
                'next_attempt_at' => $nextAttemptAt,
            ],
            ['state', 'reason', 'attempts', 'next_attempt_at']
        );
    }
}
