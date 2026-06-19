<div class="alert alert-warning margin-bottom">
    <div>
        @if (!empty($is_bulk))
            {{ __('Selected conversations will be merged into the target conversation.') }}
        @else
            {{ __('Selected conversation will be merged into the current conversation behind the popup.') }}
        @endif
    </div>
    <div class="margin-top-10">
        <i class="glyphicon glyphicon-exclamation-sign text-larger"></i> &nbsp; <strong>{{ __("Merged conversations can not be unmerged.") }}</strong>
    </div>
</div>

@if (!empty($is_bulk) && !empty($selected_conversations) && count($selected_conversations))
    <div class="conv-merge-bulk margin-bottom">
        <label>{{ __('Target Conversation') }}</label>

        <table class="table table-striped">
            @foreach ($selected_conversations as $selected_conversation)
                <tr>
                    <td>
                        <div class="radio">
                            <label>
                                <input type="radio" class="conv-merge-target" name="conv_merge_target" value="{{ $selected_conversation->id }}" @if ($loop->first) checked @endif />
                                <strong>#{{ $selected_conversation->number }}</strong> {{ $selected_conversation->getSubject() }}
                            </label>
                        </div>
                        <input type="hidden" class="conv-merge-bulk-id" value="{{ $selected_conversation->id }}" />
                    </td>
                </tr>
            @endforeach
        </table>
    </div>
@endif

<div class="form-inline">
    <div class="form-group">
        <label>{{ __('Search Conversation by Number') }} (#)</label>

        <div class="input-group">
            <input type="number" class="form-control merge-conv-number" >
            <span class="input-group-btn">
                <button class="btn btn-default btn-merge-search"  data-loading-text="{{ __('Search') }}…" type="button">{{ __('Search') }}</button>
            </span>
        </div>
    </div>
</div>

<div class="conv-merge-search-result hidden margin-top">
    <table class="table table-striped">
        <tr>
            <td>
                
            </td>
        </tr>
    </table>
</div>

@if (count($prev_conversations))
    <div class="conv-merge-list margin-top">
        <label>{{ __('Previous Conversations') }}</label>

        <table class="table table-striped">
            @foreach ($prev_conversations as $prev_conversation)
                <tr>
                    <td>
                        <div class="checkbox"><input type="checkbox" class="conv-merge-id" value="{{ $prev_conversation->id }}" /><a href="{{ $prev_conversation->url() }}" target="_blank" data-toggle="tooltip" title="{{ __('Click to view') }}"><strong>#{{ $prev_conversation->number }}</strong> {{ $prev_conversation->getSubject() }}</a></div>
                    </td>
                </tr>
            @endforeach
        </table>
    </div>
@endif

<div class="form-group conv-merge-selected margin-top">

</div>

<div class="form-group margin-top-10">
	<button class="btn btn-primary btn-merge-conv" data-loading-text="{{ __('Merge') }}…" data-error-no-selection="{{ __('Please select a conversation to merge.') }}" type="submit" @if (empty($is_bulk)) disabled @endif>{{ __('Merge') }}</button>
</div>
