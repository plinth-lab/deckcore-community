<?php

namespace Plinth\DeckCore\Core\Preference;

/** Development-only file preference store; formal business modules should use the database store. */
class FilePreferenceStore implements PreferenceStoreInterface
{
    private $dir;

    public function __construct($dir)
    {
        $this->dir = rtrim($dir, DIRECTORY_SEPARATOR);
        if (!is_dir($this->dir)) {
            mkdir($this->dir, 0777, true);
        }
    }

    public function get(array $scope)
    {
        $path = $this->path($scope);
        if (!is_file($path)) {
            return [];
        }

        $data = json_decode(file_get_contents($path), true);
        return is_array($data) ? $data : [];
    }

    public function save(array $scope, array $payload, $expectedRevision = null)
    {
        $current = $this->get($scope);
        $currentRevision = isset($current['_meta']['revision']) ? (int)$current['_meta']['revision'] : 0;
        if ($expectedRevision !== null && (int)$expectedRevision !== $currentRevision) {
            throw new PreferenceRevisionConflictException('DeckCore preference revision conflict.');
        }
        $payload['_meta'] = [
            'revision' => $currentRevision + 1,
            'updatedAt' => date('c'),
        ];

        file_put_contents($this->path($scope), json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
        return $payload;
    }

    public function reset(array $scope)
    {
        $path = $this->path($scope);
        if (is_file($path)) {
            unlink($path);
        }
    }

    private function path(array $scope)
    {
        $key = implode('|', [
            $this->aucUsername($scope),
            isset($scope['pageKey']) ? $scope['pageKey'] : '',
            isset($scope['tableKey']) ? $scope['tableKey'] : 'main',
            isset($scope['type']) ? $scope['type'] : '',
        ]);

        return $this->dir . DIRECTORY_SEPARATOR . sha1($key) . '.json';
    }

    private function aucUsername(array $scope)
    {
        foreach (['aucUsername', 'subjectKey', 'userName'] as $key) {
            if (isset($scope[$key]) && $scope[$key] !== '') {
                return (string)$scope[$key];
            }
        }
        if (isset($scope['userId']) && $scope['userId'] !== '') {
            return (string)$scope['userId'];
        }

        return '';
    }
}
