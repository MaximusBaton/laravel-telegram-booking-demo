@extends('layouts.page')

@section('title', 'Simulator')

@section('style')
    .intro { margin: -8px 0 18px; }
    .personas { display: flex; gap: 8px; margin-bottom: 16px; flex-wrap: wrap; }
    .personas button { border: 1px solid var(--line); background: var(--panel); border-radius: 999px; padding: 6px 16px; font: inherit; cursor: pointer; }
    .personas button.active { border-color: var(--accent); background: var(--accent-soft); color: var(--accent); font-weight: 600; }
    .personas .reset { margin-left: auto; border-radius: 8px; color: var(--muted); }
    .grid { display: grid; grid-template-columns: minmax(0, 1.25fr) minmax(0, 1fr); gap: 16px; align-items: start; }
    @media (max-width: 900px) { .grid { grid-template-columns: 1fr; } }
    .side { display: flex; flex-direction: column; gap: 16px; }
    .panel h2 { font-size: 15px; margin: 0; padding: 12px 16px; border-bottom: 1px solid var(--line); display: flex; justify-content: space-between; align-items: baseline; gap: 8px; }
    .panel h2 small { font-weight: normal; color: var(--muted); }
    .chat-box { position: relative; }
    .chat { height: 520px; overflow-y: auto; padding: 16px; display: flex; flex-direction: column; gap: 8px; background: #e7ebf0; }
    .bubble { max-width: 85%; padding: 8px 12px; border-radius: 12px; white-space: pre-wrap; word-wrap: break-word; }
    .bubble.you { align-self: flex-end; background: var(--accent); color: #fff; border-bottom-right-radius: 4px; }
    .bubble.bot { align-self: flex-start; background: var(--panel); border: 1px solid var(--line); border-bottom-left-radius: 4px; }
    .bubble .edited { display: block; text-align: right; font-size: 11px; color: var(--muted); margin-top: 2px; }
    .keyboard { display: flex; flex-direction: column; gap: 4px; margin-top: 8px; white-space: normal; }
    .keyboard .row { display: flex; gap: 4px; }
    .keyboard button { flex: 1; min-width: 0; border: 0; background: #dfe9fb; color: var(--accent); border-radius: 8px; padding: 6px 8px; font: inherit; font-size: 14px; cursor: pointer; }
    .keyboard button:hover { background: #cfdefa; }
    .empty { margin: auto; color: var(--muted); text-align: center; }
    .notice { position: absolute; top: 12px; left: 50%; transform: translateX(-50%); max-width: 80%; background: rgba(29, 35, 48, .88); color: #fff;
        padding: 8px 14px; border-radius: 10px; font-size: 14px; display: none; text-align: center; z-index: 2; }
    form.composer { display: flex; gap: 8px; padding: 12px 16px; border-top: 1px solid var(--line); }
    form.composer input { flex: 1; min-width: 0; border: 1px solid var(--line); border-radius: 8px; padding: 8px 10px; font: inherit; }
    .quick { display: flex; gap: 6px; flex-wrap: wrap; padding: 0 16px 12px; }
    .quick button { border: 1px solid var(--line); background: var(--panel); border-radius: 8px; padding: 4px 10px; font: inherit; font-size: 13px; cursor: pointer; }
    .section { padding: 12px 16px; }
    .hint { margin: 6px 0 0; font-size: 13px; color: var(--muted); }
    .bookings { list-style: none; margin: 0; padding: 0; }
    .bookings li { display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 6px 0; border-bottom: 1px solid var(--line); }
    .bookings li:last-child { border-bottom: 0; }
    .bookings .button { padding: 4px 10px; font-size: 13px; white-space: nowrap; }
    .badge { display: inline-block; font-size: 12px; padding: 1px 8px; border-radius: 999px; background: var(--ok-soft); color: var(--ok); }
    .try { padding: 12px 16px; margin-bottom: 16px; }
    .try h3 { margin: 0 0 6px; font-size: 13px; text-transform: uppercase; letter-spacing: .04em; color: var(--muted); }
    .try ol { margin: 0; padding-left: 0; list-style: none; display: grid; gap: 4px; counter-reset: step; }
    .try li { counter-increment: step; }
    .try li::before { content: counter(step) ". "; color: var(--muted); }
    .try li.done::before { content: "✓ "; color: var(--ok); font-weight: 700; }
    .try li.done { color: var(--muted); }
    /* The studio's chat is a group of the studio's staff, not the client's chat: it looks different on purpose. */
    .studio { border-color: #e0c98a; }
    .studio h2 { background: #fbf3dc; border-bottom-color: #e0c98a; border-radius: 12px 12px 0 0; }
    .studio .group-icon { display: inline-grid; place-items: center; width: 22px; height: 22px; border-radius: 50%; background: #c58a00; color: #fff; font-size: 12px; margin-right: 6px; }
    .studio-chat { height: 300px; overflow-y: auto; padding: 12px 16px; display: flex; flex-direction: column; gap: 8px; background: #fffaf0; }
    .studio-chat .post { background: #fff; border: 1px solid #efe2bd; border-radius: 10px; padding: 6px 10px; white-space: pre-wrap; word-wrap: break-word; }
    .studio-chat .post .sender { display: block; font-size: 12px; font-weight: 600; color: #a06f00; margin-bottom: 2px; }
    .toast { position: fixed; bottom: 20px; left: 50%; transform: translateX(-50%); background: var(--bad); color: #fff; padding: 8px 16px; border-radius: 8px; display: none; }
@endsection

@section('body')
<div class="wrap">
    <div class="top">
        <h1>Simulator</h1>
        <nav><a href="{{ route('home') }}">Home</a><a href="{{ url('/admin') }}">Admin panel</a></nav>
    </div>
    <p class="intro muted">
        Play one of three fictional clients. The simulator stands in for Telegram: it sends the bot the same updates
        Telegram would, to the same webhook. Nothing leaves this server.
    </p>

    <div class="panel try">
        <h3>Try this</h3>
        <ol id="steps">
            <li>As Anna, tap <b>Book</b> in the chat and book any time. The studio chat gets a message.</li>
            <li>Switch to Alex and tap <b>Try Anna's time</b>: the bot says it is taken and offers the nearest free time.</li>
            <li>Back as Anna, tap <b>Send reminder now</b> next to her booking, then <b>I'll be there</b> in the reminder.</li>
            <li>Send <b>/bookings</b> and move the booking to another time. Watch the studio chat.</li>
            <li>Cancel the booking from <b>/bookings</b>. The time is free again for Alex.</li>
        </ol>
    </div>

    <div class="personas" id="personas">
        @foreach ($personas as $key => $persona)
            <button type="button" data-persona="{{ $key }}">{{ $persona['first_name'] }}</button>
        @endforeach
        <button type="button" class="reset" id="reset" title="Anna, Alex and Maria start over: their bookings and chats, and the studio chat, are cleared. Other data stays.">Reset simulation</button>
    </div>

    <div class="grid">
        <div class="panel">
            <h2><span>Chat with {{ '@'.$botUsername }}</span><small id="you">private chat</small></h2>
            <div class="chat-box">
                <div class="notice" id="notice"></div>
                <div class="chat" id="chat"></div>
            </div>
            <form class="composer" id="composer">
                <input id="text" autocomplete="off" maxlength="4096" placeholder="Write a message">
                <button class="button" type="submit">Send</button>
            </form>
            <div class="quick">
                <button type="button" data-say="/start">/start</button>
                <button type="button" data-say="/bookings">/bookings</button>
            </div>
        </div>

        <div class="side">
            <div class="panel" id="annas-time-panel">
                <h2><span>Anna's time</span><small>an old button</small></h2>
                <div class="section">
                    <button class="button secondary" type="button" id="annas-time">Try Anna's time</button>
                    <p class="hint" id="annas-time-hint"></p>
                </div>
            </div>

            <div class="panel">
                <h2><span>Your upcoming bookings</span><small>in the bot's database</small></h2>
                <div class="section">
                    <ul class="bookings" id="bookings"></ul>
                    <p class="hint">Reminders go out a day and two hours before a visit. <b>Send reminder now</b> sends the day-before one at once.</p>
                </div>
            </div>

            <div class="panel studio">
                <h2><span><span class="group-icon">S</span><span id="studio-title">{{ $studio }} · team</span></span><small>group chat of the studio's staff</small></h2>
                <div class="studio-chat" id="studio-chat"></div>
            </div>
        </div>
    </div>
</div>
<div class="toast" id="toast"></div>

<script>
(() => {
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const urls = {
        state: @json(route('simulator.state')),
        message: @json(route('simulator.message')),
        press: @json(route('simulator.press')),
        annasTime: @json(route('simulator.try-annas-time')),
        remind: @json(route('simulator.remind')),
        reset: @json(route('simulator.reset')),
    };
    const $ = (id) => document.getElementById(id);
    let persona = localStorage.getItem('booking-simulator-persona') || 'anna';
    let lastChat = '';
    let lastStudio = '';
    let lastNotice = null;

    function el(tag, attrs = {}, text) {
        const node = document.createElement(tag);
        Object.entries(attrs).forEach(([key, value]) => node.setAttribute(key, value));
        if (text !== undefined) node.textContent = text;
        return node;
    }

    // The bot speaks Telegram HTML. Keep only the tags Telegram allows; everything else becomes text.
    function safeHtml(html) {
        const source = new DOMParser().parseFromString('<div>' + html + '</div>', 'text/html').body.firstChild;
        const target = el('div');
        (function copy(from, to) {
            from.childNodes.forEach((node) => {
                if (node.nodeType === Node.TEXT_NODE) {
                    to.appendChild(document.createTextNode(node.textContent));
                } else if (node.nodeType === Node.ELEMENT_NODE) {
                    const tag = node.tagName.toLowerCase();
                    const href = node.getAttribute('href') || '';
                    let copyNode = null;
                    if (['b', 'strong', 'i', 'em', 'u', 's', 'code', 'pre'].includes(tag)) copyNode = el(tag);
                    if (tag === 'a' && /^https?:\/\//.test(href)) copyNode = el('a', { href, target: '_blank', rel: 'noopener' });
                    if (copyNode) { copy(node, copyNode); to.appendChild(copyNode); } else { copy(node, to); }
                }
            });
        })(source, target);
        return target;
    }

    async function send(url, data = {}) {
        const response = await fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
            body: JSON.stringify({ persona, ...data }),
        });
        if (!response.ok) {
            const body = await response.json().catch(() => ({}));
            toast(body.message || 'Something went wrong (HTTP ' + response.status + ').');
        }
        await refresh();
    }

    function toast(text) {
        const box = $('toast');
        box.textContent = text;
        box.style.display = 'block';
        clearTimeout(toast.timer);
        toast.timer = setTimeout(() => { box.style.display = 'none'; }, 4000);
    }

    // The bot's answer to a tap: a short notice on top of the chat, as in Telegram.
    function notice(text, alert) {
        const box = $('notice');
        box.textContent = text;
        box.style.display = 'block';
        clearTimeout(notice.timer);
        notice.timer = setTimeout(() => { box.style.display = 'none'; }, alert ? 6000 : 2500);
    }

    function renderChat(items) {
        const key = JSON.stringify(items);
        if (key === lastChat) return;
        lastChat = key;
        const chat = $('chat');
        chat.replaceChildren();
        if (items.length === 0) {
            chat.appendChild(el('div', { class: 'empty' }, 'No messages yet. Tap /start below.'));
        }
        items.forEach((item) => {
            if (item.from === 'you') {
                chat.appendChild(el('div', { class: 'bubble you' }, item.text));
                return;
            }
            const bubble = el('div', { class: 'bubble bot' });
            bubble.appendChild(safeHtml(item.html));
            if (item.buttons.length) {
                const keyboard = el('div', { class: 'keyboard' });
                item.buttons.forEach((buttons) => {
                    const row = el('div', { class: 'row' });
                    buttons.forEach((button) => {
                        const node = el('button', { type: 'button' }, button.text);
                        node.addEventListener('click', () => send(urls.press, { message_id: item.message_id, data: button.data }));
                        row.appendChild(node);
                    });
                    keyboard.appendChild(row);
                });
                bubble.appendChild(keyboard);
            }
            if (item.edited) bubble.appendChild(el('span', { class: 'edited' }, 'edited'));
            chat.appendChild(bubble);
        });
        chat.scrollTop = chat.scrollHeight;
    }

    function renderStudio(studio) {
        const key = JSON.stringify(studio);
        if (key === lastStudio) return;
        lastStudio = key;
        const box = $('studio-chat');
        box.replaceChildren();
        if (!studio) {
            box.appendChild(el('div', { class: 'empty' }, 'The studio has no notification chat set.'));
            return;
        }
        $('studio-title').textContent = studio.title;
        if (studio.messages.length === 0) {
            box.appendChild(el('div', { class: 'empty' }, 'Messages about bookings clients make, move or cancel appear here.'));
        }
        studio.messages.forEach((message) => {
            const post = el('div', { class: 'post' });
            post.appendChild(el('span', { class: 'sender' }, 'Booking bot'));
            post.appendChild(safeHtml(message.html));
            box.appendChild(post);
        });
        box.scrollTop = box.scrollHeight;
    }

    function render(state) {
        document.querySelectorAll('#personas button[data-persona]').forEach((button) => {
            button.classList.toggle('active', button.dataset.persona === persona);
        });
        $('you').textContent = 'private chat · you are ' + state.persona.name;
        renderChat(state.chat);
        renderStudio(state.studio);

        // A new answer to one of your taps. The first state after loading only remembers the latest one.
        const latest = state.toast ? state.toast.id : 0;
        if (lastNotice !== null && latest > lastNotice) notice(state.toast.text, state.toast.alert);
        lastNotice = latest;

        $('annas-time-panel').style.display = persona === 'anna' ? 'none' : '';
        $('annas-time').disabled = !state.annas_time;
        $('annas-time-hint').textContent = !state.annas_time
            ? 'Anna has no upcoming booking yet. As Anna, book a time first.'
            : 'Taps the time Anna booked, ' + state.annas_time + ', as if on an old message you still have.';

        const bookings = $('bookings');
        bookings.replaceChildren();
        if (state.bookings.length === 0) bookings.appendChild(el('li', { class: 'muted' }, 'None yet.'));
        state.bookings.forEach((booking) => {
            const row = el('li');
            const text = el('span');
            text.appendChild(el('b', {}, booking.what));
            text.appendChild(document.createTextNode(' · ' + booking.when + ' '));
            if (booking.confirmed) text.appendChild(el('span', { class: 'badge' }, 'will come'));
            const button = el('button', { type: 'button', class: 'button secondary' }, 'Send reminder now');
            button.addEventListener('click', () => send(urls.remind, { booking_id: booking.id }));
            row.append(text, button);
            bookings.appendChild(row);
        });

        document.querySelectorAll('#steps li').forEach((step, i) => step.classList.toggle('done', !!state.steps[i]));
    }

    async function refresh() {
        const response = await fetch(urls.state + '?persona=' + encodeURIComponent(persona), { headers: { Accept: 'application/json' } });
        if (response.ok) render(await response.json());
    }

    document.querySelectorAll('#personas button[data-persona]').forEach((button) => button.addEventListener('click', () => {
        persona = button.dataset.persona;
        localStorage.setItem('booking-simulator-persona', persona);
        lastChat = '';
        lastNotice = null;
        refresh();
    }));
    $('composer').addEventListener('submit', (event) => {
        event.preventDefault();
        const text = $('text').value.trim();
        if (!text) return;
        $('text').value = '';
        send(urls.message, { text });
    });
    document.querySelectorAll('[data-say]').forEach((button) => button.addEventListener('click', () => send(urls.message, { text: button.dataset.say })));
    $('annas-time').addEventListener('click', () => send(urls.annasTime));
    $('reset').addEventListener('click', () => { lastChat = ''; lastStudio = ''; send(urls.reset); });

    refresh();
    // Updates are handled by the queue worker: keep the page up to date.
    setInterval(refresh, 1500);
})();
</script>
@endsection
