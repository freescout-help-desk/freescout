@php $fs_color_mode = \Helper::getColorMode(); @endphp<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" class="@if ($fs_color_mode == 'dark') dm @endif" data-fs-mode="{{ $fs_color_mode }}" @if (Helper::isLocaleRtl()) dir="rtl" @endif>
<head>
    <meta charset="utf-8">
    @if ($fs_color_mode == 'auto')
        {{-- Match my device: the server can't know the device setting, so the dm class is added right away, before the page is drawn --}}
        <script {!! \Helper::cspNonceAttr() !!}>if(window.matchMedia&&window.matchMedia('(prefers-color-scheme: dark)').matches){document.documentElement.classList.add('dm');}</script>
    @endif
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    {{-- maximum-scale=1 prevents iOS from zooming in on focusing a field (#4698). Android does not zoom in on focus, but disables pinch zoom with maximum-scale. --}}
    <meta name="viewport" content="width=device-width, initial-scale=1{{ \Helper::isAndroid() ? '' : ', maximum-scale=1' }}">
    <meta name="robots" content="noindex,nofollow">
    
    <!-- CSRF Token -->
    <meta name="csrf-token" content="{{ csrf_token() }}">
    {!! \Helper::cspMetaTag() !!}
    @php
        $app_name = \Eventy::filter('layout.title.name', config('app.name', 'FreeScout'));
        $favicon = \Eventy::filter('layout.favicon', URL::asset('favicon.ico'));
    @endphp
    <title>@if ($__env->yieldContent('title_full'))@yield('title_full') @elseif ($__env->yieldContent('title'))@yield('title') - {{ $app_name }} @else{{ $app_name }}@endif</title>
    <link rel="shortcut icon" type="image/x-icon" href="{{ $favicon }}">
    @if ($favicon == URL::asset('favicon.ico'))
        <link rel="apple-touch-icon" sizes="180x180" href="{{ asset('apple-touch-icon.png') }}">
        <link rel="manifest" href="{{ asset('site.webmanifest') }}" crossorigin="use-credentials">
        <link rel="mask-icon" href="{{ asset('safari-pinned-tab.svg') }}" color="#5bbad5">
    @endif
    <meta name="msapplication-TileColor" content="#da532c">
    <meta name="theme-color" content="@filter('layout.theme_color', '#16181d')">
    @action('layout.head')
    {{-- Styles --}}
    {{-- Conversation page must open immediately, so we are loading scripts present on conversation page --}}
    {{-- style.css must be the last to able to redefine styles and dark.css (dark mode) follow it --}}
    @php
        try {
            $styles= array('/css/fonts.css', '/css/bootstrap.css', '/css/select2/select2.min.css', '/js/featherlight/featherlight.min.css', '/js/featherlight/featherlight.gallery.min.css', '/css/magic-check.css', '/css/style.css', '/css/dark.css' );
            if (Helper::isLocaleRtl()) {
                $styles[] = '/css/bootstrap-rtl.css';
                $styles[] = '/css/style-rtl.css';
            }
    @endphp
    {!! Minify::stylesheet(\Eventy::filter('stylesheets', $styles)) !!}
    @php
        } catch (\Exception $e) {
            // Try...catch is needed to catch errors when activating a module and public symlink not created for module.
            \Helper::logException($e);
        }
    @endphp

    @yield('stylesheets')
</head>
<body class="locale-{{ app()->getLocale() }} @if (Helper::isLocaleRtl()) rtl @endif @if (!Auth::user()) user-is-guest @endif @if (Auth::user() && Auth::user()->isAdmin()) user-is-admin @endif @yield('body_class') @action('body.class')" @yield('body_attrs') @if (Auth::user()) data-auth_user_id="{{ Auth::user()->id }}" data-max_upload_size="{{ \Helper::getMaxUploadSize() }}" @endif @if (!config('app.polycast_enabled')) data-polycast_enabled="0" @endif @if ((int)config('app.polycast_polling') >= 1 && (int)config('app.polycast_polling') != 5) data-polycast_polling="{{ (int)config('app.polycast_polling') }}" @endif @if (config('app.polycast_pause_hidden')) data-polycast_pause_hidden="1" @endif>
<div id="app">

        @if (Auth::user() && empty(app('request')->x_embed) && empty($__env->yieldContent('guest_mode')))

            <nav class="navbar navbar-default navbar-static-top">
                <div class="container">
                    <div class="navbar-header">

                        <button type="button" class="navbar-toggle collapsed" data-toggle="collapse" data-target="#app-navbar-collapse" aria-expanded="false">
                            <span class="sr-only">{{ __('Toggle Navigation') }}</span>
                            <span class="icon-bar"></span>
                            <span class="icon-bar"></span>
                            <span class="icon-bar"></span>
                        </button>

                        @if (\Helper::isInApp() && \Helper::isRoute('conversations.view'))
                            <a class="navbar-brand" id="navbar-back" href="#" title="{{ __('Back') }}">
                                <i class="glyphicon glyphicon-arrow-left"></i>
                            </a>
                        @else
                            @php
                                $logo = \Eventy::filter('layout.header_logo', asset('img/logo-brand.svg'))
                            @endphp
                            <a class="navbar-brand @if ($logo == asset('img/logo-brand.svg')) logo-standard @endif" href="{{ route('dashboard') }}" title="{{ __('Dashboard') }}">
                                <img src="{{ $logo }}" height="100%" alt="" />
                                @if (config('app.show_company_name_in_header'))<span class="navbar-brand-name">{{ \App\Option::getCompanyName() }}</span>@endif
                            </a>
                        @endif
                    </div>

                    <div class="collapse navbar-collapse" id="app-navbar-collapse">
                        <ul class="nav navbar-nav">
                            @php
                                $mailboxes = Auth::user()->mailboxesCanView(true);
                                $mailboxes = \Eventy::filter('menu.mailboxes', $mailboxes);

                                $more_html = \Eventy::filter('menu.more', '');
                            @endphp
                            @if (count($mailboxes) == 1)
                                <li class="{{ \App\Misc\Helper::menuSelectedHtml('mailbox') }}"><a href="{{ \Eventy::filter('mailbox.url', route('mailboxes.view', ['id'=>$mailboxes[0]->id]), $mailboxes[0]) }}">@action('menu.mailbox_single.before_name', $mailboxes[0]){{ __('Mailbox') }}@action('menu.mailbox_single.after_name', $mailboxes[0])</a></li>
                            @elseif (count($mailboxes) > 1)
                                <li class="dropdown {{ \App\Misc\Helper::menuSelectedHtml('mailbox') }}">
                                    <a href="#" class="dropdown-toggle" data-toggle="dropdown" role="button" aria-expanded="false" aria-haspopup="true" v-pre>
                                        {{ __('Mailbox') }} <span class="caret"></span>
                                    </a>
                                    <ul class="dropdown-menu dm-scrollable">
                                        @foreach ($mailboxes as $mailbox_item)
                                            <li class="@if ($mailbox_item->id == app('request')->id) active @endif"><a href="{{ \Eventy::filter('mailbox.url', route('mailboxes.view', ['id' => $mailbox_item->id]), $mailbox_item) }}">@action('menu.mailbox.before_name', $mailbox_item)@if ($mailbox_item->isArchived())<small class="glyphicon glyphicon-lock"></small> @endif{{ $mailbox_item->name }}@action('menu.mailbox.after_name', $mailbox_item)</a></li>
                                        @endforeach
                                    </ul>
                                </li>
                            @endif
                            @if (Auth::user()->isAdmin()
                                || Auth::user()->hasPermission(App\User::PERM_EDIT_USERS)
                                || Auth::user()->can('viewMailboxMenu', Auth::user())
                                || Eventy::filter('menu.manage.can_view', false)
                            )
                                <li class="dropdown {{ \App\Misc\Helper::menuSelectedHtml('manage') }}">
                                    <a href="#" class="dropdown-toggle" data-toggle="dropdown" role="button" aria-expanded="false" aria-haspopup="true" v-pre>
                                        {{ __('Manage') }} <span class="caret"></span>
                                    </a>

                                    <ul class="dropdown-menu">
                                        @if (Auth::user()->isAdmin())
                                            <li class="{{ \App\Misc\Helper::menuSelectedHtml('settings') }}"><a href="{{ route('settings') }}">{{ __('Settings') }}</a></li>
                                        @endif
                                        @if (Auth::user()->can('viewMailboxMenu', Auth::user()))
                                            <li class="{{ \App\Misc\Helper::menuSelectedHtml('mailboxes') }}"><a href="{{ route('mailboxes') }}">{{ __('Mailboxes') }}</a></li>
                                        @endif
                                        @action('menu.manage.after_mailboxes')
                                        @if (Auth::user()->isAdmin() || Auth::user()->hasPermission(App\User::PERM_EDIT_USERS))
                                            <li class="{{ \App\Misc\Helper::menuSelectedHtml('users') }}"><a href="{{ route('users') }}">{{ __('Users') }}</a></li>
                                        @endif
                                        @if (Auth::user()->isAdmin())
                                            <li class="{{ \App\Misc\Helper::menuSelectedHtml('modules') }}"><a href="{{ route('modules') }}">{{ __('Modules') }}</a></li>
                                            <li class=""><a href="{{ asset('translations') }}">{{ __('Translate') }}</a></li>
                                            <li class="{{ \App\Misc\Helper::menuSelectedHtml('logs') }}"><a href="{{ route('logs') }}">{{ __('Logs') }}</a></li>
                                            <li class="{{ \App\Misc\Helper::menuSelectedHtml('system') }}"><a href="{{ route('system') }}">{{ __('System') }}</a></li>
                                        @endif
                                        @action('menu.manage.append')
                                    </ul>
                                </li>
                            @endif
                            @action('menu.append')
                            @if ($more_html)
                                <li class="dropdown {{ \App\Misc\Helper::menuSelectedHtml('more') }}">
                                    <a href="#" class="dropdown-toggle" data-toggle="dropdown" role="button" aria-expanded="false" aria-haspopup="true" v-pre>
                                        {{ __('More') }} <span class="caret"></span>
                                    </a>

                                    <ul class="dropdown-menu">
                                        {!! __safe_raw_html($more_html) !!}
                                    </ul>
                                </li>
                            @endif
                            @action('menu.after_more')
                        </ul>

                        <!-- Right Side Of Navbar -->
                        <ul class="nav navbar-nav navbar-right">
                            <!-- Authentication Links -->
                            @guest
                                &nbsp;
                            @else
                                <li class="dropdown nav-appearance">
                                    <a href="#" class="dropdown-toggle dropdown-toggle-icon appearance-toggle" data-toggle="dropdown" role="button" aria-expanded="false" aria-haspopup="true" aria-label="{{ __('Appearance') }}" title="{{ __('Appearance') }}">
                                        <i class="appearance-icon appearance-icon-light" aria-hidden="true"></i><i class="appearance-icon appearance-icon-dark" aria-hidden="true"></i><i class="appearance-icon appearance-icon-auto" aria-hidden="true"></i><span class="appearance-label">{{ __('Appearance') }}</span>
                                    </a>

                                    <ul class="dropdown-menu dropdown-menu-right appearance-menu" role="menu">
                                        <li role="none"><a href="#" class="appearance-choice" role="menuitemradio" data-mode="light" aria-checked="true"><i class="appearance-icon appearance-icon-light" aria-hidden="true"></i><span>{{ __('Light') }}</span><i class="appearance-tick" aria-hidden="true"></i></a></li>
                                        <li role="none"><a href="#" class="appearance-choice" role="menuitemradio" data-mode="dark" aria-checked="false"><i class="appearance-icon appearance-icon-dark" aria-hidden="true"></i><span>{{ __('Dark') }}</span><i class="appearance-tick" aria-hidden="true"></i></a></li>
                                        <li role="none"><a href="#" class="appearance-choice" role="menuitemradio" data-mode="auto" aria-checked="false"><i class="appearance-icon appearance-icon-auto" aria-hidden="true"></i><span>{{ __('Match my device') }}</span><i class="appearance-tick" aria-hidden="true"></i></a></li>
                                    </ul>
                                </li>

                                <li class="nav-search hidden-xs hidden-sm">
                                    <form class="nav-search-form" role="search" method="get" @if (\Helper::openLinksInNewTab()) target="_blank" @endif action="{{ route('conversations.search') }}">
                                        <i class="glyphicon glyphicon-search" aria-hidden="true"></i>
                                        <div class="input-group">
                                            <input type="search" name="q" autocomplete="off" placeholder="{{ __('Search') }}…" aria-label="{{ __('Search') }}" value="{{ is_string(request()->q) ? request()->q : '' }}">
                                            <span class="input-group-btn">
                                                <button class="btn btn-default" type="submit">{{ __('Search') }}</button>
                                            </span>
                                        </div>
                                    </form>
                                    <ul class="nav-search-menu">
                                        @include('partials/nav_search_links')
                                    </ul>
                                </li>

                                <li class="dropdown web-notifications">
                                    @php
                                        $web_notifications_info = Auth::user()->getWebsiteNotificationsInfo();
                                    @endphp
                                    <a href="#" class="dropdown-toggle dropdown-toggle-icon @if ($web_notifications_info['unread_count']) @if ($web_notifications_info['unread_count']) has-unread @endif @endif" data-toggle="dropdown" role="button" aria-expanded="false" aria-haspopup="true" aria-label="{{ __('Notifications') }}" v-pre title="{{ __('Notifications') }}">
                                        <i class="glyphicon glyphicon-bell"></i>
                                    </a>

                                    <ul class="dropdown-menu">
                                        <li>
                                            <div class="web-notifications-header">
                                                <h1>
                                                    {{ __('Notifications') }}
                                                    <small class="web-notifications-count  @if (!(int)$web_notifications_info['unread_count']) hidden @endif" title="{{ __('Unread Notifications') }}" data-toggle="tooltip">@if ($web_notifications_info['unread_count']){{ $web_notifications_info['unread_count'] }}@endif</small>
                                                </h1>
                                                <a href="#" class="web-notifications-mark-read @if (!(int)$web_notifications_info['unread_count']) hidden @endif" data-loading-text="{{ __('Processing') }}…">
                                                    {{ __('Mark all as read') }}
                                                </a>
                                            </div>
                                            <ul class="web-notifications-list">
                                                @if (count($web_notifications_info['data']))
                                                    @if (!empty($web_notifications_info['html']))
                                                        {!! $web_notifications_info['html'] !!}
                                                    @else
                                                        @include('users/partials/web_notifications', ['web_notifications_info_data' => $web_notifications_info['data']])
                                                    @endif

                                                    @if ($web_notifications_info['notifications']->hasMorePages())
                                                        <li class="web-notification-more">
                                                            <button class="btn btn-link btn-block link-dark" data-loading-text="{{ __('Loading') }}…">
                                                                {{ __('Load more') }}
                                                            </button>
                                                        </li>
                                                    @endif
                                                @else
                                                    <div class="text-center margin-top-40 margin-bottom-40">
                                                        <i class="glyphicon glyphicon-bullhorn icon-large"></i>
                                                        <p class="block-help text-large">
                                                            {{ __('Notifications will start showing up here soon') }}
                                                        </p>
                                                        <a href="{{ route('users.notifications', ['id' => Auth::user()->id]) }}">{{ __('Update your notification settings') }}</a>
                                                    </div>
                                                @endif
                                            </ul>
                                        </li>

                                    </ul>
                                </li>


                                <li class="dropdown">

                                    <a href="#" class="dropdown-toggle dropdown-toggle-icon dropdown-toggle-account" data-toggle="dropdown" role="button" aria-expanded="false" aria-haspopup="true" v-pre title="{{ __('Account') }}" aria-label="{{ __('Account') }}">
                                        <span class="photo-sm">@include('partials/person_photo', ['person' => Auth::user()])</span>&nbsp;<span class="nav-user">{{ Auth::user()->first_name }}@action('menu.user.name_append', Auth::user())</span> <span class="caret"></span>
                                    </a>

                                    <ul class="dropdown-menu">
                                        <li><a href="{{ route('users.profile', ['id'=>Auth::user()->id]) }}">{{ __('Your Profile') }}</a></li>
                                        @action('menu_right.user.after_profile')
                                        <li class="divider"></li>
                                        <li>
                                            <a href="#" id="logout-link">
                                                {{ __('Log Out') }}
                                            </a>

                                            <form id="logout-form" action="{{ route('logout') }}" method="POST" style="display: none;">
                                                {{ csrf_field() }}
                                            </form>
                                        </li>
                                        <li class="divider hidden in-app-switcher"></li>
                                        <li>
                                            <a href="#" class="hidden in-app-switcher">{{ __('Switch Helpdesk URL') }}</a>
                                        </li>
                                    </ul>
                                </li>

                                <li class="dropdown hidden-md hidden-lg">
                                    <a href="#" class="dropdown-toggle dropdown-toggle-icon" data-toggle="dropdown" role="button" aria-expanded="false" aria-haspopup="true" v-pre title="{{ __('Search') }}" aria-label="{{ __('Search') }}" id="search-dt">
                                        <i class="glyphicon glyphicon-search"></i>
                                    </a>

                                    <ul class="dropdown-menu dropdown-with-icons">
                                        <li>
                                            <form class="form-inline form-nav-search" role="form" @if (\Helper::openLinksInNewTab()) target="_blank" @endif action="{{ route('conversations.search') }}">
                                                <div class="input-group">
                                                    <input type="text" class="form-control" name="q">
                                                    <span class="input-group-btn">
                                                        <button class="btn btn-default" type="submit">{{ __('Search') }}</button>
                                                    </span>
                                                </div>
                                            </form>
                                        </li>
                                        @include('partials/nav_search_links')
                                    </ul>
                                </li>
                            @endguest
                        </ul>
                    </div>
                </div>
            </nav>
        @endif
        @if (($browser_check = \Helper::checkBrowser()) && $browser_check['msg'])
            <div class="alert alert-danger">{{ $browser_check['msg'] }}</div>
        @endif
        @if ($__env->yieldContent('sidebar'))
            <div class="layout-2col">
                <div class="sidebar-2col">
                    @yield('sidebar')
                </div>
                @if ($__env->yieldContent('conv_list_col'))
                    <div id="conv-list-2col" @if (!Helper::isConvListVisible())class="hidden"@endif>
                        @yield('conv_list_col')
                    </div>
                @endif
                <div class="content-2col">
                    @yield('content')
                </div>
            </div>
        @else
            <div class="content @yield('content_class')">
                @yield('content')
            </div>
        @endif

        @if (!in_array(Route::currentRouteName(), ['mailboxes.view', 'mailboxes.view.folder'])
            && empty(app('request')->x_embed)
            && empty($__env->yieldContent('no_footer')))
            <div class="footer">
                @if (!\Eventy::filter('footer.text', ''))
                    &copy; 2018-{{ date('Y') }} <a href="{{ config('app.freescout_url') }}" target="blank">{{ \Config::get('app.name') }}</a> — {{ __('Free open source help desk & shared mailbox') }}
                    @if (Route::is('dashboard'))
                        <br/>
                        <a href="#" id="spread-the-word-trigger"><u>{{ __('Spread the Word') }}</u></a>
                    @endif
                @else
                    {!! \Eventy::filter('footer.text', '') !!}
                @endif
                @if (!Auth::user())
                    <a href="#" class="hidden in-app-switcher"><br/>{{ __('Switch Helpdesk URL') }}</a>
                @endif
                {{-- Show version to admin only --}}
                @if (Auth::user() && Auth::user()->isAdmin())
                    <br/>
                    <a href="{{ route('system') }}">{{ config('app.version') }}</a>
                @endif
            </div>
        @endif
    </div>

    <div id="loader-main"></div>

    @include('partials/floating_flash_messages')

    @yield('body_bottom')
    @action('layout.body_bottom')

    {{-- Scripts --}}
    @php
        try {
    @endphp
    {!! Minify::javascript(\Eventy::filter('javascripts', array('/js/jquery.js', '/js/bootstrap.js', '/js/lang.js', '/js/builds/vars.js', '/js/laroute.js', '/js/parsley/parsley.min.js', '/js/parsley/i18n/'.strtolower(Config::get('app.locale')).'.js', '/js/select2/select2.full.min.js', '/js/polycast/polycast.js', '/js/push/push.min.js', '/js/featherlight/featherlight.min.js', '/js/featherlight/featherlight.gallery.min.js', '/js/taphold.js', '/js/jquery.titlealert.js', '/js/main.js'))) !!}
    @php
        } catch (\Exception $e) {
            // To prevent 500 errors on update.
            // Also catches errors when activating a module and public symlink not created for module.
            if (strstr($e->getMessage(), 'vars.js')) {
                \Artisan::call('freescout:generate-vars');
            }
            \Helper::logException($e);
        }
    @endphp
    @yield('javascripts')
    <script type="text/javascript" {!! \Helper::cspNonceAttr() !!}>
        @if (\Helper::isInApp())
            @if (Auth::user())
                fs_in_app_data['token'] = '{{ Auth::user()->getAuthToken() }}';
            @else
                fs_in_app_data['token'] = '';
            @endif
        @endif
        @yield('javascript')
        @action('javascript', $__env->yieldContent('javascripts'))
    </script>
</body>
</html>
