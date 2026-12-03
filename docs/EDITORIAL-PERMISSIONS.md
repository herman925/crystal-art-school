# Cross-author editing for Crystal

Items 74 and 44 cover the exact `cas_owner` login with the sole WordPress role `cas_content` and the existing `manage_cas_content` entitlement. The Content Hub **Manage Posts** link opens the standard WordPress Posts list. Crystal can select another author's draft or published article there, edit and publish it, or move it to Trash and restore it. WordPress normally restores a post as a draft.

| Surface | Editing path and limits | Isolated acceptance |
| --- | --- | --- |
| Blog | Native Posts list, Quick Edit, bulk actions and block editor. The existing owner-only Elementor Blog entry and its save allowlist also apply. The site's Featured picker still requires an eligible published article. | Demo Student and administrator fixtures. Hub to list, create, save, publish, reopen, single and bulk Trash and Restore, bulk publish, Elementor AJAX save and reopen, and feature selection. |
| Pages | Standalone WordPress pages use the native Pages list and editor. Fixed site pages continue through their Hub forms. WordPress front, posts and privacy pages, Tutor-assigned routes, fixed site slugs, application shortcodes, custom templates and Elementor documents stay outside the raw Page editor. | Published a foreign plain Page and reopened it in the block editor. Verified Trash and Restore and denial for a shortcode wrapper. Opened Home, About, Blog, Free Videos and Site-Wide Edit. Saved and reopened the Blog introduction. |
| Gallery, Showcase, About photographs, certificates, FAQ, testimonials and course overview questions | Ordinary records use their existing editors. The About strip, certificate pin and Home artwork picker retain their per-record, set and eligibility checks. | Native draft and published fixtures for every record type. Verified edit, publish, saved values, original author, Trash and Restore. |
| Free Videos and Shorts | The film record owns its section, cover and video URL. Shorts are a section of the same post type. Public Media Library selections can be reused without taking ownership of the attachment. | Native film edit and publish, Shorts URL and section readback, Trash and Restore. |
| Tutor courses and lessons | Native Course Builder, curriculum handlers and course-scoped media contexts. The owner may edit another author's course and its lessons without acquiring an instructor link. Pricing still requires the existing checks and a confirmed initial price for publication. | Native builder details, course publish and reopen, native lesson save, author preservation, per-object permissions, course and lesson Trash and Restore, and restricted course sorting regression. |
| Private materials and commerce | An editorial save preserves another author's private file assignments. The existing author, administrator and enrolled-student download checks continue to decide access. An order item or enrollment blocks course removal. | Real private PDF, enrolled student, unentitled owner, other restricted staff and anonymous permission checks. Restoring the lesson retained the cover and exercise-file reference. |

## Boundaries to review before release

- The owner has no global edit-others or Page administration capability. WordPress asks the registered post type for its list and bulk capabilities and checks the object for each write. The role definition and version are unchanged. Other users resolve the scoped capability names to their original WordPress or Tutor capabilities.
- Editor saves retain the author, selected WordPress template and core sticky setting. The existing Blog Featured and article content controls remain available. Elementor site kits, shared templates, plugins, themes, settings, user administration, refunds and enrollment records have separate authority.
- A course with enrollment or native order history stays out of the Trash. The restricted owner uses reversible removal for courses and lessons. Tutor's foreign-topic removal detaches all children and deletes metadata directly, so that operation requires the course administrator. Quizzes and assignments have no restricted content editor on this site.
- Tutor 4.1.3 checks instructor membership inside the native editorial AJAX handlers. The adapter only runs after validation of the owner, HTTP method, nonce and specific course or curriculum graph. Other Tutor requests keep their existing checks. A Tutor upgrade requires repeating this integration test. A legacy course missing its primary author's Tutor instructor link requires administrator reconciliation because Tutor interprets the missing link as an ownership transfer and rewrites its curriculum authors.
- The Bunny uploader checks the course, lesson ancestry and upload capability. Active upload jobs are private to their creator. The approved-film picker includes editable courses and keeps paid lesson films separate from public course highlights. The isolated fixture uses synthetic provider configuration. Live network upload and playback are outside this acceptance.

## Repeating the server check

Use a dedicated writable loopback site with a synthetic `cas_owner` on the restricted role, the child theme, uploader and licensed Tutor plugins active. Run the preflight in the [local runtime guide](../tests/local-runtime/README.md). The test needs a writable uploads directory and private file directory. It creates uniquely named users, posts and a private PDF, and keeps the fixtures for inspection.

```sh
python3 tests/local-runtime/preflight.py --baseline tests/local-runtime/duration-ca87a4b.json --container "$CAS_REVIEW_CONTAINER" --root /var/www/html
docker exec -i -u www-data -e CAS_RUNTIME_TESTS=1 "$CAS_REVIEW_CONTAINER" php < tests/local-runtime/cross-author-content.php
```

The acceptance site ran WordPress 7.1.5, Tutor Free and Pro 4.1.3 with all 12 deployed baseline hashes, and Elementor 4.3.5 with Pro 4.3.2. Browser acceptance used headed Google Chrome on the owner's VNC desktop after the Crystal Website preflight. The two client screenshots were used only to identify the workflow. G004 remains open for release verification.
