# Using Layout Builder

This guide is for editors who build pages and owners deciding how to use widgets and sections. Every step uses the labels you see on screen.

## Using Layout Builder (editor how-to)

### How to make your first change from the live page

1. Open the page in the admin visual editor. Its mode toggle offers **Content** and **Layout builder**.
2. To change text or images in a widget, use **Content**.
3. To add, move or remove widgets, use **Layout builder**. It needs the structural Layout permissions, so ask an administrator if the control is missing or a change is refused.
4. Save the page. Saving a page is supported from both controls; if a save is refused, read the message on screen and check your permissions before retrying.
5. If the Layout is shared, a change to it reaches every page that uses it. To change only this page, select **Use on this page only** beside the shared-layout note first. Otherwise, open the other affected Pages and check them before you finish.
6. If published pages use the Layout and your role may not publish them, the builder says so and only **Use on this page only** is open to you.

### How to open the full-screen visual editor

1. Open the page in the admin.
2. In the **Layout** tab, select **Change in visual editor** beside the list of the page's items. It shows when the page has a layout and you may change the layout.
3. To start at one part of the page, open the tab of its area in that list and select the item instead. The editor opens with it chosen.
4. The layout opens across the whole window, without the admin menu. Change it, then select **Save** at the top. It saves the layout and everything you typed in the panel. On a live page visitors see it at once. If other pages change too, you are asked first.
5. The arrow beside **Save** has **Save as draft**, **Schedule** and **Unpublish**. With a draft, a line at the top says "You have changes that are not live", and the button is **Publish**. A page that is not live yet has **Publish** too. **Save draft** is behind the arrow then.
6. Everything else is in the same menu, under the line: **Structure**, **Show as rows**, **Theme**, **Pages** and **View page**. Press `/` to open the structure and search it. **Show as rows** changes only the editor: each widget is a short row there, not the way it looks on the page.
7. If the layout is used by other pages too, the bar says so under the page's name. The menu behind the arrow then has **Use on this page only**.
8. Select **Page details** to open the page's fields: its name, address, dates and search settings. If you have unsaved layout changes, you are asked before leaving.

### Which editor a page opens in

A click on a page opens the editor that holds its words. That is so in the Pages list, the search, the dashboard, after setup and with "Edit this page" on the site.

- A page built from sections opens in the visual editor. So does a home page with a section.
- A page with its words in **Content** or **Hero text**, such as an article, opens in the page form.
- On a phone, for a page in the bin, and for somebody who may not change the layout, every page opens in the page form.

You can choose for yourself. **Always open pages in the visual editor** is in the **Layout** tab, below **Change in visual editor**. **Always open pages in the page form** is in the menu behind the arrow in the visual editor. Select it again to take the choice back. It changes nothing for anybody else, and a page the visual editor cannot open still opens in the page form.

Each editor has one button to the other: **Change in visual editor** in the form's **Layout** tab, **Page details** in the visual editor. On the form of a page built from sections, **Hero text** and **Content** are closed while they are empty. Select the line above them to open them.

### How to add a widget to a page

1. Open the page in the admin and select **Change in visual editor** in its **Layout** tab.
2. From the widget panel, drag a widget (for example a text block, image, or button) onto your page, or select **Add widget** at the end of a container.
3. Drop it where you want it to appear.
4. Select **Save** at the top.

![Edit a layout and its widget containers.](screenshots/layout-builder-editor-main-sidebar.png)

### How to edit a widget's text, image, or colour

1. Click the words on the page. The panel opens with that field ready to type in.
2. Change them and select **Save** at the top.
3. For a picture, button, colour or other option, open its group in the same panel. Each group says what it holds now. The same button saves everything you changed.
4. The panel says when the text or the widget is also used in other places. To change only this widget's settings, open the three-dot menu and choose **Make a separate copy** first. The text of a section or another item in it stays shared with the other places.

### How to reorder widgets

1. In the visual editor, drag a widget up or down.
2. Drop it in its new position.
3. Select **Save** at the top. The new order shows on the live site.

### How to tune a layout container

1. In the visual editor, select the container that holds the widgets you want to adjust, then select **Area settings**.
2. Open **Spacing and width**:
    - **Width** for how wide the container is.
    - **Space inside** for space between the container edge and its widgets.
    - **Space outside** for space around the container.
    - **More spacing options** for alignment and the space between its widgets.
3. Leave a value at **Theme default** to inherit the theme's normal treatment. Choose **None** when the container must explicitly have no spacing, padding, or border, even if the theme supplies one.
4. To vary the space inside by screen size, open **More spacing options** and turn on **Different space inside on tablets and desktops**. The base value applies at every size, tablet replaces it from the tablet breakpoint, and desktop replaces the effective tablet or base value from the desktop breakpoint. An empty override inherits the preceding value; **None** removes the space at that breakpoint.
5. Open **Border and background** only when the container needs its own.
6. Open **Theme settings · {Theme name}** for controls supplied by the active theme. The swatch icon and description identify these as theme-owned values for this container only.
7. Use **Reset theme settings** to clear only this container's values for the active theme. Confirm the action, then save the container normally. Core settings and values saved for other themes are left in place.
8. Open **Advanced** for column position, responsive visibility, tag, HTML class and column overrides.
9. Select **Save Layout**.

![Recognise and reset the active theme's container-local settings.](screenshots/layout-builder-edit-container-theme-settings.png)

### How to hide a container from visitors

1. Open the layout editor and select the container.
2. Choose **Hide this area** in the three-dot menu of the panel beside the canvas, or use the same button in the container's bar in the rows view. In a narrow container, or on a touch screen, it is in the **Actions** menu, shown as three dots.
3. Select **Save Layout**. Visitors no longer see the container or its widgets. It stays in the editor, dimmed and marked **Hidden**, with its widgets and settings kept. If it was the only visible place that showed the page's own text, that text also leaves site search, `llms.txt`, Markdown copies and the headless API. The page's title and any description you typed stay.
4. To bring it back, choose **Show this area** and save again. Undo also reverses either change before you save.
5. A container kept in step with a linked preset cannot be hidden. Use **Detach preset** first.

The same applies when the widget that shows the page's text is switched off, expires, is scheduled for later, is deleted or has its key changed while another widget is shown: the text leaves the page and those copies together. The same is true when that widget is changed to show something else, or when a layout never had one: the copies hold the text only while visitors can read it on the page. Saving such a change tells you. When nothing else is left to show, the page shows its own text again, and so do the copies. Dates need the site's scheduler for stored pages and copies: without it they can keep the old text for up to an hour.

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

### How to change a section that published pages show

A section is stored once, so a change to it shows on every page that has it.

1. Open the section. If you may publish those pages, change it and select **Save and publish**.
2. If you may not, the screen says so. Change it and select **Save as draft**, then send the draft for review.
3. On a site without drafts, make a copy with the Replicate button at the top, and use the copy on your own page.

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
