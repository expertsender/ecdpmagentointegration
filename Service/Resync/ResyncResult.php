<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Service\Resync;

/**
 * Counts of one re-sync run (FR-041, FR-042). Dry and real runs fill it the same way.
 */
class ResyncResult
{
    /**
     * @var bool
     */
    private $dryRun;

    /**
     * @var array[] store id => [code, timezone, queued, skipped_unmapped]
     */
    private $stores = [];

    /**
     * @var int|null null when --store was given
     */
    private $skippedDeletedStore;

    /**
     * @param bool $dryRun
     */
    public function __construct(bool $dryRun)
    {
        $this->dryRun = $dryRun;
    }

    /**
     * @return bool
     */
    public function isDryRun(): bool
    {
        return $this->dryRun;
    }

    /**
     * @param int $storeId
     * @param string $code
     * @param string $timezone
     * @param int $queued
     * @param int $skippedUnmapped
     * @return void
     */
    public function addStore(int $storeId, string $code, string $timezone, int $queued, int $skippedUnmapped): void
    {
        $this->stores[$storeId] = [
            'code' => $code,
            'timezone' => $timezone,
            'queued' => $queued,
            'skipped_unmapped' => $skippedUnmapped
        ];
    }

    /**
     * @return array[]
     */
    public function getStores(): array
    {
        return $this->stores;
    }

    /**
     * @param int|null $count
     * @return void
     */
    public function setSkippedDeletedStore(?int $count): void
    {
        $this->skippedDeletedStore = $count;
    }

    /**
     * @return int|null
     */
    public function getSkippedDeletedStore(): ?int
    {
        return $this->skippedDeletedStore;
    }

    /**
     * @return int
     */
    public function getTotalQueued(): int
    {
        $total = 0;
        foreach ($this->stores as $store) {
            $total += $store['queued'];
        }
        return $total;
    }

    /**
     * @return int
     */
    public function getTotalSkipped(): int
    {
        $total = (int) $this->skippedDeletedStore;
        foreach ($this->stores as $store) {
            $total += $store['skipped_unmapped'];
        }
        return $total;
    }
}
