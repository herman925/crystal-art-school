# Bunny Video Dashboard

**Bunny Video Dashboard** is a clear list of every film in your Bunny Stream library. It shows
where each film is used on your website, and lets you **upload**, **preview**, **assign**,
**move**, **replace** or **unlink** films without opening Course Builder.

This screen does not delete or rename films manually. The daily automatic cleanup is the only
thing that removes an unused film from Bunny.

## Open the dashboard

<figure class="guide-screenshot" aria-labelledby="bunny-link-visual">
  <figcaption id="bunny-link-visual">Content Hub: the Courses card and its View Bunny Video Dashboard link</figcaption>
  <div class="guide-screenshot-images">
    <a href="/guide-screenshots/bunny-dashboard-link.png" target="_blank" rel="noopener" style="--screenshot-width:393px" aria-label="Open full-size screenshot: Content Hub: the Courses card with the View Bunny Video Dashboard link (new tab)"><img src="/guide-screenshots/bunny-dashboard-link.png" width="393" height="433" alt="Content Hub: the Courses card with the View Bunny Video Dashboard link" loading="lazy"></a>
  </div>
  <p>On <strong>Content Hub</strong>, open the <strong>Courses</strong> card and choose <strong>View Bunny Video Dashboard</strong>. The same screen is also in the left menu as <strong>Bunny Videos</strong>. Select a screenshot to open it full size.</p>
</figure>

1. Sign in to your website editor and open **Content Hub**.
2. Find the **Courses** card.
3. Choose **View Bunny Video Dashboard**. The link opens in the same tab.

The dashboard is available to the content-editing account. If the link is missing, ask the site administrator to check access. Do not use another person's login.

## What the dashboard shows

<figure class="guide-screenshot" aria-labelledby="bunny-overview-visual">
  <figcaption id="bunny-overview-visual">Bunny Video Dashboard: summary cards, filters, search, Columns and the eight-column table</figcaption>
  <div class="guide-screenshot-images">
    <a href="/guide-screenshots/bunny-dashboard-overview.png" target="_blank" rel="noopener" style="--screenshot-width:1440px" aria-label="Open full-size screenshot: Bunny Video Dashboard: KPI cards, filters, search, Columns and the eight-column video table (new tab)"><img src="/guide-screenshots/bunny-dashboard-overview.png" width="1440" height="1100" alt="Bunny Video Dashboard: KPI cards, filters, search, Columns and the eight-column video table" loading="lazy"></a>
  </div>
  <p>The real dashboard for the library at the time of this screenshot. Your film titles and counts will differ. Select a screenshot to open it full size.</p>
</figure>

The top of the page has the title **Bunny Video Dashboard**, a **Back to Content Hub** link, a **+ Upload Video** button and a **Refresh List** button. Under the title, **Updated** shows when the list was last fetched, in both UK and Hong Kong time.

### Summary cards

Five stitched-leather cards summarise the whole library:

| Card | What it counts |
|---|---|
| **Total Bunny Videos** | Every film in the Bunny Stream library |
| **In Use** | Films linked to a course, lesson, public page or active upload, plus films protected by a Trash link |
| **Unassociated (7-Day Purge)** | Films not linked anywhere that are counting down to automatic removal |
| **Total Storage** | Combined storage used by the library |
| **Next Scheduled Sweep** | When the daily automatic cleanup is due, in UK and HK time |

The **In Use** number includes films used on public pages or Free Videos, even though those films show **Managed on page** in the Action column, and films still protected by a trashed course or lesson. The **Unassociated (7-Day Purge)** number counts every film that is not protected. If you re-assign one before its purge date, the card and countdown change straight away.

### Filter tabs, search and Columns

- **Filter tabs** sit above the table: **All**, **In Use**, **Unassociated** and **Processing / Failed**. Each tab shows its own count. **Processing / Failed** shows films that Bunny has not finished or could not finish.
- **Search** filters the table as you type. It looks at the video title, course title, lesson title, source label, role tag, placement, the Bunny Video ID and any Trash note. Clear the box to show the whole tab again.
- **Columns** opens a small menu of optional columns. Choose what you want to see; your choice is remembered in this browser.
- **Refresh List** asks Bunny and WordPress for the latest status and associations. It also gives you a fresh signed preview link (see [Preview a film in Spotlight](#preview-a-film-in-spotlight)).

<figure class="guide-screenshot" aria-labelledby="bunny-columns-visual">
  <figcaption id="bunny-columns-visual">The Columns menu of optional table columns</figcaption>
  <div class="guide-screenshot-images">
    <a href="/guide-screenshots/bunny-dashboard-columns.png" target="_blank" rel="noopener" style="--screenshot-width:456px" aria-label="Open full-size screenshot: Bunny Video Dashboard: the Columns menu of optional table columns (new tab)"><img src="/guide-screenshots/bunny-dashboard-columns.png" width="456" height="322" alt="Bunny Video Dashboard: the Columns menu of optional table columns" loading="lazy"></a>
  </div>
  <p><strong>Status</strong> and <strong>Duration</strong> start ticked. Tick <strong>Storage Size</strong>, <strong>Resolution &amp; Encoding</strong>, <strong>Format / Extension</strong>, <strong>Bunny Video ID (GUID)</strong> or <strong>Views</strong> to add them. Select a screenshot to open it full size.</p>
</figure>

## The eight table columns

The main table always shows these eight columns, from left to right. Any optional columns you turn on in **Columns** appear before **Action**, so **Action** stays on the far right.

### Video

The film’s title and a play thumbnail box. On a **Ready** film, the thumbnail is a button: select it to open the [Spotlight preview](#preview-a-film-in-spotlight). A film that is not ready shows **Preview unavailable** instead of a play button.

### Associated Course

Where the film is used on your website:

- A course name, followed by a muted note when the course is not published, such as **Draft**, **Pending**, **Private**, **Scheduled** or **In Trash**.
- A single small role tag: **Lesson**, **Highlights** or an external tag such as **Free Video** or **Page Content**.
- When the film is not linked anywhere, the cell reads *Not linked* in italics.

### Associated Lesson

The lesson title for a **Lesson** film, followed by its muted status note when the lesson is not published, such as **Draft** or **In Trash**. A film used for **Course Highlights** shows a dash here because it is not inside a lesson.

If one film is used in more than one place, the lesson cell adds **(+1 more)** and similar notes. Changing it in the dashboard moves it to one destination, leaving the other slots empty; see [Moving a film](#move-a-film-to-another-lesson-or-course).

### Uploaded (UK & HK)

The date and time the film was uploaded to Bunny, shown once in **UK** time (GMT or BST) and once in **HK** time (HKT).

### Est. Purge (UK & HK)

For an unlinked film, a plain countdown such as **In 7 days** or **In 6 days**, followed by the exact date and time in UK and HK time. The date is 7 days after the film became unused. When the date is today or has already passed, the countdown reads **Due soon**.

A film that is still linked shows a dash. A film linked only to a trashed course or lesson shows **In Trash (protected)** and no countdown. See [The 7-day automatic purge](#the-7-day-automatic-purge).

### Status

A small coloured dot followed by plain text:

| Dot and text | Meaning |
|---|---|
| Green **Ready** | Bunny has finished processing the film and it can play and be assigned |
| Blue **Processing** (sometimes with a percentage) | Bunny is still preparing the film |
| Blue **Uploading** | The upload has not finished yet |
| Red **Failed** | Bunny could not process the film |

Only **Ready** films can be assigned, moved, replaced or unlinked here.

### Duration

The film’s running time, such as **2:46**, or **1:05:12** for a film over an hour.

### Action

What you can do with this film from the dashboard:

| Action | When it appears |
|---|---|
| **Assign** | A Ready film that is not linked anywhere |
| **Change** | A Ready film already linked to a lesson or Course Highlights |
| **Not ready** | The film is still uploading, processing or has failed |
| **Managed on page** | The film is embedded on a public page or Free Videos entry, so it must be changed on that page, not here |
| **In Trash** | The film is linked to a course or lesson in the WordPress Trash. Restore or empty Trash before changing it |
| **Upload active** | A Course Builder upload or unsaved choice is still in progress for this film |

## Preview a film in Spotlight

<figure class="guide-screenshot" aria-labelledby="bunny-spotlight-visual">
  <figcaption id="bunny-spotlight-visual">Spotlight preview: a Ready lesson film with its details</figcaption>
  <div class="guide-screenshot-images">
    <a href="/guide-screenshots/bunny-dashboard-spotlight.png" target="_blank" rel="noopener" style="--screenshot-width:972px" aria-label="Open full-size screenshot: Bunny Video Dashboard: Spotlight preview of a Ready lesson video with its details (new tab)"><img src="/guide-screenshots/bunny-dashboard-spotlight.png" width="972" height="827" alt="Bunny Video Dashboard: Spotlight preview of a Ready lesson video with its details" loading="lazy"></a>
  </div>
  <p>Select a Ready film’s thumbnail to open this dark preview window. The lower panel repeats the film’s course, placement, status, duration, storage, resolution, format and upload time. Select a screenshot to open it full size.</p>
</figure>

1. Select the thumbnail on any **Ready** row. The dark **Spotlight** preview window opens and starts loading the signed player.
2. Press play in the player to watch the film. The preview is for checking the right film; it does not change anything.
3. Close the window with the **×** button, the dark backdrop, or the **Escape** key. Closing the preview stops playback. The **Escape** key also closes the association dialog and the **Columns** menu without changing anything.

### Why previews expire

The preview uses a private signed link that expires after about one hour. If the dashboard has been open for more than 55 minutes, a notice appears at the top of the preview window:

> Preview links expire after 1 hour. This page has been open for over 55 minutes — click **Refresh List** for a fresh signed preview URL.

Choose **Refresh List** (or reload the dashboard), then select the thumbnail again. Do not copy or share the preview address; it is only for signed-in staff.

## Assign, move, replace or unlink a film

All four changes use the same dialog. Choose **Assign** on an unlinked film, or **Change** on a linked film. The dialog opens with the film’s title and current placement at the top, then asks **Where should this video be used?** with up to three choices:

- **Lesson video** — attach to a single course lesson (updates course total duration).
- **Course Highlights** — public preview video shown on the course page before enrollment.
- **Not linked (Disassociate)** — remove from its current course or lesson and start the 7-day auto-purge timer. This choice appears only for a film that is already linked.

Each course, lesson and Course Highlights slot holds **one** film. Assigning a film to an occupied slot replaces the film that was there. The dashboard always shows the warning before you save.

::: warning Always read the warning before saving
An amber warning box lists every slot that will be overwritten or left empty. Check the course and lesson names, then choose **Save** (or **Save changes**, **Save Highlights**, **Assign video** or **Unlink video**) once. **Cancel**, the **×** or **Escape** closes the dialog without changing anything.
:::

### Assign a film that is not linked

Use this when a Ready film shows **Assign** and *Not linked*. It is already counting down to automatic removal, so assign it before its **Est. Purge** date.

<figure class="guide-screenshot" aria-labelledby="bunny-assign-visual">
  <figcaption id="bunny-assign-visual">Assign video: choosing a lesson for an unlinked Ready film</figcaption>
  <div class="guide-screenshot-images">
    <a href="/guide-screenshots/bunny-dashboard-assign.png" target="_blank" rel="noopener" style="--screenshot-width:640px" aria-label="Open full-size screenshot: Bunny Video Dashboard: Assign video dialog for an unlinked Ready video (new tab)"><img src="/guide-screenshots/bunny-dashboard-assign.png" width="640" height="632" alt="Bunny Video Dashboard: Assign video dialog for an unlinked Ready video" loading="lazy"></a>
  </div>
  <p>The <strong>Assign video</strong> dialog starts with the first editable course. Choose the intended course and lesson, then select <strong>Assign video</strong>. Select a screenshot to open it full size.</p>
</figure>

1. Select **Assign** in the film’s **Action** column. The **Assign video** dialog opens in **Lesson video** mode.
2. Choose the **Course**. The **Lesson** list fills with that course’s lessons, grouped by topic. A lesson already holding a film shows **[has video: title]** after its name.
3. Choose the **Lesson**. If it is empty, no warning appears. If it already holds a different film, read the overwrite warning (see [Replace a film](#replace-a-film-on-a-lesson-or-course-highlights)).
4. Select **Assign video**. The dialog closes and a green notice confirms **Video assigned successfully.**, followed by **If Course Builder is open in another tab, refresh it to see the updated video.**
5. The film’s row updates straight away: the course, **Lesson** tag and lesson title appear, the **Est. Purge** column becomes a dash, and the action changes to **Change**.

### Move a film to another lesson or course

Use **Change** on a film that is already linked, choose **Lesson video**, then pick a different course or lesson.

<figure class="guide-screenshot" aria-labelledby="bunny-move-visual">
  <figcaption id="bunny-move-visual">Change association: moving a lesson film, with the overwrite and move warnings</figcaption>
  <div class="guide-screenshot-images">
    <a href="/guide-screenshots/bunny-dashboard-association-lesson.png" target="_blank" rel="noopener" style="--screenshot-width:640px" aria-label="Open full-size screenshot: Bunny Video Dashboard: Change association in Lesson video mode with overwrite and move warnings, preview only (new tab)"><img src="/guide-screenshots/bunny-dashboard-association-lesson.png" width="640" height="868" alt="Bunny Video Dashboard: Change association in Lesson video mode with overwrite and move warnings, preview only" loading="lazy"></a>
  </div>
  <p>This example was opened only to show the warning; it was cancelled and not saved. The warning names both the film that would be replaced and the slot that would be left empty. Select a screenshot to open it full size.</p>
</figure>

1. Select **Change** in the film’s **Action** column. The **Change association** dialog opens.
2. Keep **Lesson video** selected. Choose the new **Course** and **Lesson**.
3. Read the amber warning. It has two parts when both apply:
   - **Overwrite warning** — the new lesson already uses another film, named in the message. Saving will replace it and start its 7-day auto-purge timer if it is not used elsewhere.
   - **Move warning** — the film’s old lesson or Course Highlights slot will be left without a film.
4. Select **Save changes** once. The old slot is left empty. A film is never copied to two lesson slots from this dialog.
5. Check the green confirmation notice and the updated row.

If a film is used in more than one place, the dialog’s **Currently:** line lists every slot. Saving a move vacates all of them except the destination.

### Replace a film on a lesson or Course Highlights

A replacement is the same step as a move into an occupied slot. Choose the film you want to use and select the lesson or course whose current film should be replaced.

1. Open **Change** on the film you want to keep, or **Assign** if it is not linked yet.
2. Choose the destination that already holds the film to be replaced.
3. Read the **Overwrite warning**. It names the displaced film in quotation marks, for example: *currently uses “Intermediate Highlights”. Saving will replace it and start its 7-day auto-purge timer if unused elsewhere.*
4. Select **Save changes** (or **Save Highlights**, or **Assign video**) once.
5. The displaced film becomes unassociated. Its **Est. Purge** countdown starts from the moment of the save unless another slot or page still uses it.

If the old film is still used somewhere else, it stays **In Use** and no countdown starts. Nothing is deleted immediately.

### Assign a film as Course Highlights

**Course Highlights** is the public preview film shown on the course page before anyone enrolls. Because any visitor can watch it without enrolling, the dashboard asks for an explicit confirmation every time.

<figure class="guide-screenshot" aria-labelledby="bunny-highlights-visual">
  <figcaption id="bunny-highlights-visual">Change association in Course Highlights mode: the required public-playback consent box</figcaption>
  <div class="guide-screenshot-images">
    <a href="/guide-screenshots/bunny-dashboard-association-highlights.png" target="_blank" rel="noopener" style="--screenshot-width:640px" aria-label="Open full-size screenshot: Bunny Video Dashboard: Change association in Course Highlights mode with the required public-playback consent, preview only (new tab)"><img src="/guide-screenshots/bunny-dashboard-association-highlights.png" width="640" height="851" alt="Bunny Video Dashboard: Change association in Course Highlights mode with the required public-playback consent, preview only" loading="lazy"></a>
  </div>
  <p>This example was opened only to show the consent box and warning; it was cancelled and not saved. <strong>Save Highlights</strong> stays disabled until the box is ticked. Select a screenshot to open it full size.</p>
</figure>

1. Select **Change** on the film, or **Assign** if it is not linked.
2. Choose **Course Highlights**.
3. Choose the **Course**. Courses that already have a highlights film show **[has Highlights: title]** after their name.
4. Read the warning. If the course already has a highlights film, the **Overwrite warning** names it. If the film was used in a lesson, the **Move warning** says that lesson will be left without a video.
5. Tick **I confirm this video is approved for public Course Highlights playback (anyone visiting the course page can watch it without enrolling).**
6. Select **Save Highlights** once.

Only use a film prepared for public viewing. Paid lesson films should stay in their lessons unless the course owner has agreed that the film may be shown publicly. Saving a highlights film replaces any previous highlights film on that course, and the previous film’s 7-day timer starts if nothing else uses it.

### Unlink (disassociate) a film

Unlinking removes a film from its course or lesson slot without deleting it straight away.

<figure class="guide-screenshot" aria-labelledby="bunny-unlink-visual">
  <figcaption id="bunny-unlink-visual">Not linked (Disassociate): the unlink warning and 7-day grace note</figcaption>
  <div class="guide-screenshot-images">
    <a href="/guide-screenshots/bunny-dashboard-unlink.png" target="_blank" rel="noopener" style="--screenshot-width:640px" aria-label="Open full-size screenshot: Bunny Video Dashboard: Not linked (Disassociate) warning before unlinking, preview only (new tab)"><img src="/guide-screenshots/bunny-dashboard-unlink.png" width="640" height="778" alt="Bunny Video Dashboard: Not linked (Disassociate) warning before unlinking, preview only" loading="lazy"></a>
  </div>
  <p>This example was opened only to show the warning; it was cancelled and not saved. The slot is left empty and the 7-day timer starts. Select a screenshot to open it full size.</p>
</figure>

1. Select **Change** on a linked film.
2. Choose **Not linked (Disassociate)**.
3. Read the amber **Unlink warning**: the named course or lesson will be left without a video, and this film’s 7-day auto-purge timer will start.
4. Select **Unlink video** once.

The film becomes *Not linked*, shows an **Est. Purge** countdown of 7 days, and its action changes to **Assign**. You can assign it again at any time before the countdown ends, which cancels the timer immediately. If it is a lesson film, the course’s total duration is recalculated without it.

Unlinking does not delete the film immediately. If you are not sure whether you need it again, unlinking is safer than expecting an immediate deletion.

## The 7-day automatic purge

A film that is not linked anywhere on the website is kept for **7 days** and then removed from Bunny by the daily automatic cleanup.

- **When the countdown starts:** the moment the film stops being linked anywhere, whether that is a lesson or highlights save in Course Builder, a replacement here, or an unlink here.
- **Re-assigning cancels it immediately:** assign, move or replace the film into a lesson or Course Highlights before the countdown ends, and the **Est. Purge** column changes back to a dash.
- **In-use films are protected:** any film linked to an active course, lesson, draft, upload in progress, public page or Free Videos entry has no countdown.
- **WordPress Trash protects a film:** a film linked only to a course or lesson that is in the WordPress Trash stays protected. Its **Est. Purge** cell reads **In Trash (protected)** and its action reads **In Trash**. The countdown does not start while the trashed item is still in Trash. If the course or lesson is emptied from Trash, the link is gone and the film becomes unassociated; from that point it follows the normal 7-day rule.
- **Daily sweep:** the **Next Scheduled Sweep** card shows when the daily cleanup next runs. A film becomes eligible once its purge date has passed; the sweep removes eligible films in small batches and never removes a film that is still linked or protected.
- **No manual delete button:** the dashboard cannot delete, purge or rename a film on demand. If a film must be removed sooner, ask the site administrator.

## Things that happen automatically

### Course total duration

When you assign, move or unlink a **lesson** film, the affected course’s total duration is recalculated straight away. Both the course that gains the film and any course that loses it are updated. **Course Highlights** films do not count toward total course duration.

Check the running time on the course page or in **Lessons → Lesson video durations** if you want to confirm the new total. You do not need to type a total into the course description.

### Uploading from the dashboard or Course Builder

You can upload a new film directly from **Bunny Video Dashboard** using **+ Upload Video** in the top right:

- Choose or drop a video file, check the **Video title**, and choose whether to **Upload to library (Assign later)**, **Attach to a Lesson**, or **Attach as Course Highlights** (which asks for public-playback confirmation).
- Uploads queue sequentially in the **Activity** drawer at the bottom right of the screen, showing live progress, transfer speed, estimated time remaining, **Pause / Resume / Cancel**, and a collapsible upload log you can copy if needed.
- The same bottom-right **Activity** drawer also collects recent assign, move, replace, unlink and error updates. Use **Clear completed** or the **×** button on any finished card once you have reviewed it.

You can also continue uploading directly inside Course Builder:

- Lesson film: **Content Hub → Courses → Manage Courses → course → Lessons → lesson → Lesson video → Upload video**. See [Upload a lesson video](/lessons#upload-a-lesson-video).
- Course Highlights: **course → Course → Course Highlights Video**. See [Course Highlights Video](/courses#course-highlights-video-public-preview).

Never upload lesson films through WordPress **Media** or **Add Media**. A film inserted into a lesson’s **Content** will not upload to Bunny and students will see **VIDEO COMING SOON**.

### Refresh Course Builder if it is open

After saving an association here, the bottom-right **Activity** drawer reminds you to refresh Course Builder if it is open in another tab. Reload the course or lesson editor before you save anything there, so it does not write back an old film choice.

### Active editing and safety checks

The dashboard refuses a change with a clear message rather than overwriting someone else’s work. If you see one of these, follow the message and try again after the other person has finished:

| Message or situation | What it means | What to do |
|---|---|---|
| Another user is currently editing an affected course or lesson | Someone has that course or lesson open in Course Builder | Wait until they finish and close it, then try again |
| This video’s association changed since you loaded the page | The film was moved or unlinked elsewhere after you opened the dashboard | Choose **Refresh list**, reopen the dialog and check again |
| The destination slot changed since you loaded the page | The target lesson or course film changed in the meantime | Choose **Refresh list**, reopen the dialog and check again |
| This video has an active upload or unsaved edit in Course Builder | A Course Builder upload or unsaved film choice is still in progress | Finish or cancel it in Course Builder first |
| This video is embedded on a public page or Free Videos entry and cannot be moved or unlinked here | The film is used outside courses | Change it on that page or entry instead |
| This video is linked to a trashed course or lesson. Restore or empty Trash before changing it | The film is protected by a Trash link | Restore the course or lesson, or ask the site administrator about emptying Trash |
| Only Ready videos can be assigned or moved | The film is still uploading, processing or has failed | Wait for **Ready**; for a failed film, ask the site administrator |
| Another video update or scheduled cleanup is running | The daily cleanup or another change is using the list | Wait a moment and try again |
| Your session expired or changed. Reload this page to continue. | Your WordPress sign-in has expired | Use **Reload page** (or sign in again), then reopen the dashboard |
| Could not reach the server / Network error while refreshing | The connection dropped | Check your connection, then try **Refresh list** or **Refresh List** |
| This video is already linked to that destination | You chose the slot where the film already is | Close the dialog; nothing needs saving |
| This video is already unlinked | The film has no course or lesson link to remove | Close the dialog; nothing needs saving |
| The selected destination no longer exists / This lesson does not belong to an active course | The course or lesson changed or was removed | Choose **Refresh list**, reopen the dialog and check the course and lesson |
| This destination has duplicate video records / an unsupported video record | The course or lesson holds an unusual saved film record | Do not retry; send the site administrator the exact message |

If a message says an administrator check is needed, or the result is unclear, do not try a different action to work around it. Send the site administrator the film title, the course or lesson, what you tried, the approximate time and the exact message. See [If something is not working](/help).

The dialog’s error box also offers **Refresh list** and **Reload page** buttons where they apply. Use them, then reopen the dialog and check the current state before trying again.

## Quick checklist

- **Before saving:** read the amber warning and check the named course, lesson and film.
- **After saving:** check the bottom-right **Activity** drawer, the updated row, and the course or lesson page.
- **Before leaving a film unlinked:** confirm its **Est. Purge** date is not today and that you do not still need it.
- **For a public Course Highlights film:** tick the consent box only when the film is approved for public viewing.
- **For a new film:** use **+ Upload Video** right here (or upload inside Course Builder), keep the tab open until Bunny confirms receipt, and check the **Activity** drawer for completion.

[Course content and photographs](/courses) · [Lessons, notes and reference photos](/lessons) · [Pictures and files](/pictures-and-files)
