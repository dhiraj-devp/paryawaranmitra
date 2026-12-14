<?php

namespace App\Http\Requests;

use App\Enums\EnquirySource;
use App\Enums\RecordStatus;
use App\Models\Agent;
use App\Models\Client;
use App\Models\Enquiry;
use App\Models\IndustryUnit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveEnquiryRequest extends FormRequest
{
    public function authorize(): bool
    {
        $enquiry = $this->route('enquiry');

        if ($enquiry instanceof Enquiry) {
            return $this->user()?->can('update', $enquiry) ?? false;
        }

        return $this->user()?->can('create', Enquiry::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $merged = [];

        foreach ([
            'client_id',
            'industry_unit_id',
            'service_id',
            'assigned_to',
            'agent_id',
            'email',
            'internal_notes',
            'next_follow_up_on',
            'product_name',
            'official_person_name',
            'official_person_mobile',
            'official_person_address',
            'official_person_designation',
            'official_person_email',
        ] as $key) {
            if ($this->exists($key) && $this->input($key) === '') {
                $merged[$key] = null;
            }
        }

        $agentInvolved = $this->exists('agent_involved')
            ? filter_var($this->input('agent_involved'), FILTER_VALIDATE_BOOL)
            : false;

        $officialInvolved = $this->exists('official_person_involved')
            ? filter_var($this->input('official_person_involved'), FILTER_VALIDATE_BOOL)
            : false;

        $merged['agent_involved'] = $agentInvolved;
        $merged['official_person_involved'] = $officialInvolved;

        if (! $agentInvolved) {
            $merged['agent_id'] = null;
        }

        if (! $officialInvolved) {
            $merged['official_person_name'] = null;
            $merged['official_person_mobile'] = null;
            $merged['official_person_address'] = null;
            $merged['official_person_designation'] = null;
            $merged['official_person_email'] = null;
        }

        $hasRecipientInput = $this->exists('follow_up_recipients_submitted')
            || $this->exists('follow_up_agent')
            || $this->exists('follow_up_official_person')
            || $this->exists('follow_up_client');

        if ($hasRecipientInput) {
            $merged['follow_up_agent'] = filter_var($this->input('follow_up_agent', false), FILTER_VALIDATE_BOOL);
            $merged['follow_up_official_person'] = filter_var($this->input('follow_up_official_person', false), FILTER_VALIDATE_BOOL);
            $merged['follow_up_client'] = filter_var($this->input('follow_up_client', false), FILTER_VALIDATE_BOOL);
        } else {
            $merged['follow_up_agent'] = false;
            $merged['follow_up_official_person'] = false;
            $merged['follow_up_client'] = true;
        }

        $enquiry = $this->route('enquiry');
        $editingSameLinks = $enquiry instanceof Enquiry
            && (string) $this->input('client_id', '') === (string) ($enquiry->client_id ?? '')
            && (string) $this->input('industry_unit_id', '') === (string) ($enquiry->industry_unit_id ?? '');

        if ($this->filled('client_id') && ! $editingSameLinks) {
            $contactName = trim((string) $this->input('contact_name', ''));
            $mobile = trim((string) $this->input('mobile', ''));

            if ($contactName === '' || $mobile === '' || ! $this->exists('email')) {
                $client = Client::query()->find($this->input('client_id'));
                $unit = $this->filled('industry_unit_id')
                    ? IndustryUnit::query()
                        ->where('client_id', $this->input('client_id'))
                        ->find($this->input('industry_unit_id'))
                    : null;

                if ($contactName === '' && $client) {
                    $merged['contact_name'] = $unit?->owner_name
                        ?: ($unit?->site_contact_name
                            ?: ($client->contact_name ?: $client->legal_name));
                }

                if ($mobile === '' && $client) {
                    $merged['mobile'] = $unit?->site_contact_phone ?: ($client->phone ?: '');
                }

                if (! $this->exists('email') && $client && filled($client->email)) {
                    $merged['email'] = $client->email;
                }
            }
        }

        $this->merge($merged);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $enquiry = $this->route('enquiry');
        $currentAssignee = $enquiry instanceof Enquiry ? $enquiry->assigned_to : null;

        return [
            'enquiry_date' => ['required', 'date', 'before_or_equal:today'],
            'client_id' => ['nullable', 'integer', Rule::exists('clients', 'id')],
            'industry_unit_id' => ['nullable', 'integer', Rule::exists('industry_units', 'id')],
            'contact_name' => ['required', 'string', 'min:2', 'max:160'],
            'mobile' => ['required', 'string', 'max:20', 'regex:/^[0-9+\-\s()]{8,20}$/'],
            'email' => ['nullable', 'email', 'max:160'],
            'source' => ['required', Rule::enum(EnquirySource::class)],
            'service_id' => ['nullable', 'integer', Rule::exists('services', 'id')],
            'product_name' => ['nullable', 'string', 'max:255'],
            'agent_involved' => ['required', 'boolean'],
            'agent_id' => ['nullable', 'integer', Rule::requiredIf(fn () => $this->boolean('agent_involved')), Rule::exists('agents', 'id')],
            'official_person_involved' => ['required', 'boolean'],
            'official_person_name' => ['nullable', 'string', 'min:2', 'max:160', Rule::requiredIf(fn () => $this->boolean('official_person_involved'))],
            'official_person_mobile' => ['nullable', 'string', 'max:20', 'regex:/^[0-9+\-\s()]{8,20}$/', Rule::requiredIf(fn () => $this->boolean('official_person_involved'))],
            'official_person_address' => ['nullable', 'string', 'max:500'],
            'official_person_designation' => ['nullable', 'string', 'max:120'],
            'official_person_email' => ['nullable', 'email', 'max:255'],
            'follow_up_agent' => ['required', 'boolean'],
            'follow_up_official_person' => ['required', 'boolean'],
            'follow_up_client' => ['required', 'boolean'],
            'requirement' => ['required', 'string', 'min:2', 'max:5000'],
            'internal_notes' => ['nullable', 'string', 'max:2000'],
            'assigned_to' => ['nullable', 'integer', Rule::exists('users', 'id')->where(function ($query) use ($currentAssignee) {
                if ($this->input('assigned_to') !== null && (int) $this->input('assigned_to') === (int) $currentAssignee) {
                    return;
                }

                $query->where('is_active', true);
            })],
            'next_follow_up_on' => ['nullable', 'date'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $enquiry = $this->route('enquiry');
            $currentAgentId = $enquiry instanceof Enquiry ? $enquiry->agent_id : null;
            $agentInvolved = $this->boolean('agent_involved');
            $officialInvolved = $this->boolean('official_person_involved');
            $agent = null;

            if ($agentInvolved && $this->filled('agent_id')) {
                $agent = Agent::query()->find($this->input('agent_id'));

                if (! $agent || ($agent->status !== RecordStatus::Active && (int) $agent->id !== (int) $currentAgentId)) {
                    $validator->errors()->add('agent_id', __('filing.agent_inactive'));
                }
            }

            $followUpAgent = $this->boolean('follow_up_agent');
            $followUpOfficial = $this->boolean('follow_up_official_person');
            $followUpClient = $this->boolean('follow_up_client');

            if ($followUpAgent && (! $agentInvolved || $agent === null || $agent->status !== RecordStatus::Active)) {
                $validator->errors()->add('follow_up_agent', __('ui.enquiries.recipient_agent_ineligible'));
            }

            if ($followUpOfficial && ! $officialInvolved) {
                $validator->errors()->add('follow_up_official_person', __('ui.enquiries.recipient_official_ineligible'));
            }

            if (! $followUpAgent && ! $followUpOfficial && ! $followUpClient) {
                $validator->errors()->add('follow_up_recipients', __('ui.enquiries.recipient_required'));
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function enquiryAttributes(): array
    {
        return $this->safe()->only([
            'enquiry_date',
            'client_id',
            'industry_unit_id',
            'contact_name',
            'mobile',
            'email',
            'source',
            'service_id',
            'product_name',
            'agent_involved',
            'agent_id',
            'official_person_involved',
            'official_person_name',
            'official_person_mobile',
            'official_person_address',
            'official_person_designation',
            'official_person_email',
            'follow_up_agent',
            'follow_up_official_person',
            'follow_up_client',
            'requirement',
            'internal_notes',
            'assigned_to',
            'next_follow_up_on',
        ]);
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'enquiry_date' => __('ui.enquiries.date'),
            'client_id' => __('ui.enquiries.client'),
            'industry_unit_id' => __('ui.enquiries.unit'),
            'contact_name' => __('ui.enquiries.contact'),
            'mobile' => __('ui.enquiries.mobile'),
            'email' => __('ui.enquiries.email'),
            'source' => __('ui.enquiries.source'),
            'service_id' => __('ui.enquiries.service'),
            'product_name' => __('ui.enquiries.product_name'),
            'agent_involved' => __('ui.enquiries.agent_involved'),
            'agent_id' => __('ui.enquiries.agent'),
            'official_person_involved' => __('ui.enquiries.official_person_involved'),
            'official_person_name' => __('ui.enquiries.official_person_name'),
            'official_person_mobile' => __('ui.enquiries.official_person_mobile'),
            'official_person_address' => __('ui.enquiries.official_person_address'),
            'official_person_designation' => __('ui.enquiries.official_person_designation'),
            'official_person_email' => __('ui.enquiries.official_person_email'),
            'follow_up_agent' => __('ui.enquiries.recipient_roles.agent'),
            'follow_up_official_person' => __('ui.enquiries.recipient_roles.official_person'),
            'follow_up_client' => __('ui.enquiries.recipient_roles.client'),
            'requirement' => __('ui.enquiries.requirement'),
            'internal_notes' => __('ui.enquiries.notes'),
            'assigned_to' => __('ui.enquiries.assignee'),
            'next_follow_up_on' => __('ui.enquiries.next_follow_up'),
        ];
    }
}
