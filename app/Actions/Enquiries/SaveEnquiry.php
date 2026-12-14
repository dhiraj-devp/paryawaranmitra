<?php

namespace App\Actions\Enquiries;

use App\Actions\ClientInfo\InitializeOrSyncEnquiryClientInfo;
use App\Enums\EnquiryStatus;
use App\Enums\OriginalAgentStatus;
use App\Enums\RecordStatus;
use App\Models\Agent;
use App\Models\Client;
use App\Models\Enquiry;
use App\Models\EnquiryAgentHistory;
use App\Models\EnquiryStaffHistory;
use App\Models\IndustryUnit;
use App\Models\Service;
use App\Models\User;
use App\Services\Audit\AuditDiff;
use App\Services\Audit\AuditLogger;
use App\Services\Catalog\ServiceEligibility;
use App\Services\Numbers\DocumentNumber;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SaveEnquiry
{
    public function __construct(
        private AuditLogger $audit,
        private DocumentNumber $numbers,
        private ServiceEligibility $eligibility,
        private InitializeOrSyncEnquiryClientInfo $clientInfoSync,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function execute(array $attributes, User $actor, ?Enquiry $enquiry = null): Enquiry
    {
        $enquiry ??= new Enquiry;
        $attributes = $this->validatedLinks($attributes, $enquiry);

        return DB::transaction(function () use ($attributes, $actor, $enquiry) {
            $before = $enquiry->exists ? $enquiry->auditSnapshot() : null;
            $creating = ! $enquiry->exists;

            $enquiry->fill($attributes);

            if ($creating) {
                $year = Carbon::parse($attributes['enquiry_date'])->year;
                $enquiry->status = EnquiryStatus::New;
                $enquiry->created_by = $actor->id;
                $fileCode = $this->numbers->allocate('file', $year);
                $enquiry->file_code = $fileCode;
                $enquiry->number = $fileCode;

                if ($enquiry->agent_involved && $enquiry->agent_id !== null) {
                    $enquiry->original_agent_id = $enquiry->agent_id;
                    $enquiry->original_agent_recorded_at = now();
                    $enquiry->original_agent_status = OriginalAgentStatus::Confirmed;
                } else {
                    $enquiry->original_agent_id = null;
                    $enquiry->original_agent_recorded_at = null;
                    $enquiry->original_agent_status = OriginalAgentStatus::Direct;
                }
            }

            if (! $creating && ! $enquiry->isDirty()) {
                return $enquiry;
            }

            $enquiry->updated_by = $actor->id;
            $enquiry->save();

            $now = now();
            $after = $enquiry->fresh()->auditSnapshot();
            [$oldValues, $newValues] = $before === null ? [[], $after] : AuditDiff::changed($before, $after);
            $assignmentOld = $oldValues['assigned_to'] ?? null;
            $assignmentNew = $newValues['assigned_to'] ?? null;
            $assignmentChanged = array_key_exists('assigned_to', $newValues);
            $agentChanged = $before !== null && ((int) ($before['agent_id'] ?? 0) !== (int) ($enquiry->agent_id ?? 0));
            unset($oldValues['assigned_to'], $newValues['assigned_to']);

            if ($creating && $enquiry->agent_involved && $enquiry->agent_id !== null) {
                EnquiryAgentHistory::query()->create([
                    'enquiry_id' => $enquiry->id,
                    'action' => 'assigned',
                    'previous_agent_id' => null,
                    'new_agent_id' => $enquiry->agent_id,
                    'changed_by' => $actor->id,
                    'assigned_at' => $now,
                    'is_current' => true,
                ]);
            } elseif ($agentChanged) {
                EnquiryAgentHistory::query()
                    ->where('enquiry_id', $enquiry->id)
                    ->where('is_current', true)
                    ->update([
                        'is_current' => false,
                        'ended_at' => $now,
                        'updated_at' => $now,
                    ]);

                $prevAgentId = $before['agent_id'] ?? null;
                $action = $enquiry->agent_id === null
                    ? 'removed'
                    : ($prevAgentId === null ? 'assigned' : 'reassigned');

                EnquiryAgentHistory::query()->create([
                    'enquiry_id' => $enquiry->id,
                    'action' => $action,
                    'previous_agent_id' => $prevAgentId,
                    'new_agent_id' => $enquiry->agent_id,
                    'changed_by' => $actor->id,
                    'assigned_at' => $now,
                    'is_current' => $enquiry->agent_id !== null,
                ]);
            }

            if ($creating && $enquiry->assigned_to !== null) {
                EnquiryStaffHistory::query()->create([
                    'enquiry_id' => $enquiry->id,
                    'previous_user_id' => null,
                    'new_user_id' => $enquiry->assigned_to,
                    'assigned_by' => $actor->id,
                    'assigned_at' => $now,
                    'is_current' => true,
                ]);
            } elseif ($before !== null && $assignmentChanged) {
                EnquiryStaffHistory::query()
                    ->where('enquiry_id', $enquiry->id)
                    ->where('is_current', true)
                    ->update([
                        'is_current' => false,
                        'ended_at' => $now,
                        'updated_at' => $now,
                    ]);

                EnquiryStaffHistory::query()->create([
                    'enquiry_id' => $enquiry->id,
                    'previous_user_id' => $assignmentOld,
                    'new_user_id' => $assignmentNew,
                    'assigned_by' => $actor->id,
                    'assigned_at' => $now,
                    'is_current' => $assignmentNew !== null,
                ]);
            }

            if ($before === null) {
                $this->audit->log(
                    action: 'enquiry.created',
                    subject: $enquiry,
                    newValues: $after,
                    actor: $actor,
                    portal: $actor->portal,
                );
            } elseif ($oldValues !== [] || $newValues !== []) {
                $this->audit->log(
                    action: 'enquiry.updated',
                    subject: $enquiry,
                    oldValues: $oldValues,
                    newValues: $newValues,
                    actor: $actor,
                    portal: $actor->portal,
                );
            }

            if ($before !== null && $assignmentChanged) {
                $this->audit->log(
                    action: 'enquiry.assignment_changed',
                    subject: $enquiry,
                    oldValues: ['assigned_to' => $assignmentOld],
                    newValues: ['assigned_to' => $assignmentNew],
                    actor: $actor,
                    portal: $actor->portal,
                );
            }

            $this->clientInfoSync->syncForEnquiry($enquiry, $actor);

            return $enquiry;
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function validatedLinks(array $attributes, Enquiry $enquiry): array
    {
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
            if (array_key_exists($key, $attributes) && $attributes[$key] === '') {
                $attributes[$key] = null;
            }
        }

        if ($enquiry->status === EnquiryStatus::Converted) {
            foreach (['client_id', 'industry_unit_id', 'service_id'] as $key) {
                if (! $this->sameId($attributes[$key] ?? null, $enquiry->{$key})) {
                    throw ValidationException::withMessages([
                        $key => __('ui.enquiries.locked_link'),
                    ]);
                }
            }
        }

        $client = $this->client($attributes['client_id'] ?? null, $enquiry);
        $unit = $this->unit($attributes['industry_unit_id'] ?? null, $client, $enquiry);
        $service = $this->service($attributes['service_id'] ?? null, $unit, $enquiry);
        $this->assignee($attributes['assigned_to'] ?? null, $enquiry);

        $agentInvolved = (bool) ($attributes['agent_involved'] ?? false);
        $agent = $this->agent($agentInvolved, $attributes['agent_id'] ?? null, $enquiry);

        $officialInvolved = (bool) ($attributes['official_person_involved'] ?? false);
        $this->officialPerson($officialInvolved, $attributes);

        [$followUpAgent, $followUpOfficial, $followUpClient] = $this->validatedRecipients(
            $attributes,
            $agentInvolved,
            $agent,
            $officialInvolved,
        );

        $attributes['client_id'] = $client?->id;
        $attributes['industry_unit_id'] = $unit?->id;
        $attributes['service_id'] = $service?->id;
        $attributes['agent_involved'] = $agentInvolved;
        $attributes['agent_id'] = $agent?->id;
        $attributes['official_person_involved'] = $officialInvolved;
        $attributes['follow_up_agent'] = $followUpAgent;
        $attributes['follow_up_official_person'] = $followUpOfficial;
        $attributes['follow_up_client'] = $followUpClient;

        if (! $officialInvolved) {
            $attributes['official_person_name'] = null;
            $attributes['official_person_mobile'] = null;
            $attributes['official_person_address'] = null;
            $attributes['official_person_designation'] = null;
            $attributes['official_person_email'] = null;
        }

        return $attributes;
    }

    private function client(mixed $id, Enquiry $enquiry): ?Client
    {
        if ($id === null) {
            return null;
        }

        $client = Client::query()->find($id);

        if (! $client) {
            throw ValidationException::withMessages([
                'client_id' => __('ui.enquiries.client_missing'),
            ]);
        }

        if ($this->sameId($id, $enquiry->client_id)) {
            return $client;
        }

        if ($client->status !== RecordStatus::Active) {
            throw ValidationException::withMessages([
                'client_id' => __('ui.enquiries.client_inactive'),
            ]);
        }

        return $client;
    }

    private function unit(mixed $id, ?Client $client, Enquiry $enquiry): ?IndustryUnit
    {
        if ($id === null) {
            return null;
        }

        $unit = IndustryUnit::query()->find($id);

        if (! $unit || $client === null || $unit->client_id !== $client->id) {
            throw ValidationException::withMessages([
                'industry_unit_id' => __('ui.enquiries.unit_mismatch'),
            ]);
        }

        if ($this->sameId($id, $enquiry->industry_unit_id)) {
            return $unit;
        }

        if ($unit->status !== RecordStatus::Active) {
            throw ValidationException::withMessages([
                'industry_unit_id' => __('ui.enquiries.unit_inactive'),
            ]);
        }

        return $unit;
    }

    private function service(mixed $id, ?IndustryUnit $unit, Enquiry $enquiry): ?Service
    {
        if ($id === null) {
            return null;
        }

        $service = Service::query()->find($id);

        if (! $service) {
            throw ValidationException::withMessages([
                'service_id' => __('ui.enquiries.service_missing'),
            ]);
        }

        $unchanged = $this->sameId($id, $enquiry->service_id)
            && $this->sameId($unit?->id, $enquiry->industry_unit_id);

        if ($unchanged) {
            return $service;
        }

        if ($service->status !== RecordStatus::Active) {
            throw ValidationException::withMessages([
                'service_id' => __('ui.enquiries.service_inactive'),
            ]);
        }

        if ($unit !== null && ! $this->eligibility->allows($service, $unit->industry_category)) {
            throw ValidationException::withMessages([
                'service_id' => __('ui.enquiries.service_ineligible'),
            ]);
        }

        return $service;
    }

    private function assignee(mixed $id, Enquiry $enquiry): void
    {
        if ($id === null || $this->sameId($id, $enquiry->assigned_to)) {
            return;
        }

        $assignee = User::query()->find($id);

        if (! $assignee || ! $assignee->is_active) {
            throw ValidationException::withMessages([
                'assigned_to' => __('ui.enquiries.assignee_inactive'),
            ]);
        }
    }

    private function agent(bool $agentInvolved, mixed $id, Enquiry $enquiry): ?Agent
    {
        if (! $agentInvolved) {
            return null;
        }

        if ($id === null) {
            throw ValidationException::withMessages([
                'agent_id' => __('ui.enquiries.agent_required'),
            ]);
        }

        $agent = Agent::query()->find($id);

        if (! $agent) {
            throw ValidationException::withMessages([
                'agent_id' => __('ui.enquiries.agent_missing'),
            ]);
        }

        if ($this->sameId($id, $enquiry->agent_id)) {
            return $agent;
        }

        if ($agent->status !== RecordStatus::Active) {
            throw ValidationException::withMessages([
                'agent_id' => __('filing.agent_inactive'),
            ]);
        }

        return $agent;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function officialPerson(bool $officialInvolved, array $attributes): void
    {
        if (! $officialInvolved) {
            return;
        }

        if (trim((string) ($attributes['official_person_name'] ?? '')) === '') {
            throw ValidationException::withMessages([
                'official_person_name' => __('ui.enquiries.official_name_required'),
            ]);
        }

        if (trim((string) ($attributes['official_person_mobile'] ?? '')) === '') {
            throw ValidationException::withMessages([
                'official_person_mobile' => __('ui.enquiries.official_mobile_required'),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{0: bool, 1: bool, 2: bool}
     */
    private function validatedRecipients(
        array $attributes,
        bool $agentInvolved,
        ?Agent $agent,
        bool $officialInvolved,
    ): array {
        $hasKeys = array_key_exists('follow_up_agent', $attributes)
            || array_key_exists('follow_up_official_person', $attributes)
            || array_key_exists('follow_up_client', $attributes);

        $followUpAgent = $hasKeys ? (bool) ($attributes['follow_up_agent'] ?? false) : false;
        $followUpOfficial = $hasKeys ? (bool) ($attributes['follow_up_official_person'] ?? false) : false;
        $followUpClient = $hasKeys ? (bool) ($attributes['follow_up_client'] ?? false) : true;

        if ($followUpAgent && (! $agentInvolved || $agent === null || $agent->status !== RecordStatus::Active)) {
            throw ValidationException::withMessages([
                'follow_up_agent' => __('ui.enquiries.recipient_agent_ineligible'),
            ]);
        }

        if ($followUpOfficial && ! $officialInvolved) {
            throw ValidationException::withMessages([
                'follow_up_official_person' => __('ui.enquiries.recipient_official_ineligible'),
            ]);
        }

        if (! $followUpAgent && ! $followUpOfficial && ! $followUpClient) {
            throw ValidationException::withMessages([
                'follow_up_recipients' => __('ui.enquiries.recipient_required'),
            ]);
        }

        return [$followUpAgent, $followUpOfficial, $followUpClient];
    }

    private function sameId(mixed $left, mixed $right): bool
    {
        $left = $left === null || $left === '' ? null : (int) $left;
        $right = $right === null || $right === '' ? null : (int) $right;

        return $left === $right;
    }
}
