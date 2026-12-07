<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notification templates in the same shape as Faveo Helpdesk's Notify module:
 * channel → template sets (one language each) → templates, each template made from a draft
 * (the shipped default text plus its shortcodes), drafts grouped by category.
 *
 * Tables only: the v4.0.2.8 seeder fills them from the old templates/template_types tables
 * and then drops those, since older seeders still write them on fresh installs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notify_channels', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('channel', 50)->unique();
            $table->string('lang_key', 100);
            $table->string('desc_lang_key', 100);
            $table->string('icon', 100);
            $table->boolean('system_default')->default(false);
            $table->enum('template_types', ['short', 'long'])->default('long');
            $table->string('event_listener_class');
            $table->string('plugin_name')->nullable();
            $table->timestamps();
        });

        Schema::create('notify_template_categories', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('category', 50)->unique();
            $table->string('lang_key', 100);
            $table->string('desc_lang_key', 150);
            $table->timestamps();
        });

        Schema::create('notify_shortcodes', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('key_name', 50)->unique();
            $table->string('shortcode', 100)->unique();
            $table->string('desc_lang_key');
            $table->string('plugin_name', 50)->nullable();
            $table->timestamps();
        });

        Schema::create('notify_template_drafts', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('template', 150)->unique();
            $table->string('desc_lang_key', 150);
            $table->string('subject');
            $table->text('long_message');
            $table->text('short_message');
            $table->unsignedInteger('category_id');
            $table->foreign('category_id')->references('id')->on('notify_template_categories')->onDelete('cascade');
            $table->timestamps();
        });

        Schema::create('notify_shortcode_notify_template_draft', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('template_id');
            $table->foreign('template_id')->references('id')->on('notify_template_drafts')->onDelete('cascade');
            $table->unsignedInteger('shortcode_id');
            $table->foreign('shortcode_id')->references('id')->on('notify_shortcodes')->onDelete('cascade');
            $table->timestamps();
        });

        Schema::create('notify_template_sets', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name', 50);
            $table->boolean('active')->default(false);
            $table->boolean('is_default')->default(false);
            $table->string('template_language', 10);
            $table->unsignedInteger('channel_id');
            $table->foreign('channel_id')->references('id')->on('notify_channels')->onDelete('cascade');
            $table->timestamps();
        });

        Schema::create('notify_templates', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('subject');
            $table->text('content');
            $table->string('reply_to')->nullable();
            $table->unsignedInteger('template_id');
            $table->foreign('template_id')->references('id')->on('notify_template_drafts')->onDelete('cascade');
            $table->unsignedInteger('set_id');
            $table->foreign('set_id')->references('id')->on('notify_template_sets')->onDelete('cascade');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notify_templates');
        Schema::dropIfExists('notify_template_sets');
        Schema::dropIfExists('notify_shortcode_notify_template_draft');
        Schema::dropIfExists('notify_template_drafts');
        Schema::dropIfExists('notify_shortcodes');
        Schema::dropIfExists('notify_template_categories');
        Schema::dropIfExists('notify_channels');
    }
};
