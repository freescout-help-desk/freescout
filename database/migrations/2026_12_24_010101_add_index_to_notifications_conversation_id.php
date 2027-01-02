<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddIndexToNotificationsConversationId extends Migration
{
    const INDEX_NAME = 'notifications_conversation_id_index';

    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        // The migration can be retried after a partial run (the index is added
        // before notifications are cleaned up), so the index may already exist.
        if (!$this->indexExists()) {
            Schema::table('notifications', function (Blueprint $table) {
                // Used when conversation notifications are deleted.
                $table->index('conversation_id', self::INDEX_NAME);
            });
        }

        // Remove notifications left from conversations deleted before this fix.
        $missing_conversation = function ($query) {
            $query->select(\DB::raw(1))
                ->from('conversations')
                ->whereRaw('conversations.id = notifications.conversation_id');
        };
        $orphaned_user_ids = \DB::table('notifications')
            ->where('notifiable_type', \App\User::class)
            ->whereNotNull('conversation_id')
            ->whereNotExists($missing_conversation)
            ->distinct()
            ->pluck('notifiable_id')
            ->all();
        \DB::table('notifications')
            ->whereNotNull('conversation_id')
            ->whereNotExists($missing_conversation)
            ->delete();
        if ($orphaned_user_ids) {
            \App\User::clearWebsiteNotificationsCacheForUsers($orphaned_user_ids);
        }
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        if ($this->indexExists()) {
            Schema::table('notifications', function (Blueprint $table) {
                $table->dropIndex(self::INDEX_NAME);
            });
        }
    }

    /**
     * Check whether the index exists (checks raw SQL because Laravel 5.5 has no Schema::hasIndex()).
     */
    protected function indexExists()
    {
        $connection = \DB::connection();
        $table = $connection->getTablePrefix().'notifications';

        $indexes = $connection->getDoctrineSchemaManager()->listTableIndexes($table);

        return isset($indexes[strtolower(self::INDEX_NAME)]);
    }
}
