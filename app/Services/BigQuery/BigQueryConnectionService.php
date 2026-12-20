<?php

namespace App\Services\BigQuery;

use App\Models\BigQueryConnection;
use App\Models\Project;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class BigQueryConnectionService
{
    public function upsertFromRequest(Project $project, Request $request, bool $requireFile): BigQueryConnection
    {
        $existing = $project->bigQueryConnection;

        $validated = $request->validate([
            'gcp_project_id' => ['required', 'string', 'max:255'],
            'dataset_id' => ['required', 'string', 'max:255'],
            'location' => ['nullable', 'string', 'max:32'],
            'service_account' => [
                $requireFile ? 'required' : 'nullable',
                'file',
                'mimes:json',
                'max:2048',
            ],
        ]);

        $path = $existing?->service_account_path;
        $filename = $existing?->service_account_filename;
        $json = $existing?->service_account_json;

        if ($request->hasFile('service_account')) {
            /** @var UploadedFile $file */
            $file = $request->file('service_account');
            $contents = $file->get();
            $parsed = is_string($contents) ? json_decode($contents, true) : null;

            if (! is_array($parsed)) {
                throw new RuntimeException('The service account file is not valid JSON.');
            }

            $json = $parsed;
            $filename = $file->getClientOriginalName();
            $path = $file->storeAs(
                "bigquery/{$project->id}",
                'service-account.json',
                'local'
            );
        }

        if (! filled($json) && ! $path) {
            throw new RuntimeException('Service account JSON file is required.');
        }

        return BigQueryConnection::updateOrCreate(
            ['project_id' => $project->id],
            [
                'gcp_project_id' => $validated['gcp_project_id'],
                'dataset_id' => $validated['dataset_id'],
                'location' => $validated['location'] ?? 'US',
                'service_account_path' => $path,
                'service_account_filename' => $filename,
                'service_account_json' => $json,
                'is_connected' => true,
                'selected_report' => $existing?->selected_report ?? 'GA4 purchase attribution export',
                'connected_at' => now(),
            ]
        );
    }

    public function deleteStorageForProject(int $projectId): void
    {
        Storage::disk('local')->deleteDirectory("bigquery/{$projectId}");
    }
}
