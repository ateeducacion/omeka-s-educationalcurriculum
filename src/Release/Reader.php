<?php
declare(strict_types=1);

namespace EducationalCurriculum\Release;

/**
 * Reads and validates the files of a curriculum release before anything uses them.
 */
class Reader
{
    /**
     * @param string $jsonPath curriculo.json
     * @param string $checksumPath curriculo.json.sha256, in sha256sum format
     * @param string $vocabularyPath cur.ttl
     * @throws ReleaseException
     */
    public function read(string $jsonPath, string $checksumPath, string $vocabularyPath): Release
    {
        $this->checkChecksum($jsonPath, $checksumPath);

        $data = json_decode((string) file_get_contents($jsonPath), true);
        if (!is_array($data)) {
            throw new ReleaseException('curriculo.json is not valid JSON.'); // @translate
        }
        $version = $this->requireString($data, ['corpus', 'version']);
        $uriBase = $this->requireString($data, ['corpus', 'uri_base']);
        $licenseUrl = $this->requireString($data, ['corpus', 'licencia', 'url']);
        if (!preg_match('/^\d+\.\d+\.\d+$/', $version)) {
            throw new ReleaseException(
                'corpus.version "%s" is not a version number like 1.1.2.', // @translate
                $version
            );
        }
        $nodes = $this->requireNodes($data);
        $this->checkVocabulary($vocabularyPath, $uriBase);

        return new Release($version, $uriBase, $licenseUrl, $nodes, $vocabularyPath);
    }

    /**
     * @throws ReleaseException When the version is older than the loaded one
     */
    public static function checkNotOlder(string $version, ?string $loadedVersion): void
    {
        if ($loadedVersion !== null && version_compare($version, $loadedVersion, '<')) {
            throw new ReleaseException(
                'Version %s is older than the loaded version %s.', // @translate
                $version,
                $loadedVersion
            );
        }
    }

    private function checkChecksum(string $jsonPath, string $checksumPath): void
    {
        $line = is_readable($checksumPath) ? (string) file_get_contents($checksumPath) : '';
        if (!preg_match('/^([0-9a-f]{64}) [ *]curriculo\.json\s*$/i', $line, $matches)) {
            throw new ReleaseException('The checksum file must contain "<sha256>  curriculo.json".'); // @translate
        }
        if (!is_readable($jsonPath) || !hash_equals(strtolower($matches[1]), hash_file('sha256', $jsonPath))) {
            throw new ReleaseException('The sha256 checksum does not match curriculo.json.'); // @translate
        }
    }

    private function requireString(array $data, array $path): string
    {
        $value = $data;
        foreach ($path as $key) {
            $value = is_array($value) ? ($value[$key] ?? null) : null;
        }
        if (!is_string($value) || $value === '') {
            throw new ReleaseException(
                'curriculo.json has no %s.', // @translate
                implode('.', $path)
            );
        }
        return $value;
    }

    private function requireNodes(array $data): array
    {
        if (!isset($data['nodos'])) {
            throw new ReleaseException(
                'curriculo.json has no %s.', // @translate
                'nodos'
            );
        }
        $nodes = $data['nodos'];
        if (!is_array($nodes) || array_values($nodes) !== $nodes) {
            throw new ReleaseException('nodos must be a list.'); // @translate
        }
        $seen = [];
        foreach ($nodes as $index => $node) {
            if (!is_array($node) || !is_string($node['id'] ?? null) || !is_string($node['tipo'] ?? null)) {
                throw new ReleaseException('Node %d in nodos has no id or tipo.', $index + 1); // @translate
            }
            if (isset($seen[$node['id']])) {
                throw new ReleaseException(
                    'Nodes %d and %d in nodos have the same id %s.', // @translate
                    $seen[$node['id']],
                    $index + 1,
                    $node['id']
                );
            }
            $seen[$node['id']] = $index + 1;
        }
        return $nodes;
    }

    private function checkVocabulary(string $vocabularyPath, string $uriBase): void
    {
        $turtle = is_readable($vocabularyPath) ? file_get_contents($vocabularyPath) : false;
        if ($turtle === false || $turtle === '') {
            throw new ReleaseException('cur.ttl cannot be read.'); // @translate
        }
        $namespace = $uriBase . 'def/cur#';
        if (strpos($turtle, '<' . $namespace . '>') === false) {
            throw new ReleaseException('cur.ttl does not declare the namespace %s.', $namespace); // @translate
        }
    }
}
