<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Capell\LayoutBuilder\Actions\RepairStarterMainAreasAction;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $connection = Schema::getConnection();

        // The fault was MySQL's alone. Anywhere else a main area as wide as the page is what somebody chose.
        if (! $connection instanceof MySqlConnection || $connection->isMaria()) {
            return;
        }

        foreach (['layouts', 'widgets', 'blueprints'] as $table) {
            if (! Schema::hasTable(TableName::resolve($table))) {
                return;
            }
        }

        RepairStarterMainAreasAction::run();
    }

    public function down(): void
    {
        // The narrower main area is what a new site gets. Nothing says which layouts had the fault.
    }
};
