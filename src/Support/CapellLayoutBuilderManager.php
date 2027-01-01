<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

final class CapellLayoutBuilderManager
{
    /**
     * @return list<string>
     */
    public static function getMigrations(): array
    {
        return [
            '2026_05_10_190841_02_create_widgets_table',
            '2026_05_10_190841_03_create_widget_assets_table',
            '2026_05_10_190841_04_create_widget_widgets_table',
            '2026_05_10_190841_05_add_container_widgets_to_layouts_table',
            '2026_05_10_190841_06_create_layout_presets_table',
            '2026_05_10_190844_01_create_sections_table',
            '2026_06_07_000001_create_layout_bulk_change_tables',
            '2026_07_09_000001_create_public_widget_snapshots_table',
            '2026_07_10_000001_add_linked_preset_fields_to_layout_presets_table',
            '2026_07_10_000002_create_layout_preset_usages_table',
            '2026_07_10_000003_create_layout_preset_sync_runs_table',
            '2026_08_28_000003_change_section_visibility_to_datetime',
            '2026_08_28_000003_change_widget_visibility_to_datetime',
            '2026_09_01_000001_add_shadowed_by_workspace_id_to_widgets_table',
            '2026_11_14_000001_grant_layout_builder_editor_permissions',
            '2026_11_22_000001_store_widget_asset_keys_as_text',
            '2026_12_23_000001_store_widget_asset_keys_without_padding_on_postgresql',
            '2026_12_23_000020_repair_starter_main_areas_beside_sidebars',
            '2026_12_30_000010_index_the_columns_layout_builder_looks_up',
        ];
    }
}
