<?php
declare(strict_types=1);

namespace EducationalCurriculum\Job;

use EducationalCurriculum\Sync\SiteAssigner;
use EducationalCurriculum\Sync\StructureWriter;
use Omeka\Job\AbstractJob;
use RuntimeException;

/**
 * Adds the loaded curriculum to the site given as the site_id argument: both item sets and every
 * item in them that is not in the site yet. It only adds the site and can run again safely.
 */
class AssignSite extends AbstractJob
{
    public function perform()
    {
        $services = $this->getServiceLocator();
        $siteId = (int) $this->getArg('site_id');
        $api = $services->get('Omeka\ApiManager');
        $logger = $services->get('Omeka\Logger');
        $assigner = new SiteAssigner($api, function (string $message) use ($logger) {
            $logger->info($message);
        });
        if (!$assigner->siteExists($siteId)) {
            throw new RuntimeException(sprintf('Site %d not found.', $siteId));
        }

        $uriBase = $services->get('Config')['educationalcurriculum']['uri_base'];
        $sets = (new StructureWriter($api, $services->get('Omeka\RdfImporter')))->findItemSets($uriBase);
        $itemSetIds = array_values(array_filter($sets, function ($id) {
            return $id !== null;
        }));
        if (!$itemSetIds) {
            $logger->warn('No curriculum has been loaded yet; nothing was assigned.');
            return;
        }

        $itemSets = $assigner->assignItemSets($siteId, $itemSetIds);
        $items = $assigner->assignItems($siteId, $itemSetIds);
        $logger->info(sprintf('Added %d items and %d item sets to site %d.', $items, $itemSets, $siteId));
    }
}
