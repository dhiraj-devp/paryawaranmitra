@php
    $portal = auth()->user()->portal->value;
    $locked = $enquiry->exists && $enquiry->status === \App\Enums\EnquiryStatus::Converted;
    $date = old('enquiry_date', $enquiry->enquiry_date?->format('Y-m-d') ?? today()->format('Y-m-d'));

    $selectedClientId = old('client_id', $enquiry->client_id);
    $selectedUnitId = old('industry_unit_id', $enquiry->industry_unit_id);
    $selectedAgentId = old('agent_id', $enquiry->agent_id);
    $agentInvolved = filter_var(old('agent_involved', $enquiry->agent_involved ?? false), FILTER_VALIDATE_BOOL);
    $officialInvolved = filter_var(old('official_person_involved', $enquiry->official_person_involved ?? false), FILTER_VALIDATE_BOOL);
    $followUpAgent = filter_var(old('follow_up_recipients_submitted') ? old('follow_up_agent', false) : ($enquiry->exists ? $enquiry->follow_up_agent : false), FILTER_VALIDATE_BOOL);
    $followUpOfficial = filter_var(old('follow_up_recipients_submitted') ? old('follow_up_official_person', false) : ($enquiry->exists ? $enquiry->follow_up_official_person : false), FILTER_VALIDATE_BOOL);
    $followUpClient = filter_var(old('follow_up_recipients_submitted') ? old('follow_up_client', false) : ($enquiry->exists ? $enquiry->follow_up_client : true), FILTER_VALIDATE_BOOL);

    $clientItems = $clients->map(fn ($client) => [
        'id' => $client->id,
        'legal_name' => $client->legal_name,
        'trade_name' => $client->trade_name,
        'phone' => $client->phone,
        'email' => $client->email,
        'contact_name' => $client->contact_name,
        'gstin' => $client->gstin,
        'pan' => $client->pan,
        'district' => $client->district,
        'city' => $client->city,
    ])->values();

    $unitItems = $units->map(fn ($unit) => [
        'id' => $unit->id,
        'client_id' => $unit->client_id,
        'name' => $unit->name,
        'industry_category' => $unit->industry_category,
        'industry_category_label' => $unit->categoryLabel(),
        'activity' => $unit->activity,
        'product_name' => $unit->product_name,
        'site_address_line' => $unit->site_address_line,
        'site_village' => $unit->site_village,
        'site_taluka' => $unit->site_taluka,
        'site_district' => $unit->site_district,
        'site_state' => $unit->site_state,
        'site_pincode' => $unit->site_pincode,
        'site_contact_name' => $unit->site_contact_name,
        'site_contact_phone' => $unit->site_contact_phone,
        'owner_name' => $unit->owner_name,
    ])->values();

    $agentItems = ($agents ?? collect())->map(fn ($agent) => [
        'id' => $agent->id,
        'name' => $agent->name,
        'contact_name' => $agent->contact_name,
        'mobile' => $agent->mobile,
        'alternate_mobile' => $agent->alternate_mobile,
        'email' => $agent->email,
        'office_address' => $agent->office_address,
        'status' => $agent->status?->value ?? 'active',
        'status_label' => $agent->status?->label() ?? __('ui.status.active'),
    ])->values();

    $serviceItems = $services->map(fn ($service) => [
        'id' => $service->id,
        'code' => $service->code,
        'name' => $service->name,
        'categories' => $service->categorySlugs(),
    ])->values();

    $selectedServiceId = old('service_id', $enquiry->service_id);

    $canCreateClient = auth()->user()->can('create', \App\Models\Client::class);
    $canCreateUnit = auth()->user()->can('create', \App\Models\IndustryUnit::class);
    $canCreateAgent = auth()->user()->can('create', \App\Models\Agent::class);
@endphp

<script>
window.enquiryFormWorkspace = function (config) {
    return {
        locked: config.locked,
        clients: config.clients,
        allUnits: config.units,
        agents: config.agents,
        services: config.services,

        clientId: config.initialClientId ? String(config.initialClientId) : '',
        unitId: config.initialUnitId ? String(config.initialUnitId) : '',
        serviceId: config.initialServiceId ? String(config.initialServiceId) : '',
        agentId: config.initialAgentId ? String(config.initialAgentId) : '',
        agentInvolved: Boolean(config.initialAgentInvolved),
        officialInvolved: Boolean(config.initialOfficialInvolved),
        followUpAgent: Boolean(config.initialFollowUpAgent),
        followUpOfficial: Boolean(config.initialFollowUpOfficial),
        followUpClient: Boolean(config.initialFollowUpClient),

        contactName: config.initialContactName || '',
        mobile: config.initialMobile || '',
        email: config.initialEmail || '',
        productName: config.initialProductName || '',
        populatedSource: null,

        clientQuery: '',
        clientDropdownOpen: false,
        clientSearching: false,
        clientSearchTimer: null,

        unitsLoading: false,
        clientUnits: [],

        agentQuery: '',
        agentDropdownOpen: false,
        agentSearching: false,
        agentSearchTimer: null,

        submitting: false,
        modal: null,

        clientForm: {
            legal_name: '',
            trade_name: '',
            constitution: 'private_limited',
            pan: '',
            gstin: '',
            contact_name: '',
            phone: '',
            email: '',
            address_line: '',
            city: '',
            district: '',
            state: 'Maharashtra',
            pincode: '',
            acknowledge_duplicate: false,
        },
        clientErrors: {},
        clientSaving: false,

        unitForm: {
            name: '',
            industry_category: 'chemical',
            activity: '',
            product_name: '',
            site_address_line: '',
            site_village: '',
            site_taluka: '',
            site_district: '',
            site_state: 'Maharashtra',
            site_pincode: '',
            site_contact_name: '',
            site_contact_phone: '',
            owner_name: '',
        },
        unitErrors: {},
        unitSaving: false,

        agentForm: {
            name: '',
            contact_name: '',
            mobile: '',
            alternate_mobile: '',
            office_address: '',
            email: '',
            notes: '',
        },
        agentErrors: {},
        agentSaving: false,

        init() {
            this.syncUnitsFromCache();
            if (this.clientId) {
                this.fetchUnitsForClient(this.clientId, true);
            }
            if (! this.hasActiveSelectedAgent()) {
                this.followUpAgent = false;
            }
            if (! this.officialInvolved) {
                this.followUpOfficial = false;
            }

            this.$watch('agentInvolved', (val) => {
                if (! val) {
                    this.agentId = '';
                    this.agentDropdownOpen = false;
                    this.followUpAgent = false;
                }
            });

            this.$watch('agentId', () => {
                if (! this.hasActiveSelectedAgent()) {
                    this.followUpAgent = false;
                }
            });

            this.$watch('officialInvolved', (val) => {
                if (! val) {
                    this.followUpOfficial = false;
                }
            });

            this.$watch('unitId', () => {
                this.syncServiceSelection();
            });
        },

        filteredServices() {
            const unit = this.selectedUnit();
            if (! unit || ! unit.industry_category) {
                return this.services;
            }

            return this.services.filter((service) => {
                if (this.locked && String(service.id) === String(config.initialServiceId)) {
                    return true;
                }
                return Array.isArray(service.categories) && service.categories.includes(unit.industry_category);
            });
        },

        syncServiceSelection() {
            if (! this.locked && this.serviceId) {
                const allowedIds = this.filteredServices().map((s) => String(s.id));
                if (! allowedIds.includes(String(this.serviceId))) {
                    this.serviceId = '';
                }
            }
            this.$nextTick(() => {
                const select = document.getElementById('enquiry-service');
                if (select) {
                    select.value = this.serviceId;
                }
            });
        },

        hasActiveSelectedAgent() {
            if (! this.agentInvolved || ! this.agentId) return false;
            const agent = this.selectedAgent();
            return Boolean(agent && agent.status === 'active');
        },

        csrfToken() {
            return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
        },

        selectedClient() {
            if (! this.clientId) return null;
            return this.clients.find((c) => String(c.id) === String(this.clientId)) || null;
        },

        selectedUnit() {
            if (! this.unitId) return null;
            return this.clientUnits.find((u) => String(u.id) === String(this.unitId)) || null;
        },

        selectedAgent() {
            if (! this.agentId) return null;
            return this.agents.find((a) => String(a.id) === String(this.agentId)) || null;
        },

        filteredClients() {
            const q = this.clientQuery.trim().toLowerCase();
            if (! q) return this.clients.slice(0, 20);
            return this.clients.filter((c) => {
                return [c.legal_name, c.trade_name, c.phone, c.gstin, c.pan, c.district, c.city]
                    .some((v) => String(v || '').toLowerCase().includes(q));
            }).slice(0, 20);
        },

        filteredAgents() {
            const q = this.agentQuery.trim().toLowerCase();
            const active = this.agents.filter((a) => a.status === 'active' || String(a.id) === String(this.agentId));
            if (! q) return active.slice(0, 20);
            return active.filter((a) => {
                return [a.name, a.contact_name, a.mobile, a.alternate_mobile, a.email]
                    .some((v) => String(v || '').toLowerCase().includes(q));
            }).slice(0, 20);
        },

        onClientQueryInput() {
            this.clientDropdownOpen = true;
            clearTimeout(this.clientSearchTimer);
            this.clientSearchTimer = setTimeout(() => this.searchClientsRemote(), 200);
        },

        async searchClientsRemote() {
            const q = this.clientQuery.trim();
            this.clientSearching = true;
            try {
                const res = await fetch(`${config.clientSearchUrl}?q=${encodeURIComponent(q)}`, {
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                });
                if (! res.ok) return;
                const payload = await res.json();
                const incoming = payload.data || [];
                const byId = new Map(this.clients.map((c) => [String(c.id), c]));
                incoming.forEach((item) => byId.set(String(item.id), item));
                this.clients = Array.from(byId.values());
            } catch (e) {
            } finally {
                this.clientSearching = false;
            }
        },

        applyContactFromSelection(includeProduct = false) {
            if (this.locked) return;
            const client = this.selectedClient();
            const unit = this.selectedUnit();

            if (unit && (unit.owner_name || unit.site_contact_name || unit.site_contact_phone)) {
                this.contactName = unit.owner_name || unit.site_contact_name || client?.contact_name || client?.legal_name || '';
                this.mobile = unit.site_contact_phone || client?.phone || '';
                this.email = client?.email || '';
                this.populatedSource = { type: 'unit', name: unit.name };
            } else if (client) {
                this.contactName = client.contact_name || client.legal_name || '';
                this.mobile = client.phone || '';
                this.email = client.email || '';
                this.populatedSource = { type: 'client', name: client.legal_name };
            } else {
                this.contactName = '';
                this.mobile = '';
                this.email = '';
                this.populatedSource = null;
            }

            if (includeProduct) {
                this.productName = unit?.product_name || '';
            }
        },

        selectClient(client) {
            if (this.locked) return;
            this.clientId = String(client.id);
            this.clientQuery = '';
            this.clientDropdownOpen = false;
            this.unitId = '';
            this.syncUnitsFromCache();
            this.applyContactFromSelection(true);
            this.syncServiceSelection();
            this.fetchUnitsForClient(client.id, false);
        },

        clearClient() {
            if (this.locked) return;
            this.clientId = '';
            this.unitId = '';
            this.clientUnits = [];
            this.clientQuery = '';
            this.applyContactFromSelection(true);
            this.syncServiceSelection();
        },

        syncUnitsFromCache() {
            if (! this.clientId) {
                this.clientUnits = [];
                return;
            }
            this.clientUnits = this.allUnits.filter((u) => String(u.client_id) === String(this.clientId));
        },

        async fetchUnitsForClient(clientId, preserveSelection) {
            const url = config.clientUnitsUrlTemplate.replace('__CLIENT__', encodeURIComponent(clientId));
            const include = preserveSelection && this.unitId ? `?include_id=${encodeURIComponent(this.unitId)}` : '';
            this.unitsLoading = true;
            try {
                const res = await fetch(`${url}${include}`, {
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                });
                if (! res.ok) return;
                const payload = await res.json();
                this.clientUnits = payload.data || [];
                if (! preserveSelection && ! this.clientUnits.some((u) => String(u.id) === String(this.unitId))) {
                    this.unitId = '';
                }
                this.$nextTick(() => {
                    const unitSelect = document.getElementById('enquiry-unit');
                    if (unitSelect) {
                        unitSelect.value = this.unitId;
                    }
                });
                this.syncServiceSelection();
            } catch (e) {
            } finally {
                this.unitsLoading = false;
            }
        },

        onUnitChanged() {
            this.applyContactFromSelection(true);
        },

        onAgentQueryInput() {
            this.agentDropdownOpen = true;
            clearTimeout(this.agentSearchTimer);
            this.agentSearchTimer = setTimeout(() => this.searchAgentsRemote(), 200);
        },

        async searchAgentsRemote() {
            const q = this.agentQuery.trim();
            this.agentSearching = true;
            try {
                const res = await fetch(`${config.agentSearchUrl}?q=${encodeURIComponent(q)}`, {
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                });
                if (! res.ok) return;
                const payload = await res.json();
                const incoming = payload.data || [];
                const byId = new Map(this.agents.map((a) => [String(a.id), a]));
                incoming.forEach((item) => byId.set(String(item.id), item));
                this.agents = Array.from(byId.values());
            } catch (e) {
            } finally {
                this.agentSearching = false;
            }
        },

        selectAgent(agent) {
            this.agentId = String(agent.id);
            this.agentQuery = '';
            this.agentDropdownOpen = false;
        },

        openModal(type) {
            if (type === 'client') {
                this.clientErrors = {};
                this.clientForm = {
                    legal_name: '',
                    trade_name: '',
                    constitution: 'private_limited',
                    pan: '',
                    gstin: '',
                    contact_name: '',
                    phone: '',
                    email: '',
                    address_line: '',
                    city: '',
                    district: '',
                    state: 'Maharashtra',
                    pincode: '',
                    acknowledge_duplicate: false,
                };
            } else if (type === 'unit') {
                if (! this.clientId) return;
                this.unitErrors = {};
                this.unitForm = {
                    name: '',
                    industry_category: 'chemical',
                    activity: '',
                    product_name: '',
                    site_address_line: '',
                    site_village: '',
                    site_taluka: '',
                    site_district: this.selectedClient()?.district || '',
                    site_state: 'Maharashtra',
                    site_pincode: '',
                    site_contact_name: '',
                    site_contact_phone: '',
                    owner_name: '',
                };
            } else if (type === 'agent') {
                this.agentErrors = {};
                this.agentForm = {
                    name: '',
                    contact_name: '',
                    mobile: '',
                    alternate_mobile: '',
                    office_address: '',
                    email: '',
                    notes: '',
                };
            }
            this.modal = type;
        },

        async submitClient() {
            if (this.clientSaving) return;
            this.clientSaving = true;
            this.clientErrors = {};

            try {
                const body = { ...this.clientForm };
                if (body.acknowledge_duplicate) {
                    body.acknowledge_duplicate = 1;
                } else {
                    delete body.acknowledge_duplicate;
                }

                const res = await fetch(config.clientStoreUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': this.csrfToken(),
                    },
                    body: JSON.stringify(body),
                });

                const payload = await res.json().catch(() => ({}));

                if (res.status === 422) {
                    this.clientErrors = payload.errors || { _general: [payload.message || 'Validation failed.'] };
                    return;
                }

                if (! res.ok) {
                    this.clientErrors = { _general: [payload.message || 'Could not save client.'] };
                    return;
                }

                const created = payload.client;
                this.clients.unshift(created);
                this.selectClient(created);
                this.modal = null;
                this.$dispatch('notify', { message: payload.message || 'Client saved.' });
            } catch (e) {
                this.clientErrors = { _general: ['Network error. Please try again.'] };
            } finally {
                this.clientSaving = false;
            }
        },

        async submitUnit() {
            if (this.unitSaving || ! this.clientId) return;
            this.unitSaving = true;
            this.unitErrors = {};

            try {
                const url = config.unitStoreUrlTemplate.replace('__CLIENT__', encodeURIComponent(this.clientId));
                const res = await fetch(url, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': this.csrfToken(),
                    },
                    body: JSON.stringify(this.unitForm),
                });

                const payload = await res.json().catch(() => ({}));

                if (res.status === 422) {
                    this.unitErrors = payload.errors || { _general: [payload.message || 'Validation failed.'] };
                    return;
                }

                if (! res.ok) {
                    this.unitErrors = { _general: [payload.message || 'Could not save industry unit.'] };
                    return;
                }

                const created = payload.unit;
                this.allUnits.push(created);
                this.clientUnits.push(created);
                this.unitId = String(created.id);
                this.onUnitChanged();
                this.syncServiceSelection();
                this.modal = null;
                this.$dispatch('notify', { message: payload.message || 'Industry unit saved.' });
            } catch (e) {
                this.unitErrors = { _general: ['Network error. Please try again.'] };
            } finally {
                this.unitSaving = false;
            }
        },

        async submitAgent() {
            if (this.agentSaving) return;
            this.agentSaving = true;
            this.agentErrors = {};

            try {
                const res = await fetch(config.agentStoreUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': this.csrfToken(),
                    },
                    body: JSON.stringify(this.agentForm),
                });

                const payload = await res.json().catch(() => ({}));

                if (res.status === 422) {
                    this.agentErrors = payload.errors || { _general: [payload.message || 'Validation failed.'] };
                    return;
                }

                if (! res.ok) {
                    this.agentErrors = { _general: [payload.message || 'Could not save agent.'] };
                    return;
                }

                const created = payload.agent;
                this.agents.unshift(created);
                this.agentInvolved = true;
                this.selectAgent(created);
                this.modal = null;
                this.$dispatch('notify', { message: payload.message || 'Agent saved.' });
            } catch (e) {
                this.agentErrors = { _general: ['Network error. Please try again.'] };
            } finally {
                this.agentSaving = false;
            }
        },
    };
};
</script>

<div
    x-data="enquiryFormWorkspace({
        locked: @js($locked),
        clients: @js($clientItems),
        units: @js($unitItems),
        agents: @js($agentItems),
        services: @js($serviceItems),
        initialClientId: @js($selectedClientId),
        initialUnitId: @js($selectedUnitId),
        initialServiceId: @js($selectedServiceId),
        initialAgentId: @js($selectedAgentId),
        initialAgentInvolved: @js($agentInvolved),
        initialOfficialInvolved: @js($officialInvolved),
        initialFollowUpAgent: @js($followUpAgent),
        initialFollowUpOfficial: @js($followUpOfficial),
        initialFollowUpClient: @js($followUpClient),
        initialContactName: @js((string) old('contact_name', $enquiry->contact_name)),
        initialMobile: @js((string) old('mobile', $enquiry->mobile)),
        initialEmail: @js((string) old('email', $enquiry->email)),
        initialProductName: @js((string) old('product_name', $enquiry->product_name)),
        clientSearchUrl: @js(route($portal.'.clients.search')),
        clientStoreUrl: @js(route($portal.'.clients.store')),
        clientUnitsUrlTemplate: @js(route($portal.'.clients.units.options', ['client' => '__CLIENT__'])),
        unitStoreUrlTemplate: @js(route($portal.'.clients.units.store', ['client' => '__CLIENT__'])),
        agentSearchUrl: @js(route($portal.'.agents.search')),
        agentStoreUrl: @js(route($portal.'.agents.store')),
    })"
>
    <form
        method="post"
        action="{{ $enquiry->exists ? route($portal.'.enquiries.update', $enquiry) : route($portal.'.enquiries.store') }}"
        class="grid gap-5"
        @submit="if (submitting) { $event.preventDefault(); return; } submitting = true;"
    >
        @csrf
        @if ($enquiry->exists)
            @method('PUT')
        @endif

        @if ($errors->any())
            <x-ui.alert tone="danger">{{ __('ui.clients.fix_errors') }}</x-ui.alert>
        @endif

        {{-- SECTION A: CLIENT SELECTION --}}
        <x-ui.card class="p-5">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-line pb-3">
                <div>
                    <h2 class="text-sm font-semibold text-ink">{{ __('ui.enquiries.section_client') }}</h2>
                    <p class="mt-0.5 text-xs text-muted">{{ __('ui.enquiries.search_client') }}</p>
                </div>
                @if ($canCreateClient && ! $locked)
                    <x-ui.button type="button" variant="secondary" size="sm" @click="openModal('client')">
                        {{ __('ui.enquiries.create_client_btn') }}
                    </x-ui.button>
                @endif
            </div>

            <div class="mt-4 grid gap-4">
                <input type="hidden" name="client_id" :value="clientId">

                <div class="relative" @click.outside="clientDropdownOpen = false">
                    <label for="enquiry-client-search" class="mb-1.5 block text-sm font-medium text-ink">
                        {{ __('ui.enquiries.client') }}
                    </label>
                    <div class="flex gap-2">
                        <div class="relative flex-1">
                            <input
                                id="enquiry-client-search"
                                type="text"
                                x-model="clientQuery"
                                @focus="if (!locked) clientDropdownOpen = true"
                                @input="onClientQueryInput()"
                                :disabled="locked"
                                :placeholder="selectedClient() ? selectedClient().legal_name : @js(__('ui.enquiries.search_client'))"
                                autocomplete="off"
                                class="block w-full rounded-md border bg-white px-3 py-2 text-sm text-ink placeholder:text-muted focus:border-forest-700 focus:outline-none focus:ring-2 focus:ring-forest-700/20 disabled:bg-canvas {{ $errors->has('client_id') ? 'border-red-700' : 'border-line' }}"
                            >
                            <div
                                x-show="clientDropdownOpen && !locked"
                                x-cloak
                                class="absolute left-0 right-0 z-30 mt-1 max-h-64 overflow-y-auto rounded-md border border-line bg-white shadow-lg"
                            >
                                <div x-show="clientSearching" class="px-3 py-2 text-xs text-muted">Searching...</div>
                                <template x-for="client in filteredClients()" :key="client.id">
                                    <button
                                        type="button"
                                        @click="selectClient(client)"
                                        class="flex w-full flex-col items-start border-b border-line/50 px-3 py-2 text-left text-sm hover:bg-forest-50 last:border-b-0"
                                    >
                                        <span class="font-medium text-ink" x-text="client.legal_name"></span>
                                        <span class="text-xs text-muted">
                                            <span x-show="client.phone" x-text="client.phone"></span>
                                            <span x-show="client.gstin" x-text="' · GSTIN: ' + client.gstin"></span>
                                            <span x-show="client.pan" x-text="' · PAN: ' + client.pan"></span>
                                            <span x-show="client.district" x-text="' · ' + client.district"></span>
                                        </span>
                                    </button>
                                </template>
                                <div x-show="!clientSearching && filteredClients().length === 0" class="px-3 py-2.5 text-xs text-muted">
                                    {{ __('ui.clients.empty') }}
                                </div>
                            </div>
                        </div>
                        <button
                            type="button"
                            x-show="clientId && !locked"
                            x-cloak
                            @click="clearClient()"
                            class="rounded-md border border-line bg-white px-3 py-2 text-xs font-medium text-muted hover:bg-canvas hover:text-ink"
                        >
                            {{ __('ui.enquiries.cancel') }}
                        </button>
                    </div>
                    @error('client_id')
                        <p class="mt-1.5 text-sm text-red-700">{{ $message }}</p>
                    @enderror
                </div>

                <template x-if="selectedClient()">
                    <div class="rounded-md border border-line bg-canvas px-4 py-3 text-sm">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div>
                                <p class="font-semibold text-ink" x-text="selectedClient().legal_name"></p>
                                <p class="text-xs text-muted" x-show="selectedClient().trade_name" x-text="selectedClient().trade_name"></p>
                            </div>
                            <span class="text-xs text-muted" x-show="selectedClient().district" x-text="[selectedClient().city, selectedClient().district].filter(Boolean).join(', ')"></span>
                        </div>
                        <div class="mt-2 flex flex-wrap gap-x-5 gap-y-1 text-xs text-muted">
                            <span x-show="selectedClient().contact_name">{{ __('ui.clients.contact_name') }}: <strong class="text-ink" x-text="selectedClient().contact_name"></strong></span>
                            <span x-show="selectedClient().phone">{{ __('ui.clients.phone') }}: <strong class="text-ink" x-text="selectedClient().phone"></strong></span>
                            <span x-show="selectedClient().pan">{{ __('ui.clients.pan') }}: <strong class="text-ink" x-text="selectedClient().pan"></strong></span>
                            <span x-show="selectedClient().gstin">{{ __('ui.clients.gstin') }}: <strong class="text-ink" x-text="selectedClient().gstin"></strong></span>
                        </div>
                    </div>
                </template>
            </div>
        </x-ui.card>

        {{-- SECTION B: INDUSTRY UNIT SELECTION --}}
        <x-ui.card class="p-5">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-line pb-3">
                <div>
                    <h2 class="text-sm font-semibold text-ink">{{ __('ui.enquiries.section_unit') }}</h2>
                    <p class="mt-0.5 text-xs text-muted">{{ __('ui.enquiries.select_unit_hint') }}</p>
                </div>
                @if ($canCreateUnit && ! $locked)
                    <x-ui.button
                        type="button"
                        variant="secondary"
                        size="sm"
                        x-bind:disabled="!clientId"
                        @click="openModal('unit')"
                    >
                        {{ __('ui.enquiries.add_unit_btn') }}
                    </x-ui.button>
                @endif
            </div>

            <div class="mt-4">
                <template x-if="!clientId">
                    <p class="rounded-md border border-dashed border-line bg-canvas px-4 py-3 text-sm text-muted">
                        {{ __('ui.units.select_client_first') }}
                    </p>
                </template>

                <div x-show="clientId" x-cloak class="grid gap-3">
                    <div>
                        <label for="enquiry-unit" class="mb-1.5 block text-sm font-medium text-ink">
                            {{ __('ui.enquiries.unit') }}
                        </label>
                        <select
                            id="enquiry-unit"
                            name="industry_unit_id"
                            x-model="unitId"
                            @change="onUnitChanged()"
                            :disabled="locked"
                            class="block w-full rounded-md border bg-white px-3 py-2 text-sm text-ink focus:border-forest-700 focus:outline-none focus:ring-2 focus:ring-forest-700/20 disabled:bg-canvas {{ $errors->has('industry_unit_id') ? 'border-red-700' : 'border-line' }}"
                        >
                            <option value="">{{ __('ui.enquiries.no_unit') }}</option>
                            <template x-for="unit in clientUnits" :key="unit.id">
                                <option
                                    :value="String(unit.id)"
                                    :selected="String(unit.id) === String(unitId)"
                                    x-text="unit.name + (unit.site_district ? ' — ' + unit.site_district : '') + (unit.industry_category_label ? ' (' + unit.industry_category_label + ')' : '')"
                                ></option>
                            </template>
                        </select>
                        @if ($locked)
                            <input type="hidden" name="industry_unit_id" :value="unitId">
                        @endif
                        @error('industry_unit_id')
                            <p class="mt-1.5 text-sm text-red-700">{{ $message }}</p>
                        @enderror
                        <p x-show="!unitsLoading && clientUnits.length === 0" class="mt-2 text-xs text-amber-800">
                            {{ __('ui.enquiries.no_units_for_client') }}
                        </p>
                    </div>

                    <template x-if="selectedUnit()">
                        <div class="rounded-md border border-line bg-canvas px-4 py-3 text-xs text-muted">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span class="text-sm font-semibold text-ink" x-text="selectedUnit().name"></span>
                                <span class="rounded bg-forest-100 px-2 py-0.5 text-xs font-medium text-forest-800" x-text="selectedUnit().industry_category_label"></span>
                            </div>
                            <p class="mt-1" x-text="[selectedUnit().site_address_line, selectedUnit().site_village, selectedUnit().site_taluka, selectedUnit().site_district, selectedUnit().site_pincode].filter(Boolean).join(', ')"></p>
                            <div class="mt-2 flex flex-wrap gap-x-5 gap-y-1">
                                <span x-show="selectedUnit().product_name">{{ __('ui.units.product_name') }}: <strong class="text-ink" x-text="selectedUnit().product_name"></strong></span>
                                <span x-show="selectedUnit().owner_name || selectedUnit().site_contact_name">{{ __('ui.units.owner_name') }}: <strong class="text-ink" x-text="selectedUnit().owner_name || selectedUnit().site_contact_name"></strong></span>
                                <span x-show="selectedUnit().site_contact_phone">{{ __('ui.units.contact_phone') }}: <strong class="text-ink" x-text="selectedUnit().site_contact_phone"></strong></span>
                            </div>
                        </div>
                    </template>
                </div>
            </div>
        </x-ui.card>

        {{-- SECTION C & D: AGENT & OFFICIAL PERSON INVOLVEMENT --}}
        <div class="grid gap-5 lg:grid-cols-2">
            {{-- SECTION C: AGENT INVOLVEMENT --}}
            <x-ui.card class="p-5">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line pb-3">
                    <h2 class="text-sm font-semibold text-ink">{{ __('ui.enquiries.section_agent') }}</h2>
                    @if ($canCreateAgent)
                        <x-ui.button type="button" variant="secondary" size="xs" x-show="agentInvolved" x-cloak @click="openModal('agent')">
                            {{ __('ui.enquiries.create_agent_btn') }}
                        </x-ui.button>
                    @endif
                </div>

                <div class="mt-4 space-y-4">
                    <div>
                        <p class="mb-2 text-sm font-medium text-ink">{{ __('ui.enquiries.agent_involved_question') }}</p>
                        <input type="hidden" name="agent_involved" :value="agentInvolved ? '1' : '0'">
                        <div class="inline-flex rounded-md border border-line bg-canvas p-0.5">
                            <button
                                type="button"
                                @click="agentInvolved = false"
                                :class="!agentInvolved ? 'bg-forest-700 text-white shadow-xs' : 'text-ink hover:bg-white'"
                                class="rounded px-3.5 py-1.5 text-xs font-medium transition-colors"
                            >
                                {{ __('ui.enquiries.no') }}
                            </button>
                            <button
                                type="button"
                                @click="agentInvolved = true"
                                :class="agentInvolved ? 'bg-forest-700 text-white shadow-xs' : 'text-ink hover:bg-white'"
                                class="rounded px-3.5 py-1.5 text-xs font-medium transition-colors"
                            >
                                {{ __('ui.enquiries.yes') }}
                            </button>
                        </div>
                    </div>

                    <div x-show="!agentInvolved" class="rounded-md border border-line bg-canvas px-3 py-2 text-xs text-muted">
                        {{ __('ui.enquiries.direct_client_note') }}
                    </div>

                    <div x-show="agentInvolved" x-cloak class="space-y-3">
                        <input type="hidden" name="agent_id" :value="agentInvolved ? agentId : ''">

                        <div class="relative" @click.outside="agentDropdownOpen = false">
                            <label for="enquiry-agent-search" class="mb-1.5 block text-sm font-medium text-ink">
                                {{ __('ui.enquiries.agent') }} <span class="text-red-700">*</span>
                            </label>
                            <input
                                id="enquiry-agent-search"
                                type="text"
                                x-model="agentQuery"
                                @focus="agentDropdownOpen = true"
                                @input="onAgentQueryInput()"
                                :placeholder="selectedAgent() ? selectedAgent().name : @js(__('ui.enquiries.search_agent'))"
                                autocomplete="off"
                                class="block w-full rounded-md border bg-white px-3 py-2 text-sm text-ink placeholder:text-muted focus:border-forest-700 focus:outline-none focus:ring-2 focus:ring-forest-700/20 {{ $errors->has('agent_id') ? 'border-red-700' : 'border-line' }}"
                            >
                            <div
                                x-show="agentDropdownOpen"
                                x-cloak
                                class="absolute left-0 right-0 z-30 mt-1 max-h-56 overflow-y-auto rounded-md border border-line bg-white shadow-lg"
                            >
                                <div x-show="agentSearching" class="px-3 py-2 text-xs text-muted">Searching...</div>
                                <template x-for="agent in filteredAgents()" :key="agent.id">
                                    <button
                                        type="button"
                                        @click="selectAgent(agent)"
                                        class="flex w-full items-center justify-between gap-2 border-b border-line/50 px-3 py-2 text-left text-sm hover:bg-forest-50 last:border-b-0"
                                    >
                                        <div>
                                            <span class="font-medium text-ink" x-text="agent.name"></span>
                                            <p class="text-xs text-muted">
                                                <span x-show="agent.contact_name" x-text="agent.contact_name + ' · '"></span>
                                                <span x-text="agent.mobile || '—'"></span>
                                            </p>
                                        </div>
                                        <span
                                            class="rounded px-1.5 py-0.5 text-[11px] font-medium"
                                            :class="agent.status === 'active' ? 'bg-green-100 text-green-800' : 'bg-stone-100 text-stone-700'"
                                            x-text="agent.status_label"
                                        ></span>
                                    </button>
                                </template>
                                <div x-show="!agentSearching && filteredAgents().length === 0" class="px-3 py-2 text-xs text-muted">
                                    {{ __('filing.agents_empty') }}
                                </div>
                            </div>
                            @error('agent_id')
                                <p class="mt-1.5 text-sm text-red-700">{{ $message }}</p>
                            @enderror
                        </div>

                        <template x-if="selectedAgent()">
                            <div class="rounded-md border border-line bg-canvas px-3 py-2.5 text-xs text-muted">
                                <p class="text-sm font-semibold text-ink" x-text="selectedAgent().name"></p>
                                <p class="mt-1">
                                    <span x-show="selectedAgent().contact_name" x-text="selectedAgent().contact_name + ' · '"></span>
                                    <span x-text="selectedAgent().mobile"></span>
                                    <span x-show="selectedAgent().email" x-text="' · ' + selectedAgent().email"></span>
                                </p>
                            </div>
                        </template>
                    </div>
                </div>
            </x-ui.card>

            {{-- SECTION D: OFFICIAL PERSON INVOLVEMENT --}}
            <x-ui.card class="p-5">
                <div class="border-b border-line pb-3">
                    <h2 class="text-sm font-semibold text-ink">{{ __('ui.enquiries.section_official') }}</h2>
                </div>

                <div class="mt-4 space-y-4">
                    <div>
                        <p class="mb-2 text-sm font-medium text-ink">{{ __('ui.enquiries.official_involved_question') }}</p>
                        <input type="hidden" name="official_person_involved" :value="officialInvolved ? '1' : '0'">
                        <div class="inline-flex rounded-md border border-line bg-canvas p-0.5">
                            <button
                                type="button"
                                @click="officialInvolved = false"
                                :class="!officialInvolved ? 'bg-forest-700 text-white shadow-xs' : 'text-ink hover:bg-white'"
                                class="rounded px-3.5 py-1.5 text-xs font-medium transition-colors"
                            >
                                {{ __('ui.enquiries.no') }}
                            </button>
                            <button
                                type="button"
                                @click="officialInvolved = true"
                                :class="officialInvolved ? 'bg-forest-700 text-white shadow-xs' : 'text-ink hover:bg-white'"
                                class="rounded px-3.5 py-1.5 text-xs font-medium transition-colors"
                            >
                                {{ __('ui.enquiries.yes') }}
                            </button>
                        </div>
                    </div>

                    <div x-show="officialInvolved" x-cloak class="grid gap-3 sm:grid-cols-2">
                        <x-ui.input
                            id="official_person_name"
                            name="official_person_name"
                            :label="__('ui.enquiries.official_person_name')"
                            :value="old('official_person_name', $enquiry->official_person_name)"
                            x-bind:required="officialInvolved"
                            x-bind:disabled="!officialInvolved"
                            :error="$errors->first('official_person_name')"
                        />
                        <x-ui.input
                            id="official_person_mobile"
                            name="official_person_mobile"
                            :label="__('ui.enquiries.official_person_mobile')"
                            :value="old('official_person_mobile', $enquiry->official_person_mobile)"
                            x-bind:required="officialInvolved"
                            x-bind:disabled="!officialInvolved"
                            :error="$errors->first('official_person_mobile')"
                        />
                        <x-ui.input
                            id="official_person_designation"
                            name="official_person_designation"
                            :label="__('ui.enquiries.official_person_designation')"
                            :value="old('official_person_designation', $enquiry->official_person_designation)"
                            x-bind:disabled="!officialInvolved"
                            :error="$errors->first('official_person_designation')"
                        />
                        <x-ui.input
                            id="official_person_email"
                            type="email"
                            name="official_person_email"
                            :label="__('ui.enquiries.official_person_email')"
                            :value="old('official_person_email', $enquiry->official_person_email)"
                            x-bind:disabled="!officialInvolved"
                            :error="$errors->first('official_person_email')"
                        />
                        <div class="sm:col-span-2">
                            <x-ui.input
                                id="official_person_address"
                                name="official_person_address"
                                :label="__('ui.enquiries.official_person_address')"
                                :value="old('official_person_address', $enquiry->official_person_address)"
                                x-bind:disabled="!officialInvolved"
                                :error="$errors->first('official_person_address')"
                            />
                        </div>
                    </div>
                </div>
            </x-ui.card>
        </div>

        {{-- FOLLOW-UP RECIPIENTS --}}
        <x-ui.card class="p-5">
            <div class="border-b border-line pb-3">
                <h2 class="text-sm font-semibold text-ink">{{ __('ui.enquiries.section_contact_preference') }}</h2>
                <p class="mt-0.5 text-xs text-muted">{{ __('ui.enquiries.contact_preference_hint') }}</p>
            </div>
            <input type="hidden" name="follow_up_recipients_submitted" value="1">
            <div class="mt-4 flex flex-wrap gap-3">
                <label
                    x-show="hasActiveSelectedAgent()"
                    x-cloak
                    class="flex cursor-pointer items-center gap-2.5 rounded-md border px-3.5 py-2.5 text-sm transition-colors"
                    :class="followUpAgent ? 'border-forest-700 bg-forest-50 text-forest-900 font-medium' : 'border-line bg-white text-ink hover:bg-canvas'"
                >
                    <input
                        type="checkbox"
                        name="follow_up_agent"
                        value="1"
                        x-model="followUpAgent"
                        x-bind:disabled="!hasActiveSelectedAgent()"
                        class="rounded border-line text-forest-700 focus:ring-forest-700"
                    >
                    <span>{{ __('ui.enquiries.recipient_roles.agent') }}</span>
                </label>

                <label
                    x-show="officialInvolved"
                    x-cloak
                    class="flex cursor-pointer items-center gap-2.5 rounded-md border px-3.5 py-2.5 text-sm transition-colors"
                    :class="followUpOfficial ? 'border-forest-700 bg-forest-50 text-forest-900 font-medium' : 'border-line bg-white text-ink hover:bg-canvas'"
                >
                    <input
                        type="checkbox"
                        name="follow_up_official_person"
                        value="1"
                        x-model="followUpOfficial"
                        x-bind:disabled="!officialInvolved"
                        class="rounded border-line text-forest-700 focus:ring-forest-700"
                    >
                    <span>{{ __('ui.enquiries.recipient_roles.official_person') }}</span>
                </label>

                <label
                    class="flex cursor-pointer items-center gap-2.5 rounded-md border px-3.5 py-2.5 text-sm transition-colors"
                    :class="followUpClient ? 'border-forest-700 bg-forest-50 text-forest-900 font-medium' : 'border-line bg-white text-ink hover:bg-canvas'"
                >
                    <input
                        type="checkbox"
                        name="follow_up_client"
                        value="1"
                        x-model="followUpClient"
                        class="rounded border-line text-forest-700 focus:ring-forest-700"
                    >
                    <span>{{ __('ui.enquiries.recipient_roles.client') }}</span>
                </label>
            </div>
            <p x-show="agentInvolved && agentId && !hasActiveSelectedAgent()" x-cloak class="mt-2 text-xs text-amber-800">
                {{ __('ui.enquiries.recipient_inactive_agent_excluded') }}
            </p>
            @foreach (['follow_up_recipients', 'follow_up_agent', 'follow_up_official_person', 'follow_up_client'] as $recipientErrorKey)
                @error($recipientErrorKey)
                    <p class="mt-2 text-sm text-red-700">{{ $message }}</p>
                @enderror
            @endforeach
        </x-ui.card>

        {{-- SECTION E: ENQUIRY INFORMATION --}}
        <x-ui.card class="p-5">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line pb-3">
                <div>
                    <h2 class="text-sm font-semibold text-ink">{{ __('ui.enquiries.section_enquiry') }}</h2>
                    <p x-show="clientId || populatedSource" x-cloak class="mt-0.5 text-xs text-muted">
                        <template x-if="populatedSource">
                            <span class="mr-1.5 inline-flex items-center rounded bg-forest-50 px-2 py-0.5 font-medium text-forest-800">
                                <span x-show="populatedSource.type === 'unit'">{{ __('ui.enquiries.populated_from_unit') }}&nbsp;<strong x-text="populatedSource.name"></strong></span>
                                <span x-show="populatedSource.type === 'client'">{{ __('ui.enquiries.populated_from_client') }}&nbsp;<strong x-text="populatedSource.name"></strong></span>
                            </span>
                        </template>
                        <span>{{ __('ui.enquiries.populated_hint') }}</span>
                    </p>
                </div>
                <span class="rounded bg-canvas px-2.5 py-1 text-xs font-medium text-muted">
                    {{ __('ui.enquiries.file_id') }}:
                    <strong class="font-mono text-ink">{{ $enquiry->exists ? $enquiry->displayIdentifier() : __('ui.enquiries.auto_file_id', ['default' => 'Auto-generated File ID']) }}</strong>
                </span>
            </div>

            <div class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <x-ui.input id="enquiry-date" type="date" name="enquiry_date" :label="__('ui.enquiries.date')" :value="$date" required :error="$errors->first('enquiry_date')" />
                <x-ui.select id="enquiry-source" name="source" :label="__('ui.enquiries.source')" required :error="$errors->first('source')">
                    @foreach (\App\Enums\EnquirySource::cases() as $option)
                        <option value="{{ $option->value }}" @selected(old('source', $enquiry->source?->value) === $option->value)>{{ $option->label() }}</option>
                    @endforeach
                </x-ui.select>
                <x-ui.select id="enquiry-assignee" name="assigned_to" :label="__('ui.enquiries.assignee')" :error="$errors->first('assigned_to')">
                    <option value="">{{ __('ui.enquiries.unassigned') }}</option>
                    @foreach ($staff as $person)
                        <option value="{{ $person->id }}" @selected((string) old('assigned_to', $enquiry->assigned_to) === (string) $person->id)>{{ $person->name }}</option>
                    @endforeach
                </x-ui.select>

                <div>
                    <label for="enquiry-contact" class="mb-1.5 block text-sm font-medium text-ink">
                        {{ __('ui.enquiries.contact') }} <span class="text-red-700">*</span>
                    </label>
                    <input
                        id="enquiry-contact"
                        type="text"
                        name="contact_name"
                        x-model="contactName"
                        required
                        class="block w-full rounded-md border bg-white px-3 py-2 text-sm text-ink focus:border-forest-700 focus:outline-none focus:ring-2 focus:ring-forest-700/20 {{ $errors->has('contact_name') ? 'border-red-700' : 'border-line' }}"
                    >
                    @error('contact_name')
                        <p class="mt-1.5 text-sm text-red-700">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="enquiry-mobile" class="mb-1.5 block text-sm font-medium text-ink">
                        {{ __('ui.enquiries.mobile') }} <span class="text-red-700">*</span>
                    </label>
                    <input
                        id="enquiry-mobile"
                        type="text"
                        name="mobile"
                        x-model="mobile"
                        required
                        class="block w-full rounded-md border bg-white px-3 py-2 text-sm text-ink focus:border-forest-700 focus:outline-none focus:ring-2 focus:ring-forest-700/20 {{ $errors->has('mobile') ? 'border-red-700' : 'border-line' }}"
                    >
                    @error('mobile')
                        <p class="mt-1.5 text-sm text-red-700">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="enquiry-email" class="mb-1.5 block text-sm font-medium text-ink">
                        {{ __('ui.enquiries.email') }}
                    </label>
                    <input
                        id="enquiry-email"
                        type="email"
                        name="email"
                        x-model="email"
                        class="block w-full rounded-md border bg-white px-3 py-2 text-sm text-ink focus:border-forest-700 focus:outline-none focus:ring-2 focus:ring-forest-700/20 {{ $errors->has('email') ? 'border-red-700' : 'border-line' }}"
                    >
                    @error('email')
                        <p class="mt-1.5 text-sm text-red-700">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="enquiry-service" class="mb-1.5 block text-sm font-medium text-ink">
                        {{ __('ui.enquiries.service') }}
                    </label>
                    <select
                        id="enquiry-service"
                        name="service_id"
                        x-model="serviceId"
                        :disabled="locked"
                        class="block w-full rounded-md border bg-white px-3 py-2 text-sm text-ink focus:border-forest-700 focus:outline-none focus:ring-2 focus:ring-forest-700/20 disabled:bg-canvas {{ $errors->has('service_id') ? 'border-red-700' : 'border-line' }}"
                    >
                        <option value="">{{ __('ui.enquiries.no_service') }}</option>
                        <template x-for="service in filteredServices()" :key="service.id">
                            <option
                                :value="String(service.id)"
                                :selected="String(service.id) === String(serviceId)"
                                x-text="service.code + ' — ' + service.name"
                            ></option>
                        </template>
                    </select>
                    @if ($locked)
                        <input type="hidden" name="service_id" :value="serviceId">
                    @endif
                    <p x-show="selectedUnit() && filteredServices().length > 0" x-cloak class="mt-1 text-xs text-muted">
                        {{ __('ui.enquiries.filtered_services_hint') }} <strong x-text="selectedUnit()?.industry_category_label"></strong>
                    </p>
                    <p x-show="selectedUnit() && filteredServices().length === 0" x-cloak class="mt-1 text-xs text-amber-800">
                        {{ __('ui.enquiries.no_eligible_services') }}
                    </p>
                    @error('service_id')
                        <p class="mt-1.5 text-sm text-red-700">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="enquiry-product-name" class="mb-1.5 block text-sm font-medium text-ink">
                        {{ __('ui.enquiries.product_name') }}
                    </label>
                    <input
                        id="enquiry-product-name"
                        type="text"
                        name="product_name"
                        x-model="productName"
                        class="block w-full rounded-md border bg-white px-3 py-2 text-sm text-ink focus:border-forest-700 focus:outline-none focus:ring-2 focus:ring-forest-700/20 {{ $errors->has('product_name') ? 'border-red-700' : 'border-line' }}"
                    >
                    @error('product_name')
                        <p class="mt-1.5 text-sm text-red-700">{{ $message }}</p>
                    @enderror
                </div>

                <x-ui.input id="enquiry-next-follow-up" type="date" name="next_follow_up_on" :label="__('ui.enquiries.next_follow_up')" :value="old('next_follow_up_on', $enquiry->next_follow_up_on?->format('Y-m-d'))" :error="$errors->first('next_follow_up_on')" />
            </div>

            <div class="mt-4 grid gap-4 sm:grid-cols-2">
                <x-ui.textarea id="enquiry-requirement" name="requirement" :label="__('ui.enquiries.requirement')" required :error="$errors->first('requirement')">{{ old('requirement', $enquiry->requirement) }}</x-ui.textarea>
                <x-ui.textarea id="enquiry-notes" name="internal_notes" :label="__('ui.enquiries.notes')" :error="$errors->first('internal_notes')">{{ old('internal_notes', $enquiry->internal_notes) }}</x-ui.textarea>
            </div>

            @if ($locked)
                <p class="mt-3 text-sm text-muted">{{ __('ui.enquiries.locked_hint') }}</p>
            @endif
        </x-ui.card>

        <div class="flex items-center gap-3">
            <x-ui.button ::disabled="submitting">
                <span x-show="!submitting">{{ $enquiry->exists ? __('ui.enquiries.save') : __('ui.enquiries.create') }}</span>
                <span x-show="submitting" x-cloak>{{ __('ui.enquiries.save') }}...</span>
            </x-ui.button>
            <a href="{{ $enquiry->exists ? route($portal.'.enquiries.show', $enquiry) : route($portal.'.enquiries.index') }}" class="text-sm text-muted hover:underline">{{ __('ui.enquiries.cancel') }}</a>
        </div>
    </form>

    {{-- INLINE MODAL: CREATE NEW CLIENT --}}
    <div x-show="modal === 'client'" x-cloak @keydown.escape.window="if (modal === 'client') modal = null" class="fixed inset-0 z-[60] flex items-center justify-center p-4">
        <div class="fixed inset-0 bg-ink/40" @click="modal = null"></div>
        <div class="relative z-10 flex max-h-[90vh] w-full max-w-2xl flex-col overflow-hidden rounded-lg border border-line bg-white shadow-xl" role="dialog" aria-modal="true">
            <div class="flex items-center justify-between border-b border-line px-5 py-3">
                <h3 class="text-sm font-semibold text-ink">{{ __('ui.clients.create') }}</h3>
                <button type="button" @click="modal = null" class="inline-flex h-8 w-8 items-center justify-center rounded-md text-muted hover:bg-forest-50">
                    <x-ui.icon name="x" class="h-4 w-4" />
                </button>
            </div>
            <div class="min-h-0 flex-1 overflow-y-auto p-5 space-y-4">
                <template x-if="clientErrors._general">
                    <x-ui.alert tone="danger"><span x-text="clientErrors._general[0]"></span></x-ui.alert>
                </template>
                <template x-if="clientErrors.duplicate_name">
                    <x-ui.alert tone="warning">
                        <p x-text="clientErrors.duplicate_name[0]"></p>
                        <label class="mt-2 flex items-start gap-2 text-xs">
                            <input type="checkbox" x-model="clientForm.acknowledge_duplicate" class="mt-0.5">
                            <span>{{ __('ui.clients.acknowledge_duplicate') }}</span>
                        </label>
                    </x-ui.alert>
                </template>

                <div class="grid gap-3 sm:grid-cols-2">
                    <div>
                        <label class="mb-1 block text-xs font-medium text-ink">{{ __('ui.clients.legal_name') }} <span class="text-red-700">*</span></label>
                        <input type="text" x-model="clientForm.legal_name" class="block w-full rounded-md border border-line px-3 py-2 text-sm focus:border-forest-700 focus:outline-none">
                        <p x-show="clientErrors.legal_name" class="mt-1 text-xs text-red-700" x-text="clientErrors.legal_name?.[0]"></p>
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-ink">{{ __('ui.clients.trade_name') }}</label>
                        <input type="text" x-model="clientForm.trade_name" class="block w-full rounded-md border border-line px-3 py-2 text-sm focus:border-forest-700 focus:outline-none">
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-ink">{{ __('ui.clients.constitution') }} <span class="text-red-700">*</span></label>
                        <select x-model="clientForm.constitution" class="block w-full rounded-md border border-line px-3 py-2 text-sm focus:border-forest-700 focus:outline-none">
                            @foreach (\App\Enums\ClientConstitution::cases() as $constitution)
                                <option value="{{ $constitution->value }}">{{ $constitution->label() }}</option>
                            @endforeach
                        </select>
                        <p x-show="clientErrors.constitution" class="mt-1 text-xs text-red-700" x-text="clientErrors.constitution?.[0]"></p>
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-ink">{{ __('ui.clients.pan') }}</label>
                        <input type="text" maxlength="10" x-model="clientForm.pan" class="block w-full rounded-md border border-line px-3 py-2 text-sm uppercase focus:border-forest-700 focus:outline-none">
                        <p x-show="clientErrors.pan" class="mt-1 text-xs text-red-700" x-text="clientErrors.pan?.[0]"></p>
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-ink">{{ __('ui.clients.gstin') }}</label>
                        <input type="text" maxlength="15" x-model="clientForm.gstin" class="block w-full rounded-md border border-line px-3 py-2 text-sm uppercase focus:border-forest-700 focus:outline-none">
                        <p x-show="clientErrors.gstin" class="mt-1 text-xs text-red-700" x-text="clientErrors.gstin?.[0]"></p>
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-ink">{{ __('ui.clients.contact_name') }}</label>
                        <input type="text" x-model="clientForm.contact_name" class="block w-full rounded-md border border-line px-3 py-2 text-sm focus:border-forest-700 focus:outline-none">
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-ink">{{ __('ui.clients.phone') }}</label>
                        <input type="text" x-model="clientForm.phone" class="block w-full rounded-md border border-line px-3 py-2 text-sm focus:border-forest-700 focus:outline-none">
                        <p x-show="clientErrors.phone" class="mt-1 text-xs text-red-700" x-text="clientErrors.phone?.[0]"></p>
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-ink">{{ __('ui.clients.email') }}</label>
                        <input type="email" x-model="clientForm.email" class="block w-full rounded-md border border-line px-3 py-2 text-sm focus:border-forest-700 focus:outline-none">
                        <p x-show="clientErrors.email" class="mt-1 text-xs text-red-700" x-text="clientErrors.email?.[0]"></p>
                    </div>
                    <div class="sm:col-span-2">
                        <label class="mb-1 block text-xs font-medium text-ink">{{ __('ui.clients.address') }}</label>
                        <input type="text" x-model="clientForm.address_line" class="block w-full rounded-md border border-line px-3 py-2 text-sm focus:border-forest-700 focus:outline-none">
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-ink">{{ __('ui.clients.city') }}</label>
                        <input type="text" x-model="clientForm.city" class="block w-full rounded-md border border-line px-3 py-2 text-sm focus:border-forest-700 focus:outline-none">
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-ink">{{ __('ui.clients.district') }}</label>
                        <input type="text" x-model="clientForm.district" class="block w-full rounded-md border border-line px-3 py-2 text-sm focus:border-forest-700 focus:outline-none">
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-ink">{{ __('ui.clients.state') }} <span class="text-red-700">*</span></label>
                        <input type="text" x-model="clientForm.state" class="block w-full rounded-md border border-line px-3 py-2 text-sm focus:border-forest-700 focus:outline-none">
                        <p x-show="clientErrors.state" class="mt-1 text-xs text-red-700" x-text="clientErrors.state?.[0]"></p>
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-ink">{{ __('ui.clients.pincode') }}</label>
                        <input type="text" maxlength="6" x-model="clientForm.pincode" class="block w-full rounded-md border border-line px-3 py-2 text-sm focus:border-forest-700 focus:outline-none">
                        <p x-show="clientErrors.pincode" class="mt-1 text-xs text-red-700" x-text="clientErrors.pincode?.[0]"></p>
                    </div>
                </div>
            </div>
            <div class="flex items-center justify-end gap-2 border-t border-line px-5 py-3">
                <x-ui.button type="button" variant="secondary" @click="modal = null">{{ __('ui.clients.cancel') }}</x-ui.button>
                <x-ui.button type="button" @click="submitClient()" ::disabled="clientSaving">
                    <span x-show="!clientSaving">{{ __('ui.clients.save') }}</span>
                    <span x-show="clientSaving" x-cloak>{{ __('ui.clients.save') }}...</span>
                </x-ui.button>
            </div>
        </div>
    </div>

    {{-- INLINE MODAL: ADD NEW INDUSTRY UNIT --}}
    <div x-show="modal === 'unit'" x-cloak @keydown.escape.window="if (modal === 'unit') modal = null" class="fixed inset-0 z-[60] flex items-center justify-center p-4">
        <div class="fixed inset-0 bg-ink/40" @click="modal = null"></div>
        <div class="relative z-10 flex max-h-[90vh] w-full max-w-2xl flex-col overflow-hidden rounded-lg border border-line bg-white shadow-xl" role="dialog" aria-modal="true">
            <div class="flex items-center justify-between border-b border-line px-5 py-3">
                <div>
                    <h3 class="text-sm font-semibold text-ink">{{ __('ui.units.create') }}</h3>
                    <p class="text-xs text-muted" x-show="selectedClient()" x-text="selectedClient()?.legal_name"></p>
                </div>
                <button type="button" @click="modal = null" class="inline-flex h-8 w-8 items-center justify-center rounded-md text-muted hover:bg-forest-50">
                    <x-ui.icon name="x" class="h-4 w-4" />
                </button>
            </div>
            <div class="min-h-0 flex-1 overflow-y-auto p-5 space-y-4">
                <template x-if="unitErrors._general || unitErrors.client">
                    <x-ui.alert tone="danger"><span x-text="(unitErrors._general || unitErrors.client)[0]"></span></x-ui.alert>
                </template>
                <div class="grid gap-3 sm:grid-cols-2">
                    <div>
                        <label class="mb-1 block text-xs font-medium text-ink">{{ __('ui.units.name') }} <span class="text-red-700">*</span></label>
                        <input type="text" x-model="unitForm.name" class="block w-full rounded-md border border-line px-3 py-2 text-sm focus:border-forest-700 focus:outline-none">
                        <p x-show="unitErrors.name" class="mt-1 text-xs text-red-700" x-text="unitErrors.name?.[0]"></p>
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-ink">{{ __('ui.units.category') }} <span class="text-red-700">*</span></label>
                        <select x-model="unitForm.industry_category" class="block w-full rounded-md border border-line px-3 py-2 text-sm focus:border-forest-700 focus:outline-none">
                            @foreach (config('industries.categories', []) as $category)
                                <option value="{{ $category }}">{{ __('ui.units.categories.'.$category) }}</option>
                            @endforeach
                        </select>
                        <p x-show="unitErrors.industry_category" class="mt-1 text-xs text-red-700" x-text="unitErrors.industry_category?.[0]"></p>
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-ink">{{ __('ui.units.activity') }}</label>
                        <input type="text" x-model="unitForm.activity" class="block w-full rounded-md border border-line px-3 py-2 text-sm focus:border-forest-700 focus:outline-none">
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-ink">{{ __('ui.units.product_name') }}</label>
                        <input type="text" x-model="unitForm.product_name" class="block w-full rounded-md border border-line px-3 py-2 text-sm focus:border-forest-700 focus:outline-none">
                    </div>
                    <div class="sm:col-span-2">
                        <label class="mb-1 block text-xs font-medium text-ink">{{ __('ui.units.site_address') }} <span class="text-red-700">*</span></label>
                        <input type="text" x-model="unitForm.site_address_line" class="block w-full rounded-md border border-line px-3 py-2 text-sm focus:border-forest-700 focus:outline-none">
                        <p x-show="unitErrors.site_address_line" class="mt-1 text-xs text-red-700" x-text="unitErrors.site_address_line?.[0]"></p>
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-ink">{{ __('ui.units.village') }}</label>
                        <input type="text" x-model="unitForm.site_village" class="block w-full rounded-md border border-line px-3 py-2 text-sm focus:border-forest-700 focus:outline-none">
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-ink">{{ __('ui.units.taluka') }}</label>
                        <input type="text" x-model="unitForm.site_taluka" class="block w-full rounded-md border border-line px-3 py-2 text-sm focus:border-forest-700 focus:outline-none">
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-ink">{{ __('ui.units.district') }} <span class="text-red-700">*</span></label>
                        <input type="text" x-model="unitForm.site_district" class="block w-full rounded-md border border-line px-3 py-2 text-sm focus:border-forest-700 focus:outline-none">
                        <p x-show="unitErrors.site_district" class="mt-1 text-xs text-red-700" x-text="unitErrors.site_district?.[0]"></p>
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-ink">{{ __('ui.units.state') }} <span class="text-red-700">*</span></label>
                        <input type="text" x-model="unitForm.site_state" class="block w-full rounded-md border border-line px-3 py-2 text-sm focus:border-forest-700 focus:outline-none">
                        <p x-show="unitErrors.site_state" class="mt-1 text-xs text-red-700" x-text="unitErrors.site_state?.[0]"></p>
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-ink">{{ __('ui.units.pincode') }} <span class="text-red-700">*</span></label>
                        <input type="text" maxlength="6" x-model="unitForm.site_pincode" class="block w-full rounded-md border border-line px-3 py-2 text-sm focus:border-forest-700 focus:outline-none">
                        <p x-show="unitErrors.site_pincode" class="mt-1 text-xs text-red-700" x-text="unitErrors.site_pincode?.[0]"></p>
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-ink">{{ __('ui.units.owner_name') }}</label>
                        <input type="text" x-model="unitForm.owner_name" class="block w-full rounded-md border border-line px-3 py-2 text-sm focus:border-forest-700 focus:outline-none">
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-ink">{{ __('ui.units.contact_phone') }}</label>
                        <input type="text" x-model="unitForm.site_contact_phone" class="block w-full rounded-md border border-line px-3 py-2 text-sm focus:border-forest-700 focus:outline-none">
                        <p x-show="unitErrors.site_contact_phone" class="mt-1 text-xs text-red-700" x-text="unitErrors.site_contact_phone?.[0]"></p>
                    </div>
                </div>
            </div>
            <div class="flex items-center justify-end gap-2 border-t border-line px-5 py-3">
                <x-ui.button type="button" variant="secondary" @click="modal = null">{{ __('ui.clients.cancel') }}</x-ui.button>
                <x-ui.button type="button" @click="submitUnit()" ::disabled="unitSaving">
                    <span x-show="!unitSaving">{{ __('ui.units.save') }}</span>
                    <span x-show="unitSaving" x-cloak>{{ __('ui.units.save') }}...</span>
                </x-ui.button>
            </div>
        </div>
    </div>

    {{-- INLINE MODAL: CREATE NEW AGENT --}}
    <div x-show="modal === 'agent'" x-cloak @keydown.escape.window="if (modal === 'agent') modal = null" class="fixed inset-0 z-[60] flex items-center justify-center p-4">
        <div class="fixed inset-0 bg-ink/40" @click="modal = null"></div>
        <div class="relative z-10 flex max-h-[90vh] w-full max-w-xl flex-col overflow-hidden rounded-lg border border-line bg-white shadow-xl" role="dialog" aria-modal="true">
            <div class="flex items-center justify-between border-b border-line px-5 py-3">
                <h3 class="text-sm font-semibold text-ink">{{ __('filing.agent_new') }}</h3>
                <button type="button" @click="modal = null" class="inline-flex h-8 w-8 items-center justify-center rounded-md text-muted hover:bg-forest-50">
                    <x-ui.icon name="x" class="h-4 w-4" />
                </button>
            </div>
            <div class="min-h-0 flex-1 overflow-y-auto p-5 space-y-4">
                <template x-if="agentErrors._general">
                    <x-ui.alert tone="danger"><span x-text="agentErrors._general[0]"></span></x-ui.alert>
                </template>
                <div class="grid gap-3 sm:grid-cols-2">
                    <div>
                        <label class="mb-1 block text-xs font-medium text-ink">{{ __('filing.agent_name') }} <span class="text-red-700">*</span></label>
                        <input type="text" x-model="agentForm.name" class="block w-full rounded-md border border-line px-3 py-2 text-sm focus:border-forest-700 focus:outline-none">
                        <p x-show="agentErrors.name" class="mt-1 text-xs text-red-700" x-text="agentErrors.name?.[0]"></p>
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-ink">{{ __('filing.agent_contact') }}</label>
                        <input type="text" x-model="agentForm.contact_name" class="block w-full rounded-md border border-line px-3 py-2 text-sm focus:border-forest-700 focus:outline-none">
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-ink">{{ __('filing.agent_mobile') }} <span class="text-red-700">*</span></label>
                        <input type="text" x-model="agentForm.mobile" class="block w-full rounded-md border border-line px-3 py-2 text-sm focus:border-forest-700 focus:outline-none">
                        <p x-show="agentErrors.mobile" class="mt-1 text-xs text-red-700" x-text="agentErrors.mobile?.[0]"></p>
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-ink">{{ __('filing.agent_alternate_mobile') }}</label>
                        <input type="text" x-model="agentForm.alternate_mobile" class="block w-full rounded-md border border-line px-3 py-2 text-sm focus:border-forest-700 focus:outline-none">
                        <p x-show="agentErrors.alternate_mobile" class="mt-1 text-xs text-red-700" x-text="agentErrors.alternate_mobile?.[0]"></p>
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-ink">{{ __('filing.agent_email') }}</label>
                        <input type="email" x-model="agentForm.email" class="block w-full rounded-md border border-line px-3 py-2 text-sm focus:border-forest-700 focus:outline-none">
                        <p x-show="agentErrors.email" class="mt-1 text-xs text-red-700" x-text="agentErrors.email?.[0]"></p>
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-ink">{{ __('filing.agent_address') }}</label>
                        <input type="text" x-model="agentForm.office_address" class="block w-full rounded-md border border-line px-3 py-2 text-sm focus:border-forest-700 focus:outline-none">
                    </div>
                    <div class="sm:col-span-2">
                        <label class="mb-1 block text-xs font-medium text-ink">{{ __('filing.agent_notes') }}</label>
                        <textarea rows="2" x-model="agentForm.notes" class="block w-full rounded-md border border-line px-3 py-2 text-sm focus:border-forest-700 focus:outline-none"></textarea>
                    </div>
                </div>
            </div>
            <div class="flex items-center justify-end gap-2 border-t border-line px-5 py-3">
                <x-ui.button type="button" variant="secondary" @click="modal = null">{{ __('ui.clients.cancel') }}</x-ui.button>
                <x-ui.button type="button" @click="submitAgent()" ::disabled="agentSaving">
                    <span x-show="!agentSaving">{{ __('filing.save') }}</span>
                    <span x-show="agentSaving" x-cloak>{{ __('filing.save') }}...</span>
                </x-ui.button>
            </div>
        </div>
    </div>
</div>
