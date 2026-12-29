<x-admin.layout heading="Booking Calendar" subheading="Current month plus next 3 months, with manual Outlook sync." :application="$selectedApplication">
    @php
        $applicationTheme = fn (string $application) => $application === 'legal'
            ? 'app-theme-legal'
            : 'app-theme-socal';
        $applicationLabel = fn (string $application) => $application === 'legal'
            ? 'Law Office'
            : 'SoCal Mediation Center';
        $currentUser = auth()->user();
        $consultationStatusOptions = ['draft', 'pending', 'payment_pending', 'paid', 'scheduled', 'rescheduled', 'completed', 'cancelled', 'overdue'];
    @endphp

    <div class="mb-5 grid gap-3 rounded-xl border border-[#E5E7EB] bg-white p-4 sm:flex sm:flex-wrap sm:items-center sm:justify-between">
        <form class="grid gap-3 sm:flex sm:flex-wrap" method="get">
            @if($currentUser?->hasAllApplicationAccess() || $currentUser?->isAdmin())
                <select class="w-full rounded-lg border border-[#E5E7EB] bg-white px-4 py-2 text-sm font-semibold sm:w-auto" name="application" aria-label="Application">
                    @if($currentUser->hasAllApplicationAccess())
                        <option value="">All Applications</option>
                        <option value="socal" @selected($selectedApplication === 'socal')>SoCal Mediation Center</option>
                        <option value="legal" @selected($selectedApplication === 'legal')>Law Office</option>
                    @else
                        <option value="">{{ $applicationLabel($currentUser->application) }} + Offline Events</option>
                    @endif
                    @if($currentUser->isAdmin())
                        <option value="offline" @selected($offlineOnly)>Offline Events</option>
                    @endif
                </select>
            @else
                <div class="flex items-center rounded-lg border border-[#E5E7EB] bg-white px-4 py-2 text-sm font-bold {{ $applicationTheme($selectedApplication) }}">{{ $applicationLabel($selectedApplication) }}</div>
            @endif
            @unless($offlineOnly)
            <select class="w-full rounded-lg border border-[#E5E7EB] bg-white px-4 py-2 text-sm font-semibold sm:w-auto" name="consultation_type_id">
                <option value="">All Consultation Types</option>
                @foreach($consultationTypes as $type)
                    <option value="{{ $type->id }}" @selected((string) $selectedConsultationTypeId === (string) $type->id)>{{ $type->name }}</option>
                @endforeach
            </select>
            <select class="w-full rounded-lg border border-[#E5E7EB] bg-white px-4 py-2 text-sm font-semibold sm:w-auto" name="status">
                <option value="">All Statuses</option>
                @foreach($consultationStatusOptions as $status)
                    <option value="{{ $status }}" @selected($selectedStatus === $status)>{{ Str::headline($status) }}</option>
                @endforeach
            </select>
            @endunless
            <select class="w-full rounded-lg border border-[#E5E7EB] bg-white px-4 py-2 text-sm font-semibold sm:w-auto" name="month">
                @foreach($months as $month)
                    <option value="{{ $month->format('Y-m') }}" @selected($selectedMonth->format('Y-m') === $month->format('Y-m'))>{{ $month->format('F Y') }}</option>
                @endforeach
            </select>
            <a class="flex h-10 items-center justify-center rounded-lg border border-[#E5E7EB] bg-white px-4 text-sm font-semibold text-[#111827] hover:bg-[#F7F8FC]" href="{{ route('admin.calendar.index') }}">Reset</a>
            <button class="admin-brand-button h-10 rounded-lg px-5 text-sm font-bold" type="submit">Apply</button>
        </form>
        <div class="grid gap-1 sm:justify-items-end">
            <form method="post" action="{{ route('admin.calendar.sync') }}">
                @csrf
                <button class="w-full rounded-lg bg-[#111827] px-4 py-2 text-sm font-bold text-white sm:w-auto">Sync Outlook</button>
            </form>
            @if($outlookSync)
                <p class="text-xs font-semibold {{ $outlookSync['healthy'] ? 'text-gray-500' : 'text-[#B91C1C]' }}">{{ $outlookSync['message'] }}</p>
            @endif
        </div>
    </div>

    <div class="grid gap-3 md:hidden">
        @forelse($calendarDays as $date => $items)
            <section class="rounded-xl border border-[#E5E7EB] bg-white p-4">
                <div class="font-bold">{{ \Carbon\CarbonImmutable::parse($date)->format('M d, Y') }}</div>
                <div class="mt-3 grid max-h-44 gap-2 overflow-y-auto pr-1">
                    @foreach($items as $entry)
                        @include('admin.calendar.entry')
                    @endforeach
                </div>
            </section>
        @empty
            <div class="rounded-xl border border-[#E5E7EB] bg-white px-4 py-10 text-center text-sm text-gray-500">No calendar entries match these filters.</div>
        @endforelse
    </div>

    <div class="hidden grid-cols-7 overflow-hidden rounded-xl border border-[#E5E7EB] bg-white text-sm md:grid">
        @foreach(['Sun','Mon','Tue','Wed','Thu','Fri','Sat'] as $day)
            <div class="border-b border-[#E5E7EB] bg-[#F7F8FC] px-3 py-3 text-xs font-bold uppercase tracking-wide text-gray-500">{{ $day }}</div>
        @endforeach
        @for($i = 0; $i < $selectedMonth->dayOfWeek; $i++)
            <div class="min-h-32 border-b border-r border-[#E5E7EB] bg-gray-50"></div>
        @endfor
        @for($day = 1; $day <= $selectedMonth->daysInMonth; $day++)
            @php($date = $selectedMonth->setDay($day))
            <div class="min-h-32 min-w-0 border-b border-r border-[#E5E7EB] p-3">
                <div class="mb-2 font-bold">{{ $day }}</div>
                <div class="grid max-h-40 gap-2 overflow-y-auto pr-1 text-xs">
                    @foreach($calendarDays->get($date->toDateString(), []) as $entry)
                        @include('admin.calendar.entry')
                    @endforeach
                </div>
            </div>
        @endfor
    </div>
    @if($currentUser?->isAdmin())
        <dialog id="offline-event-details" aria-labelledby="offline-event-title" class="rounded-lg border border-[#E5E7EB] bg-white p-0 text-[#111827] shadow-lg backdrop:bg-black/40" style="position: fixed; inset: 0; margin: auto; width: min(28rem, calc(100% - 2rem)); height: fit-content; max-height: calc(100% - 2rem); overflow: auto;">
            <div class="p-5">
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <p class="text-xs font-semibold text-teal-800">Offline Event</p>
                        <h2 id="offline-event-title" class="mt-1 break-words text-lg font-bold"></h2>
                    </div>
                    <form method="dialog">
                        <button type="submit" aria-label="Close event details" title="Close event details" class="grid h-9 w-9 place-items-center rounded-lg hover:bg-gray-100">
                            <i data-lucide="x" class="h-5 w-5" aria-hidden="true"></i>
                        </button>
                    </form>
                </div>
                <dl class="mt-4 grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 text-sm">
                    <dt class="font-semibold">Starts</dt>
                    <dd data-event-start></dd>
                    <dt class="font-semibold">Ends</dt>
                    <dd data-event-end></dd>
                </dl>
            </div>
        </dialog>
        <script>
            document.addEventListener('click', (event) => {
                const button = event.target.closest('[data-offline-event]');
                if (!button) return;

                const dialog = document.getElementById('offline-event-details');
                document.getElementById('offline-event-title').textContent = button.dataset.eventTitle;
                dialog.querySelector('[data-event-start]').textContent = button.dataset.eventStart;
                dialog.querySelector('[data-event-end]').textContent = button.dataset.eventEnd;
                dialog.showModal();
            });
        </script>
    @endif
</x-admin.layout>
