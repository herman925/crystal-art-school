# WordPress release package and dry-run

The **Website package dry-run** Actions job builds the exact `after` SHA of a push to main, the exact PR head, or the manually selected revision. It checks staged PHP and JavaScript and reproduces the tar byte-for-byte. Its artifact contains only `website.tar` and the verified, unapproved `plan.json`. Its name includes the commit, producing run ID and attempt. GitHub uses the reviewed reference preimages. The operator machine independently selects a successful main push, reconstructs the artifact, and checks fresh host observations before seeking release approval.

## What to review

* `policy.json` selects the last reconciled source commit, the physical site mapping under `~/domains/crystalau.com/public_html`, active theme and plugin versions, six Tutor Free patch postimages and seven other public dependency hashes. Item 73 confirmed main `a563a98793fb268274fefa2fa4b9798d710e9dea` after #294 and #295 merged. Verify the candidate against a fresh inventory before a host handoff.
* `raw-paths.txt` lists each allowed raw Git blob under its exact docroot-relative destination. The three owned areas are the child theme, CAS Bunny uploader and MU plugins. Adding a file requires adding its exact path in a reviewed policy change and proving its absence on the host. The tool refuses implicit deletions, mode changes, unexpected WordPress paths and changes to the image rewrite file. Root prototypes, operator tools and the separately gated guide have their own mappings outside this release.
* The generated Account template travels in the package with its loader. Its pinned public input, recipe commit and generated digest are recorded in the manifest. Each Tutor patch stays in its separate vendor release process. The ordinary package verifies its installed output. It also checks that the candidate's vendor recipe and patch inventory still match the qualified revision.
* The baseline package has 270 Git blobs (257 child theme, seven uploader and six MU) and one generated Account form. The tracked hero lock and historical video signer are byte-identical to the installed files. Ordinary releases require baseline bytes for the signer, every MU file, the generated form and the image rewrite rule. The observer requires the physical MU directory to remain 0555.
* Of item 73's 282 mapped paths, 271 travel in this tar, six Tutor patch postimages are observed only, and five guide files under `docs_site/` belong to the separate guide installer. The observer checks seven additional Tutor dependencies, for 284 website and vendor preimages at this baseline.

## Fixed Blog release profile

`blog-template-v1` binds the exact item 84 replacement, all 272 owned rows,
and the dependency observer's hashes to a distinct reference artifact. For the
fixed owned tree, the existing workflow builds that artifact on a main push
alongside the unchanged full-site artifact. `fetch_main.py --profile
blog-template-v1` authenticates and reproduces it using the same main-only checks.

The verifier and installer load only the exact, hash-checked helper bundle.
`blog_profile.py` collects filesystem evidence only: physical site identity,
all owned files (including protected/generated keeps), fixed core/theme and
plugin hashes, and contextual Tutor hashes. It does not bootstrap WordPress,
read configuration, or connect to a database. The full-site policy is unchanged.

The Blog profile takes bounded, ordinary signed-out HTTPS samples
under the existing lock before staging, after installed-file readback and,
if needed, after disk restoration. It requires the old baseline on the two
fixed banner articles and index, then the exact reviewed class and CSS on
both articles (CSS only on the index). It compares normalized content,
trailing sections, served Elementor stylesheet bytes, and the unchanged Home
control. It records the phase and exact response hashes but does not infer
uncached execution or any PHP worker identity from response headers.

A failed candidate check enters guarded disk compensation first. A
`disk-restored` receipt remains unfinished until the fixed public samples
also match the old baseline, including the absence of candidate CSS/markers.
Then the result is `sampled-public-baseline-verified`, not an origin or
all-worker recovery claim. See [Blog release window and closeout](INSTALL.md#blog-release-window-and-closeout).

Content is compared to the release-window baseline, not frozen to historical
bytes or private settings. The independently matched CLI cases cover the
ordinary schema and link hooks even if not present in the live samples.
Public samples do not prove private state, cache convergence, writer drain,
viewport geometry, or licensed editor behavior.

The main-push reference plan is not installable: it has no approval,
site or `blog_observation_sha256`. Use the [Blog profile preflight](INSTALL.md#blog-profile-preflight)
to verify fresh filesystem evidence and bind the canonical observation digest
and site to the unapproved plan. The installer re-observes and compares that
digest under the lock before sampling the old pages or staging the replacement.
This is not an exception to the full-site guard or authority to reuse #300.
Require a new authenticated main artifact, exact site-bound approval, and
operator evidence for the writer reservation and affected job drain. Tutor
remains unqualified and both holds stand.

## Reproduce a candidate

Run from the repository root in a checkout of the reviewed packaging code with both Git commits available. Requirements are Git, Python 3.9+, PHP CLI, Node, curl and tar. The same policy SHA, candidate SHA and pinned input produce identical archive bytes on Linux. For the current checkout, confirm its full SHA against the authenticated candidate ref.

```bash
set -euo pipefail
policy=$(git rev-parse HEAD)
candidate=$policy
work=$(mktemp -d)
curl -fsSL --retry 3 --max-time 60 \
  https://plugins.svn.wordpress.org/tutor/tags/4.1.3/templates/dashboard/account/settings/account.php \
  -o "$work/account.php"
args=(--policy-commit "$policy" --commit "$candidate" --template "$work/account.php" --package "$work/website.tar")
python3 tools/website-release/package.py build "${args[@]}" --reference-only
python3 tools/website-release/package.py verify "${args[@]}" --reference-only
tar -xOf "$work/website.tar" manifest.json > "$work/manifest.json"
python3 -B tests/test_website_release.py
tests/local-runtime/check-course-builder
```

The package contains the full scoped candidate and `manifest.json`. Each file row identifies its source, old and new SHA-256, and action. A null old hash requires verified absence. Only `create` and `replace` rows belong to a proposed installation. A zero-change plan has an empty `changes` object. The manifest includes the versions required for the preimage check. Review any proposed version or behavior changes in the candidate alongside this file list.

## Check a host inventory

Use the existing private SSH identity, operator-verified host/port and pinned ED25519 known-hosts file from the website release procedure. Confirm the fingerprint against the project pin in `docs-site/deploy.sh`. The snippet uses local variables for those existing values. The remote observer receives the path names, checks the physical root and links, enumerates the three owned directories, and reads version/activation metadata and scoped file hashes. It stops on unknown files. The private observation JSON stays on the release machine. Use a fresh observation for each preflight.

```bash
pin='SHA256:QM5FECXwy/Tk32qCDy82opddDNuZYWWfi31zV0hSABY'
test "$(ssh-keygen -lf "$KNOWN_HOSTS" | awk '{print $2}' | sort -u)" = "$pin"
paths=$(python3 tools/website-release/observe.py --encode-paths < "$work/manifest.json")
ssh -F /dev/null -o BatchMode=yes -o IdentitiesOnly=yes -i "$IDENTITY" -p "$PORT" \
  -o StrictHostKeyChecking=yes -o UpdateHostKeys=no -o GlobalKnownHostsFile=/dev/null \
  -o UserKnownHostsFile="$KNOWN_HOSTS" "$REMOTE" python3 - "$paths" \
  < tools/website-release/observe.py > "$work/observed.json"
python3 tools/website-release/package.py verify "${args[@]}" --observations "$work/observed.json"
```

The supplied-inventory check requires every baseline file and exact external digest, absence of each new destination, and the declared active environment. A stale or partial inventory, any unknown owned file, a protected file mismatch, or a different package fails verification. A saved observation describes its sampling time. It cannot establish that the host is still in that state.

## Connecting a reviewed main SHA later

The [operator install and rollback runbook](INSTALL.md) describes the host-side consumer and interruption recovery. Run its offline rehearsal with `python3 -B tests/test_website_install.py`.

1. Confirm the pinned baseline is an ancestor of the candidate and verify all tracked, generated and externally pinned bytes. Advance the accepted baseline only after a verified readback receipt.
2. Choose a main revision on the release machine from an authenticated ref read. Check the exact commit of its passing tests and review, including the release policy and candidate diff. A PR artifact names its own SHA. Rebuild and verify the actual merge SHA and package digest. The packaged code never accesses the WordPress database, media, settings, licensed plugins or private guide inputs during the build.
3. A main push produces an artifact for local review once the workflow is merged. Obtain explicit production approval for that SHA, package digest, exact changed rows, version and behavior impact, tested installation order, smoke checks and rollback scope. A green job, push, or merge grants no write authority.
4. The approved operator serializes overlapping releases, stages only the named changes outside the docroot, and verifies every staged postimage and the affected regressions. Before the first replacement, preserve each exact preimage privately outside the docroot with its mode/ownership, and record each new-file absence. Recheck the physical target, parents, versions, dependencies and exact preimages immediately before installation. Use conditional same-filesystem replacement with the tested module/asset order before loaders. Preserve unrelated files, backups and fixtures.
5. Read back each changed file against its manifest `new` hash and run the scoped HTTP and approved functional smoke checks. On failure, walk the recorded installed subset in reverse installation order. Restore a verified private backup only when the installed hash equals this release's `new` value. Remove a release-created file only under the same hash guard and a recorded absence. Stop on any third hash; verify restored `old` bytes or absence. Retain the manifest, SHA, approval and readback/rollback references privately. The [prior WordPress release record](../../docs/DESKTOP-PROTOTYPE-PARITY-2026-11-01.md#release-record) describes the project's preimage, backup and readback procedure.
