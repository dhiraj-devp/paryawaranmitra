@php
    $isEnquiryMode = $isEnquiryMode ?? false;
    $annexuresTitle = $annexuresTitle ?? __('ui.client_info_templates.steps.sections');
@endphp

<x-ui.card class="p-4 space-y-3">
    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line pb-2.5">
        <div>
            <h2 class="text-sm font-semibold text-ink">{{ $annexuresTitle }}</h2>
            <p class="text-xs text-muted">Add unlimited flexible Annexures with custom labels, headings, subtitles, and any combination of text, notes, lists, tables, or optional fee blocks.</p>
        </div>
        <x-ui.button type="button" size="sm" variant="secondary" @click="addSection({{ $isEnquiryMode ? 'true' : 'false' }})">+ {{ __('ui.client_info_templates.add_section') }}</x-ui.button>
    </div>

    <div x-show="sections.length === 0" class="rounded border border-dashed border-line p-5 text-center text-xs text-muted">
        No Annexures added yet. Click "+ {{ __('ui.client_info_templates.add_section') }}" to create one.
    </div>

    <div class="space-y-3">
        <template x-for="(sec, i) in sections" :key="sec._uid">
            <div class="rounded-md border border-line bg-white">
                {{-- Always keep submitted inputs mounted regardless of expand state or active step --}}
                <input type="hidden" :name="'sections['+i+'][section_key]'" :value="sec.section_key">
                <input type="hidden" :name="'sections['+i+'][annexure_label]'" :value="sec.annexure_label">
                <input type="hidden" :name="'sections['+i+'][section_type]'" :value="sec.section_type">
                <input type="hidden" :name="'sections['+i+'][heading]'" :value="sec.heading">
                <input type="hidden" :name="'sections['+i+'][subheading]'" :value="sec.subheading">
                <input type="hidden" :name="'sections['+i+'][is_optional]'" :value="sec.is_optional ? '1' : '0'">
                <input type="hidden" :name="'sections['+i+'][is_visible]'" :value="sec.is_visible ? '1' : '0'">
                <input type="hidden" :name="'sections['+i+'][is_custom]'" :value="sec.is_custom ? '1' : '0'">
                <input type="hidden" :name="'sections['+i+'][display_order]'" :value="sec.display_order">

                <template x-for="(blk, b) in (sec.blocks || [])" :key="blk._uid">
                    <div class="hidden">
                        <input type="hidden" :name="'sections['+i+'][blocks]['+b+'][type]'" :value="blk.type">
                        <input type="hidden" :name="'sections['+i+'][blocks]['+b+'][level]'" :value="blk.level || 'subheading'">
                        <input type="hidden" :name="'sections['+i+'][blocks]['+b+'][format]'" :value="blk.format || 'rows'">
                        <input type="hidden" :name="'sections['+i+'][blocks]['+b+'][title]'" :value="blk.title || ''">
                        <input type="hidden" :name="'sections['+i+'][blocks]['+b+'][subtitle]'" :value="blk.subtitle || ''">
                        <input type="hidden" :name="'sections['+i+'][blocks]['+b+'][text]'" :value="blk.text || ''">
                        <input type="hidden" :name="'sections['+i+'][blocks]['+b+'][note]'" :value="blk.note || ''">

                        <template x-for="(it, ii) in (blk.items || [])" :key="it._uid">
                            <input type="hidden" :name="'sections['+i+'][blocks]['+b+'][items]['+ii+']'" :value="it.text">
                        </template>

                        <template x-for="(col, ci) in (blk.columns || [])" :key="col._uid">
                            <input type="hidden" :name="'sections['+i+'][blocks]['+b+'][columns]['+ci+']'" :value="col.text">
                        </template>

                        <template x-for="(row, ri) in (blk.rows || [])" :key="row._uid">
                            <template x-for="(cell, ci) in (row.cells || [])" :key="row._uid + '-c-' + ci">
                                <input type="hidden" :name="'sections['+i+'][blocks]['+b+'][rows]['+ri+']['+ci+']'" :value="cell">
                            </template>
                        </template>

                        <template x-for="(fr, fi) in (blk.fee_rows || [])" :key="fr._uid">
                            <span>
                                <input type="hidden" :name="'sections['+i+'][blocks]['+b+'][fee_rows]['+fi+'][label]'" :value="fr.label">
                                <input type="hidden" :name="'sections['+i+'][blocks]['+b+'][fee_rows]['+fi+'][amount]'" :value="fr.amount">
                                <input type="hidden" :name="'sections['+i+'][blocks]['+b+'][fee_rows]['+fi+'][note]'" :value="fr.note">
                            </span>
                        </template>
                    </div>
                </template>

                {{-- Collapsible Annexure Header --}}
                <div class="flex flex-wrap items-center justify-between gap-2 px-3.5 py-2.5 hover:bg-canvas/40">
                    <div class="min-w-0 flex-1 cursor-pointer" @click="expandedSectionIndex = expandedSectionIndex === i ? null : i">
                        <div class="flex flex-wrap items-center gap-1.5">
                            <span class="font-mono text-xs text-muted" x-text="'#' + (i + 1)"></span>
                            <span x-show="sec.annexure_label" class="rounded bg-forest-100 px-1.5 py-0.5 text-[10px] font-semibold text-forest-900" x-text="sec.annexure_label"></span>
                            <span class="text-sm font-semibold text-ink" x-text="sec.heading || '(Untitled Annexure)'"></span>
                            <span class="rounded bg-stone-100 px-1.5 py-0.5 text-[10px] text-stone-700" x-text="(sec.blocks || []).length + ' blocks'"></span>
                            <span x-show="sec.is_optional" class="rounded bg-amber-50 px-1.5 py-0.5 text-[10px] text-amber-800 border border-amber-200">Optional</span>
                            @if ($isEnquiryMode)
                                <span x-show="sec.is_custom" class="rounded bg-sky-50 px-1.5 py-0.5 text-[10px] text-sky-800 border border-sky-200">Enquiry Custom</span>
                            @endif
                            <span class="rounded px-1.5 py-0.5 text-[10px]" :class="sec.is_visible ? 'bg-emerald-50 text-emerald-700' : 'bg-red-50 text-red-700'" x-text="sec.is_visible ? 'Visible' : 'Hidden'"></span>
                        </div>
                        <p class="mt-0.5 text-xs text-muted truncate" x-text="sectionPreview(sec)"></p>
                    </div>

                    <div class="flex items-center gap-1 text-xs shrink-0">
                        <button type="button" @click="toggleSectionVisible(i)" class="rounded border border-line px-2 py-1 text-[11px] hover:bg-canvas" x-text="sec.is_visible ? 'Hide' : 'Show'"></button>
                        <button type="button" @click="moveSection(i, -1)" :disabled="i === 0" class="rounded border border-line px-1.5 py-1 hover:bg-canvas disabled:opacity-40" title="Move up">&uarr;</button>
                        <button type="button" @click="moveSection(i, 1)" :disabled="i === sections.length - 1" class="rounded border border-line px-1.5 py-1 hover:bg-canvas disabled:opacity-40" title="Move down">&darr;</button>
                        <button type="button" @click="expandedSectionIndex = expandedSectionIndex === i ? null : i" class="rounded border border-line px-2 py-1 font-medium text-forest-800 hover:bg-forest-50" x-text="expandedSectionIndex === i ? 'Collapse' : 'Edit'"></button>
                        <button type="button" @click="removeSection(i)" class="rounded border border-red-200 px-2 py-1 font-medium text-red-700 hover:bg-red-50">Remove</button>
                    </div>
                </div>

                {{-- Expanded Flexible Annexure Editor --}}
                <div x-show="expandedSectionIndex === i" x-cloak class="border-t border-line bg-canvas/30 p-3.5 space-y-3.5 text-xs">
                    <div class="grid gap-3 sm:grid-cols-4">
                        <div>
                            <label class="block text-[11px] font-medium text-ink mb-1">Annexure Label (Optional)</label>
                            <input type="text" x-model="sec.annexure_label" placeholder="Blank for no label" class="w-full rounded border border-line bg-white px-2.5 py-1.5">
                        </div>
                        <div class="sm:col-span-2">
                            <label class="block text-[11px] font-medium text-ink mb-1">Annexure Heading *</label>
                            <input type="text" x-model="sec.heading" placeholder="e.g. Fee Details / Special Conditions" class="w-full rounded border border-line bg-white px-2.5 py-1.5 font-semibold">
                        </div>
                        <div>
                            <label class="block text-[11px] font-medium text-ink mb-1">Subtitle (Optional)</label>
                            <input type="text" x-model="sec.subheading" placeholder="Optional subtitle" class="w-full rounded border border-line bg-white px-2.5 py-1.5">
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center gap-4">
                        <label class="inline-flex items-center gap-1.5 cursor-pointer"><input type="checkbox" x-model="sec.is_visible" class="rounded border-line text-forest-700"> Visible in generated PDF</label>
                        <label class="inline-flex items-center gap-1.5 cursor-pointer"><input type="checkbox" x-model="sec.is_optional" class="rounded border-line text-forest-700"> Optional section</label>
                        @if ($isEnquiryMode)
                            <label class="inline-flex items-center gap-1.5 cursor-pointer"><input type="checkbox" x-model="sec.is_custom" class="rounded border-line text-forest-700"> Enquiry custom note (keep when reapplying template)</label>
                        @endif
                    </div>

                    {{-- Content Blocks List --}}
                    <div class="space-y-2.5">
                        <div x-show="(sec.blocks || []).length === 0" class="rounded border border-dashed border-line bg-white p-3 text-center text-muted">
                            No content blocks inside this Annexure yet. Use "Add Content" below to add text, notes, lists, tables, or fee details.
                        </div>

                        <template x-for="(blk, b) in (sec.blocks || [])" :key="blk._uid">
                            <div class="rounded border border-line bg-white p-3 space-y-2.5">
                                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line/70 pb-2">
                                    <div class="flex items-center gap-2">
                                        <span class="font-mono text-[11px] text-muted" x-text="'#' + (b + 1)"></span>
                                        <span class="rounded bg-forest-50 border border-forest-200 px-2 py-0.5 text-[11px] font-semibold text-forest-900" x-text="blockTypeLabel(blk.type)"></span>
                                    </div>
                                    <div class="flex items-center gap-1">
                                        <button type="button" @click="moveBlock(i, b, -1)" :disabled="b === 0" class="rounded border border-line px-1.5 py-0.5 hover:bg-canvas disabled:opacity-40" title="Move block up">&uarr;</button>
                                        <button type="button" @click="moveBlock(i, b, 1)" :disabled="b === sec.blocks.length - 1" class="rounded border border-line px-1.5 py-0.5 hover:bg-canvas disabled:opacity-40" title="Move block down">&darr;</button>
                                        <button type="button" @click="removeBlock(i, b)" class="rounded border border-red-200 px-2 py-0.5 text-red-700 hover:bg-red-50">Remove</button>
                                    </div>
                                </div>

                                {{-- Heading / Subheading Block --}}
                                <template x-if="blk.type === 'heading'">
                                    <div class="grid gap-2 sm:grid-cols-[9rem_minmax(0,1fr)]">
                                        <select x-model="blk.level" class="rounded border border-line bg-white px-2 py-1.5">
                                            <option value="heading">Heading</option>
                                            <option value="subheading">Subheading</option>
                                        </select>
                                        <input type="text" x-model="blk.text" placeholder="Enter heading or subheading text..." class="w-full rounded border border-line px-2.5 py-1.5 font-semibold">
                                    </div>
                                </template>

                                {{-- Paragraph / Text Block --}}
                                <template x-if="blk.type === 'paragraph'">
                                    <textarea x-model="blk.text" rows="3" placeholder="Enter paragraph or descriptive text..." class="w-full rounded border border-line px-2.5 py-1.5"></textarea>
                                </template>

                                {{-- Notes Callout Block --}}
                                <template x-if="blk.type === 'notes'">
                                    <div class="space-y-2">
                                        <input type="text" x-model="blk.title" placeholder="Note heading (optional, e.g. Important Note)" class="w-full rounded border border-line px-2.5 py-1.5 font-medium">
                                        <textarea x-model="blk.text" rows="3" placeholder="Enter note content..." class="w-full rounded border border-line bg-amber-50/30 px-2.5 py-1.5"></textarea>
                                    </div>
                                </template>

                                {{-- Bullet List or Numbered List Block --}}
                                <template x-if="blk.type === 'bullet_list' || blk.type === 'numbered_list'">
                                    <div class="space-y-2">
                                        <template x-for="(it, ii) in (blk.items || [])" :key="it._uid">
                                            <div class="flex items-start gap-2">
                                                <span class="mt-2 font-mono text-muted w-6 shrink-0" x-text="blk.type === 'numbered_list' ? (ii + 1) + ')' : '•'"></span>
                                                <textarea x-model="it.text" rows="2" placeholder="Enter list item..." class="flex-1 rounded border border-line px-2.5 py-1.5"></textarea>
                                                <div class="flex gap-1 shrink-0">
                                                    <button type="button" @click="moveBlockItem(i, b, ii, -1)" :disabled="ii === 0" class="rounded border border-line px-1.5 py-1 disabled:opacity-40">&uarr;</button>
                                                    <button type="button" @click="moveBlockItem(i, b, ii, 1)" :disabled="ii === blk.items.length - 1" class="rounded border border-line px-1.5 py-1 disabled:opacity-40">&darr;</button>
                                                    <button type="button" @click="removeBlockItem(i, b, ii)" class="rounded border border-red-200 px-2 py-1 text-red-700 hover:bg-red-50">Remove</button>
                                                </div>
                                            </div>
                                        </template>
                                        <button type="button" @click="addBlockItem(i, b)" class="font-medium text-forest-800 hover:underline">+ Add List Item</button>
                                    </div>
                                </template>

                                {{-- Custom Table Block --}}
                                <template x-if="blk.type === 'table'">
                                    <div class="space-y-2">
                                        <div class="flex flex-wrap items-center justify-between gap-2">
                                            <input type="text" x-model="blk.title" placeholder="Table title (optional)" class="w-full sm:w-72 rounded border border-line px-2.5 py-1.5 font-medium">
                                            <div class="flex gap-2">
                                                <button type="button" @click="addTableColumn(i, b)" class="rounded border border-line px-2 py-1 font-medium text-forest-800 hover:bg-forest-50">+ Column</button>
                                                <button type="button" @click="addTableRow(i, b)" class="rounded border border-line px-2 py-1 font-medium text-forest-800 hover:bg-forest-50">+ Row</button>
                                            </div>
                                        </div>
                                        <div class="overflow-x-auto rounded border border-line">
                                            <table class="w-full text-left text-xs">
                                                <thead class="bg-canvas border-b border-line">
                                                    <tr>
                                                        <template x-for="(col, ci) in (blk.columns || [])" :key="col._uid">
                                                            <th class="p-1.5">
                                                                <div class="flex items-center gap-1">
                                                                    <input type="text" x-model="col.text" class="w-full rounded border border-line bg-white px-2 py-1 font-semibold" placeholder="Column name">
                                                                    <button type="button" @click="removeTableColumn(i, b, ci)" x-show="(blk.columns || []).length > 1" class="text-red-700 px-1 hover:underline" title="Delete column">&times;</button>
                                                                </div>
                                                            </th>
                                                        </template>
                                                        <th class="w-16 p-1.5 text-right">Row</th>
                                                    </tr>
                                                </thead>
                                                <tbody class="divide-y divide-line">
                                                    <template x-for="(row, ri) in (blk.rows || [])" :key="row._uid">
                                                        <tr>
                                                            <template x-for="(col, ci) in (blk.columns || [])" :key="row._uid + '-cell-' + ci">
                                                                <td class="p-1.5">
                                                                    <input type="text" x-model="row.cells[ci]" class="w-full rounded border border-line px-2 py-1" placeholder="Value">
                                                                </td>
                                                            </template>
                                                            <td class="p-1.5 text-right">
                                                                <button type="button" @click="removeTableRow(i, b, ri)" class="text-red-700 hover:underline">Remove</button>
                                                            </td>
                                                        </tr>
                                                    </template>
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                </template>

                                {{-- Flexible Fee Structure Block --}}
                                <template x-if="blk.type === 'fee_structure'">
                                    <div class="space-y-2.5 rounded border border-forest-200 bg-forest-50/20 p-2.5">
                                        <div class="grid gap-2 sm:grid-cols-3">
                                            <div>
                                                <label class="block text-[11px] font-medium text-ink mb-1">Display Format</label>
                                                <select x-model="blk.format" @change="ensureFeeFormatReady(blk)" class="w-full rounded border border-line bg-white px-2 py-1.5 font-medium">
                                                    <option value="rows">Structured Fee Rows (Label &amp; Amount)</option>
                                                    <option value="table">Custom Columns &amp; Rows Table</option>
                                                    <option value="text">Simple Text / Paragraph</option>
                                                </select>
                                            </div>
                                            <div>
                                                <label class="block text-[11px] font-medium text-ink mb-1">Fee Block Heading (Optional)</label>
                                                <input type="text" x-model="blk.title" placeholder="e.g. Consultancy &amp; Govt Fees" class="w-full rounded border border-line bg-white px-2.5 py-1.5">
                                            </div>
                                            <div>
                                                <label class="block text-[11px] font-medium text-ink mb-1">Subtitle (Optional)</label>
                                                <input type="text" x-model="blk.subtitle" placeholder="e.g. 1 Term / Custom Terms" class="w-full rounded border border-line bg-white px-2.5 py-1.5">
                                            </div>
                                        </div>

                                        <template x-if="blk.format === 'text'">
                                            <textarea x-model="blk.text" rows="3" placeholder="Enter any fee summary or instructions in plain text..." class="w-full rounded border border-line bg-white px-2.5 py-1.5"></textarea>
                                        </template>

                                        <template x-if="blk.format === 'table'">
                                            <div class="space-y-2">
                                                <div class="flex justify-end gap-2">
                                                    <button type="button" @click="addTableColumn(i, b)" class="rounded border border-line bg-white px-2 py-1 font-medium text-forest-800 hover:bg-forest-50">+ Column</button>
                                                    <button type="button" @click="addTableRow(i, b)" class="rounded border border-line bg-white px-2 py-1 font-medium text-forest-800 hover:bg-forest-50">+ Row</button>
                                                </div>
                                                <div class="overflow-x-auto rounded border border-line bg-white">
                                                    <table class="w-full text-left text-xs">
                                                        <thead class="bg-canvas border-b border-line">
                                                            <tr>
                                                                <template x-for="(col, ci) in (blk.columns || [])" :key="col._uid">
                                                                    <th class="p-1.5">
                                                                        <div class="flex items-center gap-1">
                                                                            <input type="text" x-model="col.text" class="w-full rounded border border-line bg-white px-2 py-1 font-semibold">
                                                                            <button type="button" @click="removeTableColumn(i, b, ci)" x-show="(blk.columns || []).length > 1" class="text-red-700 px-1">&times;</button>
                                                                        </div>
                                                                    </th>
                                                                </template>
                                                                <th class="w-16 p-1.5 text-right">Row</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody class="divide-y divide-line">
                                                            <template x-for="(row, ri) in (blk.rows || [])" :key="row._uid">
                                                                <tr>
                                                                    <template x-for="(col, ci) in (blk.columns || [])" :key="row._uid + '-fcell-' + ci">
                                                                        <td class="p-1.5">
                                                                            <input type="text" x-model="row.cells[ci]" class="w-full rounded border border-line px-2 py-1">
                                                                        </td>
                                                                    </template>
                                                                    <td class="p-1.5 text-right">
                                                                        <button type="button" @click="removeTableRow(i, b, ri)" class="text-red-700 hover:underline">Remove</button>
                                                                    </td>
                                                                </tr>
                                                            </template>
                                                        </tbody>
                                                    </table>
                                                </div>
                                            </div>
                                        </template>

                                        <template x-if="blk.format === 'rows'">
                                            <div class="space-y-2">
                                                <template x-for="(fr, fi) in (blk.fee_rows || [])" :key="fr._uid">
                                                    <div class="grid gap-2 sm:grid-cols-[minmax(0,1.4fr)_9rem_minmax(0,1fr)_auto] items-center">
                                                        <input type="text" x-model="fr.label" placeholder="Fee label (e.g. Consultancy Fee)" class="rounded border border-line bg-white px-2.5 py-1.5">
                                                        <input type="text" x-model="fr.amount" placeholder="Amount (e.g. ₹15,000)" class="rounded border border-line bg-white px-2.5 py-1.5 font-semibold">
                                                        <input type="text" x-model="fr.note" placeholder="Optional details / terms" class="rounded border border-line bg-white px-2.5 py-1.5">
                                                        <button type="button" @click="removeFeeRow(i, b, fi)" class="text-red-700 hover:underline px-1.5">Remove</button>
                                                    </div>
                                                </template>
                                                <button type="button" @click="addFeeRow(i, b)" class="font-medium text-forest-800 hover:underline">+ Add Fee Row</button>
                                            </div>
                                        </template>

                                        <div>
                                            <label class="block text-[11px] font-medium text-ink mb-1">Fee Note (Optional)</label>
                                            <textarea x-model="blk.note" rows="2" placeholder="Optional fee remarks or payment conditions..." class="w-full rounded border border-line bg-white px-2.5 py-1.5"></textarea>
                                        </div>
                                    </div>
                                </template>
                            </div>
                        </template>
                    </div>

                    {{-- Add Content Block Action Bar --}}
                    <div class="rounded border border-dashed border-forest-300 bg-white p-2.5">
                        <div class="flex flex-wrap items-center gap-1.5">
                            <span class="font-semibold text-forest-900 mr-1">+ {{ __('ui.client_info_templates.add_content') }}:</span>
                            <button type="button" @click="addBlock(i, 'paragraph')" class="rounded border border-line bg-canvas px-2 py-1 hover:bg-forest-50 hover:border-forest-400">Paragraph / Text</button>
                            <button type="button" @click="addBlock(i, 'notes')" class="rounded border border-line bg-canvas px-2 py-1 hover:bg-forest-50 hover:border-forest-400">Notes</button>
                            <button type="button" @click="addBlock(i, 'bullet_list')" class="rounded border border-line bg-canvas px-2 py-1 hover:bg-forest-50 hover:border-forest-400">Bullet List</button>
                            <button type="button" @click="addBlock(i, 'numbered_list')" class="rounded border border-line bg-canvas px-2 py-1 hover:bg-forest-50 hover:border-forest-400">Numbered List</button>
                            <button type="button" @click="addBlock(i, 'table')" class="rounded border border-line bg-canvas px-2 py-1 hover:bg-forest-50 hover:border-forest-400">Table</button>
                            <button type="button" @click="addBlock(i, 'fee_structure')" class="rounded border border-forest-300 bg-forest-50 px-2 py-1 font-medium text-forest-900 hover:bg-forest-100">Fee Structure</button>
                            <button type="button" @click="addBlock(i, 'heading')" class="rounded border border-line bg-canvas px-2 py-1 hover:bg-forest-50 hover:border-forest-400">Heading / Subheading</button>
                        </div>
                    </div>
                </div>
            </div>
        </template>
    </div>
</x-ui.card>
