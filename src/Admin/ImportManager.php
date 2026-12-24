<?php
declare(strict_types=1);

namespace EducationalCurriculum\Admin;

use EducationalCurriculum\Entity\CurriculumImport;
use EducationalCurriculum\Job\Analyze;
use EducationalCurriculum\Job\Apply;
use EducationalCurriculum\Job\AssignSite;
use EducationalCurriculum\Module;
use EducationalCurriculum\Release\Reader;
use EducationalCurriculum\Release\ReleaseException;
use EducationalCurriculum\Sync\SiteAssigner;
use EducationalCurriculum\Sync\StructureWriter;
use EducationalCurriculum\Sync\Synchronizer;
use Omeka\Entity\Job;
use Omeka\Entity\User;
use SplFileObject;
use Throwable;

/**
 * What the curriculum pages do: show the loaded curriculum and the imports, accept an upload,
 * start the analysis and the apply step, discard an import, read its report and add the loaded
 * curriculum to the «Currículo» site.
 */
class ImportManager
{
    const RUNNING = [CurriculumImport::STATUS_ANALYZING, CurriculumImport::STATUS_APPLYING];
    const ANALYZABLE = [
        CurriculumImport::STATUS_READY,
        CurriculumImport::STATUS_BLOCKED,
        CurriculumImport::STATUS_STALE,
        CurriculumImport::STATUS_INTERRUPTED,
    ];
    const KEPT = [
        CurriculumImport::STATUS_APPLIED,
        CurriculumImport::STATUS_ANALYZING,
        CurriculumImport::STATUS_APPLYING,
    ];
    const RELEASE_FILES = ['curriculo.json', 'curriculo.json.sha256', 'cur.ttl'];

    /**
     * Statuses of an Omeka job that may still be running.
     */
    const JOB_RUNNING = ['starting', 'in_progress', 'stopping'];

    /**
     * Seconds after which a job that is still analyzing or applying is taken as dead. Applying the
     * 15,438 nodes of release 1.1.2 takes about 2 minutes.
     */
    const STALLED_AFTER = 6 * 3600;

    const BUSY = 'Another import is being analyzed or applied; wait until it finishes.'; // @translate

    private $entityManager;
    private $api;
    private $dispatcher;
    private $reader;
    private $structureWriter;
    private $config;
    private $siteId;

    /**
     * @param \Doctrine\ORM\EntityManager $entityManager
     * @param \Omeka\Api\Manager $api
     * @param \Omeka\Job\Dispatcher $dispatcher
     * @param array $config The application configuration
     * @param int|null $siteId The configured «Currículo» site, or null for none
     */
    public function __construct(
        $entityManager,
        $api,
        $dispatcher,
        Reader $reader,
        StructureWriter $structureWriter,
        array $config,
        ?int $siteId = null
    ) {
        $this->entityManager = $entityManager;
        $this->api = $api;
        $this->dispatcher = $dispatcher;
        $this->reader = $reader;
        $this->structureWriter = $structureWriter;
        $this->config = $config;
        $this->siteId = $siteId;
    }

    /**
     * Loaded version, when it was applied, active and retired items, the «Currículo» site and the
     * imports, newest first.
     */
    public function overview(): array
    {
        $this->recoverStalled();
        $sets = $this->structureWriter->findItemSets($this->uriBase());
        $imports = $this->repository()->findBy([], ['id' => 'DESC']);
        $appliedAt = null;
        foreach ($imports as $import) {
            if ($import->getStatus() === CurriculumImport::STATUS_APPLIED) {
                $appliedAt = $import->getModified() ?? $import->getCreated();
                break;
            }
        }
        $active = 0;
        if ($sets['curriculum'] !== null) {
            $active = $this->api->search('items', [
                'item_set_id' => $sets['curriculum'],
                'property' => [['property' => 'skos:changeNote', 'type' => 'nex']],
                'limit' => 0,
            ])->getTotalResults();
        }
        $retired = 0;
        if ($sets['retired'] !== null) {
            $retired = $this->api->search('items', ['item_set_id' => $sets['retired'], 'limit' => 0])
                ->getTotalResults();
        }
        return [
            'version' => $this->structureWriter->loadedVersion($sets['curriculum']),
            'appliedAt' => $appliedAt,
            'active' => $active,
            'retired' => $retired,
            'site' => $this->siteOverview($sets),
            'imports' => $imports,
        ];
    }

    /**
     * Start adding the loaded curriculum to the configured site.
     *
     * @throws ImportException
     */
    public function assignSite(): void
    {
        if ($this->siteId === null) {
            throw new ImportException('Choose the curriculum site in the module configuration first.'); // @translate
        }
        $sets = $this->structureWriter->findItemSets($this->uriBase());
        if ($sets['curriculum'] === null) {
            throw new ImportException('No curriculum has been loaded yet.'); // @translate
        }
        $this->checkNothingRunning();
        $this->dispatcher->dispatch(AssignSite::class, ['site_id' => $this->siteId]);
    }

    /**
     * Check an uploaded release, store its files and start its analysis. Nothing is saved when a
     * check fails.
     *
     * @throws ReleaseException|ImportException
     */
    public function upload(
        string $jsonPath,
        string $checksumPath,
        string $vocabularyPath,
        User $owner
    ): CurriculumImport {
        $this->checkNothingRunning();
        $release = $this->reader->read($jsonPath, $checksumPath, $vocabularyPath);
        if ($release->getUriBase() !== $this->uriBase()) {
            throw new ReleaseException(
                'The release publishes its URIs under %s, not under %s.', // @translate
                $release->getUriBase(),
                $this->uriBase()
            );
        }
        $sets = $this->structureWriter->findItemSets($this->uriBase());
        Reader::checkNotOlder($release->getVersion(), $this->structureWriter->loadedVersion($sets['curriculum']));

        $import = new CurriculumImport();
        $import->setVersion($release->getVersion());
        $import->setStatus(CurriculumImport::STATUS_ANALYZING);
        $import->setOwner($owner);
        $this->entityManager->persist($import);
        $this->entityManager->flush();

        $directory = $this->directory($import);
        mkdir($directory, 0775, true);
        foreach (array_combine(self::RELEASE_FILES, [$jsonPath, $checksumPath, $vocabularyPath]) as $name => $path) {
            copy($path, $directory . '/' . $name);
        }
        return $this->dispatch(Analyze::class, $import);
    }

    /**
     * Analyze an import again, after errors, an interrupted apply step or changes in Omeka.
     */
    public function analyze(CurriculumImport $import): void
    {
        $this->recoverStalled();
        if (!in_array($import->getStatus(), self::ANALYZABLE, true)) {
            throw new ImportException('This import cannot be analyzed now.'); // @translate
        }
        $this->checkNothingRunning();
        $import->setStatus(CurriculumImport::STATUS_ANALYZING);
        $import->setAnalyzeJob(null);
        $this->entityManager->flush();
        $this->dispatch(Analyze::class, $import);
    }

    /**
     * Start applying the approved report. The import is marked as applying before the job is sent,
     * so no other import can be applied, analyzed or uploaded until the job ends.
     */
    public function apply(CurriculumImport $import): void
    {
        $this->recoverStalled();
        if ($import->getStatus() !== CurriculumImport::STATUS_READY) {
            throw new ImportException('Only an analyzed import without errors can be applied.'); // @translate
        }
        $this->checkNothingRunning();
        $import->setStatus(CurriculumImport::STATUS_APPLYING);
        $import->setApplyJob(null);
        $this->entityManager->flush();
        $this->dispatch(Apply::class, $import);
    }

    /**
     * Delete an import that was not applied, with its files.
     */
    public function discard(CurriculumImport $import): void
    {
        $this->recoverStalled();
        if (in_array($import->getStatus(), self::KEPT, true)) {
            throw new ImportException('Applied imports and imports in progress cannot be discarded.'); // @translate
        }
        $directory = $this->directory($import);
        if (is_dir($directory) && !is_link($directory)) {
            foreach (glob($directory . '/*') as $file) {
                if (is_file($file) || is_link($file)) {
                    unlink($file);
                }
            }
            rmdir($directory);
        }
        $this->entityManager->remove($import);
        $this->entityManager->flush();
    }

    /**
     * The summary of the report (resumen.json), or null before the analysis.
     */
    public function summary(CurriculumImport $import): ?array
    {
        $path = $this->directory($import) . '/' . Synchronizer::SUMMARY;
        return is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
    }

    /**
     * One page of a list of the report (new, modified or retired), reading only its lines.
     */
    public function page(CurriculumImport $import, string $list, int $page, int $perPage): array
    {
        if (!isset(Synchronizer::LISTS[$list])) {
            throw new ImportException('Unknown list "%s".', $list);
        }
        $path = $this->directory($import) . '/' . Synchronizer::LISTS[$list];
        if (!is_file($path)) {
            return [];
        }
        $file = new SplFileObject($path);
        $file->seek(max(0, ($page - 1) * $perPage));
        $entries = [];
        while (count($entries) < $perPage && !$file->eof()) {
            $line = trim((string) $file->current());
            if ($line !== '') {
                $entries[] = json_decode($line, true);
            }
            $file->next();
        }
        return $entries;
    }

    public function find(int $id): ?CurriculumImport
    {
        return $this->entityManager->find(CurriculumImport::class, $id);
    }

    /**
     * Start a job on the import and record it. With Omeka's synchronous strategy the job runs
     * inside dispatch() and the entity manager is cleared afterwards, so the import is read again
     * and the job is attached by reference; the status the job left is kept.
     */
    private function dispatch(string $jobClass, CurriculumImport $import): CurriculumImport
    {
        $id = $import->getId();
        try {
            $job = $this->dispatcher->dispatch($jobClass, ['import_id' => $id]);
        } catch (Throwable $e) {
            $this->releaseAfterFailedDispatch($id);
            throw $e;
        }
        $import = $this->find($id);
        $reference = $this->entityManager->getReference(Job::class, $job->getId());
        if ($jobClass === Apply::class) {
            $import->setApplyJob($reference);
        } else {
            $import->setAnalyzeJob($reference);
        }
        $this->entityManager->flush();
        return $import;
    }

    /**
     * The job could not be sent, or it failed inside a synchronous dispatch before saving a status:
     * leave the import where it can be analyzed again instead of blocking every other action.
     */
    private function releaseAfterFailedDispatch(int $id): void
    {
        try {
            $import = $this->find($id);
            if ($import !== null && in_array($import->getStatus(), self::RUNNING, true)) {
                $import->setStatus(self::recoveredStatus($import));
                $this->entityManager->flush();
            }
        } catch (Throwable $e) {
            // The original error is the one to report; recoverStalled() releases the import later.
        }
    }

    private function checkNothingRunning(): void
    {
        $this->recoverStalled();
        if ($this->repository()->findBy(['status' => self::RUNNING])) {
            throw new ImportException(self::BUSY);
        }
    }

    /**
     * Release imports left analyzing or applying by a job that no longer runs: it ended without
     * saving a status (a fatal error, a closed entity manager, a stopped job), its process is gone,
     * or it has run longer than STALLED_AFTER. They become stale or interrupted, so they can be
     * analyzed again or discarded.
     */
    private function recoverStalled(): void
    {
        $changed = false;
        foreach ($this->repository()->findBy(['status' => self::RUNNING]) as $import) {
            if (!$this->mayStillRun($import)) {
                $import->setStatus(self::recoveredStatus($import));
                $changed = true;
            }
        }
        if ($changed) {
            $this->entityManager->flush();
        }
    }

    private function mayStillRun(CurriculumImport $import): bool
    {
        $job = $import->getStatus() === CurriculumImport::STATUS_APPLYING
            ? $import->getApplyJob()
            : $import->getAnalyzeJob();
        if ($job !== null) {
            if (!in_array($job->getStatus(), self::JOB_RUNNING, true)) {
                return false;
            }
            if ($job->getPid() !== null && !self::processExists((int) $job->getPid())) {
                return false;
            }
        }
        // Without a job the dispatch is about to record it; a job that never started has no date.
        $since = ($job === null ? null : $job->getStarted()) ?? $import->getModified() ?? $import->getCreated();
        return $since === null || time() - $since->getTimestamp() < self::STALLED_AFTER;
    }

    private static function recoveredStatus(CurriculumImport $import): string
    {
        return $import->getStatus() === CurriculumImport::STATUS_APPLYING
            ? CurriculumImport::STATUS_INTERRUPTED
            : CurriculumImport::STATUS_STALE;
    }

    /**
     * Whether a process runs on this host. Omeka starts background jobs on the web server host.
     */
    private static function processExists(int $pid): bool
    {
        if (function_exists('posix_kill')) {
            // EPERM (1): the process exists but belongs to another user.
            return posix_kill($pid, 0) || posix_get_last_error() === 1;
        }
        return is_dir('/proc') ? is_dir('/proc/' . $pid) : true;
    }

    /**
     * The configured site: its title (null when it no longer exists) and how many curriculum
     * items are outside it; null when no site is configured.
     */
    private function siteOverview(array $sets): ?array
    {
        if ($this->siteId === null) {
            return null;
        }
        $found = $this->api->search('sites', ['id' => $this->siteId])->getContent();
        if (!$found) {
            return ['id' => $this->siteId, 'title' => null, 'outside' => 0];
        }
        $itemSetIds = array_values(array_filter($sets, function ($id) {
            return $id !== null;
        }));
        $outside = 0;
        if ($itemSetIds) {
            $outside = (new SiteAssigner($this->api))->countItemsOutside($this->siteId, $itemSetIds);
        }
        return ['id' => $this->siteId, 'title' => $found[0]->title(), 'outside' => $outside];
    }

    private function directory(CurriculumImport $import): string
    {
        return Module::filesPath($this->config) . '/' . $import->getId();
    }

    private function uriBase(): string
    {
        return $this->config['educationalcurriculum']['uri_base'];
    }

    private function repository()
    {
        return $this->entityManager->getRepository(CurriculumImport::class);
    }
}
