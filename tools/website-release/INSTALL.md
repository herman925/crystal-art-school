# Operator install and rollback

This consumer has been rehearsed on disposable Linux filesystems. Its baseline is the reconciled main from #294 and #295. GitHub runs packaging and local fixture tests. Production installation requires a separate operator action.

## Prepare the approval

1. Read the current main SHA through authenticated GitHub access. Match it to the reviewed merge and check it out on the operator machine. Use the **Website package dry-run** push run ID and attempt from that merge, the pinned public Tutor template and a new local output directory. From the clean checkout run `python3 -B tools/website-release/fetch_main.py --commit "$revision" --run "$run_id" --attempt "$attempt" --template "$work/account.php" --output "$work/verified"`. This local-only command checks the canonical repository and source repository IDs, workflow path and registered ID, successful push event, main branch, exact SHA, run and attempt. It checks the selected artifact's immutable ID, producer metadata and ZIP digest, accepts exactly two regular files, reconstructs the tar and compares the downloaded plan against the generated template. PR and manual runs are for review. The operator command accepts only a main push.
2. Follow the [package preflight](README.md) with that SHA, `$work/verified/website.tar`, the pinned public template, and fresh observations from the verified host. Add `--plan-template "$work/approval.json"` to the **verify** command and compare this fresh template to `$work/verified/plan.json` before editing the approval. Keep GitHub downloads and unapproved artifacts on the operator machine. Retain the run, attempt, artifact ID and both ZIP and tar digests in the private release record. Rebuild after a rebase, squash or different merge SHA.
3. Review each exact path and old/new SHA-256. A null old hash records required absence. Assets and the generated template precede PHP modules. Entry points (the child functions file and uploader bootstrap) come last. Confirm dependencies within each group and edit the order to match the tested intermediate states. Rehearse mixed-loader behavior and specify affected smoke checks for this release. A multi-file switch exposes intermediate states.
4. Put the verified host identity array from `identify` into `site` and the external owner approval reference into `approval`. Have the owner approve the **final plan digest**, SHA, artifact digest, path order, conditional rollback and smoke checks. Retain that digest independently of the transferred plan. The authorization argument confirms this approval at the write entry point. It does not authenticate the approver.

### Cross-author editing from the pre-297 production baseline

Use the exact twelve-file order in the [transition rehearsal](../../tests/local-runtime/cross-author-transition.py). The sale asset leads, and the Content Hub PHP module goes in last and comes out first. Its WordPress file header activates the shared editor for requests that also loaded the complete set of PHP safeguards. Restoring the original Hub closes new admissions even on workers retaining the complete candidate in OPcache. A request that already passed admission can finish its own work.

1. **Before calling install**, reserve the exclusive file writer for crystalau.com. Ask affected editors and jobs to pause new restricted-editor saves, publishes, and Trash or Restore actions in WordPress, Elementor and Tutor. Include Tutor course saves that can resubmit pricing, and owned-lesson saves and removals. Get acknowledgement that the pause is in effect and all such in-flight requests have finished before the first replacement. Public reads, enrolled-student downloads and the guide can continue.
2. **Keep the reservation and editing pause** through the final Hub replacement, full inventory and metadata readback, and approved read-only semantic smoke. The installer can start automatic rollback immediately after Hub activation. Keep the same hold throughout automatic compensation or an operator-initiated conditional rollback, through verified baseline readback and recovery smoke. If recovery stops on a conflict, keep the hold and reconcile the receipt with the other writer.
3. **After verified completion**, tell editors which version is serving. Close stale Tutor price and lesson forms and reopen them before saving. On the candidate, reopen pricing with the updated sale widget. A mixed save can request another reload. Use a complete owned-lesson form with its current cover and materials wherever a legacy saver may still serve. After rollback, resume only workflows supported by the restored baseline.
4. **Release the hold on owned-lesson removal separately.** The old Tutor builder can permanently delete an owned lesson. Use existing main-site web-runtime diagnostics to identify every PHP worker/cache generation eligible to handle this site's Tutor lesson-removal AJAX requests. Confirm each uses the approved builder and role code, for example by documenting that each eligible opcode cache started cold after final file readback and can load only these verified files. A disk hash, a WP-CLI check, or one successful web request cannot establish coverage of the other workers. If this site-scoped evidence is unavailable, or the baseline was restored, keep owned-lesson removal paused and communicate that specific restriction. Other verified workflows may resume. This procedure requires no shared PHP restart or site-wide request drain.

A fresh successful main-push artifact, private preflight and separate exact-plan approval are required for installation.

## Host boundary

Use the existing private key and known-hosts file on the operator machine. As in the [observer instructions](README.md#check-a-host-inventory), verify the saved ED25519 fingerprint before connecting. For a future approved rollout, provision a mode-0700 directory `~/.crystal-release-input/<sha>/` outside the web root. Stage `install.py`, `package.py`, `observe.py`, `policy.json`, and `raw-paths.txt` from the verified commit there through that same pinned transport. Check their hashes against the operator checkout. Stage the verified tar and separately approved JSON there privately. The website tar contains no installer. The host command takes its target from the Unix account's home and the fixed Crystal domain path.

Future operator invocation in Bash, using the already verified connection variables and independently approved digests:

```bash
set -euo pipefail
[[ "$revision" =~ ^[a-f0-9]{40}$ ]]
pin='SHA256:QM5FECXwy/Tk32qCDy82opddDNuZYWWfi31zV0hSABY'
test "$(ssh-keygen -lf "$KNOWN_HOSTS" | awk '{print $2}' | sort -u)" = "$pin"
remote=(ssh -F /dev/null -o BatchMode=yes -o IdentitiesOnly=yes -i "$IDENTITY" -p "$PORT"
        -o StrictHostKeyChecking=yes -o UpdateHostKeys=no -o GlobalKnownHostsFile=/dev/null
        -o UserKnownHostsFile="$KNOWN_HOSTS" "$REMOTE")
input="~/.crystal-release-input/$revision"
operator="env PATH=/usr/local/bin:/usr/bin:/bin:/opt/alt/alt-nodejs24/root/usr/bin python3 -EBs $input/install.py"
"${remote[@]}" "$operator identify"

# After owner approval of the exact plan, compare against the independently recorded digest.
[[ "$approved_plan_digest" =~ ^[a-f0-9]{64}$ ]]
test "$(gh api --hostname github.com repos/herman925/crystal-art-school/git/ref/heads/main --jq .object.sha)" = "$revision"
test "$(sha256sum "$work/approval.json" | cut -d' ' -f1)" = "$approved_plan_digest"
"${remote[@]}" "$operator install --plan $input/approval.json --archive $input/website.tar --authorize install:$approved_plan_digest"
```

The operation checks the installed versions, protected files and dependency pins, full owned-file inventory, and expected absences under one nonblocking lock. It verifies staged digests and PHP/JS syntax, preserves mode/UID/GID when replacing a file, creates new files as 0644, and backs up only changed existing files. Backups and staging must share the site's filesystem. Each changed file needs an existing physical, writable parent. The site's MU plugin directory is intentionally 0555. A plan changing an MU file stops before the first replacement and needs its separately reviewed procedure. Version/parent-theme changes, special permission bits and changed files with extended attributes require separate qualification.

Read-only qualification on 3 December found Python 3.9.25, PHP CLI 8.3.37 and WP-CLI 2.12.0. The default SSH PATH lacked Node. The command-scoped PATH above resolved the system Node v24.22.3 and both PHP and Node accepted syntax checks on empty stdin. The prospective private directories were absent. Their parent and the sampled target paths shared a device. Reconfirm the actual changed paths, permissions and versions during each release. Creating private directories, acquiring the host lock, preserving ownership, hard-linking, renaming, syncing and authorized rollback on this host still require an approved window.

All cooperating releases use the lock on the fixed private directory `~/.crystal-website-releases/`. Reserve an exclusive window with other writers, including existing manual release operators. Ordinary filesystem replacement has a check-to-rename interval for a writer that ignores the lock. The installer checks parent identity, target inode, mode, ownership and bytes immediately before each replacement, uses an exclusive hard link for new files, then checks identity and bytes on readback. It checks the complete inventory and versions again before recording success. Complete the approved functional/HTTP smoke checks separately.

## Private Hostinger rehearsal for separate approval

Reserve a short operator window on the pinned SSH account for crystalau.com (port 65002). Approve only a fresh `~/.crystal-rehearsal.XXXXXXXX` tree. This exercise uses two synthetic tests from the exact reviewed commit. They call the host consumer with a temporary fixture home and stub the WordPress metadata query. The public site, real release lock and receipt directory are outside the exercise. It needs no HTTP endpoint, WP-CLI, database access, production tar or production approval file.

1. On the operator machine, export exactly `tests/test_website_install.py` and `tools/website-release/{install.py,package.py,observe.py,policy.json}` from the approved SHA. Record their SHA-256 values. Connect with the pinned transport above. Check the physical passwd home, UID, free space and that the home and site root share a device. Stop on a mismatch. Under `umask 077`, create the rehearsal tree with `mktemp -d "$HOME/.crystal-rehearsal.XXXXXXXX"`. Check that it is physical, owned by the SSH user and mode 0700. Transfer only those five files under their repository-relative names there. Verify every digest.
2. From that physical rehearsal directory, run the following in a fresh Bash shell. The two tests use a synthetic site and private receipt tree on this filesystem. They exercise lock contention on the fixture lock, exclusive creation, replacement, staged PHP/JS syntax checks, metadata preservation, fsync, installed readback and reverse rollback, including a simulated partial failure.

```bash
set -euo pipefail
umask 077
box=$(pwd -P)
[[ "$(dirname "$box")" == "$(getent passwd "$(id -u)" | cut -d: -f6)" ]]
[[ "$(basename "$box")" =~ ^\.crystal-rehearsal\.[A-Za-z0-9]{8}$ ]]
[[ "$(stat -c '%u:%a' "$box")" == "$(id -u):700" ]]
mkdir -m 700 "$box/tmp"
export TMPDIR="$box/tmp" GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1
export PATH=/usr/local/bin:/usr/bin:/bin:/opt/alt/alt-nodejs24/root/usr/bin
python3 -IB -c 'import os,tempfile; assert tempfile.gettempdir() == os.environ["TMPDIR"]'
python3 -IB tests/test_website_install.py -v \
  WebsiteInstallTest.test_serial_install_scoped_backup_and_reverse_rollback \
  WebsiteInstallTest.test_install_lock_and_mid_release_failure
```

3. Record the SHA, device, runtime versions and two test outcomes privately. A pass requires both tests to complete with restored preimages and the created file absent. Preserve failures for inspection. On success remove only this run's verified private tree. The fixture qualifies these filesystem operations on the host account. A public rollout additionally needs fresh production preimages, the real exclusive window, an approved site-bound plan and the release-specific functional and HTTP checks.

## Inspect an interruption and roll back

The receipt directory is named for the approved plan digest. It holds the exact approval file, independent backups, private inode references and a journal. A record of write intent is synced before each destination change. Per-file progress, directory changes and terminal states are synced to disk. A no-change release verifies the inventory and produces an empty path receipt. A failed install attempts reverse-order compensation under the same lock. An unfinished receipt blocks subsequent writes for other releases.

```bash
receipt="~/.crystal-website-releases/$approved_plan_digest"
"${remote[@]}" "$operator status --plan $receipt/approval.json"
# Explicit authorization to restore this release's owned subset.
"${remote[@]}" "$operator rollback --plan $receipt/approval.json --authorize rollback:$approved_plan_digest"
"${remote[@]}" "$operator status --plan $receipt/approval.json"
```

* `status` is repeatable. Read the phase, original failure and each target classification. `owned` requires the staged inode and its expected bytes and metadata. `untouched` identifies a preimage, and `restored` identifies this release's restoration inode or the recorded absence. `unattempted-drift` means another change occupies a path the installer never wrote.
* After process termination, inspect the saved receipt, then authorize rollback of that same plan. A new install cannot replay it. Rollback checks current versions, protected paths, root/parent identities, postimages and independent backups. It restores or removes owned changes in reverse order and verifies every result. If interrupted again, the same rollback can continue from its recorded intent. A completed rollback can be inspected repeatedly.
* A third hash, a different inode with identical bytes, a changed backup or a foreign root stops recovery. Preserve the receipt and backups, identify the other release, and review the mixed state with its operator. Keep the unfinished transaction in place until reconciled. A later attempt needs a fresh observation and approval. A process killed before publishing a receipt can leave a private `.prepare-*` directory. Public writes start only after receipt publication.

## Blog profile preflight

Use the same authenticated main-push provenance and pinned SSH/site identity
as above, but fetch with `fetch_main.py --profile blog-template-v1` and use
its distinct verified tar and reference plan. Never reuse #300. For the
separately authorized preflight, in the same private mode-0700 operator input
directory, stage the five ordinary tool files listed under Host boundary
**plus `blog_profile.py` and `blog_smoke.py`** from the verified main commit.
Verify all seven staged tool hashes against the clean checkout before
executing any tool, and both helper hashes against the reference plan's
`profile_tools`. Use `identify` through the same pinned route to record the
physical site identity as JSON in `"$work/site.json"`.

With the scoped reservation in effect, collect filesystem-only evidence from
those verified tools and verify it locally against the reconstructed artifact:

```bash
"${remote[@]}" "python3 -EBs $input/blog_profile.py" \
  < "$work/site.json" > "$work/blog-observed.json"
python3 -B tools/website-release/package.py verify --profile blog-template-v1 \
  --commit "$revision" --policy-commit "$revision" --template "$work/account.php" \
  --package "$work/verified/website.tar" --observations "$work/blog-observed.json" \
  --plan-template "$work/blog-unapproved.json"
```

The verified draft must differ from the authenticated reference plan only by
its verified `site` and `blog_observation_sha256`. Preserve both fields,
retain the observation privately, and complete the exact plan approval above.
Stage only the verified archive and exact approved plan alongside the verified
tools for installation. Recheck main, hashes, and the reservation. The shared
installer compares a new locked observation to the approved canonical digest
before old-phase public sampling and replacement. Rollback uses the same
saved approval bytes, its receipt identity, and verified helpers; it does not
need a new artifact or use a substitute plan. Tutor hashes are observations,
not qualification. No database connection is used by the profile.

## Blog release window and closeout

- Reserve the site file writer and acknowledge a scoped pause on Blog and
  Elementor saves/publishes and competing deployment or cache writers. Check
  the affected schedule/queue for pending publications, updater work, cache
  jobs and in-flight Blog writes; exclude conflicting work by schedule or get
  its operator to confirm pause and drain. Refresh the checks before staging
  and replacement. A quiet sample and the installer lock support this
  reservation; neither proves it. No site-wide pause or proof about unrelated
  shared workers is required. Keep separate Tutor holds unchanged.
- Use pinned inventory and the fixed ordinary signed-out HTTPS routes (no
  redirects). With the old target hash verified, sample the expected old
  phase before staging. After exact installed-file readback, require the
  exact new marker and CSS on both banner articles, CSS only on the index,
  and matching normalized sections and stylesheet bytes, including the
  unrelated Home control. A missing response or mismatch fails the release.
  This is evidence only of the sampled public output. Do not derive origin
  execution or cache freshness from headers, flush caches, or claim private
  settings or writer drain from the samples.
- Keep the reservation and affected editing pause until `installed` with
  the candidate samples verified, or `rolled-back` with
  `blog_recovery: sampled-public-baseline-verified`. Disk compensation runs
  first with the original inode/hash and backup guards; a public check
  cannot prevent it. `disk-restored` records the verified old disk hash but
  is nonfinal: if a sampled response is unavailable, differs from baseline,
  or still has the candidate marker/CSS, status reports
  `sampled-public-baseline-unverified` and other installs remain blocked.
  Keep the reservation and retry the same authorized rollback command only
  to recheck public closeout without restoring disk again. An old-looking
  response can be cached, so matching restored samples verify sampled
  output only, not origin freshness or every worker. Preserve the receipt
  and stop on any disk identity conflict.

## Future main connection

After the workflow is merged, the first main push should produce a successful run with `event=push`, `head_branch=main` and `head_sha` equal to that merge. Verify the run and downloadable pair with the operator fetch command above. A draft PR check cannot establish delivery of that future event. Production activation still requires fresh parity for the actual merged SHA, the exclusive-writer window and a bounded approved installation with readback and smoke checks. Baselines advance from a successful accepted release receipt.

## Fixed Highlights cover release

`highlights-cover-v1` is for the exact six Item 93 replacements and 266 exact
keeps only. Neither the standard Tutor qualification nor the Blog profile
changes. Keep the one-line post-#301 owned baseline advance reviewable in
the feature-bearing change; do not land it alone against the fixed Blog
workflow trigger. The approved order is editor JS, course CSS, course JS,
private-image coordination PHP, course renderer PHP, and uploader PHP.
Use the shared private backup, metadata and receipt checks; rollback follows
that order in reverse and does not undo editorial data changes.

Use `fetch_main.py --profile highlights-cover-v1` with the authenticated
exact successful main-push run and attempt, as above. Verify the five ordinary
tools plus `highlights_profile.py` against that commit, including the profile
helper digest in the reference plan. From that revision make a private JSON
request with the exact `site` from the pinned `identify` and `owned` as the
keys of the tar manifest's `files` object. Run the verified
`python3 -EBs .../highlights_profile.py` over the pinned read-only route,
with that request on stdin (the script starts no WordPress runtime). Pass its
JSON output to `package.py verify --profile highlights-cover-v1 --observations`
alongside the reproduced tar, pinned template, exact policy/candidate SHA and
`--plan-template`. The reference and observed plans must differ only in `site`
and `highlights_observation_sha256`; keep both when applying exact approval.
The locked installer rechecks the complete owned map and selected filesystem
dependencies before and after the switch. The dependency identities are not
an activation check or an approval of unrelated Tutor drift.

Reserve the exclusive site-file writer and pause affected Tutor course and
material saves until in-flight writes drain and readback is complete. Preserve
independent holds and close/reopen old Course forms. After code readback,
sample one signed-out existing Highlights course and one no-cover fallback;
check status, markup, and default external-video consent. If an authorized
published cover exists, confirm its public image and reveal/playback with
consent off and then on; otherwise leave that path explicitly pending. In the
normal signed-in editor on an authorized owned course, inspect the picker and
existing film. Only with separate live test-write authorization select/upload
a public image, save, reopen and confirm the saved cover, original film and
unrelated image slots; verify the corresponding public cover only if published.
No isolated functional acceptance is required; retain the exact disk and
public evidence separately and use the approved rollback on failure.
## Tutor Course Builder Exit (item 94)

This is a separate one-file scope, `tutor-exit-v1`. The standard main-push
artifact still has its original full-site policy: its Tutor Free 4.1.3 pins
and pre-Highlights baseline do not match this host. Do not install that artifact or
use a Blog or Highlights plan to install this change.

After source review and separate authorization to publish, use the exact
reviewed, authenticated main SHA and its successful push run/attempt. From
that clean checkout, using the same pinned Account input and a new private
output directory, run:

```bash
python3 -B tools/website-release/tutor_exit.py --commit "$revision" \
  --run "$run_id" --attempt "$attempt" --template "$work/account.php" \
  --output "$work/exit"
```

This invokes `fetch_main.py` without a profile, including the existing
main/repository/workflow/run/attempt, archive digest and deterministic reference
checks. It derives `tutor-exit.tar` with only the approved runtime PHP file and
its manifest, which records the source tar digest and complete expected owned
map. The test is source-only. `plan-template.json` is unapproved;
`expected.json` is the exact preflight map, not a host observation. Review the
source artifact provenance, derived digest, and sole replacement:
`inc/cas-content-builder.php` from `c8d3df7b…` to `8daf2358…`.

In a separately authorized preflight, use the pinned transport and physical
root check above. Verify and use `install.py`, `package.py`, `observe.py` and
`tutor-exit-policy.json` from that exact main SHA (no other profile helpers).
Run `identify` to obtain this release's site identity; confirm it when taking
the exclusive writer window. To obtain the scoped inventory through the same
transport:

```bash
paths=$(python3 -c 'import base64,json,sys; rows=json.load(sys.stdin)["sha256"]; print(base64.b64encode(json.dumps(sorted(rows)).encode()).decode())' < "$work/exit/expected.json")
"${remote[@]}" "env PATH=/usr/local/bin:/usr/bin:/bin:/opt/alt/alt-nodejs24/root/usr/bin python3 -EBs $input/observe.py --tutor-exit $paths" > "$work/exit/observed.json"
```

Compare the parsed JSON objects in `expected.json` and `observed.json` for
exact equality (including versions and every owned byte). The locked installer
performs the same comparison again, before and after installation. Put only
the freshly verified `site` and the explicit item 94 `approval` reference into
the plan template, and obtain approval for that exact plan digest, the derived
archive, one-file replacement and conditional rollback as above. Use the same
`install.py install`/`status`/`rollback` commands with `--archive` pointing to
`tutor-exit.tar`. The common lock, private backup, staged PHP lint, byte and
identity readback, and hash/identity-guarded rollback still apply. Do not use
a stale or partially matched map. Other release holds remain unchanged.

Fresh evidence includes all owned files (in particular the builder preimage,
Content Hub, restricted role and loader); active versions from the standard
metadata observer (WordPress 7.1.5, Tutor Free 4.2.4 and Pro 4.1.3); Free
`tutor.php`, `Admin.php`, `Course.php`, `Assets.php`, `Utils.php`, the builder
view and main JS bundle; the Pro bootstrap; and WordPress `version.php`,
`wp-admin/admin.php`, `wp-admin/menu.php`, `wp-admin/includes/menu.php` and
`wp-admin/includes/plugin.php`. `Admin.php` and the four WordPress admin
files were not among the previous Hostinger observations; their pins are from
the matching official archives and must be freshly matched. These bytes cover
registration and denial of `page=tutor`, the scoped edit adapter, and the
native Exit configuration and handler; they do not qualify other Tutor
patches, the entirety of Pro, or the serving worker population.

**Installed keep baseline:** item 93's independent post-read verified all
272 owned hashes for main `1fe31c14e38925235a5d7c7cf1eced9cc4b5108d`.
All six Highlights rows and the previously installed Blog file are keeps.
If another release lands first, a merge alone does not change this baseline.
If another release is installed first, use its independently verified readback
and exact installed source SHA to refresh `baseline` and `owned_sha256` in a
separately reviewed change. Hash each committed owned blob from that SHA, add
the standard generated Account form pin, then hash the sorted, compact JSON
path-to-SHA-256 map (UTF-8, no trailing newline). Match the entire map to fresh
owned-file observation, with the Exit preimage and postimage still exact.
Rebuild and reapprove. Do not turn any keep into a replacement or repin drift.

During rollback the installer leaves a nonfinal receipt on an unattempted
target identity change or a failed full baseline check. Keep the writer
reservation, inspect the receipt, and reconcile the mismatch before retrying
the same authorized rollback. No target the installer did not replace is
restored by it.

After approved installation and byte readback, the actual restricted editor
opens a safe draft from Content Hub. Verify clean Exit returns to the Hub;
reopen, make an unsaved edit, verify **Continue editing** stays and retains
it; then verify **Yes, exit without saving** returns to the Hub and a reopen
shows the edit was not saved. Do not save, publish or trash a production
course for this check. This is not a separate isolated acceptance requirement.
