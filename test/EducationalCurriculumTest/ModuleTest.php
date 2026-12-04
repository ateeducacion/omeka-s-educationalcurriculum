<?php

declare(strict_types=1);

namespace EducationalCurriculumTest;

use EducationalCurriculum\Form\ConfigForm;
use EducationalCurriculum\Module;
use EducationalCurriculumTest\Support\ControllerContext;
use EducationalCurriculumTest\Support\FakeApi;
use EducationalCurriculumTest\Support\FakeResource;
use EducationalCurriculumTest\Support\FakeSettings;
use Laminas\ServiceManager\ServiceManager;
use PHPUnit\Framework\TestCase;

class ModuleTest extends TestCase
{
    private $connection;
    private $api;
    private $rdfImporter;
    private $filesPath;
    private $settings;
    private $services;
    private $module;

    protected function setUp(): void
    {
        $this->connection = new class {
            public $statements = [];

            public function executeStatement($sql)
            {
                $this->statements[] = $sql;
                return 0;
            }
        };
        $this->api = new class {
            public $vocabularies = [];

            public function search($resource, array $query)
            {
                $total = count(array_filter($this->vocabularies, function ($namespace) use ($query) {
                    return $namespace === $query['namespace_uri'];
                }));
                return new class ($total) {
                    private $total;

                    public function __construct(int $total)
                    {
                        $this->total = $total;
                    }

                    public function getTotalResults()
                    {
                        return $this->total;
                    }
                };
            }
        };
        $this->rdfImporter = new class {
            public $imports = [];

            public function import($strategy, array $vocab, array $options = [])
            {
                $this->imports[] = [$strategy, $vocab, $options];
            }
        };
        $this->filesPath = sys_get_temp_dir() . '/educationalcurriculum-test-' . uniqid();
        mkdir($this->filesPath);
        $this->settings = new FakeSettings([Module::SETTING_SITE => 5]);
        $this->services = new ServiceManager(['services' => [
            'Omeka\Settings' => $this->settings,
            'Omeka\Connection' => $this->connection,
            'Omeka\ApiManager' => $this->api,
            'Omeka\RdfImporter' => $this->rdfImporter,
            'Config' => ['file_store' => ['local' => ['base_path' => $this->filesPath]]],
        ]]);
        $this->module = new Module();
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->filesPath));
    }

    public function testGetConfigReturnsModuleConfiguration(): void
    {
        $this->assertSame(include dirname(__DIR__, 2) . '/config/module.config.php', $this->module->getConfig());
    }

    public function testInstallCreatesImportTable(): void
    {
        $this->module->install($this->services);

        $this->assertCount(4, $this->connection->statements);
        $this->assertStringStartsWith('CREATE TABLE curriculum_import ', $this->connection->statements[0]);
        foreach (array_slice($this->connection->statements, 1) as $sql) {
            $this->assertStringStartsWith('ALTER TABLE curriculum_import ADD CONSTRAINT', $sql);
            $this->assertStringEndsWith('ON DELETE SET NULL', $sql);
        }
    }

    public function testInstallImportsTheBundledSkosVocabulary(): void
    {
        $this->module->install($this->services);

        $this->assertCount(1, $this->rdfImporter->imports);
        [$strategy, $vocab, $options] = $this->rdfImporter->imports[0];
        $this->assertSame('file', $strategy);
        $this->assertSame('http://www.w3.org/2004/02/skos/core#', $vocab['o:namespace_uri']);
        $this->assertSame('skos', $vocab['o:prefix']);
        $this->assertSame('SKOS', $vocab['o:label']);
        $this->assertSame('rdfxml', $options['format']);
        $this->assertFileExists($options['file']);
        $this->assertStringContainsString('http://www.w3.org/2004/02/skos/core#', file_get_contents($options['file']));
    }

    public function testInstallReusesAnInstalledSkosVocabulary(): void
    {
        $this->api->vocabularies[] = 'http://www.w3.org/2004/02/skos/core#';

        $this->module->install($this->services);

        $this->assertSame([], $this->rdfImporter->imports);
        $this->assertCount(4, $this->connection->statements);
    }

    public function testFilesPathIsInsideTheFileStore(): void
    {
        $this->assertSame(
            $this->filesPath . '/educationalcurriculum',
            Module::filesPath($this->services->get('Config'))
        );
    }

    public function testUninstallDropsTableAndImportFiles(): void
    {
        $outside = $this->filesPath . '/outside';
        mkdir($outside);
        touch($outside . '/keep.txt');
        $importDir = $this->filesPath . '/educationalcurriculum/1';
        mkdir($importDir, 0777, true);
        file_put_contents($importDir . '/curriculo.json', '{}');
        symlink($outside, $importDir . '/link');

        $this->module->uninstall($this->services);

        $this->assertSame(['DROP TABLE IF EXISTS curriculum_import'], $this->connection->statements);
        $this->assertDirectoryDoesNotExist($this->filesPath . '/educationalcurriculum');
        $this->assertFileExists($outside . '/keep.txt');
        $this->assertSame([], $this->settings->values);
    }

    public function testIsConfigurable(): void
    {
        $ini = parse_ini_file(dirname(__DIR__, 2) . '/config/module.ini');

        $this->assertSame('1', $ini['configurable']);
    }

    public function testTheConfigFormOffersTheSitesWithTheSavedOne(): void
    {
        $this->configServices();
        $renderer = new class {
            public function formCollection($form, $wrap)
            {
                return $form;
            }
        };

        $form = $this->module->getConfigForm($renderer);

        $this->assertInstanceOf(ConfigForm::class, $form);
        $element = $form->get(ConfigForm::SITE);
        $this->assertSame([5 => 'Currículo', 9 => 'Mediateca'], $element->getValueOptions());
        $this->assertSame('5', $element->getValue());
    }

    public function testSavesTheChosenSite(): void
    {
        $this->configServices();
        $this->settings->values = [];

        $result = $this->module->handleConfigForm($this->configController(['site_id' => '9']));

        $this->assertNotFalse($result);
        $this->assertSame([Module::SETTING_SITE => 9], $this->settings->values);
    }

    public function testAnEmptySiteMeansNoSite(): void
    {
        $this->configServices();

        $this->assertNotFalse($this->module->handleConfigForm($this->configController(['site_id' => ''])));
        $this->assertSame([Module::SETTING_SITE => null], $this->settings->values);
        $this->assertNull(Module::siteId($this->settings));
    }

    public function testRejectsASiteThatDoesNotExist(): void
    {
        $this->configServices();
        $controller = $this->configController(['site_id' => '77']);

        $this->assertFalse($this->module->handleConfigForm($controller));
        $this->assertSame([Module::SETTING_SITE => 5], $this->settings->values);
        $this->assertSame('form', $controller->messenger()->messages[0][0]);
    }

    public function testReadsTheConfiguredSite(): void
    {
        $this->assertSame(5, Module::siteId(new FakeSettings([Module::SETTING_SITE => '5'])));
        $this->assertNull(Module::siteId(new FakeSettings()));
        $this->assertNull(Module::siteId(new FakeSettings([Module::SETTING_SITE => 0])));
    }

    private function configServices(): void
    {
        $api = (new FakeApi())->willFind('sites', ['sort_by' => 'title'], [
            new FakeResource(5, 'Currículo'),
            new FakeResource(9, 'Mediateca'),
        ]);
        $this->module->setServiceLocator(new ServiceManager(['services' => [
            'Omeka\ApiManager' => $api,
            'Omeka\Settings' => $this->settings,
        ]]));
    }

    private function configController(array $post)
    {
        $context = new ControllerContext([], [], $post);
        return new class ($context) {
            private $context;

            public function __construct(ControllerContext $context)
            {
                $this->context = $context;
            }

            public function getRequest()
            {
                return $this->context->request;
            }

            public function messenger()
            {
                return $this->context->messenger;
            }
        };
    }

    public function testUninstallWithoutFilesDropsTableAndSetting(): void
    {
        $this->module->uninstall($this->services);

        $this->assertSame(['DROP TABLE IF EXISTS curriculum_import'], $this->connection->statements);
    }
}
