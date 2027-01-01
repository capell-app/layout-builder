# Widget picker previews

The Add widget window has a search on top and one row for each widget: its icon, its name and one line that says what a visitor sees. Up to six widgets that layouts use most come first, then all the others. One click or Enter adds the widget below the chosen one and chooses it. Arrow keys move through the list and Escape closes the window. On a wide window the picture of the marked widget stands beside the list. Disabled widgets are not listed.

A widget that an installer made for a page of a sample is not listed either, unless it stands in the layout being edited or somebody types a word that finds it. `WidgetCreator::bespokeContentWidget()` records its widgets as such; a package that writes sample widgets in another way calls `SampleWidget::record($widget)` after its last change. The record covers the name, the settings, the title and text in each language, and which pictures and items the widget holds in which order. A widget in which somebody changed any of these, or that somebody copied, is listed like any other, and so is a widget without a record. A change inside an item does not count. A search finds each typed word anywhere in the name and the description, also inside a longer word, for such a widget as for any other; of the widgets found, one in which a word begins with what was typed is marked first. When two widgets have the same name, each line starts with the layout the widget is used in.

The picture is the widget's uploaded or generated preview first, then a matching preview asset from an installed, enabled package. Without one the window shows the widget's icon. Layout and asset usage counts remain on the widget management screen.

The search reads the name, the line and extra everyday words, so "price" finds the feature list. A package gives its own widget an icon, a line and words in its service provider:

```php
$this->callAfterResolving(WidgetPickerCopyRegistry::class, static function (WidgetPickerCopyRegistry $registry): void {
    $registry->registerLines(
        'acme::widget.opening-hours',
        static fn (string $field): mixed => trans('acme::widget_picker.opening_hours.' . $field),
        'heroicon-o-clock',
        null,
        'written',
    );
    $registry->registerDrawn('acme::widget.opening-hours', WidgetGeneralFieldEnum::Words);
});
```

The last value says where what the widget shows comes from. It is a badge on the widget's card, in the panel and in its full-screen form, with one line on what to do next:

| Value       | Badge                     | Use it for                                                |
| ----------- | ------------------------- | --------------------------------------------------------- |
| `written`   | You write it              | Words, pictures and rows that are typed into the widget   |
| `chosen`    | You choose what it shows  | Pages, a menu, a form or other things that somebody picks |
| `automatic` | Fills itself              | A list that finds its items by a rule                     |
| `page`      | Shows the page's own text | The text of the page the widget stands on                 |

`registerDrawn()` names the general fields the widget shows on the page: its words, its buttons and its picture. The form leaves out the others while they are empty. A widget that does not call it keeps all three. A field that already holds something always stays.

The language key holds `name`, `description` and `words`. A widget without them shows its own name, the line from its admin notes, and the icon of its kind or package.

When a layout still refers to a widget that was deleted or whose package was removed, the editor shows a Missing block in its place with Remove and Replace. Replace opens the same picker and puts the chosen widget in the missing block's position. The layout keeps the missing entry until an editor removes or replaces it.

Packages declare previews in `resources/previews/previews.json`, written by the generator described below. Each entry maps a widget identifier to a file inside the same directory:

```json
{
    "previews": [
        {
            "widget": "example.gallery",
            "path": "resources/previews/gallery.webp"
        }
    ]
}
```

`widget` must exactly match the saved widget key, resolved component identifier, or view identifier. Components inherited from the widget's loaded blueprint also match. Use the canonical component identifier to cover independently created widget records. The preview is resolved when the picker renders, so existing records do not need a migration or a setup rerun. The index is read from disk rather than registered as a manifest contribution, so it creates no runtime registration receipt.

Keep the image inside the owning package's `resources/previews/` directory (it is not published to the public web root). Use a real widget rendering with representative demo content, 480 × 300 WebP. The resolver accepts WebP, PNG and JPEG up to 512 KiB; missing files, non-images, SVG and paths escaping the preview directory fall back to the icon. It embeds validated image bytes in the admin card, so no asset publication or public file-serving route is needed. Hosts must permit `data:` images in the admin content security policy.

The card's image alternative text identifies the widget using the package translation. Fallback icons have a translated accessible label; decorative icon markup is hidden from assistive technology. Disabled widgets retain their disabled state and cannot be selected. The picker hydrates image and blueprint relationships before rendering.

Preview assets are admin metadata. They do not belong in public render data, stored widget content, public fragments or exports. This resolver does not change the public rendering pipeline.

Previews are produced from committed captures of the real widget. Use a capture the package already has; when none shows the widget, add one under the package's `resources/previews/captures/`. Each preview is a 480 × 300 WebP cropped from a reviewed capture and stored in the owning package, alongside the matching `capell.json` declaration.

Today the ten `widget-*` packages and the Foundation theme sections (navigation, hero, features, search, content listing, proof, form, call to action, footer, opening hours) ship previews cropped from their public-output captures. The remaining registered widgets (Layout Builder built-ins, modern and kitchen-sink sets, the cookbook widget, Foundation pagination and contact split) are listed in `tests/Fixtures/widget-preview-pending.json` until a capture exists. The coverage contract test compares that list with the registered widgets, so a new widget without a preview, or a preview that lands without shrinking the list, fails the suite.
