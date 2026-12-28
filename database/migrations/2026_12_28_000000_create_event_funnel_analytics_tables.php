<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Create the event-funnel log tables and the orders.visitor_id column they join against. */
    public function up(): void
    {
        Schema::create('event_page_views', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->string('visitor_id', 36);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['event_id', 'visitor_id']);
        });

        Schema::create('face_search_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->string('visitor_id', 36);
            $table->string('outcome', 20);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['event_id', 'visitor_id']);
            $table->index(['event_id', 'outcome']);
        });

        Schema::create('cart_additions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->string('visitor_id', 36);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['event_id', 'visitor_id']);
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->string('visitor_id', 36)->nullable()->after('event_id')->index();
        });
    }

    /** Drop the event-funnel log tables and the orders.visitor_id column. */
    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('visitor_id');
        });
        Schema::dropIfExists('cart_additions');
        Schema::dropIfExists('face_search_attempts');
        Schema::dropIfExists('event_page_views');
    }
};
