=== Image Search and Replace ===
Requires at least: 6.0
Requires PHP: 7.4
Stable tag: 1.6.18
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Search Media Library images and replace files, optionally renaming them and updating site references.

== Description ==

An English admin interface under Tools > Image Replace, directly below Missing Media 404 when that plugin is active.

* The initial page, reset and blank keyword-task searches do not query or load Media Library images. Enter a keyword to display task results.
* In Use existing media, choose an image through the native WordPress Media Library window, with its filename/title search and browsing controls. Review and confirm the replacement after selecting. Media Library permission is required.
* Search filenames, titles, alt text, descriptions or an image URL, including URL-encoded paths.
* Preview results, download originals, copy URLs and filter by replacement status.
* Each Search saves a keyword tab. Search again manually, retain renamed images by attachment ID, and keep replacement history and manual checks until Remove saved search is selected.
* Switch groups in the Tracking projects tab bar. The heading sits above the panel; tabs form its top boundary, with the first tab flush left. Project actions, status filters, image results and history stay together below. Each tab shows image and progress counts. Scroll the tab bar horizontally on smaller screens; only the selected group's image results are loaded.
* View usage expands below the entire row with page links, reference locations and scan time. Scan published, draft, pending, scheduled and private content you can access, image IDs and explicit Elementor/reusable-block/Shortcode for HTML Page embeds in resumable batches. Media Library linked content is shown separately as an association, not a verified reference. Template sources and publication status are labeled; historical references remain saved.
* Update opens a full-width panel with separate Upload new image and Use existing media tabs. Switching tabs resets the deletion choice and review; their inputs, previews and submissions are independent.
* Use existing media reuses an existing attachment without uploading or changing its files. Review supported URL and typed media-ID updates, then confirm. Optional permanent original deletion is unchecked by default. Checked deletion reviews the complete connected family of shared originals and variants, listing every affected attachment ID. All supported references commit together; registered files are removed only after every reviewed source record is gone and exact ownership checks pass. Cleanup failures retain a receipt and offer Retry original cleanup.
* In Upload new image, Choose a file, select a mode, review the preview and upload; settings and previews sit side by side on wide screens and stack on small screens.
* Accept JPEG, PNG and static WebP files up to 25 MiB and 24 megapixels. Lower server upload limits still apply.
* Replace file only (default): keep the original filename, URL, format, media title and attachment ID.
* Replace file, name and references: enter a name without an extension, or leave it blank to use the uploaded name. The extension and format come from the uploaded file. Update the media title and supported site references. Add a number if the name is taken. Keep the attachment ID, alt text and description.
* Both upload modes keep the uploaded full image dimensions and content by default. Smaller variants fit proportionally without cropping or upscaling. Select Crop to the original dimensions only when you want the previous centered crop/scale behavior. Page layout and image display settings stay unchanged.
* Replace registered thumbnails, unscaled originals and edit backups; recreate missing registered thumbnails.
* Check administrator capabilities, attachment permissions, nonce, actual MIME type, paths and stale fingerprints. Restore files and data after ordinary caught failures.

== Upgrade from the previous folder name ==

For versions up to 1.5.2 installed in image-search-and-change, deactivate that previous installation first. Install this ZIP and activate Image Search and Replace from image-search-and-replace. Saved searches, replacement history and media remain in place. Keep the previous copy inactive; do not activate both copies together.

== Installation ==

1. In WordPress, open Plugins > Add New > Upload Plugin and select the ZIP.
2. Activate Image Search and Replace.
3. Open Tools > Image Replace. Enter Pngtree, another keyword or an image URL, then select Search.
4. Download the original if you need a permanent copy. Select Update, choose the replacement image and select a mode. In rename mode, enter only the new name; the extension is taken automatically from the uploaded file. Leave the name blank to use the uploaded name.
5. Review the preview and select Upload and replace. The saved keyword tab retains the image and its original filename, even after renaming. Replacement progress updates in every saved search containing that image.
6. Select Scan usage in the project toolbar to scan the whole tab, or Rescan usage after a completed or stopped scan. Select View usage, open the page links and inspect the result. Rescan usage to refresh references, then select Mark checked after your review. A later replacement clears earlier checks.
7. Use Search again to discover new matches. Closing the browser pauses further batches; Resume continues saved work. Remove saved search clears only that tab and its tracking history, never images, pages or other tabs.
8. If the old image still appears, clear site, CDN and browser caches. Regenerate separate image copies created by optimization plugins.

== Boundaries ==

Search covers image attachments in the current site Media Library. It does not scan unregistered disk files, other sites or external libraries, or recognize watermarks.

Image usage reads stored content, excerpts and post metadata; it does not render pages or execute shortcodes. It follows explicit embedded template IDs, not dynamic display conditions or query rules. External CSS/JavaScript, custom tables, theme-generated references and CDN output may need manual checking. No matches does not prove that an image is unused. Scan limits and unreadable records are reported. References no longer found are retained as history, with uncertainty when a scan is incomplete or limited.

Saved searches use four per-site InnoDB tables and are shared by administrators of that site. Only authenticated administrators can access or update them through nonce-protected requests. Records have no automatic expiry. Manual checks record an image fingerprint; external file changes can make a saved check stale, shown when that image row is loaded. Project-level Scan usage scans run only when an administrator starts or resumes them with the scan page open. All currently saved images are included, regardless of filters or pagination; newly added images join the next scan. Documents are read once per group of up to 50 images. Switching browser tabs or windows, or minimizing the browser, keeps scans running while the scan page remains open. Closing the page/browser, reloading or navigating away stops new batches; an in-flight batch may finish and save its results. Reopening never resumes automatically. Pause scan and Stop scan immediately hide the progress bar. Resume scan continues saved progress. No background worker, WordPress Cron schedule or automatic periodic rescan runs. Older scan scopes retain their saved results; select Rescan usage to include unpublished content. Individual image scans also continue while the page is hidden and stop when it is closed or unloaded. Browser suspension or computer sleep can delay execution.

File-only replacement retains the original filename, which may still contain Pngtree. Use the replacement-status filter to track completed images. Rename mode updates references for the complete registered image family, then removes all old originals and thumbnails. Attachments sharing an original or variant are reviewed and updated together; unresolved ownership stops the operation. No redirects are created.

Reference updates cover current-site post content/excerpts, postmeta, options, termmeta, commentmeta, comments and term descriptions; single-site installations also include usermeta. Full, root-relative, URL-encoded, JSON and PHP-serialized references are supported without executing serialized objects.

Elementor image references are included; its file-cache clearing API is called when Elementor is active. Recorded local QuickWebP derivatives are included in image usage and replacement. Their replacement files remain registered as WordPress image sizes after obsolete optimizer records are removed. Third-party custom tables, HTML/CSS files on disk, external sites, CDN copies and files without a supported ownership record require separate verification.

Rename mode requires InnoDB. Up to 50 editable attachments connected by exact registered original or thumbnail paths (at most 80 unique files) can be renamed together after reviewing their IDs. Each ID, alt text, caption and description is retained. All members are rechecked and updated in one transaction. Changed membership, ambiguous metadata or conflicting file specifications stop the operation. Registered sources aliases and owners of shared original/thumbnail files are updated with the complete family; all old family files are removed after reference updates succeed. Updates do not cross Multisite blogs or change shared Multisite usermeta. Rename operations exceeding 10,000 changed fields or 32 MiB of old/new reference data stop without changing images; existing-media operations support up to 128 MiB of complete old/new values within a 64 MiB candidate scan. Existing-media plans and recovery journals are processed in compact rows, require PHP zlib, and are fully verified before writes. No supported fields are skipped to fit a limit.

The uploads directory must be local, readable and writable, with a working WordPress image editor. Offloaded attachments, GIF/SVG/AVIF and animated PNG/WebP uploads are unsupported.

Cropping is unchecked by default. Only when selected are different aspect ratios center-cropped and smaller images upscaled to the old dimensions. Converting transparency to JPEG loses transparency. Review the preview and cropping choice first.

There is no permanent undo button. Temporary backups support recovery from ordinary caught errors and are removed after success. Abrupt process termination or storage failure may require administrator recovery.

Deactivation pauses project scans and removes their scheduled events; resume explicitly after activation. Deactivating or removing the plugin does not delete attachments, saved search tables or replacement metadata. Use Remove saved search before uninstalling if you want to delete its stored tracking records.

Plugin-owned text is English. Existing media names/content and the surrounding WordPress, browser and operating-system interfaces retain their own language.

No telemetry, external service or frontend assets. This ZIP is for manual installation; no WordPress.org approval is claimed.

== Changelog ==

= 1.6.18 =
* Complete larger existing-media replacements with compact plan rows, streaming review hashes and lossless framed recovery journals; retain full references, rollback and pre-delete verification.
* Verify complete recovery storage during review and distinguish actual changed-field and byte limits.

= 1.6.17 =
* Keep reference review efficient across Unicode, JSON-escaped and URL-encoded filenames without changing exact matching, reference coverage or deletion checks.

= 1.6.16 =
* Compress original recovery bytes before base64 encoding so large real-content replacements retain every field within the existing storage limits. Preserve older receipt formats.

= 1.6.15 =
* Reduce repeated full-field filename scans for registered variants while preserving the exact reference candidates and all review limits.

= 1.6.14 =
* Accept validated registered sources aliases during deletion review. Review every attachment sharing original files, replace all their supported IDs and URLs together, then delete the complete group. Keep shared files until every source record is removed and support partial cleanup retries.

= 1.6.12 =
* Fix existing-media reviews blocked by unrelated checksum/hash fragments. Preserve exact ID and URL coverage, report specific safety limits, and support up to 32 MiB of reference updates with compact, bounded recovery receipts.
* Preserve replacement upload dimensions and full image content by default. Add an unchecked Crop to the original dimensions checkbox; update image metadata and previews without changing page layout or display settings.


= 1.6.11 =
* Replace the inline existing-image search with the native WordPress Media Library selection window. Keep image previews, separate upload settings and reviewed replacement; remove the custom picker search endpoint.

= 1.6.10 =
* Let Search library browse existing images with an empty search field. Keep keyword/URL filtering and pagination, and show loading, empty-result and error feedback beside the search controls.

= 1.6.9 =
* Use red with white text for Scan usage, and white with a red border and red text for every Rescan usage action. Preserve matching hover, focus and disabled states.

= 1.6.8 =
* Continue project and individual scans when switching browser tabs/windows or minimizing. Keep manual pause/stop and saved-progress recovery after closing the scan page.
* Remove visibility-triggered pauses and the timer between serial project batches. Update scanning guidance to explain the open-tab requirement.

= 1.6.7 =
* Include recorded QuickWebP derivatives in usage, shared-family ownership, replacement and cleanup. Register replacement derivatives as ordinary WordPress image sizes and retire obsolete optimizer records, with complete rollback.

= 1.6.6 =
* Replace the complete registered image family, including original-image owners and their thumbnails, update every supported usage, and remove all old family files. Roll back the whole family when any update or cleanup fails.

= 1.6.5 =
* Make the project Scan usage / Rescan usage button blue as a primary action.

= 1.6.4 =
Review and rename compatible attachments sharing one original together, retaining all IDs and recovering the whole group on failure. Update registered WebP source aliases and every affected tracking item.

= 1.6.3 =
Center current and replacement images in equal-size comparison frames. Show the full uploaded image without preview cropping, both pixel dimensions and aspect ratios, and an explicit same-ratio or wider/taller notice with the actual replacement cropping behavior.

= 1.6.2 =
Make scan state unmistakable with prominent running/paused headings, colored panels, orange Pause scan and green Resume scan actions. Show pausing feedback immediately while the current batch finishes, for both project and individual image scans.

= 1.6.1 =
Make Pause scan and Resume scan prominent primary actions with larger targets and decorative pause/play icons in project and individual image scans.

= 1.6.0 =
Complete the rename: image-search-and-replace ZIP, installation directory, main file, Text Domain and admin page URL. Retain saved data and block activation while the previous installation is active.

= 1.5.2 =
Fix URL matching failures for long filenames with many image sizes or historical URLs. Match aliases in small groups while preserving exact boundaries and single-pass replacement semantics. Report specific PCRE failure reasons. Existing paused scans can be resumed after updating.

= 1.5.1 =
Rename the plugin and page to Image Search and Replace and the Tools menu to Image Replace. Keep the existing install identity and saved data.

= 1.5.0 =
* Separate upload and existing-media workflows, responsive previews and isolated review state.
* Reuse one target image for multiple sources; update recognized WordPress and Elementor IDs and URLs together.
* Optional original media deletion, exact thumbnail/companion cleanup, verified retry and retained tracking history.


= 1.4.1 =

Fix false warnings for empty Elementor metadata and read WordPress serialized arrays/JSON strings safely. Align JSON decoding depth with Elementor while retaining scan budgets. Report specific parse/type errors without exposing source data. Select Rescan usage after updating to refresh saved warnings.

= 1.4.0 =

Scan stored documents once for each group of images, with combined metadata reads and immediate document progress. Run only while the page is visible; stop new batches on pause, stop, navigation or hiding the page. Hide inactive progress bars and require explicit resume. Retire earlier background schedules while retaining saved results.

= 1.3.1 =
Clarify image-usage controls: Scan usage for a project, View usage for each image, and Rescan usage to scan again. Rename usage panel headings to Image usage.


= 1.3.0 =
Add a background Used on pages queue for each Tracking project, with durable progress, pause/resume/stop, shared per-image results, bounded batches and lifecycle cleanup. Upgrade tracking tables in place without losing saved records.

= 1.2.3 =
Move the Tracking projects heading above the panel and place tabs directly on its top boundary, with no left inset before the first tab on desktop or mobile.

= 1.2.2 =
Unify project tabs, tracking controls, filters, images and history in one panel. Give Update a primary button, separate review actions from download/copy links, and show original filenames beside renamed images.

= 1.2.1 =
Display saved Tracking projects as a connected tab bar above the active panel, with image counts, progress, keyboard-accessible links and horizontal scrolling on small screens.

= 1.2.0 =
Add persistent keyword tabs, manual re-search, replacement history and manual checks. Add a full-row Used on pages panel with bounded resumable stored-reference discovery, source labels and historical results. Keep renamed images in their original saved search and synchronize replacement progress across tabs. Remove deletes only the selected task's tracking records.

= 1.1.7 =
Rename images without typing an extension. Automatically use the uploaded file's extension, show it beside the name instructions and include it in the confirmation. An optional typed image extension is replaced by the uploaded extension. Accept equivalent URL encodings when renaming to a Unicode name while still rejecting conflicting targets.

= 1.1.6 =
Open Update below the entire image row with a responsive settings/preview layout, keyboard-accessible toggle and cancel focus restoration.

= 1.1.5 =
Shorten the Tools menu label to Image Change so it fits on one line.

= 1.1.4 =
Convert all plugin-owned UI, notices, errors, dialogs, accessibility labels and documentation to English. Use an English file picker label even when browser controls are localized. Keep existing behavior and stored media content.

= 1.1.2 =
Skip media queries and image rendering until a nonempty search term is provided; reset returns to the idle search form.

= 1.1.1 =
Move the admin page to Tools directly after Missing Media 404; update navigation and asset loading.

= 1.1.0 =
Add file-only and rename-with-reference-update modes, editable unique filename, safe serialized/JSON URL updates, transactional rollback and Elementor cache integration.

= 1.0.1 =
Normalize JPEG EXIF orientation before cropping to match browser preview.

= 1.0.0 =
Initial image search, preview, replacement, status filtering and rollback workflow.
