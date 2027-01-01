/**
 * askPage: a reader asks about this page, and is answered from it and the pages it links to.
 *
 *   [[!askPage]]     the box; the answers appear under it, and a question may lean on the one before
 *
 * The box posts to the page's own address with the header X-Ask, and this snippet passes the question to the estate search's
 * /v1/talk (beside the /v1/ask named by the setting `modxsearch.ask_url`) with the page's own context and id.
 *
 * AS THE READER, as folderSearch does: the reader's access token is exchanged at the door for one addressed to the search. The door
 * refuses a token that is not good, and then nothing is asked.
 *
 * THE WORDS ARE THE READER'S OWN. The question travels in the request's body, never in an address, because servers write addresses
 * down. The talk is held by the open page alone and is written nowhere.
 *
 * LET IN, AND NOT SIGNED IN HERE. MODx shows a page to whoever is signed in to the manager on the same address, also when their sign-in
 * to this site has ended. The box cannot ask for them, so a button to the door stands in its place; the door knows them and sends them
 * straight back.
 *
 * No box where there is no search, and none on a site open to everyone, whose readers never sign in.
 * Must be called uncached ([[!askPage]]): it reads the session.
 */
$askUrl = trim((string) $modx->getOption('modxsearch.ask_url', null, ''));
if (!preg_match('#^https?://.+/v1/ask$#i', $askUrl) || (int) $modx->getOption('protected_page', null, 0) === 0) {
    return '';
}
$askHost = strtolower((string) parse_url($askUrl, PHP_URL_HOST));
$zone    = strtolower(trim((string) $modx->getOption('estate.internal_zone', null, '')));
if (!preg_match('#^https://#i', $askUrl) && !in_array($askHost, ['127.0.0.1', '::1', 'localhost'], true)
    && ($zone === '' || substr($askHost, -strlen($zone)) !== $zone)) {
    $modx->log(modX::LOG_LEVEL_ERROR, "askPage: refusing to present a bearer credential in clear text to $askUrl");
    return '';
}
$ctxKey = $modx->context ? (string) $modx->context->get('key') : '';
$site   = rtrim((string) $modx->getOption('site_url'), '/') . '/';

$isIn    = $modx->user && $ctxKey !== '' && $modx->user->isAuthenticated($ctxKey);
$loginId = (int) $modx->getOption('login_page', null, 0);
$path    = (string) ($_SERVER['REQUEST_URI'] ?? '/');
if ($path === '' || $path[0] !== '/' || strpos($path, '//') === 0) { $path = '/'; }   // this site only, as unauthorizedNotice does
$signIn  = $loginId > 0 ? (string) $modx->makeUrl($loginId, '', ['returnUrl' => $path], 'full') : '';

// ---- a question: answered as JSON, and the page is not drawn ------------------------------------
// The header cannot be sent by another site's form, so no other site can ask in the reader's name.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_SERVER['HTTP_X_ASK'] ?? '') === '1') {
    $reply = function (int $status, array $data) {
        while (ob_get_level() > 0) { ob_end_clean(); }
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    };
    if (!$isIn) {
        $reply(401, ['error' => 'Your sign-in to this site has ended.', 'sign_in' => $signIn]);
    }
    $in = json_decode((string) file_get_contents('php://input', false, null, 0, 60000), true);
    $question = is_array($in) && is_string($in['question'] ?? null) ? trim($in['question']) : '';
    if ($question === '') {
        $reply(400, ['error' => 'Write a question first.']);
    }
    require_once rtrim(MODX_CORE_PATH, '/') . '/components/pustak/lib/SsoConfig.php';
    require_once rtrim(MODX_CORE_PATH, '/') . '/components/pustak/lib/Trace.php';
    $token = SsoConfig::forContext($modx)->exchangeFor((string) ($_SESSION['sso.access_token'] ?? ''), 'khojo');
    if ($token === '') {   // an empty answer, not a value; pragma: allowlist secret
        $modx->log(modX::LOG_LEVEL_ERROR, 'askPage: the door gave no token for khojo, so nothing was asked.');
        $reply(401, ['error' => 'Your sign-in has expired. Sign out and in again, then ask.']);
    }
    session_write_close();          // an answer takes seconds; the reader's other pages must not wait for it
    $turns = [];
    foreach (is_array($in['turns'] ?? null) ? array_slice($in['turns'], -3) : [] as $t) {
        if (is_array($t) && is_string($t['question'] ?? null) && is_string($t['answer'] ?? null)) {
            $turns[] = ['question' => $t['question'], 'answer' => $t['answer'],
                        'opened' => array_values(array_filter(is_array($t['opened'] ?? null) ? $t['opened'] : [], 'is_string'))];
        }
    }
    $ch = curl_init(preg_replace('#/v1/ask$#i', '/v1/talk', $askUrl));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode(['context' => $ctxKey, 'doc_id' => (int) $modx->resource->get('id'),
                                               'question' => $question, 'turns' => $turns], JSON_INVALID_UTF8_SUBSTITUTE),
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT        => 150,
        CURLOPT_FOLLOWLOCATION => false,   // a redirect would carry the credential to another host
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json',
                                   "Authorization: Bearer $token", \Pustak\Modx\Trace::header()],
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $out = is_string($body) ? json_decode($body, true) : null;
    if ($code !== 200 || !is_array($out)) {
        $detail = is_array($out) && is_string($out['detail'] ?? null) ? $out['detail'] : '';
        $modx->log(modX::LOG_LEVEL_ERROR, "askPage: the search answered HTTP $code" . ($detail !== '' ? " ($detail)" : ''));
        $reply(502, ['error' => 'No answer just now' . ($detail !== '' ? ': ' . $detail : '') . '.']);
    }
    $pages = [];
    foreach ($out['opened'] ?? [] as $p) {
        $url = (string) $p['url'];
        $pages[] = ['title' => (string) $p['title'], 'url' => preg_match('#^https?://#i', $url) ? $url : $site . ltrim($url, '/')];
    }
    $reply(200, ['answer' => (string) $out['answer'], 'pages' => $pages]);
}

// ---- the box ------------------------------------------------------------------------------------
if (!$isIn) {
    if ($signIn === '') {
        $modx->log(modX::LOG_LEVEL_ERROR, "askPage: context $ctxKey names no login_page, so a reader who is not signed in cannot be sent to the door");
        return '';
    }
    $href = strtr(htmlspecialchars($signIn, ENT_QUOTES, 'UTF-8'), ['[' => '&#91;', ']' => '&#93;']);   // MODx parses a snippet's output again
    return '<p class="ask-page mb-3">Your sign-in to this site has ended. <a class="btn btn-success" role="button" href="' . $href . '">Sign in</a> to ask about this page.</p>';
}
return <<<'HTML'
<style>.ask-page .estate-filter-fields,.ask-page .estate-label{min-width:0;max-width:100%}.ask-page .estate-field{width:32rem;max-width:100%;min-width:0;box-sizing:border-box}</style>
<div class="ask-page mb-3">
<div class="ask-page-talk" aria-live="polite"></div>
<form class="estate-form mb-0" autocomplete="off">
<div class="estate-filter-row"><div class="estate-filter-fields">
<label class="estate-label">Ask this page <input class="estate-field" type="text" name="question" size="50" maxlength="1000" placeholder="a question about this page and its links"></label>
<span class="ask-page-wait" hidden>Reading…</span>
</div><div class="estate-filter-actions"><button class="estate-go" type="submit">Ask</button></div></div>
</form>
</div>
<script>
(function () {
  var box = document.currentScript.previousElementSibling, form = box.querySelector('form'), field = form.elements.question;
  var talk = box.querySelector('.ask-page-talk'), wait = box.querySelector('.ask-page-wait'), go = form.querySelector('button');
  var turns = [];
  function line(cls, text) { var p = document.createElement('p'); p.className = cls; p.style.whiteSpace = 'pre-line'; p.textContent = text; talk.appendChild(p); return p; }
  form.addEventListener('submit', function (e) {
    e.preventDefault();
    var question = field.value.trim();
    if (!question || go.disabled) return;
    go.disabled = true; wait.hidden = false;
    line('fw-bold mb-1', question);
    fetch(location.pathname, { method: 'POST', credentials: 'same-origin', redirect: 'manual', headers: { 'Content-Type': 'application/json', 'X-Ask': '1' },
                               body: JSON.stringify({ question: question, turns: turns.slice(-3) }) })
      .then(function (r) {                 // the page sends a reader whose sign-in has ended to the door
        return r.type === 'opaqueredirect' ? { error: 'Your sign-in to this site has ended.', sign_in: location.pathname } : r.json();
      })
      .then(function (d) {
        if (d.error) {
          var said = line('mb-3', d.error + ' ');
          if (d.sign_in) { var to = document.createElement('a'); to.className = 'btn btn-success'; to.setAttribute('role', 'button'); to.href = d.sign_in; to.textContent = 'Sign in'; said.appendChild(to); }
          return;
        }
        line('mb-1', d.answer);
        var from = line('mb-3', d.pages.length ? 'Also read: ' : '');
        d.pages.forEach(function (p, i) {
          var a = document.createElement('a'); a.href = p.url; a.target = 'external'; a.textContent = p.title;
          if (i) from.appendChild(document.createTextNode(', '));
          from.appendChild(a);
        });
        turns.push({ question: question, answer: d.answer, opened: d.pages.map(function (p) { return p.title; }) });
        field.value = '';
      })
      .catch(function () { line('mb-3', 'No answer came back. Ask again.'); })
      .then(function () { go.disabled = false; wait.hidden = true; field.focus({ preventScroll: true }); form.scrollIntoView({ block: 'nearest' }); });
  });
})();
</script>
HTML;
