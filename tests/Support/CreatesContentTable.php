<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Content;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SQLite version of the `content` table: the columns of the production schema dump, then
 * the real author-stamp and soft-delete migration, so tests cannot drift from it.
 *
 * Every test that renders `layouts.main`, `layouts.guest` or a `search.*` view needs this
 * table, because `GlobalDataComposer` loads the sidebar's Useful Links from it.
 */
trait CreatesContentTable
{
    protected function createContentTable(): void
    {
        if (Schema::hasTable('content')) {
            return;
        }

        Schema::create('content', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title')->default('');
            $table->string('url', 2000)->nullable();
            $table->mediumText('body')->nullable();
            $table->string('metadescription', 1000)->default('');
            $table->string('metakeywords', 1000)->default('');
            $table->integer('contenttype')->default(Content::TYPE_USEFUL);
            $table->integer('status')->default(Content::STATUS_ENABLED);
            $table->integer('ordinal')->nullable();
            $table->integer('role')->default(Content::ROLE_EVERYONE);
            $table->timestamps();
            $table->index(['status', 'contenttype', 'role'], 'ix_status_contenttype_role');
            $table->index(['contenttype', 'ordinal'], 'ix_content_type_ordinal');
        });

        $this->contentAuthorStampMigration()->up();
    }

    private function contentAuthorStampMigration(): Migration
    {
        return require database_path('migrations/2026_11_29_163502_add_author_stamps_and_soft_deletes_to_content_table.php');
    }
}
