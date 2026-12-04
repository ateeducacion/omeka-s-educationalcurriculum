<?php

declare(strict_types=1);

namespace EducationalCurriculumTest\Job;

use EducationalCurriculum\Job\AssignSite;
use EducationalCurriculumTest\Support\FakeApi;
use EducationalCurriculumTest\Support\FakeResource;
use EducationalCurriculumTest\Support\FakeSite;
use Laminas\ServiceManager\ServiceManager;
use Omeka\Entity\Job;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

class AssignSiteTest extends TestCase
{
    private const BASE = 'https://ateeducacion.github.io/curriculo_lomloe_canarias/';

    private $api;
    private $logger;

    protected function setUp(): void
    {
        $this->api = new FakeApi();
        $this->api->willCount('sites', ['id' => 5, 'limit' => 0], 1);
        $this->logger = new class {
            public $messages = [];

            public function info($message)
            {
                $this->messages[] = ['info', $message];
            }

            public function warn($message)
            {
                $this->messages[] = ['warn', $message];
            }
        };
    }

    public function testAddsBothItemSetsAndTheirItemsToTheSite(): void
    {
        $this->loadedCurriculum();
        $this->api->willRead('sites', 5, new FakeSite(5, 'Currículo'));
        $this->api->willFind('items', ['item_set_id' => [80, 81]], [1, 2, 3]);
        $this->api->willFind('items', ['item_set_id' => [80, 81], 'site_id' => 5], [2]);

        $this->job(5)->perform();

        $this->assertSame([[5, ['o:site_item_set' => [
            ['o:item_set' => ['o:id' => 80]],
            ['o:item_set' => ['o:id' => 81]],
        ]], ['isPartial' => true]]], $this->api->callsTo('update', 'sites'));
        $this->assertSame([[[1, 3], ['o:site' => [['o:id' => 5]]], [
            'continueOnError' => false,
            'collectionAction' => 'append',
        ]]], $this->api->callsTo('batchUpdate', 'items'));
        $this->assertSame([
            ['info', 'Assigned 2 of 2 items to the site.'],
            ['info', 'Added 2 items and 2 item sets to site 5.'],
        ], $this->logger->messages);
    }

    public function testRunningAgainAddsNothing(): void
    {
        $this->loadedCurriculum();
        $this->api->willRead('sites', 5, new FakeSite(5, 'Currículo', [80, 81]));
        $this->api->willFind('items', ['item_set_id' => [80, 81]], [1, 2]);
        $this->api->willFind('items', ['item_set_id' => [80, 81], 'site_id' => 5], [1, 2]);

        $this->job(5)->perform();

        $this->assertSame([], $this->api->callsTo('update', 'sites'));
        $this->assertSame([], $this->api->callsTo('batchUpdate', 'items'));
        $this->assertSame([['info', 'Added 0 items and 0 item sets to site 5.']], $this->logger->messages);
    }

    public function testDoesNothingBeforeTheFirstRelease(): void
    {
        $this->job(5)->perform();

        $this->assertSame(
            [['warn', 'No curriculum has been loaded yet; nothing was assigned.']],
            $this->logger->messages
        );
        $this->assertSame([], $this->api->callsTo('read', 'sites'));
    }

    public function testFailsForASiteThatDoesNotExist(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Site 6 not found.');

        $this->job(6)->perform();
    }

    private function loadedCurriculum(): void
    {
        foreach (['id/curriculo' => 80, 'id/curriculo/retirados' => 81] as $path => $id) {
            $this->api->willFind('item_sets', ['property' => [
                ['property' => 'dcterms:identifier', 'type' => 'eq', 'text' => self::BASE . $path],
            ]], [new FakeResource($id)]);
        }
    }

    private function job(int $siteId): AssignSite
    {
        $job = new Job();
        $job->setArgs(['site_id' => $siteId]);
        return new AssignSite($job, new ServiceManager(['services' => [
            'Omeka\ApiManager' => $this->api,
            'Omeka\RdfImporter' => new stdClass(),
            'Omeka\Logger' => $this->logger,
            'Config' => ['educationalcurriculum' => ['uri_base' => self::BASE]],
        ]]));
    }
}
