<?php

namespace App\Http\Controllers;

use App\Actions\Enquiries\AssignEnquiry;
use App\Actions\Enquiries\ChangeEnquiryAgent;
use App\Actions\Enquiries\DeleteEnquiry;
use App\Actions\Enquiries\RecordEnquiryFollowUp;
use App\Actions\Enquiries\SaveEnquiry;
use App\Actions\Enquiries\SetEnquiryStatus;
use App\Actions\WorkOrders\ConvertEnquiry;
use App\Enums\EnquirySource;
use App\Enums\EnquiryStatus;
use App\Enums\WorkOrderStatus;
use App\Http\Requests\AssignStaffRequest;
use App\Http\Requests\ChangeEnquiryAgentRequest;
use App\Http\Requests\ChangeEnquiryStatusRequest;
use App\Http\Requests\ConvertEnquiryRequest;
use App\Http\Requests\RecordEnquiryFollowUpRequest;
use App\Http\Requests\SaveEnquiryRequest;
use App\Models\Agent;
use App\Models\Client;
use App\Models\Enquiry;
use App\Models\IndustryUnit;
use App\Models\Service;
use App\Models\User;
use App\Services\Enquiries\EnquiryOptions;
use App\Services\Enquiries\EnquiryQuery;
use App\Services\Enquiries\EnquiryWorkspaceData;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EnquiryController extends Controller
{
    public function index(Request $request, EnquiryQuery $enquiryQuery): View
    {
        $this->authorize('viewAny', Enquiry::class);

        $filters = $enquiryQuery->filters($request);
        $enquiries = $enquiryQuery->query($filters)->paginate(15)->withQueryString();
        $summary = $enquiryQuery->summary();

        return view('enquiries.index', [
            'enquiries' => $enquiries,
            'filters' => $filters,
            'search' => $filters['q'],
            'status' => $filters['status'],
            'followUp' => $filters['follow_up'],
            'summary' => $summary,
            'filterClients' => Client::query()->orderBy('legal_name')->get(['id', 'legal_name']),
            'filterUnits' => IndustryUnit::query()->orderBy('name')->get(['id', 'client_id', 'name']),
            'filterAgents' => Agent::query()->orderBy('name')->get(['id', 'name', 'mobile', 'status']),
            'filterServices' => Service::query()->orderBy('name')->get(['id', 'code', 'name']),
            'filterStaff' => User::query()->orderBy('name')->get(['id', 'name', 'is_active']),
            'workOrderStatuses' => WorkOrderStatus::cases(),
        ]);
    }

    public function create(EnquiryOptions $options): View
    {
        $this->authorize('create', Enquiry::class);

        return view('enquiries.create', [
            'enquiry' => new Enquiry([
                'enquiry_date' => today(),
                'source' => EnquirySource::Phone,
                'agent_involved' => false,
                'official_person_involved' => false,
                'follow_up_agent' => false,
                'follow_up_official_person' => false,
                'follow_up_client' => true,
            ]),
            'clients' => $options->clients(),
            'units' => $options->units(),
            'services' => $options->services(),
            'staff' => $options->staff(),
            'agents' => $options->agents(),
        ]);
    }

    public function store(SaveEnquiryRequest $request, SaveEnquiry $action): RedirectResponse
    {
        $enquiry = $action->execute($request->enquiryAttributes(), $request->user());

        return redirect()
            ->to($this->portalRoute('enquiries.show', $enquiry))
            ->with('status', __('ui.enquiries.saved'));
    }

    public function show(Request $request, Enquiry $enquiry, EnquiryOptions $options, EnquiryWorkspaceData $workspace): View
    {
        $this->authorize('view', $enquiry);

        $tab = (string) $request->query('tab', 'overview');
        $allowedTabs = ['overview', 'agents', 'services', 'documents', 'fees', 'follow_ups', 'history', 'client_info_pdf'];

        return view('enquiries.show', array_merge(
            $workspace->build($enquiry, $request->user()),
            [
                'enquiry' => $enquiry,
                'staff' => $options->staff($enquiry->assigned_to),
                'clients' => $options->clients($enquiry->client_id),
                'units' => $options->units($enquiry->industry_unit_id),
                'services' => $options->services($enquiry->service_id),
                'agents' => $options->agents($enquiry->agent_id),
                'activeTab' => in_array($tab, $allowedTabs, true) ? $tab : 'overview',
            ],
        ));
    }

    public function edit(Enquiry $enquiry, EnquiryOptions $options): View
    {
        $this->authorize('update', $enquiry);

        return view('enquiries.edit', [
            'enquiry' => $enquiry,
            'clients' => $options->clients($enquiry->client_id),
            'units' => $options->units($enquiry->industry_unit_id),
            'services' => $options->services($enquiry->service_id),
            'staff' => $options->staff($enquiry->assigned_to),
            'agents' => $options->agents($enquiry->agent_id),
        ]);
    }

    public function update(SaveEnquiryRequest $request, Enquiry $enquiry, SaveEnquiry $action): RedirectResponse
    {
        $action->execute($request->enquiryAttributes(), $request->user(), $enquiry);

        return redirect()
            ->to($this->portalRoute('enquiries.show', $enquiry))
            ->with('status', __('ui.enquiries.saved'));
    }

    public function status(ChangeEnquiryStatusRequest $request, Enquiry $enquiry, SetEnquiryStatus $action): RedirectResponse
    {
        $action->execute($enquiry, EnquiryStatus::from($request->string('status')->toString()), $request->user());

        return redirect()
            ->to($this->portalRoute('enquiries.show', $enquiry))
            ->with('status', __('ui.enquiries.status_saved'));
    }

    public function assign(AssignStaffRequest $request, Enquiry $enquiry, AssignEnquiry $action): RedirectResponse
    {
        $assignee = $request->input('assigned_to');
        $reason = $request->input('reason');

        $action->execute(
            $enquiry,
            $assignee === null ? null : (int) $assignee,
            $request->user(),
            $reason === null ? null : (string) $reason,
        );

        return redirect()
            ->to($this->portalRoute('enquiries.show', [$enquiry, 'tab' => 'history']))
            ->with('status', __('ui.enquiries.assignment_saved'));
    }

    public function agent(ChangeEnquiryAgentRequest $request, Enquiry $enquiry, ChangeEnquiryAgent $action): RedirectResponse
    {
        $agentInvolved = $request->boolean('agent_involved');
        $agentId = $agentInvolved && $request->filled('agent_id') ? (int) $request->input('agent_id') : null;
        $reason = $request->input('reason');

        $action->execute(
            $enquiry,
            $agentInvolved,
            $agentId,
            $reason === null ? null : (string) $reason,
            $request->user(),
        );

        return redirect()
            ->to($this->portalRoute('enquiries.show', [$enquiry, 'tab' => 'agents']))
            ->with('status', __('ui.enquiries.agent_updated'));
    }

    public function exportExcel(Request $request, EnquiryQuery $enquiryQuery): StreamedResponse
    {
        $this->authorize('export', Enquiry::class);

        $filters = $enquiryQuery->filters($request);
        $filename = 'enquiries-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($enquiryQuery, $filters): void {
            $out = fopen('php://output', 'w');
            // UTF-8 BOM preserves Marathi / Devanagari characters cleanly when opened in Excel.
            fwrite($out, "\xEF\xBB\xBF");

            fputcsv($out, [
                __('ui.enquiries.file_id'),
                __('ui.enquiries.enquiry_date'),
                __('ui.enquiries.client'),
                __('ui.enquiries.industry_unit'),
                __('ui.enquiries.unit_location'),
                __('ui.enquiries.owner_name'),
                __('ui.enquiries.original_agent'),
                __('ui.enquiries.current_agent'),
                __('ui.enquiries.official_person_label'),
                __('ui.enquiries.contact_number'),
                __('ui.enquiries.assigned_to'),
                __('ui.enquiries.requested_service'),
                __('ui.enquiries.product_name'),
                __('ui.enquiries.work_order_status'),
                __('ui.enquiries.application_status'),
                __('ui.enquiries.next_follow_up_on'),
                __('ui.enquiries.status'),
            ]);

            $enquiryQuery->query($filters)->chunk(200, function ($rows) use ($out): void {
                foreach ($rows as $row) {
                    $wo = $row->workOrder;
                    $currentStage = $wo?->currentStage();

                    fputcsv($out, array_map($this->safeCsvCell(...), [
                        $row->displayIdentifier(),
                        $row->enquiry_date?->format('Y-m-d') ?? '',
                        $row->client?->legal_name ?? __('ui.enquiries.prospect'),
                        $row->industryUnit?->name ?? '—',
                        $row->industryUnit?->locationLabel() ?? '—',
                        $row->industryUnit?->owner_name ?: ($row->client?->contact_person ?? '—'),
                        $row->originalAgent?->name ?? ($row->original_agent_status?->label() ?? __('ui.common.none')),
                        $row->agent_involved && $row->agent ? $row->agent->name : __('ui.enquiries.direct_client'),
                        $row->official_person_involved ? ($row->official_person_name ?? '—') : __('ui.common.none'),
                        $row->mobile ?? '',
                        $row->assignee?->name ?? __('ui.enquiries.unassigned'),
                        $row->service ? $row->service->code.' — '.$row->service->name : '—',
                        $row->product_name ?? '—',
                        $wo ? $wo->status->label().' ('.$wo->number.')' : __('ui.enquiries.not_converted'),
                        $currentStage ? $currentStage->name : ($wo ? $wo->status->label() : __('ui.enquiries.not_converted')),
                        $row->next_follow_up_on?->format('Y-m-d') ?? '',
                        $row->status->label(),
                    ]));
                }
            });

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function exportPdf(Request $request, EnquiryQuery $enquiryQuery): Response
    {
        $this->authorize('export', Enquiry::class);

        $filters = $enquiryQuery->filters($request);
        $enquiries = $enquiryQuery->query($filters)->limit(500)->get();

        $binary = Pdf::loadView('enquiries.report_pdf', [
            'enquiries' => $enquiries,
            'filters' => $filters,
            'company' => config('company'),
            'generatedAt' => now(),
            'generatedBy' => $request->user()->name,
        ])->setPaper('a4', 'landscape')->output();

        return response($binary, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="enquiries-report-'.now()->format('Ymd-His').'.pdf"',
        ]);
    }

    public function followUp(RecordEnquiryFollowUpRequest $request, Enquiry $enquiry, RecordEnquiryFollowUp $action): RedirectResponse
    {
        $action->execute($enquiry, $request->followUpAttributes(), $request->user());

        return redirect()
            ->to($this->portalRoute('enquiries.show', $enquiry))
            ->with('status', __('ui.follow_ups.saved'));
    }

    public function convert(ConvertEnquiryRequest $request, Enquiry $enquiry, ConvertEnquiry $action): RedirectResponse
    {
        $workOrder = $action->execute($enquiry, $request->conversionAttributes(), $request->user());

        return redirect()
            ->to($this->portalRoute('work-orders.show', $workOrder))
            ->with('status', __('ui.work_orders.converted'));
    }

    public function destroy(Request $request, Enquiry $enquiry, DeleteEnquiry $action): RedirectResponse
    {
        $this->authorize('delete', $enquiry);
        $request->validate(['confirm_delete' => ['accepted']]);
        $action->execute($enquiry, $request->user());

        return redirect()->to($this->portalRoute('enquiries.index'))->with('status', __('ui.enquiries.deleted'));
    }

    public function destroyMany(Request $request, DeleteEnquiry $action): RedirectResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
            'confirm_delete' => ['accepted'],
        ]);

        $rows = Enquiry::query()->whereIn('id', $data['ids'])->get();
        abort_if($rows->count() !== count(array_unique($data['ids'])), 404);

        foreach ($rows as $enquiry) {
            $this->authorize('delete', $enquiry);
        }

        foreach ($rows as $enquiry) {
            $action->execute($enquiry, $request->user());
        }

        return redirect()->to($this->portalRoute('enquiries.index'))->with('status', __('ui.enquiries.deleted'));
    }

    private function safeCsvCell(mixed $value): string
    {
        $text = (string) ($value ?? '');

        if ($text !== '' && preg_match('/^[=+\-@\t\r]/', $text) === 1) {
            return "'".$text;
        }

        return $text;
    }
}
