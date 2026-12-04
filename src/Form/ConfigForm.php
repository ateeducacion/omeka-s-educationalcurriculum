<?php
declare(strict_types=1);

namespace EducationalCurriculum\Form;

use Laminas\Form\Element;
use Laminas\Form\Form;
use Laminas\InputFilter\InputFilterProviderInterface;

/**
 * The module configuration: the optional «Currículo» site the curriculum is added to. Omeka adds
 * the CSRF field and the submit button around module configuration forms.
 */
class ConfigForm extends Form implements InputFilterProviderInterface
{
    const SITE = 'site_id';

    /**
     * @param array $sites Titles of the existing sites by id
     */
    public function __construct(array $sites)
    {
        parent::__construct('educationalcurriculum-config');
        $this->add([
            'name' => self::SITE,
            'type' => Element\Select::class,
            'options' => [
                'label' => 'Curriculum site', // @translate
                'info' => 'Add the curriculum to this site so IsolatedSites users find it.', // @translate
                'empty_option' => '[No site]', // @translate
                'value_options' => $sites,
            ],
            'attributes' => ['id' => 'educationalcurriculum-site-id'],
        ]);
    }

    /**
     * Empty means no site; any other value must be one of the existing sites.
     */
    public function getInputFilterSpecification()
    {
        return [self::SITE => ['required' => false]];
    }
}
