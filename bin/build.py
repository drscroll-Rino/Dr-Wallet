#!/usr/bin/env python3
"""Build an installable plugin zip: compiles languages/*.po to .mo (no msgfmt needed) and packs the runtime files.

Usage: python3 bin/build.py [output_dir]   ->  <output_dir>/dr-wallet-<version>.zip
"""
import ast, os, re, struct, sys, zipfile

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
RUNTIME = ['dr-wallet.php', 'includes', 'assets', 'languages', 'README.md', 'CHANGELOG.md']


def parse_po(path):
    entries, cur, key = {}, {}, None
    def flush():
        if 'msgid' in cur and 'msgstr' in cur and cur['msgstr'] != '' and not cur.get('fuzzy'):
            entries[cur['msgid']] = cur['msgstr']
    with open(path, encoding='utf-8') as fh:
        for raw in fh:
            line = raw.strip()
            if not line:
                flush(); cur, key = {}, None; continue
            if line.startswith('#,') and 'fuzzy' in line:
                cur['fuzzy'] = True; continue
            if line.startswith('#'):
                continue
            m = re.match(r'^(msgid|msgstr)\s+(".*")$', line)
            if m:
                key = m.group(1); cur[key] = ast.literal_eval(m.group(2)); continue
            if line.startswith('"') and key:
                cur[key] += ast.literal_eval(line)
    flush()
    return entries


def write_mo(entries, path):
    keys = sorted(entries)
    ids = b''.join(k.encode('utf-8') + b'\0' for k in keys)
    strs = b''.join(entries[k].encode('utf-8') + b'\0' for k in keys)
    n = len(keys)
    ko, vo, off = [], [], 0
    for k in keys:
        b = k.encode('utf-8'); ko.append((len(b), off)); off += len(b) + 1
    off = 0
    for k in keys:
        b = entries[k].encode('utf-8'); vo.append((len(b), off)); off += len(b) + 1
    start_ids = 7 * 4 + 16 * n
    start_strs = start_ids + len(ids)
    out = struct.pack('Iiiiiii', 0x950412de, 0, n, 7 * 4, 7 * 4 + n * 8, 0, 0)
    out += b''.join(struct.pack('ii', l, o + start_ids) for l, o in ko)
    out += b''.join(struct.pack('ii', l, o + start_strs) for l, o in vo)
    with open(path, 'wb') as fh:
        fh.write(out + ids + strs)
    return n


def main():
    outdir = sys.argv[1] if len(sys.argv) > 1 else ROOT
    head = open(os.path.join(ROOT, 'dr-wallet.php'), encoding='utf-8').read()
    version = re.search(r'Version:\s*([0-9A-Za-z.\-]+)', head).group(1)
    for f in os.listdir(os.path.join(ROOT, 'languages')):
        if f.endswith('.po'):
            n = write_mo(parse_po(os.path.join(ROOT, 'languages', f)), os.path.join(ROOT, 'languages', f[:-3] + '.mo'))
            print('compiled', f, n, 'strings')
    zpath = os.path.join(outdir, 'dr-wallet-%s.zip' % version)
    with zipfile.ZipFile(zpath, 'w', zipfile.ZIP_DEFLATED) as z:
        for item in RUNTIME:
            p = os.path.join(ROOT, item)
            if os.path.isfile(p):
                z.write(p, 'dr-wallet/' + item)
                continue
            for d, _, files in os.walk(p):
                for f in sorted(files):
                    full = os.path.join(d, f)
                    z.write(full, 'dr-wallet/' + os.path.relpath(full, ROOT))
    print(zpath)


if __name__ == '__main__':
    main()
