<?php

namespace App\Actions\ClientInfo;

use App\Models\ClientInfoTemplateRevision;
use App\Models\Enquiry;
use App\Services\ClientInfo\ClientInfoBlockNormalizer;
use App\Services\ClientInfo\ServiceDocumentChecklistResolver;
use App\Services\Fees\ApplicableFee;

class BuildEnquiryClientInfoPayload
{
    public function __construct(
        private ApplicableFee $applicableFee,
        private ClientInfoBlockNormalizer $blockNormalizer,
        private ServiceDocumentChecklistResolver $checklistResolver,
    ) {}

    /**
     * Build an independent working-copy payload from an immutable template revision.
     *
     * @return array{
     *     payload: array<string, mixed>,
     *     fee_schedule_id: ?int,
     *     government_fee: ?string,
     *     consultancy_fee: ?string
     * }
     */
    public function build(Enquiry $enquiry, ClientInfoTemplateRevision $revision): array
    {
        $revision->loadMissing(['template', 'feeBands', 'sections']);
        $enquiry->loadMissing('service');

        $schedule = null;
        if ($enquiry->service !== null) {
            $schedule = $this->applicableFee->on(
                $enquiry->service,
                $enquiry->enquiry_date ?? today(),
            );
        }

        $docSection = $revision->sections->firstWhere('section_key', 'annexure_a_documents');
        $serviceId = $enquiry->service_id ?? $enquiry->service?->id;
        $documentItems = $this->checklistResolver->resolveChecklistItems(
            $serviceId,
            $docSection?->content_json['document_items'] ?? [],
        );

        $feeBands = $revision->feeBands
            ->map(fn ($band): array => [
                'band_type' => $band->band_type,
                'label' => $band->label,
                'min_investment_lakhs' => $band->min_investment_lakhs !== null ? (string) $band->min_investment_lakhs : null,
                'min_inclusive' => (bool) $band->min_inclusive,
                'max_investment_lakhs' => $band->max_investment_lakhs !== null ? (string) $band->max_investment_lakhs : null,
                'max_inclusive' => (bool) $band->max_inclusive,
                'term_label' => $band->term_label,
                'amount' => (string) $band->amount,
                'display_order' => (int) $band->display_order,
            ])
            ->values()
            ->all();

        $sections = $revision->sections
            ->reject(fn ($section): bool => $section->section_key === 'annexure_a_documents')
            ->values()
            ->map(function ($section): array {
                $content = $section->content_json ?? [];
                $blocks = $this->blockNormalizer->blocksFromSectionContent($content, $section->subheading);

                return [
                    'section_key' => $section->section_key,
                    'annexure_label' => $section->annexure_label,
                    'section_type' => $section->section_type,
                    'heading' => $section->heading,
                    'subheading' => $section->subheading,
                    'blocks' => $blocks,
                    'paragraphs' => array_values($content['paragraphs'] ?? []),
                    'bullets' => array_values($content['bullets'] ?? []),
                    'numbered_points' => array_values($content['numbered_points'] ?? []),
                    'is_optional' => (bool) $section->is_optional,
                    'is_visible' => (bool) $section->is_visible,
                    'is_custom' => $section->section_type === 'custom',
                    'display_order' => (int) $section->display_order,
                ];
            })
            ->all();

        $payload = [
            'header_subtitle' => $revision->header_subtitle,
            'document_list' => [
                'annexure_label' => $docSection !== null ? $docSection->annexure_label : 'Annexure - A',
                'title' => $revision->document_list_title,
                'items' => array_values($documentItems),
                'closing_note' => $revision->document_list_note,
            ],
            'fee_structure' => [
                'title' => $revision->fee_structure_title,
                'subtitle' => $revision->fee_structure_subtitle,
                'bands' => $feeBands,
                'closing_note' => $revision->fee_structure_note,
                'fee_schedule' => [
                    'configured' => $schedule !== null,
                    'id' => $schedule?->id,
                    'government_fee' => $schedule !== null ? (string) $schedule->government_fee : null,
                    'consultancy_fee' => $schedule !== null ? (string) $schedule->consultancy_fee : null,
                ],
            ],
            'sections' => $sections,
        ];

        return [
            'payload' => $payload,
            'fee_schedule_id' => $schedule?->id,
            'government_fee' => $schedule !== null ? (string) $schedule->government_fee : null,
            'consultancy_fee' => $schedule !== null ? (string) $schedule->consultancy_fee : null,
        ];
    }
}
