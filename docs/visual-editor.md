# Full-screen visual editor

Design record for the Layout Builder's full-screen editor (December 2026). It
compares Capell with a reference full-screen editor (ForestCMS, Laravel and
Filament) and says what Capell copies, what it improves and what it leaves out.

## The problem

The Layout Builder already has the parts a visual editor needs: a structure
tree with search and keyboard control, a canvas that renders the page in a
shadow root, an inspector with Edit, Duplicate and Remove, desktop, tablet and
mobile sizes, undo and redo, an unsaved-changes badge, starter layouts and a
one-click widget picker. It runs inside the page form, under the admin top bar
and beside the admin sidebar, so on a laptop the canvas is a narrow strip in
the middle of the screen and the page's own fields sit below it.

## What Capell lacked against the reference

| Reference editor                                           | Capell before                                          | Where it goes                               |
| ---------------------------------------------------------- | ------------------------------------------------------ | ------------------------------------------- |
| Full screen, no admin sidebar                              | Inside the page form                                   | This package, slice 1                       |
| A way into the visual editor on the edit page              | Only the Layout tab and Arrange section                | This package, slice 1                       |
| Back, page switcher and locale in the top bar              | None                                                   | This package, later slice                   |
| One Publish split button in the editor                     | Save layout only; Publish lives on the page form       | Core contract and this package, later slice |
| Header and footer labelled "shown on every page"           | A shared-layout notice above the editor                | This package, later slice                   |
| "+ Add" on each tree row, hover duplicate, hide and delete | One "+" at the top of the tree                         | This package, later slice                   |
| "+" between sections on the canvas                         | Add widget per container; no insert between containers | This package, later slice                   |
| Fields in the right panel                                  | Edit opens a modal                                     | This package, later slice                   |
| Theme settings rail in the editor                          | Theme Studio group on the Settings screen              | Core and this package, done                 |
| Per-section custom CSS                                     | HTML class under Advanced                              | Left out, see below                         |

## Design

- **One route, no menu item.** The editor is a page of the Pages resource at
  `/pages/{record}/visual-editor`, added through the `PageResourcePageExtender`
  contract. It registers no navigation, so the package keeps its one menu item.
- **Full screen.** The page uses Filament's base layout: no sidebar and no top
  bar. One bar holds "Page details", the page name, undo, the assistant where an
  AI service is connected, and at the right one button: four controls at most,
  and the assistant. `editor-top-bar.test.mjs` refuses a fifth. Redo, the three
  sizes and any new action go in the menu behind the button's arrow
  (`ArrangesTheBar`).
- **Few controls in view.** With a headline chosen on a first visit at 1440px at
  most twenty controls are in view: sixteen in the bar and the panel
  (`VisualEditorControlsInViewTest`) and four over the page
  (`visual-editor-frame-toolbars.test.mjs`). The structure column is closed until
  somebody opens it from the menu, and the browser remembers that per person.
- **One button, one menu.** The button and its arrow are a Filament action and
  an `ActionGroup` marked `data-publish-menu`, as on the page form. The ways to
  save come first in the menu, and nothing stands beside the button.
- **An assistant that never publishes.** `AsksTheAssistant` takes a question, and
  AI Orchestrator asks the service in a queued job. The person's right to change
  the page is checked for every question, answer, change and stop.
  `PageWordsForAssistant` reads the unsaved words by a list of field names, so a
  stored setting or key is never sent. The panel is AI Orchestrator's, the same one
  as on every admin screen (`capell-ai-orchestrator::assistant.panel`). The
  conversation lives in the browser tab and ends when the person signs out.
- **New words from the assistant.** Words this person may change are sent with a
  mark, such as `[t12.title]`, and the answer names the mark. `MarkedWords` takes
  only plain text and paragraphs of plain text, so a link or bold text is never
  lost. Nothing is stored until **Keep**. Then `changeWordsInDraft` looks the mark
  up again, with the rights of that moment, and leaves words alone that changed
  since. **Undo** is the same call with the old words, and puts back the stored
  value itself, which `wordsAssistantReplaced` keeps on the server. Where a save does not go in
  the page's draft, or somebody else holds the page, the assistant only answers.
- **Two components, one bar.** The bar belongs to the page
  (`filament/pages/visual-editor-bar.blade.php`). The builder is a component of
  its own and puts its parts into the bar's marked places with `x-teleport`
  (`visual-editor/bar/full-screen.blade.php`). The bar stands outside the part
  that Admin's page lock makes read-only, so a part that changes something calls
  `followPageLock()`.
- **True right now.** "Also changes 2 other pages" stands under the page's name,
  and only while it is true. What waits, "You have changes that are not live" or
  "Goes live 3 January, 09:00", stands on one line under the bar, with what can
  be done about it.
- **One Save.** Core's `ResolvePageSavingAction` says which buttons somebody gets,
  the same as in the page form: **Save** on a live page, **Publish** where something
  waits, and **Save draft** without the publish right. The arrow joined to it
  holds **Save draft** or **Save as draft**, **Schedule** and **Unpublish**. The panel has no button of its own here.
- **Everything goes along.** Each of those buttons, and Cmd/Ctrl+S, goes through
  `SavesTheWholePage::savePageAs()`. The browser does not say what changed: the
  server compares the panel with what it was filled with, and stores its words
  and the layout together, or nothing. When a save is refused, or has to ask
  first, everything stays on the screen, with a picture that was just chosen. A
  new way to save goes through the same method: `VisualEditorSavingTest` goes
  over all that Core can offer.
- **A press shows at once.** The button turns until the answer is there. One more
  press during a save is done after it.
- **The same builder.** The page mounts the existing Layout Builder component
  with the page, its site and its layout, so permissions, saving, conflict
  checks, undo and the preview are the ones already tested. There is no page
  form here, so the builder fills the bar's buttons and opens on the
  layout canvas for anyone who may change the layout.
- **Choose, change, save.** On a live page **Save** shows the change to visitors at once. **Save as draft** keeps it, and
  visitors see the live page until somebody publishes. Words, pictures, items, the layout and the heading of a Hero are all in that draft, and it is the same `PageDraft` the page form uses,
  as the part `editor` (`EditorDraftPart`). See [How the draft works](#how-the-draft-works).
- **History.** Each publish from the editor is one version in the page's History, named after what changed: "Headline changed",
  "Customer reviews added", "Photo replaced". The version holds the areas of the layout and, for each widget in them, its
  settings, words and picture ids (`LayoutContentPageStateContributor`). Restoring puts them back only while this page
  alone shows them. A shared layout or widget stays as it is, the entry of such a change says how many pages share it, and
  it has no Restore button. A widget's name, status, dates and type, its rows in `widget_widgets`, the words of a placed
  section record, and a picture's description and focal point are not part of a version. A change to one of these alone
  makes no entry, and a restore leaves it as it is. Each version holds the page and all its sections in full, and none is
  deleted: there is no limit on how many a page keeps, and a replaced picture stays in the trash while a version names it.
- **One page's own layout.** In the menu behind the button's arrow, "Use on this page only" copies the saved layout, points the page at the copy and reopens the
  editor on it. This happens at once, as visitors see no difference. The draft and unsaved layout changes move to the
  copy, so they never reach the pages that keep the original. It needs the same rights
  as changing the layout, plus the right to add one. Widget content stays
  shared; "Change only this one" separates one widget's settings, not the text
  of the items in it. A page form that was already open, or restored from an
  autosave, keeps the page on its copy.
- **View page.** A live page has a link to its public address in that menu and in
  the published message. With several languages it opens the site's own, which
  is what the canvas shows.
- **Entry point.** The page's Layout tab gets a "Full screen" and an "Open in a new tab" button
  beside the page's areas. It is the one way in from the page form. It shows
  only on a page with a layout, to someone who may edit the page and that
  layout.
- **Where pages open.** Every page opens in its details, the page form. The
  visual editor stands in that form, and is a button of its own beside Edit in
  the list of pages.
- **Where a page's words are.** `VisualEditorPageEditorProvider` answers Admin's
  `PageWordsEditor` contract, and Admin asks it in one place
  (`ResolvePageEditorProviderAction`), so that the form of a page made of
  sections folds its empty text boxes. `PageWordsAreInSections` holds the rule: a
  section that visitors see in the main area, and no text of the page's own that
  they see. A menu, a trail, a footer or a list of pages is not a section; the
  last part of a widget's component name says which it is. The answer is given
  for every row of the Pages list, so it reads only what the list has loaded and
  the widgets once for the request.
- **Access.** Opening the editor needs edit access to the page. The builder then
  applies its own content and layout permissions, as it does in the page form.
  A layout that belongs to another site is treated as no layout.
- **Empty state.** A page without a layout shows one sentence and one button,
  "Page details", where the layout is chosen.
- **Words first.** Selecting a widget opens one panel. It starts with the
  heading and text of the widget's item (from the item's own record, in the
  page's languages), and a click on words focuses their field. The widget's
  settings are closed groups under the words, with no tabs, and each says what
  it holds now. `InspectorForm` lays the widget's own form out that way, so a
  configurator is written once and every field keeps its rule and its place in
  the stored data. `InspectorFields` then fits the fields to the panel: one row
  to choose the language, a text toolbar of one row with the rest behind More,
  and one line for each row of a list, with Move, Duplicate and Remove behind
  its own More. The panel's width follows the editor's, and its fields use all
  of it. A group with nothing to show is not drawn. A widget with fields of its
  own shows at most six at first: `WidgetPart::look()` keeps how it is drawn in
  the whole form, `WidgetPart::group()` holds a part that only some styles
  or pages use, and `WidgetPicture` shows a picture as the picture. A part that
  holds typed words is always there. The browser remembers for each person which
  groups they opened, and an error or a click on the page opens the group that
  holds the field. `WidgetFormRules` checks all this in a test. An item can say which
  words the page does not show with `meta.content_contract`: `title`, `summary`
  or `content` set to `false` leaves that field out. Words are saved on their
  own, through the same path and checks as the item's full
  form. Only items the person may change are offered, and a linked page keeps its
  words on its own page. A line at the foot of the panel says when the text is
  also on other pages: they change with this one. The editor asks before
  it drops unsaved typing, and a save is refused, with the typing kept, when
  someone else changed the text or holds the page. The panel's title, that line
  and the Save button stay in view while the fields scroll between them. On a
  narrow screen the panel is a drawer that leaves the page usable.
- **Full screen for more than a few fields.** A click on a widget with a list or
  more than five fields of its own opens its whole form over the page
  (`WidgetOpening`). The type's **Opens in** setting comes first. A widget chosen in the structure
  stays in the panel, where **Edit full screen** opens the same form with what
  was typed. Both save through the same path.
- **One window high.** On a wide screen the editor is as tall as the window. The
  structure, the page and the panel each scroll on their own.
- **One short strip.** The selected item has **Move**, **Add below** (**Add
  widget** on a section) and **More**, which opens the panel's three-dot menu. A section's
  strip shows only when the section itself is picked, so a widget never shows
  two.
- **Hiding a widget.** **Hide on the page** in a widget's menu sets `hidden` in
  the meta of that one place, as hiding a section does, so it is part of the draft
  and can be undone. `LayoutContainerVisibility` keeps both from every public
  reader: the page, stored pages, search, the copies for AI and the public API.
  The editor draws the page with `allShown()`, so places keep their numbers, and
  covers the widget with one striped line and **Show it again**. A public reader
  must take its containers from `visible()`.
- **A section at once.** The plus adds a section without a form, chooses it and
  offers **Add a widget**. Its key, `section-3`, is made by the editor and stands
  only in the closed Advanced group of the section's settings.
- **Dragging to reorder.** Sections and widgets are dragged into order on the
  canvas, and the new order is saved like any other change.
  Widgets usually fill their section, so a section is dragged by the Move handle
  in its bar. No drag starts while someone else holds the page or when the
  editor's changes go to review. If the page is taken during a drag, the drop
  moves nothing and a notice says why.
- **Reordering without dragging.** Tab to a section or widget on the canvas and
  press Enter to reach its bar, then press the up or down arrow key on the Move
  handle, or use Move up and Move down under More. Escape goes back to the
  section or widget. The rows view has the same two moves in the section
  bar and the widget menu. Focus stays with the moved item, and its new position
  is announced to screen readers. The same page lock applies.
- **The panel stays with its widget.** Moving a widget by drag, button or key,
  also to another area, removing or pasting one above it, and renaming its area
  leave the open widget in the panel, with what was typed there and not saved
  yet. When the open widget itself is removed, its area is chosen and not the
  next widget.
- **The canvas does not act.** A click on the page selects a widget and nothing
  else. Links, buttons, forms, fields, players, menus and `wire:navigate` do
  nothing, by mouse, keyboard, touch or drag, and this holds for content drawn
  later. Only the editor's own controls take keyboard focus. One guard in the
  frame, `guardCanvasFrame()`, stops every event before the page sees it. The
  editor's own handlers are registered through it, so add a new one with its
  `on()` and not with `addEventListener`.
- **Small screens.** Below 1024px the builder's existing drawers take over: the
  tree opens over the canvas from the bar's menu, and the inspector opens below the bar.
  The bar keeps the back button as an icon with its label for screen readers.
- **On a phone.** Below 768px the page is shown as a phone shows it, with no
  buttons over it. The panel has the words, the picture and Hide; adding, moving
  and undo are in the menus. One line says that moving and styling is easier on a
  larger screen.
- **Toolbar width.** Inside a page or layout form the builder has a toolbar of
  its own. It measures itself and drops labels in steps:
  Desktop, Tablet and Mobile first, then Show as rows, Structure and Theme.
  **Save Layout** keeps its words, and saves what is typed in the panel too, as
  Save of the form around it does (`saveTypedInPanel()`). Every icon has a name and a tooltip. When even the
  icons do not fit in one row, they stand in two.
- **Narrow areas.** The rows view sizes each area by the area's own width, not
  the window's. In a narrow one a name has the row and runs to two lines, and
  the buttons fold into one "…" menu that also works by touch and keyboard.

## How the draft works

The editor reads and saves live rows in many places. Instead of teaching each of them about drafts, `EditorDraftWorld`
opens a transaction, writes the draft into the tables, lets the request run, and rolls everything back. What the request
changed is read before that and stored in the draft. Nobody else sees what an open transaction holds.

- **What is in the draft.** For each row: how it was when it was first changed (`was`) and how it is in the draft
  (`now`). A new picture belongs to the `PageDraft` until it is published. A section or widget made and not placed yet is
  in the draft too.
- **What is saved at once.** What belongs to the whole site: a new page, type or preset made from the editor, the theme,
  who holds the page, and **Use on this page only**. Use `outside()` or `lasting()` for such a change.
- **What waits for a commit never runs.** A job or event after commit is lost with the rollback. Do it in
  `EditorDraftPart::publish()`.
- **Saving at once.** **Save** on a live page stores a draft and publishes it in the same transaction. A question or a
  refusal undoes both, so no draft is left that nobody asked for.
- **Dates.** Core's `SchedulePageAction` sets them, as for the page form. `SetPageDatesAction` stores what is typed first,
  in the same transaction. A page that nobody sees yet gets its draft then too, so that it is complete at its time.
  After that, **Save draft** by somebody who may publish writes the page itself, as in the page form, and goes live with it.
  What somebody else saves waits in the draft, and they are told that the page goes live without it. Unpublishing takes the
  date off the draft.
- **Publishing.** `PublishEditorDraftAction` publishes every part of the page's draft in one transaction, or nothing. It
  waits for its turn in the page tree first, before it locks a row.
- **The live page changed meanwhile.** A row whose live values are neither `was` nor `now` is named in a question before
  it is replaced. Answering replaces what was named and nothing else.
- **Two people.** A save on a draft that a colleague saved meanwhile is refused, and what was typed stays on the screen. When the colleague typed in the page form, Save draft still works, and Publish, Schedule and Discard wait until you have reloaded the page: nobody puts words live, dates them or throws them away without having seen them.
  What the draft has from the page form cannot be seen on the canvas, so the editor names it with a link, and again when
  somebody publishes. The page form names the layout and widgets in the same way.
- **Without the publish right.** Everybody who may edit the page shares its one draft, also on a live page, and only
  somebody who may publish puts it live. Inside the draft nothing is held back, a picture included, as it reaches nobody. All of it is
  asked of whoever publishes. Where a copy of the page holds changes for review, they go there from the page form, as before.
- **A shared layout.** The question before publishing names the other pages that change. Somebody who may not publish
  those pages cannot publish the draft.
- **A copy that waits in a workspace.** The editor does not open it, because its layout and shared widgets are the ones
  visitors see now. Its Layout tab says to publish it first and then change its widgets.
- **Drafts of single items.** Publishing Studio's older drafts of one section stay in their workspace. The editor makes
  none on a page whose draft it keeps.

## Decisions

Ben settled the first three on 13 December 2026.

- **The page form stays the default.** Opening a page goes to its form, as now;
  "Open in a new tab" in the Layout tab opens the full-screen editor, and
  each person can choose to open every page there. Most page edits are
  fields (title, slug, SEO, publishing), which the form handles well, and the
  editor is for arranging the layout. Making the editor the default would put
  a canvas in front of people who came to change a title.
- **Theme settings move into the editor, and their separate screen goes.** The
  Theme Studio settings (colours, fonts, shape, heading scale and the other
  presentation defaults) become a left-rail panel in the full-screen editor,
  previewed live on the canvas, and the Theme Studio group leaves the Settings
  screen. Theme choices only make sense against a page, so they belong beside
  one; it leaves one place to change the look and one fewer settings entry.
  The panel also changes the site's theme. Everything else about themes stays on
  the Themes screen.
- **No custom CSS per section; CSS stays at theme level.** Per-section CSS adds
  an option most editors never need, lets an editor break the theme on one
  page only, and puts author-written CSS into public output. Themes and
  Foundation presets own the look; a developer who needs a one-off style adds
  a class under Advanced.
- **No "Workflow" menu group.** Capell's sidebar has four groups (Website,
  Design, Grow, Settings), and workspaces and approvals stay off until enabled.
- **No "Edit code" on themes.** Theme building is a developer path that starts
  from one command, not an in-browser code editor.
- **No members toggle on the dashboard.** Customer Portal already covers visitor
  accounts, and package dashboard widgets are opt-in.
- **Already in Capell:** the get-started checklist (Welcome Tour), dashboard
  stat tiles and recent activity (the work-first dashboard), the forms inbox
  (Form Builder) and the theme Preview and Apply confirmation (Themes screen).

### The theme rail

The toolbar's **Theme** button opens a rail in the structure tree's place. On a
narrow editor it sits along the bottom, so the page stays in view above it.

- **Who sees it.** Someone who may open Settings, because the values apply to
  every page. The button is disabled while someone else holds the page, and the
  server refuses the save as well.
- **Preview.** Unsaved values go to the canvas only, as the same `--theme-*`
  variables the public page uses. A theme that writes CSS of its own from them
  adds it with a `ThemePreviewCssContributor`; Foundation does. Closing the rail
  takes them back, after a warning when there is something to lose. **Save
  theme** is separate from the page's Save and Publish and changes the site at
  once. When the page is saved while theme values are not, the editor says so and
  keeps them in the rail.
- **Another theme.** On the full-screen editor, **Change theme** gives the whole
  site another installed theme at once, without Publish. It says so first, and
  which sections will look simpler. It asks for unsaved changes to be saved, and
  opens the editor again. The page's draft stays a draft. A layout keeps a theme
  that somebody chose for it, and the window names its pages. Only someone who
  may change the site and the theme gets it.
- **Two people.** The rail holds every value of the theme. When the theme or its
  colours changed after it was opened, **Save theme** is refused and says so.
- **Colours that can be read.** A colour that is hard to read on the background
  is not saved, and the message names it. A grey nobody touched does not stand in
  the way of a new background: it is made as much stronger as it needs, and the
  editor says so.
- **Where values are saved.** In `ThemeStudioSettings::themeOverrides`, under the
  key of the site's theme, and only where they differ from the theme's preset.
  Every first-party preset sets its own colours, so a value saved to the shared
  `brandProfile` would never reach the page. Every site on the same theme gets
  the saved values.
- **Values set elsewhere.** The site's branding and the theme record's own tokens
  outrank the rail. Those fields are disabled and say where to change them.
- **What a theme uses.** A value shows only where the theme's CSS reads its
  variable. Foundation takes the colours changed in the rail over those of its own
  settings.

### How a page is edited

There is one page editor and no mode to choose (December 2026). It replaced the
**Page form shows** choice that was briefly offered on page types.

- **The editor stands in the page form.** The **Layout** tab holds the visual
  editor itself: the same component as the full-screen page, mounted with
  `inPageForm`. It loads when the tab is opened. Above the page stands a list of
  what is on it, each item with its own first words; a phone shows the list and
  keeps the page behind **See the page**. **Full screen** gives the running
  editor the whole window, and the button beside it opens the full-screen page
  in a new tab.
- **One Save.** In the form the editor saves only in the page's draft
  (`keepForPageForm()`), and the browser asks for that before the form saves,
  publishes or dates the page. The form's own **Publish** then puts words and
  layout live together. The page's own text has its fields in the form, so a
  click on it goes there.
- **No setting in the admin.** The **Page form shows** choice and the older
  **Allow editors to change layouts** switch are gone from page types and from a
  page's Layout tab. A migration in Core removed the choice already stored in
  `meta.editing_mode`, so no page stays in a reduced form.
- **Code can still set a mode.** Core keeps `PageEditingMode`, read through
  `PageEditingMode::forPage()`: `simple` (title and content, no
  editor), `simple_visual` (the default: content and editor) or `layout_first`
  (editor, no content field). The admin never offers
  it as a choice; seeders and code set it. The error and maintenance page types
  are seeded as `simple`. It changes the admin form only: the public page is the
  same in every mode, and a test renders it in each to prove it.
- **Who sees the editor.** Someone who may edit the page and may
  change its layout (the editLayout ability on the page and on its layout, the
  rules the builder applies). The editor itself refuses a page whose mode is
  `simple`.
- **Rejected wording: "layout comes from a template".** Capell says layout.
  Pages use layouts; "template" is the page's Blade template, a different thing.

## Later slices

The remaining ideas are tracked in the programme ledger, each with its owning
repository and size: the Publish button and page switcher in the top bar,
tree row actions with inline "+ Add", "+" between containers, fields in the
right panel, shared-region labels, and one open product question: hiding a
widget on one page.
