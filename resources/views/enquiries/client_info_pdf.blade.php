@php
    $ci = $company['client_info'] ?? [];
    $brandTitle = $ci['brand_title'] ?? ($company['legal_name'] ?? 'PARYAVARN MITRA');
    $waterTitle = $ci['water_utility_title'] ?? 'WATER UTILITY SERVICES';
    $waterDesc = $ci['water_utility_services'] ?? '';
    $mpcbTitle = $ci['mpcb_consulting_title'] ?? 'MPCB LEGAL CONSULTING';
    $mpcbDesc = $ci['mpcb_legal_consulting'] ?? '';
    $regAddress = $ci['registered_address'] ?? ($company['address'] ?? '');
    $whatsappMobile = $ci['whatsapp_mobile'] ?? ($company['phone'] ?? '');
    $supportEmail = $ci['support_email'] ?? ($company['email'] ?? '');
    $emergencyTitle = $ci['emergency_title'] ?? '* - EMERGENCY AND MORE INFORMATION - *';
    $emergencyContact = $ci['emergency_contact'] ?? '';

    $subtitle = $payload['header_subtitle'] ?? null;
    if (! filled($subtitle)) {
        $parts = [];
        if (filled($document->project_activity)) {
            $parts[] = '(PROJECT ACTIVITY – '.$document->project_activity.')';
        }
        if (filled($document->application_type)) {
            $parts[] = '(Application – '.$document->application_type.')';
        }
        if (filled($document->location_type)) {
            $parts[] = '(LOCATION – '.$document->location_type.')';
        }
        $subtitle = implode(' ', $parts);
    }

    $docList = $payload['document_list'] ?? [];
    $docItems = $docList['items'] ?? [];
    $docLabel = array_key_exists('annexure_label', $docList) ? $docList['annexure_label'] : 'Annexure - A';
    $showDocCard = ! empty($docItems) || filled($docList['closing_note'] ?? null);

    $feeStructure = $payload['fee_structure'] ?? [];
    $allBands = collect($feeStructure['bands'] ?? []);
    $investmentSlabs = $allBands->where('band_type', 'investment_slab')->values();
    $processFees = $allBands->where('band_type', 'process_fee')->values();
    $consultancyFees = $allBands->where('band_type', 'consultancy_fee')->values();
    $feeSchedule = $feeStructure['fee_schedule'] ?? ['configured' => false];

    $sections = collect($payload['sections'] ?? [])
        ->filter(fn ($s) => (bool) ($s['is_visible'] ?? true))
        ->sortBy('display_order')
        ->values();

    $usesFlexibleSections = $sections->contains(
        fn ($s) => ($s['section_type'] ?? '') === 'flexible_annexure' || ! empty($s['blocks'])
    );

    $showLegacyFeeCard = $investmentSlabs->isNotEmpty()
        || $processFees->isNotEmpty()
        || $consultancyFees->isNotEmpty()
        || (! $usesFlexibleSections && ($feeSchedule['configured'] ?? false));

    // Group sections cleanly: render flexible sections and custom/notes sections individually in exact display_order,
    // while keeping consecutive legacy Annexure - D info_block items together for faithful R1 rendering.
    $renderGroups = [];
    $dBuffer = [];
    $flushDBuffer = function () use (&$dBuffer, &$renderGroups): void {
        if ($dBuffer !== []) {
            $renderGroups[] = ['kind' => 'legacy_d_group', 'items' => $dBuffer];
            $dBuffer = [];
        }
    };

    foreach ($sections as $sec) {
        $isLegacyGroupedD = ($sec['section_type'] ?? '') === 'info_block'
            && ($sec['annexure_label'] ?? '') === 'Annexure - D'
            && ! array_key_exists('blocks', $sec);

        if ($isLegacyGroupedD) {
            $dBuffer[] = $sec;
        } else {
            $flushDBuffer();
            $renderGroups[] = ['kind' => 'section', 'section' => $sec];
        }
    }
    $flushDBuffer();
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <title>{{ $fileCode }} — Client Information PDF</title>
    <style>
        @page {
            margin: 18px 20px 28px;
        }
        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 9.2px;
            line-height: 1.38;
            color: #111827;
            margin: 0;
        }
        .header-box {
            border: 1.5px solid #1f2937;
            margin-bottom: 6px;
        }
        .header-top {
            padding: 8px 10px 6px;
            border-bottom: 1.2px solid #1f2937;
        }
        .brand-title {
            text-align: center;
            font-size: 19px;
            font-weight: 700;
            color: #365314;
            letter-spacing: 0.04em;
            margin: 0 0 5px;
        }
        .service-group-title {
            font-size: 9.5px;
            font-weight: 700;
            color: #991b1b;
            margin: 3px 0 1px;
        }
        .service-group-desc {
            font-size: 8.8px;
            color: #1e3a8a;
            font-weight: 600;
            margin: 0 0 3px 10px;
        }
        .header-address {
            padding: 5px 10px;
            text-align: center;
            font-size: 9px;
            font-weight: 700;
            color: #111827;
            border-bottom: 1.2px solid #1f2937;
        }
        .header-contact {
            padding: 5px 10px;
            text-align: center;
            border-bottom: 1.2px solid #1f2937;
        }
        .contact-line {
            font-size: 8.8px;
            font-weight: 700;
            color: #1e3a8a;
        }
        .emergency-title {
            font-size: 8.8px;
            font-weight: 700;
            color: #dc2626;
            margin-top: 2px;
        }
        .emergency-name {
            font-size: 9.8px;
            font-weight: 700;
            color: #111827;
            margin-top: 1px;
        }
        .file-meta-bar {
            background: #f8fafc;
            padding: 4px 10px;
            font-size: 8.2px;
            color: #374151;
        }
        .file-meta-table {
            width: 100%;
            border-collapse: collapse;
        }
        .file-meta-table td {
            padding: 0;
            border: none;
        }
        .section-card {
            border: 1.2px solid #1f2937;
            margin-bottom: 7px;
            page-break-inside: avoid;
        }
        .section-card-flow {
            border: 1.2px solid #1f2937;
            margin-bottom: 7px;
            page-break-inside: auto;
        }
        .annexure-header {
            padding: 5px 8px;
            border-bottom: 1px solid #d1d5db;
            background: #fefce8;
            page-break-after: avoid;
        }
        .annexure-title-table {
            width: 100%;
            border-collapse: collapse;
        }
        .annexure-title-table td {
            border: none;
            padding: 0;
            vertical-align: middle;
        }
        .heading-highlight {
            background: #fef08a;
            padding: 1px 4px;
            font-weight: 700;
            font-size: 9.6px;
            text-decoration: underline;
            color: #111827;
        }
        .annexure-badge {
            border: 1px solid #374151;
            background: #ffffff;
            padding: 1px 6px;
            font-size: 8px;
            font-weight: 700;
            white-space: nowrap;
        }
        .subtitle-line {
            font-size: 8.6px;
            font-weight: 700;
            color: #1f2937;
            margin-top: 3px;
        }
        .section-body {
            padding: 6px 9px;
        }
        .doc-list {
            margin: 2px 0 4px;
            padding-left: 16px;
        }
        .doc-list li {
            margin-bottom: 2.5px;
            font-weight: 600;
            word-wrap: break-word;
            overflow-wrap: break-word;
        }
        .doc-subnote {
            font-weight: 400;
            font-size: 8.4px;
            color: #1f2937;
            margin-top: 1px;
        }
        .closing-note {
            margin-top: 5px;
            font-size: 8.4px;
            color: #1f2937;
            border-top: 1px dashed #d1d5db;
            padding-top: 4px;
            white-space: pre-line;
        }
        .fee-subtitle {
            font-size: 9px;
            font-weight: 700;
            background: #fef08a;
            display: inline-block;
            padding: 1px 4px;
            margin-bottom: 5px;
        }
        .fee-table {
            width: 100%;
            border-collapse: collapse;
            margin: 4px 0 6px;
            table-layout: auto;
        }
        .fee-table thead {
            display: table-header-group;
        }
        .fee-table tr {
            page-break-inside: avoid;
        }
        .fee-table th, .fee-table td {
            border: 1px solid #d1d5db;
            padding: 3.5px 6px;
            font-size: 8.6px;
            word-wrap: break-word;
            overflow-wrap: break-word;
            vertical-align: top;
        }
        .fee-table th {
            background: #f3f4f6;
            text-align: left;
            font-weight: 700;
        }
        .fee-matched-row {
            background: #ecfdf5;
            font-weight: 700;
        }
        .process-fee-banner {
            background: #fef08a;
            padding: 3px 6px;
            font-weight: 700;
            font-size: 9px;
            margin: 5px 0;
            border: 1px solid #eab308;
        }
        .info-banner {
            background: #fef08a;
            padding: 2.5px 6px;
            font-weight: 700;
            font-size: 8.9px;
            color: #111827;
            margin: 5px 0 3px;
            border-left: 3px solid #ca8a04;
            page-break-after: avoid;
        }
        .block-heading {
            font-size: 9.6px;
            font-weight: 700;
            color: #111827;
            margin: 6px 0 2px;
            page-break-after: avoid;
        }
        .block-subheading {
            font-size: 8.9px;
            font-weight: 700;
            color: #1f2937;
            margin: 5px 0 2px;
            border-bottom: 1px solid #e5e7eb;
            padding-bottom: 1.5px;
            page-break-after: avoid;
        }
        .notes-box {
            border: 1px solid #d1d5db;
            border-left: 3px solid #ca8a04;
            background: #fffbeb;
            padding: 4px 7px;
            margin: 4px 0;
            page-break-inside: avoid;
        }
        .notes-title {
            font-weight: 700;
            font-size: 8.6px;
            color: #92400e;
            margin-bottom: 1.5px;
        }
        .fee-block-wrap {
            border: 1px solid #d1d5db;
            background: #fafafa;
            padding: 5px 7px;
            margin: 4px 0 6px;
        }
        .info-item {
            margin-bottom: 6px;
            page-break-inside: avoid;
        }
        .series-list-table {
            width: 100%;
            border-collapse: collapse;
            margin: 2px 0 4px;
        }
        .series-list-table tr {
            page-break-inside: avoid;
        }
        .series-list-table td {
            border: none;
            padding: 1.5px 0;
            vertical-align: top;
            word-wrap: break-word;
            overflow-wrap: break-word;
        }
        .series-num {
            width: 22px;
            font-weight: 600;
            color: #111827;
            padding-right: 4px !important;
            white-space: nowrap;
        }
        .series-bullet {
            width: 14px;
            font-weight: 700;
            color: #111827;
            padding-right: 4px !important;
        }
        .series-text {
            white-space: pre-line;
        }
        .bullet-list {
            margin: 2px 0 4px;
            padding-left: 15px;
        }
        .bullet-list li {
            margin-bottom: 2.5px;
            word-wrap: break-word;
            overflow-wrap: break-word;
        }
        .para-line {
            margin: 0 0 4px;
            white-space: pre-line;
            word-wrap: break-word;
            overflow-wrap: break-word;
        }
        .alert-note {
            border: 1px solid #d97706;
            background: #fffbeb;
            padding: 4px 7px;
            font-size: 8.4px;
            color: #92400e;
            margin-top: 4px;
        }
        .muted {
            color: #4b5563;
            font-size: 8.3px;
        }
    </style>
</head>
<body>
    {{-- HEADER AND BUSINESS INFORMATION --}}
    <div class="header-box">
        <div class="header-top">
            <h1 class="brand-title">{{ $brandTitle }}</h1>
            @if (filled($waterDesc))
                <div class="service-group-title">&#10070; {{ $waterTitle }} –</div>
                <div class="service-group-desc">&rsaquo; {{ $waterDesc }}</div>
            @endif
            @if (filled($mpcbDesc))
                <div class="service-group-title">&#10070; {{ $mpcbTitle }} –</div>
                <div class="service-group-desc">&rsaquo; {{ $mpcbDesc }}</div>
            @endif
        </div>
        @if (filled($regAddress))
            <div class="header-address">Regd. Office Address :- {{ $regAddress }}</div>
        @endif
        <div class="header-contact">
            <div class="contact-line">
                @if (filled($whatsappMobile)) Office Support &amp; WhatsApp Mobile :- {{ $whatsappMobile }} @endif
                @if (filled($whatsappMobile) && filled($supportEmail)) / @endif
                @if (filled($supportEmail)) EMAIL ID :- {{ $supportEmail }} @endif
            </div>
            @if (filled($emergencyContact))
                <div class="emergency-title">{{ $emergencyTitle }}</div>
                <div class="emergency-name">{{ $emergencyContact }}</div>
            @endif
        </div>
        <div class="file-meta-bar">
            <table class="file-meta-table">
                <tr>
                    <td><strong>File ID:</strong> {{ $fileCode }}</td>
                    <td><strong>Client:</strong> {{ $enquiry->client?->legal_name ?? $enquiry->contact_name }}</td>
                    <td><strong>Unit:</strong> {{ $enquiry->industryUnit?->name ?? '—' }}</td>
                    <td style="text-align: right;"><strong>Date:</strong> {{ $generatedAt->format('d-m-Y') }}</td>
                </tr>
                <tr>
                    <td colspan="2"><strong>Requested Service:</strong> {{ $enquiry->service ? $enquiry->service->code.' — '.$enquiry->service->name : '—' }}</td>
                    <td colspan="2" style="text-align: right;">
                        @if (filled($document->capital_investment_lakhs))
                            <strong>CA Investment:</strong> ₹{{ $document->capital_investment_lakhs }} Lakhs
                        @endif
                    </td>
                </tr>
            </table>
        </div>
    </div>

    {{-- DOCUMENT CHECKLIST (WHEN POPULATED OR CONFIGURED) --}}
    @if ($showDocCard)
        <div class="section-card-flow">
            <div class="annexure-header">
                <table class="annexure-title-table">
                    <tr>
                        <td><span class="heading-highlight">{{ $docList['title'] ?? '*MPCB INDUSTRY DOCUMENT LIST*' }}</span></td>
                        @if (filled($docLabel))
                            <td style="text-align: right;"><span class="annexure-badge">{{ $docLabel }}</span></td>
                        @endif
                    </tr>
                </table>
                @if (filled($subtitle))
                    <div class="subtitle-line">{{ $subtitle }}</div>
                @endif
            </div>
            <div class="section-body">
                @if (! empty($docItems))
                    <table class="series-list-table">
                        @foreach ($docItems as $docIdx => $item)
                            <tr>
                                <td class="series-num">{{ $docIdx + 1 }}.</td>
                                <td>
                                    <div style="font-weight: 600;"><span class="series-text">{{ $item['title'] ?? '' }}</span></div>
                                    @if (! empty($item['note']))
                                        <div class="doc-subnote"><span class="series-text">{{ $item['note'] }}</span></div>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </table>
                @endif
                @if (filled($docList['closing_note'] ?? null))
                    <div class="closing-note">{{ $docList['closing_note'] }}</div>
                @endif
            </div>
        </div>
    @elseif (filled($subtitle))
        <div class="subtitle-line" style="margin-bottom: 6px; padding: 3px 6px; border: 1px solid #d1d5db; background: #fefce8;">
            {{ $subtitle }}
        </div>
    @endif

    {{-- LEGACY STRUCTURED FEE BANDS (PRESERVED FOR EXISTING REVISIONS & ENQUIRY WORKING COPIES) --}}
    @if ($showLegacyFeeCard)
        <div class="section-card-flow">
            <div class="annexure-header">
                <table class="annexure-title-table">
                    <tr>
                        <td><span class="heading-highlight">{{ $feeStructure['title'] ?? 'MPCB INDUSTRIES FEE STRUCTURE' }}</span></td>
                        <td style="text-align: right;"><span class="annexure-badge">Annexure - B</span></td>
                    </tr>
                </table>
            </div>
            <div class="section-body">
                @if (filled($feeStructure['subtitle'] ?? null))
                    <div class="fee-subtitle">{{ $feeStructure['subtitle'] }}</div>
                @endif

                @if ($investmentSlabs->isNotEmpty())
                    <table class="fee-table">
                        <thead>
                            <tr>
                                <th>Investment Category (Government Fee)</th>
                                <th>Bounds (Lakhs)</th>
                                <th>Term</th>
                                <th style="text-align: right;">Fee Amount</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($investmentSlabs as $slab)
                                @php
                                    $isMatched = ($investmentResolution['status'] ?? '') === 'matched'
                                        && ($investmentResolution['matched_band']['label'] ?? null) === ($slab['label'] ?? null);
                                @endphp
                                <tr class="{{ $isMatched ? 'fee-matched-row' : '' }}">
                                    <td>&#10003; {{ $slab['label'] }}</td>
                                    <td>
                                        {{ ($slab['min_inclusive'] ?? false) ? '[' : '(' }}{{ $slab['min_investment_lakhs'] ?? '0.00' }} – {{ $slab['max_investment_lakhs'] ?? 'Above' }}{{ ($slab['max_inclusive'] ?? true) ? ']' : ')' }}
                                    </td>
                                    <td>{{ $slab['term_label'] ?: '—' }}</td>
                                    <td style="text-align: right;">{{ \App\Support\Money::inr($slab['amount']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif

                @if (($investmentResolution['status'] ?? '') === 'matched')
                    <div class="alert-note" style="border-color: #059669; background: #ecfdf5; color: #065f46;">
                        <strong>Applicable Investment Slab (₹{{ $document->capital_investment_lakhs }} Lakhs):</strong>
                        {{ $investmentResolution['matched_band']['label'] }} — {{ \App\Support\Money::inr($investmentResolution['amount']) }}
                    </div>
                @elseif (filled($document->capital_investment_lakhs) && in_array($investmentResolution['status'] ?? '', ['gap_unconfigured', 'no_slabs_configured'], true))
                    <div class="alert-note">
                        Capital investment ₹{{ $document->capital_investment_lakhs }} Lakhs does not fall within configured fee slabs. Applicable fee requires manual confirmation.
                    </div>
                @endif

                @foreach ($processFees as $pf)
                    <div class="process-fee-banner">
                        {{ $pf['label'] }} - {{ \App\Support\Money::inr($pf['amount']) }}
                    </div>
                @endforeach

                @foreach ($consultancyFees as $cf)
                    <p class="para-line"><strong>{{ $cf['label'] }}:</strong> {{ \App\Support\Money::inr($cf['amount']) }}</p>
                @endforeach

                @if ($feeSchedule['configured'] ?? false)
                    <p class="muted" style="margin-top: 3px;">
                        Configured Service Fee Schedule Snapshot — Govt Fee: {{ \App\Support\Money::inr($feeSchedule['government_fee']) }} ·
                        Consultancy Fee: {{ \App\Support\Money::inr($feeSchedule['consultancy_fee']) }}
                    </p>
                @endif

                @if (filled($feeStructure['closing_note'] ?? null))
                    <div class="closing-note">{{ $feeStructure['closing_note'] }}</div>
                @endif
            </div>
        </div>
    @endif

    {{-- FLEXIBLE ANNEXURES & LEGACY SECTIONS IN CONFIGURED ORDER --}}
    @foreach ($renderGroups as $group)
        @if ($group['kind'] === 'legacy_d_group')
            <div class="section-card-flow">
                <div class="annexure-header">
                    <table class="annexure-title-table">
                        <tr>
                            <td><span class="heading-highlight">INFORMATION &amp; INSTRUCTIONS</span></td>
                            <td style="text-align: right;"><span class="annexure-badge">Annexure - D</span></td>
                        </tr>
                    </table>
                </div>
                <div class="section-body">
                    @foreach ($group['items'] as $sec)
                        <div class="info-item">
                            <div class="info-banner">{{ $sec['heading'] }}</div>
                            @if (filled($sec['subheading'] ?? null))
                                <div class="muted" style="margin-bottom: 2px;">{{ $sec['subheading'] }}</div>
                            @endif
                            @foreach ($sec['paragraphs'] ?? [] as $para)
                                <p class="para-line">{{ $para }}</p>
                            @endforeach
                            @if (! empty($sec['bullets']))
                                <table class="series-list-table">
                                    @foreach ($sec['bullets'] as $bullet)
                                        <tr>
                                            <td class="series-bullet">&bull;</td>
                                            <td><span class="series-text">{{ $bullet }}</span></td>
                                        </tr>
                                    @endforeach
                                </table>
                            @endif
                            @if (! empty($sec['numbered_points']))
                                <table class="series-list-table">
                                    @foreach ($sec['numbered_points'] as $ptIdx => $pt)
                                        <tr>
                                            <td class="series-num">{{ $ptIdx + 1 }}.</td>
                                            <td><span class="series-text">{{ $pt }}</span></td>
                                        </tr>
                                    @endforeach
                                </table>
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>
        @else
            @php
                $sec = $group['section'];
                $secBlocks = $sec['blocks'] ?? null;
                if ($secBlocks === null) {
                    $secBlocks = app(\App\Services\ClientInfo\ClientInfoBlockNormalizer::class)
                        ->blocksFromSectionContent([
                            'paragraphs' => $sec['paragraphs'] ?? [],
                            'bullets' => $sec['bullets'] ?? [],
                            'numbered_points' => $sec['numbered_points'] ?? [],
                        ], null);
                }
            @endphp
            <div class="section-card-flow">
                <div class="annexure-header">
                    <table class="annexure-title-table">
                        <tr>
                            <td><span class="heading-highlight">{{ $sec['heading'] }}</span></td>
                            @if (filled($sec['annexure_label'] ?? null))
                                <td style="text-align: right;"><span class="annexure-badge">{{ $sec['annexure_label'] }}</span></td>
                            @endif
                        </tr>
                    </table>
                    @if (filled($sec['subheading'] ?? null))
                        <div class="subtitle-line">{{ $sec['subheading'] }}</div>
                    @endif
                </div>
                <div class="section-body">
                    @foreach ($secBlocks as $blk)
                        @php $bType = $blk['type'] ?? ''; @endphp

                        @if ($bType === 'heading')
                            <div class="{{ ($blk['level'] ?? 'subheading') === 'heading' ? 'block-heading' : 'block-subheading' }}">
                                {{ $blk['text'] ?? '' }}
                            </div>
                        @elseif ($bType === 'paragraph')
                            <p class="para-line">{{ $blk['text'] ?? '' }}</p>
                        @elseif ($bType === 'notes')
                            <div class="notes-box">
                                @if (filled($blk['title'] ?? null))
                                    <div class="notes-title">{{ $blk['title'] }}</div>
                                @endif
                                @if (filled($blk['text'] ?? null))
                                    <p class="para-line" style="margin: 0;">{{ $blk['text'] }}</p>
                                @endif
                            </div>
                        @elseif ($bType === 'bullet_list' && ! empty($blk['items']))
                            <table class="series-list-table">
                                @foreach ($blk['items'] as $item)
                                    <tr>
                                        <td class="series-bullet">&bull;</td>
                                        <td><span class="series-text">{{ $item }}</span></td>
                                    </tr>
                                @endforeach
                            </table>
                        @elseif ($bType === 'numbered_list' && ! empty($blk['items']))
                            <table class="series-list-table">
                                @foreach ($blk['items'] as $itemIdx => $item)
                                    <tr>
                                        <td class="series-num">{{ $itemIdx + 1 }}.</td>
                                        <td><span class="series-text">{{ $item }}</span></td>
                                    </tr>
                                @endforeach
                            </table>
                        @elseif ($bType === 'table')
                            @if (filled($blk['title'] ?? null))
                                <div class="block-subheading">{{ $blk['title'] }}</div>
                            @endif
                            <table class="fee-table">
                                @if (! empty($blk['columns']))
                                    <thead>
                                        <tr>
                                            @foreach ($blk['columns'] as $col)
                                                <th>{{ $col }}</th>
                                            @endforeach
                                        </tr>
                                    </thead>
                                @endif
                                <tbody>
                                    @foreach ($blk['rows'] ?? [] as $row)
                                        <tr>
                                            @foreach ($row as $cell)
                                                <td>{{ $cell }}</td>
                                            @endforeach
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        @elseif ($bType === 'fee_structure')
                            @php $fmt = $blk['format'] ?? 'rows'; @endphp
                            <div class="fee-block-wrap">
                                @if (filled($blk['title'] ?? null))
                                    <div class="info-banner" style="margin-top: 0;">{{ $blk['title'] }}</div>
                                @endif
                                @if (filled($blk['subtitle'] ?? null))
                                    <div class="fee-subtitle">{{ $blk['subtitle'] }}</div>
                                @endif

                                @if ($fmt === 'text' && filled($blk['text'] ?? null))
                                    <p class="para-line">{{ $blk['text'] }}</p>
                                @elseif ($fmt === 'table')
                                    <table class="fee-table">
                                        @if (! empty($blk['columns']))
                                            <thead>
                                                <tr>
                                                    @foreach ($blk['columns'] as $col)
                                                        <th>{{ $col }}</th>
                                                    @endforeach
                                                </tr>
                                            </thead>
                                        @endif
                                        <tbody>
                                            @foreach ($blk['rows'] ?? [] as $row)
                                                <tr>
                                                    @foreach ($row as $cell)
                                                        <td>{{ $cell }}</td>
                                                    @endforeach
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                @elseif ($fmt === 'rows' && ! empty($blk['fee_rows']))
                                    <table class="fee-table">
                                        <thead>
                                            <tr>
                                                <th>Fee Item / Particulars</th>
                                                <th>Details</th>
                                                <th style="text-align: right;">Amount</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($blk['fee_rows'] as $fRow)
                                                <tr>
                                                    <td style="font-weight: 600;">{{ $fRow['label'] ?? '' }}</td>
                                                    <td>{{ $fRow['note'] ?? '—' }}</td>
                                                    <td style="text-align: right; font-weight: 700;">{{ $fRow['amount'] ?? '—' }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                @endif

                                @if (filled($blk['note'] ?? null))
                                    <div class="closing-note">{{ $blk['note'] }}</div>
                                @endif
                            </div>
                        @endif
                    @endforeach
                </div>
            </div>
        @endif
    @endforeach

    <script type="text/php">
        if (isset($pdf)) {
            $font = $fontMetrics->getFont("DejaVu Sans", "normal");
            $pdf->page_text(20, 818, "File ID: {{ addslashes($fileCode) }} | Paryavaran Mitra ERP", $font, 7.5, [0.35, 0.35, 0.35]);
            $pdf->page_text(520, 818, "Page {PAGE_NUM} of {PAGE_COUNT}", $font, 7.5, [0.35, 0.35, 0.35]);
        }
    </script>
</body>
</html>
