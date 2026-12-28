/**
 * feedView — one page that shows any feed, picked by name.
 *
 * The owner, 2026-10-04: a hundred JSON outputs must not mean a hundred pages. So the layout travels
 * with the data — every feed is a SELF-DESCRIBING document (tableRenderer: title,
 * columns, rows or groups) — and this page only chooses which one to draw.
 *
 *   [[!feedView]]                  no ?feed=   the index: every feed's name, what it is, its address
 *                                  ?feed=NAME  that feed, drawn by tableRenderer from its own address
 *                                  ?atom=NAME  one atom: infra's feed `atom`, asked with name__ie=NAME,
 *                                              its tables drawn as they arrive
 *                                              (claude-shared design/atom-detail-skunkworks.md)
 *
 * THE READER NEVER SUPPLIES AN ADDRESS. ?feed= is a NAME, looked up in the index; a name the index
 * does not carry is refused. Taking a URL from the query string would let anyone make this server
 * fetch anything it can reach and print the answer.
 *
 * THE INDEX IS NOT LIBRARY'S. Its address is the system setting `feeds.index_url` (the estate
 * file), and the document there — {"feeds":[{"name","url","what"}]} — is owned by whoever publishes
 * it (census). Library keeps no list of its own, so a new feed needs no Library change.
 *
 * Every table it draws wears estate-top, estate-striped and estate-numbered (a row counter that
 * renumbers after a sort or filter) — the stripe and counter on the owner's word, 2026-10-04: a list cell runs many lines, and the row's one-line
 * cells belong at its top, not floating in its middle (the owner, 2026-10-04).
 *
 * Must be called uncached ([[!feedView]]): it reads the query string, and the feed it draws is
 * fetched at render time.
 */

// Brackets leave as entities: MODx parses a snippet's output again, and a tag in outside text would run.
$h = function ($v) { return strtr(htmlspecialchars(is_scalar($v) ? (string) $v : '', ENT_QUOTES, 'UTF-8'), ['[' => '&#91;', ']' => '&#93;']); };
$fail = function ($why) use ($h) {
    return '<p class="text-danger">feedView: ' . $h($why) . '</p>';
};

$indexUrl = trim((string) $modx->getOption('feeds.index_url', null, ''));
if ($indexUrl === '') {
    return $fail('this ground has no feeds.index_url, so there is no index to read');
}
if (!preg_match('#^https?://#i', $indexUrl)) {
    return $fail('feeds.index_url must be an http(s) address');
}

// One GET of an address the index or the estate file names, never one the reader typed. Returns the
// body, or a string saying what answered instead in $why.
$get = function (string $url, &$why) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT        => 5,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER     => ['Accept: application/json'],
    ]);
    $body   = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err    = curl_error($ch);
    curl_close($ch);
    if ($body === false || $status !== 200) {
        $why = 'answered ' . ($body === false ? "nothing ($err)" : "HTTP $status");
        return null;
    }
    return (string) $body;
};

$why  = '';
$body = $get($indexUrl, $why);
if ($body === null) {
    return $fail("the index at $indexUrl $why");
}
$index = json_decode((string) $body, true);
if (!is_array($index) || !isset($index['feeds']) || !is_array($index['feeds'])) {
    return $fail("the index at $indexUrl is not {\"feeds\":[...]}");
}

$feeds = [];
foreach ($index['feeds'] as $f) {
    if (is_array($f) && isset($f['name'], $f['url']) && is_scalar($f['name']) && is_scalar($f['url'])
        && (string) $f['name'] !== '' && preg_match('#^https?://#i', (string) $f['url'])) {
        $feeds[(string) $f['name']] = ['url' => (string) $f['url'], 'what' => is_scalar($f['what'] ?? null) ? (string) $f['what'] : '',
                                       'extra' => array_filter($f, function ($v, $k) {
                                           return !in_array($k, ['name', 'url', 'what'], true) && is_scalar($v);
                                       }, ARRAY_FILTER_USE_BOTH)];
    }
}

$here = $modx->makeUrl($modx->resource->get('id'), '', '', 'full');
$name = isset($_GET['feed']) && is_string($_GET['feed']) ? trim($_GET['feed']) : '';
// ?atom= is a NAME too, of a fixed shape; anything else is refused before any feed is read.
$atom   = isset($_GET['atom']) && is_string($_GET['atom']) ? trim($_GET['atom']) : '';
$atomOk = $atom !== '' && preg_match('/^[a-z0-9][a-z0-9._-]*$/', $atom) === 1;
if ($name !== '') {
    $atom = '';   // ?feed= wins: one page shows one thing
}

// ASKING THE ESTATE'S DOCUMENTS links out to Open WebUI, whose knowledge base "Estate documents" answers
// in its own window, not as a feed (claude-shared design/standard-tools.md section 6, "Lose").
// The address is the setting ai.url, infra's to derive (open-webui's production placement); with no
// such setting the line is absent. This page sends the reader's words nowhere.
$ai   = rtrim(trim((string) $modx->getOption('ai.url', null, '')), '/');
$form = function () use ($ai, $h) {
    if (!preg_match('#^https?://#i', $ai)) {
        return '';
    }
    return '<p class="mb-3">Ask the estate\'s documents in <a href="' . $h($ai . '/') . '" target="external">Open WebUI</a>:'
         . ' type <kbd>#</kbd> in its chat box and choose <em>Estate documents</em>.</p>';
};

// &part=`heading` — the page header for the page.feeds template: the same card pageTitle draws (its
// breadcrumbs, its menutitle band), whose title line and description name the feed on ?feed=<name>
// and are the page's own longtitle and introtext otherwise (the owner, 2026-10-04).
if (($part ?? '') === 'heading') {
    $res   = $modx->resource;
    $title = (string) $res->get('longtitle');
    $intro = (string) $res->get('introtext');
    if ($name !== '' && isset($feeds[$name])) {
        $title = $name;
        $intro = $feeds[$name]['what'];
    } elseif ($atom !== '' && $atomOk) {
        $title = $atom;
        $intro = 'What its developer declared, and where infra placed it';
    }
    // The body's call below runs after this one: it drops its own title from the table band, since
    // this header now names what is shown (the owner, 2026-10-04).
    $modx->setPlaceholder('feedView.heading', '1');
    return '[[$Crumbs]]'   // the same breadcrumbs pageTitle draws; MODx parses a snippet's output at once
         . '<div class="card mb-3 text-center">'
         // The way back to the list from one feed sits in the top line, at its left, so it
         // costs no height of its own (the owner, 2026-10-04).
         . '<div class="card-header bg-dark text-white position-relative">'
         . ($name !== '' || $atom !== '' ? '<a class="link-light position-absolute start-0 ms-3" href="' . $h($here) . '">&larr; All feeds</a>' : '')
         . $h($res->get('menutitle') ?: $res->get('pagetitle')) . '</div>'
         . '<div class="card-body bg-info">'
         . ($title !== '' ? '<h5 class="card-title fw-bold">' . $h($title) . '</h5>' : '')
         . ($intro !== '' ? '<p class="card-text fst-italic">' . $h($intro) . '</p>' : '')
         . '</div></div>';
}

$noTitle = $modx->getPlaceholder('feedView.heading') === '1' ? 1 : 0;

if ($atom !== '') {
    // ONE ATOM (claude-shared design/atom-detail-skunkworks.md 3): infra's feed `atom`, found by name in
    // the index and asked for this one atom with name__ie (exact; name= also matches longer names). Its
    // tables arrive built and are drawn as they arrive: the Library filters and reshapes nothing.
    if (!$atomOk) {
        return $form() . $fail('an atom name is lower-case letters, digits, dot, dash and underscore');
    }
    if (!isset($feeds['atom'])) {
        return $form() . $fail('the index has no feed named "atom"');
    }
    $url  = $feeds['atom']['url'];
    $url .= (strpos($url, '?') === false ? '?' : '&') . 'name__ie=' . rawurlencode($atom);
    $why  = '';
    $body = $get($url, $why);
    $doc  = $body === null ? null : json_decode($body, true);
    if (!is_array($doc)) {
        return $form() . $fail('the feed atom ' . ($body === null ? $why : 'is not JSON'));
    }
    if (!is_array($doc['tables'] ?? null) || $doc['tables'] === []) {
        return $form() . $fail("no feed knows an atom named \"$atom\"");
    }
    return $form() . $modx->runSnippet('tableRenderer', ['json' => $body, 'feedBase' => $here,
                                                       'class' => 'estate-top estate-striped estate-sort estate-filter']);
}

if ($name === '') {
    // The index, itself drawn as a self-describing document, so it looks like every feed.
    // EVERY FIELD THE INDEX CARRIES IS SHOWN (the owner, 2026-10-04: "i thought you show all columns").
    // name, what and url have their places; any other plain field the index publishes — today
    // census's `count` — becomes a column of its own, in the order the index first uses it,
    // blank for a feed that does not carry it. A new field needs no change here.
    $extraKeys = [];
    foreach ($feeds as $f) {
        foreach (array_keys($f['extra']) as $k) {
            if (!in_array($k, $extraKeys, true)) { $extraKeys[] = $k; }
        }
    }
    $labels = ['count' => 'Items'];
    $rows = [];
    foreach ($feeds as $n => $f) {
        $row = [
            'name' => $n,
            'what' => $f['what'],
            'url'  => $f['url'],
        ];
        foreach ($extraKeys as $k) { $row['x_' . $k] = $f['extra'][$k] ?? ''; }
        $rows[] = $row;
    }
    $cols = [
        // The feed mark opens the feed; its tooltip is the address (the owner, 2026-10-04: the address is
        // a detail once the viewer draws any feed by name, so it is no longer a column of its own).
        ['key' => 'name', 'label' => 'Feed', 'type' => 'feed', 'href' => 'url'],
        ['key' => 'what', 'label' => 'What it is'],
    ];
    foreach ($extraKeys as $k) {
        $cols[] = ['key' => 'x_' . $k, 'label' => $labels[$k] ?? ucfirst(str_replace('_', ' ', $k))];
    }
    $doc = ['title' => $noTitle ? '' : 'Feeds', 'columns' => $cols, 'rows' => $rows];
    return $form() . $modx->runSnippet('tableRenderer', ['json' => json_encode($doc), 'feedBase' => $here,
                                               'class' => 'estate-fit estate-top estate-striped estate-numbered estate-sort estate-filter']);
}

if (!isset($feeds[$name])) {
    return $form() . $fail("the index has no feed named \"$name\"");
}
// No source line under the table (the owner, 2026-10-04): the address is a detail once the viewer draws
// any feed by name; it is the feed mark's tooltip on the list.
// The way to ask the documents on every Feeds view, not only the list (the owner, 2026-10-04).
return $form() . $modx->runSnippet('tableRenderer', ['url' => $feeds[$name]['url'], 'feedBase' => $here, 'noTitle' => $noTitle,
                                           'class' => 'estate-top estate-striped estate-numbered estate-sort estate-filter']);
