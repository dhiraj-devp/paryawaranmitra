<?php

namespace App\Services\Enquiries;

use App\Actions\ClientInfo\InitializeOrSyncEnquiryClientInfo;
use App\Enums\RecordStatus;
use App\Models\ClientInfoTemplate;
use App\Models\Enquiry;
use App\Models\Service;
use App\Models\User;
use App\Services\Audit\SubjectHistory;
use App\Services\ClientInfo\ClientInfoTemplateMatcher;
use App\Services\ClientInfo\InvestmentFeeBandValidator;
use App\Services\ClientInfo\ServiceDocumentChecklistResolver;
use App\Services\Fees\ApplicableFee;
use Illuminate\Support\Collection;

class EnquiryWorkspaceData
{
    public function __construct(
        private SubjectHistory $history,
        private ApplicableFee $applicableFee,
        private EnquiryFollowUpRecipients $recipients,
        private InitializeOrSyncEnquiryClientInfo $clientInfoSync,
        private ClientInfoTemplateMatcher $matcher,
        private InvestmentFeeBandValidator $feeValidator,
        private ServiceDocumentChecklistResolver $checklistResolver,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(Enquiry $enquiry, User $actor): array
    {
        $enquiry->load([
            'client.agent',
            'industryUnit',
            'service.industries',
            'service.requiredDocuments.document.category',
            'agent',
            'originalAgent',
            'assignee',
            'creator',
            'editor',
            'agentHistories.previousAgent',
            'agentHistories.newAgent',
            'agentHistories.actor',
            'staffHistories.previousUser',
            'staffHistories.newUser',
            'staffHistories.assigner',
            'followUps.creator',
            'followUpRecords.assignee',
            'followUpRecords.creator',
            'workOrder.assignee',
            'workOrder.stages.assignee',
            'workOrder.checklist.masterDocument.category',
            'workOrder.checklist.collection.collector',
            'workOrder.checklist.collection.currentVersion.uploader',
        ]);

        $relatedServices = collect();
        if ($enquiry->industryUnit && $actor->hasPermission('services.view')) {
            $category = $enquiry->industryUnit->industry_category;
            $relatedServices = Service::query()
                ->where('status', RecordStatus::Active)
                ->whereHas('industries', fn ($q) => $q->where('industry_category', $category))
                ->orderBy('name')
                ->get();
        }

        $feeSchedule = null;
        if ($enquiry->service && $actor->hasPermission('fees.view')) {
            $feeSchedule = $this->applicableFee->on(
                $enquiry->service,
                $enquiry->enquiry_date ?? today(),
            );
        }

        $invoices = collect();

        if ($enquiry->workOrder) {
            if ($actor->hasPermission('invoices.view')) {
                $invoices = $enquiry->workOrder->invoices()
                    ->with(['lines', 'receipts.receiver'])
                    ->orderByDesc('invoice_date')
                    ->orderByDesc('id')
                    ->get();
            }
        }

        $documents = $this->resolveDocuments($enquiry, $actor);

        $clientInfoDoc = $this->clientInfoSync->syncForEnquiry($enquiry, $actor);
        $clientInfoDoc->loadMissing([
            'template',
            'templateRevision',
            'lastEditor',
            'lastGenerator',
            'versions.generator',
        ]);

        $clientInfoTemplates = ClientInfoTemplate::query()
            ->with('currentRevision')
            ->where('status', RecordStatus::Active)
            ->whereNotNull('current_revision_id')
            ->when($enquiry->service_id, fn ($q) => $q->where('service_id', $enquiry->service_id), fn ($q) => $q->whereRaw('1 = 0'))
            ->orderBy('name')
            ->get();

        $clientInfoMatch = $this->matcher->match(
            $enquiry,
            $clientInfoDoc->application_type,
            $clientInfoDoc->project_activity,
            $clientInfoDoc->location_type,
        );

        $clientInfoInvestmentResolution = $this->feeValidator->resolveForInvestment(
            $clientInfoDoc->payload_json['fee_structure']['bands'] ?? [],
            $clientInfoDoc->capital_investment_lakhs,
        );

        return [
            'history' => $this->history->for($enquiry, 50),
            'workOrderHistory' => $enquiry->workOrder ? $this->history->for($enquiry->workOrder, 30) : collect(),
            'resolvedRecipients' => $this->recipients->resolve($enquiry),
            'hasExcludedInactiveAgent' => $this->recipients->hasExcludedInactiveAgent($enquiry),
            'relatedServices' => $relatedServices,
            'feeSchedule' => $feeSchedule,
            'invoices' => $invoices,
            'documents' => $documents,
            'financialSummary' => $this->financialSummary($feeSchedule, $invoices),
            'clientInfoDocument' => $clientInfoDoc,
            'clientInfoServiceDocuments' => $this->checklistResolver->forServiceId($enquiry->service_id),
            'clientInfoTemplates' => $clientInfoTemplates,
            'clientInfoMatch' => $clientInfoMatch,
            'clientInfoInvestmentResolution' => $clientInfoInvestmentResolution,
        ];
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function resolveDocuments(Enquiry $enquiry, User $actor): Collection
    {
        if ($enquiry->workOrder && $actor->hasPermission('work-orders.view') && $actor->hasPermission('documents.view')) {
            return $enquiry->workOrder->checklist->map(function ($row) {
                $collection = $row->collection;
                $version = $collection?->currentVersion;

                return [
                    'name' => $row->document_name ?: $row->masterDocument?->name,
                    'category' => $row->category_name ?: $row->masterDocument?->category?->name,
                    'is_required' => (bool) $row->is_required,
                    'status_label' => $collection ? $collection->status->label() : __('filing.pending'),
                    'collected' => $row->isCollected(),
                    'uploaded_at' => $version?->created_at ?? $collection?->collected_at,
                    'uploaded_by' => $version?->uploader?->name ?? $collection?->collector?->name,
                    'remarks' => $collection?->notes ?? $row->notes,
                    'version' => $version,
                    'row' => $row,
                ];
            });
        }

        if ($enquiry->service && ($actor->hasPermission('services.view') || $actor->hasPermission('documents.view'))) {
            return $enquiry->service->requiredDocuments->map(fn ($req) => [
                'name' => $req->document?->name,
                'category' => $req->document?->category?->name,
                'is_required' => (bool) $req->is_required,
                'status_label' => __('filing.pending'),
                'collected' => false,
                'uploaded_at' => null,
                'uploaded_by' => null,
                'remarks' => $req->notes,
                'version' => null,
            ]);
        }

        return collect();
    }

    /**
     * @return array<string, string|float>
     */
    private function financialSummary(mixed $feeSchedule, Collection $invoices): array
    {
        $estimatedGov = (float) ($feeSchedule?->government_fee ?? 0);
        $estimatedConsultancy = (float) ($feeSchedule?->consultancy_fee ?? 0);
        $estimatedTotal = round($estimatedGov + $estimatedConsultancy, 2);

        $invoicedTotal = (float) $invoices->sum('grand_total');
        $paidTotal = (float) $invoices->sum('paid_amount');
        $balanceDue = (float) $invoices->sum('balance_due');

        return [
            'estimated_gov' => number_format($estimatedGov, 2, '.', ''),
            'estimated_consultancy' => number_format($estimatedConsultancy, 2, '.', ''),
            'estimated_total' => number_format($estimatedTotal, 2, '.', ''),
            'invoiced_total' => number_format($invoicedTotal, 2, '.', ''),
            'paid_total' => number_format($paidTotal, 2, '.', ''),
            'balance_due' => number_format($balanceDue, 2, '.', ''),
        ];
    }
}
