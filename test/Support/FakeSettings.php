<?php
declare(strict_types=1);

namespace EducationalCurriculumTest\Support;

/**
 * Omeka global settings kept in memory.
 */
class FakeSettings
{
    public $values = [];

    public function __construct(array $values = [])
    {
        $this->values = $values;
    }

    public function get($id, $default = null)
    {
        return array_key_exists($id, $this->values) ? $this->values[$id] : $default;
    }

    public function set($id, $value)
    {
        $this->values[$id] = $value;
    }

    public function delete($id)
    {
        unset($this->values[$id]);
    }
}
