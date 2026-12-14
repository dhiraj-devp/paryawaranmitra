@php
    $portal = auth()->user()->portal->value;
    $returnTo = $returnTo ?? 'parent';
    $parentType = $parent instanceof \App\Models\Enquiry ? 'enquiry' : ($parent instanceof \App\Models\WorkOrder ? 'work_order' : 'client');
    $subjectName = $parent instanceof \App\Models\Enquiry ? $parent->contact_name : ($parent instanceof \App\Models\WorkOrder ? $parent->number : $parent->legal_name);
    $createName = 'follow-up-create-'.$parentType.'-'.$parent->getKey();
    $openCreate = $errors->hasAny(['type', 'scheduled_at', 'notes', 'reminder_at', 'follow_up_status', 'follow_up_assigned_to']) && ! filled(old('follow_up_id'));
    $filterRows = $records->map(fn ($row) => [
        'id' => $row->id,
        'notes' => $row->notes,
        'status' => $row->status->value,
        'type' => $row->type->value,
        'overdue' => $row->isOverdue(),
    ])->values();
@endphp

<div
    id="follow-ups-card"
    x-data="{
        q: '',
        status: '',
        type: '',
        picking: false,
        selected: [],
        toggle(event) {
            const id = event.target.value;
            if (event.target.checked) {
                if (! this.selected.includes(id)) this.selected.push(id);
            } else {
                this.selected = this.selected.filter((value) => value !== id);
            }
        },
        rows: {{ \Illuminate\Support\Js::from($filterRows) }},
        get shown() {
            const q = this.q.trim().toLowerCase();
            return this.rows.filter((row) => {
                if (q && ! String(row.notes).toLowerCase().includes(q)) return false;
                if (this.status === 'overdue' && ! row.overdue) return false;
                if (this.status && this.status !== 'overdue' && row.status !== this.status) return false;
                if (this.type && row.type !== this.type) return false;
                return true;
            }).map((row) => row.id);
        }
    }"
>
    <x-ui.card class="shadow-xs bg-white overflow-hidden">
        {{-- Card Header: Title & Actions Toolbar --}}
        <div class="border-b border-line p-4 sm:p-5">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex items-center gap-2">
                    <span class="inline-flex h-7 w-7 items-center justify-center rounded-md bg-forest-100 text-forest-800">
                        <x-ui.icon name="check" class="h-4 w-4" />
                    </span>
                    <h2 class="text-sm font-bold text-ink">{{ __('ui.follow_ups.page_title') }}</h2>
                    <span class="rounded-full bg-stone-100 px-2 py-0.5 text-xs font-semibold text-stone-700">{{ $records->count() }}</span>
                </div>
                @if ($parent instanceof \App\Models\Enquiry)
                    @php($activeFollowUpRecipients = $parent->resolvedFollowUpRecipients())
                    @if ($activeFollowUpRecipients !== [])
                        <div class="flex flex-wrap items-center gap-1.5 text-xs text-muted">
                            <span>{{ __('ui.enquiries.contact_preference') }}:</span>
                            @foreach ($activeFollowUpRecipients as $recipient)
                                <x-ui.badge tone="neutral">{{ $recipient['label'] }}@if (filled($recipient['name'])): {{ $recipient['name'] }}@endif</x-ui.badge>
                            @endforeach
                        </div>
                    @endif
                @endif

                <div class="flex flex-wrap items-center gap-2">
                    @if (auth()->user()->hasPermission('follow-ups.delete') && $records->isNotEmpty())
                        <button type="button" class="inline-flex h-8 items-center gap-1.5 rounded-md border border-line bg-white px-2.5 text-xs font-medium text-ink hover:bg-forest-50 transition-colors" x-on:click="picking = !picking; selected = []">
                            <x-ui.icon name="check" class="h-3.5 w-3.5" x-show="!picking" />
                            <x-ui.icon name="x" class="h-3.5 w-3.5" x-show="picking" x-cloak />
                            <span x-show="!picking">{{ __('ui.table.select') }}</span>
                            <span x-show="picking" x-cloak>{{ __('ui.table.selecting') }}</span>
                        </button>
                        <form x-show="picking" x-cloak method="post" action="{{ route($portal.'.follow-ups.destroy-many') }}" onsubmit="if (!confirm(@js(__('ui.table.confirm_delete')))) return false; if (window.asyncSwapCards) { event.preventDefault(); window.asyncSwapCards(this, ['follow-ups-card', 'timeline-card'], @js(__('ui.follow_ups.saved'))); }">
                            @csrf
                            @method('DELETE')
                            <input type="hidden" name="confirm_delete" value="1">
                            <input type="hidden" name="return_to" value="parent">
                            <template x-for="id in selected" :key="id">
                                <input type="hidden" name="ids[]" :value="id">
                            </template>
                            <button type="submit" class="inline-flex h-8 items-center gap-1.5 rounded-md bg-red-700 px-2.5 text-xs font-medium text-white hover:bg-red-800 disabled:cursor-not-allowed disabled:opacity-40 transition-colors" x-bind:disabled="selected.length === 0">
                                <x-ui.icon name="trash" class="h-3.5 w-3.5" />
                                {{ __('ui.table.delete_selected') }}
                            </button>
                        </form>
                    @endif
                    @can('create', [App\Models\FollowUp::class, $parent])
                        <button type="button" class="inline-flex h-8 items-center gap-1.5 rounded-md bg-forest-700 px-3 text-xs font-medium text-white hover:bg-forest-800 focus:outline-none transition-colors" x-on:click="$dispatch('open-panel', '{{ $createName }}')">
                            <x-ui.icon name="plus" class="h-3.5 w-3.5" />
                            {{ __('ui.follow_ups.create') }}
                        </button>
                    @endcan
                </div>
            </div>

            {{-- Filter Row (only when there are follow-up records) --}}
            @if ($records->isNotEmpty())
                <div class="mt-3 flex flex-wrap items-center gap-2 pt-2.5 border-t border-line/60">
                    <div class="relative flex-1 min-w-[10rem]">
                        <input
                            x-model="q"
                            type="search"
                            placeholder="{{ __('ui.follow_ups.search') }}"
                            aria-label="{{ __('ui.follow_ups.search') }}"
                            class="h-8 w-full rounded-md border border-line bg-white px-2.5 text-xs text-ink placeholder:text-muted focus:border-forest-700 focus:outline-none"
                        >
                    </div>
                    <select x-model="status" aria-label="{{ __('ui.follow_ups.status') }}" class="h-8 rounded-md border border-line bg-white px-2 text-xs text-ink focus:border-forest-700 focus:outline-none">
                        <option value="">{{ __('ui.follow_ups.all_statuses') }}</option>
                        <option value="overdue">{{ __('ui.follow_ups.overdue') }}</option>
                        @foreach (\App\Enums\FollowUpStatus::cases() as $option)
                            <option value="{{ $option->value }}">{{ $option->label() }}</option>
                        @endforeach
                    </select>
                    <select x-model="type" aria-label="{{ __('ui.follow_ups.type') }}" class="h-8 rounded-md border border-line bg-white px-2 text-xs text-ink focus:border-forest-700 focus:outline-none">
                        <option value="">{{ __('ui.follow_ups.all_types') }}</option>
                        @foreach (\App\Enums\FollowUpType::cases() as $option)
                            <option value="{{ $option->value }}">{{ $option->label() }}</option>
                        @endforeach
                    </select>
                    <button
                        type="button"
                        x-show="q || status || type"
                        x-cloak
                        @click="q = ''; status = ''; type = ''"
                        class="h-8 px-2 text-xs text-muted hover:text-ink font-medium"
                    >
                        ✕ Clear
                    </button>
                </div>
            @endif
        </div>

        @if ($records->isEmpty())
            <div class="py-8 text-center">
                <div class="mx-auto inline-flex h-9 w-9 items-center justify-center rounded-full bg-forest-50 text-forest-700 mb-2">
                    <x-ui.icon name="check" class="h-4.5 w-4.5" />
                </div>
                <p class="text-xs text-muted">{{ __('ui.follow_ups.empty') }}</p>
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[36rem] text-left text-xs">
                    <thead class="bg-canvas border-b border-line text-xs font-semibold text-muted uppercase">
                        <tr>
                            <th class="px-3 py-2.5 w-10 text-center" x-show="picking" x-cloak></th>
                            <th class="px-3 py-2.5 w-12 text-center">{{ __('ui.table.serial') }}</th>
                            <th class="px-3 py-2.5 whitespace-nowrap">{{ __('ui.follow_ups.col_when') }}</th>
                            <th class="px-3 py-2.5 min-w-[12rem]">{{ __('ui.follow_ups.notes') }}</th>
                            <th class="px-3 py-2.5 whitespace-nowrap">{{ __('ui.follow_ups.type') }}</th>
                            <th class="px-3 py-2.5 whitespace-nowrap">{{ __('ui.follow_ups.col_owner') }}</th>
                            <th class="px-3 py-2.5 text-center whitespace-nowrap">{{ __('ui.follow_ups.status') }}</th>
                            <th class="px-3 py-2.5 text-right whitespace-nowrap">{{ __('ui.follow_ups.col_actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line/60">
                        @foreach ($records as $followUp)
                            <tr x-show="shown.includes({{ $followUp->id }})" x-cloak class="hover:bg-forest-50/40 transition-colors">
                                <td class="px-3 py-2.5 text-center align-middle" x-show="picking" x-cloak>
                                    <input type="checkbox" value="{{ $followUp->id }}" x-on:change="toggle($event)" class="rounded border-line text-forest-700 focus:ring-forest-700/30 cursor-pointer" aria-label="{{ $subjectName }}">
                                </td>
                                <td class="px-3 py-2.5 text-center align-middle text-muted">{{ $loop->iteration }}</td>
                                <td class="whitespace-nowrap px-3 py-2.5 align-middle">
                                    <p class="font-medium text-ink">{{ $followUp->scheduled_at?->timezone(config('app.timezone'))->format('d-m-Y H:i') }}</p>
                                    @if ($followUp->isOverdue())
                                        <span class="inline-block mt-0.5 px-1.5 py-0.2 rounded text-[10px] font-semibold bg-red-50 text-red-700 border border-red-200">
                                            {{ __('ui.follow_ups.overdue') }}
                                        </span>
                                    @endif
                                </td>
                                <td class="px-3 py-2.5 align-middle">
                                    <p class="text-ink font-medium leading-relaxed">{{ $followUp->notes }}</p>
                                    @if ($followUp->reminder_at)
                                        <p class="mt-0.5 text-[11px] text-muted flex items-center gap-1">
                                            <x-ui.icon name="bell" class="h-3 w-3 text-muted shrink-0" />
                                            <span>{{ __('ui.follow_ups.reminder') }}: {{ $followUp->reminder_at->timezone(config('app.timezone'))->format('d-m-Y H:i') }}</span>
                                        </p>
                                    @endif
                                </td>
                                <td class="whitespace-nowrap px-3 py-2.5 align-middle text-ink font-medium">
                                    {{ $followUp->type->label() }}
                                </td>
                                <td class="whitespace-nowrap px-3 py-2.5 align-middle text-stone-700">
                                    {{ $followUp->assignee?->name ?: '—' }}
                                </td>
                                <td class="whitespace-nowrap px-3 py-2.5 text-center align-middle">
                                    <x-ui.badge :tone="$followUp->status->tone()" class="text-xs">
                                        {{ $followUp->status->label() }}
                                    </x-ui.badge>
                                </td>
                                <td class="whitespace-nowrap px-3 py-2.5 text-right align-middle">
                                    <div class="flex items-center justify-end gap-1">
                                        @can('complete', $followUp)
                                            @if ($followUp->status === \App\Enums\FollowUpStatus::Pending)
                                                <form method="post" action="{{ route($portal.'.follow-ups.complete', $followUp) }}" class="inline" onsubmit="if (window.asyncSwapCards) { event.preventDefault(); window.asyncSwapCards(this, ['follow-ups-card', 'follow-up-edit-panels', 'timeline-card'], @js(__('ui.follow_ups.completed'))); }">
                                                    @csrf
                                                    <input type="hidden" name="return_to" value="{{ $returnTo }}">
                                                    <button type="submit" title="{{ __('ui.follow_ups.mark_done') }}" aria-label="{{ __('ui.follow_ups.mark_done') }}" class="inline-flex h-7 w-7 items-center justify-center rounded text-emerald-700 hover:bg-emerald-50 hover:text-emerald-800 transition-colors">
                                                        <x-ui.icon name="check" class="h-4 w-4" />
                                                    </button>
                                                </form>
                                            @endif
                                        @endcan
                                        @can('update', $followUp)
                                            <button type="button" title="{{ __('ui.follow_ups.edit') }}" aria-label="{{ __('ui.follow_ups.edit') }}" class="inline-flex h-7 w-7 items-center justify-center rounded text-forest-800 hover:bg-forest-50 transition-colors" x-on:click="$dispatch('open-panel', 'follow-up-edit-{{ $followUp->id }}')">
                                                <x-ui.icon name="pencil" class="h-3.5 w-3.5" />
                                            </button>
                                        @endcan
                                        @can('delete', $followUp)
                                            <form method="post" action="{{ route($portal.'.follow-ups.destroy', $followUp) }}" onsubmit="if (!confirm(@js(__('ui.follow_ups.confirm_delete')))) return false; if (window.asyncSwapCards) { event.preventDefault(); window.asyncSwapCards(this, ['follow-ups-card', 'follow-up-edit-panels', 'timeline-card'], @js(__('ui.follow_ups.deleted'))); }" class="inline">
                                                @csrf
                                                @method('DELETE')
                                                <input type="hidden" name="return_to" value="{{ $returnTo }}">
                                                <input type="hidden" name="confirm_delete" value="1">
                                                <button type="submit" title="{{ __('ui.follow_ups.delete') }}" aria-label="{{ __('ui.follow_ups.delete') }}" class="inline-flex h-7 w-7 items-center justify-center rounded text-red-600 hover:bg-red-50 hover:text-red-800 transition-colors">
                                                    <x-ui.icon name="trash" class="h-3.5 w-3.5" />
                                                </button>
                                            </form>
                                        @endcan
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p x-show="shown.length === 0" x-cloak class="px-4 py-6 text-xs text-muted text-center">{{ __('ui.follow_ups.empty') }}</p>
        @endif
    </x-ui.card>
</div>

@can('create', [App\Models\FollowUp::class, $parent])
    <x-ui.panel :name="$createName" :title="__('ui.follow_ups.create')" variant="drawer" :open="$openCreate">
        <p class="mb-3 text-sm text-muted">{{ __('ui.follow_ups.hint') }}</p>
        @include('follow-ups._form', ['followUp' => null, 'parent' => $parent, 'returnTo' => $returnTo, 'staff' => $staff, 'panelName' => $createName])
    </x-ui.panel>
@endcan

<div id="follow-up-edit-panels">
    @foreach ($records as $followUp)
        @can('update', $followUp)
            <x-ui.panel name="follow-up-edit-{{ $followUp->id }}" :title="__('ui.follow_ups.edit')" variant="drawer" :open="(string) old('follow_up_id') === (string) $followUp->id">
                @include('follow-ups._form', ['followUp' => $followUp, 'parent' => $parent, 'returnTo' => $returnTo, 'staff' => $staff, 'panelName' => 'follow-up-edit-'.$followUp->id])
            </x-ui.panel>
        @endcan
    @endforeach
</div>
