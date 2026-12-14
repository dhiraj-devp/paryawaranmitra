@php
    $portal = auth()->user()->portal->value;
    $editing = $followUp?->exists ?? false;
    $targetParent = $editing ? ($followUp->followable ?? $parent) : $parent;
    $parentType = match(true) {
        $targetParent instanceof \App\Models\Enquiry => 'enquiry',
        $targetParent instanceof \App\Models\WorkOrder => 'work_order',
        default => 'client',
    };
    $panelName = $panelName ?? ($editing ? 'follow-up-edit-'.$followUp->id : 'follow-up-create-'.$parentType.'-'.$targetParent->getKey());
    $prefix = $panelName;
    $scheduled = old('scheduled_at', $followUp?->scheduled_at?->timezone(config('app.timezone'))->format('Y-m-d\TH:i'));
    $reminder = old('reminder_at', $followUp?->reminder_at?->timezone(config('app.timezone'))->format('Y-m-d\TH:i'));
    $assigned = old('follow_up_assigned_to', $followUp?->assigned_to ?? (
        $targetParent instanceof \App\Models\Enquiry || $targetParent instanceof \App\Models\WorkOrder
            ? $targetParent->assigned_to
            : null
    ));
    $status = old('follow_up_status', $followUp?->status?->value ?? \App\Enums\FollowUpStatus::Pending->value);
    $action = $editing
        ? route($portal.'.follow-ups.update', $followUp)
        : route($portal.'.follow-ups.store');
@endphp

<form
    method="post"
    action="{{ $action }}"
    class="grid gap-3"
    x-data="{ submitting: false }"
    @submit.prevent="
        if (!navigator.onLine) {
            $dispatch('notify', { message: 'No internet connection. Please check your network and try again.' });
            return;
        }
        if (submitting) return;
        submitting = true;
        fetch($el.action, {
            method: 'POST',
            body: new FormData($el),
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(res => {
            if (!res.ok) throw new Error('HTTP ' + res.status);
            return res.text();
        })
        .then(html => {
            const doc = new DOMParser().parseFromString(html, 'text/html');
            const newCard = doc.getElementById('follow-ups-card');
            const currentCard = document.getElementById('follow-ups-card');
            if (newCard && currentCard) {
                currentCard.replaceWith(newCard);
                if (window.Alpine) { window.Alpine.initTree(newCard); }
            }
            const newEditPanels = doc.getElementById('follow-up-edit-panels');
            const currentEditPanels = document.getElementById('follow-up-edit-panels');
            if (newEditPanels && currentEditPanels) {
                currentEditPanels.replaceWith(newEditPanels);
                if (window.Alpine) { window.Alpine.initTree(newEditPanels); }
            }
            const newTimeline = doc.getElementById('timeline-card');
            const currentTimeline = document.getElementById('timeline-card');
            if (newTimeline && currentTimeline) {
                currentTimeline.replaceWith(newTimeline);
                if (window.Alpine) { window.Alpine.initTree(newTimeline); }
            }
            $dispatch('close-panel', '{{ $panelName }}');
            window.dispatchEvent(new CustomEvent('close-panel', { detail: '{{ $panelName }}' }));
            window.dispatchEvent(new CustomEvent('close-panel', { detail: null }));
            @if (! $editing)
                $el.reset();
            @endif
            $dispatch('notify', { message: '{{ __('ui.follow_ups.saved') }}' });
        })
        .catch(err => {
            console.error('Follow-up save failed:', err);
            let userMessage = err.message || 'Failed to save follow-up.';
            if (err instanceof TypeError) {
                userMessage = 'No internet connection. Please check your network and try again.';
            }
            $dispatch('notify', { message: userMessage });
        })
        .finally(() => { submitting = false; });
    "
>
    @csrf
    @if ($editing)
        @method('PUT')
    @endif
    <input type="hidden" name="followable_type" value="{{ $parentType }}">
    <input type="hidden" name="followable_id" value="{{ $targetParent->getKey() }}">
    <input type="hidden" name="return_to" value="{{ $returnTo }}">
    @if ($editing)
        <input type="hidden" name="follow_up_id" value="{{ $followUp->id }}">
    @endif
    <x-ui.select :id="$prefix.'-type'" name="type" :label="__('ui.follow_ups.type')" required :error="$errors->first('type')">
        @foreach (\App\Enums\FollowUpType::cases() as $option)
            <option value="{{ $option->value }}" @selected(old('type', $followUp?->type?->value) === $option->value)>{{ $option->label() }}</option>
        @endforeach
    </x-ui.select>
    <x-ui.input :id="$prefix.'-when'" type="datetime-local" name="scheduled_at" :label="__('ui.follow_ups.scheduled')" :value="$scheduled" required :error="$errors->first('scheduled_at')" />
    <x-ui.select :id="$prefix.'-staff'" name="follow_up_assigned_to" :label="__('ui.follow_ups.assignee')" :error="$errors->first('follow_up_assigned_to')">
        <option value="">{{ __('ui.follow_ups.unassigned') }}</option>
        @foreach ($staff as $person)
            <option value="{{ $person->id }}" @selected((string) $assigned === (string) $person->id)>{{ $person->name }}</option>
        @endforeach
    </x-ui.select>
    <x-ui.textarea :id="$prefix.'-notes'" name="notes" :label="__('ui.follow_ups.notes')" required :error="$errors->first('notes')">{{ old('notes', $followUp?->notes) }}</x-ui.textarea>
    <x-ui.input :id="$prefix.'-reminder'" type="datetime-local" name="reminder_at" :label="__('ui.follow_ups.reminder')" :value="$reminder" :error="$errors->first('reminder_at')" />
    <x-ui.select :id="$prefix.'-status'" name="follow_up_status" :label="__('ui.follow_ups.status')" required :error="$errors->first('follow_up_status')">
        @foreach (\App\Enums\FollowUpStatus::cases() as $option)
            <option value="{{ $option->value }}" @selected($status === $option->value)>{{ $option->label() }}</option>
        @endforeach
    </x-ui.select>
    <div>
        <x-ui.button ::disabled="submitting">
            <span x-show="!submitting">{{ $editing ? __('ui.follow_ups.edit') : __('ui.follow_ups.create') }}</span>
            <span x-show="submitting" x-cloak>Saving...</span>
        </x-ui.button>
    </div>
</form>
