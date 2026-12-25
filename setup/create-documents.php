<?php
/**
 * create-documents.php — Library's new pages are born from git.
 *
 * Design: claude-shared design/modx-page-births-skunkworks.md, sections 2 and 3. A page declared under
 * modx-estate's seat/births/ is created on this ground by MODx's own Resource/Create processor, found by
 * (context, URI) — never by id, never by alias alone.
 *
 * Fed to the PHP that can bootstrap MODx ON STDIN, the way the suites reach a containerised MODx:
 *
 *     php -- <MODX_ROOT> <payload.json> < setup/create-documents.php
 *
 * Arguments, not environment: `docker exec` carries none of the caller's environment (tests/lib.sh).
 * The payload is births.json with each entry's body inlined as "body":
 *
 *     [{"context": "worldview", "alias": "example-page", "parent": "worldview/notes" | 0,
 *       "pagetitle": "Example page", "template": "BaseTemplate", "published": 1, "hidemenu": 0,
 *       "body": "<p>…</p>"}]
 *
 * Output, one line per entry, for the deploy verb's log:
 *     exists <ctx>/<uri> (id N)[ DELETED]      nothing written
 *     created <ctx>/<uri> (id N)               born by Resource/Create, read back
 *     waiting <ctx>/<alias>: no context …      this ground has no such context yet; nothing written
 *     in place <ctx>/<uri> (id N)              a placement already true; nothing written
 *     placed <ctx>/<uri> (id N): parent A→B, menuindex X→Y
 *     moved <ctx>/<uri> -> <ctx2>/<uri> (id N): parent A→B   a move between contexts ("move_to")
 * A placement with "move_to": "<context>" moves the page to that context under a parent there; its id
 * and URI never change, and the URI must be free in the target (design claude-shared
 * design/library-public-essays-skunkworks.md section 2.2). A second run finds it in the target: `in place`.
 * Exit 0 when every entry exists or was created; 1 on a refusal (named on stderr); 2 on bad input.
 *
 * It creates and places and nothing else: no content update, no delete, no id of our choosing. A
 * PLACEMENT (design claude-shared design/modx-page-places-skunkworks.md) is an entry with a "place" key —
 * an existing page's URI — and any of "parent", "menuindex", "pagetitle", "menutitle", "longtitle"; it never
 * changes a URI (the alias is never written). Placements are
 * written after the births, and the touched contexts' caches refreshed (the verb's clear misses the
 * resource map). Every check runs before the first write, so a refusal writes nothing.
 */
define('MODX_API_MODE', true);

[, $root, $payloadPath] = $argv + [null, '', ''];
if (!$root || !is_file($root . '/index.php')) {
    fwrite(STDERR, "REFUSING: MODX_ROOT is " . var_export($root, true) . " and has no index.php\n");
    exit(2);
}
if (!$payloadPath || !is_readable($payloadPath)) {
    fwrite(STDERR, "REFUSING: the payload " . var_export($payloadPath, true) . " is not a readable file\n");
    exit(2);
}
$entries = json_decode((string) file_get_contents($payloadPath), true);
if (!is_array($entries) || ($entries && array_keys($entries) !== range(0, count($entries) - 1))) {
    fwrite(STDERR, "REFUSING: the payload is not a JSON list of entries\n");
    exit(2);
}

require_once $root . '/index.php';
$modx->initialize('mgr');
// The install's administrator: Resource/Create checks new_document, add_children, new_document_in_root
// and publish_document against the acting user, and a command line has none.
$modx->user = $modx->getObject(MODX\Revolution\modUser::class, ['sudo' => 1]);
if (!$modx->user) {
    fwrite(STDERR, "REFUSING: this install has no sudo user to create as\n");
    exit(1);
}

use MODX\Revolution\modResource;
use MODX\Revolution\modTemplate;
use MODX\Revolution\modDocument;

// The titles a placement may set (design modx-page-places section 2): never the alias, so never the URI.
const TITLE_FIELDS = ['pagetitle', 'menutitle', 'longtitle'];

/** The URI MODx would give this entry, from MODx's own getAliasPath (friendly_urls, suffixes, lowercasing). */
function uri_for($modx, array $fields): string
{
    $probe = $modx->newObject(modDocument::class);
    $probe->fromArray($fields);
    return (string) $probe->getAliasPath($fields['alias'], $fields);
}

// --- 1. every check before any write -------------------------------------------------------------
$refusals = [];
$waiting = [];  // entries whose context this ground does not have yet
$plan = [];       // [label, fields, uri]
$seen = [];       // "<ctx>/<uri>" => label
$places = [];     // [label, id, parent: null | int | ['pending' => "<ctx>/<uri>"], menuindex: null | int]
$movedTo = [];    // "<target ctx>/<uri>" => id, for each move planned so far: a later entry may name it as its parent
foreach ($entries as $i => $e) {
    // A PLACEMENT (design modx-page-places section 2): an existing page's parent and menu order. It has
    // no alias and no body; it is checked here with the births and written after them.
    if (is_array($e) && array_key_exists('place', $e)) {
        $label = '#' . ($i + 1) . ' place ' . (is_string($e['context'] ?? null) ? $e['context'] : '?') . '/'
            . (is_string($e['place']) ? $e['place'] : '?');
        if (!is_string($e['context'] ?? null) || $e['context'] === '' || !is_string($e['place']) || $e['place'] === '') {
            $refusals[] = "$label: 'context' and 'place' must be non-empty strings";
            continue;
        }
        $titles = array_intersect_key($e, array_flip(TITLE_FIELDS));
        if (!array_key_exists('parent', $e) && !array_key_exists('menuindex', $e) && !$titles) {
            $refusals[] = "$label: names no 'parent', 'menuindex' or title — nothing to place";
            continue;
        }
        foreach ($titles as $k => $v) {
            if (!is_string($v) || trim($v) === '') {
                $refusals[] = "$label: $k must be a non-empty string";
                continue 2;
            }
        }
        if (array_key_exists('menuindex', $e) && !is_int($e['menuindex'])) {
            $refusals[] = "$label: menuindex " . json_encode($e['menuindex']) . " is not an integer";
            continue;
        }
        if (!$modx->getObject(MODX\Revolution\modContext::class, ['key' => $e['context']])) {
            $waiting[] = "waiting place {$e['context']}/{$e['place']}: no context '{$e['context']}' on this ground yet";
            continue;
        }
        // A MOVE BETWEEN CONTEXTS (design claude-shared design/library-public-essays-skunkworks.md section
        // 2.2): "move_to" names the context the page goes to, and its parent must be a page of THAT context.
        // The page keeps its id and its URI; the URI must be free in the target.
        $moveTo = null;
        if (array_key_exists('move_to', $e)) {
            $moveTo = $e['move_to'];
            if (!is_string($moveTo) || $moveTo === '') {
                $refusals[] = "$label: move_to must be a non-empty string";
                continue;
            }
            if ($moveTo === $e['context']) {
                $refusals[] = "$label: move_to names the page's own context '$moveTo'";
                continue;
            }
            if (!array_key_exists('parent', $e)) {
                $refusals[] = "$label: a move names its parent in '$moveTo' (0 or '$moveTo/<uri>')";
                continue;
            }
            if (!$modx->getObject(MODX\Revolution\modContext::class, ['key' => $moveTo])) {
                $refusals[] = "$label: move_to '$moveTo' is no context on this ground";
                continue;
            }
        }
        $hit = $modx->getCollection(modResource::class, ['context_key' => $e['context'], 'uri' => $e['place'], 'deleted' => 0]);
        $bornHere = count($hit) === 0 && isset($seen["{$e['context']}/{$e['place']}"]);
        // Already moved (a second run): the page is found in the target by the same URI, and is placed there.
        $moved = false;
        if ($moveTo !== null && count($hit) === 0 && !$bornHere) {
            $hit = $modx->getCollection(modResource::class, ['context_key' => $moveTo, 'uri' => $e['place'], 'deleted' => 0]);
            $moved = count($hit) === 1;
        }
        if ($moveTo !== null && $bornHere) {
            $refusals[] = "$label: a page born in this run is born in its context, not moved";
            continue;
        }
        if (count($hit) !== 1 && !$bornHere) {
            $refusals[] = "$label: names " . count($hit) . " undeleted pages, not exactly one, and is no earlier entry";
            continue;
        }
        // The context the parent must belong to: the target of a move, else the page's own.
        $pageCtx = $moveTo ?? $e['context'];
        // A page born earlier in this payload is placed by its URI once it has an id; its checks run then.
        $row = $bornHere ? $modx->newObject(modDocument::class, ['id' => -1]) : reset($hit);
        $newParent = null;
        if (array_key_exists('parent', $e)) {
            $p = $e['parent'];
            if ($p === 0 || $p === '0') {
                $newParent = 0;
            } elseif (!is_string($p) || strpos($p, '/') === false) {
                $refusals[] = "$label: parent " . json_encode($p) . " is neither 0 nor '<context>/<uri>'";
                continue;
            } else {
                [$pctx, $puri] = explode('/', $p, 2);
                if ($pctx !== $pageCtx) {
                    $refusals[] = "$label: parent '$p' is not in '$pageCtx'";
                    continue;
                }
                $ph = $modx->getCollection(modResource::class, ['context_key' => $pctx, 'uri' => $puri, 'deleted' => 0]);
                if (count($ph) === 1) {
                    $newParent = (int) reset($ph)->get('id');
                } elseif (count($ph) === 0 && isset($movedTo["$pctx/$puri"])) {
                    // Moved into this context by an earlier entry of this payload (design claude-shared
                    // design/library-book-context-skunkworks.md section 2.2): a parent and its children
                    // move in one run. The row exists, so its id is known now and every check below runs.
                    $newParent = $movedTo["$pctx/$puri"];
                } elseif (count($ph) === 0 && isset($seen["$pctx/$puri"])) {
                    $newParent = ['pending' => "$pctx/$puri"];   // born earlier in this payload
                } else {
                    $refusals[] = "$label: parent '$p' names " . count($ph) . " undeleted pages and is no earlier entry";
                    continue;
                }
            }
            if ($newParent === (int) $row->get('id')) {
                $refusals[] = "$label: a page cannot be its own parent";
                continue;
            }
        }
        // Its address never moves: the URI under the new parent must be the URI it has now. A pending
        // parent is checked again at write time, with its real id.
        // A move computes the URI with the TARGET's context_key: modResource::save recomputes it with the
        // target's settings (use_alias_path, suffixes), so that is the URI the page would be given.
        if (is_int($newParent) && !$bornHere) {
            $f = $row->toArray();
            $f['parent'] = $newParent;
            $f['context_key'] = $pageCtx;
            if (uri_for($modx, $f) !== (string) $row->get('uri')) {
                $refusals[] = "$label: under parent $newParent" . ($moveTo !== null && !$moved ? " in '$moveTo'" : '')
                    . " its URI would become '" . uri_for($modx, $f)
                    . "', not '{$row->get('uri')}' — a placement never changes an address";
                continue;
            }
        }
        // The URI must be free in the target, deleted rows included (a page in the recycle bin holds it).
        if ($moveTo !== null && !$moved) {
            $taken = $modx->getObject(modResource::class, ['context_key' => $moveTo, 'uri' => (string) $row->get('uri')]);
            if ($taken) {
                $refusals[] = "$label: '{$row->get('uri')}' is already taken in '$moveTo' by id {$taken->get('id')}";
                continue;
            }
        }
        if ($moveTo !== null && !$moved) {
            $movedTo["$moveTo/{$row->get('uri')}"] = (int) $row->get('id');
        }
        $places[] = [$label, $bornHere ? ['pending' => "{$e['context']}/{$e['place']}"] : (int) $row->get('id'),
            $newParent, $e['menuindex'] ?? null, $titles, ($moveTo !== null && !$moved) ? $moveTo : null, $e['context']];
        continue;
    }
    $label = '#' . ($i + 1) . ' ' . ($e['context'] ?? '?') . '/' . ($e['alias'] ?? '?');
    foreach (['context', 'alias', 'pagetitle', 'template', 'body'] as $k) {
        if (!isset($e[$k]) || !is_string($e[$k]) || ($k !== 'body' && $e[$k] === '')) {
            $refusals[] = "$label: field '$k' is missing or not a string";
            continue 2;
        }
    }
    // A context this ground does not have yet is not a bad entry: a context is created on each ground
    // in turn (setup/11-add-context.py), and its pages are declared once, in git. The page WAITS — named,
    // nothing written for it — and is born by the first run after its context exists.
    if (!$modx->getObject(MODX\Revolution\modContext::class, ['key' => $e['context']])) {
        $waiting[] = "waiting {$e['context']}/{$e['alias']}: no context '{$e['context']}' on this ground yet";
        continue;
    }
    // The parent: 0, or "<context>/<uri>" naming exactly one undeleted page of THAT context. A string
    // handed to Resource/Create as `parent` would be taken for a context key and the page would land at
    // the root (Create.php:321-329), so it is resolved here, to an id.
    $parentId = 0;
    $parent = $e['parent'] ?? 0;
    if ($parent !== 0 && $parent !== '0') {
        if (!is_string($parent) || strpos($parent, '/') === false) {
            $refusals[] = "$label: parent " . json_encode($parent) . " is neither 0 nor '<context>/<uri>'";
            continue;
        }
        [$pctx, $puri] = explode('/', $parent, 2);
        if ($pctx !== $e['context']) {
            $refusals[] = "$label: parent '$parent' is in another context";
            continue;
        }
        $hit = $modx->getCollection(modResource::class, ['context_key' => $pctx, 'uri' => $puri, 'deleted' => 0]);
        if (count($hit) === 0) {
            // An earlier entry of this payload may be the parent; it has no id until it is born.
            $pending = $seen["$pctx/$puri"] ?? null;
            if ($pending === null) {
                $refusals[] = "$label: parent '$parent' is not an undeleted page here, nor an earlier entry";
                continue;
            }
            $parentId = ['pending' => "$pctx/$puri"];
        } elseif (count($hit) > 1) {
            $refusals[] = "$label: parent '$parent' names " . count($hit) . " pages";
            continue;
        } else {
            $parentId = (int) reset($hit)->get('id');
        }
    }
    $tpl = $modx->getCollection(modTemplate::class, ['templatename' => $e['template']]);
    if (count($tpl) !== 1) {
        $refusals[] = "$label: template '{$e['template']}' matches " . count($tpl) . " templates, not exactly one";
        continue;
    }
    $fields = [
        'context_key' => $e['context'],
        'class_key'   => modDocument::class,
        'alias'       => $e['alias'],
        'pagetitle'   => $e['pagetitle'],
        'template'    => (int) reset($tpl)->get('id'),
        'published'   => (int) ($e['published'] ?? 1),
        'hidemenu'    => (int) ($e['hidemenu'] ?? 0),
        'content'     => $e['body'],
        'parent'      => $parentId,
    ];
    // A pending parent's URI is computed when it is born; for the plan, compute against the root of the
    // context, then again at write time with the real parent.
    $uri = uri_for($modx, array_merge($fields, ['parent' => is_int($parentId) ? $parentId : 0]));
    $key = $e['context'] . '/' . $uri;
    if (isset($seen[$key]) && is_int($parentId)) {
        $refusals[] = "$label: URI '$key' is also entry {$seen[$key]}";
        continue;
    }
    $seen[$key] = $label;
    $plan[] = [$label, $fields, $uri];
}
if ($refusals) {
    foreach ($refusals as $r) fwrite(STDERR, "REFUSED $r\n");
    fwrite(STDERR, count($refusals) . " entr" . (count($refusals) === 1 ? 'y' : 'ies') . " refused — nothing was written\n");
    exit(1);
}
foreach ($waiting as $w) echo "$w\n";

// --- 2 and 3. exists, or born --------------------------------------------------------------------
$born = [];   // "<ctx>/<uri>" => id, for a parent born earlier in this run
foreach ($plan as [$label, $fields, $uri]) {
    if (is_array($fields['parent'])) {
        $fields['parent'] = $born[$fields['parent']['pending']]
            ?? (int) $modx->getObject(modResource::class, ['context_key' => $fields['context_key'],
                   'uri' => substr($fields['parent']['pending'], strlen($fields['context_key']) + 1)])->get('id');
        $uri = uri_for($modx, $fields);
    }
    $ctx = $fields['context_key'];
    // Deleted rows included: a page in the recycle bin holds its URI, and an undelete would collide.
    $have = $modx->getObject(modResource::class, ['context_key' => $ctx, 'uri' => $uri]);
    if ($have) {
        $born["$ctx/$uri"] = (int) $have->get('id');
        echo "exists $ctx/$uri (id {$have->get('id')})" . ($have->get('deleted') ? ' DELETED' : '') . "\n";
        continue;
    }
    $r = $modx->runProcessor('resource/create', $fields);
    if ($r->isError()) {
        $why = $r->getMessage();
        foreach ((array) $r->getFieldErrors() as $fe) $why .= ' ' . $fe->field . ': ' . $fe->message;
        fwrite(STDERR, "REFUSED $label: Resource/Create said: " . trim($why) . "\n");
        exit(1);
    }
    $id = (int) ($r->getObject()['id'] ?? 0);
    $row = $id ? $modx->getObject(modResource::class, $id) : null;
    if (!$row || (int) $row->get('published') !== $fields['published'] || $row->get('uri') !== $uri) {
        fwrite(STDERR, "REFUSED $label: born as id $id but read back " . ($row
            ? "published=" . $row->get('published') . " uri='" . $row->get('uri') . "'" : 'no row')
            . ", wanted published={$fields['published']} uri='$uri'\n");
        exit(1);
    }
    $born["$ctx/$uri"] = $id;
    echo "created $ctx/$uri (id $id)\n";
}

// --- 4. placements, after the births (design modx-page-places section 3) -------------------------
$touched = [];
foreach ($places as [$label, $id, $newParent, $mi, $titles, $moveTo, $fromCtx]) {
    if (is_array($id)) {   // born earlier in this run: now it has an id
        $id = $born[$id['pending']] ?? null;
        if ($id === null) {
            fwrite(STDERR, "REFUSED $label: the page was not born in this run\n");
            exit(1);
        }
    }
    $row = $modx->getObject(modResource::class, $id);
    $ctx = (string) $row->get('context_key');
    // MODx's save of a moved parent carries its children's context with it, so a child moved by a later
    // entry may already be in the target here; the line still names the context it came from.
    if ($moveTo !== null && $ctx === $moveTo) $ctx = $fromCtx;
    if (is_array($newParent)) {
        $pend = $newParent['pending'];
        $newParent = $born[$pend] ?? null;
        if ($newParent === null) {
            fwrite(STDERR, "REFUSED $label: its parent '$pend' was not born in this run\n");
            exit(1);
        }
    }
    // Checked again here with real ids (a page or parent born in this run had none at plan time).
    if ($newParent !== null) {
        if ($newParent === $id) {
            fwrite(STDERR, "REFUSED $label: a page cannot be its own parent\n");
            exit(1);
        }
        $f = $row->toArray();
        $f['parent'] = $newParent;
        if ($moveTo !== null) $f['context_key'] = $moveTo;
        if (uri_for($modx, $f) !== (string) $row->get('uri')) {
            fwrite(STDERR, "REFUSED $label: under parent $newParent its URI would change — a placement never changes an address\n");
            exit(1);
        }
    }
    // THE MOVE: context and parent together, through the object API, read back, both caches refreshed.
    if ($moveTo !== null) {
        $uri = (string) $row->get('uri');
        $oldParent = (int) $row->get('parent');
        $wantParent = $newParent ?? 0;
        $wantMi = $mi ?? (int) $row->get('menuindex');
        $row->set('context_key', $moveTo);
        $row->set('parent', $wantParent);
        $row->set('menuindex', $wantMi);
        foreach ($titles as $k => $v) $row->set($k, $v);
        $row->set('editedon', time());
        $row->set('editedby', 0);   // 0 = written from git, not in the manager (modx-estate seat/push.py)
        if (!$row->save()) {
            fwrite(STDERR, "REFUSED $label: MODx would not save the row\n");
            exit(1);
        }
        if ($wantParent) {
            $p = $modx->getObject(modResource::class, $wantParent);
            if ($p && !$p->get('isfolder')) { $p->set('isfolder', 1); $p->save(); }
        }
        $back = $modx->getObject(modResource::class, $id);
        if ((string) $back->get('context_key') !== $moveTo || (int) $back->get('parent') !== $wantParent
            || (string) $back->get('uri') !== $uri) {
            fwrite(STDERR, "REFUSED $label: read back context '{$back->get('context_key')}' parent={$back->get('parent')} uri='{$back->get('uri')}'\n");
            exit(1);
        }
        $touched[$ctx] = true;
        $touched[$moveTo] = true;
        echo "moved $ctx/$uri -> $moveTo/$uri (id $id): parent {$oldParent}→{$wantParent}\n";
        continue;
    }
    $oldParent = (int) $row->get('parent');
    $oldMi = (int) $row->get('menuindex');
    $wantParent = $newParent ?? $oldParent;
    $wantMi = $mi ?? $oldMi;
    $uri = (string) $row->get('uri');
    $titleChanges = [];
    foreach ($titles as $k => $v) {
        if ((string) $row->get($k) !== $v) $titleChanges[$k] = [(string) $row->get($k), $v];
    }
    if ($oldParent === $wantParent && $oldMi === $wantMi && !$titleChanges) {
        echo "in place $ctx/$uri (id $id)\n";
        continue;
    }
    $row->set('parent', $wantParent);
    $row->set('menuindex', $wantMi);
    foreach ($titleChanges as $k => [, $v]) $row->set($k, $v);
    $row->set('editedon', time());
    $row->set('editedby', 0);   // 0 = written from git, not in the manager (modx-estate seat/push.py)
    if (!$row->save()) {
        fwrite(STDERR, "REFUSED $label: MODx would not save the row\n");
        exit(1);
    }
    if ($wantParent) {   // as Resource/Create marks a parent that gains a child
        $p = $modx->getObject(modResource::class, $wantParent);
        if ($p && !$p->get('isfolder')) { $p->set('isfolder', 1); $p->save(); }
    }
    $back = $modx->getObject(modResource::class, $id);
    $titleBack = true;
    foreach ($titleChanges as $k => [, $v]) $titleBack = $titleBack && (string) $back->get($k) === $v;
    if ((int) $back->get('parent') !== $wantParent || (int) $back->get('menuindex') !== $wantMi || (string) $back->get('uri') !== $uri || !$titleBack) {
        fwrite(STDERR, "REFUSED $label: read back parent={$back->get('parent')} menuindex={$back->get('menuindex')} uri='{$back->get('uri')}'\n");
        exit(1);
    }
    $touched[$ctx] = true;
    $tl = '';
    foreach ($titleChanges as $k => [$o, $v]) $tl .= ", $k '$o'→'$v'";
    echo "placed $ctx/$uri (id $id): parent {$oldParent}→{$wantParent}, menuindex {$oldMi}→{$wantMi}$tl\n";
}
// Parent and menu order live in each context's cached resource map, which the verb's clear does not reach.
if ($touched) {
    // A moved page's rendered copy is cached under its old context; the resource partition goes too.
    $modx->cacheManager->refresh(['context_settings' => ['contexts' => array_keys($touched)],
        'resource' => ['contexts' => array_keys($touched)]]);
}
exit(0);
