<?php

namespace App\Services\ClientInfo;

class ClientInfoBlockNormalizer
{
    public const BLOCK_TYPES = [
        'heading',
        'paragraph',
        'notes',
        'bullet_list',
        'numbered_list',
        'table',
        'fee_structure',
    ];

    /**
     * Shared validation rules for document checklist, fee bands, and flexible annexures/blocks
     * used identically by both Master Template Builder and Enquiry Working Copy Editor.
     *
     * @return array<string, mixed>
     */
    public static function contentValidationRules(): array
    {
        return [
            'document_list_label' => ['nullable', 'string', 'max:60'],
            'document_list_title' => ['nullable', 'string', 'max:160'],
            'document_list_note' => ['nullable', 'string', 'max:20000'],
            'fee_structure_title' => ['nullable', 'string', 'max:160'],
            'fee_structure_subtitle' => ['nullable', 'string', 'max:255'],
            'fee_structure_note' => ['nullable', 'string', 'max:20000'],
            'document_items' => ['nullable', 'array'],
            'document_items_submitted' => ['sometimes', 'boolean'],
            'document_items.*.item_uid' => ['nullable', 'string', 'max:80'],
            'document_items.*.source_type' => ['nullable', 'string', 'in:service_document,custom,legacy'],
            'document_items.*.service_document_id' => ['nullable', 'integer', 'min:1'],
            'document_items.*.title' => ['required_with:document_items', 'string', 'max:500'],
            'document_items.*.note' => ['nullable', 'string', 'max:4000'],
            'document_items.*.is_required' => ['sometimes', 'boolean'],
            'fee_bands' => ['nullable', 'array'],
            'sections' => ['nullable', 'array'],
            'sections.*.section_key' => ['nullable', 'string', 'max:80'],
            'sections.*.annexure_label' => ['nullable', 'string', 'max:60'],
            'sections.*.section_type' => ['required_with:sections', 'string', 'in:documents,notes_list,info_block,custom,flexible_annexure'],
            'sections.*.heading' => ['required_with:sections', 'string', 'max:200'],
            'sections.*.subheading' => ['nullable', 'string', 'max:255'],
            'sections.*.blocks' => ['nullable', 'array'],
            'sections.*.blocks.*.type' => ['required_with:sections.*.blocks', 'string', 'in:heading,paragraph,notes,bullet_list,numbered_list,table,fee_structure'],
            'sections.*.blocks.*.level' => ['nullable', 'string', 'in:heading,subheading'],
            'sections.*.blocks.*.format' => ['nullable', 'string', 'in:text,table,rows'],
            'sections.*.blocks.*.title' => ['nullable', 'string', 'max:255'],
            'sections.*.blocks.*.subtitle' => ['nullable', 'string', 'max:255'],
            'sections.*.blocks.*.text' => ['nullable', 'string', 'max:50000'],
            'sections.*.blocks.*.note' => ['nullable', 'string', 'max:50000'],
            'sections.*.blocks.*.items' => ['nullable', 'array'],
            'sections.*.blocks.*.items.*' => ['nullable', 'string', 'max:50000'],
            'sections.*.blocks.*.columns' => ['nullable', 'array'],
            'sections.*.blocks.*.columns.*' => ['nullable', 'string', 'max:255'],
            'sections.*.blocks.*.rows' => ['nullable', 'array'],
            'sections.*.blocks.*.rows.*' => ['nullable', 'array'],
            'sections.*.blocks.*.rows.*.*' => ['nullable', 'string', 'max:10000'],
            'sections.*.blocks.*.fee_rows' => ['nullable', 'array'],
            'sections.*.blocks.*.fee_rows.*.label' => ['nullable', 'string', 'max:300'],
            'sections.*.blocks.*.fee_rows.*.amount' => ['nullable', 'string', 'max:120'],
            'sections.*.blocks.*.fee_rows.*.note' => ['nullable', 'string', 'max:2000'],
            'sections.*.blocks_json' => ['nullable', 'string', 'max:100000'],
            'sections.*.paragraphs' => ['nullable', 'array'],
            'sections.*.paragraphs.*' => ['nullable', 'string', 'max:50000'],
            'sections.*.bullets' => ['nullable', 'array'],
            'sections.*.bullets.*' => ['nullable', 'string', 'max:50000'],
            'sections.*.numbered_points' => ['nullable', 'array'],
            'sections.*.numbered_points.*' => ['nullable', 'string', 'max:50000'],
            'sections.*.paragraphs_text' => ['nullable', 'string', 'max:50000'],
            'sections.*.bullets_text' => ['nullable', 'string', 'max:50000'],
            'sections.*.numbered_text' => ['nullable', 'string', 'max:50000'],
            'sections.*.is_optional' => ['sometimes', 'boolean'],
            'sections.*.is_visible' => ['sometimes', 'boolean'],
            'sections.*.is_custom' => ['sometimes', 'boolean'],
            'sections.*.display_order' => ['nullable', 'integer', 'min:1', 'max:999'],
        ];
    }

    /**
     * Wrap normalized blocks with stable _uid keys for Alpine UI editors.
     *
     * @param  array<int, array<string, mixed>>  $blocks
     * @return list<array<string, mixed>>
     */
    public function wrapBlocksForUi(array $blocks, string $secPrefix): array
    {
        return collect($blocks)->values()->map(function ($blk, $bIdx) use ($secPrefix): array {
            $type = (string) ($blk['type'] ?? 'paragraph');
            $items = collect($blk['items'] ?? [])->values()->map(fn ($t, $ii): array => [
                '_uid' => $secPrefix.'-b'.$bIdx.'-it'.$ii,
                'text' => is_array($t) ? (string) ($t['text'] ?? '') : (string) $t,
            ])->all();

            $columns = collect($blk['columns'] ?? [])->values()->map(fn ($c, $ci): array => [
                '_uid' => $secPrefix.'-b'.$bIdx.'-c'.$ci,
                'text' => is_array($c) ? (string) ($c['text'] ?? '') : (string) $c,
            ])->all();

            $rows = collect($blk['rows'] ?? [])->values()->map(function ($r, $ri) use ($secPrefix, $bIdx): array {
                $cells = is_array($r) && array_key_exists('cells', $r) ? $r['cells'] : (is_array($r) ? $r : []);

                return [
                    '_uid' => $secPrefix.'-b'.$bIdx.'-r'.$ri,
                    'cells' => array_map(fn ($v): string => (string) $v, array_values($cells)),
                ];
            })->all();

            $feeRows = collect($blk['fee_rows'] ?? [])->values()->map(fn ($fr, $fi): array => [
                '_uid' => $secPrefix.'-b'.$bIdx.'-fr'.$fi,
                'label' => (string) ($fr['label'] ?? ''),
                'amount' => (string) ($fr['amount'] ?? ''),
                'note' => (string) ($fr['note'] ?? ''),
            ])->all();

            return [
                '_uid' => $secPrefix.'-blk-'.$bIdx,
                'type' => $type,
                'level' => (string) ($blk['level'] ?? 'subheading'),
                'format' => (string) ($blk['format'] ?? 'rows'),
                'title' => (string) ($blk['title'] ?? ''),
                'subtitle' => (string) ($blk['subtitle'] ?? ''),
                'text' => (string) ($blk['text'] ?? ''),
                'note' => (string) ($blk['note'] ?? ''),
                'items' => $items,
                'columns' => $columns,
                'rows' => $rows,
                'fee_rows' => $feeRows,
            ];
        })->all();
    }

    /**
     * Normalize raw block arrays from form requests or JSON storage without truncating long content.
     *
     * @param  array<int, mixed>  $rawBlocks
     * @return list<array<string, mixed>>
     */
    public function normalizeBlocks(array $rawBlocks): array
    {
        $normalized = [];

        foreach ($rawBlocks as $block) {
            if (! is_array($block)) {
                continue;
            }

            $type = trim((string) ($block['type'] ?? ''));
            if (! in_array($type, self::BLOCK_TYPES, true)) {
                continue;
            }

            if ($type === 'heading') {
                $text = $this->cleanText($block['text'] ?? '');
                if ($text === '') {
                    continue;
                }
                $level = ($block['level'] ?? 'subheading') === 'heading' ? 'heading' : 'subheading';
                $normalized[] = [
                    'type' => 'heading',
                    'level' => $level,
                    'text' => $text,
                ];

                continue;
            }

            if ($type === 'paragraph') {
                $text = $this->cleanText($block['text'] ?? '');
                if ($text === '') {
                    continue;
                }
                $normalized[] = [
                    'type' => 'paragraph',
                    'text' => $text,
                ];

                continue;
            }

            if ($type === 'notes') {
                $title = $this->cleanText($block['title'] ?? '');
                $text = $this->cleanText($block['text'] ?? '');
                if ($title === '' && $text === '') {
                    continue;
                }
                $normalized[] = [
                    'type' => 'notes',
                    'title' => $title !== '' ? $title : null,
                    'text' => $text,
                ];

                continue;
            }

            if ($type === 'bullet_list' || $type === 'numbered_list') {
                $items = $this->cleanStringList($block['items'] ?? []);
                if ($items === []) {
                    continue;
                }
                $normalized[] = [
                    'type' => $type,
                    'items' => $items,
                ];

                continue;
            }

            if ($type === 'table') {
                $title = $this->cleanText($block['title'] ?? '');
                $columns = $this->cleanTableColumns($block['columns'] ?? []);
                $rows = $this->cleanTableRows($block['rows'] ?? [], count($columns));
                if ($columns === [] && $rows === []) {
                    continue;
                }
                if ($columns === [] && $rows !== []) {
                    $colCount = max(array_map('count', $rows));
                    for ($c = 1; $c <= $colCount; $c++) {
                        $columns[] = 'Column '.$c;
                    }
                    $rows = $this->cleanTableRows($rows, $colCount);
                }

                $normalized[] = [
                    'type' => 'table',
                    'title' => $title !== '' ? $title : null,
                    'columns' => $columns,
                    'rows' => $rows,
                ];

                continue;
            }

            if ($type === 'fee_structure') {
                $format = in_array($block['format'] ?? '', ['text', 'table', 'rows'], true)
                    ? (string) $block['format']
                    : 'rows';
                $title = $this->cleanText($block['title'] ?? '');
                $subtitle = $this->cleanText($block['subtitle'] ?? '');
                $text = $this->cleanText($block['text'] ?? '');
                $note = $this->cleanText($block['note'] ?? '');
                $columns = $this->cleanTableColumns($block['columns'] ?? []);
                $rows = $this->cleanTableRows($block['rows'] ?? [], count($columns));
                $feeRows = $this->cleanFeeRows($block['fee_rows'] ?? []);

                if (
                    $title === ''
                    && $subtitle === ''
                    && $text === ''
                    && $note === ''
                    && $columns === []
                    && $rows === []
                    && $feeRows === []
                ) {
                    continue;
                }

                $normalized[] = [
                    'type' => 'fee_structure',
                    'format' => $format,
                    'title' => $title !== '' ? $title : null,
                    'subtitle' => $subtitle !== '' ? $subtitle : null,
                    'text' => $text !== '' ? $text : null,
                    'columns' => $columns,
                    'rows' => $rows,
                    'fee_rows' => $feeRows,
                    'note' => $note !== '' ? $note : null,
                ];
            }
        }

        return $normalized;
    }

    /**
     * Convert section content_json (either flexible blocks or legacy paragraphs/bullets/numbered_points)
     * into an ordered list of normalized blocks for editing or PDF rendering.
     *
     * @param  array<string, mixed>  $content
     * @return list<array<string, mixed>>
     */
    public function blocksFromSectionContent(array $content, ?string $subheading = null): array
    {
        if (isset($content['blocks']) && is_array($content['blocks'])) {
            return $this->normalizeBlocks($content['blocks']);
        }

        $blocks = [];

        $sub = $this->cleanText($subheading ?? '');
        if ($sub !== '') {
            $blocks[] = [
                'type' => 'heading',
                'level' => 'subheading',
                'text' => $sub,
            ];
        }

        foreach ($this->cleanStringList($content['paragraphs'] ?? []) as $para) {
            $blocks[] = [
                'type' => 'paragraph',
                'text' => $para,
            ];
        }

        $bullets = $this->cleanStringList($content['bullets'] ?? []);
        if ($bullets !== []) {
            $blocks[] = [
                'type' => 'bullet_list',
                'items' => $bullets,
            ];
        }

        $numbered = $this->cleanStringList($content['numbered_points'] ?? []);
        if ($numbered !== []) {
            $blocks[] = [
                'type' => 'numbered_list',
                'items' => $numbered,
            ];
        }

        return $blocks;
    }

    /**
     * Derive backward-compatible flat text arrays from flexible blocks.
     *
     * @param  array<int, array<string, mixed>>  $blocks
     * @return array{paragraphs: list<string>, bullets: list<string>, numbered_points: list<string>}
     */
    public function legacyArraysFromBlocks(array $blocks): array
    {
        $paragraphs = [];
        $bullets = [];
        $numbered = [];

        foreach ($blocks as $block) {
            $type = $block['type'] ?? '';
            if ($type === 'paragraph' && filled($block['text'] ?? null)) {
                $paragraphs[] = (string) $block['text'];
            } elseif ($type === 'notes' && filled($block['text'] ?? null)) {
                $prefix = filled($block['title'] ?? null) ? $block['title'].': ' : '';
                $paragraphs[] = $prefix.(string) $block['text'];
            } elseif ($type === 'bullet_list') {
                foreach ($block['items'] ?? [] as $item) {
                    $bullets[] = (string) $item;
                }
            } elseif ($type === 'numbered_list') {
                foreach ($block['items'] ?? [] as $item) {
                    $numbered[] = (string) $item;
                }
            }
        }

        return [
            'paragraphs' => $paragraphs,
            'bullets' => $bullets,
            'numbered_points' => $numbered,
        ];
    }

    /**
     * Convert legacy fee bands into an editable flexible fee_structure block (non-destructive helper).
     *
     * @param  array<int, array<string, mixed>>  $feeBands
     * @return array<string, mixed>|null
     */
    public function legacyBandsToFeeBlock(
        array $feeBands,
        ?string $title = null,
        ?string $subtitle = null,
        ?string $note = null,
    ): ?array {
        if ($feeBands === [] && ! filled($subtitle) && ! filled($note)) {
            return null;
        }

        $rows = [];
        foreach ($feeBands as $band) {
            $type = (string) ($band['band_type'] ?? 'investment_slab');
            $range = '—';
            if ($type === 'investment_slab') {
                $minInc = filter_var($band['min_inclusive'] ?? false, FILTER_VALIDATE_BOOL);
                $maxInc = filter_var($band['max_inclusive'] ?? true, FILTER_VALIDATE_BOOL);
                $min = (string) ($band['min_investment_lakhs'] ?? '0.00');
                $max = filled($band['max_investment_lakhs'] ?? null) ? (string) $band['max_investment_lakhs'] : 'Above';
                $range = ($minInc ? '[' : '(').$min.' – '.$max.($maxInc ? ']' : ')').' Lakhs';
            } elseif ($type === 'process_fee') {
                $range = 'Process Fee';
            } elseif ($type === 'consultancy_fee') {
                $range = 'Consultancy Fee';
            }

            $rows[] = [
                (string) ($band['label'] ?? ''),
                $range,
                (string) ($band['term_label'] ?? '—'),
                '₹'.number_format((float) ($band['amount'] ?? 0), 2),
            ];
        }

        return [
            'type' => 'fee_structure',
            'format' => 'table',
            'title' => filled($title) ? trim((string) $title) : 'MPCB INDUSTRIES FEE STRUCTURE',
            'subtitle' => filled($subtitle) ? trim((string) $subtitle) : null,
            'text' => null,
            'columns' => ['Description / Category', 'Scope / Range', 'Term', 'Amount (INR)'],
            'rows' => $rows,
            'fee_rows' => [],
            'note' => filled($note) ? trim((string) $note) : null,
        ];
    }

    private function cleanText(mixed $value): string
    {
        return trim((string) ($value ?? ''));
    }

    /**
     * @return list<string>
     */
    private function cleanStringList(mixed $items): array
    {
        if (! is_array($items)) {
            return [];
        }

        $list = [];
        foreach ($items as $item) {
            $text = is_array($item) ? $this->cleanText($item['text'] ?? '') : $this->cleanText($item);
            if ($text !== '') {
                $list[] = $text;
            }
        }

        return $list;
    }

    /**
     * @return list<string>
     */
    private function cleanTableColumns(mixed $columns): array
    {
        if (! is_array($columns)) {
            return [];
        }

        $out = [];
        foreach ($columns as $idx => $col) {
            $text = is_array($col) ? $this->cleanText($col['text'] ?? $col['label'] ?? '') : $this->cleanText($col);
            $out[] = $text !== '' ? $text : 'Column '.($idx + 1);
        }

        return $out;
    }

    /**
     * @return list<list<string>>
     */
    private function cleanTableRows(mixed $rows, int $columnCount): array
    {
        if (! is_array($rows)) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $cells = array_map(fn ($cell): string => $this->cleanText($cell), array_values($row));
            $hasContent = false;
            foreach ($cells as $c) {
                if ($c !== '') {
                    $hasContent = true;
                    break;
                }
            }

            if (! $hasContent) {
                continue;
            }

            if ($columnCount > 0) {
                $cells = array_slice(array_pad($cells, $columnCount, ''), 0, $columnCount);
            }

            $out[] = $cells;
        }

        return $out;
    }

    /**
     * @return list<array{label: string, amount: string, note: ?string}>
     */
    private function cleanFeeRows(mixed $feeRows): array
    {
        if (! is_array($feeRows)) {
            return [];
        }

        $out = [];
        foreach ($feeRows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $label = $this->cleanText($row['label'] ?? '');
            $amount = $this->cleanText($row['amount'] ?? '');
            $note = $this->cleanText($row['note'] ?? '');

            if ($label === '' && $amount === '' && $note === '') {
                continue;
            }

            $out[] = [
                'label' => $label !== '' ? $label : 'Fee Item',
                'amount' => $amount,
                'note' => $note !== '' ? $note : null,
            ];
        }

        return $out;
    }
}
