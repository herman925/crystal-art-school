"""Read-only dependency evidence for the fixed Blog reference profile."""
import json
import os
from pathlib import Path
import re
import stat
import sys

import observe
import package

SITE_SHA256 = "e6ac6c796df6a2f7c09cafe6613775562d39c481660e3746bb00e1ba31b84501"


def require_site(site):
    package.require(package.digest(json.dumps(site, separators=(",", ":")).encode()) == SITE_SHA256,
                    "Blog observation site differs")


TREE_PINS = {
    "elementor": "bef33a5583490755542a5e6469217ab40f598b51021aab346d6ecc82ef27026d",
    "elementor-pro": "e8887af186f35448f6102d09db2b4e16d61000982ef598b67d079a2c32787611",
    "seo-by-rank-math": "53ea4596dea7d4e47550127a681506b4eb94d7fccb40c377882187f2849aab54",
    "tutor-stripe": "12ff072bf8c9571f8e16b98c5c33757505fcc2e8fd034346bb6214970164442a",
}
FILE_PINS = {
    "wp-content/themes/hello-elementor/functions.php": "88852afde2246b2d5354e57f4d7dc51306b2ca21a300c074df33e1a9e34ad5af",
    "wp-content/themes/hello-elementor/index.php": "853ad944525719f51a00d1a19430724b2dc633e0ffa8ead9c5c73114c7dfe58a",
    "wp-content/themes/hello-elementor/style.css": "fbe01551400d199dd3065a27fce6c0ea305b381e5b720b9895a4b7d0a09a28a6",
    "wp-includes/class-wp-query.php": "43c20f5c914aea2074e1072ee62b68fb92fcf825cdf6b3161572e46455a857e2",
    "wp-includes/plugin.php": "d70b9e18d34ab3fe46e15548a5e8e089ea5920832f06a4d89a9d64b2f7938b0d",
    "wp-includes/post-template.php": "9cb15c0f7fc9bb52bd6d0211e544f84dd3b05e150b2a046c7cbdb3350e1eec70",
    "wp-includes/shortcodes.php": "5f72df2c1d86e2e9c36f2f727a61c15c27a0b77bc2303d8b0de53197bc9de582",
    "wp-includes/version.php": "b1e7dd803e3a7c0877c231ea56d7a3ec14dda20eb39c9c5b64fe3573a6220038",
}


def read_file(p):
    observe.physical(p)
    package.require(stat.S_ISREG(p.lstat().st_mode), f"non-regular dependency: {p}")
    return package.digest(p.read_bytes())


def tree_hash(root):
    observe.physical(root)
    package.require(root.is_dir(), f"missing dependency tree: {root}")
    files = {}
    for directory, dirs, names in os.walk(root, onerror=observe.fail):
        for name in dirs:
            observe.physical(Path(directory, name))
        for name in names:
            p = Path(directory, name)
            files[p.relative_to(root).as_posix()] = read_file(p)
    return package.digest(json.dumps(files, sort_keys=True, separators=(",", ":")).encode())


def dependency_readback(tools, tutor_paths):
    return dict(paths={p: read_file(Path(p)) for p in FILE_PINS},
                trees={n: tree_hash(Path("wp-content/plugins") / n) for n in TREE_PINS},
                tutor_unqualified={p: read_file(Path(p)) for p in sorted(tutor_paths)})


def inventory(tools, site, owned, tutor_paths):
    import install
    require_site(site)
    package.require(install.site_id(Path.cwd()) == site, "Blog observation site differs")
    return dict(profile=package.BLOG_PROFILE, site=site, owned=observe.inventory(owned),
                **dependency_readback(tools, tutor_paths))


def verify(observation, site, owned, tutor_paths):
    require_site(site)
    package.require(set(observation) == {"profile", "site", "owned", "paths", "trees", "tutor_unqualified"},
                    "invalid Blog filesystem observation")
    package.require(observation["profile"] == package.BLOG_PROFILE and observation["site"] == site,
                    "Blog observation profile or site differs")
    package.compare(owned, observation["owned"], "Blog owned inventory drift")
    package.compare(FILE_PINS, observation["paths"], "Blog filesystem dependency drift")
    package.compare(TREE_PINS, observation["trees"], "Blog plugin dependency drift")
    tutor = observation["tutor_unqualified"]
    package.require(set(tutor) == set(tutor_paths) and all(isinstance(h, str) and re.fullmatch("[0-9a-f]{64}", h)
                                                          for h in tutor.values()), "incomplete Tutor observation")


def main():
    # The probe takes the already observed site identity on stdin; destinations are fixed.
    tools = Path(__file__).resolve().parent
    site = json.load(sys.stdin, object_pairs_hook=package.unique_keys)
    policy = json.loads((tools / "policy.json").read_bytes())
    paths = (tools / "raw-paths.txt").read_text().splitlines() + [package.FORM]
    os.chdir(Path.home() / "domains/crystalau.com/public_html")
    print(json.dumps(inventory(tools, site, paths, policy["tutor_dependencies"] | policy["tutor_patch_postimages"]),
                     sort_keys=True))


if __name__ == "__main__":
    main()
