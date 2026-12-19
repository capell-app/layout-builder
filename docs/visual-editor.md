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
| "Visual editor" button on the edit page                    | Only the Layout tab and Arrange section                | This package, slice 1                       |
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
  bar. A slim bar holds "Back to page", the page name and which layout it uses,
  while the builder's own note says when the layout is shared with other pages.
- **The same builder.** The page mounts the existing Layout Builder component
  with the page, its site and its layout, so permissions, saving, conflict
  checks, undo and the preview are the ones already tested. There is no page
  form here, so the builder shows its own Save layout button, opens on the
  layout canvas for anyone who may change the layout, and leaves out Clone,
  which switches the page to a copy through the page form.
- **Entry point.** The page's Layout tab gets a "Visual editor" link beside
  the layout's name, where the reference editor shows its "layout comes from a
  template" notice. The page editor's More menu gets the same entry through
  `PageHeaderActionExtender`; contributed header actions stay in that menu so
  Publish remains the one primary button. Both show only on a page with a
  layout, to someone who may edit the page.
- **Access.** Opening the editor needs edit access to the page. The builder then
  applies its own content and layout permissions, as it does in the page form.
  A layout that belongs to another site is treated as no layout.
- **Empty state.** A page without a layout shows one sentence and one button,
  "Back to page", where the layout is chosen.
- **Dragging to reorder.** Sections and widgets are dragged into order on the
  canvas, and the new order is kept with Save layout like any other change.
  Widgets usually fill their section, so a section is dragged by the Move handle
  in its bar. No drag starts while someone else holds the page or when the
  editor's changes go to review. If the page is taken during a drag, the drop
  moves nothing and a notice says why.
- **Reordering without dragging.** Tab to a section or widget on the canvas and
  press Enter to reach its bar, then press the up or down arrow key on the Move
  handle, or use the Move up and Move down buttons beside it. Escape goes back
  to the section or widget. The rows view has the same two moves in the section
  bar and the widget menu. Focus stays with the moved item, and its new position
  is announced to screen readers. The same page lock applies.
- **Small screens.** Below 1024px the builder's existing drawers take over: the
  tree and inspector open over the canvas from the toolbar. The bar keeps the
  back button as an icon with its label for screen readers.

## Decisions

Ben settled the first three on 13 December 2026.

- **The page form stays the default.** Opening a page goes to its form, as now;
  the "Visual editor" link opens the full-screen editor. Most page edits are
  fields (title, slug, SEO, publishing), which the form handles well, and the
  editor is for arranging the layout. Making the editor the default would put
  a canvas in front of people who came to change a title.
- **Theme settings move into the editor, and their separate screen goes.** The
  Theme Studio settings (colours, fonts, shape, heading scale and the other
  presentation defaults) become a left-rail panel in the full-screen editor,
  previewed live on the canvas, and the Theme Studio group leaves the Settings
  screen. Theme choices only make sense against a page, so they belong beside
  one; it leaves one place to change the look and one fewer settings entry.
  Choosing and applying a theme stays on the Themes screen.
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
  variables the public page uses. Closing the rail takes them back, after a
  warning when there is something to lose. **Save theme** is separate from Save
  layout.
- **Where values are saved.** In `ThemeStudioSettings::themeOverrides`, under the
  key of the site's theme, and only where they differ from the theme's preset.
  Every first-party preset sets its own colours, so a value saved to the shared
  `brandProfile` would never reach the page. Every site on the same theme gets
  the saved values.
- **Values set elsewhere.** The site's branding and the theme record's own tokens
  outrank the rail. Those fields are disabled and say where to change them.
- **What a theme uses.** A value shows only where the theme's CSS reads its
  variable. Foundation's standard pages take their colours from Foundation's own
  settings, so the rail's values make no visible difference there.

### How a page is edited

Ben settled how a page is edited on 13 December 2026.

- **A normal page stays simple.** Its form shows the title and the content
  field, never an empty form that only says where the layout comes from. The
  full layout builder opens from the **Visual editor** button and is no longer
  built into the page form. In its place the Layout tab shows an outline: a
  short, read-only list of the layout's containers and widgets, named as in the
  editor's structure tree, each opening the editor at that place
  (`?container=<key>&widget=<index>`, checked against the saved layout).
- **One setting, three values.** **Page form shows** decides what a page's form
  offers: **Title and content** (`simple`: no button or outline), **Title,
  content and layout** (`simple_visual`: the content field, the button and the
  outline) or **Title and layout** (`layout_first`: the button and the outline,
  no content field). A page type sets it on its blueprint; a page can override
  it in its Layout tab. It changes the admin form only: the public page is the
  same in every mode, and a test renders it in each to prove it.
- **The setting lives in Core and replaces "Allow editors to change
  layouts".** Core owns the content field, the page type form and the Layout
  tab, so hiding the field and editing the setting need Core either way, and
  there is no page type form extender for a package to add a field with. The old
  switch meant the same as **Title and content** and would have contradicted
  the new setting, so it went rather than becoming a second toggle. Core names the values neutrally (content and layout); this package reads
  them through `PageEditingMode::forPage()` to decide whether to show the button
  and outline.
- **Seeded defaults.** The error and maintenance page types are **Title and
  content**, as they had layout changes switched off. Every other seeded page
  type (Default, Home, System) and the demo and starter page types keep the
  default, **Title, content and layout**: their pages carry content that their
  layouts render, so **Title and layout** would hide text people wrote. It is
  for a page type built only from widgets, which a site defines for itself.
- **Who sees the button and outline.** Someone who may edit the page and may
  change its layout (the editLayout ability on the page and on its layout, the
  rules the builder applies). The page's own **Page form shows** choice follows
  the same rule; it is left out of the form for anyone else, so their save keeps
  it. The editor itself refuses a page whose mode is **Title and content**.
- **Add to this page goes.** The sidebar button put a widget into the builder in
  the page form, which is no longer there. The editor's Add widget button at the
  end of each container does the same job, and the outline opens the editor at
  the container.
- **Rejected wording: "layout comes from a template".** Capell says layout.
  Pages use layouts; "template" is the page's Blade template, a different thing.

## Later slices

The remaining ideas are tracked in the programme ledger, each with its owning
repository and size: the Publish button and page switcher in the top bar,
tree row actions with inline "+ Add", "+" between containers, fields in the
right panel, shared-region labels, and one open product question: hiding a
widget on one page.
