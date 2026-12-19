#!/usr/bin/env python3
"""ost-workflow-web generator (deterministic). Reads ONLY `git show <V1>:<path>` (never a working tree), applies a
whitelist + mechanical rewrite + asserted patches, copies the hand-maintained overlay, writes the plugin tree.
usage: gen.py <git-repo> <out-dir>      env V1=<commit> (default 60ad13e)"""
import os, re, subprocess, sys, pathlib

REPO, OUT = sys.argv[1], pathlib.Path(sys.argv[2])
HERE = pathlib.Path(__file__).resolve().parent
V1 = os.environ.get('V1', '60ad13e')
V1FULL = subprocess.check_output(['git', '-C', REPO, 'rev-parse', V1 + '^{commit}']).decode().strip()
SRC = 'ost-workflow/lib/OstWorkflow/'
WEB_VERSION = re.search(r"'version'\s*=>\s*'([^']+)'", (HERE / 'overlay' / 'plugin.php').read_text()).group(1)   # single source of the plugin version

LIB = ['ApiError', 'Attachments', 'Build', 'Contacts', 'Directory', 'Documents', 'Emitter', 'Idempotency', 'Pipeline',
       'Policy', 'Request', 'Res', 'Router', 'Runtime', 'Store', 'Stream', 'Threading', 'Throttle', 'Ticketing', 'Time']
# Matching is a library used by Users/Orgs; it is NOT in Router::HANDLERS (no match/* route in Web).
HND = ['Catalogs', 'Documents', 'Files', 'Forms', 'Lists', 'Matching', 'Me', 'Meta', 'Orgs', 'Sync', 'Tasks', 'Tickets', 'Threads', 'Users']
WEB_HANDLERS = ['Meta', 'Session', 'Me', 'Catalogs', 'Forms', 'Lists', 'Tickets', 'Threads', 'Documents', 'Files',
                'Tasks', 'Users', 'Orgs', 'Sync']

def show(path):
    return subprocess.check_output(['git', '-C', REPO, 'show', V1FULL + ':' + path]).decode()

def rewrite(s):
    s = s.replace('namespace OstWorkflow\\Handlers;', 'namespace OstWorkflowWeb\\Handlers;')
    s = s.replace('namespace OstWorkflow;', 'namespace OstWorkflowWeb;')
    s = s.replace('OstWorkflow\\', 'OstWorkflowWeb\\').replace('\\OstWorkflowConfig', '\\OstWorkflowWebConfig')
    s = s.replace('workflow_idempotency', 'workflow_web_ledger').replace('[ost-workflow]', '[ost-workflow-web]')
    return s

# (old, new, expected_count). Any mismatch aborts: V1 drift or an incomplete patch must never go unnoticed.
CURSOR = [('Token::b64', 'Cursor::b64', None), ('Token::unb64', 'Cursor::unb64', None)]
CLIENTIP = [('RateLimit::ip(', 'ClientIp::get(', None)]
PATCH = {
    'ApiError.php': [("        'two_factor_required'     => 403,\n", "        'two_factor_required'     => 403,\n        'csrf_invalid'            => 403,\n", 1)],
    'Ticketing.php': CURSOR,
    'Contacts.php': CURSOR,
    'Threading.php': CLIENTIP,
    'Handlers/Threads.php': CLIENTIP + [('use OstWorkflowWeb\\RateLimit;', 'use OstWorkflowWeb\\ClientIp;', 1),
                                       ('is the outward effect a stolen token could', 'is the outward effect a hijacked session could', 1)],
    'Handlers/Tasks.php': CURSOR + CLIENTIP + [('use OstWorkflowWeb\\RateLimit;', 'use OstWorkflowWeb\\ClientIp;', 1),
                                              ('use OstWorkflowWeb\\Token;', 'use OstWorkflowWeb\\Cursor;', 1)],
    'Handlers/Sync.php': CURSOR + [('use OstWorkflowWeb\\Token;', 'use OstWorkflowWeb\\Cursor;', 1)],
    'Build.php': [("const VERSION = '0.1';", "const VERSION = '@WEB_VERSION@';", 1)],
    'Idempotency.php': [("static function marker($key) { return 'wf:' . substr($key, 0, 37); }",
                         "// Adoption marker (ticket.source_extra, varchar(40)): 'wfw:' + 36 hex of sha256(staff_id:key). Per agent AND per full key, so long keys\n"
                         "    // that share a prefix, or two agents using the same key, can never adopt each other's ticket (V1 truncated the raw key).\n"
                         "    static function marker($staffId, $key) { return 'wfw:' . substr(hash('sha256', (int) $staffId . ':' . $key), 0, 36); }", 1),
                        ("source_extra = 'wf:<key>'", "source_extra = 'wfw:<hash(staff_id:key)>'", 1),
                        ("self::marker($key)", "self::marker($req->staff->getId(), $key)", 1)],
    'Handlers/Tickets.php': [("marker source_extra=wf:<key>", "marker source_extra=wfw:<hash(staff_id:key)>", 1),
                             ("Idempotency::marker($req->idemKey)", "Idempotency::marker($staff->getId(), $req->idemKey)", 1)],
    'Handlers/Matching.php': [("/^wf:[A-Za-z0-9-]{8,37}$/", "/^wfw:[0-9a-f]{36}$/", 1), ("must look like wf:<uuid>", "must look like wfw:<36 hex> (library only: no route reaches it in the web plugin)", 1)],
    'Handlers/Files.php': [("'Cache-Control'           => 'private, max-age=86400',", "'Cache-Control'           => 'no-store',", 1),
                           (" * and Bearer-authenticated download with ACL and thumbnails.", " * and session-authenticated download with ACL and thumbnails (never cached by the browser: shared workstations).", 1)],
    'Handlers/Me.php': [("so a stolen token could turn", "so a hijacked session could turn", 1)],
    'Throttle.php': [("what a stolen token can do in bulk", "what a hijacked session can do in bulk", 1)],
    'Directory.php': [("so a stolen token of a normal agent", "so a hijacked session of a normal agent", 1)],
    'Request.php': [("    public $tokenId;\n", "", 1)],
    'Store.php': [(" * token revocation and login throttling. Never the source of truth for\n", " * throttling. Never the source of truth for\n", 1),
                  (" *        'revoked'   revoked token, idem_key = jti, expires = token exp\n", "", 1),
                  (" *        'tokgen'    per-agent token generation, counter = generation\n *        'ratelimit' idem_key = 'rl:<hash>', counter = failures, lease_until = lockout end\n",
                   " *        (ost-workflow-web uses only 'idem', 'file', 'doc' and 'throttle'; the V1 token/login kinds do not exist here)\n", 1)],
}

def patch(rel, s):
    for old, new, n in PATCH.get(rel, []):
        c = s.count(old)
        if n == 0 and c == 0: continue   # optional (comment-only) patch
        if c == 0 or (n is not None and c != n):
            sys.exit('PATCH MISMATCH %s: %r expected %s found %d' % (rel, old, n, c))
        s = s.replace(old, new.replace('@WEB_VERSION@', WEB_VERSION))
    return s

def emit(rel, text, generated=True):
    p = OUT / rel
    p.parent.mkdir(parents=True, exist_ok=True)
    if generated:
        assert text.startswith('<?php\n'), rel
        text = '<?php\n// GENERATED by tools/gen-from-v1.sh from ost-workflow@%s - do not edit; change the generator or tools/overlay/.\n' % V1FULL[:12] + text[6:]
    p.write_text(text)

import shutil
if OUT.exists(): shutil.rmtree(OUT)
OUT.mkdir(parents=True)

for c in LIB:
    emit('lib/OstWorkflowWeb/%s.php' % c, patch(c + '.php', rewrite(show(SRC + c + '.php'))))
for h in HND:
    emit('lib/OstWorkflowWeb/Handlers/%s.php' % h, patch('Handlers/%s.php' % h, rewrite(show(SRC + 'Handlers/' + h + '.php'))))

# Router: the Web handler list (match order).
p = OUT / 'lib/OstWorkflowWeb/Router.php'; s = p.read_text()
new = 'const HANDLERS = [\n' + ''.join('        Handlers\\%s::class,\n' % h for h in WEB_HANDLERS) + '    ];'
s, n = re.subn(r'const HANDLERS = \[.*?\n    \];', lambda m: new, s, flags=re.S)
assert n == 1, 'Router::HANDLERS not found'
p.write_text(s)
# Pipeline: the cacheable list references only handlers that exist in Web (all do).

# Overlay (hand-maintained deltas).
for f in sorted((HERE / 'overlay').rglob('*')):
    if f.is_file():
        rel = f.relative_to(HERE / 'overlay')
        d = OUT / rel; d.parent.mkdir(parents=True, exist_ok=True); shutil.copyfile(f, d)

(OUT / 'GENERATED-FROM').write_text('ost-workflow@%s\n' % V1FULL)
