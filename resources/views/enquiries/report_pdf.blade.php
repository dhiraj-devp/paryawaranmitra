<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('ui.enquiries.title') }} — {{ __('ui.enquiries.export_pdf') }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #1c1917; margin: 14px; }
        h1 { font-size: 16px; margin: 0 0 2px; }
        p { margin: 0 0 3px; }
        .meta { color: #57534e; font-size: 8px; margin-bottom: 10px; }
        table { width: 100%; border-collapse: collapse; margin-top: 6px; }
        th, td { border: 1px solid #d6d3d1; padding: 4px 5px; text-align: left; vertical-align: top; }
        th { background: #f5f5f4; font-size: 8px; text-transform: uppercase; letter-spacing: 0.03em; }
        .mono { font-family: DejaVu Sans Mono, monospace; font-size: 8px; }
        .muted { color: #57534e; font-size: 8px; }
    </style>
</head>
<body>
    <h1>{{ $company['legal_name'] ?? 'Paryavaran Mitra' }}</h1>
    <p class="meta">
        {{ __('ui.enquiries.master_dashboard') }} · {{ $generatedAt->format('d-m-Y H:i') }} · {{ $generatedBy }} · {{ $enquiries->count() }} {{ __('ui.enquiries.records_count') }}
    </p>

    <table>
        <thead>
            <tr>
                <th>{{ __('ui.enquiries.file_id') }}</th>
                <th>{{ __('ui.enquiries.enquiry_date') }}</th>
                <th>{{ __('ui.enquiries.client') }} / {{ __('ui.enquiries.industry_unit') }}</th>
                <th>{{ __('ui.enquiries.owner_name') }} / {{ __('ui.enquiries.contact_number') }}</th>
                <th>{{ __('ui.enquiries.original_agent') }}</th>
                <th>{{ __('ui.enquiries.current_agent') }}</th>
                <th>{{ __('ui.enquiries.official_person_label') }}</th>
                <th>{{ __('ui.enquiries.assigned_to') }}</th>
                <th>{{ __('ui.enquiries.requested_service') }}</th>
                <th>{{ __('ui.enquiries.work_order_status') }}</th>
                <th>{{ __('ui.enquiries.next_follow_up_on') }}</th>
                <th>{{ __('ui.enquiries.status') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($enquiries as $row)
                @php
                    $wo = $row->workOrder;
                    $currentStage = $wo?->currentStage();
                @endphp
                <tr>
                    <td>
                        <div class="mono">{{ $row->displayIdentifier() }}</div>
                    </td>
                    <td>{{ $row->enquiry_date?->format('d-m-Y') }}</td>
                    <td>
                        <div>{{ $row->client?->legal_name ?? __('ui.enquiries.prospect') }}</div>
                        <div class="muted">{{ $row->industryUnit?->name ?? '—' }} @if ($row->industryUnit?->locationLabel()) · {{ $row->industryUnit->locationLabel() }} @endif</div>
                    </td>
                    <td>
                        <div>{{ $row->industryUnit?->owner_name ?: ($row->client?->contact_person ?? $row->contact_name) }}</div>
                        <div class="muted">{{ $row->mobile }}</div>
                    </td>
                    <td>{{ $row->originalAgent?->name ?? ($row->original_agent_status?->label() ?? __('ui.common.none')) }}</td>
                    <td>{{ $row->agent_involved && $row->agent ? $row->agent->name : __('ui.enquiries.direct_client') }}</td>
                    <td>{{ $row->official_person_involved ? ($row->official_person_name ?? '—') : __('ui.common.none') }}</td>
                    <td>{{ $row->assignee?->name ?? __('ui.enquiries.unassigned') }}</td>
                    <td>
                        <div>{{ $row->service ? $row->service->code.' — '.$row->service->name : '—' }}</div>
                        @if ($row->product_name)
                            <div class="muted">{{ $row->product_name }}</div>
                        @endif
                    </td>
                    <td>
                        @if ($wo)
                            <div>{{ $wo->status->label() }} ({{ $wo->number }})</div>
                            @if ($currentStage)
                                <div class="muted">{{ $currentStage->name }}</div>
                            @endif
                        @else
                            <span class="muted">{{ __('ui.enquiries.not_converted') }}</span>
                        @endif
                    </td>
                    <td>{{ $row->next_follow_up_on?->format('d-m-Y') ?? '—' }}</td>
                    <td>{{ $row->status->label() }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="12" class="muted">{{ __('ui.enquiries.empty') }}</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
