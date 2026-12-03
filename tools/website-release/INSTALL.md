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

## Future main connection

After the workflow is merged, the first main push should produce a successful run with `event=push`, `head_branch=main` and `head_sha` equal to that merge. Verify the run and downloadable pair with the operator fetch command above. A draft PR check cannot establish delivery of that future event. Production activation still requires fresh parity for the actual merged SHA, the exclusive-writer window and a bounded approved installation with readback and smoke checks. Baselines advance from a successful accepted release receipt.
