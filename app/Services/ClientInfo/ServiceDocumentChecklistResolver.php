<?php

namespace App\Services\ClientInfo;

use App\Enums\RecordStatus;
use App\Models\Enquiry;
use App\Models\Service;
use App\Models\ServiceDocument;
use Illuminate\Validation\ValidationException;

class ServiceDocumentChecklistResolver
{
    /**
     * Resolve active service-configured checklist items in their configured display order.
     *
     * @return list<array<string, mixed>>
     */
    public function forServiceId(?int $serviceId): array
    {
        if ($serviceId === null || $serviceId <= 0) {
            return [];
        }

        $links = ServiceDocument::query()
            ->with('document')
            ->where('service_id', $serviceId)
            ->orderBy('display_order')
            ->orderBy('id')
            ->get();

        return $this->mapLinks($links);
    }

    /**
     * Resolve active service-configured checklist items from a Service model.
     *
     * @return list<array<string, mixed>>
     */
    public function forService(?Service $service): array
    {
        if ($service === null || ! $service->exists) {
            return [];
        }

        return $this->forServiceId((int) $service->id);
    }

    /**
     * Resolve active service-configured checklist items for multiple service IDs keyed by string ID.
     *
     * @param  iterable<int, int|string>  $serviceIds
     * @return array<string, list<array<string, mixed>>>
     */
    public function mapForServiceIds(iterable $serviceIds): array
    {
        $ids = collect($serviceIds)->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->unique()->values()->all();
        if ($ids === []) {
            return [];
        }

        $links = ServiceDocument::query()
            ->with('document')
            ->whereIn('service_id', $ids)
            ->orderBy('display_order')
            ->orderBy('id')
            ->get()
            ->groupBy('service_id');

        $out = [];
        foreach ($ids as $id) {
            $out[(string) $id] = $this->mapLinks($links->get($id, collect()));
        }

        return $out;
    }

    /**
     * Authoritatively resolve initial checklist items for a template or unedited enquiry:
     * - Active ServiceDocuments always take precedence.
     * - When a service change occurs and the new service has no ServiceDocuments, previous items are cleared.
     * - Legacy manually configured items (without source_type=service_document) are preserved safely when no ServiceDocuments exist.
     *
     * @param  array<int, array<string, mixed>>  $fallbackLegacyItems
     * @return list<array<string, mixed>>
     */
    public function resolveChecklistItems(?int $serviceId, array $fallbackLegacyItems = [], bool $serviceChanged = false): array
    {
        $serviceItems = $this->forServiceId($serviceId);
        if ($serviceItems !== []) {
            return $serviceItems;
        }

        if ($serviceChanged) {
            return [];
        }

        return collect($fallbackLegacyItems)
            ->filter(fn ($item): bool => is_array($item)
                && ($item['source_type'] ?? 'legacy') !== 'service_document'
                && trim((string) ($item['title'] ?? '')) !== '')
            ->values()
            ->map(function (array $item, int $idx): array {
                $note = trim((string) ($item['note'] ?? ''));

                return [
                    'item_uid' => trim((string) ($item['item_uid'] ?? '')) ?: 'legacy-'.($idx + 1),
                    'source_type' => ($item['source_type'] ?? 'legacy') === 'custom' ? 'custom' : 'legacy',
                    'service_document_id' => null,
                    'master_document_id' => null,
                    'document_code' => null,
                    'title' => trim((string) $item['title']),
                    'note' => $note !== '' ? $note : null,
                    'original_title' => null,
                    'original_note' => null,
                    'is_customized' => false,
                    'is_required' => array_key_exists('is_required', $item) ? (bool) $item['is_required'] : true,
                    'display_order' => $idx + 1,
                ];
            })
            ->all();
    }

    /**
     * Validate and normalize enquiry-submitted checklist items on save or draft preview.
     * Verifies every service_document_id against either the enquiry's active ServiceDocuments
     * or items already validly snapshotted inside this enquiry's own working copy.
     *
     * @param  array<int, mixed>  $submittedItems
     * @param  array<int, mixed>  $existingItems
     * @return list<array<string, mixed>>
     */
    public function normalizeSubmittedChecklistItems(
        Enquiry $enquiry,
        array $submittedItems,
        array $existingItems,
    ): array {
        $activeByLinkId = collect($this->forServiceId($enquiry->service_id))
            ->keyBy(fn (array $row): int => (int) $row['service_document_id'])
            ->all();

        // Also allow source IDs already validly snapshotted on THIS enquiry only
        // (e.g., pending service change reconciliation or previously added service doc edited in place).
        $snapshotByLinkId = [];
        foreach ($existingItems as $existing) {
            if (! is_array($existing)) {
                continue;
            }
            $linkId = isset($existing['service_document_id']) ? (int) $existing['service_document_id'] : 0;
            if ($linkId > 0) {
                $snapshotByLinkId[$linkId] = $existing;
            }
        }

        $normalized = [];
        $order = 1;

        foreach (array_values($submittedItems) as $index => $raw) {
            if (! is_array($raw)) {
                continue;
            }

            $title = trim((string) ($raw['title'] ?? ''));
            if ($title === '') {
                throw ValidationException::withMessages([
                    "document_items.{$index}.title" => 'Document title cannot be empty.',
                ]);
            }

            $noteRaw = trim((string) ($raw['note'] ?? ''));
            $note = $noteRaw !== '' ? $noteRaw : null;

            $rawSourceId = $raw['service_document_id'] ?? null;
            $hasSourceId = $rawSourceId !== null && $rawSourceId !== '';
            $sourceId = $hasSourceId ? (int) $rawSourceId : null;

            $requestedType = trim((string) ($raw['source_type'] ?? ''));
            if ($requestedType === '') {
                $requestedType = $hasSourceId ? 'service_document' : 'custom';
            }

            if ($requestedType === 'custom' || $requestedType === 'legacy') {
                if ($hasSourceId) {
                    throw ValidationException::withMessages([
                        "document_items.{$index}.service_document_id" => 'Custom or legacy checklist items cannot reference a ServiceDocument ID.',
                    ]);
                }

                $normalized[] = [
                    'item_uid' => trim((string) ($raw['item_uid'] ?? '')) ?: ($requestedType.'-'.$order.'-'.substr(md5($title.'|'.$order), 0, 8)),
                    'source_type' => $requestedType,
                    'service_document_id' => null,
                    'master_document_id' => null,
                    'document_code' => null,
                    'title' => $title,
                    'note' => $note,
                    'original_title' => null,
                    'original_note' => null,
                    'is_customized' => false,
                    'is_required' => array_key_exists('is_required', $raw)
                        ? filter_var($raw['is_required'], FILTER_VALIDATE_BOOL)
                        : true,
                    'display_order' => $order++,
                ];

                continue;
            }

            // source_type === 'service_document'
            if ($sourceId === null || $sourceId <= 0) {
                throw ValidationException::withMessages([
                    "document_items.{$index}.service_document_id" => 'Service-sourced document items must specify a valid ServiceDocument ID.',
                ]);
            }

            $baseline = $activeByLinkId[$sourceId] ?? ($snapshotByLinkId[$sourceId] ?? null);
            if ($baseline === null) {
                throw ValidationException::withMessages([
                    "document_items.{$index}.service_document_id" => 'Unauthorized or invalid ServiceDocument reference for this enquiry.',
                ]);
            }

            $origTitle = trim((string) ($baseline['original_title'] ?? $baseline['title'] ?? ''));
            $origNoteRaw = trim((string) ($baseline['original_note'] ?? $baseline['note'] ?? ''));
            $origNote = $origNoteRaw !== '' ? $origNoteRaw : null;

            $isCustomized = ($title !== $origTitle) || (($note ?? '') !== ($origNote ?? ''));

            $normalized[] = [
                'item_uid' => trim((string) ($raw['item_uid'] ?? '')) ?: 'svc-'.$sourceId,
                'source_type' => 'service_document',
                'service_document_id' => $sourceId,
                'master_document_id' => isset($baseline['master_document_id']) ? (int) $baseline['master_document_id'] : null,
                'document_code' => $baseline['document_code'] ?? null,
                'title' => $title,
                'note' => $note,
                'original_title' => $origTitle !== '' ? $origTitle : $title,
                'original_note' => $origNote,
                'is_customized' => $isCustomized,
                'is_required' => array_key_exists('is_required', $raw)
                    ? filter_var($raw['is_required'], FILTER_VALIDATE_BOOL)
                    : (bool) ($baseline['is_required'] ?? true),
                'display_order' => $order++,
            ];
        }

        return $normalized;
    }

    /**
     * Hydrate stored items for UI display with missing baseline fields filled safely for backward compatibility.
     *
     * @param  array<int, mixed>  $storedItems
     * @return list<array<string, mixed>>
     */
    public function hydrateForUi(array $storedItems, ?int $serviceId): array
    {
        $activeByLinkId = collect($this->forServiceId($serviceId))
            ->keyBy(fn (array $row): int => (int) $row['service_document_id'])
            ->all();

        $out = [];
        foreach (array_values($storedItems) as $idx => $raw) {
            if (! is_array($raw)) {
                continue;
            }

            $sourceId = isset($raw['service_document_id']) && $raw['service_document_id'] !== ''
                ? (int) $raw['service_document_id']
                : null;
            $type = trim((string) ($raw['source_type'] ?? ($sourceId ? 'service_document' : 'legacy')));
            if (! in_array($type, ['service_document', 'custom', 'legacy'], true)) {
                $type = $sourceId ? 'service_document' : 'custom';
            }

            $title = trim((string) ($raw['title'] ?? ''));
            $noteRaw = trim((string) ($raw['note'] ?? ''));
            $note = $noteRaw !== '' ? $noteRaw : null;

            $baseline = ($type === 'service_document' && $sourceId !== null)
                ? ($activeByLinkId[$sourceId] ?? null)
                : null;

            $origTitle = $type === 'service_document'
                ? (trim((string) ($raw['original_title'] ?? ($baseline['original_title'] ?? $title))) ?: $title)
                : null;

            $origNoteRaw = $type === 'service_document'
                ? trim((string) ($raw['original_note'] ?? ($baseline['original_note'] ?? ($note ?? ''))))
                : '';
            $origNote = ($type === 'service_document' && $origNoteRaw !== '') ? $origNoteRaw : null;

            $isCustomized = $type === 'service_document'
                && (($title !== ($origTitle ?? '')) || (($note ?? '') !== ($origNote ?? '')));

            $out[] = [
                'item_uid' => trim((string) ($raw['item_uid'] ?? '')) ?: ($type === 'service_document' && $sourceId ? 'svc-'.$sourceId : $type.'-'.($idx + 1)),
                'source_type' => $type,
                'service_document_id' => $type === 'service_document' ? $sourceId : null,
                'master_document_id' => $type === 'service_document' ? ($raw['master_document_id'] ?? ($baseline['master_document_id'] ?? null)) : null,
                'document_code' => $type === 'service_document' ? ($raw['document_code'] ?? ($baseline['document_code'] ?? null)) : null,
                'title' => $title,
                'note' => $note,
                'original_title' => $origTitle,
                'original_note' => $origNote,
                'is_customized' => $isCustomized,
                'is_required' => array_key_exists('is_required', $raw) ? (bool) $raw['is_required'] : true,
                'display_order' => (int) ($raw['display_order'] ?? ($idx + 1)),
            ];
        }

        return $out;
    }

    /**
     * @param  iterable<int, ServiceDocument>  $links
     * @return list<array<string, mixed>>
     */
    private function mapLinks(iterable $links): array
    {
        $items = [];

        foreach ($links as $link) {
            $master = $link->document;

            // Follow existing MasterDocument active/inactive status rules.
            if ($master === null || $master->status !== RecordStatus::Active) {
                continue;
            }

            $note = filled($link->instructions)
                ? trim((string) $link->instructions)
                : (filled($master->description) ? trim((string) $master->description) : null);
            $cleanNote = ($note !== null && $note !== '') ? $note : null;
            $cleanTitle = trim((string) $master->name);

            $items[] = [
                'item_uid' => 'svc-'.(int) $link->id,
                'source_type' => 'service_document',
                'service_document_id' => (int) $link->id,
                'master_document_id' => (int) $master->id,
                'document_code' => $master->code,
                'title' => $cleanTitle,
                'note' => $cleanNote,
                'original_title' => $cleanTitle,
                'original_note' => $cleanNote,
                'is_customized' => false,
                'is_required' => (bool) $link->is_required,
                'display_order' => (int) $link->display_order,
            ];
        }

        return $items;
    }
}
