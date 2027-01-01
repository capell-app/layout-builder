# Layout Builder reference

<!-- prettier-ignore-start -->

Developer reference for `capell-app/layout-builder`. Start with the [README](../README.md) for what the extension does and how to install it.

## Package Details

Layout Builder is an **Available** Capell package in the **Capell Essentials** product group. It ships as `capell-app/layout-builder` and extends these surfaces: admin, frontend, console.

- Status: Available
- Tier: free
- Bundle: foundation
- Composer package: `capell-app/layout-builder`
- Namespace: `Capell\LayoutBuilder`
- Theme key: not applicable

## Technical Shape

### Service providers

- `Capell\LayoutBuilder\Providers\MigrationMetadataServiceProvider`
- `Capell\LayoutBuilder\LayoutBuilderServiceProvider`
- `Capell\Hero\Providers\HeroServiceProvider`
- `Capell\ContentSections\Providers\ContentSectionsServiceProvider`
- `Capell\BlockLibrary\Providers\BlockLibraryServiceProvider`
- `AbstractFoundationWidgetServiceProvider`

### Config files

- `packages/layout-builder/config/capell-content-sections.php`
- `packages/layout-builder/config/capell-hero.php`
- `packages/layout-builder/config/capell-layout-builder.php`

### Migrations

- `packages/layout-builder/database/migrations/2026_05_10_190841_02_create_widgets_table.php`
- `packages/layout-builder/database/migrations/2026_05_10_190841_03_create_widget_assets_table.php`
- `packages/layout-builder/database/migrations/2026_05_10_190841_04_create_widget_widgets_table.php`
- `packages/layout-builder/database/migrations/2026_05_10_190841_05_add_container_widgets_to_layouts_table.php`
- `packages/layout-builder/database/migrations/2026_05_10_190841_06_create_layout_presets_table.php`
- `packages/layout-builder/database/migrations/2026_05_10_190844_01_create_sections_table.php`
- `packages/layout-builder/database/migrations/2026_06_07_000001_create_layout_bulk_change_tables.php`
- `packages/layout-builder/database/migrations/2026_07_09_000001_create_public_widget_snapshots_table.php`
- `packages/layout-builder/database/migrations/2026_07_10_000001_add_linked_preset_fields_to_layout_presets_table.php`
- `packages/layout-builder/database/migrations/2026_07_10_000002_create_layout_preset_usages_table.php`
- `packages/layout-builder/database/migrations/2026_07_10_000003_create_layout_preset_sync_runs_table.php`
- `packages/layout-builder/database/migrations/2026_08_28_000003_change_section_visibility_to_datetime.php`
- `packages/layout-builder/database/migrations/2026_08_28_000003_change_widget_visibility_to_datetime.php`
- `packages/layout-builder/database/migrations/2026_09_01_000001_add_shadowed_by_workspace_id_to_widgets_table.php`
- `packages/layout-builder/database/migrations/2026_11_14_000001_grant_layout_builder_editor_permissions.php`
- `packages/layout-builder/database/migrations/2026_11_22_000001_store_widget_asset_keys_as_text.php`
- `packages/layout-builder/database/migrations/2026_12_23_000001_store_widget_asset_keys_without_padding_on_postgresql.php`
- `packages/layout-builder/database/migrations/2026_12_23_000020_repair_starter_main_areas_beside_sidebars.php`
- `packages/layout-builder/database/migrations/2026_12_30_000010_index_the_columns_layout_builder_looks_up.php`

### Models

- `Layout`
- `LayoutBulkChangeResult`
- `LayoutBulkChangeRun`
- `LayoutPreset`
- `LayoutPresetSyncResult`
- `LayoutPresetSyncRun`
- `LayoutPresetUsage`
- `PublicWidgetSnapshot`
- `Widget`
- `WidgetAsset`
- `WidgetWidget`

### Filament classes

- `CreateWidgetAction`
- `ActionsRepeater`
- `AlignSelect`
- `AssetTypeSelect`
- `AssetsRepeater`
- `BackgroundSchema`
- `BorderSelect`
- `CarouselSettingsSchema`
- `ColorSchemeComponent`
- `ColumnInput`
- `ContainerWidthSelect`
- `CustomColorInput`
- `HeadingSizeSelect`
- `HeadingStyleSelect`
- `HtmlClassInput`
- `AdvancedAreaSection`
- `InspectorFields`
- `InspectorForm`
- `InspectorGroup`
- `InspectorGroupValue`
- `InspectorRowMenu`
- `PictureFromElsewhere`
- `LayoutTab`
- `MarginSelect`
- `PaddingSelect`
- `LayoutTab`
- `OutlineTab`
- `PageModelSelect`
- `ResponsiveLayoutPatternSchema`
- `ResponsiveLayoutPatternSelect`
- `SizeSelect`
- `SpacingSelect`
- `TagSelect`
- `AdminSchema`
- `ComponentSection`
- `CreateDetailsSchema`
- `DisplaySection`
- `PageHeadlineInput`
- `ResultsOverrideSchema`
- `ResultsSchema`
- `SettingsSchema`
- `AdvancedPartTab`
- `StylePartTab`
- `WidgetAdminTab`
- `WidgetAdvancedTab`
- `WidgetDisplayTab`
- `WidgetPresentationTabs`
- `WidgetSettingsTab`
- `TranslationsRepeater`
- `TypeSelect`
- `WidgetPart`
- `WidgetPicture`
- `WidgetWordsRepeater`
- `WordsInOtherLanguages`
- `WidgetFileUpload`
- `WidgetSelect`
- `DefaultLayoutContainerConfigurator`
- `DefaultLayoutWidgetConfigurator`
- `PageLayoutWidgetConfigurator`
- `ResultsLayoutWidgetConfigurator`
- `WidgetTypeConfigurator`
- `AbstractWidgetAssetConfigurator`
- `AssetsWidgetConfigurator`
- `CTASectionWidgetConfigurator`
- `CardGridWidgetConfigurator`
- `CarouselWidgetConfigurator`
- `DefaultWidgetConfigurator`
- `FeatureListWidgetConfigurator`
- `HeroBannerWidgetConfigurator`
- `HeroWidgetConfigurator`
- `ImageGalleryWidgetConfigurator`
- `KitchenSinkReferenceWidgetConfigurator`
- `ModernAlternatingContentConfigurator`
- `ModernCTASectionConfigurator`
- `ModernCardGridConfigurator`
- `ModernFaqConfigurator`
- `ModernFeatureListConfigurator`
- `ModernHeroBannerConfigurator`
- `ModernImageGalleryConfigurator`
- `ModernPricingTableConfigurator`
- `ModernProcessStepsConfigurator`
- `ModernStatsSectionConfigurator`
- `ModernTeamMembersConfigurator`
- `ModernTestimonialsConfigurator`
- `NavigationWidgetConfigurator`
- `PageContentWidgetConfigurator`
- `PageWidgetAssetForm`
- `PageWordsWidgetAssetForm`
- `RegisteredAssetWidgetAssetForm`
- `ResultsWidgetConfigurator`
- `SystemWidgetConfigurator`
- `LayoutBuilderNewPageFormExtender`
- `LayoutBuilderPageCopyFormExtender`
- `VisualEditorPageResourcePageExtender`
- `LayoutBuilderResource`
- `LayoutPresetResource`
- `ListLayoutPresets`
- `LayoutResource`
- `CreateLayout`
- `EditLayout`
- `ListLayouts`
- `LayoutSchemaExtender`
- `LayoutsTable`
- `VisualEditorPage`
- `PageSchemaExtender`
- `PageSelectionTable`
- `PlaceableSectionTable`
- `CreateWidget`
- `EditWidget`
- `ListWidgets`
- `LayoutsRelationManager`
- `WidgetAssetsRelationManager`
- `WidgetAssetForm`
- `WidgetForm`
- `WidgetAssetsTable`
- `WidgetSelectionTable`
- `WidgetsTable`
- `WidgetResource`
- `LayoutHealthFilamentWidget`
- `RecentActivityFilamentWidget`

### Livewire components

- `ArrangesTheBar`
- `AsksTheAssistant`
- `AuthorizesLayoutBuilderAccess`
- `ChoosesTheSitesTheme`
- `DescribesInspectorSelection`
- `DrawsUnsavedInspectorValues`
- `EditsPageText`
- `EditsPageWordsInInspector`
- `EditsThemeInEditor`
- `EditsWidgetInInspector`
- `GivesThePageItsOwnLayout`
- `HasLayoutActions`
- `KeepsEditsInHistory`
- `KeepsOneUndoStepPerAction`
- `KeepsThePanelOnItsWidget`
- `KeepsUnsavedLayoutDraft`
- `ManagesAssets`
- `ManagesContainers`
- `ManagesLayoutBuilderState`
- `ManagesWidgets`
- `OffersWaysToSaveThePage`
- `PutsLeftoverItemsAside`
- `SavesInThePageDraft`
- `SavesTheWholePage`
- `SavesWidgetAssets`
- `SaysSiteHasNoAddress`
- `StandsInThePageForm`
- `SwitchesEditorPage`
- `LayoutBuilder`
- `ModalTableSelect`
- `LayoutBuilderActionFactory`
- `WidgetPicker`

### Policies

- `LayoutPresetPolicy`
- `WidgetPolicy`

### Extension contracts

- `PublicLayoutWidgetAssetsRenderer`
- `LayoutContainerSchemaExtender`
- `WidgetAssetSchemaExtender`
- `WidgetContentExtender`
- `WidgetSchemaExtender`
- `LayoutContainerThemePresentationProjector`
- `LayoutContentGroupContributor`
- `LayoutEditorState`
- `LayoutSidebarWidgetContributor`
- `PublicLayoutAssetMembership`
- `PublicLayoutWidgetAvailability`
- `PublicLayoutWidgetPayloadContributor`
- `PublicLayoutWidgetPayloadResolver`
- `ThemePreviewCssContributor`
- `WidgetAssetReferenceRepointer`
- `WidgetExtensionBatchPayloadResolver`
- `WidgetExtensionDependencyResolver`
- `WidgetExtensionStateUpcaster`
- `WidgetSnapshotLocatorCipher`

### Listeners

- `AfterRecordSaved`
- `AnnouncePageTextChange`
- `KeepItemsWithTheirWidgetListener`
- `LayoutLoaded`
- `LetDemoLayoutsFollowTheirSiteListener`
- `MaintainPublicWidgetSnapshotsListener`
- `RefuseUnreviewedLayoutChangeListener`
- `SiteTreeRebuilt`
- `TypeValidated`

### Actions

- `AddHeroWidgetToLayoutAction`
- `AddWidgetToLayoutContainerAction`
- `AnalyzeLayoutDiagnosticsAction`
- `AnalyzeLayoutHealthAction`
- `AnnouncePageTextChangeAction`
- `ApplyLayoutPresetAction`
- `ApplyLayoutSidebarWidgetContributionsAction`
- `ApplyStarterLayoutPresetAction`
- `AttachWidgetToLayoutAreaAction`
- `BuildLayoutBuilderTreeAction`
- `BuildLayoutContentInventoryAction`
- `BuildLayoutHealthWorkQueueAction`
- `BuildPublicLayoutGraphAction`
- `BuildWidgetDeletionImpactAction`
- `BuildWidgetVisualRegressionManifestAction`
- `ApplyLayoutBulkChangeRunAction`
- `ApplyLayoutWidgetOperationToContainersAction`
- `HasPageScopedAssetBatches`
- `PreviewLayoutBulkChangeAction`
- `QueueLayoutBulkChangeRunAction`
- `ResolveLayoutBulkChangeTargetsAction`
- `RevertLayoutBulkChangeRunAction`
- `ScopeLayoutBulkChangeQueryForActorAction`
- `CollectWidgetKeysOutsideLayoutsAction`
- `DrawPageBlocksAction`
- `KeepShownBlocksAction`
- `OfferOnlyVisibleBlocksAction`
- `ReadPageBlocksAction`
- `RenderContentBlockAction`
- `CopyItemPicturesAction`
- `CopyPicturesOfPageItemsAction`
- `CountLinkedLayoutPresetUsagesAction`
- `CreateHeroWidgetAction`
- `CreateLayoutBuilderDemoSiteAction`
- `CreateLayoutPresetSyncRunAction`
- `CreateLinkedLayoutPresetAction`
- `PublishEditorDraftAction`
- `SaveEditorDraftAction`
- `SetPageDatesAction`
- `FindReusableWidgetsAction`
- `FinishCopiedPicturesAction`
- `BuildLayoutBuilderFragmentReferenceAction`
- `RenderPublicFragmentAction`
- `ResolveLayoutBuilderFragmentWidgetVersionAction`
- `ResolvePageReaderAction`
- `GenerateLayoutPreviewImageAction`
- `GetLayoutPreviewImageUrlAction`
- `GetWidgetContainerWidthAction`
- `GiveTheCopyItsOwnLayoutAndTextsAction`
- `GiveThePageItsOwnLayoutAction`
- `GrantLayoutBuilderDefaultRolePermissionsAction`
- `HeroWidgetHasPrimaryHeadingAction`
- `InsertLinkedLayoutPresetAction`
- `InstallLayoutBuilderPackageAction`
- `InstallLayoutBuilderWidgetCatalogAction`
- `InstallPackageAction`
- `InvalidateLayoutPreviewImageAction`
- `InvalidateTypeLayoutPreviewImagesAction`
- `InvalidateWidgetLayoutPreviewImagesAction`
- `BuildLayoutWidgetResourceUsagesAction`
- `RenderLayoutWidgetAction`
- `RenderLazyLayoutWidgetAction`
- `SectionNotTranslatedHintAction`
- `UntranslatedSectionsAction`
- `WidgetLanguageIdsAction`
- `WidgetShowsNothingAction`
- `WithoutFillerTextAction`
- `LinkLayoutPresetContainerAction`
- `ListLayoutPresetsAction`
- `LoadLayoutWidgetsAction`
- `MakeIndependentWidgetCopyAction`
- `MakeWidgetAction`
- `MergeWidgetMetadataAction`
- `CreateLayoutFragmentAction`
- `NormalizeLayoutBuilderStateAction`
- `PasteLayoutFragmentAction`
- `PushLayoutMutationSnapshotAction`
- `RedoLayoutMutationSnapshotAction`
- `ReorderLayoutContainerAction`
- `ReorderLayoutWidgetAction`
- `ResizeLayoutContainerAction`
- `ToggleLayoutContainerVisibilityAction`
- `ToggleLayoutWidgetVisibilityAction`
- `UndoLayoutMutationSnapshotAction`
- `NormalizeLayoutContainerPaddingAction`
- `PersistLayoutBuilderStateAction`
- `PlaceLayoutWidgetAction`
- `PreparePublicWidgetAssetMetaAction`
- `PreviewLayoutPlanAction`
- `PruneLayoutBulkChangeRunsAction`
- `PublishLayoutBuilderAdminAssetsAction`
- `RegisterPreviewWidgetsAction`
- `RenderAdminLayoutPreviewAction`
- `RenderErrorRecoveryHooksAction`
- `RepairStarterMainAreasAction`
- `RepointWidgetAssetReferencesAction`
- `ResetLayoutContainerThemeSettingsAction`
- `ResolveAdminWidgetPreviewDataAction`
- `ResolveLayoutAreaContainersAction`
- `ResolveLayoutContainerPresentationAction`
- `ResolvePageContentStructureAction`
- `ResolvePublicPageUrlAction`
- `ResolvePublicWidgetAssetsAction`
- `ResolvePublicWidgetRenderContextAction`
- `ResolveReadyMadeLayoutAction`
- `ResolveWidgetPickerPreviewAction`
- `ResolveWidgetPresentationDataAction`
- `RunLinkedLayoutPresetSyncAction`
- `SaveFormComponentRelationshipAction`
- `SaveLayoutPresetAction`
- `SeedLayoutBuilderScreenshotFixtureAction`
- `SeedWidgetIntegrityScreenshotFixturesAction`
- `SetupLayoutBuilderPackageAction`
- `StripLayoutPresetLinkAction`
- `SummarizeLayoutChangesAction`
- `SyncLayoutPresetUsagesAction`
- `SwitchSiteThemeFromEditorAction`
- `UpdateLinkedLayoutPresetItemAction`
- `WidgetContractValidatorAction`
- `BuildPublicWidgetPayloadsAction`
- `BuildWidgetExtensionResourceUsagesAction`
- `RenderPublicWidgetExtensionAction`
- `ResolveWidgetExtensionDependenciesAction`
- `RestoreWidgetInteractionContextAction`
- `WidgetIsSlotAction`
- `BuildPublicWidgetInteractionLocatorsAction`
- `PrunePublicWidgetSnapshotsAction`
- `RebuildPublicWidgetSnapshotsAction`
- `ResolvePublicWidgetSnapshotAction`
- `RevokePublicWidgetSnapshotsAction`
- `WithdrawPublicWidgetSnapshotsAction`

### Data objects

- `AdminLayoutPreviewData`
- `AdminWidgetPreviewData`
- `ActivityItemData`
- `LayoutHealthData`
- `LayoutHealthWorkQueueItemData`
- `LeastUsedWidgetData`
- `RecentActivityData`
- `UnusedWidgetData`
- `WidgetGroupData`
- `DemoSitePlanData`
- `LayoutAssetBridgeData`
- `LayoutBuilderStateData`
- `LayoutBuilderTreeContainerData`
- `LayoutBuilderTreeData`
- `LayoutBuilderTreeWidgetData`
- `LayoutBulkChangeCriteriaData`
- `LayoutBulkWidgetOperationData`
- `LayoutBulkWidgetOperationResultData`
- `LayoutChangeData`
- `LayoutContainerPresentationData`
- `LayoutContainerResponsivePaddingData`
- `LayoutContainerSchemaContextData`
- `LayoutContainerThemePresentationData`
- `LayoutContentGroupData`
- `LayoutContentInventoryContextData`
- `LayoutContentInventoryData`
- `LayoutContentItemData`
- `LayoutDiagnosticData`
- `LayoutFragmentData`
- `LayoutMutationHistoryData`
- `LayoutMutationNavigationData`
- `LayoutMutationResultData`
- `LayoutPlanData`
- `LayoutPlanResultData`
- `LayoutPresetData`
- `LayoutPresetLinkData`
- `LayoutSidebarWidgetData`
- `LayoutWidgetCatalogDefinitionData`
- `LayoutWidgetDefinitionData`
- `LoadedLayoutWidgetData`
- `PublicFragmentRenderResultData`
- `PublicLayoutContainerData`
- `PublicLayoutGraphData`
- `PublicLayoutWidgetData`
- `PublicWidgetRenderContextData`
- `WidgetAssetSlotData`
- `DiscoveredWidgetExtensionData`
- `WidgetExtensionCapabilitiesData`
- `WidgetExtensionCollisionData`
- `WidgetExtensionDefinitionData`
- `WidgetExtensionDependencyData`
- `WidgetExtensionPayloadBatchData`
- `WidgetExtensionPayloadInputData`
- `WidgetExtensionRenderContextData`
- `WidgetLayoutUsageData`
- `WidgetPickerPreviewData`
- `WidgetPositionData`
- `WidgetScaffoldData`
- `WidgetSnapshotLocatorData`

### Jobs

- `ApplyLayoutBulkChangeRunJob`
- `RebuildPublicWidgetSnapshotsJob`
- `SyncLinkedLayoutPresetJob`

### Command signatures

- `capell:blocks:list`
- `capell:hero-setup`
- `capell:layout-builder-install`
- `capell:layout-builder-widget-visual-regression`
- `capell:layout-builder:prune-bulk-change-runs`
- `capell:layouts:bulk-change`
- `capell:make:widget`
- `capell:widget-snapshots:prune`
- `capell:widgets:list`
- `content-sections:invalidate-due-caches`
- `layout-builder:resync-preset`

### Manifest action API

- `install: Capell\LayoutBuilder\Actions\InstallLayoutBuilderPackageAction`
- `pruneLayoutBulkChangeRuns: Capell\LayoutBuilder\Actions\PruneLayoutBulkChangeRunsAction`
- `sanitizeBlockHtml: Capell\BlockLibrary\Actions\SanitizeBlockHtmlAction`
- `setup: Capell\LayoutBuilder\Actions\SetupLayoutBuilderPackageAction`

### Scheduled commands

- `capell:layout-builder:prune-bulk-change-runs (daily; manifest declared)`
- `capell:widget-snapshots:prune (daily; manifest declared)`
- `content-sections:invalidate-due-caches (everyMinute; manifest declared)`

### Console command classes

- `InstallCommand`
- `LayoutBulkChangeCommand`
- `ListWidgetsCommand`
- `MakeWidgetCommand`
- `PruneLayoutBulkChangeRunsCommand`
- `PrunePublicWidgetSnapshotsCommand`
- `ResyncLayoutPresetCommand`
- `SeedLayoutBuilderScreenshotFixtureCommand`
- `WidgetVisualRegressionCommand`

### Manifest contributions

- `admin-resource: Capell\ContentSections\Manifest\ContentSectionsPackageContribution`
- `admin-resource: Capell\LayoutBuilder\Support\LayoutBuilderAdminRegistrar`
- `asset: Capell\ContentSections\Manifest\ContentSectionsPackageContribution`
- `asset: Capell\LayoutBuilder\Support\LayoutBuilderAdminRegistrar`
- `configurator: Capell\ContentSections\Manifest\ContentSectionsPackageContribution`
- `configurator: Capell\LayoutBuilder\Support\LayoutBuilderAdminRegistrar`
- `console-command: Capell\LayoutBuilder\Manifest\LayoutBuilderConsoleCommandsContribution`
- `frontend-component: Capell\ContentSections\Manifest\ContentSectionsPackageContribution`
- `migration: Capell\LayoutBuilder\Manifest\LayoutBuilderMigrationsContribution`
- `model: Capell\ContentSections\Manifest\ContentSectionsPackageContribution`
- `model: Capell\LayoutBuilder\Manifest\LayoutBuilderModelsContribution`
- `page-type: Capell\ContentSections\Manifest\ContentSectionsPackageContribution`
- `page-type: Capell\LayoutBuilder\Manifest\LayoutBuilderPageTypesContribution`
- `permission: Capell\LayoutBuilder\Manifest\LayoutBuilderPermissionsContribution`
- `route: Capell\ContentSections\Manifest\ContentSectionsRoutesContribution`
- `route: Capell\ContentSections\Manifest\PublicSectionFragmentsRoutesContribution`
- `route: Capell\LayoutBuilder\Manifest\LayoutBuilderRoutesContribution`
- `scheduled-job: Capell\ContentSections\Manifest\ContentSectionsScheduledVisibilityContribution`
- `scheduled-job: Capell\LayoutBuilder\Manifest\LayoutBuilderBulkChangePruneScheduleContribution`
- `scheduled-job: Capell\LayoutBuilder\Manifest\LayoutBuilderSnapshotPruneScheduleContribution`
- `schema-extender: Capell\ContentSections\Manifest\ContentSectionsSchemaExtendersContribution`
- `schema-extender: Capell\LayoutBuilder\Support\LayoutBuilderAdminRegistrar`

### Health checks

- `Capell\BlockLibrary\Health\BlockLibraryHealthCheck`
- `Capell\ContentSections\Health\ContentSectionsHealthCheck`
- `Capell\Hero\Health\HeroHealthCheck`
- `Capell\LayoutBuilder\Health\LayoutBuilderHealthCheck`

### Blade views

- `packages/layout-builder/resources/views/components/infolists/entries/layout-widget.blade.php`
- `packages/layout-builder/resources/views/components/infolists/entries/layout-widgets.blade.php`
- `packages/layout-builder/resources/views/components/layout-widget-assets.blade.php`
- `packages/layout-builder/resources/views/components/layout-widgets/block-not-shown.blade.php`
- `packages/layout-builder/resources/views/components/layout-widgets/block.blade.php`
- `packages/layout-builder/resources/views/components/layout-widgets/content.blade.php`
- `packages/layout-builder/resources/views/components/layout-widgets/empty-hint.blade.php`
- `packages/layout-builder/resources/views/components/layout-widgets/extension-gated.blade.php`
- `packages/layout-builder/resources/views/components/layout-widgets/extension-runtime.blade.php`
- `packages/layout-builder/resources/views/components/layout-widgets/extension-unavailable.blade.php`
- `packages/layout-builder/resources/views/components/layout-widgets/image.blade.php`
- `packages/layout-builder/resources/views/components/layout-widgets/index.blade.php`
- `packages/layout-builder/resources/views/components/layout-widgets/interaction-target.blade.php`
- `packages/layout-builder/resources/views/components/layout-widgets/own-picture.blade.php`
- `packages/layout-builder/resources/views/components/layout-widgets/own-words.blade.php`
- `packages/layout-builder/resources/views/components/layout-widgets/runtime-wrapper.blade.php`
- `packages/layout-builder/resources/views/components/layout-widgets/title.blade.php`
- `packages/layout-builder/resources/views/components/layout/area.blade.php`
- `packages/layout-builder/resources/views/components/layout/container.blade.php`
- `packages/layout-builder/resources/views/components/layout/main-content.blade.php`
- `packages/layout-builder/resources/views/components/layout/widget.blade.php`
- `packages/layout-builder/resources/views/filament/actions/layout-bulk-change-review.blade.php`
- `packages/layout-builder/resources/views/filament/actions/page-text-head.blade.php`
- `packages/layout-builder/resources/views/filament/actions/widget-form-head.blade.php`
- `packages/layout-builder/resources/views/filament/components/inspector-group-frame.blade.php`
- `packages/layout-builder/resources/views/filament/components/inspector-group.blade.php`
- `packages/layout-builder/resources/views/filament/components/inspector-row-menu.blade.php`
- `packages/layout-builder/resources/views/filament/components/inspector-translations.blade.php`
- `packages/layout-builder/resources/views/filament/components/picture-from-elsewhere.blade.php`
- `packages/layout-builder/resources/views/filament/components/widget-picture.blade.php`
- `packages/layout-builder/resources/views/filament/layout-builder/admin-preview/container.blade.php`
- `packages/layout-builder/resources/views/filament/layout-builder/admin-preview/page.blade.php`
- `packages/layout-builder/resources/views/filament/layout-builder/admin-preview/widget-fallback.blade.php`
- `packages/layout-builder/resources/views/filament/layout-builder/previews/default.blade.php`
- `packages/layout-builder/resources/views/filament/layout-builder/previews/page-content.blade.php`
- `packages/layout-builder/resources/views/filament/pages/visual-editor-bar.blade.php`
- `packages/layout-builder/resources/views/filament/pages/visual-editor.blade.php`
- `packages/layout-builder/resources/views/filament/resources/layout-tabs.blade.php`
- `packages/layout-builder/resources/views/filament/resources/widgets/widget-card.blade.php`
- `packages/layout-builder/resources/views/filament/widgets/layout-health.blade.php`
- `packages/layout-builder/resources/views/filament/widgets/recent-activity.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/content-first.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/index.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/inspector-widget-fields.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/theme-preview.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/unsaved-draft-notice.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/visual-editor-markup.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/visual-editor.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/visual-editor/assistant.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/visual-editor/bar/assistant.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/visual-editor/bar/full-screen.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/visual-editor/bar/history.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/visual-editor/bar/more-room.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/visual-editor/bar/rows.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/visual-editor/bar/saving-slots.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/visual-editor/bar/sizes.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/visual-editor/canvas.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/visual-editor/inspector-save.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/visual-editor/inspector.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/visual-editor/no-site-address.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/visual-editor/page-rows.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/visual-editor/scripts/canvas-styles.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/visual-editor/scripts/canvas.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/visual-editor/scripts/drag.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/visual-editor/scripts/frame.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/visual-editor/scripts/inspector.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/visual-editor/scripts/live.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/visual-editor/scripts/page-form.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/visual-editor/scripts/request-failures.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/visual-editor/scripts/theme.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/visual-editor/scripts/top-bar.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/visual-editor/scripts/tree.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/visual-editor/scripts/uploads.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/visual-editor/theme-rail.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/visual-editor/top-bar.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/visual-tree.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/widget-picker-script.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/widget-picker.blade.php`
- `packages/layout-builder/resources/views/livewire/filament/layout-builder/widgets-table-select.blade.php`

### Cache tags

- `layout-builder`
- `content-sections`


## Data Model

- Required tables: `layouts`, `widgets`, `widget_assets`, `widget_widgets`, `layout_presets`, `layout_bulk_change_runs`, `layout_bulk_change_results`, `layout_preset_usages`, `layout_preset_sync_runs`, `layout_preset_sync_results`, `public_widget_snapshots`, `sections`.
- Models: `Layout`, `LayoutBulkChangeResult`, `LayoutBulkChangeRun`, `LayoutPreset`, `LayoutPresetSyncResult`, `LayoutPresetSyncRun`, `LayoutPresetUsage`, `PublicWidgetSnapshot`, `Widget`, `WidgetAsset`, `WidgetWidget`.
- Core record references in migrations: `sites via site_id`, `languages via language_id`, `layouts via layout_id`, `widgets via widget_id`, `themes via theme_id`.
- Migration files: `2026_05_10_190841_02_create_widgets_table.php`, `2026_05_10_190841_03_create_widget_assets_table.php`, `2026_05_10_190841_04_create_widget_widgets_table.php`, `2026_05_10_190841_05_add_container_widgets_to_layouts_table.php`, `2026_05_10_190841_06_create_layout_presets_table.php`, `2026_05_10_190844_01_create_sections_table.php`, `2026_06_07_000001_create_layout_bulk_change_tables.php`, `2026_07_09_000001_create_public_widget_snapshots_table.php`, `2026_07_10_000001_add_linked_preset_fields_to_layout_presets_table.php`, `2026_07_10_000002_create_layout_preset_usages_table.php`, `2026_07_10_000003_create_layout_preset_sync_runs_table.php`, `2026_08_28_000003_change_section_visibility_to_datetime.php`, `2026_08_28_000003_change_widget_visibility_to_datetime.php`, `2026_09_01_000001_add_shadowed_by_workspace_id_to_widgets_table.php`, `2026_11_14_000001_grant_layout_builder_editor_permissions.php`, `2026_11_22_000001_store_widget_asset_keys_as_text.php`, `2026_12_23_000001_store_widget_asset_keys_without_padding_on_postgresql.php`, `2026_12_23_000020_repair_starter_main_areas_beside_sidebars.php`, `2026_12_30_000010_index_the_columns_layout_builder_looks_up.php`.
- Migration impact: run host migrations through the package install flow before opening package surfaces.
- Deletion/retention behaviour: migrations declare cascade-on-delete relationships and null-on-delete relationships; retention is scheduled through `capell:widget-snapshots:prune` (daily; declared in the manifest) and `capell:layout-builder:prune-bulk-change-runs` (daily; declared in the manifest).

<!-- prettier-ignore-end -->
