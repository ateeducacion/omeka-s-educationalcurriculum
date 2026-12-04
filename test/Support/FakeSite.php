<?php
declare(strict_types=1);

namespace EducationalCurriculumTest\Support;

/**
 * A site representation with its item sets, in their order.
 */
class FakeSite extends FakeResource
{
    private $itemSetIds;

    /**
     * @param int[] $itemSetIds
     */
    public function __construct(int $id, string $title = '', array $itemSetIds = [])
    {
        parent::__construct($id, $title);
        $this->itemSetIds = $itemSetIds;
    }

    public function siteItemSets()
    {
        return array_map(function (int $id) {
            return new class ($id) {
                private $id;

                public function __construct(int $id)
                {
                    $this->id = $id;
                }

                public function itemSet()
                {
                    return new FakeResource($this->id);
                }
            };
        }, $this->itemSetIds);
    }
}
