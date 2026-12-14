<?php

namespace App\Http\Controllers;

use App\Enums\DocumentReuseScope;
use App\Enums\RecordStatus;
use App\Models\DocumentCategory;
use App\Models\MasterDocument;
use App\Models\MasterDocumentIndustry;
use App\Services\Audit\AuditLogger;
use App\Support\LikeTerm;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class DocumentCatalogController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless($request->user()?->hasPermission('documents.view'), 403);

        $search = $request->string('q')->trim()->toString();
        $categoryId = $request->integer('category_id');
        $scope = $request->string('reuse_scope')->trim()->toString();
        $status = $request->string('status')->trim()->toString();

        $query = MasterDocument::query()->with('category');

        if ($search !== '') {
            $like = LikeTerm::contains($search);
            $query->where(function ($q) use ($like) {
                $q->where('name', 'like', $like)
                    ->orWhere('code', 'like', $like)
                    ->orWhere('description', 'like', $like);
            });
        }

        if ($categoryId > 0) {
            $query->where('document_category_id', $categoryId);
        }

        if ($scope !== '' && DocumentReuseScope::tryFrom($scope)) {
            $query->where('reuse_scope', $scope);
        }

        if ($status === 'active') {
            $query->where('status', RecordStatus::Active);
        } elseif ($status === 'inactive') {
            $query->where('status', RecordStatus::Inactive);
        }

        return view('documents.index', [
            'categories' => DocumentCategory::query()->withCount('documents')->orderBy('display_order')->orderBy('name')->get(),
            'documents' => $query->orderBy('display_order')->orderBy('name')->paginate(20)->withQueryString(),
            'search' => $search,
            'selectedCategory' => $categoryId,
            'selectedScope' => $scope,
            'selectedStatus' => $status,
        ]);
    }

    public function createCategory(): View
    {
        abort_unless(request()->user()?->hasPermission('documents.manage'), 403);

        $category = new DocumentCategory(['display_order' => 0]);
        $category->status = RecordStatus::Active;

        return view('documents.category-form', ['category' => $category]);
    }

    public function storeCategory(Request $request, AuditLogger $audit): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('documents.manage'), 403);
        $data = $this->categoryData($request);
        $category = new DocumentCategory;
        $category->fill($data);
        $category->status = RecordStatus::Active;
        $category->created_by = $request->user()->id;
        $category->updated_by = $request->user()->id;
        $category->save();
        $audit->log(action: 'document_category.created', subject: $category, newValues: ['name' => $category->name], actor: $request->user(), portal: $request->user()->portal);

        return redirect()->to($this->portalRoute('documents.index'))->with('status', __('filing.category_saved'));
    }

    public function editCategory(DocumentCategory $category): View
    {
        abort_unless(request()->user()?->hasPermission('documents.manage'), 403);

        return view('documents.category-form', ['category' => $category]);
    }

    public function updateCategory(Request $request, DocumentCategory $category, AuditLogger $audit): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('documents.manage'), 403);
        $category->fill($this->categoryData($request));
        $category->status = $request->boolean('is_active') ? RecordStatus::Active : RecordStatus::Inactive;
        $category->updated_by = $request->user()->id;
        $category->save();
        $audit->log(action: 'document_category.updated', subject: $category, newValues: ['name' => $category->name, 'status' => $category->status->value], actor: $request->user(), portal: $request->user()->portal);

        return redirect()->to($this->portalRoute('documents.index'))->with('status', __('filing.category_saved'));
    }

    public function destroyCategory(Request $request, DocumentCategory $category, AuditLogger $audit): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('documents.manage'), 403);

        if ($category->documents()->exists()) {
            $category->status = RecordStatus::Inactive;
            $category->save();

            return redirect()->to($this->portalRoute('documents.index'))->with('status', __('filing.category_archived'));
        }

        $audit->log(action: 'document_category.deleted', subject: $category, oldValues: ['name' => $category->name], actor: $request->user(), portal: $request->user()->portal);
        $category->delete();

        return redirect()->to($this->portalRoute('documents.index'))->with('status', __('filing.category_deleted'));
    }

    public function createDocument(): View
    {
        abort_unless(request()->user()?->hasPermission('documents.manage'), 403);

        $document = new MasterDocument(['display_order' => 0]);
        $document->reuse_scope = DocumentReuseScope::Client;
        $document->status = RecordStatus::Active;

        return view('documents.document-form', [
            'document' => $document,
            'categories' => DocumentCategory::query()->where('status', RecordStatus::Active)->orderBy('display_order')->get(),
            'selectedIndustries' => [],
        ]);
    }

    public function storeDocument(Request $request, AuditLogger $audit): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('documents.manage'), 403);
        $document = new MasterDocument;
        $this->fillDocument($document, $request);
        $document->status = RecordStatus::Active;
        $document->created_by = $request->user()->id;
        $document->updated_by = $request->user()->id;
        $document->save();
        $this->syncIndustries($document, $request);
        $audit->log(action: 'document.created', subject: $document, newValues: ['name' => $document->name, 'code' => $document->code, 'reuse_scope' => $document->reuse_scope->value], actor: $request->user(), portal: $request->user()->portal);

        return redirect()->to($this->portalRoute('documents.index'))->with('status', __('filing.document_saved'));
    }

    public function editDocument(MasterDocument $document): View
    {
        abort_unless(request()->user()?->hasPermission('documents.manage'), 403);

        return view('documents.document-form', [
            'document' => $document,
            'categories' => DocumentCategory::query()->orderBy('display_order')->get(),
            'selectedIndustries' => $document->industries()->pluck('industry_category')->all(),
        ]);
    }

    public function updateDocument(Request $request, MasterDocument $document, AuditLogger $audit): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('documents.manage'), 403);
        $this->fillDocument($document, $request);
        $document->status = $request->boolean('is_active') ? RecordStatus::Active : RecordStatus::Inactive;
        $document->updated_by = $request->user()->id;
        $document->save();
        $this->syncIndustries($document, $request);
        $audit->log(action: 'document.updated', subject: $document, newValues: ['name' => $document->name, 'status' => $document->status->value, 'reuse_scope' => $document->reuse_scope->value], actor: $request->user(), portal: $request->user()->portal);

        return redirect()->to($this->portalRoute('documents.index'))->with('status', __('filing.document_saved'));
    }

    public function destroyDocument(Request $request, MasterDocument $document, AuditLogger $audit): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('documents.manage'), 403);

        if ($document->isReferenced()) {
            $document->status = RecordStatus::Inactive;
            $document->save();

            return redirect()->to($this->portalRoute('documents.index'))->with('status', __('filing.document_archived'));
        }

        $audit->log(action: 'document.deleted', subject: $document, oldValues: ['name' => $document->name], actor: $request->user(), portal: $request->user()->portal);
        $document->delete();

        return redirect()->to($this->portalRoute('documents.index'))->with('status', __('filing.document_deleted'));
    }

    /**
     * @return array{name: string, description: ?string, display_order: int}
     */
    private function categoryData(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'display_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        return [
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'display_order' => (int) ($data['display_order'] ?? 0),
        ];
    }

    private function fillDocument(MasterDocument $document, Request $request): void
    {
        $data = $request->validate([
            'document_category_id' => ['required', 'integer', Rule::exists('document_categories', 'id')],
            'code' => ['nullable', 'string', 'max:40', Rule::unique('master_documents', 'code')->ignore($document->id)],
            'name' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:500'],
            'reuse_scope' => ['required', Rule::enum(DocumentReuseScope::class)],
            'tracks_expiry' => ['sometimes', 'boolean'],
            'display_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'industries' => ['nullable', 'array'],
            'industries.*' => ['string', Rule::in(config('industries.categories', []))],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $document->document_category_id = (int) $data['document_category_id'];
        if (filled($data['code'] ?? null)) {
            $document->code = strtoupper($data['code']);
        } elseif (blank($document->code)) {
            $document->code = MasterDocument::generateNextCode();
        }
        $document->name = $data['name'];
        $document->description = $data['description'] ?? null;
        $document->reuse_scope = DocumentReuseScope::from($data['reuse_scope']);
        $document->tracks_expiry = $request->boolean('tracks_expiry');
        $document->display_order = (int) ($data['display_order'] ?? 0);
    }

    private function syncIndustries(MasterDocument $document, Request $request): void
    {
        $document->industries()->delete();

        foreach (array_unique($request->input('industries', [])) as $category) {
            $row = new MasterDocumentIndustry;
            $row->master_document_id = $document->id;
            $row->industry_category = $category;
            $row->save();
        }
    }
}
