<?php

namespace App\Http\Requests;

use App\Enums\RecordStatus;
use App\Models\Agent;
use App\Models\Enquiry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ChangeEnquiryAgentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $enquiry = $this->route('enquiry');

        return $enquiry instanceof Enquiry && ($this->user()?->can('manageAgent', $enquiry) ?? false);
    }

    protected function prepareForValidation(): void
    {
        $involved = filter_var($this->input('agent_involved', false), FILTER_VALIDATE_BOOL);

        $this->merge([
            'agent_involved' => $involved,
            'agent_id' => $involved && $this->filled('agent_id') ? $this->input('agent_id') : null,
            'reason' => filled($this->input('reason')) ? trim((string) $this->input('reason')) : null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'agent_involved' => ['required', 'boolean'],
            'agent_id' => ['nullable', 'integer', Rule::requiredIf(fn () => $this->boolean('agent_involved')), Rule::exists('agents', 'id')],
            'reason' => ['nullable', 'string', 'max:1000'],
            'confirm_agent_change' => ['accepted'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            if ($validator->errors()->isNotEmpty() || ! $this->boolean('agent_involved')) {
                return;
            }

            $enquiry = $this->route('enquiry');
            $currentAgentId = $enquiry instanceof Enquiry ? $enquiry->agent_id : null;
            $agent = Agent::query()->find($this->input('agent_id'));

            if (! $agent || ($agent->status !== RecordStatus::Active && (int) $agent->id !== (int) $currentAgentId)) {
                $validator->errors()->add('agent_id', __('filing.agent_inactive'));
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'agent_involved' => __('ui.enquiries.agent_involved'),
            'agent_id' => __('ui.enquiries.current_agent'),
            'reason' => __('ui.enquiries.change_reason'),
            'confirm_agent_change' => __('ui.enquiries.confirm_agent_change'),
        ];
    }
}
