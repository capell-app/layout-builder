<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PostgreSQL pads a CHAR column with blanks and hands the blanks back, so a widget item's key read "12" plus 34 spaces
 * and never matched its page or section: the item was loaded and then dropped. Store the key as VARCHAR, which has no
 * padding. Other databases do not return the padding and are left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! TableName::existsAndIsOwned('widget_assets', '2026_05_10_190841_03_create_widget_assets_table')) {
            return;
        }

        $table = TableName::resolve('widget_assets');

        // PostgreSQL's own name for a padded CHAR; no other database reports it.
        if (Schema::getColumnType($table, 'asset_id') !== 'bpchar') {
            return;
        }

        Schema::table($table, static function (Blueprint $blueprint): void {
            $blueprint->string('asset_id', 36)->change();
        });
    }

    public function down(): void
    {
        // Deliberately not reversed: padded keys are the fault this repairs.
    }
};
