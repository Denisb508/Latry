<?php
declare(strict_types=1);

ini_set('display_errors', '0');
header('Cache-Control: no-store');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

require_once __DIR__ . '/config.php';
require_once '/opt/svxportal/latry-pager/pager_portal_auth.php';

try {
    $portalId = pagerPortalId();
    $link->set_charset('utf8mb4');
    $actor = pagerPortalActor($link, $portalId);
    $csrf = pagerPortalCsrf();
    session_write_close();

    $options = pagerDispatch($link, $actor, null, [
        'action' => 'options'
    ]);

    $names = [];
    $rows = $link->query("SELECT TG, TXT FROM Talkgroup");

    while ($row = $rows->fetch_assoc()) {
        $names[(int)$row['TG']] = $row['TXT'];
    }

} catch (PagerProblem $e) {
    if ($e->httpStatus === 401) {
        header('Location: /index.php');
        exit;
    }

    http_response_code(403);
    exit('Pager ni omogočen za ta uporabniški račun.');

} catch (Throwable $e) {
    error_log('Pager page: ' . $e->getMessage());
    http_response_code(500);
    exit('Pager trenutno ni dosegljiv.');
}

$esc = static fn($value) => htmlspecialchars(
    (string)$value,
    ENT_QUOTES | ENT_SUBSTITUTE,
    'UTF-8'
);
?>
<!DOCTYPE html>
<html lang="sl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="pager-csrf" content="<?= $esc($csrf) ?>">
<title>Latry Pager | SVXportal</title>

<style>
*{box-sizing:border-box}
body{margin:0;background:#111720;color:#e5eaf0;font:15px system-ui,sans-serif}
main{max-width:1000px;margin:auto;padding:20px}
header{display:flex;align-items:center;justify-content:space-between;margin-bottom:20px;gap:12px}
h1{font-size:26px;margin:0}
h2{font-size:18px;margin:0 0 16px}
a{color:#8ab9f8}
.card{background:#1b2430;border:1px solid #354354;border-radius:12px;padding:18px;margin-bottom:16px}
.muted{color:#91a1b4;font-size:13px}
label{display:block;font-weight:600;margin:12px 0 6px}
input,select,textarea,button{font:inherit;border-radius:7px;padding:11px}
input,select,textarea{width:100%;color:#e5eaf0;background:#101721;border:1px solid #46566a}
textarea{resize:vertical;min-height:90px}
button{border:0;background:#3978d6;color:white;font-weight:600;cursor:pointer}
button:disabled{opacity:.5;cursor:not-allowed}
.row{display:flex;align-items:center;gap:10px;justify-content:space-between}
.grid{display:grid;grid-template-columns:1fr 1fr;gap:16px}
.status{min-height:22px;margin-top:12px;color:#a8cffa}
.error{color:#ff9797}
.message{border-top:1px solid #354354;padding:14px 0}
.message p{white-space:pre-wrap;overflow-wrap:anywhere;margin:8px 0}
.message:first-child{border-top:0}
.message button{font-size:12px;padding:7px 10px}
.badge{color:#80d9a7;font-size:12px;font-weight:600}
@media(max-width:700px){.grid{grid-template-columns:1fr}main{padding:12px}}
</style>
</head>

<body>
<main>

<header>
    <div>
        <h1>Latry Pager</h1>
        <span class="muted" id="callsign"><?= $esc($actor['callsign']) ?></span>
    </div>
    <a href="/index.php">← SVXportal</a>
</header>

<section class="card">
<h2>Novo sporočilo</h2>

<form id="send-form">

<label for="tg">Talkgroup</label>
<select id="tg">
<?php foreach ($options['send_tgs'] as $tg): ?>
<option value="<?= $esc($tg) ?>">
    TG <?= $esc($tg) ?> — <?= $esc($names[$tg] ?? '') ?>
</option>
<?php endforeach; ?>
</select>

<label for="mode">Način pošiljanja</label>
<select id="mode">
    <option value="individual">Individual</option>
    <option value="group">Group</option>
    <option value="cq">CQ – vsi aktivni na TG</option>
</select>

<div id="recipient-area">
    <label for="online-users">Aktivni Pager uporabniki</label>
    <select id="online-users">
        <option value="">Izberi uporabnika</option>
    </select>

    <label for="recipients">Klicni znak prejemnika</label>
    <input id="recipients" placeholder="OB508A"
           maxlength="700" autocomplete="off">
</div>

<label for="message">Sporočilo</label>
<textarea id="message" maxlength="240" required
          placeholder="Vpiši sporočilo..."></textarea>

<div class="row" style="margin-top:12px">
    <span class="muted" id="counter">0 / 240</span>
    <button id="send" type="submit"
        <?= !$options['send_tgs'] ? 'disabled' : '' ?>>
        Pošlji
    </button>
</div>

<div id="status" class="status" role="status"></div>
</form>
</section>

<div class="grid">
    <section class="card">
        <h2>Prejeto</h2>
        <div id="inbox"></div>
    </section>

    <section class="card">
        <h2>Poslano</h2>
        <div id="outbox"></div>
    </section>
</div>

</main>

<script>
const $ = id => document.getElementById(id);
const csrf = document.querySelector('meta[name="pager-csrf"]').content;
let pendingRequest = null;
let refreshing = false;

async function api(action, data = {}) {
    const response = await fetch('/portal_pager_api.php', {
        method: 'POST',
        credentials: 'same-origin',
        cache: 'no-store',
        headers: {
            'Content-Type': 'application/json',
            'X-Pager-CSRF': csrf
        },
        body: JSON.stringify({action, ...data})
    });

    const result = await response.json();

    if (!response.ok || !result.ok) {
        throw new Error(result.error || 'Napaka povezave');
    }

    return result;
}

function status(message, error = false) {
    $('status').textContent = message;
    $('status').classList.toggle('error', error);
}

function node(tag, value, className = '') {
    const element = document.createElement(tag);
    element.textContent = value;
    element.className = className;
    return element;
}

function localTime(value) {
    const date = new Date(value.replace(' ', 'T') + 'Z');
    return Number.isNaN(date.getTime())
        ? value : date.toLocaleString('sl-SI');
}

function renderMessages(id, messages, incoming) {
    const container = $(id);
    container.replaceChildren();

    if (!messages.length) {
        container.append(node('span', 'Ni sporočil.', 'muted'));
        return;
    }

    for (const m of messages) {
        const card = node('div', '', 'message');
        card.append(node('strong',
            (incoming ? m.sender + ' · ' : '') +
            'TG ' + m.tg + ' · ' + m.mode.toUpperCase()
        ));

        card.append(node('div', localTime(m.created_at), 'muted'));
        card.append(node('p', m.message));

        if (incoming) {
            if (m.acknowledged_at) {
                card.append(node('span', 'Potrjeno', 'badge'));
            } else {
                const button = node('button', 'Potrdi');
                button.onclick = async () => {
                    button.disabled = true;
                    try {
                        await api('ack', {
                            message_id: m.message_id,
                            status: 'acknowledged'
                        });
                        await refresh();
                    } catch (e) {
                        status(e.message, true);
                        button.disabled = false;
                    }
                };
                card.append(button);
            }
        } else {
            card.append(node('span',
                'Dostavljeno: ' + m.delivered_count + '/' +
                m.recipient_count + ' · Potrjeno: ' +
                m.acknowledged_count + '/' + m.recipient_count,
                'badge'
            ));
        }

        container.append(card);
    }
}

async function online() {
    const tg = Number($('tg').value);

    if (!tg) return;

    const data = await api('online', {tg});

    if (Number($('tg').value) !== tg) return;

    $('online-users').replaceChildren(
        new Option('Izberi uporabnika', '')
    );

    for (const call of data.users) {
        $('online-users').add(new Option(call, call));
    }
}

async function refresh() {
    if (refreshing) return;
    refreshing = true;

    try {
        await Promise.allSettled([
            api('inbox').then(r =>
                renderMessages('inbox', r.messages, true)
            ).catch(e => $('inbox').textContent = e.message),

            api('outbox').then(r =>
                renderMessages('outbox', r.messages, false)
            ).catch(e => $('outbox').textContent = e.message),

            online().catch(() => {})
        ]);
    } finally {
        refreshing = false;
    }
}

function updateMode() {
    const mode = $('mode').value;
    $('recipient-area').hidden = mode === 'cq';
    $('recipients').required = mode !== 'cq';
    $('recipients').placeholder =
        mode === 'group' ? 'OB508A, OB236, OB777' : 'OB508A';
}

$('mode').onchange = updateMode;
$('tg').onchange = () => online().catch(e => status(e.message, true));

$('online-users').onchange = () => {
    const call = $('online-users').value;
    if (!call) return;

    if ($('mode').value === 'group') {
        const values = $('recipients').value
            .split(/[,;\s]+/).filter(Boolean);
        $('recipients').value =
            [...new Set([...values, call])].join(', ');
    } else {
        $('recipients').value = call;
    }
};

$('message').oninput = () => {
    $('counter').textContent =
        [...$('message').value].length + ' / 240';
};

$('send-form').onsubmit = async event => {
    event.preventDefault();

    const mode = $('mode').value;
    const tg = Number($('tg').value);

    const data = {
        tg,
        mode,
        message: $('message').value.trim(),
        recipients: mode === 'cq' ? [] :
            $('recipients').value.split(/[,;\s]+/)
                .map(s => s.toUpperCase()).filter(Boolean)
    };

    if (mode === 'cq' && !confirm('Pošljem CQ na TG ' + tg + '?')) {
        return;
    }

    const fingerprint = JSON.stringify(data);

    if (!pendingRequest || pendingRequest.fingerprint !== fingerprint) {
        const bytes = crypto.getRandomValues(new Uint8Array(16));
        const id = Array.from(bytes, b =>
            b.toString(16).padStart(2, '0')).join('');

        pendingRequest = {fingerprint, id};
    }

    $('send').disabled = true;
    status('Pošiljanje...');

    try {
        const result = await api('send', {
            ...data,
            request_id: pendingRequest.id
        });

        pendingRequest = null;
        $('message').value = '';
        $('counter').textContent = '0 / 240';

        status('Poslano. Prejemnikov: ' + result.recipient_count);
        await refresh();

    } catch (e) {
        status(e.message, true);
    } finally {
        $('send').disabled = false;
    }
};

if ([...$('tg').options].some(o => o.value === '32799')) {
    $('tg').value = '32799';
}

updateMode();
refresh();
setInterval(refresh, 10000);
</script>
</body>
</html>
