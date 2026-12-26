@extends('layouts.app')

@section('title_full', $customer->getFullName().' - '.__('Customer Profile'))
@section('body_class', 'sidebar-no-height content-no-padding')

@section('body_attrs')@parent data-customer_id="{{ $customer->id }}"@endsection

@section('sidebar')
    <div class="profile-preview">
    	@include('customers/profile_menu')
        @include('customers/profile_snippet')
    </div>
@endsection

@section('content')
    @include('customers/profile_tabs')
    @if ($cc)
        @include('conversations/conversations_table', ['params' => ['show_mailbox' => 1], 'conversations_filter' => ['customer_id' => $customer->id, 'cc' => 1] ])
    @else
        @include('conversations/conversations_table', ['params' => ['no_customer' => 1, 'show_mailbox' => 1], 'conversations_filter' => ['customer_id' => $customer->id] ])
    @endif
@endsection

@section('javascript')
    @parent
    conversationPagination();
@endsection