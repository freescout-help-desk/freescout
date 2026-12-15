<div class="dropdown sidebar-title sidebar-title-extra @if (!$mailbox->email) sidebar-no-email @endif">
    @if (isset($folder))
        @php $sidebar_title_count = $folder->getCount($folders ?? []); @endphp
        <span class="sidebar-title-extra-value active-count">{{ $folder->getTypeName() }}@if ($sidebar_title_count) ({{ $sidebar_title_count }})@endif</span>
    @endif
    @action('mailbox.view.before_name', $mailbox)
    <span class="sidebar-title-real mailbox-name">@if ($mailbox->isArchived())<small class="glyphicon glyphicon-lock text-help"></small> @endif{{ ''}}@include('mailboxes/partials/mute_icon', ['mailbox' => $mailbox]){{ $mailbox->name }}</span>
    <span class="sidebar-title-email">{{ $mailbox->email }}</span>
</div>
@php
    $is_in_chat_mode = $is_in_chat_mode ?? (isset($conversation) && $conversation->isInChatMode());
@endphp
@if (!$is_in_chat_mode && $mailbox->isOutActive() && \Eventy::filter('mailbox.show_buttons', true, $mailbox))
    <a class="btn btn-primary sidebar-new-conv hidden-xs hidden-sm" href="{{ route('conversations.create', ['mailbox_id' => $mailbox->id]) }}" role="button"><i class="glyphicon glyphicon-square-pen" aria-hidden="true"></i><span>{{ __("New Conversation") }}</span></a>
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
        $show_settings_btn = Auth::user()->can('viewMailboxMenu', Auth::user());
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
    @if (\Eventy::filter('mailbox.show_buttons', true, $mailbox))
        <div class="sidebar-buttons btn-group btn-group-justified @if ($show_settings_btn) has-settings @endif">
            @if ($folder_action_label)
                <a class="btn btn-trans folder-clear-action mailbox-empty-folder" href="#" title="{{ $folder_action_label }}" aria-label="{{ $folder_action_label }}"><i class="glyphicon glyphicon-{{ $folder_action_icon }}"></i> <span class="sidebar-btn-label">{{ $folder_action_label }}</span></a>
            @endif
            @if ($show_settings_btn)
                <div class="btn-group dropdown" data-toggle="tooltip" title="{{ __("Mailbox Settings") }}">
                    <a class="btn btn-trans dropdown-toggle" data-toggle="dropdown" href="#" aria-label="{{ __("Mailbox Settings") }}"><i class="glyphicon glyphicon-cog"></i> <span class="sidebar-btn-label">{{ __("Mailbox Settings") }}</span> <b class="caret"></b></a>
                    <ul class="dropdown-menu" role="menu">
                        @include("mailboxes/settings_menu", ['is_dropdown' => true])
                    </ul>
                </div>
            @endif
            @action('mailbox.sidebar.buttons', $mailbox)
            @if ($mailbox->isOutActive())
                <a class="btn btn-trans hidden-md hidden-lg" href="{{ route('conversations.create', ['mailbox_id' => $mailbox->id]) }}" aria-label="{{ __("New Conversation") }}" data-toggle="tooltip" title="{{ __("New Conversation") }}" role="button"><i class="glyphicon glyphicon-square-pen"></i></a>
            @endif
        </div>
    @endif
    @action('mailbox.after_sidebar_buttons')
@endif