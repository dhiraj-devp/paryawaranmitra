<?php

namespace App\Services\ClientInfo;

class EnquiryChecklistReconciler
{
    public function __construct(
        private ServiceDocumentChecklistResolver $checklistResolver,
    ) {}

    /**
     * Analyze how switching an enquiry to $toServiceId impacts its existing document checklist.
     *
     * @param  array<int, mixed>  $rawCurrentItems
     * @return array<string, mixed>
     */
    public function analyze(
        array $rawCurrentItems,
        ?int $fromServiceId,
        ?int $toServiceId,
        ?string $toServiceName = null,
    ): array {
        $currentItems = $this->checklistResolver->hydrateForUi($rawCurrentItems, $fromServiceId);
        $newServiceItems = $this->checklistResolver->forServiceId($toServiceId);

        $newByMasterId = [];
        foreach ($newServiceItems as $svcItem) {
            $mid = (int) ($svcItem['master_document_id'] ?? 0);
            if ($mid > 0) {
                $newByMasterId[$mid] = $svcItem;
            }
        }

        $matchedMasterIds = [];
        $removeUnmodified = [];
        $atRiskCustomized = [];
        $keepCustomizedMatched = [];
        $keepCustom = [];

        foreach ($currentItems as $item) {
            $type = $item['source_type'] ?? 'legacy';

            if ($type === 'custom') {
                $keepCustom[] = [
                    'item_uid' => $item['item_uid'],
                    'title' => $item['title'],
                    'note' => $item['note'],
                ];

                continue;
            }

            if ($type !== 'service_document') {
                // Legacy checklist items only pose a question if the target service has ServiceDocuments configured.
                if ($newServiceItems !== []) {
                    $atRiskCustomized[] = [
                        'item_uid' => $item['item_uid'],
                        'title' => $item['title'],
                        'note' => $item['note'],
                        'original_title' => null,
                        'original_note' => null,
                        'reason' => 'Legacy checklist item not linked to a Service Document.',
                    ];
                }

                continue;
            }

            $mid = (int) ($item['master_document_id'] ?? 0);
            if ($mid > 0 && isset($newByMasterId[$mid])) {
                $matchedMasterIds[$mid] = true;
                if ($item['is_customized']) {
                    $keepCustomizedMatched[] = [
                        'item_uid' => $item['item_uid'],
                        'title' => $item['title'],
                        'original_title' => $newByMasterId[$mid]['title'],
                    ];
                }
            } elseif ($item['is_customized']) {
                $atRiskCustomized[] = [
                    'item_uid' => $item['item_uid'],
                    'title' => $item['title'],
                    'note' => $item['note'],
                    'original_title' => $item['original_title'],
                    'original_note' => $item['original_note'],
                    'reason' => 'Customized on previous service; not configured on new service.',
                ];
            } else {
                $removeUnmodified[] = [
                    'item_uid' => $item['item_uid'],
                    'title' => $item['title'],
                    'document_code' => $item['document_code'],
                ];
            }
        }

        $addItems = [];
        foreach ($newServiceItems as $svcItem) {
            $mid = (int) ($svcItem['master_document_id'] ?? 0);
            if ($mid > 0 && isset($matchedMasterIds[$mid])) {
                continue;
            }
            $addItems[] = [
                'service_document_id' => $svcItem['service_document_id'],
                'title' => $svcItem['title'],
                'document_code' => $svcItem['document_code'],
            ];
        }

        $requiresConfirmation = $atRiskCustomized !== [];

        return [
            'pending' => $requiresConfirmation,
            'requires_confirmation' => $requiresConfirmation,
            'from_service_id' => $fromServiceId,
            'to_service_id' => $toServiceId,
            'to_service_name' => $toServiceName,
            'detected_at' => now()->toIso8601String(),
            'add_items' => $addItems,
            'remove_unmodified' => $removeUnmodified,
            'at_risk_customized' => $atRiskCustomized,
            'keep_customized_matched' => $keepCustomizedMatched,
            'keep_custom' => $keepCustom,
            'auto_merged_items' => $requiresConfirmation
                ? $currentItems
                : $this->apply($currentItems, $fromServiceId, $toServiceId, 'keep_as_custom'),
        ];
    }

    /**
     * Reconcile checklist items onto $toServiceId while preserving enquiry custom documents
     * and never retaining old ServiceDocuments under the new service.
     *
     * @param  array<int, mixed>  $rawCurrentItems
     * @return list<array<string, mixed>>
     */
    public function apply(
        array $rawCurrentItems,
        ?int $fromServiceId,
        ?int $toServiceId,
        string $atRiskStrategy = 'keep_as_custom',
    ): array {
        $currentItems = $this->checklistResolver->hydrateForUi($rawCurrentItems, $fromServiceId);
        $newServiceItems = $this->checklistResolver->forServiceId($toServiceId);

        $newByMasterId = [];
        foreach ($newServiceItems as $svcItem) {
            $mid = (int) ($svcItem['master_document_id'] ?? 0);
            if ($mid > 0) {
                $newByMasterId[$mid] = $svcItem;
            }
        }

        $matchedMasterIds = [];
        $merged = [];

        foreach ($currentItems as $item) {
            $type = $item['source_type'] ?? 'legacy';

            if ($type === 'custom') {
                $merged[] = $item;

                continue;
            }

            if ($type !== 'service_document') {
                if ($newServiceItems === []) {
                    // Preserve legacy snapshot when new service also has zero ServiceDocuments.
                    $merged[] = $item;
                } elseif ($atRiskStrategy === 'keep_as_custom') {
                    $merged[] = [
                        'item_uid' => 'custom-'.$item['item_uid'],
                        'source_type' => 'custom',
                        'service_document_id' => null,
                        'master_document_id' => null,
                        'document_code' => null,
                        'title' => $item['title'],
                        'note' => $item['note'],
                        'original_title' => null,
                        'original_note' => null,
                        'is_customized' => false,
                        'is_required' => $item['is_required'],
                        'display_order' => 0,
                    ];
                }

                continue;
            }

            $mid = (int) ($item['master_document_id'] ?? 0);
            if ($mid > 0 && isset($newByMasterId[$mid])) {
                $matchedMasterIds[$mid] = true;
                $target = $newByMasterId[$mid];

                if ($item['is_customized']) {
                    // Rebind to the new ServiceDocument link while keeping staff's customized title & note intact.
                    $merged[] = [
                        'item_uid' => 'svc-'.$target['service_document_id'],
                        'source_type' => 'service_document',
                        'service_document_id' => $target['service_document_id'],
                        'master_document_id' => $target['master_document_id'],
                        'document_code' => $target['document_code'],
                        'title' => $item['title'],
                        'note' => $item['note'],
                        'original_title' => $target['original_title'],
                        'original_note' => $target['original_note'],
                        'is_customized' => ($item['title'] !== $target['original_title'])
                            || (($item['note'] ?? '') !== ($target['original_note'] ?? '')),
                        'is_required' => $item['is_required'],
                        'display_order' => 0,
                    ];
                } else {
                    $merged[] = $target;
                }

                continue;
            }

            // Old service_document does NOT belong to the new service.
            if ($item['is_customized'] && $atRiskStrategy === 'keep_as_custom') {
                // Convert explicitly to Enquiry Custom so it is never masqueraded as a new-service document.
                $merged[] = [
                    'item_uid' => 'custom-migrated-'.$item['item_uid'],
                    'source_type' => 'custom',
                    'service_document_id' => null,
                    'master_document_id' => null,
                    'document_code' => null,
                    'title' => $item['title'],
                    'note' => $item['note'],
                    'original_title' => null,
                    'original_note' => null,
                    'is_customized' => false,
                    'is_required' => $item['is_required'],
                    'display_order' => 0,
                ];
            }
            // Unmodified old service_documents (or removed customized items) are excluded cleanly.
        }

        // Append newly introduced active ServiceDocuments from the new service
        foreach ($newServiceItems as $svcItem) {
            $mid = (int) ($svcItem['master_document_id'] ?? 0);
            if ($mid > 0 && isset($matchedMasterIds[$mid])) {
                continue;
            }
            $merged[] = $svcItem;
        }

        return collect($merged)
            ->values()
            ->map(function (array $row, int $idx): array {
                $row['display_order'] = $idx + 1;

                return $row;
            })
            ->all();
    }
}
