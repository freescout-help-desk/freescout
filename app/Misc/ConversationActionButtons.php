<?php

namespace App\Misc;

class ConversationActionButtons
{
    // Location constants
    const LOCATION_TOOLBAR = 'toolbar';
    const LOCATION_DROPDOWN = 'dropdown';
    const LOCATION_BOTH = 'both';

    /**
     * Get all available conversation actions
     */
    public static function getActions($conversation, $user, $mailbox)
    {
            $actions = [
                    // Default toolbar actions
                    'reply'         => [
                            'icon'           => 'glyphicon-share-alt',
                            'location'       => self::LOCATION_TOOLBAR,
                            'label'          => __('Reply'),
                            'permission'     => function ($conversation) {
                                    return ( ! $conversation->isPhone() || ( $conversation->customer && $conversation->customer->getMainEmail() ) )
                                           && \Eventy::filter('conversation.reply_button.enabled', true, $conversation);
                            },
                            'class'          => 'conv-reply',
                            'fixed_location' => true,
                    ],
                    'note'          => [
                            'icon'           => 'glyphicon-edit',
                            'location'       => self::LOCATION_TOOLBAR,
                            'label'          => __('Note'),
                            'permission'     => function ($conversation) {
                                    return \Eventy::filter('conversation.note_button.enabled', true, $conversation);
                            },
                            'class'          => 'conv-add-note',
                            'fixed_location' => true,
                    ],
                    'delete'        => [
                            'icon'           => 'glyphicon-trash',
                            'location'       => self::LOCATION_TOOLBAR,
                            'label'          => $conversation->state != \App\Conversation::STATE_DELETED ? __('Delete') : __('Delete Forever'),
                            'permission'     => function ($conversation, $user) {
                                    return $user->can('delete', $conversation);
                            },
                            'class'          => $conversation->state != \App\Conversation::STATE_DELETED ? 'conv-delete' : 'conv-delete-forever',
                            'fixed_location' => true,
                    ],
                    'delete_mobile' => [
                            'icon'           => 'glyphicon-trash',
                            'location'       => self::LOCATION_DROPDOWN,
                            'label'          => $conversation->state != \App\Conversation::STATE_DELETED ? __('Delete') : __('Delete Forever'),
                            'permission'     => function ($conversation, $user) {
                                    return $user->can('delete', $conversation);
                            },
                            'class'          => $conversation->state != \App\Conversation::STATE_DELETED ? 'conv-delete' : 'conv-delete-forever',
                            'fixed_location' => true,
                            'mobile_only'    => true,
                    ],

                    // Default dropdown actions
                    'follow'        => [
                            'icon'           => 'glyphicon-bell',
                            'location'       => self::LOCATION_DROPDOWN,
                            'label'          => __('Follow'),
                            'permission'     => function () {
                                    return true;
                            },
                            'class'          => 'conv-follow',
                            'has_opposite'   => true,
                            'opposite'       => [
                                    'label' => __('Unfollow'),
                                    'class' => 'conv-follow',
                                    'icon'  => 'glyphicon-bell-off',
                            ],
                            'fixed_location' => true,
                    ],
                    'forward'       => [
                            'icon'           => 'glyphicon-arrow-right',
                            'location'       => self::LOCATION_DROPDOWN,
                            'label'          => __('Forward'),
                            'permission'     => function () {
                                    return true;
                            },
                            'class'          => 'conv-forward',
                            'fixed_location' => true,
                    ],
                    'merge'         => [
                            'icon'           => 'glyphicon-indent-left',
                            'location'       => self::LOCATION_DROPDOWN,
                            'label'          => __('Merge'),
                            'permission'     => function ($conversation) {
                                    return ! $conversation->isChat();
                            },
                            'class'          => '',
                            'url'            => function ($conversation) {
                                    return route('conversations.ajax_html', array_merge([ 'action' => 'merge_conv' ], \Request::all(), [ 'conversation_id' => $conversation->id ]));
                            },
                            'attrs'          => [
                                    'data-trigger'         => 'modal',
                                    'data-modal-title'     => __('Merge Conversations'),
                                    'data-modal-no-footer' => 'true',
                                    'data-modal-on-show'   => 'initMergeConv',
                            ],
                            'fixed_location' => true,
                    ],
                    'move'          => [
                            'icon'           => 'glyphicon-log-out',
                            'location'       => self::LOCATION_DROPDOWN,
                            'label'          => __('Move'),
                            'permission'     => function ($conversation, $user) {
                                    return $user->can('move', \App\Conversation::class);
                            },
                            'class'          => '',
                            'url'            => function ($conversation) {
                                    return route('conversations.ajax_html', array_merge([ 'action' => 'move_conv' ], \Request::all(), [ 'conversation_id' => $conversation->id ]));
                            },
                            'attrs'          => [
                                    'data-trigger'         => 'modal',
                                    'data-modal-title'     => __('Move Conversation'),
                                    'data-modal-no-footer' => 'true',
                                    'data-modal-on-show'   => 'initMoveConv',
                            ],
                            'fixed_location' => true,
                    ],
                    'print'         => [
                            'icon'           => 'glyphicon-print',
                            'location'       => self::LOCATION_DROPDOWN,
                            'label'          => __('Print'),
                            'class'          => '',
                            'permission'     => function () {
                                    return true;
                            },
                            'url'            => function () {
                                    return \Request::getRequestUri() . '&amp;print=1';
                            },
                            'attrs'          => [
                                    'target' => '_blank',
                            ],
                            'fixed_location' => true,
                            // Never show a copy of this action in the toolbar.
                            'keep_in_dropdown' => true,
                    ],
            ];

            // Allow overriding default actions while preserving backwards compatibility
            $actions = \Eventy::filter('conversation.get_action_buttons', $actions, $conversation, $user, $mailbox);

            // Filter actions based on permissions
            foreach ($actions as $key => $action) {
                if (! $action['permission']($conversation, $user)) {
                        unset($actions[ $key ]);
                }
            }

            return $actions;
    }

        /**
         * Get actions for a specific location
         */
    public static function getActionsByLocation($actions, $location)
    {
        return array_filter($actions, function ($action) use ($location) {
            if (! empty($action['fixed_location'])) {
                    // Modified logic for responsive display
                if ($location === self::LOCATION_TOOLBAR) {
                    // Show in toolbar if it's a toolbar action
                    return $action['location'] === self::LOCATION_TOOLBAR;
                } elseif ($location === self::LOCATION_DROPDOWN) {
                        // Show in dropdown if explicitly flagged or if it's a dropdown action
                        return $action['location'] === self::LOCATION_DROPDOWN ||
                               ( ! empty($action['show_in_dropdown']) && $action['location'] === self::LOCATION_TOOLBAR );
                }
            }

                return $action['location'] === $location;
        });
    }

    /**
     * "More Actions" items are rendered twice: as a dropdown item and as a hidden
     * toolbar button (a copy). JS (fsFitConvToolbar) only shows/hides them
     * depending on the available toolbar width. Both copies are present in DOM
     * on page load, so handlers bound by class are attached to both.
     *
     * Get toolbar copies of the dropdown actions (HTML strings).
     */
    public static function getToolbarCopies($actions, $conversation, $is_following = false)
    {
        $copies = [];

        foreach ($actions as $action_key => $action) {
            if (! empty($action['mobile_only']) || ! empty($action['keep_in_dropdown'])) {
                continue;
            }
            $copy = self::renderToolbarCopy($action_key, $action, $conversation, $is_following);
            if ($copy !== '') {
                $copies[] = $copy;
            }
        }

        return $copies;
    }

    /**
     * Key used to link a dropdown item with its toolbar copy.
     */
    public static function getCopyKey($action_key)
    {
        return 'c_'.preg_replace('/[^A-Za-z0-9_]/', '_', (string) $action_key);
    }

    /**
     * Render toolbar copy of a dropdown action.
     */
    public static function renderToolbarCopy($action_key, $action, $conversation, $is_following = false)
    {
        if (empty($action['icon']) || ! isset($action['label'])) {
            return '';
        }

        $key = self::getCopyKey($action_key);

        $attrs = '';
        if (! empty($action['attrs']) && is_array($action['attrs'])) {
            foreach ($action['attrs'] as $attr_key => $attr_value) {
                $attrs .= ' '.e($attr_key).'="'.e($attr_value).'"';
            }
        }

        $tooltip = function ($label) {
            return ' data-toggle="tooltip" data-placement="bottom" title="'.e($label).'" aria-label="'.e($label).'"';
        };

        // Follow / Unfollow.
        if (! empty($action['has_opposite']) && ! empty($action['opposite'])) {
            $html = '';
            $variants = [
                'follow'   => [$action['label'], $action['class'] ?? '', $is_following, $action['icon']],
                'unfollow' => [$action['opposite']['label'], $action['opposite']['class'] ?? '', ! $is_following, $action['opposite']['icon'] ?? $action['icon']],
            ];
            foreach ($variants as $follow_action => $variant) {
                $html .= '<span class="'.e($variant[1]).' conv-action conv-action-copy glyphicon '.e($variant[3]).($variant[2] ? ' hidden' : '').'"'
                    .' data-copy="'.$key.'" data-follow-action="'.$follow_action.'" role="button" tabindex="0"'
                    .$tooltip($variant[0]).'></span>';
            }

            return $html;
        }

        // Action with URL (merge, move, etc.).
        if (! empty($action['url'])) {
            return '<a href="'.e($action['url']($conversation)).'" class="'.e($action['class'] ?? '').' conv-action conv-action-copy"'
                .' data-copy="'.$key.'" role="button"'.$attrs.$tooltip($action['label']).'>'
                .'<i class="glyphicon '.e($action['icon']).'"></i></a>';
        }

        // Simple button.
        return '<span class="'.e($action['class'] ?? '').' conv-action conv-action-copy glyphicon '.e($action['icon']).'"'
            .' data-copy="'.$key.'" role="button" tabindex="0"'.$attrs.$tooltip($action['label']).'></span>';
    }

    /**
     * Parse HTML of dropdown items added by modules (<li><a><i class="glyphicon.."></i> Label</a></li>)
     * and build toolbar copies for the simple ones.
     *
     * Returns ['html' => dropdown HTML (<li> marked with data-copy-li), 'copies' => [toolbar HTML, ...]].
     * Items which are not simple (dividers, headers, submenus, no icon, etc.) stay in the dropdown only.
     * If the HTML can't be parsed reliably it is returned untouched with no copies.
     */
    public static function prepareModuleDropdownItems($html, $prefix)
    {
        $result = ['html' => (string) $html, 'copies' => []];
        $html = (string) $html;

        if (trim($html) === '' || ! class_exists('\DOMDocument')) {
            return $result;
        }

        // Number of <li> tags in the raw HTML must match the number of parsed <li>,
        // otherwise <li> can not be mapped reliably.
        $li_tags = preg_match_all('/<li(?=[\s>\/])/i', $html);
        if (! $li_tags) {
            return $result;
        }

        $prev = libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        $loaded = $dom->loadHTML(
            '<?xml encoding="utf-8" ?><ul>'.$html.'</ul>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
        );
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (! $loaded) {
            return $result;
        }

        $roots = $dom->getElementsByTagName('ul');
        if (! $roots->length) {
            return $result;
        }
        $root = $roots->item(0);

        $all_li = $dom->getElementsByTagName('li');
        if ($all_li->length != $li_tags) {
            return $result;
        }

        $icon_classes = ['glyphicon', 'fa', 'fas', 'far', 'fab', 'fal', 'fad'];
        $marks = [];
        $n = 0;

        for ($i = 0; $i < $all_li->length; $i++) {
            $li = $all_li->item($i);

            if ($li->parentNode !== $root) {
                continue;
            }
            $li_class = ' '.preg_replace('/\s+/', ' ', $li->getAttribute('class')).' ';
            if (preg_match('/ (divider|dropdown-header|dropdown-submenu|disabled|conv-keep) /', $li_class)
                || $li->hasAttribute('data-conv-keep')
                || $li->getElementsByTagName('ul')->length
            ) {
                continue;
            }

            $links = $li->getElementsByTagName('a');
            if ($links->length != 1) {
                continue;
            }
            $a = $links->item(0);
            if ($a->hasAttribute('data-conv-keep')) {
                continue;
            }

            // Icon.
            $icon_class = '';
            foreach ($a->getElementsByTagName('*') as $el) {
                $tokens = preg_split('/\s+/', trim($el->getAttribute('class')), -1, PREG_SPLIT_NO_EMPTY);
                if (count($tokens) > 1 && array_intersect($tokens, $icon_classes)) {
                    $icon_class = implode(' ', $tokens);
                    break;
                }
            }
            if ($icon_class === '') {
                continue;
            }

            $label = trim(preg_replace('/\s+/u', ' ', $a->textContent));
            if ($label === '') {
                $label = trim($a->getAttribute('title'));
            }
            if ($label === '') {
                continue;
            }

            $key = $prefix.$n++;

            // Attributes of the link (without id).
            $attrs = '';
            $own_toggle = false;
            foreach ($a->attributes as $attr) {
                $name = strtolower($attr->name);
                if (in_array($name, ['id', 'class', 'title', 'style', 'role', 'aria-label', 'data-original-title', 'data-placement', 'data-copy'])
                    || ! preg_match('/^[a-z][a-z0-9_:\-]*$/', $name)
                ) {
                    continue;
                }
                if ($name == 'data-toggle') {
                    if (strtolower($attr->value) == 'tooltip') {
                        continue;
                    }
                    $own_toggle = true;
                }
                $attrs .= ' '.$name.'="'.e($attr->value).'"';
            }

            $classes = trim(preg_replace('/\s+/', ' ', $a->getAttribute('class')));

            $result['copies'][] = '<a'.$attrs.' class="'.e($classes).' conv-action conv-action-copy"'
                .' data-copy="'.$key.'" role="button" title="'.e($label).'" aria-label="'.e($label).'"'
                .($own_toggle ? '' : ' data-toggle="tooltip"').' data-placement="bottom">'
                .'<i class="'.e($icon_class).'"></i></a>';

            $marks[$i] = $key;
        }

        if (! $marks) {
            return $result;
        }

        // Mark <li> in the original HTML (the HTML itself is not changed otherwise).
        $n = 0;
        $result['html'] = preg_replace_callback('/<li(?=[\s>\/])/i', function ($m) use (&$n, $marks) {
            $i = $n++;

            return isset($marks[$i]) ? '<li data-copy-li="'.$marks[$i].'"' : $m[0];
        }, $html);

        return $result;
    }
}
