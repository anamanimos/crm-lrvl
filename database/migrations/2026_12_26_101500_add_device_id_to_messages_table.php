<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            if (!Schema::hasColumn('messages', 'device_id')) {
                $table->string('device_id')->nullable()->index()->after('wa_message_id');
            }
            if (!Schema::hasColumn('messages', 'is_cross_device')) {
                $table->boolean('is_cross_device')->default(false)->index()->after('device_id');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            if (Schema::hasColumn('messages', 'is_cross_device')) {
                $table->dropColumn('is_cross_device');
            }
            if (Schema::hasColumn('messages', 'device_id')) {
                $table->dropColumn('device_id');
            }
        });
    }
};
