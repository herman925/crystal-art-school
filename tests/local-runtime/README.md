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
