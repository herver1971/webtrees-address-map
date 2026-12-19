#!/usr/bin/env python3
"""Regenerate resources/lang/messages.pot from the source code, and add new messages (untranslated) to every .po.

Usage: python3 tools/update-translations.py   (from the module folder)
"""
import glob
import os
import re

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
LANG = os.path.join(ROOT, 'resources', 'lang')


def messages():
    singles, plurals = [], []
    files = glob.glob(os.path.join(ROOT, 'src', '*.php')) + glob.glob(os.path.join(ROOT, 'resources', 'views', '*.phtml'))
    for f in sorted(files):
        text = open(f, encoding='utf-8').read()
        for m in re.finditer(r"I18N::translate\(\s*'((?:[^'\\]|\\.)*)'", text):
            singles.append(m.group(1).replace("\\'", "'"))
        for m in re.finditer(r"I18N::plural\(\s*'((?:[^'\\]|\\.)*)'\s*,\s*'((?:[^'\\]|\\.)*)'", text):
            plurals.append((m.group(1).replace("\\'", "'"), m.group(2).replace("\\'", "'")))
    return list(dict.fromkeys(singles)), list(dict.fromkeys(plurals))


def quote(s):
    return '"' + s.replace('\\', '\\\\').replace('"', '\\"') + '"'


def unquote(s):
    return s[1:-1].replace('\\"', '"').replace('\\\\', '\\')


def read_po(path):
    """Return ({msgid: msgstr}, {(msgid, msgid_plural): [msgstr0, msgstr1, ...]}, header lines)."""
    singles, plurals, header = {}, {}, []
    entry = {}
    lines = open(path, encoding='utf-8').read().split('\n') + ['']
    for line in lines:
        if line.startswith('msgid_plural '):
            entry['plural'] = unquote(line[13:])
        elif line.startswith('msgid '):
            entry = {'id': unquote(line[6:])}
        elif line.startswith('msgstr['):
            entry.setdefault('strs', []).append(unquote(line.split(' ', 1)[1]))
        elif line.startswith('msgstr '):
            entry['str'] = unquote(line[7:])
        elif line.startswith('"') and entry.get('id') == '':
            header.append(line)
        elif line == '' and entry:
            if entry.get('id') == '':
                pass
            elif 'plural' in entry:
                plurals[(entry['id'], entry['plural'])] = entry.get('strs', [])
            else:
                singles[entry['id']] = entry.get('str', '')
            entry = {}
    return singles, plurals, header


def write_po(path, header, singles, plurals, tr_s, tr_p, nplurals):
    out = ['msgid ""', 'msgstr ""'] + header + ['']
    for s in singles:
        out += ['msgid ' + quote(s), 'msgstr ' + quote(tr_s.get(s, '')), '']
    for a, b in plurals:
        strs = tr_p.get((a, b), [])
        out += ['msgid ' + quote(a), 'msgid_plural ' + quote(b)]
        out += ['msgstr[%d] %s' % (i, quote(strs[i] if i < len(strs) else '')) for i in range(nplurals)]
        out += ['']
    open(path, 'w', encoding='utf-8').write('\n'.join(out))


def main():
    singles, plurals = messages()
    pot_header = ['"Project-Id-Version: webtrees-address-map\\n"', '"MIME-Version: 1.0\\n"',
                  '"Content-Type: text/plain; charset=UTF-8\\n"', '"Content-Transfer-Encoding: 8bit\\n"',
                  '"Plural-Forms: nplurals=INTEGER; plural=EXPRESSION;\\n"']
    write_po(os.path.join(LANG, 'messages.pot'), pot_header, singles, plurals, {}, {}, 2)
    for po in sorted(glob.glob(os.path.join(LANG, '*.po'))):
        tr_s, tr_p, header = read_po(po)
        m = re.search(r'nplurals=(\d+)', ' '.join(header))
        write_po(po, header, singles, plurals, tr_s, tr_p, int(m.group(1)) if m else 2)
        missing = [s for s in singles if not tr_s.get(s)] + [p for p in plurals if not any(tr_p.get(p, []))]
        print('%s: %d messages, %d untranslated' % (os.path.basename(po), len(singles) + len(plurals), len(missing)))


if __name__ == '__main__':
    main()
