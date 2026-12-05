"""Fixed signed-out Blog release smoke; no database or editor access."""
from html.parser import HTMLParser
import re
import subprocess
from time import monotonic
from urllib.parse import urlsplit

import package

ORIGIN = "https://crystalau.com"
ROUTES = {"/how-to-collect-artworks/": 530, "/about-choosing-watercolor/": 517,
          "/blog/": None, "/": None}
CSS_PREFIX = "/wp-content/uploads/elementor/css/"
CSS_FILES = {"base-desktop.css", "base-mobile.css", *(f"post-{i}.css" for i in (5, 29, 30, 205, 530))}
WIDTH = "article-banner-width"
BLOCK = re.compile(r"/\* Item 84 / Y002:[\s\S]*?\n\}\n\n")
BLOCK_SHA256 = "210f53255e3fe3676f0a824790cff485bede82016907e2d8f2b54bcd8f577ab0"
VOID = frozenset("area base br col embed hr img input link meta param source track wbr".split())


class Page(HTMLParser):
    def __init__(self, html):
        super().__init__(convert_charrefs=False)
        self.nodes = []
        self.stack = []
        self.tokens = []
        self.feed(html)
        self.close()

    def handle_starttag(self, tag, attrs):
        item = [tag, dict(attrs), self.stack[-1] if self.stack else None, len(self.tokens), None]
        self.nodes.append(item)
        self.tokens.append(self.get_starttag_text())
        if tag in VOID:
            item[4] = len(self.tokens)
        else:
            self.stack.append(item)

    def handle_startendtag(self, tag, attrs):
        self.handle_starttag(tag, attrs)
        if tag not in VOID:
            self.stack.pop()[4] = len(self.tokens)

    def handle_endtag(self, tag):
        self.tokens.append(f"</{tag}>")
        for i in range(len(self.stack) - 1, -1, -1):
            if self.stack[i][0] == tag:
                self.stack[i][4] = len(self.tokens)
                del self.stack[i:]
                return

    def handle_data(self, text):
        self.tokens.append(text)

    def handle_entityref(self, name):
        self.tokens.append(f"&{name};")

    def handle_charref(self, name):
        self.tokens.append(f"&#{name};")

    def html(self, node):
        package.require(node[4] is not None, "unclosed Blog smoke section")
        return "".join(self.tokens[node[3]:node[4]])


def classes(node):
    return (node[1].get("class") or "").split()


def one(nodes, name):
    package.require(len(nodes) == 1, f"missing or ambiguous Blog smoke {name}")
    return nodes[0]


def fingerprint(route, html, installed):
    package.require(route in ROUTES, "unknown Blog smoke route")
    page = Page(html)
    attrs = lambda key, value: [n for n in page.nodes if n[1].get(key) == value]
    marked = [n for n in page.nodes if WIDTH in classes(n)]
    style = attrs("id", "cas-blog-inline-css")
    sample = {"title": page.html(one([n for n in page.nodes if n[0] == "title"], "title"))}
    body = one([n for n in page.nodes if n[0] == "body"], "body")
    package.require("elementor-kit-5" in classes(body), "Blog smoke kit changed")
    for id, kind in (("29", "header"), ("30", "footer")):
        node = one(attrs("data-elementor-id", id), kind)
        package.require(node[0] == kind and node[1].get("data-elementor-type") == kind,
                        "Blog smoke shell changed")
        sample[kind] = page.html(node)
    if route == "/":
        package.require(not style and not marked, "unexpected Blog styling on the Home control")
        sample["main"] = page.html(one(attrs("id", "content"), "home content"))
    else:
        css = page.html(one(style, "inline stylesheet"))
        blocks = BLOCK.findall(css)
        package.require(len(blocks) == int(installed) and
                        (not blocks or package.digest(blocks[0].encode()) == BLOCK_SHA256),
                        "Blog smoke stylesheet does not match release phase")
        sample["style"] = BLOCK.sub("", css)
        if route == "/blog/":
            package.require(not marked, "unexpected width marker on Blog index")
            sample["grid"] = page.html(one(attrs("id", "blog-grid"), "grid"))
        else:
            wrapper = one(attrs("data-elementor-id", "205"), "single template")
            article = one([n for n in page.nodes if "article" in classes(n)], "article")
            banner = one([n for n in page.nodes if "post-banner" in classes(n)], "banner")
            main = one(attrs("id", "content"), "article main")
            related = one(attrs("id", "keep-reading"), "related rail")
            package.require(wrapper[1].get("data-elementor-type") == "single-post" and
                            f"post-{ROUTES[route]}" in classes(wrapper) and article[2] is main and related[2] is main
                            and wrapper[3] < banner[3] < main[3] < wrapper[4], "Blog smoke article placement changed")
            package.require(classes(article) == (["article", WIDTH] if installed else ["article"])
                            and marked == ([article] if installed else []), "Blog smoke width marker differs")
            for name in ("byline", "blog-author-card"):
                one([n for n in page.nodes if n[2] is article and name in classes(n)], name)
            documents = [n for n in page.nodes if n[2] is article and n[1].get("data-elementor-type") == "wp-post"]
            if ROUTES[route] == 530:
                doc = one(documents, "Elementor article body")
                package.require(doc[1].get("data-elementor-id") == "530" and
                                any(n[2] is doc and {"e-con", "e-con-full"} <= set(classes(n)) for n in page.nodes),
                                "Blog smoke Elementor body changed")
            else:
                package.require(not documents, "Blog smoke native body changed")
            sample["main"] = page.html(main)
            if installed:
                with_marker = page.tokens[article[3]]
                sample["main"] = sample["main"].replace(with_marker, with_marker.replace(" " + WIDTH, ""), 1)
            sample["banner"] = page.html(banner)
    styles = {}
    for n in page.nodes:
        if n[0] != "link" or n[1].get("rel") != "stylesheet":
            continue
        url = urlsplit(n[1].get("href") or "")
        if not url.path.startswith(CSS_PREFIX):
            continue
        name = url.path[len(CSS_PREFIX):]
        package.require(url.scheme == "https" and url.netloc == "crystalau.com" and not url.fragment
                        and name in CSS_FILES and re.fullmatch(r"ver=[a-f0-9]+", url.query)
                        and name not in styles, "unexpected Blog generated stylesheet URL")
        styles[name] = url.path + "?" + url.query
    required = CSS_FILES - ({"post-530.css"} if ROUTES[route] != 530 else set()) - ({"post-205.css"} if ROUTES[route] is None else set())
    package.require(set(styles) == required, "Blog generated stylesheet set differs")
    return {k: package.digest(v.encode()) for k, v in sample.items()}, styles


def get(path, mime, remaining):
    package.require(remaining > 0, "Blog smoke deadline elapsed")
    try:
        result = subprocess.run(["curl", "--disable", "--silent", "--fail", "--proto", "=https",
                                 "--http1.1", "--suppress-connect-headers", "--include",
                                 "--max-time", str(min(remaining, 10)), "--max-filesize", "1048576",
                                 "--header", "Accept-Encoding: identity", ORIGIN + path],
                                stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, timeout=min(remaining, 10) + 1)
        head, sep, data = result.stdout.partition(b"\r\n\r\n")
        lines = head.split(b"\r\n")
        fields = {}
        for line in lines[1:]:
            name, colon, value = line.partition(b":")
            package.require(bool(colon), "Blog smoke response not usable")
            fields[name.lower()] = value.strip()
        package.require(result.returncode == 0 and sep and head.splitlines()[0].split()[1] == b"200" and
                        fields.get(b"content-type", b"").split(b";")[0] == mime
                        and fields.get(b"content-encoding", b"identity") == b"identity"
                        and 0 < len(data) <= 1048576,
                        "Blog smoke response not usable")
        return data
    except (OSError, subprocess.SubprocessError, IndexError, UnicodeError):
        raise ValueError("Blog smoke request failed") from None


def capture(phase):
    """Verify sampled public output, not the origin or cache that supplied it."""
    package.require(phase in ("old", "new", "restored"), "unknown Blog smoke phase")
    deadline = monotonic() + 60
    result = {}
    responses = {}
    assets = {}
    for route in ROUTES:
        raw = get(route, b"text/html", deadline - monotonic())
        try:
            body = raw.decode("utf-8")
        except UnicodeError:
            raise ValueError("Blog smoke response not usable") from None
        parts, css = fingerprint(route, body, phase == "new")
        responses[route] = package.digest(raw)
        for url in css.values():
            if url not in assets:
                assets[url] = package.digest(get(url, b"text/css", deadline - monotonic()))
        result[route] = dict(sections=parts, styles={k: assets[u] for k, u in css.items()})
    return dict(phase=phase, scope="sampled-public-output", fingerprints=result, responses=responses)
