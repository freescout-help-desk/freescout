@php
    // Link and text to share.
    $spread_the_word_url = config('app.freescout_url');
    $spread_the_word_text = __("I'd like to recommend FreeScout – modern open source helpdesk and shared mailbox").': '.$spread_the_word_url;
@endphp
<div class="modal fade" tabindex="-1" role="dialog" id="spread-the-word-modal">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
                <h4 class="modal-title"><strong>{{ __('FreeScout Needs Your Help') }}</strong></h4>
            </div>
            <div class="modal-body">
                <h2 class="margin-top text-center">{{ __('Spread the Word') }}</h2>
                <p>{{ __('FreeScout is an open source project. If you find it useful, please help it grow by spreading the word about it') }}:</p>
                <div class="alert alert-warning">
                    {{ $spread_the_word_text }}
                </div>
                <div class="spread-the-word-buttons margin-top text-center">
                    <a href="https://www.facebook.com/sharer/sharer.php?u={{ rawurlencode($spread_the_word_url) }}" target="_blank" rel="noopener noreferrer" class="btn btn-lg spread-the-word-facebook">Facebook</a>
                    <a href="https://x.com/intent/tweet?text={{ rawurlencode($spread_the_word_text) }}" target="_blank" rel="noopener noreferrer" class="btn btn-lg spread-the-word-x">X (Twitter)</a>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal">{{ __('Close') }}</button>
            </div>
        </div>
    </div>
</div>
