#!/usr/bin/env python3
"""seed-without-passwords.py — take the password hashes out of a MODx dump's user rows.

A seed is committed, and a committed hash can be attacked offline by whoever reads the repository. People sign in at
the door and MODx's own password sign-in is closed (common/plugins/adminDoor), so no installation needs the hashes.
The users themselves stay: groups, page ownership and the door's admission are bound to them.

    python3 setup/seed-without-passwords.py <in.sql|in.sql.gz> <out>     writes the same dump, those columns empty
    python3 setup/seed-without-passwords.py --check <in>                 exits 1 when a user row still holds one

It refuses a dump whose user rows it cannot read, rather than passing it on as clean.
"""
import gzip, re, sys

TABLE = 'modx_users'
BLANK = ('password', 'cachepwd', 'salt', 'session_stale')
FIELD = re.compile(rb"\s*('(?:[^'\\]|\\.|'')*'|[^,()']+)\s*", re.S)


def rows(text, at):
    """Yield (start, end) of each field of each row from `at` to the statement's end."""
    while True:
        while text[at:at + 1] in b'\n ,' and at < len(text):
            at += 1
        if text[at:at + 1] == b';':
            return
        if text[at:at + 1] != b'(':
            raise SystemExit(f'seed-without-passwords: cannot read a row of {TABLE} at byte {at}; nothing written')
        fields, at = [], at + 1
        while True:
            m = FIELD.match(text, at)
            if not m:
                raise SystemExit(f'seed-without-passwords: cannot read a field of {TABLE} at byte {at}; nothing written')
            fields.append(m.span(1)); at = m.end()
            if text[at:at + 1] == b')':
                at += 1
                break
            at += 1
        yield fields


def clean(text):
    """(the dump with the columns empty, user rows seen, values taken out)"""
    made = re.search(rb'^CREATE TABLE `' + TABLE.encode() + rb'` \((.*?)^\)', text, re.S | re.M)
    if not made:
        raise SystemExit(f'seed-without-passwords: the dump makes no table {TABLE}; nothing written')
    columns = [c.decode() for c in re.findall(rb'^\s+`(\w+)`', made[1], re.M)]
    if 'password' not in columns:
        raise SystemExit(f'seed-without-passwords: {TABLE} has no column password; nothing written')
    places = [columns.index(c) for c in BLANK if c in columns]
    cuts, seen = [], 0
    for m in re.finditer(rb'^INSERT INTO `' + TABLE.encode() + rb'` (?:\([^)]*\) )?VALUES', text, re.M):
        for fields in rows(text, m.end()):
            if len(fields) != len(columns):
                raise SystemExit(f'seed-without-passwords: a row of {TABLE} has {len(fields)} fields, not {len(columns)}; nothing written')
            seen += 1
            cuts += [fields[p] for p in places if text[slice(*fields[p])] not in (b"''", b'NULL')]
    out, last = [], 0
    for a, b in sorted(cuts):
        out += [text[last:a], b"''"]; last = b
    return b''.join(out) + text[last:], seen, len(cuts)


def read(path):
    data = open(path, 'rb').read()
    return gzip.decompress(data) if data[:2] == b'\x1f\x8b' else data


if __name__ == '__main__':
    if len(sys.argv) != 3:
        raise SystemExit(__doc__)
    if sys.argv[1] == '--check':
        _, seen, found = clean(read(sys.argv[2]))
        print(f'{seen} user rows, {found} password values')
        raise SystemExit(1 if found or not seen else 0)
    text, seen, found = clean(read(sys.argv[1]))
    if not seen:
        raise SystemExit('seed-without-passwords: the dump holds no user row; nothing written')
    if clean(text)[2]:
        raise SystemExit('seed-without-passwords: a value is still there; nothing written')
    with open(sys.argv[2], 'wb') as f:
        f.write(gzip.compress(text, mtime=0) if sys.argv[2].endswith('.gz') else text)
    print(f'{seen} user rows, {found} password values taken out')
