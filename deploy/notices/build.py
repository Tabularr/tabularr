#!/usr/bin/env python3
"""Builds THIRD-PARTY-NOTICES.txt, the license notices every Tabularr package carries.

The file has three kinds of source:

- components.json, the projects no package manager lists, with the license files under texts/
  and the canonical license texts under spdx/.
- composer.lock and vendor/, for the PHP packages the app runs on.
- frankenphp-go-modules.txt, the Go modules linked into the pinned FrankenPHP binaries, and
  `cargo metadata` in desktop/, for the Rust crates in the desktop window.
- frankenphp-go-modules-linux.txt, the Go modules of the Linux x86_64 runtime the .rpm ships.

components.json describes the macOS runtime deploy/macos/build-frankenphp.sh builds, which is the one
the Mac app carries, so the build refuses a deploy/frankenphp.json whose macOS pin names no build.

The build also writes the License tag of deploy/rpm/tabularr.spec: Tabularr's own license and
then every license of the sections whose `rpm` is true, sorted. A Go module counts only when the
Linux runtime links it.

Usage, from the repository root:

    python deploy/notices/build.py collect-go   # fetches the Go license texts into the cache
    python deploy/notices/build.py build        # writes THIRD-PARTY-NOTICES.txt
    python deploy/notices/build.py check        # says whether both files are what build writes

check writes nothing. It exits 1 and prints the first lines that differ when THIRD-PARTY-NOTICES.txt
or the spec's License tag is not what build would write, as after a hand edit of either.

collect-go reads pkg.go.dev and proxy.golang.org, and needs a network. build reads the cache
collect-go wrote, the vendor/ folder `composer install` made, and the cargo registry, and needs
no network once cargo has every crate. README.md beside this file says when to run each.
"""

import difflib
import hashlib
import html
import io
import json
import os
import re
import subprocess
import sys
import tempfile
import textwrap
import time
import urllib.request
import zipfile

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.dirname(os.path.dirname(HERE))
OUTPUT = os.path.join(ROOT, 'THIRD-PARTY-NOTICES.txt')
GO_MODULES = os.path.join(HERE, 'frankenphp-go-modules.txt')
GO_MODULES_LINUX = os.path.join(HERE, 'frankenphp-go-modules-linux.txt')
GO_CACHE = os.path.join(tempfile.gettempdir(), 'tabularr-notices-go.json')
SPEC = os.path.join(ROOT, 'deploy', 'rpm', 'tabularr.spec')
PROJECT_LICENSE = 'AGPL-3.0-or-later'
WIDTH = 80
RULE = '=' * WIDTH
THIN = '-' * WIDTH

# The license a dual-licensed crate is taken under, first match wins. MIT is first because its
# text is the shortest that carries the copyright line.
PREFERRED = ['MIT', 'Apache-2.0', 'BSD-3-Clause', 'BSD-2-Clause', 'ISC', 'Zlib', 'Unlicense', '0BSD', 'MIT-0', 'CC0-1.0', 'BSL-1.0', 'Unicode-3.0', 'MPL-2.0']

# A crate's license file names the license it holds.
FILE_HINTS = {
    'MIT': r'MIT',
    'Apache-2.0': r'APACHE',
    'Zlib': r'ZLIB',
    'Unlicense': r'UNLICENSE',
    'BSD-3-Clause': r'BSD',
    'BSD-2-Clause': r'BSD',
    'Unicode-3.0': r'UNICODE',
    'BSL-1.0': r'BOOST|BSL',
    'MPL-2.0': r'MPL',
    'CC0-1.0': r'CC0',
}


# The current SPDX id of each deprecated one pkg.go.dev reports.
GO_ALIASES = {'AGPL-3.0': 'AGPL-3.0-only'}

# One term of a License tag: an SPDX id, with an exception when one applies.
LICENSE_TERM = re.compile(r'[A-Za-z0-9.+-]+( WITH [A-Za-z0-9.+-]+)?')


def read(path):
    with open(path, encoding='utf-8', errors='replace') as f:
        return f.read().replace('\r\n', '\n').replace('\r', '\n')


def digest(text):
    return hashlib.sha256(re.sub(r'\s+', ' ', text).strip().encode('utf-8')).hexdigest()


def wrap(text, indent=''):
    """Wraps a paragraph to the file's width."""
    return textwrap.fill(' '.join(text.split()), WIDTH, initial_indent=indent, subsequent_indent=indent)


def reflow(text):
    """Wraps the overlong lines of a canonical license text and leaves the rest alone."""
    out = []
    for line in text.rstrip('\n').split('\n'):
        if len(line) <= WIDTH:
            out.append(line.rstrip())
            continue
        lead = re.match(r'\s*', line).group(0)
        out.append(textwrap.fill(line.strip(), WIDTH, initial_indent=lead, subsequent_indent=lead))
    return '\n'.join(out)


def spdx_text(license_id):
    """The canonical text of a license, without the template copyright line it opens with."""
    lines = read(os.path.join(HERE, 'spdx', license_id + '.txt')).split('\n')
    head = [i for i, l in enumerate(lines[:5]) if re.match(r'\s*Copyright.*<(year|YEAR|owner)', l) or l.strip() == '<copyright notice>']
    for i in reversed(head):
        del lines[i]
    return reflow('\n'.join(lines).strip('\n'))


def split_top(expr, op):
    """Splits an SPDX expression on a top-level operator."""
    parts, depth, cur = [], 0, ''
    tokens = re.split(r'(\(|\)|\s+)', expr)
    for t in tokens:
        if t == '(':
            depth += 1
        elif t == ')':
            depth -= 1
        if depth == 0 and t == op:
            parts.append(cur.strip())
            cur = ''
            continue
        cur += t
    parts.append(cur.strip())
    return [p[1:-1].strip() if p.startswith('(') and p.endswith(')') else p for p in parts if p]


def choose(expr):
    """The licenses a component is taken under: every AND part, and the preferred OR choice."""
    expr = re.sub(r'\s*/\s*', ' OR ', expr.strip())
    chosen = []
    for part in split_top(expr, 'AND'):
        options = split_top(part, 'OR')
        if len(options) == 1 and options[0] != part:
            chosen.extend(choose(options[0]))
            continue
        pick = next((p for p in PREFERRED if p in options), options[0])
        if ' ' in pick:
            chosen.extend(choose(pick))
        else:
            chosen.append(pick.split(' WITH ')[0])
    return chosen


def terms(expression, owner):
    """The AND terms of an SPDX expression, each checked to be one license id."""
    out = [t.strip() for t in expression.split(' AND ') if t.strip()]
    for t in out:
        if not LICENSE_TERM.fullmatch(t):
            sys.exit(f'{owner} names "{t}", which is not an SPDX license id. Give the component an "spdx" field.')
    return out


def require_built_mac_runtime(frankenphp):
    """Stops the build when the macOS pin is FrankenPHP's own release, which no notice describes."""
    if 'build' not in frankenphp['macos']:
        sys.exit('deploy/frankenphp.json pins a macOS runtime that deploy/macos/build-frankenphp.sh did not build, '
                 'and components.json describes only the built one. Read README.md.')


def component_terms(c):
    """A component's licenses: its `spdx` field, else the SPDX expression its license opens with."""
    return terms(c['spdx'] if 'spdx' in c else c['license'].split(',')[0], c['name'])


def rpm_spec(ids):
    """The spec with its License tag set to Tabularr's license and then every other one, sorted."""
    expression = ' AND '.join([PROJECT_LICENSE] + sorted(set(ids) - {PROJECT_LICENSE}, key=str.lower))
    spec, count = re.subn(r'^License:[ \t]+.*$', lambda m: 'License:        ' + expression, read(SPEC), count=1, flags=re.M)
    if count != 1:
        sys.exit(f'{os.path.relpath(SPEC, ROOT)} has no License tag.')
    return spec


def write_rpm_license(ids):
    """Writes the spec's License tag."""
    spec = rpm_spec(ids)
    with open(SPEC, 'w', encoding='utf-8', newline='\n') as f:
        f.write(spec)
    print(f'wrote the License tag of {os.path.relpath(SPEC, ROOT)}: {len(ids)} licenses')


class Notices:
    """Collects the file's sections and prints each license text once."""

    def __init__(self):
        self.parts = []
        self.printed = {}
        self.appendix = set()
        self.index = []

    def add(self, text=''):
        self.parts.append(text)

    def section(self, number, title, intro):
        self.add(RULE)
        self.add(f'{number}. {title}')
        self.add(RULE)
        self.add('')
        for paragraph in intro:
            self.add(wrap(paragraph))
            self.add('')
        self.index.append(f'  {number}. {title}')

    def text_block(self, owner, text, label='License text'):
        """Prints a license text, or points at the identical one printed before it."""
        key = digest(text)
        if key in self.printed:
            self.add(f'{label}: the same as under {self.printed[key]} above.')
            self.add('')
            return
        self.printed[key] = owner
        self.add(text.rstrip('\n'))
        self.add('')

    def component(self, c):
        title = c['name'] + (' ' + c['version'] if c.get('version') else '')
        self.add(THIN)
        self.add(title)
        self.add(THIN)
        for field, label in (('what', 'In Tabularr'), ('where', 'Files'), ('license', 'License'), ('url', 'Home page'), ('source', 'Source')):
            if c.get(field):
                self.add(wrap(f'{label}: {c[field]}', '') if len(f'{label}: {c[field]}') > WIDTH else f'{label}: {c[field]}')
        for line in c.get('copyright', []):
            self.add(line)
        for note in c.get('notes', []):
            self.add('')
            self.add(wrap(note))
        self.add('')
        for t in c.get('texts', []):
            if 'file' in t:
                self.text_block(title, read(os.path.join(HERE, t['file'])), t.get('label', 'License text'))
            elif 'spdx' in t:
                self.appendix.add(t['spdx'])
                self.add(f'License text: {t["spdx"]}, in the appendix at the end of this file.')
                self.add('')

    def grouped(self, entries, noun):
        """Prints entries that share a license text under one copy of it."""
        groups = {}
        for e in entries:
            key = digest('\n'.join(e['texts']))
            group = groups.setdefault(key, {'texts': e['texts'], 'spdx': e.get('spdx', []), 'names': [], 'ids': set()})
            group['names'].append(e['name'])
            group['ids'].update(e['ids'])
        for g in sorted(groups.values(), key=lambda g: (-len(g['names']), min(n.lower() for n in g['names']))):
            count = len(g['names'])
            self.add(THIN)
            self.add(f'{count} {noun if count == 1 else noun + "s"} under this text:')
            for name in sorted(g['names'], key=str.lower):
                self.add('  ' + name)
            if g['ids']:
                self.add('License: ' + ' AND '.join(sorted(g['ids'], key=str.lower)))
            self.add(THIN)
            self.add('')
            for text in g['texts']:
                self.add(text.rstrip('\n'))
                self.add('')
            for license_id in g['spdx']:
                self.appendix.add(license_id)
                self.add(f'License text: {license_id}, in the appendix at the end of this file.')
                self.add('')


def composer_packages():
    lock = json.loads(read(os.path.join(ROOT, 'composer.lock')))
    overrides = {c['package']: c for c in json.loads(read(os.path.join(HERE, 'components.json')))['composer_overrides']}
    out = []
    for p in sorted(lock['packages'], key=lambda p: p['name']):
        name = p['name']
        directory = os.path.join(ROOT, 'vendor', *name.split('/'))
        files = sorted(f for f in os.listdir(directory) if re.match(r'(LICEN[CS]E|COPYING|NOTICE)', f, re.I))
        c = {
            'name': name,
            'version': p['version'].lstrip('v'),
            'license': ' OR '.join(p.get('license', [])),
            'url': (p.get('homepage') or p.get('source', {}).get('url', '')).removesuffix('.git'),
            'where': 'vendor/' + name + '/',
            'texts': [{'file': os.path.relpath(os.path.join(directory, f), HERE)} for f in files],
        }
        c.update({k: v for k, v in overrides.get(name, {}).items() if k != 'package'})
        if not c['texts']:
            sys.exit(f'{name} has no license file in vendor/ and no override in components.json')
        out.append(c)
    return out


def module_list(path):
    """The `module@version` lines of a Go module list, without its comments."""
    return [line.split()[0] for line in read(path).split('\n') if line.strip() and not line.startswith('#')]


def go_entries():
    cache = json.loads(read(GO_CACHE))
    out = []
    for line in read(GO_MODULES).split('\n'):
        if not line.strip() or line.startswith('#'):
            continue
        module = line.split()[0]
        if module not in cache or not cache[module].get('licenses'):
            sys.exit(f'{module} has no license text in {GO_CACHE}. Run collect-go first.')
        record = cache[module]
        texts = [s['text'] for s in record['licenses'] if s['text'].strip()]
        texts += [f'{name}:\n\n{body}' for name, body in sorted(record.get('notices', {}).items())]
        ids = {GO_ALIASES.get(i, i) for s in record['licenses'] for i in s['type'].split(', ') if i}
        out.append({'name': module, 'texts': texts, 'ids': sorted(ids)})
    return out


def crate_entries():
    meta = json.loads(subprocess.run(
        ['cargo', 'metadata', '--format-version', '1', '--locked'],
        cwd=os.path.join(ROOT, 'desktop'), capture_output=True, check=True, text=True, encoding='utf-8',
    ).stdout)
    packages = {p['id']: p for p in meta['packages']}
    nodes = {n['id']: n for n in meta['resolve']['nodes']}
    root = meta['resolve']['root']
    seen, stack = set(), [root]
    while stack:
        current = stack.pop()
        if current in seen:
            continue
        seen.add(current)
        for dep in nodes[current]['deps']:
            if any(kind['kind'] is None for kind in dep['dep_kinds']):
                stack.append(dep['pkg'])
    seen.discard(root)
    out = []
    for pid in sorted(seen, key=lambda i: (packages[i]['name'], packages[i]['version'])):
        p = packages[pid]
        directory = os.path.dirname(p['manifest_path'])
        files = {f: read(os.path.join(directory, f)) for f in os.listdir(directory)
                 if re.match(r'(LICEN[CS]E|COPYING|UNLICENSE|COPYRIGHT)', f, re.I) and os.path.isfile(os.path.join(directory, f))}
        notices = {f: read(os.path.join(directory, f)) for f in os.listdir(directory)
                   if re.match(r'NOTICE', f, re.I) and os.path.isfile(os.path.join(directory, f))}
        texts, spdx = [], []
        ids = choose(p['license'] or 'NOASSERTION')
        for license_id in ids:
            hint = FILE_HINTS.get(license_id)
            match = [f for f in sorted(files) if hint and re.search(hint, f, re.I)]
            if not match and len(files) == 1:
                match = list(files)
            if match:
                texts.append(files[match[0]])
                continue
            holders = ', '.join(a.split(' <')[0] for a in p.get('authors') or []) or f'the {p["name"]} developers'
            texts.append(f'Copyright (c) {holders}')
            spdx.append(license_id)
        texts += [f'{name}:\n\n{body}' for name, body in sorted(notices.items())]
        out.append({'name': f'{p["name"]} {p["version"]}', 'texts': texts, 'spdx': spdx, 'ids': ids})
    return out


def collect_go():
    """Fetches each module's license texts from pkg.go.dev and its NOTICE files from the proxy."""
    cache = json.loads(read(GO_CACHE)) if os.path.exists(GO_CACHE) else {}
    for line in read(GO_MODULES).split('\n'):
        if not line.strip() or line.startswith('#'):
            continue
        module = line.split()[0]
        if cache.get(module, {}).get('licenses'):
            continue
        path, version = module.rsplit('@', 1)
        licenses = page_licenses(path, version)
        if not licenses:
            licenses = [{'type': '', 'source': n, 'text': b} for n, b in zip_files(path, version, r'(LICEN[CS]E|COPYING)')]
        cache[module] = {'licenses': licenses, 'notices': dict(zip_files(path, version, r'NOTICE'))}
        print(module, len(licenses), sorted(cache[module]['notices']), flush=True)
        with open(GO_CACHE, 'w', encoding='utf-8') as f:
            json.dump(cache, f, indent=1, ensure_ascii=False)
        time.sleep(1)


def fetch(url, headers=None, method='GET'):
    request = urllib.request.Request(url, headers={'User-Agent': 'tabularr-notices', **(headers or {})}, method=method)
    for attempt in range(5):
        try:
            return urllib.request.urlopen(request, timeout=60)
        except urllib.error.HTTPError as error:
            if error.code == 404:
                return None
            time.sleep(10 * (attempt + 1))
    sys.exit(f'{url} kept failing')


def page_licenses(path, version):
    response = fetch(f'https://pkg.go.dev/{path}@{version}?tab=licenses')
    if response is None:
        return []
    body = response.read().decode('utf-8')
    found = []
    for m in re.finditer(r'<section class="License" id="lic-\d+">(.*?)</section>\s*<div class="License-source[^"]*">Source: ([^<]*)</div>', body, re.S):
        kind = re.search(r'<div id="#lic-\d+">(.*?)</div>', m.group(1), re.S)
        text = re.search(r'<pre class="License-contents">(.*?)</pre>', m.group(1), re.S)
        found.append({
            'type': html.unescape(kind.group(1)).strip() if kind else '',
            'source': html.unescape(m.group(2)).strip(),
            'text': html.unescape(text.group(1)) if text else '',
        })
    return found


class RangeFile(io.RawIOBase):
    """A remote zip read by HTTP ranges, so only its directory and the wanted files travel."""

    def __init__(self, url):
        self.url, self.pos = url, 0
        self.size = int(fetch(url, method='HEAD').headers['Content-Length'])

    def seekable(self):
        return True

    def readable(self):
        return True

    def tell(self):
        return self.pos

    def seek(self, offset, whence=0):
        self.pos = offset if whence == 0 else self.pos + offset if whence == 1 else self.size + offset
        return self.pos

    def readinto(self, buffer):
        if self.pos >= self.size or not len(buffer):
            return 0
        end = min(self.size, self.pos + len(buffer)) - 1
        data = fetch(self.url, {'Range': f'bytes={self.pos}-{end}'}).read()
        buffer[:len(data)] = data
        self.pos += len(data)
        return len(data)


def zip_files(path, version, pattern):
    escaped = re.sub(r'[A-Z]', lambda m: '!' + m.group(0).lower(), path)
    archive = zipfile.ZipFile(io.BufferedReader(RangeFile(f'https://proxy.golang.org/{escaped}/@v/{version}.zip'), buffer_size=65536))
    prefix = f'{path}@{version}/'
    names = [n for n in archive.namelist() if n.startswith(prefix) and '/' not in n[len(prefix):] and re.match(pattern, n[len(prefix):], re.I)]
    return [(n[len(prefix):], archive.read(n).decode('utf-8', 'replace')) for n in names]


def render():
    """The text of THIRD-PARTY-NOTICES.txt and the licenses of the spec's License tag."""
    data = json.loads(read(os.path.join(HERE, 'components.json')))
    frankenphp = json.loads(read(os.path.join(ROOT, 'deploy', 'frankenphp.json')))
    require_built_mac_runtime(frankenphp)
    for path in (GO_MODULES, GO_MODULES_LINUX):
        pinned = read(path).split('\n', 1)[0]
        if f'FrankenPHP {frankenphp["version"]}' not in pinned:
            sys.exit(f'{path} lists the modules of another FrankenPHP than the pinned {frankenphp["version"]}. Read README.md.')
    linux_modules = set(module_list(GO_MODULES_LINUX))
    stray = sorted(linux_modules - set(module_list(GO_MODULES)))
    if stray:
        sys.exit(f'{GO_MODULES_LINUX} names {", ".join(stray)}, which {GO_MODULES} does not. Read README.md.')

    notices = Notices()
    body = Notices()
    body.printed, body.appendix = notices.printed, notices.appendix
    number = 0
    rpm_ids = set()
    for section in data['sections']:
        number += 1
        body.section(number, section['title'], section['intro'])
        notices.index.append(body.index[-1])
        source = section.get('generated')
        rpm = section.get('rpm', False)
        if source == 'composer':
            for c in composer_packages():
                body.component(c)
                if rpm:
                    rpm_ids.update(terms(' AND '.join(choose(c['license'])), c['name']))
        elif source in ('go', 'cargo'):
            entries = go_entries() if source == 'go' else crate_entries()
            body.grouped(entries, 'Go module' if source == 'go' else 'crate')
            if rpm:
                for e in entries:
                    # The .rpm carries the Linux runtime alone, so a module only another platform links adds nothing.
                    if source == 'cargo' or e['name'] in linux_modules:
                        rpm_ids.update(terms(' AND '.join(e['ids']), e['name']))
        for c in section.get('components', []):
            body.component(c)
            if rpm and c.get('rpm', True):
                rpm_ids.update(component_terms(c))

    out = [data['title'], '=' * len(data['title']), '']
    for paragraph in data['intro']:
        out += [wrap(paragraph), '']
    out += ['Contents', ''] + notices.index + [f'  Appendix. License texts', '']
    out += body.parts
    out += [RULE, 'Appendix. License texts', RULE, '']
    out += [wrap('The canonical text of each license an entry above names without printing it. The copyright lines stand with each entry.'), '']
    for license_id in sorted(notices.appendix, key=str.lower):
        out += [THIN, license_id, THIN, '', spdx_text(license_id), '']
    text = '\n'.join(out).rstrip('\n') + '\n'
    return re.sub(r'[ \t]+\n', '\n', text), rpm_ids


def build():
    text, rpm_ids = render()
    with open(OUTPUT, 'w', encoding='utf-8', newline='\n') as f:
        f.write(text)
    print(f'wrote {os.path.relpath(OUTPUT, ROOT)}: {len(text.encode("utf-8"))} bytes, {text.count(chr(10))} lines')
    write_rpm_license(rpm_ids)


def check():
    """Compares both files with what build writes, and changes neither."""
    text, rpm_ids = render()
    differ = False
    for path, wanted in ((OUTPUT, text), (SPEC, rpm_spec(rpm_ids))):
        have = read(path)
        if have == wanted:
            continue
        differ = True
        name = os.path.relpath(path, ROOT).replace(os.sep, '/')
        diff = list(difflib.unified_diff(have.split('\n'), wanted.split('\n'), f'{name} as committed', f'{name} as build writes it', lineterm='', n=1))
        print(f'{name} is not what build writes. Change components.json or the other inputs, never the file, and run: python deploy/notices/build.py build')
        print('\n'.join(diff[:40]))
    if differ:
        sys.exit(1)
    print('THIRD-PARTY-NOTICES.txt and the License tag of deploy/rpm/tabularr.spec are what build writes.')


if __name__ == '__main__':
    command = sys.argv[1] if len(sys.argv) > 1 else ''
    if command == 'collect-go':
        collect_go()
    elif command == 'build':
        build()
    elif command == 'check':
        check()
    else:
        sys.exit(__doc__)
