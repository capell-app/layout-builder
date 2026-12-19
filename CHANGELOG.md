# Changelog

All notable changes to `capell-app/layout-builder` will be documented in this file.

## Unreleased

- The visual editor's **Theme** button opens a rail beside the canvas, which shows colours and presentation defaults before they are saved. **Save theme** now stores them for the site's theme, so they reach the public page; before, the theme's preset overrode them. The rail is read-only while someone else is editing the page, and fields set in site branding or on the Themes screen say so.
- The page form no longer holds the layout builder. Its **Layout** tab lists the layout's containers and widgets in an **Outline**, each opening the visual editor at that place, and the **Add to this page** button is gone: add widgets in the visual editor. The **Visual editor** button and the outline show to someone who may change the layout, on a page whose **Page form shows** setting offers the layout; a page set to **Title and content** has neither.
- Containers can be hidden from visitors with Hide container in the inspector or the container's canvas menu. A hidden container stays in the layout and the editor, dimmed and marked Hidden, and renders nothing on the public page, in fragments, in the public layout graph, in static exports or in cached HTML. Show container or undo brings it back. Containers linked to a preset must be detached first, and saving a container as a preset never carries the hidden setting into other layouts.
- Added a full-screen visual editor for a page's layout, opened from a "Visual editor" link in the page's Layout tab or the page editor's More menu. It has no admin sidebar or top bar, opens on the layout canvas, has a way back to the page form, and uses the same builder, permissions and saving as the page form.
- The layout tree has an Add widget button at the end of each container, opening the widget picker for that container. It is left out of containers kept in step with a linked preset.
- Public routes now revalidate on every request through the shared public-read projection headers instead of a five-minute shared-cache lifetime, so restricted content cannot persist in shared caches.
- Hide stored container keys behind deterministic public presentation identifiers.

- Render saved catalogue builder blocks safely in public Blade output, including owner-scoped Spatie logo and team images.
- Fixed installed-runtime registration in roles that exclude authoring providers (such as the public role): Layout Builder no longer aborts on the unbound Admin runtime activator, so its public fragment and lazy widget routes are registered and no registration failure is logged.
- Blueprint selectors use the registered subject so unrelated blueprint types are not offered or selected by default.

- Split `BuildLayoutContentInventoryAction` into a coordinator plus focused content-inventory item projection and grouping collaborators.
- Added direct coverage for `PersistLayoutBuilderStateAction`, including page assignment, preview invalidation, widget-asset callback execution, and transaction rollback.
- Added a static notification translation guard so Layout Builder editor notifications cannot regress to inline English or raw exception messages.
- Removed the unused no-op `ApplyLayoutPlanAction` and added package-local coverage for the compatibility `InstallPackageAction` used by consuming package setup helpers.
- Removed the unused `CapellLayoutCacheKeyEnum` so future cache work follows the active `LayoutLoader` cache path.
- Reconciled `docs/screenshots.json` with committed light/dark layout-builder screenshots and added manifest tests that require referenced screenshots to exist.

- Prepared package metadata and documentation for ongoing Capell 0.0.x package work.

## 2026-06-03

- Replaced the stub critical health check with real diagnostics that verify the layout storage tables exist, the public layout graph builder contract is bound to the package implementation, and the dual-mode editor Livewire component is registered.
- Aligned `capell.json` `dependencies.requires` with `composer.json` by adding the `capell-app/admin` and `capell-app/block-library` requirements the package already hard-imports.
- Rewrote the marketplace summary, top-level description, and composer description to be benefit-led, and promoted five committed product screenshots into the marketplace manifest.
