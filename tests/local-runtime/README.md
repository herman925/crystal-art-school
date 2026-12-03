# cas-local: synthetic WordPress runtime (local only)

Loopback only. Mail never leaves the stack: `wp_mail()` goes to the compose-internal Mailpit, and `sendmail_path` is `/bin/false`.

| Item | Value |
|---|---|
| WordPress | http://127.0.0.1:18089/ |
| Mailpit UI and API | http://127.0.0.1:18026/ |
| Database | `db` service, no published port |

Start (from any directory):

    docker compose --env-file ~/cas-local-runtime/cas-local.env -p cas-local -f tests/local-runtime/docker-compose.yml up -d

The env file holds the local database passwords. Keep it mode 600, outside the repo, never committed. Volumes `cas-local_dbdata` and `cas-local_wpdata` are kept across restarts. Do not run `docker volume prune` or `docker system prune` on this machine.

Theme: this checkout's theme by default. To test another revision, set `CAS_CHILD_THEME_SRC` to that theme folder, and set it on every compose command in the same shell.

## Course Builder duration regression

Run the same fast check as the Course Builder GitHub Actions job from the repository root. It requires Bash, PHP 8, Python 3 and Node on Linux.

    tests/local-runtime/check-course-builder

The deterministic fixture exercises the registered Step 2 renderer and visibility controls, a draft lesson, published Length, keyed metadata, serialized bulk rows, and the add/update filters receiving a stale 888-hour value. It includes a runtime-preflight mismatch and the existing sort compatibility contract. Pull requests and pushes to main run this command without a WordPress database or Tutor installation.

**Optional licensed integration.** With the dedicated item 61 fixture running, this command also checks its installed release and theme files, then executes the real restricted Step 2 callback, native Tutor course metadata update, REST representation, model, populated cart template and catalogue facet. It opens a read-only database session before plugins load. The two seeded courses must have a historical row of 9h 13m 19s and belong to the restricted fixture owner. The retained shopper's cart contains both courses.

    CAS_REVIEW_CONTAINER=cas-duration-wp tests/local-runtime/check-course-builder integration

| Seeded course slug | Step 2 subtotals | Grand total | Published seconds | Basket | Length |
| --- | --- | --- | ---: | --- | --- |
| watercolour-foundations | 31:03, 0:58 (draft), 0:00 | 0:32:01 | 1863 | 31m | short |
| untimed-studio-course | 0:00, 0:00 | 0:00:00 | 0 | no duration row | empty |

On the retained machine, use `docker unpause cas-duration-db cas-duration-wp` if both were paused, then restore that state with `docker pause cas-duration-wp cas-duration-db` after testing. This PHP integration runs inside the container without a browser, relay or REST credentials. Browser mounting and HTTP authentication were covered by the release acceptance. A fresh compose install lacks the seeded courses, licensed plugins and populated basket.

## Check the installed Tutor release

From the repo root, select the expected baseline explicitly. The duration release used WordPress 7.1.5, Tutor Free and Pro 4.1.3, and the patched native-order-ID files. The compose image tag alone cannot establish what is installed in a retained volume.

    python3 tests/local-runtime/preflight.py --baseline tests/local-runtime/duration-ca87a4b.json --root /path/to/wordpress

For a running local container, use `--container NAME --root /var/www/html`. The probe reads core and plugin version headers and computes SHA-256 over installed files. It needs Python 3, head and sha256sum. It does not load WordPress. The baseline records the builder, lesson, basket, REST and Pro visibility files from the December 2 release inspection. All four order patch digests come from the matching version in `tools/vendor-patches`. A mismatch prints expected and observed values and returns nonzero. Restore or select a matching **isolated** runtime before exercising the native saver.

On a dedicated writable synthetic sort fixture with its loopback HTTP relay running, the existing restricted sorting regression can enforce the baseline before login or fixture reset. Its two checks exercise a real draft move on both native entry points and verify ordinary published queries stay scoped.

    CAS_RUNTIME_TESTS=1 CAS_REVIEW_CONTAINER=cas-duration-wp \
      CAS_SORT_BASELINE=tests/local-runtime/duration-ca87a4b.json \
      CAS_SORT_FIXTURE_JSON=/path/to/private/sort.json \
      python3 tests/test_builder_sort_runtime.py \
      BuilderSortRuntime.test_real_last_draft_move_allows_an_explicit_empty_source_topic_on_both_entrypoints \
      BuilderSortRuntime.test_no_draft_widening_for_unscoped_published_ids_query

### Cross-author release transition

Use the dedicated, production-matched loopback fixture with the synthetic actors `cas_owner`, `demo_student` and `other_staff`. Run `CAS_RUNTIME_TESTS=1 python3 tests/local-runtime/cross-author-transition.py --container "$CAS_REVIEW_CONTAINER"`. The runner copies the child theme and uploader to a temporary directory in the named container. It keeps synthetic records in the disposable database and removes its code copies and private opcode caches when it finishes.

The matrix boots WordPress at each installation and conditional rollback prefix, then with each file as the only old or new copy. Two fresh PHP requests use real cached Hub opcodes whose on-disk source belongs to the opposite generation. The sale checks independently select which PHP rendered the form, which widget ran and which PHP accepted the save. They inspect price proposals before commit. The normal-flow suite in `cross-author-content.php` covers persisted editorial changes on the complete candidate.
