#!/usr/bin/env python3
"""Helper deploy (dipakai .github/workflows/deploy.yml dan bisa diuji lokal).

Subcommand:
  filter  --exclude FILE --root DIR        -> cetak file (relatif) di DIR yang LOLOS exclude
  compare --local MD5 --remote MD5 --out D -> tulis D/new.txt, D/changed.txt, D/unchanged.txt
  extra   --exclude FILE --repo LIST --server LIST
                                           -> cetak file yang ada di server tapi tidak ada di repo
                                              (setelah exclude diterapkan; info saja)

Semantik pola exclude (subset rsync):
  /a/b     anchored ke root proyek; cocok dengan path itu atau salah satu folder induknya
  /a/      hanya folder: cocok bila 'a' adalah folder induk path
  nama     tanpa '/': cocok dengan nama file ATAU nama folder di level mana pun
  * dan ? tidak melewati '/'.
"""
import argparse
import os
import re
import sys


def glob_to_regex(pat):
    out = ''
    for ch in pat:
        if ch == '*':
            out += '[^/]*'
        elif ch == '?':
            out += '[^/]'
        else:
            out += re.escape(ch)
    return re.compile('^' + out + '$')


def load_patterns(path):
    pats = []
    with open(path, encoding='utf-8') as fh:
        for raw in fh:
            line = raw.strip()
            if not line or line.startswith('#'):
                continue
            dir_only = line.endswith('/')
            body = line.rstrip('/')
            anchored = body.startswith('/')
            body = body.lstrip('/')
            if not anchored and '/' in body:
                anchored = True  # pola bertingkat diperlakukan relatif root
            pats.append((anchored, dir_only, glob_to_regex(body), len(body.split('/'))))
    return pats


def excluded(rel, pats):
    parts = rel.split('/')
    for anchored, dir_only, rx, n_parts in pats:
        if anchored:
            # cocokkan prefix sepanjang jumlah segmen pola
            if len(parts) < n_parts:
                continue
            prefix = '/'.join(parts[:n_parts])
            is_dir = n_parts < len(parts)
            if rx.match(prefix) and (is_dir or not dir_only):
                return True
        else:
            for i, comp in enumerate(parts):
                is_dir = i < len(parts) - 1
                if rx.match(comp) and (is_dir or not dir_only):
                    return True
    return False


def out_lines(lines):
    # selalu LF (juga di Windows) agar cocok dengan tar -T / xargs
    sys.stdout.buffer.write(''.join(l + '\n' for l in lines).encode('utf-8', 'surrogateescape'))
    sys.stdout.flush()


def check_name(rel):
    if '\n' in rel or '\\' in rel or rel.startswith('-'):
        sys.exit('Nama file tidak didukung untuk deploy: %r' % rel)


def cmd_filter(a):
    pats = load_patterns(a.exclude)
    files = []
    for base, dirs, names in os.walk(a.root):
        dirs.sort()
        for n in dirs + names:
            full = os.path.join(base, n)
            if os.path.islink(full):
                rel = os.path.relpath(full, a.root).replace(os.sep, '/')
                sys.stderr.write('ERROR: symlink tidak didukung untuk deploy: %s\n' % rel)
                sys.exit(1)
        for n in sorted(names):
            full = os.path.join(base, n)
            rel = os.path.relpath(full, a.root).replace(os.sep, '/')
            if not excluded(rel, pats):
                check_name(rel)
                files.append(rel)
    out_lines(files)


def read_md5(path):
    res = {}
    with open(path, encoding='utf-8', errors='surrogateescape') as fh:
        for line in fh:
            line = line.rstrip('\n')
            if not line:
                continue
            h, p = line[:32], line[34:]
            if p.startswith('./'):
                p = p[2:]
            res[p] = h
    return res


def cmd_compare(a):
    local, remote = read_md5(a.local), read_md5(a.remote)
    if a.only:
        with open(a.only, encoding='utf-8') as fh:
            keep = {l.rstrip('\n') for l in fh if l.strip()}
        local = {p: h for p, h in local.items() if p in keep}
    new = sorted(p for p in local if p not in remote)
    changed = sorted(p for p in local if p in remote and remote[p] != local[p])
    same = sorted(p for p in local if p in remote and remote[p] == local[p])
    os.makedirs(a.out, exist_ok=True)
    for name, lst in (('new.txt', new), ('changed.txt', changed), ('unchanged.txt', same)):
        with open(os.path.join(a.out, name), 'w', encoding='utf-8', newline='\n') as fh:
            fh.write(''.join(p + '\n' for p in lst))
    print('BARU=%d BERUBAH=%d SAMA=%d' % (len(new), len(changed), len(same)))


def cmd_extra(a):
    pats = load_patterns(a.exclude)
    with open(a.repo, encoding='utf-8') as fh:
        repo = {l.rstrip('\n') for l in fh if l.strip()}
    out = []
    with open(a.server, encoding='utf-8', errors='surrogateescape') as fh:
        for l in fh:
            p = l.rstrip('\n')
            if p.startswith('./'):
                p = p[2:]
            if p and p not in repo and not excluded(p, pats):
                out.append(p)
    out_lines(sorted(out))


def main():
    ap = argparse.ArgumentParser()
    sp = ap.add_subparsers(dest='cmd', required=True)
    f = sp.add_parser('filter'); f.add_argument('--exclude', required=True); f.add_argument('--root', required=True)
    c = sp.add_parser('compare'); c.add_argument('--local', required=True); c.add_argument('--remote', required=True); c.add_argument('--out', required=True); c.add_argument('--only')
    e = sp.add_parser('extra'); e.add_argument('--exclude', required=True); e.add_argument('--repo', required=True); e.add_argument('--server', required=True)
    a = ap.parse_args()
    {'filter': cmd_filter, 'compare': cmd_compare, 'extra': cmd_extra}[a.cmd](a)


if __name__ == '__main__':
    main()
