@foreach ($threads as $thread_index => $thread)
	@if (\Helper::isPrint() && app('request')->input('print_thread_id') && app('request')->input('print_thread_id') != $thread->id)
		@continue
	@endif
    @if (!empty($collapsed_merge_thread_ids[$thread->id]))
        @continue
    @endif
    @php
        $thread_merge_count = $merge_thread_counts[$thread->id] ?? 1;
    @endphp
    @include('conversations/partials/thread')
@endforeach
