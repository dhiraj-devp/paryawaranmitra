@once
<script>
    window.createClientInfoContentState = function (cfg) {
        return {
            uidSeq: 3000,
            dirty: !!cfg.dirty,
            submitting: false,
            docListLabel: Object.prototype.hasOwnProperty.call(cfg, 'docListLabel') ? (cfg.docListLabel || '') : 'Annexure - A',
            docListTitle: cfg.docListTitle || '*MPCB INDUSTRY DOCUMENT LIST*',
            docListNote: cfg.docListNote || '',
            editableChecklist: !!cfg.editableChecklist,
            documentItems: cfg.documentItems || [],
            serviceDocumentsMap: cfg.serviceDocumentsMap || null,
            fixedServiceDocuments: cfg.serviceDocuments || null,
            legacyDocItems: cfg.legacyDocItems || [],
            initialServiceId: cfg.initialServiceId !== undefined && cfg.initialServiceId !== null ? String(cfg.initialServiceId) : '',
            manageServiceUrlTemplate: cfg.manageServiceUrlTemplate || '',

            sections: cfg.sections || [],
            expandedSectionIndex: (cfg.sections || []).length === 1 ? 0 : null,

            initBeforeUnload() {
                window.addEventListener('beforeunload', (e) => {
                    if (this.dirty && !this.submitting) {
                        e.preventDefault();
                        e.returnValue = '';
                    }
                });
            },
            nextUid(prefix) {
                this.uidSeq += 1;
                return prefix + '-' + this.uidSeq + '-' + Date.now();
            },
            markDirty() {
                this.dirty = true;
            },

            // Dynamic service-based document checklist resolution
            currentChecklistServiceId() {
                if (this.basic && this.basic.service_id !== undefined) {
                    return String(this.basic.service_id || '');
                }
                return this.initialServiceId;
            },
            checklistSource() {
                if (this.serviceDocumentsMap !== null) {
                    const sid = this.currentChecklistServiceId();
                    const svcDocs = sid ? (this.serviceDocumentsMap[sid] || []) : [];
                    if (svcDocs.length > 0) return 'service';
                    if (this.initialServiceId !== '' && sid === this.initialServiceId && this.legacyDocItems.length > 0) {
                        return 'legacy';
                    }
                    return 'empty';
                }
                if (Array.isArray(this.fixedServiceDocuments) && this.fixedServiceDocuments.length > 0) {
                    return 'service';
                }
                if (this.legacyDocItems.length > 0) {
                    return 'legacy';
                }
                return 'empty';
            },
            displayedChecklistItems() {
                const src = this.checklistSource();
                if (src === 'service') {
                    if (this.serviceDocumentsMap !== null) {
                        return this.serviceDocumentsMap[this.currentChecklistServiceId()] || [];
                    }
                    return this.fixedServiceDocuments || [];
                }
                if (src === 'legacy') {
                    return this.legacyDocItems;
                }
                return [];
            },
            manageSelectedServiceUrl() {
                const sid = this.currentChecklistServiceId();
                if (!this.manageServiceUrlTemplate || !sid) return '';
                return this.manageServiceUrlTemplate.replace('__SERVICE_ID__', encodeURIComponent(sid));
            },

            // Enquiry-level editable checklist controls
            isChecklistItemCustomized(doc) {
                if (!doc || doc.source_type !== 'service_document') return false;
                const titleDiff = String(doc.title || '').trim() !== String(doc.original_title || '').trim();
                const noteDiff = String(doc.note || '').trim() !== String(doc.original_note || '').trim();
                return titleDiff || noteDiff;
            },
            serviceChecklistCount() {
                return (this.documentItems || []).filter(d => d.source_type === 'service_document').length;
            },
            customChecklistCount() {
                return (this.documentItems || []).filter(d => d.source_type === 'custom').length;
            },
            missingServiceDocuments() {
                const serviceList = this.fixedServiceDocuments || [];
                if (serviceList.length === 0) return [];
                const presentLinkIds = new Set(
                    (this.documentItems || [])
                        .filter(d => d.source_type === 'service_document' && d.service_document_id)
                        .map(d => Number(d.service_document_id))
                );
                return serviceList.filter(sd => sd.service_document_id && !presentLinkIds.has(Number(sd.service_document_id)));
            },
            addCustomChecklistItem() {
                if (!Array.isArray(this.documentItems)) this.documentItems = [];
                this.documentItems.push({
                    _uid: this.nextUid('cdoc'),
                    item_uid: this.nextUid('custom'),
                    source_type: 'custom',
                    service_document_id: null,
                    master_document_id: null,
                    document_code: '',
                    title: '',
                    note: '',
                    original_title: '',
                    original_note: '',
                    is_required: true
                });
                this.dirty = true;
            },
            removeChecklistItem(idx) {
                this.documentItems.splice(idx, 1);
                this.dirty = true;
            },
            moveChecklistItem(idx, dir) {
                const target = idx + dir;
                if (target < 0 || target >= this.documentItems.length) return;
                const item = this.documentItems.splice(idx, 1)[0];
                this.documentItems.splice(target, 0, item);
                this.dirty = true;
            },
            restoreChecklistItemDefault(idx) {
                const item = this.documentItems[idx];
                if (!item || item.source_type !== 'service_document') return;
                item.title = item.original_title || item.title || '';
                item.note = item.original_note || '';
                this.dirty = true;
            },
            restoreMissingServiceDefaults() {
                const missing = this.missingServiceDocuments();
                if (missing.length === 0) return;
                missing.forEach(sd => {
                    this.documentItems.push({
                        _uid: this.nextUid('sdoc'),
                        item_uid: sd.item_uid || ('svc-' + sd.service_document_id),
                        source_type: 'service_document',
                        service_document_id: sd.service_document_id,
                        master_document_id: sd.master_document_id,
                        document_code: sd.document_code || '',
                        title: sd.title || '',
                        note: sd.note || '',
                        original_title: sd.original_title || sd.title || '',
                        original_note: sd.original_note || sd.note || '',
                        is_required: sd.is_required !== false
                    });
                });
                this.dirty = true;
            },

            // Flexible Annexures & Content Blocks
            addSection(markCustom) {
                const key = this.nextUid('annexure').replace(/-/g, '_');
                this.sections.push({
                    _uid: this.nextUid('sec'),
                    section_key: key,
                    annexure_label: '',
                    section_type: 'flexible_annexure',
                    heading: 'New Annexure',
                    subheading: '',
                    blocks: [],
                    is_optional: !!markCustom,
                    is_custom: !!markCustom,
                    is_visible: true,
                    display_order: this.sections.length + 2
                });
                this.expandedSectionIndex = this.sections.length - 1;
                this.dirty = true;
            },
            toggleSectionVisible(i) {
                this.sections[i].is_visible = !this.sections[i].is_visible;
                this.dirty = true;
            },
            removeSection(i) {
                const heading = this.sections[i] && this.sections[i].heading ? this.sections[i].heading : 'Untitled';
                if (!confirm('Remove annexure "' + heading + '"?')) return;
                this.sections.splice(i, 1);
                if (this.expandedSectionIndex === i) this.expandedSectionIndex = null;
                else if (this.expandedSectionIndex !== null && this.expandedSectionIndex > i) this.expandedSectionIndex--;
                this.syncSectionOrders();
                this.dirty = true;
            },
            moveSection(i, dir) {
                const target = i + dir;
                if (target < 0 || target >= this.sections.length) return;
                const item = this.sections.splice(i, 1)[0];
                this.sections.splice(target, 0, item);
                if (this.expandedSectionIndex === i) this.expandedSectionIndex = target;
                else if (this.expandedSectionIndex === target) this.expandedSectionIndex = i;
                this.syncSectionOrders();
                this.dirty = true;
            },
            syncSectionOrders() {
                this.sections.forEach((s, idx) => { s.display_order = idx + 2; });
            },
            blockTypeLabel(type) {
                return {
                    heading: 'Heading / Subheading',
                    paragraph: 'Paragraph / Text',
                    notes: 'Notes',
                    bullet_list: 'Bullet List',
                    numbered_list: 'Numbered List',
                    table: 'Table',
                    fee_structure: 'Fee Structure'
                }[type] || type;
            },
            addBlock(secIdx, type) {
                const sec = this.sections[secIdx];
                if (!Array.isArray(sec.blocks)) sec.blocks = [];
                const block = {
                    _uid: this.nextUid('blk'),
                    type: type,
                    level: 'subheading',
                    format: 'rows',
                    title: '',
                    subtitle: '',
                    text: '',
                    note: '',
                    items: [],
                    columns: [],
                    rows: [],
                    fee_rows: []
                };
                if (type === 'bullet_list' || type === 'numbered_list') {
                    block.items.push({ _uid: this.nextUid('it'), text: '' });
                } else if (type === 'table') {
                    block.columns = [
                        { _uid: this.nextUid('c'), text: 'Column 1' },
                        { _uid: this.nextUid('c'), text: 'Column 2' }
                    ];
                    block.rows = [
                        { _uid: this.nextUid('r'), cells: ['', ''] }
                    ];
                } else if (type === 'fee_structure') {
                    block.title = 'Fee Structure';
                    block.fee_rows = [
                        { _uid: this.nextUid('fr'), label: '', amount: '', note: '' }
                    ];
                }
                sec.blocks.push(block);
                this.dirty = true;
            },
            removeBlock(secIdx, blkIdx) {
                if (!confirm('Remove this content block?')) return;
                this.sections[secIdx].blocks.splice(blkIdx, 1);
                this.dirty = true;
            },
            moveBlock(secIdx, blkIdx, dir) {
                const list = this.sections[secIdx].blocks;
                const target = blkIdx + dir;
                if (target < 0 || target >= list.length) return;
                const item = list.splice(blkIdx, 1)[0];
                list.splice(target, 0, item);
                this.dirty = true;
            },
            addBlockItem(secIdx, blkIdx) {
                const blk = this.sections[secIdx].blocks[blkIdx];
                if (!Array.isArray(blk.items)) blk.items = [];
                blk.items.push({ _uid: this.nextUid('it'), text: '' });
                this.dirty = true;
            },
            removeBlockItem(secIdx, blkIdx, itemIdx) {
                this.sections[secIdx].blocks[blkIdx].items.splice(itemIdx, 1);
                this.dirty = true;
            },
            moveBlockItem(secIdx, blkIdx, itemIdx, dir) {
                const list = this.sections[secIdx].blocks[blkIdx].items;
                const target = itemIdx + dir;
                if (target < 0 || target >= list.length) return;
                const item = list.splice(itemIdx, 1)[0];
                list.splice(target, 0, item);
                this.dirty = true;
            },
            addTableColumn(secIdx, blkIdx) {
                const blk = this.sections[secIdx].blocks[blkIdx];
                if (!Array.isArray(blk.columns)) blk.columns = [];
                blk.columns.push({ _uid: this.nextUid('c'), text: 'Column ' + (blk.columns.length + 1) });
                (blk.rows || []).forEach(r => r.cells.push(''));
                this.dirty = true;
            },
            removeTableColumn(secIdx, blkIdx, colIdx) {
                const blk = this.sections[secIdx].blocks[blkIdx];
                if ((blk.columns || []).length <= 1) return;
                blk.columns.splice(colIdx, 1);
                (blk.rows || []).forEach(r => r.cells.splice(colIdx, 1));
                this.dirty = true;
            },
            addTableRow(secIdx, blkIdx) {
                const blk = this.sections[secIdx].blocks[blkIdx];
                if (!Array.isArray(blk.columns) || blk.columns.length === 0) {
                    blk.columns = [{ _uid: this.nextUid('c'), text: 'Column 1' }];
                }
                if (!Array.isArray(blk.rows)) blk.rows = [];
                blk.rows.push({ _uid: this.nextUid('r'), cells: blk.columns.map(() => '') });
                this.dirty = true;
            },
            removeTableRow(secIdx, blkIdx, rowIdx) {
                this.sections[secIdx].blocks[blkIdx].rows.splice(rowIdx, 1);
                this.dirty = true;
            },
            ensureFeeFormatReady(blk) {
                if (blk.format === 'table' && (!Array.isArray(blk.columns) || blk.columns.length === 0)) {
                    blk.columns = [
                        { _uid: this.nextUid('c'), text: 'Particulars' },
                        { _uid: this.nextUid('c'), text: 'Amount' }
                    ];
                    blk.rows = [{ _uid: this.nextUid('r'), cells: ['', ''] }];
                } else if (blk.format === 'rows' && (!Array.isArray(blk.fee_rows) || blk.fee_rows.length === 0)) {
                    blk.fee_rows = [{ _uid: this.nextUid('fr'), label: '', amount: '', note: '' }];
                }
                this.dirty = true;
            },
            addFeeRow(secIdx, blkIdx) {
                const blk = this.sections[secIdx].blocks[blkIdx];
                if (!Array.isArray(blk.fee_rows)) blk.fee_rows = [];
                blk.fee_rows.push({ _uid: this.nextUid('fr'), label: '', amount: '', note: '' });
                this.dirty = true;
            },
            removeFeeRow(secIdx, blkIdx, rowIdx) {
                this.sections[secIdx].blocks[blkIdx].fee_rows.splice(rowIdx, 1);
                this.dirty = true;
            },
            sectionPreview(sec) {
                const blocks = sec.blocks || [];
                if (blocks.length === 0) return 'No content blocks yet';
                const counts = {};
                blocks.forEach(b => { counts[b.type] = (counts[b.type] || 0) + 1; });
                return Object.keys(counts).map(k => counts[k] + ' × ' + this.blockTypeLabel(k)).join(' · ');
            },
            submitDraftToTarget(formId, previewUrl, targetName) {
                const form = document.getElementById(formId);
                if (!form) return;

                const prevAction = form.action;
                const prevTarget = form.target;
                const methodInput = form.querySelector('input[name="_method"]');
                const prevMethodDisabled = methodInput ? methodInput.disabled : false;

                form.action = previewUrl;
                form.target = targetName;
                if (methodInput) methodInput.disabled = true;

                form.submit();

                form.action = prevAction;
                form.target = prevTarget;
                if (methodInput) methodInput.disabled = prevMethodDisabled;
            }
        };
    };
</script>
@endonce
