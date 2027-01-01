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

### How to change what is on a page

1. Open the page in the admin and select the **Layout** tab. It lists what is on the page from top to bottom, each item with its first words, and shows the page below. On a phone, select **See the page** to show it.
2. Select an item, in the list or on the page, and change it in the panel that opens. The item with the page's own text takes you to its fields in this form.
3. To move an item, hide it or add one below it, use the menu with the three dots beside it. **Add to this page** adds one at the end.
4. Select **Publish** at the top. The text and the layout go live together.

With the right to edit content you change words, pictures and links. Moving, adding and removing sections, and how they look, take the right to edit layouts.

### How to open the full-screen visual editor

1. In the **Layout** tab of the page, select **Full screen**. **Back to the page** or Escape returns to the form, with everything you did.
2. To keep the page's form open beside it, select **Open in a new tab** instead. The rest of these steps are about that tab.
3. The layout opens across the whole window, without the admin menu. Change it, then select **Save** at the top. It saves the layout and everything you typed in the panel. On a live page visitors see it at once. If other pages change too, you are asked first.
4. The arrow beside **Save** has **Save as draft**, **Schedule** and **Unpublish**. With a draft, a line at the top says "You have changes that are not live", and the button is **Publish**. A page that is not live yet has **Publish** too. **Save draft** is behind the arrow then.
5. Everything else is in the same menu, under the line: **Structure**, **Show as rows**, **Theme**, **Pages** and **View page**. Press `/` to open the structure and search it. **Show as rows** changes only the editor: each widget is a short row there, not the way it looks on the page.
6. If the layout is used by other pages too, the bar says so under the page's name. The menu behind the arrow then has **Use on this page only**.
7. Select **Page details** to open the page's fields: its name, address, dates and search settings. If you have unsaved layout changes, you are asked before leaving.

### Where a page opens

A click on a page opens its details: in the Pages list, the search, the dashboard and with "Edit this page" on the site. The visual editor stands there, in the **Layout** tab. To go straight to it, select **Visual editor** beside **Edit** in the row of the page.

**Page details** in the visual editor opens the page's form. On the form of a page built from sections, **Hero text** and **Content** wait closed under **Page text** while they are empty.

### How to add a widget to a page

1. Open the page in the admin and select its **Layout** tab.
2. Select **Add to this page**, or **Add below** in the menu of the item it should follow.
3. Choose what to add and fill it in.
4. Select **Publish** at the top.

![Edit a layout and its widget containers.](screenshots/layout-builder-editor-main-sidebar.png)

### How to edit a widget's text, image, or colour

1. Click the widget on the page. A small widget opens in the panel beside the page, with the words you clicked ready to type in. A widget with a list or many fields opens full screen, with all its fields.
2. Change what you want and select **Save changes** in the full screen, or **Save** at the top for the panel. **Cancel** and Escape ask before anything you typed is lost.
3. To see every field of a widget in the panel, select **Edit full screen**. What you typed comes along. The arrow beside the widget's name opens the widget in a new tab.
4. In the panel, for a picture or a button, open its group. Each group says what it holds now. Colours, spacing and other options are in the full screen. The panel says how many of them were changed. The same button saves everything you changed.
5. The panel says when the text or the widget is also used in other places. To change only this widget's settings, open the three-dot menu and choose **Change only this one** first. The text of a section or another item in it stays shared with the other places.

### How to see how a widget works

Each widget has a badge in the **Add a widget** window, in the panel and in the full screen:

- **You write it**: type its words and add its pictures or rows in the widget.
- **You choose what it shows**: pick the pages, the menu, the form or the sections.
- **Fills itself**: there is nothing to add. It finds its items by itself.
- **Shows the page’s own text**: click the text on the page, or choose **Edit text**. The page’s title, summary, text and description open over the page. **Save changes** keeps them in the draft, and **Publish** puts them live.

### How to choose where a kind of widget opens

1. Go to **Blueprints** and open the widget's type.
2. On the **Admin** tab, set **Opens in** to **Side panel** or **Full screen**. **Automatic** picks full screen for a widget with a list or more than five fields.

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

1. Open the section. If you may publish those pages, change it and select **Save and Publish**.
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
