<?php
declare(strict_types=1);

namespace EducationalCurriculum\Sync;

/**
 * Adds the curriculum item sets and their items to the «Currículo» site.
 *
 * With IsolatedSites, users who are not global administrators only find the items of the sites
 * they hold a permission on. This class only adds the site: it never removes other sites from an
 * item, never removes item sets from the site and never touches values, so it can run again safely.
 */
class SiteAssigner
{
    const BATCH_SIZE = 100;

    private $api;
    private $logger;
    private $batchSize;

    /**
     * @param \Omeka\Api\Manager $api
     * @param callable|null $logger Receives a progress message after each batch
     */
    public function __construct($api, ?callable $logger = null, int $batchSize = self::BATCH_SIZE)
    {
        $this->api = $api;
        $this->logger = $logger;
        $this->batchSize = $batchSize;
    }

    public function siteExists(int $siteId): bool
    {
        return $this->api->search('sites', ['id' => $siteId, 'limit' => 0])->getTotalResults() > 0;
    }

    /**
     * Add the item sets the site does not have yet after its own, keeping their order.
     *
     * @param int[] $itemSetIds
     * @return int How many item sets were added
     */
    public function assignItemSets(int $siteId, array $itemSetIds): int
    {
        $current = [];
        foreach ($this->api->read('sites', $siteId)->getContent()->siteItemSets() as $siteItemSet) {
            $current[] = (int) $siteItemSet->itemSet()->id();
        }
        $missing = array_values(array_diff(array_map('intval', $itemSetIds), $current));
        if (!$missing) {
            return 0;
        }
        // The site adapter replaces the whole list, so the current item sets are sent again.
        $this->api->update('sites', $siteId, [
            'o:site_item_set' => array_map(function (int $id) {
                return ['o:item_set' => ['o:id' => $id]];
            }, array_merge($current, $missing)),
        ], [], ['isPartial' => true]);
        return count($missing);
    }

    /**
     * Add the site to every item of the item sets that is not in it yet, in batches.
     *
     * @param int[] $itemSetIds
     * @return int How many items were added to the site
     */
    public function assignItems(int $siteId, array $itemSetIds): int
    {
        $all = $this->itemIds(['item_set_id' => $itemSetIds]);
        $assigned = $this->itemIds(['item_set_id' => $itemSetIds, 'site_id' => $siteId]);
        $missing = array_values(array_diff($all, $assigned));
        $total = count($missing);
        foreach (array_chunk($missing, $this->batchSize) as $index => $batch) {
            $this->api->batchUpdate('items', $batch, ['o:site' => [['o:id' => $siteId]]], [
                'continueOnError' => false,
                'collectionAction' => 'append',
            ]);
            if ($this->logger) {
                ($this->logger)(sprintf(
                    'Assigned %d of %d items to the site.',
                    min(($index + 1) * $this->batchSize, $total),
                    $total
                ));
            }
        }
        return $total;
    }

    /**
     * How many items of the item sets are not in the site.
     *
     * @param int[] $itemSetIds
     */
    public function countItemsOutside(int $siteId, array $itemSetIds): int
    {
        $all = $this->api->search('items', ['item_set_id' => $itemSetIds, 'limit' => 0])->getTotalResults();
        $inSite = $this->api->search('items', [
            'item_set_id' => $itemSetIds,
            'site_id' => $siteId,
            'limit' => 0,
        ])->getTotalResults();
        return max(0, $all - $inSite);
    }

    /**
     * @return int[]
     */
    private function itemIds(array $query): array
    {
        $ids = $this->api->search('items', $query, ['returnScalar' => 'id'])->getContent();
        return array_values(array_unique(array_map('intval', $ids)));
    }
}
