<?php

namespace App\Services\BigQuery;

use App\Models\Project;
use App\Models\User;
use App\Services\Project\ActiveProjectService;
use Google\Cloud\BigQuery\BigQueryClient;
use Google\Cloud\Core\Exception\ServiceException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class BigQueryDatasetService
{
    public function __construct(private readonly ActiveProjectService $activeProject)
    {
    }

    /**
     * @return list<array{id: string, location: string|null}>
     */
    public function listForRequest(User $user, Request $request): array
    {
        $validated = $request->validate([
            'gcp_project_id' => ['nullable', 'string', 'max:255'],
            'project_id' => ['nullable', 'integer'],
            'service_account' => ['nullable', 'file', 'mimes:json', 'max:2048'],
        ]);

        if ($request->hasFile('service_account')) {
            /** @var UploadedFile $file */
            $file = $request->file('service_account');

            return $this->listFromUploadedKey($file, $validated['gcp_project_id'] ?? null);
        }

        $project = $this->projectForStoredKey($user, isset($validated['project_id']) ? (int) $validated['project_id'] : null);
        $connection = $project->bigQueryConnection;

        if (! $connection?->service_account_path || ! $connection->gcp_project_id) {
            throw new RuntimeException('Upload a service account JSON key to load datasets.');
        }

        if (! Storage::disk('local')->exists($connection->service_account_path)) {
            throw new RuntimeException('Service account JSON file could not be found on the server.');
        }

        return $this->listDatasets(
            $connection->gcp_project_id,
            Storage::disk('local')->path($connection->service_account_path),
            $connection->location
        );
    }

    /**
     * @return list<array{id: string, location: string|null}>
     */
    private function listFromUploadedKey(UploadedFile $file, ?string $gcpProjectId): array
    {
        $contents = file_get_contents($file->getRealPath());
        $parsed = is_string($contents) ? json_decode($contents, true) : null;
        $projectId = trim((string) ($gcpProjectId ?: ($parsed['project_id'] ?? '')));

        if ($projectId === '') {
            throw new RuntimeException('The service account JSON does not include a project_id.');
        }

        $temporaryPath = 'bigquery/tmp/'.Str::uuid().'.json';
        Storage::disk('local')->put($temporaryPath, $contents ?: '');

        try {
            return $this->listDatasets($projectId, Storage::disk('local')->path($temporaryPath), null);
        } finally {
            Storage::disk('local')->delete($temporaryPath);
        }
    }

    /**
     * @return list<array{id: string, location: string|null}>
     */
    private function listDatasets(string $projectId, string $keyPath, ?string $location): array
    {
        try {
            $client = new BigQueryClient([
                'projectId' => $projectId,
                'keyFilePath' => $keyPath,
                'location' => $location ?: 'US',
            ]);

            $datasets = [];
            foreach ($client->datasets() as $dataset) {
                $info = $dataset->info();
                $datasets[] = [
                    'id' => $dataset->id(),
                    'location' => isset($info['location']) ? (string) $info['location'] : null,
                ];
            }
        } catch (ServiceException $exception) {
            throw new RuntimeException('Unable to list BigQuery datasets: '.$exception->getMessage(), previous: $exception);
        } catch (Throwable $exception) {
            throw new RuntimeException('Unable to list BigQuery datasets: '.$exception->getMessage(), previous: $exception);
        }

        if ($datasets === []) {
            throw new RuntimeException('No BigQuery datasets were found for this project.');
        }

        usort($datasets, function (array $left, array $right): int {
            $leftGa4 = str_starts_with($left['id'], 'analytics_') ? 0 : 1;
            $rightGa4 = str_starts_with($right['id'], 'analytics_') ? 0 : 1;

            return [$leftGa4, $left['id']] <=> [$rightGa4, $right['id']];
        });

        return $datasets;
    }

    private function projectForStoredKey(User $user, ?int $projectId): Project
    {
        if ($projectId) {
            return $this->activeProject->findProjectForUser($user, $projectId)->load('bigQueryConnection');
        }

        $project = $this->activeProject->resolve($user);

        if (! $project) {
            throw new RuntimeException('Upload a service account JSON key to load datasets.');
        }

        return $project->loadMissing('bigQueryConnection');
    }
}
