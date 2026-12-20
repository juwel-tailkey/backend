<?php

namespace App\Services\BigQuery;

use App\Models\BigQueryConnection;
use App\Models\Project;
use Google\Cloud\BigQuery\BigQueryClient;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class BigQueryClientFactory
{
    public function forProject(Project $project): BigQueryClient
    {
        $project->loadMissing('bigQueryConnection');
        $connection = $project->bigQueryConnection;

        if (! $connection?->is_connected) {
            throw new RuntimeException('BigQuery is not connected for this project.');
        }

        if (! $connection->dataset_id) {
            throw new RuntimeException('BigQuery dataset ID is required for this project.');
        }

        return new BigQueryClient($this->clientOptions($connection));
    }

    public function connectionFor(Project $project): BigQueryConnection
    {
        $project->loadMissing('bigQueryConnection');
        $connection = $project->bigQueryConnection;

        if (! $connection?->is_connected) {
            throw new RuntimeException('BigQuery is not connected for this project.');
        }

        if (! $connection->dataset_id) {
            throw new RuntimeException('BigQuery dataset ID is required for this project.');
        }

        return $connection;
    }

    /**
     * @return array{projectId: string, location: string, keyFile?: array<string, mixed>, keyFilePath?: string}
     */
    public function clientOptions(BigQueryConnection $connection): array
    {
        $options = [
            'projectId' => $connection->gcp_project_id,
            'location' => $connection->location ?: 'US',
        ];

        $keyFile = $this->decodeStoredKey($connection);
        if ($keyFile) {
            $options['keyFile'] = $keyFile;

            return $options;
        }

        $options['keyFilePath'] = $this->resolveKeyPath($connection);

        return $options;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeStoredKey(BigQueryConnection $connection): ?array
    {
        $stored = $connection->service_account_json;

        if (is_array($stored) && $stored !== []) {
            return $stored;
        }

        if (! is_string($stored) || ! filled($stored)) {
            return null;
        }

        $decoded = json_decode($stored, true);

        if (! is_array($decoded)) {
            throw new RuntimeException('Service account JSON is invalid.');
        }

        return $decoded;
    }

    private function resolveKeyPath(BigQueryConnection $connection): string
    {
        if (! $connection->service_account_path) {
            throw new RuntimeException('Service account JSON is missing for this project.');
        }

        if (! Storage::disk('local')->exists($connection->service_account_path)) {
            throw new RuntimeException('Service account JSON file could not be found on the server.');
        }

        return Storage::disk('local')->path($connection->service_account_path);
    }
}
