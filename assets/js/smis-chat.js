(function () {
    'use strict';

    var root = document.getElementById('smis');
    if (!root) return;

    var api = root.getAttribute('data-api');
    var signedIn = root.getAttribute('data-signed-in') === '1';
    var maxLen = parseInt(root.getAttribute('data-max'), 10) || 500;
    var launcher = document.getElementById('smisLauncher');
    var panel = document.getElementById('smisPanel');
    var log = document.getElementById('smisLog');
    var form = document.getElementById('smisForm');
    var input = document.getElementById('smisInput');
    var sendBtn = document.getElementById('smisSend');
    var chips = document.getElementById('smisChips');
    var chipsToggle = document.getElementById('smisChipsToggle');
    var counter = document.getElementById('smisCounter');
    var handoff = document.getElementById('smisHandoff');
    var handoffNote = document.getElementById('smisHandoffNote');
    var loaded = false;
    var busy = false;
    var STORE_KEY = 'smis-open';

    var GREETING = signedIn
        ? "Hi! I'm SMIS, your Smiski shopping buddy. Ask me about products, prices, shipping, payment, or your orders."
        : "Hi! I'm SMIS, your Smiski shopping buddy. Ask me about products, prices, shipping, or payment. Log in if you want me to check your orders.";

    document.body.classList.add('has-smis');

    function appendInline(parent, text) {
        var pieces = String(text).split(/\*\*(.+?)\*\*/g);
        pieces.forEach(function (piece, i) {
            if (!piece) return;
            if (i % 2 === 1) {
                var b = document.createElement('strong');
                b.textContent = piece;
                parent.appendChild(b);
            } else {
                parent.appendChild(document.createTextNode(piece));
            }
        });
    }

    function renderText(el, text) {
        var lines = String(text).replace(/\r/g, '').split('\n');
        var list = null;
        lines.forEach(function (line) {
            var m = line.match(/^\s*(?:[-*•]|\d+[.)])\s+(.*)$/);
            if (m) {
                if (!list) { list = document.createElement('ul'); el.appendChild(list); }
                var li = document.createElement('li');
                appendInline(li, m[1]);
                list.appendChild(li);
                return;
            }
            list = null;
            if (line.trim() === '') return;
            var p = document.createElement('p');
            appendInline(p, line);
            el.appendChild(p);
        });
    }

    function scrollDown() {
        log.scrollTop = log.scrollHeight;
    }

    function addMessage(kind, text) {
        var div = document.createElement('div');
        div.className = 'smis-msg is-' + kind;
        if (kind === 'user' || kind === 'note') {
            div.textContent = text;
        } else {
            renderText(div, text);
        }
        log.appendChild(div);
        scrollDown();
        return div;
    }

    function addCards(cards) {
        if (!cards || !cards.length) return;
        var row = document.createElement('div');
        row.className = 'smis-cards';
        cards.forEach(function (c) {
            if (!c || typeof c !== 'object') return;
            var id = parseInt(c.id, 10);
            if (!id) return;
            var href = 'product.php?id=' + id;
            var card = document.createElement('div');
            card.className = 'smis-card';

            var imgLink = document.createElement('a');
            imgLink.className = 'smis-card-img';
            imgLink.href = href;
            imgLink.tabIndex = -1;
            imgLink.setAttribute('aria-hidden', 'true');
            if (c.image) {
                var img = document.createElement('img');
                img.src = '../' + String(c.image).split('/').map(encodeURIComponent).join('/');
                img.alt = '';
                img.addEventListener('load', scrollDown);
                imgLink.appendChild(img);
            } else {
                var ph = document.createElement('span');
                ph.className = 'smis-card-ph';
                ph.innerHTML = '<i class="fa-solid fa-image"></i>';
                imgLink.appendChild(ph);
            }
            card.appendChild(imgLink);

            var body = document.createElement('div');
            body.className = 'smis-card-body';
            var name = document.createElement('a');
            name.className = 'smis-card-name';
            name.href = href;
            name.textContent = c.name;
            var price = document.createElement('span');
            price.className = 'smis-card-price';
            price.textContent = c.price;
            var stock = document.createElement('span');
            stock.className = 'smis-card-stock' + (c.in_stock ? '' : ' is-out');
            stock.textContent = c.stock;
            body.appendChild(name);
            body.appendChild(price);
            body.appendChild(stock);
            var actions = document.createElement('div');
            actions.className = 'smis-card-actions';
            var view = document.createElement('a');
            view.className = 'smis-card-view';
            view.href = href;
            view.textContent = 'View';
            view.setAttribute('aria-label', 'View ' + c.name);
            actions.appendChild(view);
            if (c.in_stock && typeof window.addToCart === 'function' && !document.querySelector('.cart-btn-link.is-off')) {
                var add = document.createElement('button');
                add.type = 'button';
                add.className = 'smis-card-add';
                add.innerHTML = '<i class="fa-solid fa-cart-plus" aria-hidden="true"></i> ';
                add.appendChild(document.createTextNode(c.pre_order ? 'Pre-order' : 'Add'));
                add.setAttribute('aria-label', (c.pre_order ? 'Pre-order ' : 'Add ') + c.name + ' to cart');
                add.addEventListener('click', function () { window.addToCart(id, c.name, add); });
                actions.appendChild(add);
            }
            body.appendChild(actions);
            card.appendChild(body);
            row.appendChild(card);
        });
        log.appendChild(row);
        scrollDown();
    }

    var ALLOWED_LINKS = { 'orders.php': true, 'login.php': true, 'messages.php': true, 'cart.php': true, 'index.php': true };
    function addLinks(links) {
        if (!links || !links.length) return;
        var wrap = document.createElement('div');
        wrap.className = 'smis-links';
        links.forEach(function (l) {
            if (!l || !allowedLink(l.href)) return;
            var a = document.createElement('a');
            a.href = l.href;
            a.textContent = l.label;
            wrap.appendChild(a);
        });
        if (wrap.childNodes.length) { log.appendChild(wrap); scrollDown(); }
    }

    function allowedLink(href) {
        return typeof href === 'string' && (Object.prototype.hasOwnProperty.call(ALLOWED_LINKS, href)
            || /^orders\.php\?order_number=[A-Z0-9-]{3,50}$/.test(href));
    }

    function addActions(actions) {
        if (!actions || actions.indexOf('handoff') === -1) return;
        var wrap = document.createElement('div');
        wrap.className = 'smis-links';
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'smis-action-btn';
        btn.innerHTML = '<i class="fa-solid fa-headset" aria-hidden="true"></i> ';
        btn.appendChild(document.createTextNode('Talk to a person'));
        btn.addEventListener('click', openHandoff);
        wrap.appendChild(btn);
        log.appendChild(wrap);
        scrollDown();
    }

    function clearSuggestions() {
        Array.prototype.forEach.call(log.querySelectorAll('.smis-suggest'), function (el) { el.remove(); });
    }

    function addSuggestions(list) {
        clearSuggestions();
        if (!list || !list.length) return;
        var wrap = document.createElement('div');
        wrap.className = 'smis-suggest';
        wrap.setAttribute('role', 'group');
        wrap.setAttribute('aria-label', 'Suggested questions');
        list.slice(0, 3).forEach(function (s) {
            if (!s || typeof s.label !== 'string' || typeof s.ask !== 'string') return;
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'smis-chip';
            b.setAttribute('data-ask', s.ask);
            b.textContent = s.label;
            wrap.appendChild(b);
        });
        if (wrap.childNodes.length) { log.appendChild(wrap); scrollDown(); }
    }

    function setChips(visible) {
        chips.hidden = !visible;
        if (chipsToggle) {
            chipsToggle.setAttribute('aria-expanded', visible ? 'true' : 'false');
            chipsToggle.setAttribute('aria-label', visible ? 'Hide quick questions' : 'Show quick questions');
            chipsToggle.title = visible ? 'Hide quick questions' : 'Quick questions';
            chipsToggle.classList.toggle('is-on', visible);
        }
    }

    function showTyping() {
        var div = document.createElement('div');
        div.className = 'smis-msg is-bot';
        div.setAttribute('aria-label', 'SMIS is typing');
        div.innerHTML = '<span class="smis-typing" aria-hidden="true"><span></span><span></span><span></span></span>';
        log.appendChild(div);
        scrollDown();
        return div;
    }

    function addError(text, retryMessage) {
        var div = addMessage('error', text);
        if (retryMessage) {
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'smis-retry';
            btn.textContent = 'Try again';
            btn.addEventListener('click', function () {
                if (busy) return;
                div.remove();
                send(retryMessage, true);
            });
            div.appendChild(btn);
        }
        return div;
    }

    function request(method, params) {
        var opts = {
            method: method,
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
        };
        var url = api;
        if (method === 'GET') {
            url += '?' + new URLSearchParams(params).toString();
        } else {
            var body = new URLSearchParams(params);
            body.append('csrf_token', window.CSRF_TOKEN || '');
            opts.body = body;
        }
        var timer = null;
        var timedOut = false;
        if (typeof AbortController === 'function') {
            var controller = new AbortController();
            opts.signal = controller.signal;
            timer = setTimeout(function () { timedOut = true; controller.abort(); }, 45000);
        }
        var offline = 'SMIS could not be reached. Please check your connection and try again.';
        return fetch(url, opts).then(function (res) {
            return res.json().catch(function () { return null; }).then(function (data) {
                clearTimeout(timer);
                if (!data || typeof data !== 'object') data = { success: false };
                if (!res.ok && data.success === undefined) data.success = false;
                if (data.success === undefined) data.success = false;
                if (data.success === false && !data.message) {
                    data.message = 'SMIS is taking a break right now. Please try again in a little while.';
                }
                return data;
            });
        }, function () {
            clearTimeout(timer);
            return { success: false, message: timedOut ? 'SMIS took too long to answer. Please try again.' : offline };
        });
    }

    function handleSpecial(data) {
        if (data.redirect) {
            addMessage('note', data.message || 'Please review the latest policies to continue.');
            setTimeout(function () { window.location.href = data.redirect; }, 1500);
            return true;
        }
        if (data.disabled) {
            addMessage('note', data.message);
            input.disabled = true;
            sendBtn.disabled = true;
            return true;
        }
        return false;
    }

    function loadHistory() {
        loaded = true;
        addMessage('bot', GREETING);
        request('GET', { action: 'history' }).then(function (data) {
            if (!data.success) { handleSpecial(data); return; }
            (data.messages || []).forEach(function (m) {
                if (m.role === 'user') addMessage('user', m.text);
                else addMessage(m.error ? 'error' : 'bot', m.text);
            });
            if (data.messages && data.messages.length) setChips(false);
        });
    }

    function setBusy(state) {
        busy = state;
        sendBtn.disabled = state;
        input.setAttribute('aria-busy', state ? 'true' : 'false');
    }

    function send(text, isRetry) {
        text = String(text || '').trim();
        if (!text || busy) return;
        if (text.length > maxLen) {
            addError('Please keep your message under ' + maxLen + ' characters.');
            return;
        }
        setChips(false);
        clearSuggestions();
        if (!isRetry) addMessage('user', text);
        setBusy(true);
        var typing = showTyping();
        request('POST', { action: 'send', message: text }).then(function (data) {
            typing.remove();
            setBusy(false);
            if (data.success && data.reply && typeof data.reply.text === 'string' && data.reply.text.trim() !== '') {
                addMessage('bot', data.reply.text);
                try {
                    addCards(data.reply.cards);
                    addLinks(data.reply.links);
                    addActions(data.reply.actions);
                    addSuggestions(data.reply.suggestions);
                } catch (e) {}
            } else if (!handleSpecial(data)) {
                addError(data.message || 'SMIS did not answer. Please try again.', text);
            }
            input.focus();
        });
    }

    function open(focus) {
        panel.hidden = false;
        root.classList.add('is-open');
        document.body.classList.add('smis-open');
        launcher.setAttribute('aria-expanded', 'true');
        try { sessionStorage.setItem(STORE_KEY, '1'); } catch (e) {}
        if (!loaded) loadHistory();
        scrollDown();
        if (focus !== false) input.focus();
    }

    function close() {
        panel.hidden = true;
        root.classList.remove('is-open');
        document.body.classList.remove('smis-open');
        launcher.setAttribute('aria-expanded', 'false');
        try { sessionStorage.removeItem(STORE_KEY); } catch (e) {}
        launcher.focus();
    }

    launcher.addEventListener('click', function () { open(); });
    document.getElementById('smisClose').addEventListener('click', close);
    panel.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') { e.stopPropagation(); close(); }
    });

    document.getElementById('smisReset').addEventListener('click', function () {
        if (busy) return;
        request('POST', { action: 'reset' }).then(function (data) {
            if (!data.success) { if (!handleSpecial(data)) addError(data.message); return; }
            log.textContent = '';
            handoff.hidden = true;
            setChips(true);
            addMessage('bot', GREETING);
            input.focus();
        });
    });

    function autoGrow() {
        input.style.height = 'auto';
        input.style.height = Math.min(input.scrollHeight, 120) + 'px';
        var left = maxLen - input.value.length;
        counter.textContent = left <= 60 ? left + ' characters left' : '';
        counter.classList.toggle('is-near', left <= 60);
    }

    input.addEventListener('input', autoGrow);
    input.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
            e.preventDefault();
            if (input.value.trim()) {
                form.requestSubmit ? form.requestSubmit() : form.dispatchEvent(new Event('submit', { cancelable: true }));
            }
        }
    });
    form.addEventListener('submit', function (e) {
        e.preventDefault();
        var text = input.value;
        if (!text.trim() || busy) return;
        input.value = '';
        autoGrow();
        send(text);
    });
    chips.addEventListener('click', function (e) {
        var chip = e.target.closest('[data-ask]');
        if (chip) send(chip.getAttribute('data-ask'));
    });
    log.addEventListener('click', function (e) {
        var chip = e.target.closest('.smis-suggest [data-ask]');
        if (chip) send(chip.getAttribute('data-ask'));
    });
    if (chipsToggle) {
        chipsToggle.addEventListener('click', function () { setChips(chips.hidden); });
    }

    function openHandoff() {
        if (!signedIn) {
            if (typeof window.openContactPane === 'function') {
                close();
                window.openContactPane();
            } else {
                addMessage('note', 'Please use the Contact Us button at the top of the page to reach our team.');
            }
            return;
        }
        handoff.hidden = false;
        handoffNote.focus();
    }
    document.getElementById('smisPerson').addEventListener('click', openHandoff);
    document.getElementById('smisHandoffCancel').addEventListener('click', function () {
        handoff.hidden = true;
        input.focus();
    });
    handoff.addEventListener('submit', function (e) {
        e.preventDefault();
        if (busy) return;
        setBusy(true);
        request('POST', { action: 'handoff', note: handoffNote.value }).then(function (data) {
            setBusy(false);
            if (data.success) {
                handoff.hidden = true;
                handoffNote.value = '';
                addMessage('note', data.message);
                addLinks([{ label: 'Open My Messages', href: 'messages.php' }]);
            } else if (!handleSpecial(data)) {
                addError(data.message);
            }
        });
    });

    setChips(!chips.hidden);

    try {
        if (sessionStorage.getItem(STORE_KEY) === '1') open(false);
    } catch (e) {}
})();
