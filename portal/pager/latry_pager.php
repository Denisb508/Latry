<?php
declare(strict_types=1);

ini_set('display_errors', '0');

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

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
.receipt-options label{display:flex;align-items:center;gap:8px;font-weight:500}
.receipt-options input{width:auto;padding:0;accent-color:#3978d6}
.reply-context{border-left:3px solid #8ab9f8;background:#101721;padding:10px;margin:12px 0}
.message button{margin:4px 6px 0 0}
.recipient-status-panel{background:#101721;border:1px solid #46566a;border-radius:8px;padding:12px;margin-bottom:12px}
.recipient-status-row{border-top:1px solid #354354;padding:10px 0}
.recipient-status-row:first-child{margin-top:10px}
.recipient-status-row .row{flex-wrap:wrap}
.delivery-info{color:#8ab9f8}
.delivery-wait{color:#e6c176}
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
    <option value="cq">CQ – vsi upravičeni na TG, tudi offline</option>
</select>

<div id="recipient-area">
    <label for="online-users">Aktivni uporabniki (Pager / SVX)</label>
    <select id="online-users">
        <option value="">Izberi uporabnika</option>
    </select>

    <div id="online-note" class="muted" role="status"></div>
    <label for="recipients">Klicni znak prejemnika</label>
    <input id="recipients" placeholder="OB508A"
           maxlength="700" autocomplete="off">
</div>

<div id="reply-context" class="reply-context" hidden>
    <div class="row">
        <strong id="reply-label"></strong>
        <button id="cancel-reply" type="button">Prekliči odgovor</button>
    </div>
</div>

<label for="message">Sporočilo</label>
<textarea id="message" maxlength="240" required
          placeholder="Vpiši sporočilo..."></textarea>

<div class="receipt-options">
    <label><input id="delivery-receipt" type="checkbox" checked>
        Zahtevaj potrdilo o dostavi</label>
    <label><input id="require-ack" type="checkbox" checked>
        Zahtevaj potrditev prejema</label>
</div>

<div id="bridge-forward-area" class="receipt-options" hidden>
    <label>
        <input id="forward-to-bridge" type="checkbox" disabled>
        <span id="bridge-forward-label"></span>
    </label>
    <div class="muted">
        Sporočilo bo vidno vsem uporabnikom izbrane javne sobe.
    </div>
</div>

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
        <div id="inbox-delivery-note" class="muted" role="status"></div>
    </section>

    <section class="card">
        <h2>Poslano</h2>
        <div id="recipient-status-panel" class="recipient-status-panel" hidden>
            <div class="row">
                <strong id="recipient-status-title">Prejemniki</strong>
                <button id="recipient-status-close" type="button">Zapri</button>
            </div>
            <p id="recipient-status-message" class="muted" style="overflow-wrap:anywhere"></p>
            <div id="recipient-status-list"></div>
        </div>
        <div id="outbox"></div>
    </section>
</div>

</main>

<script>
const $ = id => document.getElementById(id);
const csrf = document.querySelector('meta[name="pager-csrf"]').content;
const bridgeRoutes = <?= json_encode(
    $options['forward_bridges'] ?? [],
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS |
    JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
) ?>;

let pendingRequest = null;
let refreshing = false;
let sending = false;
let replyContext = null;
let selectedStatusId = null;
let statusVersion = 0;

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

function canReply(m) {
    return [...$('tg').options].some(o => o.value === String(m.tg));
}

function beginReply(m) {
    if (sending || !canReply(m)) return;

    if ($('message').value.trim() &&
        !confirm('Zavržem trenutni osnutek in napišem odgovor?')) return;

    replyContext = {id: String(m.message_id)};
    $('tg').value = String(m.tg);
    $('mode').value = 'individual';
    $('recipients').value = m.sender;
    $('reply-label').textContent =
        'Odgovor: ' + m.sender + ' · TG ' + m.tg;
    $('reply-context').hidden = false;

    $('message').value = '';
    $('message').oninput();

    updateComposer();
    $('message').focus();
}

function clearReply() {
    if (replyContext) {
        $('recipients').value = '';
    }
    replyContext = null;
    $('reply-context').hidden = true;
    updateComposer();
}

const recipientStatusLabels = {
    queued: ['Čaka na povezavo', 'delivery-wait'],
    pending_delivery: ['Čaka na dostavo', 'delivery-wait'],
    delivered: ['Dostavljeno', 'delivery-info'],
    acknowledged: ['Potrjeno', 'badge'],
    replied: ['Odgovoril', 'badge']
};

async function loadRecipientStatuses(id) {
    const version = ++statusVersion;

    try {
        const result = await api('recipient_status', {message_id: id});

        if (selectedStatusId !== id || version !== statusVersion) return;

        const list = $('recipient-status-list');
        list.replaceChildren();

        for (const r of result.recipients) {
            const item = node('div', '', 'recipient-status-row');
            const line = node('div', '', 'row');
            const label = Object.prototype.hasOwnProperty.call(
                recipientStatusLabels, r.status
            ) ? recipientStatusLabels[r.status] : ['Neznano', 'muted'];

            line.append(node('strong', r.callsign));
            line.append(node('span', label[0], label[1]));
            item.append(line);

            const time = r.replied_at || r.acknowledged_at ||
                         r.delivered_at || r.released_at;

            if (time) {
                item.append(node('div', localTime(time), 'muted'));
            }

            list.append(item);
        }

        if (!result.recipients.length) {
            list.append(node('span', 'Ni prejemnikov.', 'muted'));
        }
    } catch (e) {
        if (selectedStatusId === id && version === statusVersion) {
            $('recipient-status-list').textContent = e.message;
        }
    }
}

function showRecipientStatuses(message) {
    selectedStatusId = String(message.message_id);
    $('recipient-status-title').textContent =
        'Prejemniki · TG ' + message.tg;
    $('recipient-status-message').textContent = message.message;
    $('recipient-status-list').textContent = 'Nalaganje...';
    $('recipient-status-panel').hidden = false;
    $('recipient-status-panel').scrollIntoView({block: 'nearest'});
    loadRecipientStatuses(selectedStatusId);
}

$('recipient-status-close').onclick = () => {
    selectedStatusId = null;
    statusVersion++;
    $('recipient-status-panel').hidden = true;
    $('recipient-status-list').replaceChildren();
};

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

        if (m.reply_to_message_id) {
            card.append(node('div', 'Odgovor na sporočilo', 'muted'));
        }

        if (incoming) {
            if (m.require_ack && !m.acknowledged_at) {
                card.append(node('div',
                    'Zahtevana potrditev prejema', 'badge'));
            }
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

            if (canReply(m)) {
                const reply = node('button', 'Odgovori');
                reply.type = 'button';
                reply.onclick = () => beginReply(m);
                card.append(reply);

            }
        } else {
            const pending = Math.max(0,
                m.recipient_count - m.queued_count - m.delivered_count);

            card.append(node('div',
                'Čaka na povezavo: ' + m.queued_count +
                ' · Čaka na dostavo: ' + pending, 'muted'));

            card.append(node('div',
                'Dostavljeno: ' + m.delivered_count + '/' +
                m.recipient_count + ' · Potrjeno: ' +
                m.acknowledged_count + '/' + m.recipient_count +
                ' · Odgovorilo: ' + m.replied_count, 'badge'));

            const requested = [];
            if (m.require_delivery_receipt) requested.push('dostava');
            if (m.require_ack) requested.push('prejem');

            card.append(node('div', requested.length
                ? 'Zahtevano potrdilo: ' + requested.join(', ')
                : 'Brez zahtevanih potrdil', 'muted'));

            const details = node('button', 'Prejemniki');
            details.type = 'button';
            details.onclick = () => showRecipientStatuses(m);
            card.append(details);
        }

        container.append(card);
    }
}

let onlineVersion = 0;

async function online(force = false) {
    const tg = Number($('tg').value);
    const select = $('online-users');
    const note = $('online-note');
    const version = ++onlineVersion;

    if (!tg) return;

    try {
        const data = await api('online', {tg});

        if (version !== onlineVersion ||
            Number($('tg').value) !== tg) return;

        const pagerCalls = new Set(data.users);
        const svxCalls = data.svx_users || [];
        const calls = [...new Set([...pagerCalls, ...svxCalls])].sort();

        const entries = calls.map(call => [
            call, call + (pagerCalls.has(call)
                ? ' — 🟢 Pager online'
                : ' — 🔵 SVX online')
        ]);

        const current = Array.from(select.options)
            .slice(1).map(o => [o.value, o.text]);

        const changed =
            JSON.stringify(current) !== JSON.stringify(entries);

        if (changed && (force ||
            document.activeElement !== select ||
            current.length === 0)) {

            const previous = select.value;

            select.replaceChildren(
                new Option('Izberi uporabnika', ''),
                ...entries.map(([call, label]) => new Option(label, call))
            );

            select.value = calls.includes(previous)
                ? previous : '';
        }

        note.textContent = calls.length
            ? ''
            : 'Ni aktivnih uporabnikov. Vpiši klicni znak ročno.';

    } catch (e) {
        if (version === onlineVersion) {
            note.textContent = 'Napaka seznama: ' + e.message;
        }
    }
}

async function refreshInbox() {
    const result = await api('inbox');
    renderMessages('inbox', result.messages, true);

    const pending = result.messages
        .filter(m => m.delivered_at === null)
        .slice(0, 10);

    let failed = false;

    for (const m of pending) {
        try {
            await api('ack', {
                message_id: String(m.message_id),
                status: 'delivered'
            });
        } catch (e) {
            failed = true;
        }
    }

    $('inbox-delivery-note').textContent = failed
        ? 'Potrdila o dostavi še čakajo – ponovni poskus ob osvežitvi.'
        : '';
}

async function refresh() {
    if (refreshing) return;
    refreshing = true;

    try {
        await Promise.allSettled([
            refreshInbox()
                .catch(e => $('inbox').textContent = e.message),

            api('outbox').then(r =>
                renderMessages('outbox', r.messages, false)
            ).catch(e => $('outbox').textContent = e.message),

            online().catch(() => {}),

            selectedStatusId !== null
                ? loadRecipientStatuses(selectedStatusId)
                : Promise.resolve()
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

function selectedBridgeRooms() {
    return bridgeRoutes
        .filter(route => String(route.tg) === $('tg').value)
        .map(route => String(route.protocol).toUpperCase()
            + ' ' + route.source_room);
}

function updateBridgeForwarding(reset = false) {
    const rooms = selectedBridgeRooms();

    const available = $('mode').value === 'cq'
        && replyContext === null
        && rooms.length > 0;

    const checkbox = $('forward-to-bridge');

    if (reset || !available) {
        checkbox.checked = false;
    }

    $('bridge-forward-area').hidden = !available;
    checkbox.disabled = sending || !available;

    $('bridge-forward-label').textContent =
        'Posreduj tudi v ' + rooms.join(', ');
}

function updateComposer() {
    updateMode();
    updateBridgeForwarding();

    for (const id of ['tg','mode','recipients','online-users']) {
        $(id).disabled = sending || replyContext !== null;
    }

    for (const id of ['message','delivery-receipt',
                      'require-ack','cancel-reply']) {
        $(id).disabled = sending;
    }

    $('send').disabled = sending || !$('tg').value;
}

$('cancel-reply').onclick = () => {
    if (sending) return;
    clearReply();
    status('Odgovor preklican.');
};

$('mode').onchange = () => {
    updateMode();
    updateBridgeForwarding(true);
};

$('tg').onchange = () => {
    updateBridgeForwarding(true);
    online(true);
};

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
    if (sending) return;

    const mode = $('mode').value;
    const tg = Number($('tg').value);

    const data = {
        tg,
        mode,
        message: $('message').value.trim(),
        require_delivery_receipt: $('delivery-receipt').checked,
        require_ack: $('require-ack').checked,
        forward_to_bridge: mode === 'cq'
            && replyContext === null
            && !$('bridge-forward-area').hidden
            && $('forward-to-bridge').checked,
        reply_to_message_id: replyContext ? replyContext.id : null,
        recipients: mode === 'cq' ? [] :
            $('recipients').value.split(/[,;\s]+/)
                .map(s => s.toUpperCase()).filter(Boolean)
    };

    const destination = data.forward_to_bridge
        ? ' in javno sobo ' + selectedBridgeRooms().join(', ')
        : '';

    if (mode === 'cq' &&
        !confirm('Pošljem CQ na TG ' + tg + destination + '?')) {
        return;
    }

    const fingerprint = JSON.stringify(data);

    if (!pendingRequest || pendingRequest.fingerprint !== fingerprint) {
        const bytes = crypto.getRandomValues(new Uint8Array(16));
        const id = Array.from(bytes, b =>
            b.toString(16).padStart(2, '0')).join('');

        pendingRequest = {fingerprint, id};
    }

    sending = true;
    updateComposer();
    status('Pošiljanje...');

    try {
        const result = await api('send', {
            ...data,
            request_id: pendingRequest.id
        });

        pendingRequest = null;
        $('forward-to-bridge').checked = false;
        clearReply();
        $('message').value = '';
        $('counter').textContent = '0 / 240';

        status('Poslano. Prejemnikov: ' + result.recipient_count
            + (data.forward_to_bridge
                ? ' · FRN: dodano v čakalno vrsto.' : ''));
        await refresh();

    } catch (e) {
        status(e.message, true);
    } finally {
        sending = false;
        updateComposer();
    }
};

if ([...$('tg').options].some(o => o.value === '32799')) {
    $('tg').value = '32799';
}

updateComposer();
refresh();
setInterval(refresh, 10000);
</script>
</body>
</html>
