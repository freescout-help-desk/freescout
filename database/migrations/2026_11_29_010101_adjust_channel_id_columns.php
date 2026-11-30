<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

class AdjustChannelIdColumns extends Migration
{
    /**
     * Run the migrations.
     * https://github.com/freescout-help-desk/freescout/issues/5860
     *
     * @return void
     */
    public function up()
    {
        Schema::table('customer_channel', function (Blueprint $table) {
            $table->string('channel_id', 191)->change();
        });
        Schema::table('conversations', function (Blueprint $table) {
            $table->text('channel_id')->nullable()->change();
        });
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn('channel_id');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        // Not reverted: channel IDs longer than 64 characters can not be stored in VARCHAR(64).
        
        Schema::table('customers', function (Blueprint $table) {
            $table->text('channel_id')->nullable();
        });
    }
}
