<?php

namespace App\Http\Requests;

use App\Models\Service;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveServiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $service = $this->route('service');

        if ($service instanceof Service) {
            return $this->user()?->can('update', $service) ?? false;
        }

        return $this->user()?->can('create', Service::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $industries = $this->input('industries', []);

        $this->merge([
            'code' => strtoupper(trim((string) $this->input('code', ''))),
            'name' => trim((string) $this->input('name', '')),
            'category' => trim((string) $this->input('category', '')),
            'description' => trim((string) $this->input('description', '')),
            'detailed_description' => $this->blankToNull('detailed_description'),
            'expected_processing_days' => $this->blankToNull('expected_processing_days'),
            'internal_notes' => $this->blankToNull('internal_notes'),
            'industries' => is_array($industries) ? array_values($industries) : [],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $service = $this->route('service');

        return [
            'code' => ['required', 'string', 'regex:/^[A-Z0-9]+(?:-[A-Z0-9]+)*$/', 'max:30', Rule::unique('services', 'code')->ignore($service instanceof Service ? $service->id : null)],
            'name' => ['required', 'string', 'min:2', 'max:160'],
            'category' => ['required', 'string', 'min:2', 'max:80'],
            'description' => ['required', 'string', 'max:500'],
            'detailed_description' => ['nullable', 'string', 'max:5000'],
            'expected_processing_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'internal_notes' => ['nullable', 'string', 'max:2000'],
            'industries' => ['array'],
            'industries.*' => ['string', Rule::in(config('industries.categories', []))],
            'sync_documents' => ['sometimes', 'boolean'],
            'sync_workflow' => ['sometimes', 'boolean'],
            'workflow_template_id' => ['nullable', 'integer', Rule::exists('workflow_templates', 'id')],
            'document_rows' => ['nullable', 'array'],
            'document_rows.*.master_document_id' => ['nullable', 'integer', Rule::exists('master_documents', 'id')],
            'document_rows.*.is_required' => ['nullable', 'boolean'],
            'document_rows.*.instructions' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function serviceAttributes(): array
    {
        return $this->safe()->except(['industries', 'sync_documents', 'sync_workflow', 'workflow_template_id', 'document_rows']);
    }

    /**
     * @return list<string>
     */
    public function industries(): array
    {
        return array_values($this->validated('industries') ?? []);
    }

    /**
     * @return list<array{master_document_id: int, is_required: bool, instructions: ?string}>|null
     */
    public function documentRows(): ?array
    {
        if (! $this->boolean('sync_documents')) {
            return null;
        }

        return collect($this->input('document_rows', []))
            ->filter(fn ($row) => is_array($row) && filled($row['master_document_id'] ?? null))
            ->map(fn (array $row) => [
                'master_document_id' => (int) $row['master_document_id'],
                'is_required' => filter_var($row['is_required'] ?? false, FILTER_VALIDATE_BOOL),
                'instructions' => filled($row['instructions'] ?? null) ? $row['instructions'] : null,
            ])
            ->values()
            ->all();
    }

    private function blankToNull(string $key): ?string
    {
        $value = trim((string) $this->input($key, ''));

        return $value === '' ? null : $value;
    }
}
