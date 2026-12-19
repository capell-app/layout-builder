<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Tests\Concerns;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

trait PreparesPublicAssetWorkspaceSchema
{
    public function beginDatabaseTransaction(): void
    {
        // This standalone harness omits the optional publishing workspace migration.
        if (! Schema::hasColumn('translations', 'workspace_id')) {
            Schema::table('translations', fn (Blueprint $table) => $table->unsignedBigInteger('workspace_id')->default(0));
        }

        parent::beginDatabaseTransaction();
    }
}
