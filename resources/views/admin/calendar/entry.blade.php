@php($consultation = $entry['consultation'])
@if($consultation)
    @php($isCancelled = $consultation->status === 'cancelled')
    <a @class(['block break-words rounded-lg border-l-4 p-2 font-bold', $applicationTheme($consultation->application), 'opacity-60' => $isCancelled]) href="{{ route('admin.consultations.show', $consultation) }}" data-consultation-status="{{ $consultation->status }}">
        <span @class(['block', 'line-through decoration-2' => $isCancelled])>{{ $entry['start']->format('g:i A') }}</span>
        <span @class(['block', 'line-through decoration-2' => $isCancelled])>{{ $entry['title'] }}</span>
    </a>
@else
    <button type="button" class="block w-full break-words rounded-lg border-l-4 border-teal-600 bg-teal-50 p-2 text-left text-teal-900 hover:bg-teal-100" data-calendar-source="outlook" data-offline-event aria-haspopup="dialog" aria-controls="offline-event-details"
        data-event-title="{{ $entry['title'] }}"
        data-event-start="{{ $entry['event_start']->format('M j, Y \a\t g:i A') }}"
        data-event-end="{{ $entry['event_end']->format('M j, Y \a\t g:i A') }}">
        <span class="block font-semibold">{{ $entry['start']->format('g:i A') }} &ndash; {{ $entry['end']->format('g:i A') }}</span>
        <span class="block font-bold">{{ $entry['title'] }}</span>
        <span class="block text-xs">Offline Event</span>
    </button>
@endif
