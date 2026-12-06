"""Filesystem evidence for the fixed six-file Highlights release, not Tutor qualification."""
import hashlib
import json
from pathlib import Path
import os
import stat
import sys

import observe

PROFILE = "highlights-cover-v1"
SITE_SHA256 = 'e6ac6c796df6a2f7c09cafe6613775562d39c481660e3746bb00e1ba31b84501'
OWNED_MAP_SHA256 = 'd88621bec3c098284cba753dd2f570fa403458276cfb8ad7ac096855c25db73e'
CHANGES = [
    {
        "path": "wp-content/plugins/cas-bunny-uploader/assets/editor.js",
        "old": "b23eae8bfd38d0f9fe7e86fca50b2cf99c0ff4c0b9ba8b0e540e33ceb96cd9c2",
        "new": "c08ff3616d8acb4bfc7c0d970f0de7103bff11c22e06cc854f62cef458fb48c7"
    },
    {
        "path": "wp-content/themes/hello-elementor-child/css/cas-course-single.css",
        "old": "b269840905c74aeaffe422a6ce4d3c5005f1730606934b2707ac826680ee9618",
        "new": "179d743bbf230da271d0204251e4fc6893b5f7ada95c38901e09c316c8dd073d"
    },
    {
        "path": "wp-content/themes/hello-elementor-child/js/cas-courses.js",
        "old": "e0523f80fda98e866b8a5fa53f60f136e6920753d65fac6629f18e90b4a95209",
        "new": "13c88569d0cef2d14c4e4b9a5c9ef3bf1134b77a16adb86d52dbabe4eb84271e"
    },
    {
        "path": "wp-content/themes/hello-elementor-child/inc/cas-private-files.php",
        "old": "3096a213dc9b81937402a5e1029ecf409de6c137d2fb967417c37507aea92909",
        "new": "fb7407ab1715d71cdb10e245467d6657938333b4613d67cb73e6f464a3fce673"
    },
    {
        "path": "wp-content/themes/hello-elementor-child/inc/cas-course-single.php",
        "old": "60ffec7f2764ba512e54f20edd149d505e2ec77f7e7b67afa0625bf458af8eee",
        "new": "0e2fd5367cc6512f7a2ae8944c7ae7159e54e127b303fe4f83bc4d875600d570"
    },
    {
        "path": "wp-content/plugins/cas-bunny-uploader/includes.php",
        "old": "274f23325ebab404e36518bd1ac25bf829574de4326b11156de9617dd676e051",
        "new": "7fd967c19818bc6d1a89943cb602bc1c0dbe45718ddd25afb88480af36beeb17"
    }
]
DEPENDENCIES = {
    "wp-content/plugins/tutor-pro/addons/tutor-course-attachments/classes/CourseAttachments.php": "0481033ca81d287f7579c7678adbde7ed51f4252e9e052fdb2765176e3f1f64f",
    "wp-content/plugins/tutor-pro/tutor-pro.php": "b820418bf1204db8be708ba62a705b58926d3efd9fd33620e75118cc3501729c",
    "wp-content/plugins/tutor/assets/js/lazy-chunks/tutor-course-builder-additional.js": "96822958c4b13b123e3761efb8168bcf3d30a722c4d80bb6480b2a820d3a5594",
    "wp-content/plugins/tutor/assets/js/lazy-chunks/tutor-course-builder-basic.js": "4dd1207ce5bd2204bdce1b3f5d6ba8fdb1a2c37fea72961a9ed73dfca9843f1c",
    "wp-content/plugins/tutor/assets/js/lazy-chunks/tutor-course-builder-curriculum.js": "724005606994873b2ab112c8e5d40f1dac166d6c8439a80d641bf8e993beb0b3",
    "wp-content/plugins/tutor/assets/js/tutor-course-builder.js": "837bad88ee3f61f07b30f618d3bf62197ce6f14cb8e0ae4488527508c468b208",
    "wp-content/plugins/tutor/classes/Assets.php": "882dd1927b9ed9442543575b03c1a38294173fafbcad040aef0e85a0401dd8e0",
    "wp-content/plugins/tutor/classes/Course.php": "71ec9f2dbb3525402d5a6adcb2426e2590c7983ffe034050d970b362bd70d4ad",
    "wp-content/plugins/tutor/classes/Lesson.php": "cf8252204ba5e1663b99ee11939c14f94a921b962f3d44c38d846b0834debc19",
    "wp-content/plugins/tutor/classes/Utils.php": "4a7a44d7a96c3c52f55c37f534316e9b54c131459e839ce904a5c1bf53601b50",
    "wp-content/plugins/tutor/includes/tutor-template-functions.php": "fe1d998e1e88e152835738e700c92cfd6ccb3a8d1918b4a786b4cca30c33ec9f",
    "wp-content/plugins/tutor/tutor.php": "68e93f3304903f72fe19458cd84dae5892c569d4b2b087f657d65741db394f2e",
    "wp-content/plugins/tutor/views/pages/course-builder.php": "bbdb55110696e48b330af4edfb3b30b19665f55b48b2fad147a2b20943c66b45",
    "wp-content/themes/hello-elementor/style.css": "fbe01551400d199dd3065a27fce6c0ea305b381e5b720b9895a4b7d0a09a28a6",
    "wp-includes/version.php": "b1e7dd803e3a7c0877c231ea56d7a3ec14dda20eb39c9c5b64fe3573a6220038"
}


def digest(value):
    return hashlib.sha256(json.dumps(value, sort_keys=True, separators=(",", ":")).encode()).hexdigest()


def require(condition, message):
    if not condition:
        raise ValueError(message)


def require_scope(changes, files=None):
    require(changes == CHANGES, "Highlights requires the exact six ordered replacements")
    if files is not None:
        require(digest(files) == OWNED_MAP_SHA256, "Highlights owned file map differs")


def verify(observation, site, owned):
    require(digest(site) == SITE_SHA256, "Highlights site identity differs")
    require(observation == dict(profile=PROFILE, site=site, owned=owned, dependencies=DEPENDENCIES),
            "Highlights observed inventory or dependencies differ")


def inventory(site, owned):
    require(digest(site) == SITE_SHA256, "Highlights site identity differs")
    root = Path.cwd()
    st = root.stat()
    require([os.uname().nodename, str(root), os.geteuid(), st.st_dev, st.st_ino] == site, "Highlights physical root differs")
    dependencies = {}
    for name in DEPENDENCIES:
        path = Path(name)
        observe.physical(path)
        require(stat.S_ISREG(path.lstat().st_mode), f"invalid Highlights dependency: {name}")
        dependencies[name] = hashlib.sha256(path.read_bytes()).hexdigest()
    return dict(profile=PROFILE, site=site, owned=observe.inventory(owned), dependencies=dependencies)


if __name__ == "__main__":
    root = Path.home() / "domains/crystalau.com/public_html"
    require(root.resolve(strict=True) == root, "unexpected physical document root")
    os.chdir(root)
    request = json.load(sys.stdin)
    print(json.dumps(inventory(request["site"], request["owned"]), sort_keys=True))
