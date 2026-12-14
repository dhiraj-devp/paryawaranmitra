<?php

namespace App\Services\Enquiries;

use App\Enums\RecordStatus;
use App\Models\Enquiry;

class EnquiryFollowUpRecipients
{
    public const ROLE_AGENT = 'agent';

    public const ROLE_OFFICIAL_PERSON = 'official_person';

    public const ROLE_CLIENT = 'client';

    /**
     * Eligible roles for this enquiry based on current active contacts.
     *
     * @return list<string>
     */
    public function eligibleRoles(Enquiry $enquiry): array
    {
        $roles = [];

        if ($this->agentIsEligible($enquiry)) {
            $roles[] = self::ROLE_AGENT;
        }

        if ($this->officialPersonIsEligible($enquiry)) {
            $roles[] = self::ROLE_OFFICIAL_PERSON;
        }

        $roles[] = self::ROLE_CLIENT;

        return $roles;
    }

    /**
     * Selected recipient roles that are currently eligible to receive follow-up communications.
     *
     * @return list<string>
     */
    public function selectedRoles(Enquiry $enquiry): array
    {
        $roles = [];

        if ($enquiry->follow_up_agent && $this->agentIsEligible($enquiry)) {
            $roles[] = self::ROLE_AGENT;
        }

        if ($enquiry->follow_up_official_person && $this->officialPersonIsEligible($enquiry)) {
            $roles[] = self::ROLE_OFFICIAL_PERSON;
        }

        if ($enquiry->follow_up_client) {
            $roles[] = self::ROLE_CLIENT;
        }

        return $roles;
    }

    /**
     * Resolve concrete contact details for authorized follow-up communication recipients.
     * Excludes removed or inactive agents and uninvolved official persons.
     *
     * @return list<array{role: string, label: string, name: ?string, mobile: ?string, email: ?string}>
     */
    public function resolve(Enquiry $enquiry): array
    {
        $enquiry->loadMissing(['agent', 'client']);
        $recipients = [];

        if ($enquiry->follow_up_agent && $this->agentIsEligible($enquiry)) {
            $recipients[] = [
                'role' => self::ROLE_AGENT,
                'label' => __('ui.enquiries.recipient_roles.agent'),
                'name' => $enquiry->agent->contact_name ?: $enquiry->agent->name,
                'mobile' => $enquiry->agent->mobile,
                'email' => $enquiry->agent->email,
            ];
        }

        if ($enquiry->follow_up_official_person && $this->officialPersonIsEligible($enquiry)) {
            $recipients[] = [
                'role' => self::ROLE_OFFICIAL_PERSON,
                'label' => __('ui.enquiries.recipient_roles.official_person'),
                'name' => $enquiry->official_person_name,
                'mobile' => $enquiry->official_person_mobile,
                'email' => $enquiry->official_person_email,
            ];
        }

        if ($enquiry->follow_up_client) {
            $recipients[] = [
                'role' => self::ROLE_CLIENT,
                'label' => __('ui.enquiries.recipient_roles.client'),
                'name' => $enquiry->contact_name ?: ($enquiry->client?->contact_name ?: $enquiry->client?->legal_name),
                'mobile' => $enquiry->mobile ?: $enquiry->client?->phone,
                'email' => $enquiry->email ?: $enquiry->client?->email,
            ];
        }

        return $recipients;
    }

    /**
     * Human-readable labels for the currently active recipients.
     *
     * @return list<string>
     */
    public function labels(Enquiry $enquiry): array
    {
        return array_map(
            fn (array $recipient) => $recipient['label'],
            $this->resolve($enquiry),
        );
    }

    public function hasExcludedInactiveAgent(Enquiry $enquiry): bool
    {
        return (bool) $enquiry->follow_up_agent && ! $this->agentIsEligible($enquiry);
    }

    public function agentIsEligible(Enquiry $enquiry): bool
    {
        if (! $enquiry->agent_involved || $enquiry->agent_id === null) {
            return false;
        }

        $enquiry->loadMissing('agent');

        return $enquiry->agent !== null
            && $enquiry->agent->status === RecordStatus::Active;
    }

    public function officialPersonIsEligible(Enquiry $enquiry): bool
    {
        return (bool) $enquiry->official_person_involved
            && filled($enquiry->official_person_name)
            && filled($enquiry->official_person_mobile);
    }
}
