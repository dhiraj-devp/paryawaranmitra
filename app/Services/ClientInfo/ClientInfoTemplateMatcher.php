<?php

namespace App\Services\ClientInfo;

use App\Enums\RecordStatus;
use App\Models\ClientInfoTemplate;
use App\Models\Enquiry;
use Illuminate\Support\Collection;

class ClientInfoTemplateMatcher
{
    /**
     * Deterministic matching priority for active templates sharing the enquiry's exact service_id:
     * 1. Exact service + application_type + project_activity + industry_category + location_type
     * 2. Exact service + application_type + project_activity
     * 3. Exact service + application_type
     * 4. Explicitly configured default (is_default = true) for the same service / application_type
     *
     * Ambiguity at the winning priority tier returns status = 'ambiguous' instead of an arbitrary pick.
     * Unrelated services are never used as fallback.
     *
     * @return array{
     *     status: string,
     *     tier: ?int,
     *     template: ?ClientInfoTemplate,
     *     candidates: Collection<int, ClientInfoTemplate>
     * }
     */
    public function match(
        Enquiry $enquiry,
        ?string $applicationType = null,
        ?string $projectActivity = null,
        ?string $locationType = null,
    ): array {
        if ($enquiry->service_id === null) {
            return [
                'status' => 'no_service',
                'tier' => null,
                'template' => null,
                'candidates' => collect(),
            ];
        }

        $enquiry->loadMissing('industryUnit');

        $pool = ClientInfoTemplate::query()
            ->with([
                'service',
                'currentRevision.feeBands',
                'currentRevision.sections',
                'currentRevision.feeSchedule',
            ])
            ->where('status', RecordStatus::Active)
            ->where('service_id', $enquiry->service_id)
            ->whereNotNull('current_revision_id')
            ->get();

        if ($pool->isEmpty()) {
            return [
                'status' => 'missing_template',
                'tier' => null,
                'template' => null,
                'candidates' => collect(),
            ];
        }

        $app = $this->norm($applicationType);
        $act = $this->norm($projectActivity ?? $enquiry->industryUnit?->activity ?? $enquiry->product_name);
        $cat = $this->norm($enquiry->industryUnit?->industry_category);
        $loc = $this->norm($locationType);

        $tiers = [
            // Tier 1: Exact service + application_type + project_activity + industry_category + location_type
            1 => $pool->filter(fn (ClientInfoTemplate $t): bool => $app !== null
                && $act !== null
                && $cat !== null
                && $loc !== null
                && $this->norm($t->application_type) === $app
                && $this->norm($t->project_activity) === $act
                && $this->norm($t->industry_category) === $cat
                && $this->norm($t->location_type) === $loc),

            // Tier 2: Exact service + application_type + project_activity
            2 => $pool->filter(fn (ClientInfoTemplate $t): bool => $app !== null
                && $act !== null
                && $this->norm($t->application_type) === $app
                && $this->norm($t->project_activity) === $act
                && $this->matchesOptional($t->industry_category, $cat)
                && $this->matchesOptional($t->location_type, $loc)),

            // Tier 3: Exact service + application_type
            3 => $pool->filter(fn (ClientInfoTemplate $t): bool => $app !== null
                && $this->norm($t->application_type) === $app
                && $this->matchesOptional($t->project_activity, $act)
                && $this->matchesOptional($t->industry_category, $cat)
                && $this->matchesOptional($t->location_type, $loc)),

            // Tier 4: Explicitly configured default for the same service (and application_type if provided)
            4 => $pool->filter(fn (ClientInfoTemplate $t): bool => $t->is_default
                && ($app === null || $t->application_type === null || $this->norm($t->application_type) === $app)),
        ];

        foreach ($tiers as $tierNumber => $matches) {
            $values = $matches->values();

            if ($values->count() === 1) {
                return [
                    'status' => 'matched',
                    'tier' => $tierNumber,
                    'template' => $values->first(),
                    'candidates' => $values,
                ];
            }

            if ($values->count() > 1) {
                return [
                    'status' => 'ambiguous',
                    'tier' => $tierNumber,
                    'template' => null,
                    'candidates' => $values,
                ];
            }
        }

        return [
            'status' => 'missing_template',
            'tier' => null,
            'template' => null,
            'candidates' => collect(),
        ];
    }

    private function norm(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : mb_strtolower($trimmed);
    }

    private function matchesOptional(?string $templateValue, ?string $contextValue): bool
    {
        $tpl = $this->norm($templateValue);

        if ($tpl === null) {
            return true;
        }

        return $contextValue !== null && $tpl === $contextValue;
    }
}
