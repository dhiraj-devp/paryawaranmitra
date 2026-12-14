@php
    $checklistTitle = $checklistTitle ?? __('ui.client_info_templates.steps.documents');
    $editableChecklist = $editableChecklist ?? false;
@endphp

<x-ui.card class="p-3 space-y-3">
    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line pb-2">
        <div class="flex flex-wrap items-center gap-2">
            <h2 class="text-sm font-semibold text-ink">{{ $checklistTitle }}</h2>
            @if ($editableChecklist)
                <span class="rounded-full bg-forest-100 px-2 py-0.5 text-[11px] font-semibold text-forest-900" x-text="documentItems.length + ' items (' + serviceChecklistCount() + ' service · ' + customChecklistCount() + ' custom)'"></span>
            @else
                <span class="rounded-full bg-forest-100 px-2 py-0.5 text-[11px] font-semibold text-forest-900" x-text="displayedChecklistItems().length + ' items'"></span>
                <span x-show="checklistSource() === 'service'" x-cloak class="rounded bg-emerald-50 border border-emerald-200 px-2 py-0.5 text-[11px] font-medium text-emerald-800">
                    Auto-synced from Service Documents
                </span>
                <span x-show="checklistSource() === 'legacy'" x-cloak class="rounded bg-amber-50 border border-amber-200 px-2 py-0.5 text-[11px] font-medium text-amber-800">
                    Legacy Snapshot (Read-Only)
                </span>
            @endif
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @if ($editableChecklist)
                <button
                    type="button"
                    x-show="missingServiceDocuments().length > 0"
                    x-cloak
                    @click="restoreMissingServiceDefaults()"
                    class="rounded border border-emerald-300 bg-emerald-50 px-2 py-1 text-[11px] font-medium text-emerald-900 hover:bg-emerald-100"
                >
                    + Restore Missing Service Defaults (<span x-text="missingServiceDocuments().length"></span>)
                </button>
                <x-ui.button type="button" size="sm" variant="secondary" @click="addCustomChecklistItem()">
                    + Add Custom Document
                </x-ui.button>
            @endif

            <a
                x-show="manageSelectedServiceUrl() !== ''"
                x-cloak
                :href="manageSelectedServiceUrl()"
                target="_blank"
                class="text-xs font-medium text-forest-800 hover:underline"
            >
                Manage Service Documents &rarr;
            </a>
        </div>
    </div>

    <div class="grid gap-2.5 sm:grid-cols-3">
        <div>
            <label for="doc-list-label" class="mb-0.5 block text-[11px] font-medium text-ink">Annexure Badge Label</label>
            <input id="doc-list-label" type="text" name="document_list_label" x-model="docListLabel" placeholder="Leave blank for no badge" class="w-full rounded border border-line px-2.5 py-1.5 text-xs">
        </div>
        <div>
            <label for="doc-list-title" class="mb-0.5 block text-[11px] font-medium text-ink">Checklist Heading</label>
            <input id="doc-list-title" type="text" name="document_list_title" x-model="docListTitle" class="w-full rounded border border-line px-2.5 py-1.5 text-xs font-medium">
        </div>
        <div>
            <label for="doc-list-note" class="mb-0.5 block text-[11px] font-medium text-ink">Closing Note (Optional)</label>
            <textarea id="doc-list-note" name="document_list_note" x-model="docListNote" rows="1" placeholder="Printed below checklist..." class="w-full rounded border border-line px-2.5 py-1.5 text-xs min-h-[30px] resize-y"></textarea>
        </div>
    </div>

    @if ($editableChecklist)
        <input type="hidden" name="document_items_submitted" value="1">

        <div x-show="documentItems.length === 0" x-cloak class="rounded border border-dashed border-line p-3 text-center text-xs text-muted space-y-1.5">
            <p class="font-medium text-ink">No documents in this enquiry checklist yet.</p>
            <div class="flex flex-wrap items-center justify-center gap-2">
                <button
                    type="button"
                    x-show="missingServiceDocuments().length > 0"
                    @click="restoreMissingServiceDefaults()"
                    class="rounded border border-emerald-300 bg-emerald-50 px-2.5 py-1 text-xs font-medium text-emerald-900 hover:bg-emerald-100"
                >
                    + Populate Service Defaults (<span x-text="missingServiceDocuments().length"></span>)
                </button>
                <button
                    type="button"
                    @click="addCustomChecklistItem()"
                    class="rounded border border-line bg-white px-2.5 py-1 text-xs font-medium text-ink hover:bg-canvas"
                >
                    + Add Custom Document
                </button>
            </div>
        </div>

        <div x-show="documentItems.length > 0" class="overflow-x-auto rounded border border-line">
            <table class="w-full text-left text-xs">
                <thead class="bg-canvas text-[10px] uppercase tracking-wide text-muted border-b border-line">
                    <tr>
                        <th class="px-2.5 py-1.5 w-9">#</th>
                        <th class="px-2 py-1.5">Document Title, Instructions &amp; Type</th>
                        <th class="px-2.5 py-1.5 text-right w-32">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line bg-white">
                    <template x-for="(doc, i) in documentItems" :key="doc._uid">
                        <tr class="hover:bg-forest-50/20">
                            <td class="px-2.5 py-2 align-top font-mono text-xs leading-7 font-medium tabular-nums text-muted" x-text="(i + 1) + '.'"></td>
                            <td class="px-2 py-1.5 align-top space-y-1">
                                <input type="hidden" :name="'document_items['+i+'][item_uid]'" :value="doc.item_uid || ''">
                                <input type="hidden" :name="'document_items['+i+'][source_type]'" :value="doc.source_type || 'custom'">
                                <template x-if="doc.source_type === 'service_document' && doc.service_document_id">
                                    <input type="hidden" :name="'document_items['+i+'][service_document_id]'" :value="doc.service_document_id">
                                </template>
                                <input type="hidden" :name="'document_items['+i+'][is_required]'" :value="doc.is_required === false ? '0' : '1'">

                                <div class="grid gap-1.5 md:grid-cols-12 items-start">
                                    <div class="md:col-span-5">
                                        <label class="sr-only">Document Title</label>
                                        <input
                                            type="text"
                                            :name="'document_items['+i+'][title]'"
                                            x-model="doc.title"
                                            required
                                            placeholder="Document title *"
                                            class="w-full rounded border border-line bg-white px-2 py-1 text-xs font-medium text-ink leading-5 focus:border-forest-700 focus:outline-none focus:ring-1 focus:ring-forest-700/20"
                                        >
                                    </div>

                                    <div class="md:col-span-5">
                                        <label class="sr-only">Instructions or Description</label>
                                        <textarea
                                            :name="'document_items['+i+'][note]'"
                                            x-model="doc.note"
                                            rows="1"
                                            placeholder="Instructions / description (optional)"
                                            class="w-full rounded border border-line bg-white px-2 py-1 text-xs text-ink leading-5 min-h-[30px] resize-y focus:border-forest-700 focus:outline-none focus:ring-1 focus:ring-forest-700/20"
                                        ></textarea>
                                    </div>

                                    <div class="md:col-span-2 flex flex-wrap items-center justify-between md:justify-end gap-1.5 pt-1">
                                        <span
                                            x-show="doc.source_type === 'service_document'"
                                            :title="doc.document_code ? ('Service Default · ' + doc.document_code) : 'Service Default'"
                                            class="rounded bg-emerald-50 border border-emerald-200 px-1.5 py-0.5 text-[10px] font-semibold text-emerald-800 whitespace-nowrap"
                                            x-text="doc.document_code || 'Service'"
                                        ></span>
                                        <span
                                            x-show="isChecklistItemCustomized(doc)"
                                            class="rounded bg-amber-50 border border-amber-200 px-1.5 py-0.5 text-[10px] font-semibold text-amber-800"
                                        >
                                            Edited
                                        </span>
                                        <span
                                            x-show="doc.source_type === 'custom'"
                                            class="rounded bg-blue-50 border border-blue-200 px-1.5 py-0.5 text-[10px] font-semibold text-blue-800"
                                        >
                                            Custom
                                        </span>
                                        <span
                                            x-show="doc.source_type === 'legacy'"
                                            class="rounded bg-amber-50 border border-amber-200 px-1.5 py-0.5 text-[10px] font-semibold text-amber-800"
                                        >
                                            Legacy
                                        </span>
                                        <label class="inline-flex items-center gap-1 text-[11px] text-muted cursor-pointer" title="Required document">
                                            <input type="checkbox" x-model="doc.is_required" class="rounded border-line text-forest-700">
                                            <span>Req</span>
                                        </label>
                                    </div>
                                </div>

                                <div x-show="isChecklistItemCustomized(doc)" class="flex flex-wrap items-center justify-between gap-2 rounded bg-canvas/70 border border-line/70 px-2 py-0.5 text-[11px] text-muted">
                                    <span class="truncate">
                                        Default: <strong class="text-ink" x-text="doc.original_title"></strong>
                                        <template x-if="doc.original_note">
                                            <span> · <span x-text="doc.original_note"></span></span>
                                        </template>
                                    </span>
                                    <button
                                        type="button"
                                        @click="restoreChecklistItemDefault(i)"
                                        class="font-semibold text-forest-800 hover:underline shrink-0"
                                    >
                                        Restore Default
                                    </button>
                                </div>
                            </td>
                            <td class="px-2.5 py-1.5 align-top text-right whitespace-nowrap">
                                <div class="inline-flex items-center gap-1 pt-0.5">
                                    <button
                                        type="button"
                                        @click="moveChecklistItem(i, -1)"
                                        :disabled="i === 0"
                                        class="rounded border border-line px-1.5 py-1 text-[11px] font-medium text-ink hover:bg-canvas disabled:opacity-40"
                                        title="Move up"
                                    >
                                        &uarr;
                                    </button>
                                    <button
                                        type="button"
                                        @click="moveChecklistItem(i, 1)"
                                        :disabled="i === documentItems.length - 1"
                                        class="rounded border border-line px-1.5 py-1 text-[11px] font-medium text-ink hover:bg-canvas disabled:opacity-40"
                                        title="Move down"
                                    >
                                        &darr;
                                    </button>
                                    <button
                                        type="button"
                                        @click="removeChecklistItem(i)"
                                        class="rounded border border-red-200 bg-red-50 px-2 py-1 text-[11px] font-medium text-red-700 hover:bg-red-100"
                                        title="Remove document"
                                    >
                                        Remove
                                    </button>
                                </div>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
    @else
        {{-- Master Template Builder: read-only dynamic view of Service Documents + legacy compatibility --}}
        <template x-if="checklistSource() === 'legacy'">
            <div class="hidden">
                <template x-for="(doc, i) in legacyDocItems" :key="doc._uid">
                    <span>
                        <input type="hidden" :name="'document_items['+i+'][title]'" :value="doc.title">
                        <input type="hidden" :name="'document_items['+i+'][note]'" :value="doc.note">
                    </span>
                </template>
            </div>
        </template>

        <div x-show="checklistSource() === 'legacy'" x-cloak class="rounded border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">
            No Service Documents are linked to this service yet. Existing legacy checklist items are preserved below in read-only mode; link documents in the Service configuration to switch to dynamic checklists.
        </div>

        <div x-show="displayedChecklistItems().length === 0" class="rounded border border-dashed border-line p-4 text-center text-xs text-muted space-y-1">
            <p class="font-medium text-ink">No Service Documents configured for this Requested Service.</p>
            <p>Document titles and instructions are pulled automatically from the Service Documents configuration. Configure required documents on the Service to populate this checklist.</p>
        </div>

        <div x-show="displayedChecklistItems().length > 0" class="overflow-x-auto rounded border border-line">
            <table class="w-full text-left text-xs">
                <thead class="bg-canvas text-[11px] uppercase tracking-wide text-muted border-b border-line">
                    <tr>
                        <th class="px-3 py-2 w-12">#</th>
                        <th class="px-3 py-2">Document Title &amp; Instructions (Read-Only from Service)</th>
                        <th class="px-3 py-2 text-right w-32">Requirement</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line bg-white">
                    <template x-for="(doc, i) in displayedChecklistItems()" :key="doc._uid || ('svc-doc-' + (doc.service_document_id || i))">
                        <tr class="hover:bg-forest-50/30">
                            <td class="px-3 py-2.5 align-top font-mono text-sm leading-5 font-medium tabular-nums text-muted" x-text="(i + 1) + '.'"></td>
                            <td class="px-3 py-2.5 align-top">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="font-medium text-sm leading-5 text-ink" x-text="doc.title"></span>
                                    <span x-show="doc.document_code" class="rounded bg-canvas border border-line px-1.5 py-0.5 font-mono text-[10px] text-muted" x-text="doc.document_code"></span>
                                </div>
                                <div x-show="doc.note" class="mt-0.5 text-xs text-muted whitespace-pre-line" x-text="doc.note"></div>
                            </td>
                            <td class="px-3 py-2.5 align-top text-right whitespace-nowrap">
                                <span
                                    class="inline-block rounded px-2 py-0.5 text-[10px] font-semibold border"
                                    :class="doc.is_required === false ? 'bg-stone-100 text-stone-700 border-stone-200' : 'bg-forest-50 text-forest-900 border-forest-200'"
                                    x-text="doc.is_required === false ? 'Optional' : 'Required'"
                                ></span>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
    @endif
</x-ui.card>
