<?php
declare(strict_types=1);

namespace EducationalCurriculum\Sync;

/**
 * Ids of what the curriculum items are written with: properties, classes, templates, item sets and
 * the optional «Currículo» site.
 */
class Structure
{
    private $propertyIds;
    private $classIds;
    private $templateIds;
    private $curriculumItemSetId;
    private $retiredItemSetId;
    private $siteId;

    public function __construct(
        array $propertyIds,
        array $classIds,
        array $templateIds,
        int $curriculumItemSetId,
        int $retiredItemSetId,
        ?int $siteId = null
    ) {
        $this->propertyIds = $propertyIds;
        $this->classIds = $classIds;
        $this->templateIds = $templateIds;
        $this->curriculumItemSetId = $curriculumItemSetId;
        $this->retiredItemSetId = $retiredItemSetId;
        $this->siteId = $siteId;
    }

    public function getPropertyId(string $term): int
    {
        if (!isset($this->propertyIds[$term])) {
            throw new StructureException(sprintf('The property %s is not installed.', $term));
        }
        return $this->propertyIds[$term];
    }

    public function getClassId(string $term): int
    {
        if (!isset($this->classIds[$term])) {
            throw new StructureException(sprintf('The resource class %s is not installed.', $term));
        }
        return $this->classIds[$term];
    }

    public function getTemplateId(string $classTerm): ?int
    {
        return $this->templateIds[$classTerm] ?? null;
    }

    public function getCurriculumItemSetId(): int
    {
        return $this->curriculumItemSetId;
    }

    public function getRetiredItemSetId(): int
    {
        return $this->retiredItemSetId;
    }

    /**
     * The site the items and item sets are added to, or null to add them to none.
     */
    public function getSiteId(): ?int
    {
        return $this->siteId;
    }
}
