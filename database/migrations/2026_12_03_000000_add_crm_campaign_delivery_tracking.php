<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Track delivery per recipient and add the single global CRM sending switch. */
    public function up(): void
    {
        Schema::table('crm_campaign_recipients', function (Blueprint $table): void {
            // Counts the rolling 24-hour total against the daily limit.
            $table->timestampTz('sent_at')->nullable()->index();
            $table->timestampTz('next_attempt_at')->nullable();
            // SES MessageId; links bounce and complaint notifications back to the recipient.
            $table->string('provider_message_id', 100)->nullable()->unique();
            $table->string('last_error', 500)->nullable();
        });

        Schema::create('crm_delivery_state', function (Blueprint $table): void {
            $table->id();
            $table->boolean('is_paused')->default(false);
            $table->string('pause_reason', 500)->nullable();
            $table->timestampTz('paused_at')->nullable();
            $table->foreignId('resumed_by')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->timestampTz('resumed_at')->nullable();
            $table->timestampsTz();
        });

        DB::table('crm_delivery_state')->insert([
            'id' => 1,
            'is_paused' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** Remove the switch table and the recipient delivery columns. */
    public function down(): void
    {
        Schema::dropIfExists('crm_delivery_state');

        Schema::table('crm_campaign_recipients', function (Blueprint $table): void {
            $table->dropUnique(['provider_message_id']);
            $table->dropIndex(['sent_at']);
            $table->dropColumn(['sent_at', 'next_attempt_at', 'provider_message_id', 'last_error']);
        });
    }
};
