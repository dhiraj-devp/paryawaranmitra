<?php

namespace App\Actions\Filing;

use App\Enums\DocumentCollectionStatus;
use App\Enums\DocumentReuseScope;
use App\Models\DocumentCollection;
use App\Models\DocumentCollectionVersion;
use App\Models\User;
use App\Models\WorkOrderDocument;
use App\Services\Audit\AuditLogger;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CollectWorkOrderDocument
{
    public function __construct(private AuditLogger $audit) {}

    /**
     * @param  array{notes?: ?string, valid_until?: ?string, collected?: bool}  $attributes
     */
    public function execute(WorkOrderDocument $row, array $attributes, User $actor, ?UploadedFile $file = null): WorkOrderDocument
    {
        return DB::transaction(function () use ($row, $attributes, $actor, $file) {
            $row->load('workOrder');
            $order = $row->workOrder;
            $collected = filter_var($attributes['collected'] ?? false, FILTER_VALIDATE_BOOL);

            if (! $collected && $file === null && ! filled($attributes['notes'] ?? null)) {
                $row->document_collection_id = null;
                $row->save();

                return $row;
            }

            $scope = $row->reuse_scope;
            $key = DocumentCollection::scopeKey(
                $scope,
                $order->client_id,
                $row->master_document_id,
                $scope === DocumentReuseScope::IndustryUnit ? $order->industry_unit_id : null,
                $scope === DocumentReuseScope::WorkOrder ? $order->id : null,
            );

            $collection = DocumentCollection::query()->where('scope_key', $key)->lockForUpdate()->first() ?? new DocumentCollection;
            $creating = ! $collection->exists;
            $collection->scope_key = $key;
            $collection->client_id = $order->client_id;
            $collection->industry_unit_id = $scope === DocumentReuseScope::IndustryUnit ? $order->industry_unit_id : null;
            $collection->work_order_id = $scope === DocumentReuseScope::WorkOrder ? $order->id : ($collection->work_order_id ?: $order->id);
            $collection->master_document_id = $row->master_document_id;
            $collection->reuse_scope = $scope;
            $collection->status = DocumentCollectionStatus::Collected;
            $collection->collected_at = now();
            $collection->collected_by = $actor->id;
            $collection->verified_at = null;
            $collection->verified_by = null;
            $collection->notes = filled($attributes['notes'] ?? null) ? $attributes['notes'] : $collection->notes;
            $collection->valid_until = filled($attributes['valid_until'] ?? null) ? $attributes['valid_until'] : $collection->valid_until;
            $collection->save();

            if ($file !== null) {
                $version = $this->storeVersion($collection, $file, $actor, $attributes['notes'] ?? null, $collection->valid_until?->toDateString());
                $collection->current_version_id = $version->id;
                $collection->save();
            }

            $row->document_collection_id = $collection->id;
            $row->save();
            $this->linkPeers($row, $collection);

            $this->audit->log(
                action: $creating ? 'document.collected' : 'document.version_recorded',
                subject: $order,
                newValues: [
                    'work_order_document_id' => $row->id,
                    'document_collection_id' => $collection->id,
                    'master_document_id' => $row->master_document_id,
                    'name' => $row->document_name,
                    'scope' => $scope->value,
                    'has_file' => $file !== null,
                ],
                actor: $actor,
                portal: $actor->portal,
            );

            return $row->fresh('collection.currentVersion');
        });
    }

    public function review(WorkOrderDocument $row, DocumentCollectionStatus $status, User $actor, ?string $notes = null): WorkOrderDocument
    {
        return DB::transaction(function () use ($row, $status, $actor, $notes) {
            $collection = $row->collection;

            if ($collection === null) {
                return $row;
            }

            $previous = $collection->status?->value;
            $collection->status = $status;
            $collection->notes = $notes ?? $collection->notes;

            if ($status === DocumentCollectionStatus::Verified) {
                $collection->verified_at = now();
                $collection->verified_by = $actor->id;
            }

            $collection->save();

            $this->audit->log(
                action: 'document.reviewed',
                subject: $row->workOrder,
                oldValues: ['status' => $previous],
                newValues: [
                    'document_collection_id' => $collection->id,
                    'status' => $status->value,
                    'name' => $row->document_name,
                ],
                actor: $actor,
                portal: $actor->portal,
            );

            return $row->fresh('collection');
        });
    }

    private function storeVersion(DocumentCollection $collection, UploadedFile $file, User $actor, ?string $notes, ?string $validUntil): DocumentCollectionVersion
    {
        $next = (int) $collection->versions()->max('version_number') + 1;
        $name = Str::uuid()->toString().'.'.$file->guessExtension();
        $path = $file->storeAs('collections/'.$collection->id, $name, config('security.documents_disk'));

        $version = new DocumentCollectionVersion;
        $version->document_collection_id = $collection->id;
        $version->version_number = $next;
        $version->disk = config('security.documents_disk');
        $version->path = $path;
        $version->original_name = $file->getClientOriginalName();
        $version->mime = $file->getClientMimeType();
        $version->size = $file->getSize();
        $version->notes = $notes;
        $version->valid_until = $validUntil;
        $version->uploaded_by = $actor->id;
        $version->save();

        return $version;
    }

    private function linkPeers(WorkOrderDocument $row, DocumentCollection $collection): void
    {
        if ($row->reuse_scope === DocumentReuseScope::WorkOrder || ! $collection->isReusable()) {
            return;
        }

        WorkOrderDocument::query()
            ->where('master_document_id', $row->master_document_id)
            ->where('reuse_scope', $row->reuse_scope)
            ->whereHas('workOrder', function ($query) use ($row, $collection) {
                $query->where('client_id', $collection->client_id);

                if ($row->reuse_scope === DocumentReuseScope::IndustryUnit) {
                    $query->where('industry_unit_id', $collection->industry_unit_id);
                }
            })
            ->update(['document_collection_id' => $collection->id]);
    }
}
