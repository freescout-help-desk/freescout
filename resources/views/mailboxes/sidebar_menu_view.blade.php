<div class="dropdown sidebar-title sidebar-title-extra @if (!$mailbox->email) sidebar-no-email @endif">
    @if (isset($folder))
        @php
            $folder_count = $folder_count ?? $folder->getCount($folders ?? []);
        @endphp
        <span class="sidebar-title-extra-value active-count">{{ $folder->getTypeName() }}<span class="sidebar-title-count">@if ($folder_count) ({{ $folder_count }})@endif</span></span>
    @endif
    @action('mailbox.view.before_name', $mailbox)
    <span class="sidebar-title-real mailbox-name">@if ($mailbox->isArchived())<small class="glyphicon glyphicon-lock text-help"></small> @endif{{ ''}}@include('mailboxes/partials/mute_icon', ['mailbox' => $mailbox]){{ $mailbox->name }}</span>
    <span class="sidebar-title-email">{{ $mailbox->email }}</span>
</div>
@php
    $is_in_chat_mode = $is_in_chat_mode ?? (isset($conversation) && $conversation->isInChatMode());
    $show_settings_btn = Auth::user()->can('viewMailboxMenu', Auth::user());
    $show_buttons = !$is_in_chat_mode && \Eventy::filter('mailbox.show_buttons', true, $mailbox);
@endphp
@if ($show_buttons && ($mailbox->isOutActive() || $show_settings_btn))
    <div class="btn-group btn-group-sm sidebar-new-group @if ($mailbox->isOutActive()) has-new @endif @if ($show_settings_btn) has-settings @endif">
        @if ($mailbox->isOutActive())
            <a class="btn btn-primary btn-sm sidebar-new-conv" href="{{ route('conversations.create', ['mailbox_id' => $mailbox->id]) }}" role="button" aria-label="{{ __("New Conversation") }}" data-toggle="tooltip" data-placement="bottom" title="{{ __("New Conversation") }}"><i class="glyphicon glyphicon-square-pen" aria-hidden="true"></i><span class="sidebar-new-conv-text">{{ __("New Conversation") }}</span></a>
        @endif
        @if ($show_settings_btn)
            <div class="btn-group dropdown sidebar-new-settings" data-toggle="tooltip" data-placement="bottom" title="{{ __("Mailbox Settings") }}">
                <a class="btn btn-primary btn-sm dropdown-toggle" data-toggle="dropdown" href="#" role="button" aria-label="{{ __("Mailbox Settings") }}"><i class="glyphicon glyphicon-cog" aria-hidden="true"></i></a>
                <ul class="dropdown-menu dropdown-menu-right" role="menu">
                    @include("mailboxes/settings_menu", ['is_dropdown' => true])
                </ul>
            </div>
        @endif
    </div>
@endif
<ul class="sidebar-menu @if ($is_in_chat_mode) chats @endif" id="folders">
    @if ($is_in_chat_mode)
        @include('mailboxes/partials/chat_list')
    @else
        @include('mailboxes/partials/folders')
    @endif
</ul>
@if (!$is_in_chat_mode)
    @php
        $folder_action_label = null;
        $folder_action_icon = null;
        if (isset($folder) && $folder->total_count) {
            if ($folder->type == App\Folder::TYPE_DELETED) {
                $folder_action_label = __('Empty Trash');
                $folder_action_icon = 'erase';
            } elseif ($folder->type == App\Folder::TYPE_SPAM) {
                $folder_action_label = __('Delete All');
                $folder_action_icon = 'erase';
            }
        }
    @endphp
    @if ($show_buttons)
        <div class="sidebar-buttons btn-group btn-group-justified">
            @if ($folder_action_label)
                <a class="btn btn-trans folder-clear-action mailbox-empty-folder" href="#" title="{{ $folder_action_label }}" aria-label="{{ $folder_action_label }}"><i class="glyphicon glyphicon-{{ $folder_action_icon }}"></i> <span class="sidebar-btn-label">{{ $folder_action_label }}</span></a>
            @endif
            @action('mailbox.sidebar.buttons', $mailbox)
        </div>
    @endif
    @action('mailbox.after_sidebar_buttons')
@endif