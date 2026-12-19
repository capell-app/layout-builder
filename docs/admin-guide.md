# Using Layout Builder

This guide is for editors who build pages and owners deciding how to use widgets and sections. Every step uses the labels you see on screen.

## Using Layout Builder (editor how-to)

### How to make your first change from the live page

1. Open the page in the admin visual editor. Its mode toggle offers **Content** and **Layout builder**.
2. To change text or images in a widget, use **Content**.
3. To add, move or remove widgets, use **Layout builder**. It needs the structural Layout permissions, so ask an administrator if the control is missing or a change is refused.
4. Save the page. Saving a page is supported from both controls; if a save is refused, read the message on screen and check your permissions before retrying.
5. If the Layout is shared, a change to it reaches every page that uses it. Open the other affected Pages and check them before you finish.

### How to open the full-screen visual editor

1. Open the page in the admin.
2. In the **Layout** tab, select **Visual editor** beside the layout's name. It is also in the page's **More** menu. It shows when the page has a layout, the page type's form offers the layout, and you may change the layout.
3. To start at one part of the page, select a container or widget in the **Outline** below the layout's name instead. The editor opens with it chosen.
4. The layout opens across the whole window, without the admin menu. Arrange it, then select **Save Layout**.
5. Select **Back to page** to return to the page's fields. If you have unsaved layout changes, you are asked before leaving.

### How to choose what a page form shows

1. Open **Blueprints** under Design and edit the page type.
2. In the **Frontend** tab, set **Page form shows**:
    - **Title and content**: the page's title and content field only. There is no **Visual editor** button or **Outline**.
    - **Title, content and layout**: the content field, the **Visual editor** button and the **Outline**. This is the default.
    - **Title and layout**: the **Visual editor** button and the **Outline**, without the content field. Use it for a page type built only from widgets.
3. Save the page type.
4. To change it for one page, open the page and set **Page form shows** in its **Layout** tab. Leave it empty to use the page type's choice.

The choice changes the page form only: the page looks the same on the site in every case.

### How to add a widget to a page

1. Open the page in the admin and select **Visual editor**.
2. From the widget panel, drag a widget (for example a text block, image, or button) onto your page, or select **Add widget** at the end of a container.
3. Drop it where you want it to appear.
4. Select **Save Layout**.

![Edit a layout and its widget containers.](screenshots/layout-builder-editor-main-sidebar.png)

### How to edit a widget's text, image, or colour

1. Click the widget on the page.
2. Change its text, swap its image, or pick a colour in the panel that opens.
3. Select **Save Layout**.

### How to reorder widgets

1. In the visual editor, drag a widget up or down.
2. Drop it in its new position.
3. Select **Save Layout**. The new order shows on the live site.

### How to tune a layout container

1. In the visual editor, select the container that holds the widgets you want to adjust.
2. Open **Layout & appearance**. Set width and alignment, then use:
    - **Spacing** for the gap between widgets inside the container.
    - **Padding** for space between the container edge and its widgets.
    - **Border** for the container edge treatment.
3. Leave a value at **Theme default** to inherit the theme's normal treatment. Choose **None** when the container must explicitly have no spacing, padding, or border, even if the theme supplies one.
4. To vary padding by screen size, enable **Customise padding by breakpoint**. Base padding applies at every size, tablet replaces it from the tablet breakpoint, and desktop replaces the effective tablet or base value from the desktop breakpoint. An empty override inherits the preceding value; **None** removes padding at that breakpoint.
5. Open **Background** only when the container needs its own background.
6. Open **Theme settings · {Theme name}** for controls supplied by the active theme. The swatch icon and description identify these as theme-owned values for this container only.
7. Use **Reset theme settings** to clear only this container's values for the active theme. Confirm the action, then save the container normally. Core settings and values saved for other themes are left in place.
8. Open **Advanced** for column position, responsive visibility, tag, HTML class, column overrides, and legacy margin. Margin is outside the container; keep it for existing layouts, but prefer spacing and padding for new visual changes.
9. Select **Save Layout**.

![Recognise and reset the active theme's container-local settings.](screenshots/layout-builder-edit-container-theme-settings.png)

### How to hide a container from visitors

1. Open the layout editor and select the container.
2. Choose **Hide container** in the panel beside the canvas, or open the container's **Actions** menu on the canvas and choose it there.
3. Select **Save Layout**. Visitors no longer see the container or its widgets. It stays in the editor, dimmed and marked **Hidden**, with its widgets and settings kept.
4. To bring it back, choose **Show container** and save again. Undo also reverses either change before you save.
5. A container kept in step with a linked preset cannot be hidden. Use **Detach preset** first.

### How to upload an image or file for a widget

1. Click the widget, then the image or file field.
2. Upload a new file, or pick one you have used before.
3. Select **Save Layout**.

### How to manage reusable widgets

1. Go to the **Widgets** list to see your reusable widgets by component, usage, and status, and to search or filter them.

![Scan reusable widgets by component, usage, status, and search or filter state.](screenshots/widgets-admin-index.png)

2. Open a widget to set its component, display settings, translations, and widget assets.
3. Save the widget so it is ready to drop onto pages.

![Configure a reusable widget, its display settings, translations, and widget assets.](screenshots/create-edit-widget-form.png)

### How to reuse a widget on another page

1. Create or edit a reusable widget in **Widgets** and give it a clear name.
2. In the other page's layout container, click **Add Widget**.
3. Select the existing widget and save the page instead of rebuilding it.

### How to review your sections

1. Open the **Layouts** list to review your saved sections and layout records.
2. Use it to see what reusable sections exist before building a new page.

![Review layout sections and layout-builder managed records.](screenshots/sections-admin-index.png)

## Rolling out Layout Builder (for owners)

### Turn on first

- Pages with a few core widgets. Start with text, image, and button widgets so editors get comfortable building and arranging pages before you introduce more advanced blocks.

### Add when needed

| Need                         | Enable                                                            |
| ---------------------------- | ----------------------------------------------------------------- |
| The same block on many pages | Create it once in **Widgets**, then select it with **Add Widget** |
| Richer page sections         | Add more widget types as your team is ready                       |

### Don't enable yet

- Hold back the full widget set on day one. A long panel of unfamiliar blocks slows new editors down.

### Who does what

| Role       | First useful screen                                   |
| ---------- | ----------------------------------------------------- |
| Editor     | The visual editor: add and arrange widgets            |
| Site owner | The **Widgets** list: see the reusable widgets in use |

## Troubleshooting for editors

| What you see                           | What it means                                              | What to do                                                              |
| -------------------------------------- | ---------------------------------------------------------- | ----------------------------------------------------------------------- |
| A widget isn't where I dropped it      | The page wasn't saved, or another widget shifted it        | Drag it back into place and save the page                               |
| My change isn't on the live page       | The page is still serving a cached copy                    | Wait a moment, or ask whoever manages caching to clear that page        |
| I can't find a block I built before    | It was not saved as a reusable widget                      | Rebuild it in **Widgets**, then select it with **Add Widget** next time |
| The image looks wrong on the live site | The wrong file was picked, or it needs a moment to process | Re-open the widget, confirm the image, and save again                   |
