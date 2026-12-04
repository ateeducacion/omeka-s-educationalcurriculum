<?php

declare(strict_types=1);

namespace EducationalCurriculumTest\Sync;

use EducationalCurriculum\Sync\SiteAssigner;
use EducationalCurriculumTest\Support\FakeApi;
use EducationalCurriculumTest\Support\FakeSite;
use PHPUnit\Framework\TestCase;

class SiteAssignerTest extends TestCase
{
    private const APPEND = ['continueOnError' => false, 'collectionAction' => 'append'];

    private $api;
    private $log;

    protected function setUp(): void
    {
        $this->api = new FakeApi();
        $this->log = [];
    }

    public function testTellsWhetherASiteExists(): void
    {
        $this->api->willCount('sites', ['id' => 5, 'limit' => 0], 1);
        $this->api->willCount('sites', ['id' => 6, 'limit' => 0], 0);

        $this->assertTrue($this->assigner()->siteExists(5));
        $this->assertFalse($this->assigner()->siteExists(6));
    }

    public function testAddsTheMissingItemSetsAfterTheCurrentOnes(): void
    {
        $this->api->willRead('sites', 5, new FakeSite(5, 'Currículo', [12, 80]));

        $added = $this->assigner()->assignItemSets(5, [80, 81]);

        $this->assertSame(1, $added);
        $this->assertSame([[5, ['o:site_item_set' => [
            ['o:item_set' => ['o:id' => 12]],
            ['o:item_set' => ['o:id' => 80]],
            ['o:item_set' => ['o:id' => 81]],
        ]], ['isPartial' => true]]], $this->api->callsTo('update', 'sites'));
    }

    public function testDoesNotUpdateASiteThatHasTheItemSets(): void
    {
        $this->api->willRead('sites', 5, new FakeSite(5, 'Currículo', [81, 80]));

        $this->assertSame(0, $this->assigner()->assignItemSets(5, [80, 81]));
        $this->assertSame([], $this->api->callsTo('update', 'sites'));
    }

    public function testAddsTheSiteOnlyToTheItemsOutsideItInBatches(): void
    {
        $this->api->willFind('items', ['item_set_id' => [80, 81]], [1, 2, 3, 4, 5, 6]);
        $this->api->willFind('items', ['item_set_id' => [80, 81], 'site_id' => 5], [2, 5]);

        $assigned = $this->assigner(3)->assignItems(5, [80, 81]);

        $this->assertSame(4, $assigned);
        $this->assertSame([
            [[1, 3, 4], ['o:site' => [['o:id' => 5]]], self::APPEND],
            [[6], ['o:site' => [['o:id' => 5]]], self::APPEND],
        ], $this->api->callsTo('batchUpdate', 'items'));
        $this->assertSame([
            'Assigned 3 of 4 items to the site.',
            'Assigned 4 of 4 items to the site.',
        ], $this->log);
        $this->assertSame([], $this->api->callsTo('update', 'items'), 'Values are never written.');
    }

    public function testAssignsNothingWhenEveryItemIsInTheSite(): void
    {
        $this->api->willFind('items', ['item_set_id' => [80]], [1, 2]);
        $this->api->willFind('items', ['item_set_id' => [80], 'site_id' => 5], [1, 2]);

        $this->assertSame(0, $this->assigner()->assignItems(5, [80]));
        $this->assertSame([], $this->api->callsTo('batchUpdate', 'items'));
        $this->assertSame([], $this->log);
    }

    public function testCountsTheItemsOutsideTheSite(): void
    {
        $this->api->willCount('items', ['item_set_id' => [80, 81], 'limit' => 0], 15438);
        $this->api->willCount('items', ['item_set_id' => [80, 81], 'site_id' => 5, 'limit' => 0], 400);

        $this->assertSame(15038, $this->assigner()->countItemsOutside(5, [80, 81]));
    }

    private function assigner(int $batchSize = 100): SiteAssigner
    {
        return new SiteAssigner($this->api, function (string $message) {
            $this->log[] = $message;
        }, $batchSize);
    }
}
