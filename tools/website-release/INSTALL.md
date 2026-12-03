# Operator install and rollback

This consumer has been rehearsed on disposable Linux filesystems. The current policy has two pending exceptions. Both must receive owner decisions and the reconciled stack must reach reviewed main before the first production release. GitHub runs packaging and local fixture tests. Production installation requires a separate operator action.

## Prepare the approval

1. Read the current main SHA through authenticated GitHub access. Match it to the approved merge, passing run, checkout and downloaded `website.tar` from that run. Confirm the repository identity and recheck main immediately before authorizing a release. Rebuild after a rebase, squash or different merge SHA. The SHA used for the candidate and the policy must be identical.
2. Follow the [package preflight](README.md) with that SHA, the pinned public template, and fresh observations from the verified host. Add `--plan-template "$work/approval.json"` to the **verify** command. The operator reconstructs the complete tar from immutable Git and the generated form. Verification binds the ordered change rows, artifact SHA-256 and candidate SHA and checks the local consumer files against that commit. Downloading a tar alone supplies no authorization.
3. Review each exact path and old/new SHA-256. A null old hash records required absence. Assets and the generated template precede PHP modules. Entry points (the child functions file, uploader bootstrap and MU plugins) come last. Confirm dependencies within each group and edit the order to match the tested intermediate states. Rehearse mixed-loader behavior and specify affected smoke checks for this release. A multi-file switch exposes intermediate states.
4. Put the verified host identity array from `identify` into `site` and the external owner approval reference into `approval`. Have the owner approve the **final plan digest**, SHA, artifact digest, path order, conditional rollback and smoke checks. Retain that digest independently of the transferred plan. The authorization argument confirms this approval at the write entry point. It does not authenticate the approver.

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
operator="python3 -EBs $input/install.py"
"${remote[@]}" "$operator identify"

# After owner approval of the exact plan, compare against the independently recorded digest.
[[ "$approved_plan_digest" =~ ^[a-f0-9]{64}$ ]]
test "$(sha256sum "$work/approval.json" | cut -d' ' -f1)" = "$approved_plan_digest"
"${remote[@]}" "$operator install --plan $input/approval.json --archive $input/website.tar --authorize install:$approved_plan_digest"
```

The operation checks the installed versions, exception and dependency pins, full owned-file inventory, and expected absences under one nonblocking lock. It verifies staged digests and PHP/JS syntax, preserves mode/UID/GID when replacing a file, creates new files as 0644, and backs up only changed existing files. Backups and staging must share the site's filesystem. Each changed file needs an existing physical parent. Version/parent-theme changes, special permission bits and changed files with extended attributes require separate qualification. Confirm Python 3.9+, PHP CLI, Node and WP-CLI on the future host before activation.

All cooperating releases use the lock on the fixed private directory `~/.crystal-website-releases/`. Reserve an exclusive window with other writers, including existing manual release operators. Ordinary filesystem replacement has a check-to-rename interval for a writer that ignores the lock. The installer checks parent identity, target inode, mode, ownership and bytes immediately before each replacement, uses an exclusive hard link for new files, then checks identity and bytes on readback. It checks the complete inventory and versions again before recording success. Complete the approved functional/HTTP smoke checks separately.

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

After reconciliation and owner review, a main event can queue the immutable SHA for packaging. The operator machine can fetch that run's artifact using its existing GitHub access, reconstruct it, perform pinned observation and present the path plan for approval. The private host identity stays on the operator machine. Activation still requires owner review of the consumer, host prerequisites and permissions, the exclusive-writer window, checks for that actual merged SHA and a bounded first installation with readback and smoke checks. Baselines advance from a successful accepted release receipt.
