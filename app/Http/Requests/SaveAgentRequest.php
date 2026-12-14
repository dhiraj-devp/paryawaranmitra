<?php

namespace App\Http\Requests;

use App\Models\Agent;
use Illuminate\Foundation\Http\FormRequest;

class SaveAgentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $agent = $this->route('agent');

        if ($agent instanceof Agent) {
            return $this->user()?->can('update', $agent) ?? false;
        }

        return $this->user()?->can('create', Agent::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $merged = [];

        foreach (['contact_name', 'alternate_mobile', 'email', 'office_address', 'notes'] as $key) {
            $value = trim((string) $this->input($key, ''));
            $merged[$key] = $value === '' ? null : $value;
        }

        $merged['name'] = trim((string) $this->input('name', ''));
        $merged['mobile'] = trim((string) $this->input('mobile', ''));

        $this->merge($merged);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:160'],
            'contact_name' => ['nullable', 'string', 'max:120'],
            'mobile' => ['required', 'string', 'max:20', 'regex:/^[0-9+\-\s()]{8,20}$/'],
            'alternate_mobile' => ['nullable', 'string', 'max:20', 'regex:/^[0-9+\-\s()]{8,20}$/'],
            'email' => ['nullable', 'email', 'max:255'],
            'office_address' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function agentAttributes(): array
    {
        return $this->safe()->only([
            'name',
            'contact_name',
            'mobile',
            'alternate_mobile',
            'email',
            'office_address',
            'notes',
        ]);
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'name' => __('filing.agent_name'),
            'contact_name' => __('filing.agent_contact'),
            'mobile' => __('filing.agent_mobile'),
            'alternate_mobile' => __('filing.agent_alternate_mobile'),
            'email' => __('filing.agent_email'),
            'office_address' => __('filing.agent_address'),
            'notes' => __('filing.agent_notes'),
        ];
    }
}
