@extends('layouts.app')

@section('title', __('Dashboard'))

@section('content')
<div class="container">
    <div class="heading">{{ App\Option::getCompanyName() }} {{ __('Dashboard') }}@action('dashboard.heading_append')</div>
    @filter('dashboard.before', '')
    @if (count($mailboxes))
        <div class="dash-cards margin-top">
            @foreach ($mailboxes as $mailbox)
                <div class="dash-card @if (!$mailbox->isConnected() || $mailbox->isArchived()) dash-card-inactive @endif" data-mailbox-id="{{ $mailbox->id }}">
                    <div class="dash-card-content">
                        @action('dash_card.before_mailbox_name', $mailbox)
                        <h3 class="text-wrap-break "><a href="{{ $mailbox->url() }}" class="mailbox-name">@include('mailboxes/partials/mute_icon', ['mailbox' => $mailbox])@if ($mailbox->isArchived())<i class="glyphicon glyphicon-lock"></i> @endif{{ $mailbox->name }}</a></h3>
                        <div class="dash-card-link text-truncate">
                            <a href="{{ $mailbox->url() }}" class="text-truncate help-link">{{ $mailbox->email }}</a>
                        </div>
                        <div class="dash-card-list">
                            @php
                                $main_folders = $mailbox->getMainFolders();
                            @endphp
                            @foreach ($main_folders as $folder)
                                @php
                                    $active_count = $folder->getCount($main_folders);
                                @endphp
                                <a href="{{ $folder->url($mailbox->id) }}" class="dash-card-list-item @if (!$active_count) dash-card-item-empty @endif" title="@if ($active_count){{  __('Waiting Since') }}@else{{  __('View conversations') }}@endif">{{ $folder->getTypeName() }}@if (!$folder->isIndirect() && $active_count)<span class="waiting-since">@php $waiting_since = $folder->getWaitingSince(); @endphp@if ($waiting_since)/ {{ $waiting_since }}@endif</span>@endif<strong @if ((int)$active_count) class="has-value" @endif>{{ $active_count }}</strong></a>
                            @endforeach
                        </div>
                        <div class="dash-card-inactive-content">
                            <div class="block-help">
                                {{ __('Administrator has not configured mailbox connection settings yet.') }}
                            </div>
                            @if (Auth::user()->can('update', $mailbox))
                                @if (!$mailbox->isOutActive())
                                    <a href="{{ route('mailboxes.connection', ['id' => $mailbox->id]) }}" class="btn btn-link">{{ __('Configure') }}</a>
                                @elseif (!$mailbox->isInActive())
                                    <a href="{{ route('mailboxes.connection.incoming', ['id' => $mailbox->id]) }}" class="btn btn-link">{{ __('Configure') }}</a>
                                @endif
                            @endif
                        </div>
                    </div>
                    
                    <div class="dash-card-footer">
                        <div class="btn-group btn-group-justified btn-group-rounded">
                            @if (\Eventy::filter('mailbox.show_buttons', true, $mailbox) && Auth::user()->can('viewMailboxMenu', Auth::user()))
                                <div class="btn-group dropdown dropup" data-toggle="tooltip" title="{{ __("Mailbox Settings") }}">
                                    <a data-toggle="dropdown" href="#" class="btn btn-trans"><i class="glyphicon glyphicon-cog dropdown-toggle"></i></a>
                                    <ul class="dropdown-menu" role="menu">
                                        @include("mailboxes/settings_menu", ['is_dropdown' => true])
                                    </ul>
                                </div>
                            @endif
                            @if (\Eventy::filter('mailbox.show_buttons', true, $mailbox) && $mailbox->isOutActive())
                                <a href="{{ route('conversations.create', ['mailbox_id' => $mailbox->id]) }}" class="btn btn-trans" data-toggle="tooltip" title="{{ __("New Conversation") }}" aria-label="{{ __("New Conversation") }}" role="button"><i class="glyphicon glyphicon-envelope"></i></a>
                            @endif
                            <a href="{{ $mailbox->url() }}" class="btn btn-trans" data-toggle="tooltip" title="{{ __("Open Mailbox") }}"><i class="glyphicon glyphicon-arrow-right"></i></a>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
    @elseif (Auth::user()->isAdmin())
        <a href="{{ route('mailboxes') }}" class="btn btn-primary margin-top">{{ __("Manage Mailboxes") }}</a>
    @else
        @include('partials/empty', ['icon' => 'home', 'empty_text' => __("Welcome home!")])
    @endif
    @filter('dashboard.after', '')
</div>
@endsection

@section('body_bottom')
    @include('partials/spread_the_word_modal')
@endsection

@section('javascript')
    @parent
    initDashboard();
    @if (!empty($show_spread_the_word_dialog))
        $(document).ready(function(){
            showSpreadTheWordDialog();
        });
    @endif
@endsection