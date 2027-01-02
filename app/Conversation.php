<?php

namespace App;

use App\Attachment;
use App\Customer;
use App\Mailbox;
use App\Folder;
use App\Follower;
use App\Thread;
use App\User;
use App\Events\UserAddedNote;
use App\Events\UserReplied;
use App\Events\ConversationStatusChanged;
use App\Events\ConversationUserChanged;
use App\Events\ConversationCustomerChanged;
use App\Events\UserMovedConversation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Input;
use Watson\Rememberable\Rememberable;

class Conversation extends Model
{
    use Rememberable;
    // This is obligatory.
    public $rememberCacheDriver = 'array';

    /**
     * Max length of the preview.
     */
    const PREVIEW_MAXLENGTH = 255;

    /**
     * Default subject length.
     */
    const SUBJECT_LENGTH = 80;

    /**
     * Subject max length.
     */
    const SUBJECT_MAXLENGTH = 998;

    /**
     * Conversation reply undo timeout in seconds.
     * Value has to be larger than close_after in fsFloatingAlertsInit.
     */
    const UNDO_TIMOUT = 15;

    /**
     * By whom action performed (used in fields: source_via, last_reply_from).
     */
    const PERSON_CUSTOMER = 1;
    const PERSON_USER = 2;

    public static $persons = [
        self::PERSON_CUSTOMER => 'customer',
        self::PERSON_USER     => 'user',
    ];

    /**
     * Conversation types.
     */
    const TYPE_EMAIL = 1;
    const TYPE_PHONE = 2;
    const TYPE_CHAT = 3;
    const TYPE_CUSTOM = 4;

    public static $types = [
        self::TYPE_EMAIL => 'email',
        self::TYPE_PHONE => 'phone',
        self::TYPE_CHAT  => 'chat',
        self::TYPE_CUSTOM => 'custom',
    ];

    /**
     * Conversation statuses (code must be equal to thread statuses).
     */
    const STATUS_ACTIVE = 1;
    const STATUS_PENDING = 2;
    const STATUS_CLOSED = 3;
    const STATUS_SPAM = 4;
    // Not used in conversations.
    const STATUS_NOCHANGE = 6;
    //const STATUS_OPEN = 5;

    public static $statuses = [
        self::STATUS_ACTIVE  => 'active',
        self::STATUS_PENDING => 'pending',
        self::STATUS_CLOSED  => 'closed',
        self::STATUS_SPAM    => 'spam',
        //self::STATUS_OPEN => 'open',
    ];
    
    public static $standard_statuses = [];

    // Just to improve performance.
    public static $status_names = [];

    public static $get_status_callbacks = [];

    /**
     * https://glyphicons.bootstrapcheatsheets.com/.
     */
    public static $status_icons = [
        self::STATUS_ACTIVE  => 'flash',
        self::STATUS_PENDING => 'ok',
        self::STATUS_CLOSED  => 'lock',
        self::STATUS_SPAM    => 'ban-circle',
        //self::STATUS_OPEN => 'folder-open',
    ];

    public static $status_classes = [
        self::STATUS_ACTIVE  => 'success',
        self::STATUS_PENDING => 'lightgrey',
        self::STATUS_CLOSED  => 'grey',
        self::STATUS_SPAM    => 'danger',
        //self::STATUS_OPEN => 'folder-open',
    ];

    public static $status_colors = [
        self::STATUS_ACTIVE  => '#6ac27b',
        self::STATUS_PENDING => '#8b98a6',
        self::STATUS_CLOSED  => '#6b6b6b',
        self::STATUS_SPAM    => '#de6864',
    ];

    /**
     * Conversation states.
     */
    const STATE_DRAFT = 1;
    const STATE_PUBLISHED = 2;
    const STATE_DELETED = 3;

    public static $states = [
        self::STATE_DRAFT     => 'draft',
        self::STATE_PUBLISHED => 'published',
        self::STATE_DELETED   => 'deleted',
    ];

    /**
     * Source types (equal to thread source types).
     */
    const SOURCE_TYPE_EMAIL = 1;
    const SOURCE_TYPE_WEB = 2;
    const SOURCE_TYPE_API = 3;

    public static $source_types = [
        self::SOURCE_TYPE_EMAIL => 'email',
        self::SOURCE_TYPE_WEB   => 'web',
        self::SOURCE_TYPE_API   => 'api',
    ];

    /**
     * Email history options.
     */
    // const EMAIL_HISTORY_GLOBAL = 0;
    // const EMAIL_HISTORY_NONE = 1;
    // const EMAIL_HISTORY_LAST = 2;
    // const EMAIL_HISTORY_FULL = 3;

    public static $email_history_codes = [
        'global',
        'none',
        'last',
        'full',
    ];

    /**
     * Assignee.
     */
    const USER_UNASSIGNED = -1;

    /**
     * Search filters.
     */
    public static $search_filters = [
        'assigned',
        'customer',
        'mailbox',
        'status',
        'state',
        'priority',
        'subject',
        'attachments',
        'type',
        'body',
        'number',
        'following',
        'waiting_for_reply',
        'id',
        'after',
        'before',
        'company',
        //'between',
        //'on',
    ];

    /**
     * Search mode.
     */
    const SEARCH_MODE_CONV = 'conversations';
    const SEARCH_MODE_CUSTOMERS = 'customers';

    /**
     * Default size of the conversations table.
     */
    const DEFAULT_LIST_SIZE = 50;

    /**
     * Default size of the conversations list.
     */
    const CONV_LIST_SIZE = 15;

    /**
     * Default size of the chats list.
     */
    const CHATS_LIST_SIZE = 50;

    /**
     * Meta: mailbox in which the conversation has been created.
     */
    const META_ORIG_MAILBOX_ID = 'omid';

    /**
     * Cache of the conversations starred by user.
     *
     * @var array
     */
    public static $starred_conversation_ids = [];

    /**
     * Cache of the app.custom_number option.
     */
    public static $custom_number_cache = null;

    /**
     * Automatically converted into Carbon dates.
     */
    protected $dates = ['created_at', 'updated_at', 'last_reply_at', 'closed_at', 'user_updated_at'];

    /**
     * Attributes which are not fillable using fill() method.
     */
    protected $guarded = ['id', 'folder_id'];

    /**
     * Convert to array.
     */
    protected $casts = [
        'meta' => 'array',
    ];

    /**
     * Default values.
     */
    protected $attributes = [
        'preview' => '',
    ];

    protected static function boot()
    {
        parent::boot();

        self::creating(function (Conversation $model) {
            $next_ticket = (int) Option::get('next_ticket');
            $current_number = Conversation::max('number');

            if ($next_ticket) {
                Option::remove('next_ticket');
            }

            if ($next_ticket && $next_ticket >= ($current_number + 1) && !Conversation::where('number', $next_ticket)->exists()) {
                $model->number = $next_ticket;
            } else {
                $model->number = $current_number + 1;
            }
        });
    }

    /**
     * Who the conversation is assigned to (assignee).
     */
    public function user()
    {
        return $this->belongsTo('App\User');
    }

    /**
     * Get the folder to which conversation belongs via folder field.
     */
    public function folder()
    {
        return $this->belongsTo('App\Folder');
    }

    /**
     * Get the folder to which conversation belongs via conversation_folder table.
     */
    public function folders()
    {
        return $this->belongsToMany('App\Folder');
    }

    /**
     * Get the mailbox to which conversation belongs.
     */
    public function mailbox()
    {
        return $this->belongsTo('App\Mailbox');
    }

    /**
     * Cached mailbox.
     * 
     * @return [type] [description]
     */
    public function mailbox_cached()
    {
        return $this->mailbox()->rememberForever();
    }

    /**
     * Get the customer associated with this conversation (primaryCustomer).
     */
    public function customer()
    {
        return $this->belongsTo('App\Customer');
    }

    /**
     * Cached customer.
     */
    public function customer_cached()
    {
        return $this->customer()->rememberForever();
    }

    /**
     * Get conversation threads.
     */
    public function threads()
    {
        return $this->hasMany('App\Thread');
    }

    /**
     * Folders containing starred conversations.
     */
    public function extraFolders()
    {
        return $this->belongsTo('App\Customer');
    }

    /**
     * Get user who created the conversations.
     */
    public function created_by_user()
    {
        return $this->belongsTo('App\User');
    }

    /**
     * Get customer who created the conversations.
     */
    public function created_by_customer()
    {
        return $this->belongsTo('App\Customer');
    }

    /**
     * Get user who closed the conversations.
     */
    public function closed_by_user()
    {
        return $this->belongsTo('App\User');
    }

    /**
     * Get conversations followers.
     */
    public function followers()
    {
        return $this->hasMany('App\Follower');
    }

    /**
     * Check if user is following this conversation.
     */
    public function isUserFollowing($user_id)
    {
        // We intentionally select all records from followers table,
        // as it is more efficient than querying a particular user record.
        foreach ($this->followers as $follower) {
            if ($follower->user_id == $user_id) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get only reply threads from conversations.
     *
     * @return Collection
     */
    public function getReplies()
    {
        return $this->threads()
            ->whereIn('type', [Thread::TYPE_CUSTOMER, Thread::TYPE_MESSAGE])
            ->where('state', Thread::STATE_PUBLISHED)
            ->orderBy('created_at', 'desc')
            ->get();
    }

    /**
     * Get all published conversation threads in desc order.
     *
     * @return Collection
     */
    public function getThreads($skip = null, $take = null, $types = [], $states = [Thread::STATE_PUBLISHED])
    {
        $query = $this->threads()
            ->orderBy('created_at', 'desc');

        if (count($states) == 1 && !empty($states[0])) {
            $query->where('state', $states[0]);
        } else {
            $query->whereIn('state', $states);
        }

        if (!is_null($skip)) {
            $query->skip($skip);
        }
        if (!is_null($take)) {
            $query->take($take);
        }
        if ($types) {
            $query->whereIn('type', $types);
        }

        return $query->get();
    }

    /**
     * Get first thread of the conversation.
     */
    public function getFirstThread()
    {
        return $this->threads()
            ->orderBy('created_at', 'asc')
            ->first();
    }

    /**
     * Get last reply by customer or support agent.
     *
     * @param bool $last [description]
     *
     * @return [type] [description]
     */
    public function getLastReply($include_phone_replies = false)
    {
        $types = [Thread::TYPE_CUSTOMER, Thread::TYPE_MESSAGE];
        if ($include_phone_replies && $this->isPhone()) {
            $types[] = Thread::TYPE_NOTE;
        }
        return $this->threads()
            ->whereIn('type', $types)
            ->where('state', Thread::STATE_PUBLISHED)
            ->orderBy('created_at', 'desc')
            ->first();
    }

    /**
     * Get last thread by type.
     */
    public function getLastThread($types = [])
    {
        $query = $this->threads()
            ->where('state', Thread::STATE_PUBLISHED)
            ->orderBy('created_at', 'desc');
        if ($types) {
            if (count($types) == 1 && $types[0]) {
                $query->where('type', $types[0]);
            } else {
                $query->whereIn('type', $types);
            }
        }
        return $query->first();
    }

    /**
     * When "waiting_since_as_first_unanswered_customer_message" mode is enabled,
     * the $last_reply_at field does not store time of each customer reply,
     * But "last_customer_reply_at" always stores the time of the last customer reply.
     */
    public function getLastCustomerReplyAt()
    {
        if ($this->last_customer_reply_at) {
            return $this->last_customer_reply_at;
        }

        if ($this->last_reply_from == self::PERSON_CUSTOMER) {
            return $this->last_reply_at;
        } else {
            // Undefined.
            return null;
        }
    }

    // Takes into account "app.waiting_since_as_first_unanswered_customer_message".
    // And also also sets "last_customer_reply_at".
    // $this->last_reply_from MUST store previous value.
    public function setLastReplyAt($value, $new_last_reply_from)
    {
        if (\Helper::isCarbon($value)) {
            $value = $date->format('Y-m-d H:i:s');
        }
        if (config('app.waiting_since_as_first_unanswered_customer_message')) {
            // Treat Waiting Since column as "Time of the first unanswered customer message"
            // instead of "Time of the last customer activity".
            // https://github.com/freescout-help-desk/freescout/issues/5225
            if ($this->last_reply_from != Conversation::PERSON_CUSTOMER) {
                $this->last_reply_at = $value;
            }
        } else {
            $this->last_reply_at = $value;
        }

        // "last_customer_reply_at" always stores the time of the last customer reply.
        if ($new_last_reply_from == Conversation::PERSON_CUSTOMER) {
            $this->last_customer_reply_at = $value;
        }
    }

    /**
     * Set preview text.
     *
     * @param string $text
     */
    public function setPreview($text = '')
    {
        $this->preview = '';

        if (!$text) {
            $first_thread = $this->threads()->first();
            if ($first_thread) {
                $text = $first_thread->body;
            }
        }

        $this->preview = \Helper::textPreview($text, self::PREVIEW_MAXLENGTH);

        return $this->preview;
    }

    /**
     * Get conversation timestamp title.
     *
     * @return string
     */
    public function getDateTitle()
    {
        if ($this->threads_count == 1) {
            $title = __('Created by :person', ['person' => __(ucfirst(self::$persons[$this->source_via]))]);
            $title .= '<br/>'.User::dateFormat($this->created_at, 'M j, Y H:i');
        } else {
            $person = '';
            if (!empty(self::$persons[$this->last_reply_from ?? ''])) {
                $person = __(ucfirst(self::$persons[$this->last_reply_from]));
            }
            $title = __('Last reply by :person', ['person' => $person]);
            $last_reply_at = $this->created_at;
            if ($this->last_reply_at) {
                $last_reply_at = $this->last_reply_at;
            }
            $title .= '<br/>'.User::dateFormat($last_reply_at, 'M j, Y H:i');
        }

        return $title;
    }

    public function isActive()
    {
        return $this->getMainStatus() == self::STATUS_ACTIVE;
    }

    public function isPending()
    {
        return $this->getMainStatus() == self::STATUS_PENDING;
    }

    public function isSpam()
    {
        return $this->getMainStatus() == self::STATUS_SPAM;
    }

    public function isClosed()
    {
        return $this->getMainStatus() == self::STATUS_CLOSED;
    }

    public function isPublished()
    {
        return $this->state == self::STATE_PUBLISHED;
    }

    public function isDraft()
    {
        return $this->state == self::STATE_DRAFT;
    }

    /**
     * Get status name.
     *
     * @return string
     */
    public function getStatusName()
    {
        return self::statusCodeToName($this->status);
    }

    /**
     * Convert status ID to name.
     *
     * @param int $status
     *
     * @return string
     */
    public static function statusCodeToName($status)
    {
        $name = '';

        if (count(self::$get_status_callbacks)) {
            $locale = app()->getLocale();

            if (!empty(self::$status_names[$locale][$status])) {
                return self::$status_names[$locale][$status];
            }
        }

        switch ($status) {
            case self::STATUS_ACTIVE:
                $name = __('Active');
                break;

            case self::STATUS_PENDING:
                $name = __('Pending');
                break;

            case self::STATUS_CLOSED:
                $name = __('Closed');
                break;

            case self::STATUS_SPAM:
                $name = __('Spam');
                break;

            // case self::STATUS_OPEN:
            //     $name = __('Open');
            //     break;

            //default:
                //break;
        }

        if (count(self::$get_status_callbacks)) {
            $name = \Eventy::filter('conversation.status_name', $name, $status);
            self::$status_names[$locale][$status] = $name;
        }

        return $name;
    }

    /**
     * Convert state code to name.
     *
     * @param int $status
     *
     * @return string
     */
    public static function stateCodeToName($status)
    {
        switch ($status) {
            case self::STATE_DRAFT:
                return __('Draft');
                break;

            case self::STATE_PUBLISHED:
                return __('Published');
                break;

            case self::STATE_DELETED:
                return __('Deleted');
                break;

            default:
                return '';
                break;
        }
    }

    public function getStatusAttribute($value)
    {
        // Use custom callback for better performance.
        //return \Eventy::filter('conversation.get_status', $value, $this);
        if (count(self::$get_status_callbacks)) {
            foreach (self::$get_status_callbacks as $callback) {
                if (is_callable($callback)) {
                    $value = $callback($value, $this);
                }
            }
        }
        return $value;
    }

    public function setStatusAttribute($status)
    {
        $status = \Eventy::filter('conversation.set_status', $status, $this);

        $this->attributes['status'] = $status;
    }

    // Get normalized status.
    public function getMainStatus()
    {
        return self::toMainStatus($this->status);
    }

    public static function isStandardStatus($status)
    {
        return is_numeric($status) && (int)$status < 10;
    }

    public static function toMainStatus($status)
    {
        return (int)substr($status.'', 0, 1);
    }

    public static function compareStatus($status, $status_list)
    {
        if (is_array($status_list)) {
            return in_array(self::toMainStatus($status), $status_list);
        } else {
            return self::toMainStatus($status) == (int)$status_list;
        }
    }

    public function hasStatus($list)
    {
        return in_array($this->getMainStatus(), $list);
    }

    /**
     * Set conversation status and all related fields.
     *
     * @param int $status
     */
    public function setStatus($status, $user = null, $update_folder = true)
    {
        $now = date('Y-m-d H:i:s');

        $this->status = $status;

        if ($update_folder) {
            $this->updateFolder();
        }
        $this->user_updated_at = $now;

        if ($user && self::toMainStatus($status) == self::STATUS_CLOSED) {
            $this->closed_by_user_id = $user->id;
            $this->closed_at = $now;
        }
    }

    // Override self::$statuses.
    public static function setStatuses($statuses)
    {
        self::$statuses = $statuses;
    }

    public static function getStatuses($exclude_ids = [])
    {
        $statuses = self::$statuses;
        if (count($exclude_ids)) {
            $statuses = array_diff_key($statuses, array_flip($exclude_ids));
        }
        return $statuses;
    }

    public static function getStandardStatuses()
    {
        return self::$standard_statuses ?: self::$statuses;
    }

    // Returns array of status ids as keys and names as values.
    public static function getStatusesWithNames($exclude_ids = [])
    {
        $statuses = self::$statuses;
        if (count($exclude_ids)) {
            $statuses = array_diff_key($statuses, array_flip($exclude_ids));
        }
        foreach ($statuses as $status_id => $status_code) {
            $statuses[$status_id] = self::statusCodeToName($status_id);
        }
        return $statuses;
    }

    /**
     * Get priority levels configured in APP_PRIORITIES.
     *
     * @return array [level key => ['name' => string, 'color' => string|null]]
     */
    public static function getPriorityLevels()
    {
        static $cache = [];

        $config = trim((string)config('app.priorities'));

        if (isset($cache[$config])) {
            return $cache[$config];
        }

        $levels = [];
        foreach (explode(',', $config) as $item) {
            $parts = explode(':', trim($item), 3);
            $key = trim($parts[0]);
            $name = isset($parts[1]) ? trim($parts[1]) : '';

            if (!ctype_digit($key) || (int)$key < 1 || (int)$key > 255 || $name === '') {
                continue;
            }
            $color = isset($parts[2]) ? ltrim(trim($parts[2]), '#') : '';
            if (!preg_match('/^[0-9a-fA-F]{6}$/', $color)) {
                $color = null;
            }
            $levels[(int)$key] = ['name' => $name, 'color' => $color];
        }

        if (!$levels) {
            $levels = [
                1 => ['name' => 'Low', 'color' => null],
                2 => ['name' => 'Normal', 'color' => null],
                3 => ['name' => 'High', 'color' => null],
                4 => ['name' => 'Urgent', 'color' => null],
            ];
        }

        $cache[$config] = $levels;

        return $levels;
    }

    /**
     * Get key of the default priority level.
     */
    public static function getPriorityDefault()
    {
        $levels = self::getPriorityLevels();
        $default = (int)config('app.priority_default');

        if (isset($levels[$default])) {
            return $default;
        }

        reset($levels);

        return (int)key($levels);
    }

    /**
     * Get priority levels with translated names: [level key => name].
     */
    public static function getPrioritiesWithNames()
    {
        $result = [];
        foreach (self::getPriorityLevels() as $key => $level) {
            $result[$key] = __($level['name']);
        }

        return $result;
    }

    /**
     * Resolve a configured priority key or name.
     */
    public static function resolvePriority($value)
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }

        $value = trim((string)$value);
        $levels = self::getPriorityLevels();
        if (isset($levels[$value])) {
            return (int)$value;
        }

        $name = mb_strtolower($value);
        foreach ($levels as $key => $level) {
            if (mb_strtolower($level['name']) === $name) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Get key of the conversation priority level.
     * Conversations without priority (or with a level which does not exist anymore)
     * have the default level.
     */
    public function getPriority()
    {
        $levels = self::getPriorityLevels();

        if ($this->priority !== null && isset($levels[(int)$this->priority])) {
            return (int)$this->priority;
        }

        return self::getPriorityDefault();
    }

    public function getPriorityName()
    {
        $levels = self::getPriorityLevels();

        return __($levels[$this->getPriority()]['name']);
    }

    /**
     * Get color of the priority level (hex without "#") or null.
     */
    public function getPriorityColor()
    {
        $levels = self::getPriorityLevels();

        return $levels[$this->getPriority()]['color'];
    }

    /**
     * Change conversation priority.
     *
     * @param int       $new_priority Key of the priority level.
     * @param User|null $user         User who changes the priority.
     *
     * @return bool False if the level does not exist.
     */
    public function changePriority($new_priority, $user = null)
    {
        $levels = self::getPriorityLevels();
        $new_priority = (int)$new_priority;

        if (!isset($levels[$new_priority])) {
            return false;
        }

        $prev_priority = $this->getPriority();

        $this->priority = $new_priority;
        $this->save();

        if ($prev_priority != $new_priority) {
            \Eventy::action('conversation.priority_changed', $this, $user, $prev_priority);
        }

        return true;
    }

    /**
     * Add the priority condition to a query of conversations.
     * Conversations without priority (and with a level which does not exist anymore) have the default level.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @param array $priorities Keys of the priority levels.
     */
    public static function addPriorityCondition($query, $priorities)
    {
        $levels = array_keys(self::getPriorityLevels());
        $priorities = array_values(array_intersect(array_map('intval', $priorities), $levels));

        // Unknown levels are ignored.
        if (!$priorities) {
            return;
        }

        $include_default = in_array(self::getPriorityDefault(), $priorities);

        $query->where(function ($query) use ($priorities, $levels, $include_default) {
            $query->whereIn('conversations.priority', $priorities);

            if ($include_default) {
                $query->orWhereNull('conversations.priority')
                    ->orWhereNotIn('conversations.priority', $levels);
            }
        });
    }

    /**
     * Inline style of a priority button: the color of the level as the background,
     * a darker border and white text. Empty string if the level has no color.
     *
     * @param string|null $color Hex color without "#".
     */
    public static function getPriorityButtonStyle($color)
    {
        if (!preg_match('/^[0-9a-fA-F]{6}$/', (string)$color)) {
            return '';
        }

        $border = sprintf(
            '%02x%02x%02x',
            (int)round(hexdec(substr($color, 0, 2)) * 0.9),
            (int)round(hexdec(substr($color, 2, 2)) * 0.9),
            (int)round(hexdec(substr($color, 4, 2)) * 0.9)
        );

        return 'background-color: #'.strtolower($color).'; border-color: #'.$border.'; color: #fff;';
    }

    /**
     * Color of the date link in the conversations list: the color of the priority level.
     * Empty if the priority is the default one or the level has no color.
     *
     * @return string CSS color (#rrggbb) or an empty string.
     */
    public function getPriorityListColor()
    {
        if ($this->getPriority() == self::getPriorityDefault()) {
            return '';
        }

        $color = $this->getPriorityColor();

        return $color ? '#'.$color : '';
    }

    public static function statusCode($status_id)
    {
        return self::$statuses[$status_id] ?? '';
    }

    public function getStatusIcon()
    {
        return self::$status_icons[$this->getMainStatus()].'';
    }

    public static function statusIcon($status)
    {
        //return \Eventy::filter('conversation.get_status_icon', self::$status_icons[$this->getStatus()], $this).'';
        return self::$status_icons[self::toMainStatus($status)].'';
    }

    public function getStatusClass()
    {
        //return \Eventy::filter('conversation.get_status_class', self::$status_classes[$this->getStatus()], $this).'';
        return self::$status_classes[$this->getMainStatus()].'';
    }

    public static function statusClass($status)
    {
        return self::$status_classes[self::toMainStatus($status)].'';
    }

    /**
     * Set conversation user and all related fields.
     *
     * @param int $user_id
     */
    public function setUser($user_id)
    {
        $now = date('Y-m-d H:i:s');

        if ($user_id == -1) {
            $user_id = null;
        }

        $this->user_id = $user_id;
        $this->updateFolder();
        $this->user_updated_at = $now;
		
        // If user was previously following the conversation then unfollow
        if (!is_null($user_id)) {
            $follower = Follower::where('conversation_id', $this->id)
                ->where('user_id', $user_id)
                ->first();
            if ($follower) {
                $follower->delete();
            }
        }
    }

    public static function addStatusCondition($query, $status_list, $table_name = 'conversations')
    {
        $query_changed = \Eventy::filter('conversations.query_status_in', false, $query, $status_list, $table_name);
        if (!$query_changed) {
            if (is_array($status_list)) {
                if (count($status_list) == 1) {
                    $query->where('conversations.status', $status_list[0]);
                } else {
                    $query->whereIn('conversations.status', $status_list);
                }
            } else {
                $query->where('conversations.status', $status_list);
            }
        }
    }

    /**
     * Get next active conversation.
     *
     * @param string $mode next|prev|closest
     *
     * @return Conversation
     */
    public function getNearby($mode = 'closest', $folder_id = null, $status = null, $prev_if_no_next = false)
    {
        $conversation = null;

        $folder = $folder_id ? Folder::find($folder_id) : null;
        // The folder ID comes from the request.
        if (!$folder || (\Auth::user() && !\Auth::user()->can('view', $folder))) {
            $folder = $this->folder;
        }
        //$query = self::where('folder_id', $folder->id)->where('id', '<>', $this->id);
        $query = self::getQueryByFolder($folder, \Auth::id())
            ->where('conversations.id', '<>', $this->id);

        $query = \Eventy::filter('conversation.get_nearby_query', $query, $this, $mode, $folder);

        $status_applied = \Eventy::filter('conversation.get_nearby_status', false, $query, $status, $this, $folder);

        if (!$status_applied && $status) {
            $query->where('status', $status);
        }

        $order_bys = $folder->getOrderByArray();

        // Position of this conversation in the folder.
        $position = [];
        $attributes = $this->getAttributes();
        foreach ($order_bys as $order_by) {
            foreach ($order_by as $field => $sort_order) {
                $column = preg_replace('/^conversations\./', '', $field);
                // Modules may sort by columns which conversation does not have.
                if (!array_key_exists($column, $attributes)) {
                    continue;
                }
                $field_value = $this->$column;
                if ($column == 'status' && $status !== null) {
                    $field_value = $status;
                }
                $position[] = ['conversations.'.$column, $field_value, $sort_order];
            }
        }
        // Conversations may have equal dates, for example when closed in bulk.
        if (Folder::canOrderById($query)) {
            $position[] = ['conversations.id', $this->id, $folder->getIdSortOrder($order_bys)];
        }

        // Next.
        if ($mode != 'prev') {
            // Try to get next conversation
            $conversation = self::queryAfterPosition(clone $query, $position)->first();
        }

        // https://github.com/freescout-helpdesk/freescout/issues/3486
        if ($conversation || ($mode == 'next' && !$prev_if_no_next)) {
            return $conversation;
        }

        // Prev: same as next, but in the reverse order.
        foreach ($position as $i => $item) {
            $position[$i][2] = $item[2] == 'asc' ? 'desc' : 'asc';
        }

        return self::queryAfterPosition($query, $position)->first();
    }

    /**
     * Get conversations going after the specified position, the closest one first.
     * Next field is compared only if all the previous fields are equal, as in ORDER BY.
     *
     * @param array $position List of [field, value, sort order].
     */
    protected static function queryAfterPosition($query, $position)
    {
        // NULL is the smallest value in MySQL and the largest one in PostgreSQL.
        $is_pgsql = \Helper::isPgSql();

        $query->where(function ($query) use ($position, $is_pgsql) {
            // Matches nothing if there is nothing after the position.
            $query->whereRaw('1 = 0');

            foreach ($position as $i => $item) {
                list($field, $value, $sort_order) = $item;
                $nulls_last = (($sort_order == 'asc') == $is_pgsql);

                // Nothing goes after NULL if NULLs are at the end.
                if ($value === null && $nulls_last) {
                    continue;
                }

                $query->orWhere(function ($query) use ($position, $i, $field, $value, $sort_order, $nulls_last) {
                    foreach (array_slice($position, 0, $i) as $prev_item) {
                        if ($prev_item[1] === null) {
                            $query->whereNull($prev_item[0]);
                        } else {
                            $query->where($prev_item[0], $prev_item[1]);
                        }
                    }
                    if ($value === null) {
                        $query->whereNotNull($field);
                        return;
                    }
                    $query->where(function ($query) use ($field, $value, $sort_order, $nulls_last) {
                        $query->where($field, $sort_order == 'asc' ? '>' : '<', $value);
                        if ($nulls_last) {
                            $query->orWhereNull($field);
                        }
                    });
                });
            }
        });

        foreach ($position as $item) {
            $query->orderBy($item[0], $item[2]);
        }

        return $query;
    }

    /**
     * Get URL of the next conversation.
     */
    public function urlNext($folder_id = null, $status = null, $prev_if_no_next = false)
    {
        $next_conversation = $this->getNearby('next', $folder_id, $status, $prev_if_no_next);
        if ($next_conversation) {
            $url = $next_conversation->url();
        } else {
            // Show folder
            $url = route('mailboxes.view.folder', ['id' => $this->mailbox_id, 'folder_id' => $this->getCurrentFolder($this->folder_id)]);
        }

        return $url;
    }

    /**
     * Get URL of the previous conversation.
     */
    public function urlPrev($folder_id = null)
    {
        $prev_conversation = $this->getNearby('prev', $folder_id);
        if ($prev_conversation) {
            $url = $prev_conversation->url();
        } else {
            // Show folder
            $url = route('mailboxes.view.folder', ['id' => $this->mailbox_id, 'folder_id' => $this->getCurrentFolder($this->folder_id)]);
        }

        return $url;
    }

    /**
     * Set folder according to the status, state and user of the conversation.
     */
    public function updateFolder($mailbox = null)
    {
        if ($this->state == self::STATE_DRAFT) {
            $folder_type = Folder::TYPE_DRAFTS;
        } elseif ($this->state == self::STATE_DELETED) {
            $folder_type = Folder::TYPE_DELETED;
        } elseif ($this->isSpam()) {
            $folder_type = Folder::TYPE_SPAM;
        } elseif ($this->isClosed()) {
            $folder_type = Folder::TYPE_CLOSED;
        } elseif ($this->user_id) {
            $folder_type = Folder::TYPE_ASSIGNED;
        } else {
            $folder_type = Folder::TYPE_UNASSIGNED;
        }

        if (!$mailbox) {
            $mailbox = $this->mailbox;

            if ($mailbox->id != $this->mailbox_id) {
                $this->load('mailbox');
                $mailbox = $this->mailbox;
            }
        }

        // Find folder
        $folder = $mailbox->folders()
            ->where('type', $folder_type)
            ->first();

        if ($folder) {
            $this->folder_id = $folder->id;
        }
    }

    /**
     * Set CC as JSON.
     */
    public function setCc($emails)
    {
        $emails_array = self::sanitizeEmails($emails);
        if ($emails_array) {
            $emails_array = array_values(array_unique($emails_array));
            $this->cc = \Helper::jsonEncodeUtf8($emails_array);
        } else {
            $this->cc = null;
        }
    }

    /**
     * Set BCC as JSON.
     */
    public function setBcc($emails)
    {
        $emails_array = self::sanitizeEmails($emails);
        if ($emails_array) {
            $emails_array = array_values(array_unique($emails_array));
            $this->bcc = \Helper::jsonEncodeUtf8($emails_array);
        } else {
            $this->bcc = null;
        }
    }

    /**
     * Get CC recipients.
     *
     * @return array
     */
    public function getCcArray($exclude_array = [])
    {
        return \App\Misc\Helper::jsonToList($this->cc, $exclude_array);
    }

    /**
     * Get BCC recipients.
     *
     * @return array
     */
    public function getBccArray($exclude_array = [])
    {
        return \App\Misc\Helper::jsonToList($this->bcc, $exclude_array);
    }

    /**
     * Convert list of email to array.
     *
     * @return
     */
    public static function sanitizeEmails($emails)
    {
        // Create customers if needed: Test <test1@example.com>
        if (is_array($emails)) {
            foreach ($emails as $i => $email) {
                preg_match("/^(.+)\s+([^\s]+)$/", $email ?? '', $m);
                if (count($m) == 3) {
                    $customer_name = trim($m[1]);
                    $email_address = trim($m[2]);

                    if ($customer_name) {
                        preg_match("/^([^\s]+)\s+([^\s]+)$/", $customer_name, $m_customer);
                        $customer_data = [];

                        if (count($m_customer) == 3) {
                            $customer_data['first_name'] = $m_customer[1];
                            $customer_data['last_name'] = $m_customer[2];
                        } else {
                            $customer_data['first_name'] = $customer_name;
                        }

                        Customer::create($email_address, $customer_data);
                    }

                    $emails[$i] = $email_address;
                }
            }
        }
        return \MailHelper::sanitizeEmails($emails);
    }

    /**
     * Get conversation URL.
     *
     * @return string
     */
    public function url($folder_id = null, $thread_id = null, $params = [])
    {
        if (!$folder_id) {
            $folder_id = $this->getCurrentFolder();
        }
        return self::conversationUrl($this->id, $folder_id, $thread_id, $params);
    }

    /**
     * Static function for retrieving URL.
     *
     * @param  [type] $id        [description]
     * @param  [type] $folder_id [description]
     * @param  [type] $thread_id [description]
     * @param  array  $params    [description]
     * @return [type]            [description]
     */
    public static function conversationUrl($id, $folder_id = null, $thread_id = null, $params = [])
    {
        $params = array_merge($params, ['id' => $id]);

        $params['folder_id'] = $folder_id;

        $url = route('conversations.view', $params);

        if ($thread_id) {
            $url .= '#thread-'.$thread_id;
        }

        return $url;
    }

    /**
     * Get CSS color of the status.
     *
     * @return string
     */
    public function getStatusColor()
    {
        return self::$status_colors[$this->getMainStatus()].'';
    }

    public function statusColor($status)
    {
        return self::$status_colors[self::toMainStatus($status)].'';
    }

    public static function statusName($status)
    {
        return self::statusCodeToName($status);
    }

    /**
     * Get folder ID from request or use the default one.
     */
    public function getCurrentFolder($default_folder_id = null)
    {
        $folder_id = self::getFolderParam();
        if ($folder_id) {
            return $folder_id;
        }
        if ($this->folder_id) {
            return $this->folder_id;
        } else {
            return $default_folder_id;
        }
    }

    public static function getFolderParam()
    {
        if (!empty(request()->folder_id)) {
            return request()->folder_id;
        } elseif (!empty(Input::get('folder_id'))) {
            return Input::get('folder_id');
        }

        return '';
    }

    /**
     * Check if conversation can be in the folder.
     */
    public function isInFolderAllowed($folder)
    {
        if (in_array($folder->type, Folder::$public_types)) {
            return $folder->id == $this->folder_id;
        } elseif ($folder->type == Folder::TYPE_MINE) {
            $user = auth()->user();
            if ($user && $user->id == $folder->user_id && $this->user_id == $user->id) {
                return true;
            } else {
                return false;
            }
        } else {
            // todo: check ConversationFolder here
            return \Eventy::filter('conversation.is_in_folder_allowed', false, $folder, $this);
        }

        return false;
    }

    /**
     * Check if conversation is starred.
     * For each user starred conversations are cached.
     */
    public function isStarredByUser($user_id = null)
    {
        if (!$user_id) {
            $user = auth()->user();
            if ($user) {
                $user_id = $user->id;
            } else {
                return false;
            }
        }
        $mailbox_id = $this->mailbox_id;

        // Get ids of all the conversations starred by user and cache them
        if (!isset(self::$starred_conversation_ids[$mailbox_id])) {
            
            self::$starred_conversation_ids[$mailbox_id] = self::getUserStarredConversationIds($mailbox_id, $user_id);
        }

        if (self::$starred_conversation_ids[$mailbox_id]) {
            return in_array($this->id, self::$starred_conversation_ids[$mailbox_id]);
        } else {
            return false;
        }
    }

    public static function clearStarredByUserCache($user_id, $mailbox_id)
    {
        if (!$user_id) {
            $user = auth()->user();
            if ($user) {
                $user_id = $user->id;
            } else {
                return false;
            }
        }
        \Cache::forget('user_starred_conversations_'.$user_id.'_'.$mailbox_id);
    }

    /**
     * Get IDs of the conversations starred by user.
     */
    public static function getUserStarredConversationIds($mailbox_id, $user_id = null)
    {
        return \Cache::rememberForever('user_starred_conversations_'.$user_id.'_'.$mailbox_id, function () use ($mailbox_id, $user_id) {
            // Get user's folder
            $folder = Folder::select('id')
                        ->where('mailbox_id', $mailbox_id)
                        ->where('user_id', $user_id)
                        ->where('type', Folder::TYPE_STARRED)
                        ->first();

            if ($folder) {
                return ConversationFolder::where('folder_id', $folder->id)
                    ->pluck('conversation_id')
                    ->toArray();
            } else {
                activity()
                    ->withProperties([
                        'error'    => "Folder not found (mailbox_id: $mailbox_id, user_id: $user_id)",
                     ])
                    ->useLog(\App\ActivityLog::NAME_SYSTEM)
                    ->log(\App\ActivityLog::DESCRIPTION_SYSTEM_ERROR);

                return [];
            }
        });
    }

    /**
     * Get text for the assignee.
     *
     * @return string
     */
    public function getAssigneeName($ucfirst = false, $user = null)
    {
        if (!$this->user_id) {
            if ($ucfirst) {
                return __('Anyone');
            } else {
                return __('anyone');
            }
        } elseif (($user && $this->user_id == $user->id) || (!$user && auth()->user() && $this->user_id == auth()->user()->id)) {
            if ($ucfirst) {
                return __('Me');
            } else {
                return __('me');
            }
        } elseif ($this->user) {
            return $this->user->getFullName();
        } else {
            return '';
        }
    }

    /**
     * Limit the query to the conversations assigned to the user.
     * To be used for the users who can see only assigned conversations.
     * Modules can override the condition via folder.only_assigned_condition filter.
     *
     * @return bool Always true: the condition has been applied.
     */
    public static function applyOnlyAssignedCondition($query, $user_id)
    {
        $applied = \Eventy::filter('folder.only_assigned_condition', false, $query, $user_id);
        if (!$applied) {
            $query->where('conversations.user_id', '=', $user_id);
            $applied = true;
        }

        return $applied;
    }

    /**
     * Check if the email address is on a trusted internal domain (APP_TRUSTED_REPLY_DOMAINS)
     * and someone on the customer side of the conversation has an address on the same domain:
     * the customer, the customer's emails or addresses mentioned in customer's emails
     * (From, To, Cc, Bcc), except for the mailbox's own addresses.
     *
     * It is used for replies from members of a group (Google Group, distribution list)
     * the customer wrote to: such members are not listed in the conversation directly
     * and the group membership can not be checked. A conversation found this way must
     * not change its customer or CC.
     * https://github.com/freescout-help-desk/freescout/issues/5898
     *
     * @param Conversation $conversation
     * @param string       $email
     * @param array        $own_emails  Mailbox email and aliases
     *
     * @return bool
     */
    public static function isConversationColleague($conversation, $email, $own_emails = [])
    {
        $email = Email::sanitizeEmail($email);

        if (!$conversation || !$email || !strstr($email, '@')) {
            return false;
        }

        $domain = strtolower(substr(strrchr($email, '@'), 1));
        $trusted_domains = array_map('strtolower', (array)config('app.trusted_reply_domains'));
        if (!$domain || !in_array($domain, $trusted_domains)) {
            return false;
        }

        $own_emails = array_map('strtolower', array_filter(array_map([Email::class, 'sanitizeEmail'], (array)$own_emails)));

        $emails = array_merge(
            [$conversation->customer_email],
            $conversation->getCcArray(),
            $conversation->getBccArray()
        );

        if ($conversation->customer_id) {
            $emails = array_merge(
                $emails,
                Email::where('customer_id', $conversation->customer_id)->pluck('email')->toArray()
            );
        }

        $threads = Thread::select(['id', 'from', 'to', 'cc', 'bcc', 'meta'])
            ->where('conversation_id', $conversation->id)
            ->where('type', Thread::TYPE_CUSTOMER)
            ->where('state', Thread::STATE_PUBLISHED)
            ->get();

        foreach ($threads as $thread) {
            if ($thread->isFromRestrictedSender()) {
                continue;
            }
            $emails = array_merge(
                $emails,
                [$thread->from],
                (array)$thread->getTo(),
                (array)$thread->getCc(),
                (array)$thread->getBcc()
            );
        }

        foreach ($emails as $value) {
            $value = strtolower((string)Email::sanitizeEmail($value));
            if (!$value || in_array($value, $own_emails) || !strstr($value, '@')) {
                continue;
            }
            if (strtolower(substr(strrchr($value, '@'), 1)) === $domain) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get query to fetch conversations by folder.
     */
    public static function getQueryByFolder($folder, $user_id)
    {
        // Get conversations from personal folder
        if ($folder->type == Folder::TYPE_MINE) {
            $query_conversations = self::where('mailbox_id', $folder->mailbox_id)
                ->whereIn('status', [self::STATUS_ACTIVE, self::STATUS_PENDING])
                ->where('state', self::STATE_PUBLISHED);

                // Applied below.
                //where('user_id', $user_id)

        // Assigned - do not show my conversations.
        } elseif ($folder->type == Folder::TYPE_ASSIGNED) {
            $query_conversations = $folder->conversations()
                // This condition also removes from result records with user_id = null
                ->where('user_id', '<>', $user_id)
                ->where('state', self::STATE_PUBLISHED);

        // Starred by user conversations.
        } elseif ($folder->type == Folder::TYPE_STARRED) {
            $starred_conversation_ids = self::getUserStarredConversationIds($folder->mailbox_id, $user_id);
            $query_conversations = self::whereIn('id', $starred_conversation_ids);

        // Conversations are connected to folder via conversation_folder table.
        } elseif ($folder->isIndirect()) {
            $query_conversations = self::select('conversations.*')
                //->where('conversations.mailbox_id', $folder->mailbox_id)
                ->join('conversation_folder', 'conversations.id', '=', 'conversation_folder.conversation_id')
                ->where('conversation_folder.folder_id', $folder->id);
            if ($folder->type != Folder::TYPE_DRAFTS) {
                $query_conversations->where('state', self::STATE_PUBLISHED);
            }

        // Deleted.
        } elseif ($folder->type == Folder::TYPE_DELETED) {
            $query_conversations = $folder->conversations()->where('state', self::STATE_DELETED);

        // Everything else.
        } else {
            $query_conversations = $folder->conversations()->where('state', self::STATE_PUBLISHED);
        }

        $assignee_condition_applied = false;

        // If show only assigned to the current user conversations.
        if (!\Helper::isConsole()
            && $user_id
            && $user = auth()->user()
        ) {
            if ($user->id == $user_id && $user->canSeeOnlyAssignedConversations()) {
                if ($folder->type != Folder::TYPE_DRAFTS) {
                    $assignee_condition_applied = self::applyOnlyAssignedCondition($query_conversations, $user_id);
                } else {
                    // Group the OR condition, otherwise it breaks folder scoping:
                    // (folder AND user_id) OR created_by_user_id.
                    $query_conversations->where(function ($q) use ($user_id) {
                        $q->where('user_id', '=', $user_id)
                            ->orWhere('created_by_user_id', '=', $user_id);
                    });
                }
            }
        }

        if ($folder->type == Folder::TYPE_MINE && !$assignee_condition_applied) {
            $query_conversations->where('user_id', $user_id);
        }

        return \Eventy::filter('folder.conversations_query', $query_conversations, $folder, $user_id);
    }

    /**
     * Replace vars in signature.
     * `data` contains extra info which can be used to build signature.
     */
    public function getSignatureProcessed($data = [], $escape = false, $mailbox = null)
    {
        if (!$mailbox) {
            $mailbox = $this->mailbox;
        }
        $replaced_text = $this->replaceTextVars($mailbox->signature, $data, $escape);

        // https://github.com/freescout-helpdesk/freescout/security/advisories/GHSA-fffc-phh8-5h4v
        $replaced_text = \Helper::stripDangerousTags($replaced_text);

        return \Eventy::filter('conversation.signature_processed', $replaced_text, $this, $data, $escape);
    }

    /**
     * Replace vars in the text.
     */
    public function replaceTextVars($text, $data = [], $escape = false)
    {
        if (!\MailHelper::hasVars($text)) {
            return $text;
        }

        if (empty($data['user'])) {
            // `user` should contain a user who replies to the conversation.
            $user = auth()->user();
            if (!$user && !empty($data['thread'])) {
                $user = $data['thread']->created_by_user;
            }
        } else {
            $user = $data['user'];
        }

        $data = [
            'mailbox'      => $this->mailbox,
            'conversation' => $this,
            'customer'     => $this->customer_cached,
            'user'         => $user,
        ];

        // Set variables
        return \MailHelper::replaceMailVars($text, $data, $escape);
    }

    /**
     * Change conversation customer.
     * Customer is changed using customer email, as each conversation has customer email.
     * Method also creates line item thread if customer changed by user.
     * Both by_user and by_customer can be null.
     */
    public function changeCustomer($customer_email, $customer = null, $by_user = null, $by_customer = null)
    {
        if (!$customer) {
            $email = Email::where('email', $customer_email)->first();
            if ($email) {
                $customer = $email->customer;
            } else {
                return false;
            }
        }

        if (!$customer_email) {
            $customer_email = $customer->getMainEmail();
        }

        $prev_customer_id = $this->customer_id;
        $prev_customer_email = $this->customer_email;

        $this->customer_email = $customer_email;
        $this->customer_id = $customer->id;
        $this->save();

        // Create line item thread
        if ($by_user) {
            $thread = new Thread();
            $thread->conversation_id = $this->id;
            $thread->user_id = $this->user_id;
            $thread->type = Thread::TYPE_LINEITEM;
            $thread->state = Thread::STATE_PUBLISHED;
            $thread->status = Thread::STATUS_NOCHANGE;
            $thread->action_type = Thread::ACTION_TYPE_CUSTOMER_CHANGED;
            $thread->action_data = $this->customer_email;
            $thread->source_via = Thread::PERSON_USER;
            $thread->source_type = Thread::SOURCE_TYPE_WEB;
            $thread->customer_id = $this->customer_id;
            $thread->created_by_user_id = $by_user->id;
            $thread->save();
        }

        event(new ConversationCustomerChanged($this, $prev_customer_id, $prev_customer_email, $by_user, $by_customer));

        return true;
    }

    /**
     * Move conversation to another mailbox.
     */
    public function moveToMailbox($mailbox, $user)
    {
        $prev_mailbox = clone $this->mailbox;

        // Make conversation Unassigned if current assignee does not have
        // access to the target mailbox.
        // https://github.com/freescout-help-desk/freescout/issues/5333
        if ($this->user_id && $this->user && !$this->user->can('view', $mailbox)) {
            $this->changeUser(self::USER_UNASSIGNED, $user, $create_thread = true);
        }

        foreach ($this->folders as $folder) {
            // Process indirect folders.
            if (!in_array($folder->type, Folder::$indirect_types)) {
                continue;
            }
            // Remove conversation from the folder.
            $this->removeFromFolder($folder->type, $folder->user_id);
            if ($folder->type == Folder::TYPE_STARRED) {
                self::clearStarredByUserCache($folder->user_id, $this->mailbox_id);
            }
        }

        // Remember original mailbox ID and do not overwrite it when moving again.
        if (!$this->getMeta(self::META_ORIG_MAILBOX_ID)) {
            $this->setMeta(self::META_ORIG_MAILBOX_ID, $this->getOrigMailboxId());
        }
        // We don't know how to replace $this->mailbox object.
        $this->mailbox_id = $mailbox->id;
        // Check assignee.
        if ($this->user_id && !in_array($this->user_id, $mailbox->userIdsHavingAccess())) {
            // Assign conversation to the user who moved it.
            $this->user_id = $user->id;
        }
        $this->updateFolder($mailbox);
        $this->save();

        foreach ($this->folders as $folder) {
            // Process indirect folders.
            if (!in_array($folder->type, Folder::$indirect_types)) {
                continue;
            }
            // If user has access to the new mailbox,
            // move conversation to the same folder in the new mailbox.
            if ($folder->user_id) {
                if ($folder->user->hasAccessToMailbox($mailbox->id)) {
                    foreach ($mailbox->folders as $mailbox_folder) {
                        if ($mailbox_folder->type == $folder->type) {
                            $this->addToFolder($folder->type, $folder->user_id);
                            if ($folder->type == Folder::TYPE_STARRED) {
                                self::clearStarredByUserCache($folder->user_id, $mailbox->id);
                            }
                            break;
                        }
                    }
                }
            } else {
                foreach ($mailbox->folders as $mailbox_folder) {
                    if ($mailbox_folder->type == $folder->type) {
                        $this->addToFolder($folder->type, $folder->user_id);
                        break;
                    }
                }
            }
        }

        // Add record to the conversation history.
        Thread::create($this, Thread::TYPE_LINEITEM, '', [
            'created_by_user_id' => $user->id,
            'user_id'     => $this->user_id,
            'state'       => Thread::STATE_PUBLISHED,
            'action_type' => Thread::ACTION_TYPE_MOVED_FROM_MAILBOX,
            // Store previous mailbox ID in action_data.
            'action_data' => $prev_mailbox->id,
            'source_via'  => Thread::PERSON_USER,
            'source_type' => Thread::SOURCE_TYPE_WEB,
            'customer_id' => $this->customer_id,
        ]);

        // Update counters.
        $prev_mailbox->updateFoldersCounters();
        $mailbox->updateFoldersCounters();

        $this->load('mailbox');

        event(new UserMovedConversation($this, /*$this->getLastReply(true),*/ $user->id, $prev_mailbox));

        \Eventy::action('conversation.moved', $this, $user, $prev_mailbox);

        return true;
    }
    /**
     * Merge conversations
     */
    public function mergeConversations($second_conversation, $user)
    {
        // Do not allow to merge with self.
        if ($second_conversation->id == $this->id) {
            return false;
        }

        // Do not allow to merge drafts: threads moved into a draft
        // are destroyed when the draft is discarded.
        if ($this->isDraft() || $second_conversation->isDraft()) {
            return false;
        }

        // Move all threads from old to new conversation.
        $moved_threads_count = 0;
        foreach ($second_conversation->threads as $thread) {
            if (!in_array($thread->type, [Thread::TYPE_LINEITEM, Thread::TYPE_NOTE])
                && $thread->state == Thread::STATE_PUBLISHED
            ) {
                $moved_threads_count++;
            }
            // Remember the mailbox the email has been fetched from.
            if ($thread->isCustomerMessage()) {
                $orig_mailbox_id = $thread->getOrigMailboxId($second_conversation);
                if ($orig_mailbox_id != $this->getOrigMailboxId()) {
                    $thread->setMeta(Thread::META_ORIG_MAILBOX_ID, $orig_mailbox_id);
                }
            }
            $thread->conversation_id = $this->id;
            $thread->setMeta(Thread::META_PREV_CONVERSATION, $second_conversation->id);
            $thread->save();
        }

        // Moving threads does not invoke ThreadObserver::created(),
        // so we update threads_count manually here.
        if ($moved_threads_count) {
            $this->threads_count += $moved_threads_count;
            //$this->save();

            $second_conversation->threads_count -= $moved_threads_count;
            $second_conversation->save();
        }

        $this->takeOverMergedState($second_conversation);
        $this->save();

        // Add record to the new conversation.
        Thread::create($this, Thread::TYPE_LINEITEM, '', [
            'created_by_user_id' => $user->id,
            'user_id'     => $this->user_id,
            'state'       => Thread::STATE_PUBLISHED,
            'action_type' => Thread::ACTION_TYPE_MERGED,
            'source_via'  => Thread::PERSON_USER,
            'source_type' => Thread::SOURCE_TYPE_WEB,
            'customer_id' => $this->customer_id,
            'meta'        => [Thread::META_MERGED_WITH_CONV => $second_conversation->id],
        ]);

        // Add record to the old conversation.
        Thread::create($second_conversation, Thread::TYPE_LINEITEM, '', [
            'created_by_user_id' => $user->id,
            'user_id'     => $second_conversation->user_id,
            'state'       => Thread::STATE_PUBLISHED,
            'action_type' => Thread::ACTION_TYPE_MERGED,
            'source_via'  => Thread::PERSON_USER,
            'source_type' => Thread::SOURCE_TYPE_WEB,
            'customer_id' => $second_conversation->customer_id,
            'meta'        => [Thread::META_MERGED_INTO_CONV => $this->id],
        ]);

        if ($second_conversation->has_attachments && !$this->has_attachments) {
            $this->has_attachments = true;
            $this->save();
        }

        // Move star mark.
        $mailbox_star_folders = Folder::where('mailbox_id', $second_conversation->mailbox_id)
            ->where('type', Folder::TYPE_STARRED)
            ->get();

        $conv_star_folder_ids = ConversationFolder::select('folder_id')
            ->whereIn('folder_id', $mailbox_star_folders->pluck('id'))
            ->where('conversation_id', $second_conversation->id)
            ->pluck('folder_id');

        foreach ($conv_star_folder_ids as $conv_star_folder_id) {
            $folder = $mailbox_star_folders->find($conv_star_folder_id);
            if ($folder->user) {
                $this->star($folder->user);
                $second_conversation->unstar($folder->user);
            }
        }

        // Move followers.
        $this->load('followers');
        foreach ($second_conversation->followers as $follower) {
            // Assignee does not follow the conversation, see setUser().
            if ($follower->user_id != $this->user_id && !$this->isUserFollowing($follower->user_id)) {
                $moved_follower = $follower->replicate();
                $moved_follower->conversation_id = $this->id;
                $moved_follower->save();
            }
            $follower->delete();
        }

        // Draft replies have been moved along with other threads.
        $this->maybeAddToDrafts();

        // Delete old conversation.
        $second_conversation->deleteToFolder($user);

        // Update counters.
        $this->mailbox->updateFoldersCounters();
        if ($this->mailbox_id != $second_conversation->mailbox_id) {
            $second_conversation->mailbox->updateFoldersCounters();
        }

        \Eventy::action('conversation.merged', $this, $second_conversation, $user);

        return true;
    }

    /**
     * Make the conversation active and take the last reply data from
     * the merged conversation if it is active or has a newer reply.
     * Does not save the conversation.
     */
    public function takeOverMergedState($second_conversation)
    {
        if ($second_conversation->status == self::STATUS_ACTIVE) {
            $this->status = self::STATUS_ACTIVE;
            $this->updateFolder();
        }

        $last_reply_at = $this->last_reply_at ?: $this->created_at;
        $second_last_reply_at = $second_conversation->last_reply_at ?: $second_conversation->created_at;

        if ($second_last_reply_at && (!$last_reply_at || $second_last_reply_at->gt($last_reply_at))) {
            $this->last_reply_at = $second_last_reply_at;
            $this->last_reply_from = $second_conversation->last_reply_from;
            $this->preview = $second_conversation->preview;
        }
    }

    public function star($user)
    {
        $this->addToFolder(Folder::TYPE_STARRED, $user->id);
        self::clearStarredByUserCache($user->id, $this->mailbox_id);
        $this->mailbox->updateFoldersCounters(Folder::TYPE_STARRED);
    }

    public function unstar($user)
    {
        $this->removeFromFolder(Folder::TYPE_STARRED, $user->id);
        self::clearStarredByUserCache($user->id, $this->mailbox_id);
        $this->mailbox->updateFoldersCounters(Folder::TYPE_STARRED);
    }

    /**
     * Get all users for conversations in one query.
     */
    public static function loadUsers($conversations)
    {
        $user_ids = $conversations->pluck('user_id')->unique()->toArray();
        if (!$user_ids || (count($user_ids) == 1 && empty($user_ids[0]))) {
            return;
        }

        $users = User::whereIn('id', $user_ids)->get();
        if (!$users) {
            return;
        }

        foreach ($conversations as $conversation) {
            if (empty($conversation->user_id)) {
                continue;
            }
            foreach ($users as $user) {
                if ($user->id == $conversation->user_id) {
                    $conversation->user = $user;

                    continue 2;
                }
            }
        }
    }

    /**
     * Get all customers for conversations in one query.
     */
    public static function loadCustomers($conversations)
    {
        $ids = $conversations->pluck('customer_id')->unique()->toArray();
        if (!$ids) {
            return;
        }

        $customers = Customer::whereIn('id', $ids)->get();
        if (!$customers) {
            return;
        }

        foreach ($conversations as $conversation) {
            if (empty($conversation->customer_id)) {
                continue;
            }
            foreach ($customers as $customer) {
                if ($customer->id == $conversation->customer_id) {
                    $conversation->customer = $customer;

                    continue 2;
                }
            }
        }
    }

    /**
     * Get users who deleted conversations in one query.
     */
    public static function loadDeletedByUsers($conversations)
    {
        $ids = $conversations->pluck('id')->unique()->toArray();
        if (!$ids) {
            return;
        }

        $threads = Thread::whereIn('conversation_id', $ids)
            ->where('action_type', Thread::ACTION_TYPE_DELETED_TICKET)
            ->orderBy('id')
            ->get()
            ->groupBy('conversation_id');

        $user_ids = [];
        foreach ($threads as $group) {
            $thread = $group->last();
            if ($thread && $thread->created_by_user_id) {
                $user_ids[] = $thread->created_by_user_id;
            }
        }

        $users = $user_ids ? User::whereIn('id', array_unique($user_ids))->get()->keyBy('id') : collect();

        foreach ($conversations as $conversation) {
            $group = $threads->get($conversation->id);
            $thread = $group ? $group->last() : null;
            $conversation->setRelation('deleted_by_user', ($thread && isset($users[$thread->created_by_user_id]))
                ? $users[$thread->created_by_user_id]
                : null);
        }
    }

    /**
     * Load mailboxes.
     */
    public static function loadMailboxes($conversations)
    {
        $ids = $conversations->pluck('mailbox_id')->unique()->toArray();
        if (!$ids) {
            return;
        }

        $mailboxes = Mailbox::whereIn('id', $ids)->get();
        if (!$mailboxes) {
            return;
        }

        foreach ($conversations as $conversation) {
            if (empty($conversation->mailbox_id)) {
                continue;
            }
            foreach ($mailboxes as $mailbox) {
                if ($mailbox->id == $conversation->mailbox_id) {
                    $conversation->mailbox = $mailbox;

                    continue 2;
                }
            }
        }
    }

    public function getSubject()
    {
        if ($this->subject) {
            return $this->subject;
        } else {
            return __('(no subject)');
        }
    }

    /**
     * Add conversation to folder via conversation_folder table.
     */
    public function addToFolder($folder_type, $user_id = null)
    {
        // Find folder.
        $folder_query = Folder::where('mailbox_id', $this->mailbox_id)
                    ->where('type', $folder_type);
        if ($user_id) {
            $folder_query->where('user_id', $user_id);
        }
        $folder = $folder_query->first();

        if (!$folder) {
            return false;
        }

        $values = [
            'folder_id'       => $folder->id,
            'conversation_id' => $this->id,
        ];
        $folder_exists = ConversationFolder::select('id')->where($values)->first();
        if (!$folder_exists) {
            // This throws an exception if record exists
            $this->folders()->attach($folder->id);
        }
        $folder->updateCounters();

        // updateOrCreate does not create properly with ManyToMany
        // $values = [
        //     'folder_id' => $folder->id,
        //     'conversation_id' => $this->id,
        // ];
        // ConversationFolder::updateOrCreate($values, $values);
        
        return true;
    }

    /**
     * When removing from Starred folder, don't forget to clear cache using clearStarredByUserCache()
     */
    public function removeFromFolder($folder_type, $user_id = null)
    {
        // Find folder
        $folder_query = Folder::where('mailbox_id', $this->mailbox_id)
                    ->where('type', $folder_type);
        
        if ($user_id) {
            $folder_query->where('user_id', $user_id);
        }
        $folder = $folder_query->first();

        if (!$folder) {
            return false;
        }

        $this->folders()->detach($folder->id);
        $folder->updateCounters();

        return true;
    }

    /**
     * Remove conversation from drafts folder if there are no draft threads in conversation.
     */
    public function maybeRemoveFromDrafts()
    {
        $has_drafts = Thread::where('conversation_id', $this->id)
                        ->where('state', Thread::STATE_DRAFT)
                        ->select('id')
                        ->first();
        if (!$has_drafts) {
            $this->removeFromFolder(Folder::TYPE_DRAFTS);

            return true;
        }

        return false;
    }

    /**
     * Add conversation to drafts folder if there are draft threads in conversation.
     */
    public function maybeAddToDrafts()
    {
        $has_drafts = Thread::where('conversation_id', $this->id)
                        ->where('state', Thread::STATE_DRAFT)
                        ->exists();
        if ($has_drafts) {
            $this->addToFolder(Folder::TYPE_DRAFTS);
        }
    }

    /**
     * Delete threads and everything connected to threads.
     */
    public function deleteThreads()
    {
        $this->threads->each(function ($thread, $i) {
            $thread->deleteThread();
        });
    }

    /**
     * Get waiting since time for the conversation.
     *
     * @param [type] $folder [description]
     *
     * @return [type] [description]
     */
    public function getWaitingSince($folder = null)
    {
        if (!$folder) {
            $folder = $this->folder;
        }
        $waiting_since_field = $folder->getWaitingSinceField();
        if ($waiting_since_field) {
            // For phone conversations.
            if (empty($this->$waiting_since_field)) {
                $waiting_since_field = 'updated_at';
            }
            return \App\User::dateDiffForHumans($this->$waiting_since_field);
        } else {
            return '';
        }
    }

    /**
     * Get type name.
     */
    public function getTypeName()
    {
        return self::typeToName($this->type);
    }

    /**
     * Get type name .
     */
    public static function typeToName($type)
    {
        $name = '';

        switch ($type) {
            case self::TYPE_EMAIL:
                $name = __('Email');
                break;

            case self::TYPE_PHONE:
                $name = __('Phone');
                break;

            case self::TYPE_CHAT:
                $name = __('Chat');
                break;

            default:
                $name = \Eventy::filter('conversation.type_name', $type);
                break;
        }

        return $name;
    }

    /**
     * Get emails which should be excluded from CC and BCC.
     */
    public function getExcludeArray($mailbox = null)
    {
        if (!$mailbox) {
            $mailbox = $this->mailbox;
        }
        $customer_emails = [$this->customer_email];
        if (strstr($this->customer_email ?? '', ',')) {
            // customer_email contains mutiple addresses (when new conversation for multiple recipients created)
            $customer_emails = explode(',', $this->customer_email);
        }
        return array_merge($mailbox->getEmails(), $customer_emails);
    }

    /**
     * Is it an email conversation.
     */
    public function isEmail()
    {
        return ($this->type == self::TYPE_EMAIL);
    }

    /**
     * Is it as phone conversation.
     */
    public function isPhone()
    {
        return ($this->type == self::TYPE_PHONE);
    }

    /**
     * Is it as custom conversation.
     */
    public function isCustom()
    {
        return ($this->type == self::TYPE_CUSTOM);
    }

    /**
     * Is it as chat conversation.
     */
    public function isChat()
    {
        return ($this->type == self::TYPE_CHAT);
    }

    /**
     * Get information on viewers for conversation table.
     * Returns users in "users" key with the current user excluded: replying users first, then viewing users.
     */
    public static function getViewersInfo($conversations, $fields = ['id', 'first_name', 'last_name'], $exclude_user_ids = [])
    {
        $viewers_cache = \Cache::get('conv_view');
        $viewers = [];
        $user_ids = [];
        // Skip stale records not yet removed by freescout:check-conv-viewers.
        // Dates have 'Y-m-d H:i:s' format, so they can be compared as strings.
        // https://github.com/freescout-help-desk/freescout/pull/5670
        $min_date = \Carbon\Carbon::now()->subSeconds(30)->toDateTimeString();
        foreach ($conversations as $conversation) {
            if (empty($viewers_cache[$conversation->id]) || !is_array($viewers_cache[$conversation->id])) {
                continue;
            }
            $replying = [];
            $viewing = [];
            foreach ($viewers_cache[$conversation->id] as $user_id => $viewer) {
                if (in_array($user_id, $exclude_user_ids)
                    || empty($viewer['t'])
                    || $viewer['t'] < $min_date
                ) {
                    continue;
                }
                $item = [
                    'user'     => null,
                    'user_id'  => $user_id,
                    'replying' => !empty($viewer['r']),
                ];
                if ($item['replying']) {
                    $replying[] = $item;
                } else {
                    $viewing[] = $item;
                }
                $user_ids[] = $user_id;
            }
            // Replying viewers go first.
            $list = array_merge($replying, $viewing);
            if ($list) {
                // First viewer is kept on the top level for backward compatibility.
                $viewers[$conversation->id] = $list[0];
                $viewers[$conversation->id]['users'] = $list;
            }
        }
        // Get all viewing users in one query
        if ($user_ids) {
            $user_ids = array_unique($user_ids);
            $users = User::select($fields)->whereIn('id', $user_ids)->get()->keyBy('id');

            foreach ($viewers as $conversation_id => $viewer) {
                foreach ($viewer['users'] as $i => $item) {
                    if (!empty($users[$item['user_id']])) {
                        $viewers[$conversation_id]['users'][$i]['user'] = $users[$item['user_id']];
                    } else {
                        // User not found in DB.
                        unset($viewers[$conversation_id]['users'][$i]);
                    }
                }
                // Remove not found users.
                $viewers[$conversation_id]['users'] = array_values($viewers[$conversation_id]['users']);
                if (!$viewers[$conversation_id]['users']) {
                    unset($viewers[$conversation_id]);
                    continue;
                }
                $first_user = $viewers[$conversation_id]['users'][0];
                $viewers[$conversation_id]['user'] = $first_user['user'];
                $viewers[$conversation_id]['user_id'] = $first_user['user_id'];
                $viewers[$conversation_id]['replying'] = $first_user['replying'];
            }
        }
        return $viewers;
    }

    public function changeSubject($new_subject, $user = null)
    {
        $prev_subject = $this->subject;

        $this->subject = $new_subject;
        $this->save();

        \Eventy::action('conversation.subject_changed', $this, $user, $prev_subject);
    }

    public function changeState($new_state, $user = null)
    {
        if (!array_key_exists($new_state, self::$states)) {
            return;
        }
        
        $prev_state = $this->state;

        $this->state = $new_state;
        $this->save();

        \Eventy::action('conversation.state_changed', $this, $user, $prev_state);
    }

    public function changeStatus($new_status, $user = null, $create_thread = true)
    {
        if (!array_key_exists((int)$new_status, self::$statuses)) {
            return;
        }

        if (!$user) {
            $user = new User();
        }
        
        $prev_status = $this->status;

        $this->setStatus($new_status, $user);
        $this->save();

        // Create lineitem thread
        if ($create_thread) {
            $thread = new Thread();
            $thread->conversation_id = $this->id;
            $thread->user_id = $this->user_id;
            $thread->type = Thread::TYPE_LINEITEM;
            $thread->state = Thread::STATE_PUBLISHED;
            $thread->status = $this->status;
            $thread->action_type = Thread::ACTION_TYPE_STATUS_CHANGED;
            $thread->source_via = Thread::PERSON_USER;
            // todo: this need to be changed for API
            $thread->source_type = Thread::SOURCE_TYPE_WEB;
            $thread->customer_id = $this->customer_id;
            $thread->created_by_user_id = $user ? $user->id : null;
            $thread->save();
        }

        event(new ConversationStatusChanged($this));
        \Eventy::action('conversation.status_changed', $this, $user ?? null, $changed_on_reply = false, $prev_status);
    }

    public function changeUser($new_user_id, $user, $create_thread = true)
    {
        $prev_user_id = $this->user_id;

        $this->setUser($new_user_id);
        $this->save();

        if ($create_thread) {
            // Create lineitem thread
            $thread = new Thread();
            $thread->conversation_id = $this->id;
            $thread->user_id = $this->user_id;
            $thread->type = Thread::TYPE_LINEITEM;
            $thread->state = Thread::STATE_PUBLISHED;
            $thread->status = Thread::STATUS_NOCHANGE;
            $thread->action_type = Thread::ACTION_TYPE_USER_CHANGED;
            $thread->source_via = Thread::PERSON_USER;
            // todo: this need to be changed for API
            $thread->source_type = Thread::SOURCE_TYPE_WEB;
            $thread->customer_id = $this->customer_id;
            $thread->created_by_user_id = $user->id;
            $thread->save();
        }

        event(new ConversationUserChanged($this, $user));
        \Eventy::action('conversation.user_changed', $this, $user, $prev_user_id);
    }

    public function deleteToFolder($user, $update_folders_counters = true)
    {
        //$folder_id = $this->getCurrentFolder();

        $prev_state = $this->state;
        $this->state = Conversation::STATE_DELETED;
        $this->user_updated_at = date('Y-m-d H:i:s');
        $this->updateFolder();
        $this->save();

        // Create lineitem thread
        $thread = new Thread();
        $thread->conversation_id = $this->id;
        $thread->user_id = $this->user_id;
        $thread->type = Thread::TYPE_LINEITEM;
        $thread->state = Thread::STATE_PUBLISHED;
        $thread->status = Thread::STATUS_NOCHANGE;
        $thread->action_type = Thread::ACTION_TYPE_DELETED_TICKET;
        $thread->source_via = Thread::PERSON_USER;
        // todo: this need to be changed for API
        $thread->source_type = Thread::SOURCE_TYPE_WEB;
        $thread->customer_id = $this->customer_id;
        $thread->created_by_user_id = $user->id;
        $thread->save();

        // Remove conversation from drafts folder.
        $this->removeFromFolder(Folder::TYPE_DRAFTS);

        // Recalculate only old and new folders.
        if ($update_folders_counters) {
            $this->mailbox->updateFoldersCounters();
        }

        \Eventy::action('conversation.deleted', $this, $user);
        \Eventy::action('conversation.state_changed', $this, $user, $prev_state);
    }

    public function deleteForever()
    {
        self::deleteConversationsForever([$this->id]);
    }

    public static function deleteConversationsForever($conversation_ids)
    {
        \Eventy::action('conversations.before_delete_forever', $conversation_ids);

        Conversation::deleteWebsiteNotifications($conversation_ids);

        $folder_ids = [];

        //$conversation_ids = $conversations->pluck('id')->toArray();
        for ($i=0; $i < ceil(count($conversation_ids) / \Helper::IN_LIMIT); $i++) { 

            $ids = array_slice($conversation_ids, $i*\Helper::IN_LIMIT, \Helper::IN_LIMIT);

            // Delete attachments.
            $thread_ids = Thread::whereIn('conversation_id', $ids)->pluck('id')->toArray();
            Attachment::deleteByThreadIds($thread_ids);

            // Collect folders IDs.
            $folder_ids = array_merge($folder_ids, ConversationFolder::whereIn('conversation_id', $ids)
                ->distinct()
                ->pluck('folder_id')
                ->toArray()
            );
            $folder_ids = array_unique($folder_ids);
            $folder_ids = array_merge($folder_ids, Conversation::whereIn('id', $ids)
                ->distinct()
                ->pluck('folder_id')
                ->toArray()
            );
            $folder_ids = array_unique($folder_ids);

            // Observers do not react on this kind of deleting.

            // Delete threads.
            Thread::whereIn('conversation_id', $ids)->delete();

            // Delete followers.
            Follower::whereIn('conversation_id', $ids)->delete();

            // Delete conversations.
            Conversation::whereIn('id', $ids)->delete();

            // Delete links to folders.
            ConversationFolder::whereIn('conversation_id', $ids)->delete();
        }

        // Update folders counters.
        for ($i=0; $i < ceil(count($folder_ids) / \Helper::IN_LIMIT); $i++) { 

            $ids = array_slice($folder_ids, $i*\Helper::IN_LIMIT, \Helper::IN_LIMIT);

            // Update counters.
            $folders = Folder::whereIn('id', $ids)->get();
            foreach ($folders as $folder) {
                if ($folder->type == Folder::TYPE_STARRED) {
                    self::clearStarredByUserCache($folder->user_id, $folder->mailbox_id);
                }
                $folder->updateCounters();
            }
        }
    }

    /**
     * Delete website notifications for conversations.
     */
    public static function deleteWebsiteNotifications($conversation_ids)
    {
        if (empty($conversation_ids)) {
            return;
        }

        $user_ids = [];

        foreach (array_chunk(array_values(array_unique($conversation_ids)), \Helper::IN_LIMIT) as $ids) {
            $notifications = \Illuminate\Notifications\DatabaseNotification::whereIn('conversation_id', $ids)
                ->get(['notifiable_id', 'notifiable_type']);

            foreach ($notifications as $notification) {
                if ($notification->notifiable_type == User::class) {
                    $user_ids[$notification->notifiable_id] = $notification->notifiable_id;
                }
            }

            \Illuminate\Notifications\DatabaseNotification::whereIn('conversation_id', $ids)->delete();
        }

        if ($user_ids) {
            User::clearWebsiteNotificationsCacheForUsers($user_ids);
        }
    }

    /**
     * Create note or reply.
     */
    public function createUserThread($user, $body, $data = [])
    {
        // Create thread
        $thread = Thread::create($this, $data['type'] ?? Thread::TYPE_MESSAGE, $body, $data, false);
        $thread->source_via = Thread::PERSON_USER;
        $thread->source_type = Thread::SOURCE_TYPE_WEB;
        $thread->user_id = $this->user_id;
        $thread->status = $this->status;
        $thread->state = Thread::STATE_PUBLISHED;
        $thread->customer_id = $this->customer_id;
        $thread->created_by_user_id = $user->id;
        $thread->edited_by_user_id = null;
        $thread->edited_at = null;
        $thread->body = $body;
        $thread->setTo($this->customer_email);

        if ($thread->type != Thread::TYPE_NOTE) {
            // Like a reply from the editor, copy the conversation's CC and BCC
            // unless the caller passed its own.
            if (!array_key_exists('cc', $data)) {
                $thread->setCc($this->getCcArray());
            }
            if (!array_key_exists('bcc', $data)) {
                $thread->setBcc($this->getBccArray());
            }
        }
        $thread->save();

        // Update folders counters
        $this->mailbox->updateFoldersCounters();

        if ($thread->type == Thread::TYPE_NOTE) {
            event(new UserAddedNote($this, $thread));
            \Eventy::action('conversation.note_added', $this, $thread);
        } else {
            event(new UserReplied($this, $thread));
            \Eventy::action('conversation.user_replied', $this, $thread);
        }
    }

    public function forward($user, $body, $to = '', $data = [], $include_attachments = false)
    {
        // Copy the attachments before anything is saved or sent. Conversations
        // can be deleted along with attachments, so files are not shared.
        $attachment_copies = [];
        if ($include_attachments) {
            $attachment_sets = [];
            foreach ($this->getReplies() as $reply_thread) {
                $attachment_sets[] = $reply_thread->attachments->filter(function ($attachment) {
                    try {
                        if ($attachment->fileExists()) {
                            return true;
                        }
                    } catch (\Throwable $e) {
                        // The storage can not be checked, let copying fail on it.
                        return true;
                    }
                    // The file is already lost, it should not block forwarding.
                    \Log::error('[Conversation::forward()] Attachment file is missing, skipped. Attachment ID: '.$attachment->id);

                    return false;
                });
            }
            $attachment_copies = Attachment::duplicateSets($attachment_sets);
            if ($attachment_copies === null) {
                return false;
            }
        }

        // Create thread
        $thread = Thread::create($this, $data['type'] ?? Thread::TYPE_NOTE, $body, $data, false);
        $thread->source_via = Thread::PERSON_USER;
        $thread->source_type = Thread::SOURCE_TYPE_WEB;
        $thread->user_id = $this->user_id;
        $thread->status = $this->status;
        $thread->state = Thread::STATE_PUBLISHED;
        $thread->customer_id = $this->customer_id;
        $thread->created_by_user_id = $user->id;
        $thread->edited_by_user_id = null;
        $thread->edited_at = null;
        $thread->body = $body;
        $thread->setTo($to);

        // Create forwarded conversation.
        $now = date('Y-m-d H:i:s');
        $forwarded_conversation = $this->replicate();
        $forwarded_conversation->type = Conversation::TYPE_EMAIL;
        $forwarded_conversation->setPreview($thread->body);
        $forwarded_conversation->created_by_user_id = $user->id;
        $forwarded_conversation->source_via = Conversation::PERSON_USER;
        $forwarded_conversation->source_type = Conversation::SOURCE_TYPE_WEB;
        $forwarded_conversation->threads_count = 0; // Counter will be incremented in ThreadObserver.
        $forwarded_customer = Customer::create($to);
        $forwarded_conversation->customer_id = $forwarded_customer->id;
        $forwarded_conversation->customer_email = $to;
        $forwarded_conversation->subject = 'Fwd: '.$forwarded_conversation->subject;
        $forwarded_conversation->setCc(array_merge(Conversation::sanitizeEmails($data['cc'] ?? []), [$to]));
        $forwarded_conversation->setBcc($data['bcc'] ?? []);
        $forwarded_conversation->last_reply_at = $now;
        $forwarded_conversation->last_reply_from = Conversation::PERSON_USER;
        $forwarded_conversation->user_updated_at = $now;
        $forwarded_conversation->updateFolder();
        $forwarded_conversation->save();

        $forwarded_thread = $thread->replicate();

        // Set forwarding meta data.
        $thread->subtype = Thread::SUBTYPE_FORWARD;
        $thread->setMeta(Thread::META_FORWARD_CHILD_CONVERSATION_NUMBER, $forwarded_conversation->number);
        $thread->setMeta(Thread::META_FORWARD_CHILD_CONVERSATION_ID, $forwarded_conversation->id);

        $thread->save();

        // Save forwarded thread.
        $forwarded_thread->conversation_id = $forwarded_conversation->id;
        $forwarded_thread->type = Thread::TYPE_MESSAGE;
        $forwarded_thread->subtype = null;
        $forwarded_thread->setTo($to);
        // if ($attachments_info['has_attachments']) {
        //     $forwarded_thread->has_attachments = true;
        // }
        $forwarded_thread->setMeta(Thread::META_FORWARD_PARENT_CONVERSATION_NUMBER, $this->number);
        $forwarded_thread->setMeta(Thread::META_FORWARD_PARENT_CONVERSATION_ID, $this->id);
        $forwarded_thread->setMeta(Thread::META_FORWARD_PARENT_THREAD_ID, $thread->id);
        $forwarded_thread->save();

        // Add attachments if needed.
        $has_attachments = false;
        foreach ($attachment_copies as $copies) {
            foreach ($copies as list($attachment, $copy)) {
                $copy->thread_id = $forwarded_thread->id;
                if (!$copy->save()) {
                    throw new \Exception('Could not attach file: '.$copy->file_name);
                }
                $has_attachments = true;
            }
        }
        if ($has_attachments) {
            $forwarded_thread->has_attachments = true;
            $forwarded_thread->save();
            $forwarded_conversation->has_attachments = true;
            $forwarded_conversation->save();
        }

        // Update folders counters
        $this->mailbox->updateFoldersCounters();

        // Notifications to users not sent.
        event(new UserAddedNote($this, $thread));
        // To send email with forwarded conversation.
        event(new UserReplied($forwarded_conversation, $forwarded_thread));
        \Eventy::action('conversation.user_forwarded', $this, $thread, $forwarded_conversation, $forwarded_thread);
    }

    // public function getEmailHistoryCode()
    // {
    //     return self::$email_history_codes[(int)$this->email_history] ?? 'global';
    // }

    public static function getEmailHistoryName($code)
    {
        $label = '';

        switch ($code) {
            case 'global':
                $label = __('Default');
                $label .= ' ('.self::getEmailHistoryName(config('app.email_conv_history')).')';
                break;
            case 'none':
                $label = __('Do not include previous messages');
                break;
            case 'last':
                $label = __('Include the last message');
                break;
            case 'full':
                $label = __('Send full conversation history');
                break;
        }

        return $label;
    }

    /**
     * Create conversation.
     *
     * $threads should go from old to new.
     */
    public static function create($data, $threads, $customer)
    {
        // Detect source_via.
        $source_via = $data['source_via'] ?? 0;
        if (!$source_via && !empty($threads[0])) {
            if (!empty($threads[0]['type']) && $threads[0]['type'] == Thread::TYPE_CUSTOMER) {
                $source_via = self::PERSON_CUSTOMER;
            } else {
                $source_via = self::PERSON_USER;
            }
        }

        $conversation = new Conversation();
        $conversation->type = $data['type'];
        $conversation->subject = $data['subject'];
        $conversation->mailbox_id = $data['mailbox_id'];
        $conversation->source_via = $source_via;
        $conversation->source_type = $data['source_type'];
        $conversation->customer_id = $customer->id;
        $conversation->customer_email = $customer->getMainEmail().'';
        $conversation->state = $data['state'] ?? Conversation::STATE_PUBLISHED;
        $conversation->imported = (int)($data['imported'] ?? false);
        $conversation->closed_at = $data['closed_at'] ?? null;
        $conversation->channel = $data['channel'] ?? null;
        // Customer's channel ID the conversation is held with.
        // A customer can have several channel IDs for the same channel.
        $conversation->channel_id = null;
        if ($conversation->channel) {
            $conversation->channel_id = $data['channel_id']
                ?? $customer->getCachedChannelId($conversation->channel)
                ?: $customer->getChannelId($conversation->channel);
        }
        $conversation->preview = '';

        // Phone conversation is always pending.
        if ($conversation->isPhone()) {
            $conversation->status = Conversation::STATUS_PENDING;
        }

        // Set assignee
        $conversation->user_id = null;
        if (!empty($data['user_id'])) {
            $user_assignee = User::find($data['user_id']);
            if ($user_assignee) {
                $conversation->user_id = $user_assignee->id;
            }
        }

        $conversation->updateFolder();
        $conversation->save();

        // Create threads.
        $threads = array_reverse($threads);
        $thread_created = false;
        $last_customer_id = null;
        $thread_result = null;
        foreach ($threads as $thread) {

            $thread['conversation_id'] = $conversation->id;

            if ($conversation->imported) {
                $thread['imported'] = true;
            }
            if (!empty($data['status'])) {
                $thread['status'] = $data['status'];
            }

            $thread_result = Thread::createExtended($thread, $conversation, $customer, false);
            if ($thread_result) {
                $thread_created = true;
            }
        }

        // If no threads created, delete conversation
        if (!$thread_created) {
            $conversation->delete();
            return false;
        }

        // Restore customer if needed.
        // if ($last_customer_id && $last_customer_id != $customer->id) {
        //     // Otherwise it does not save.
        //     $conversation = $conversation->fresh();
        //     $conversation->customer_id = $customer->id;
        //     $conversation->customer_email = $customer->getMainEmail();
        //     $conversation->save();
        // }

        // Update folders counters
        $conversation->mailbox->updateFoldersCounters();

        return [
            'conversation' => $conversation,
            'thread' => $thread_result
        ];
    }

    public function getChannelName()
    {
        return self::channelCodeToName($this->channel);
    }

    public static function channelCodeToName($channel)
    {
        return \Eventy::filter('channel.name', '', $channel);
    }

    /**
     * Create conversation subject from the message.
     *
     * @param string $text
     * @param bool   $is_html Pass false for plain text, so that the text
     *                        looking like HTML tags is not removed.
     *
     * @return string
     */
    public static function subjectFromText($text, $is_html = true)
    {
        if ($is_html) {
            return \Helper::textPreview($text, self::SUBJECT_LENGTH);
        }

        // Replace new lines and multiple spaces with one space.
        $text = preg_replace('/\s+/u', ' ', $text ?? '') ?? $text;

        return mb_substr(trim($text), 0, self::SUBJECT_LENGTH);
    }

    public static function refreshConversations($conversation, $thread)
    {
        \App\Events\RealtimeConvNewThread::dispatchSelf($thread);
        \App\Events\RealtimeMailboxNewThread::dispatchSelf($conversation->mailbox_id, $thread->id, (int)$conversation->isChat(), $thread->state, $thread->type);
        // Alerts about new conversations in a mailbox.
        \App\Events\RealtimeChat::dispatchSelf($conversation->mailbox_id, $thread->id, (int)$conversation->isChat(), $thread->type);
        // Alerts about new conversations in a folder.
        \App\Events\RealtimeConvList::dispatchSelf($conversation->folder_id, $thread->id);
    }

    public static function getConvTableSorting($request = null)
    {
        if (!$request) {
            $request = request();
        }

        $result = [
            'sort_by' => 'date',
            'order' => 'desc',
        ];

        $result = \Eventy::filter('conversations.table_sorting', $result);

        if (!empty($request->sorting['sort_by']) && !empty($request->sorting['order']) &&
            in_array($request->sorting['sort_by'], ['subject', 'number', 'date']) &&
            in_array($request->sorting['order'], ['asc', 'desc'])
        ) {
            $result['sort_by'] = $request->sorting['sort_by'];
            $result['order'] = $request->sorting['order'];
        }

        return $result;
    }

    /**
     * Convert a date picked by the user (a day in the user's time zone)
     * into the start or the end of that day in the app time zone,
     * as created_at is stored in the app time zone.
     *
     * @param string    $date
     * @param User|null $user
     * @param bool      $end_of_day
     *
     * @return string|null
     */
    public static function getSearchDateBound($date, $user = null, $end_of_day = false)
    {
        if (!$user) {
            $user = auth()->user();
        }
        $app_timezone = config('app.timezone') ?: User::DEFAULT_TIMEZONE;
        $user_timezone = ($user && $user->timezone) ? $user->timezone : $app_timezone;

        $carbon = \Helper::carbonDateParse($date, $user_timezone);
        if (!$carbon) {
            return null;
        }
        if ($end_of_day) {
            $carbon->endOfDay();
        } else {
            $carbon->startOfDay();
        }
        $carbon->setTimezone($app_timezone);

        return $carbon->format('Y-m-d H:i:s');
    }

    public static function search($q, $filters, $user = null, $query_conversations = null, $group_by = [])
    {
        $mailbox_ids = [];

        // Like is case insensitive.
        $like = '%'.mb_strtolower($q).'%';

        if (!$query_conversations) {
            $query_conversations = Conversation::select('conversations.*');
        }
		
        // https://github.com/laravel/framework/issues/21242
        // https://github.com/laravel/framework/pull/27675
        $query_conversations->groupBy(array_merge(['conversations.id'], $group_by));

        if (!empty($filters['mailbox'])) {
            // Check if the user has access to the mailbox.
            if ($user->hasAccessToMailbox($filters['mailbox'])) {
                $mailbox_ids[] = $filters['mailbox'];
            } else {
                unset($filters['mailbox']);
                $mailbox_ids = $user->mailboxesIdsCanView();
            }
        } else {
            // Get IDs of mailboxes to which user has access
            $mailbox_ids = $user->mailboxesIdsCanView();
        }

        $query_conversations->whereIn('conversations.mailbox_id', $mailbox_ids);
        
        $like_op = 'like';
        if (\Helper::isPgSql()) {
            $like_op = 'ilike';
        }

        if ($q) {
            $query_conversations->where(function ($query) use ($like, $filters, $q, $like_op) {

                // It needs to be sanitized to avoid "Numeric value out of range" on PostgreSQL.
                $q_int = (int)$q;
                $q_int = $q_int > \Helper::DB_INT_MAX ? \Helper::DB_INT_MAX : $q_int;

                $query->where('conversations.subject', $like_op, $like)
                    ->orWhere('conversations.customer_email', $like_op, $like)
                    ->orWhere('conversations.'.self::numberFieldName(), $q_int)
                    // https://github.com/freescout-help-desk/freescout/issues/5298
                    //->orWhere('conversations.id', $q_int)
					->orWhere('customers.first_name', $like_op, $like)
                    ->orWhere('customers.last_name', $like_op, $like)
                    ->orWhere(\Helper::isPgSql() ? \DB::raw('('.\DB::getTablePrefix().'customers.first_name || \' \' || '.\DB::getTablePrefix().'customers.last_name)') : \DB::raw('CONCAT('.\DB::getTablePrefix().'customers.first_name, " ", '.\DB::getTablePrefix().'customers.last_name)'), $like_op, $like)
                    ->orWhere('threads.body', $like_op, $like)
                    ->orWhere('threads.from', $like_op, $like)
                    ->orWhere('threads.to', $like_op, $like)
                    ->orWhere('threads.cc', $like_op, $like)
                    ->orWhere('threads.bcc', $like_op, $like);

                $query = \Eventy::filter('search.conversations.or_where', $query, $filters, $q);
            });
        }

        // Apply search filters.
        if (!empty($filters['assigned'])) {
            if ($filters['assigned'] == self::USER_UNASSIGNED) {
                $filters['assigned'] = null;
            }
            $query_conversations->where('conversations.user_id', $filters['assigned']);
        }
        if (!empty($filters['customer'])) {
            $customer_id = $filters['customer'];
            $query_conversations->where(function ($query) use ($customer_id) {
                $query->where('conversations.customer_id', '=', $customer_id)
                    ->orWhere('threads.created_by_customer_id', '=', $customer_id);
            });
        }
        if (!empty($filters['company']) && is_string($filters['company'])) {
            // Subquery does not depend on the customers table being joined to the query.
            $company = $filters['company'];
            $query_conversations->whereIn('conversations.customer_id', function ($query) use ($company) {
                $query->select('customers.id')->from('customers');
                Customer::applyCompanyExactFilter($query, $company);
            });
        }
        if (!empty($filters['status']) && is_array($filters['status'])) {
            self::addStatusCondition($query_conversations, $filters['status']);
        }
        if (!empty($filters['state']) && is_array($filters['state'])) {
            if (count($filters['state']) == 1) {
                // = is faster than IN.
                $query_conversations->where('conversations.state', '=', $filters['state'][0]);
            } else {
                $query_conversations->whereIn('conversations.state', $filters['state']);
            }
        }
        $waiting_for_reply = ($filters['waiting_for_reply'] ?? '') === 'yes';
        if ($waiting_for_reply) {
            $query_conversations->where('conversations.state', self::STATE_PUBLISHED)
                ->where('conversations.status', self::STATUS_ACTIVE)
                ->where('conversations.last_reply_from', self::PERSON_CUSTOMER)
                ->whereNotNull('conversations.last_reply_at');
        }
        if (!empty($filters['priority']) && is_array($filters['priority'])) {
            self::addPriorityCondition($query_conversations, $filters['priority']);
        }
        if (!empty($filters['subject'])) {
            $query_conversations->where('conversations.subject', $like_op, '%'.mb_strtolower($filters['subject']).'%');
        }
        if (!empty($filters['attachments'])) {
            $has_attachments = ($filters['attachments'] == 'yes' ? true : false);
            $query_conversations->where('conversations.has_attachments', '=', $has_attachments);
        }
        if (!empty($filters['type'])) {
            $query_conversations->where('conversations.type', '=', $filters['type']);
        }
        if (!empty($filters['body'])) {
            $query_conversations->where('threads.body', $like_op, '%'.mb_strtolower($filters['body']).'%');
        }
        if (!empty($filters['number'])) {
            $query_conversations->where('conversations.'.self::numberFieldName(), '=', $filters['number']);
        }
        if (!empty($filters['following'])) {
            if ($filters['following'] == 'yes') {
                $query_conversations->join('followers', function ($join) {
                    $join->on('followers.conversation_id', '=', 'conversations.id');
                    $join->where('followers.user_id', auth()->user()->id);
                });
            }
        }
        if (!empty($filters['id'])) {
            $query_conversations->where('conversations.id', '=', $filters['id']);
        }
        // The day picked by the user is a day in the user's time zone,
        // while created_at is stored in the app time zone.
        if (!empty($filters['after'])) {
            $after = self::getSearchDateBound($filters['after'], $user, false);
            if ($after) {
                $query_conversations->where('conversations.created_at', '>=', $after);
            }
        }
        if (!empty($filters['before'])) {
            $before = self::getSearchDateBound($filters['before'], $user, true);
            if ($before) {
                $query_conversations->where('conversations.created_at', '<=', $before);
            }
        }

        // Join tables if needed.
        $query_sql = $query_conversations->toSql();
        if (!self::queryContainsStr($query_sql, '`threads`.`conversation_id`')) {
            $query_conversations->join('threads', function ($join) {
                $join->on('conversations.id', '=', 'threads.conversation_id');
            });
        }

        if (!self::queryContainsStr($query_sql, '`customers`.`id`')) {
            $query_conversations->leftJoin('customers', 'conversations.customer_id', '=', 'customers.id');
        }

        $query_conversations = \Eventy::filter('search.conversations.apply_filters', $query_conversations, $filters, $q);

        $sorting = Conversation::getConvTableSorting();
        if ($sorting['sort_by'] == 'date') {
            $sorting['sort_by'] = 'conversations.last_reply_at';
        }
        $query_conversations->orderBy($sorting['sort_by'], $sorting['order']);
        if ($waiting_for_reply) {
            $query_conversations->orderBy('conversations.id');
        }

        return $query_conversations;
    }

    public function getNumberAttribute($value)
    {
        if (self::$custom_number_cache === null) {
            self::$custom_number_cache = config('app.custom_number');
        }
        if (self::$custom_number_cache) {
            return $value;
        } else {
            return $this->id;
        }
    }

    public static function numberFieldName()
    {
        if (self::$custom_number_cache === null) {
            self::$custom_number_cache = config('app.custom_number');
        }
        if (self::$custom_number_cache) {
            return 'number';
        } else {
            return 'id';
        }
    }

    /**
     * Get meta value.
     */
    public function getMeta($key, $default = null)
    {
        if (isset($this->meta[$key])) {
            return $this->meta[$key];
        } else {
            return $default;
        }
    }

    /**
     * Set meta value.
     */
    public function setMeta($key, $value, $save = false)
    {
        $meta = $this->meta;
        $meta[$key] = $value;
        $this->meta = $meta;

        if ($save) {
            $this->save();
        }
    }

    /**
     * Get ID of the mailbox in which the conversation has been created.
     */
    public function getOrigMailboxId()
    {
        return $this->getMeta(self::META_ORIG_MAILBOX_ID)
            // Conversations moved before 1.8.258.
            ?: $this->getMeta('orig_mailbox_id')
            ?: $this->mailbox_id;
    }

    public static function updatePreview($conversation_id)
    {
        // Get last suitable thread.
        $thread = Thread::where('conversation_id', $conversation_id)
            ->whereIn('type', [Thread::TYPE_CUSTOMER, Thread::TYPE_MESSAGE, Thread::TYPE_NOTE])
            ->where('state', Thread::STATE_PUBLISHED)
            ->where(function ($query) {
                $query->where('subtype', null)
                    ->orWhere('subtype', '!=', Thread::SUBTYPE_FORWARD);
            })
            ->orderBy('created_at', 'desc')
            ->first();

        if ($thread) {
            $thread->conversation->setPreview($thread->body);
            $thread->conversation->save();
        }
    }

    public function isInChatMode()
    {
        return $this->isChat() && \Helper::isChatMode() && \Route::is('conversations.view');
    }

    public static function getChats($mailbox_id, $offset = 0, $limit = self::CHATS_LIST_SIZE+1)
    {
        $query = Conversation::where('type', self::TYPE_CHAT)
            ->where('mailbox_id', $mailbox_id)
            ->where('state', self::STATE_PUBLISHED)
            ->whereIn('status', [self::STATUS_ACTIVE, self::STATUS_PENDING])
            ->orderBy('last_reply_at', 'desc')
            ->offset($offset)
            ->limit($limit);

        // Check access.
        $user = auth()->user();
        if ($user->canSeeOnlyAssignedConversations()) {
            $query->where('conversations.user_id', $user->id);
        }
        $chats = $query->get();

        // Preload customers.
        if (count($chats)) {
            self::loadCustomers($chats);
        }

        return $chats;
    }

    // Get conversation list for Conversations column.
    public static function getConvList($user, $folder, $offset = 0)
    {
        $query_conversations = Conversation::getConvListQuery($user, $folder);
        $folder->queryAddOrderBy($query_conversations, true);

        // Not using standard pagination allow to avoid extra count() SQL query.
        $conversations = $query_conversations
            ->offset($offset)
            ->limit(Conversation::CONV_LIST_SIZE+1)
            ->get();

        if (count($conversations)) {
            Conversation::loadCustomers($conversations);
        }

        return $conversations;
    }

    // Get one conversation of the folder for the Conversations column,
    // if the user can see it there.
    public static function getConvListItem($user, $folder, $conversation_id)
    {
        $conversation = Conversation::getConvListQuery($user, $folder)
            ->where('conversations.id', $conversation_id)
            ->first();

        if ($conversation) {
            Conversation::loadCustomers(collect([$conversation]));
        }

        return $conversation;
    }

    public static function getConvListQuery($user, $folder)
    {
        $query_conversations = Conversation::getQueryByFolder($folder, $user->id);

        // Check access.
        if ($user->canSeeOnlyAssignedConversations()) {
            $query_conversations->where('conversations.user_id', $user->id);
        }

        return $query_conversations;
    }

    public static function queryContainsStr($query_str, $substr)
    {
        $regex = preg_quote($substr);
        $regex = str_replace('`', '[`"]', $regex);

        return preg_match('#'.$regex.'#', $query_str);
    }

    public function userHasAccessToMailbox($user_id)
    {
        $has_access = \Helper::memoryCacheGet('mailbox_access.'.$this->mailbox_id.'_'.$user_id);
        if (!is_null($has_access)) {
            return $has_access;
        }

        $has_access = MailboxUser::where('mailbox_id', $this->mailbox_id)
            ->where('user_id', $user_id)
            ->exists();

        \Helper::memoryCachePut('mailbox_access.'.$this->mailbox_id.'_'.$user_id, $has_access);

        return $has_access;
    }

    public function chatShouldStartNew($mailbox = null)
    {
        if (!$mailbox) {
            $mailbox = $this->mailbox;
        }
        if (!empty($mailbox->meta['chat_start_new'])
            && ($this->isClosed() || $this->state == Conversation::STATE_DELETED)
        ) {
            return true;
        } else {
            return false;
        }
    }

    public function isAssignedToUser($user)
    {
        return \Eventy::filter('conversation.is_user_assignee', $this->user_id == $user->id, $this, $user->id);
    }

    // Check if conversation mailbox is archived using caching.
    public function isMailboxArchived()
    {
        $is_archived = \Helper::memoryCacheGet('is_archived.'.$this->mailbox_id);
        if (!is_null($is_archived)) {
            return $is_archived;
        }

        $is_archived = $this->mailbox->isArchived();

        \Helper::memoryCachePut('is_archived.'.$this->mailbox_id, $is_archived);

        return $is_archived;
    }
}
