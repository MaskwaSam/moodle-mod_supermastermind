// Super Master Mind iframe bridge: sends activity settings into the game and
// records completed games through Moodle's AJAX external function.
import Ajax from 'core/ajax';
import Notification from 'core/notification';

let cmid = null;
let iframe = null;
let expectedOrigin = null;
let state = null;
let pendingTokenRequests = {};

function computeExpectedOrigin(el) {
    try {
        return new URL(el.src, window.location.href).origin;
    } catch (e) {
        return null;
    }
}

function bestForLength(length) {
    const best = state.best || [];
    for (let i = 0; i < best.length; i++) {
        if (parseInt(best[i].codelength, 10) === length) {
            return best[i];
        }
    }
    return null;
}

function contains(list, value) {
    return (list || []).map((v) => parseInt(v, 10)).indexOf(parseInt(value, 10)) !== -1;
}

function progressSpan(className, text) {
    const span = document.createElement('span');
    span.className = className;
    span.textContent = text;
    return span;
}

function winMarker() {
    const span = progressSpan('supermastermind-result-won', '✓');
    span.setAttribute('aria-label', state.strings.won);
    span.setAttribute('title', state.strings.won);
    return span;
}

function appendDetailPart(container, part) {
    if (container.childNodes.length > 0) {
        container.appendChild(document.createTextNode(' | '));
    }
    if (typeof part === 'string') {
        container.appendChild(document.createTextNode(part));
    } else {
        container.appendChild(part);
    }
}

function formatAttemptTime(best) {
    const timetext = String(best.timetext || '').trim();
    if (timetext) {
        return timetext;
    }

    const timems = parseInt(best.timems, 10) || 0;
    if (timems <= 0) {
        return '';
    }

    const seconds = Math.max(0, Math.floor(timems / 1000));
    const minutes = Math.floor(seconds / 60);
    const remainder = seconds % 60;
    if (minutes > 0) {
        return minutes + ' min ' + remainder + ' s';
    }
    return seconds + ' s';
}

function renderProgress() {
    if (!state) return;
    document.querySelectorAll('.supermastermind-best').forEach((el) => {
        const length = parseInt(el.dataset.length, 10);
        const enabled = contains(state.enabled, length);
        const unlocked = contains(state.unlocked, length);
        const best = bestForLength(length);
        const status = enabled && unlocked ? state.strings.available : state.strings.locked;
        const detail = document.createElement('span');
        detail.className = 'supermastermind-progress-detail';

        el.textContent = '';
        el.style.opacity = enabled ? (unlocked ? '1' : '0.6') : '0.45';
        el.appendChild(progressSpan('supermastermind-progress-length', String(length)));
        el.appendChild(progressSpan('supermastermind-progress-status', status));

        if (!enabled || !unlocked) {
            detail.textContent = state.strings.noattempt;
            el.appendChild(detail);
            return;
        }

        if (best) {
            appendDetailPart(detail, best.won ? winMarker() : state.strings.lost);
            appendDetailPart(detail, state.strings.solvedinprefix + ' ' + parseInt(best.guesses, 10));
            appendDetailPart(detail, Math.round(parseFloat(best.points) * 10) / 10 + ' ' + state.strings.points);
            const time = formatAttemptTime(best);
            if (time) {
                appendDetailPart(detail, time);
            }
        } else {
            detail.textContent = state.strings.noattempt;
        }
        el.appendChild(detail);
    });
}

function postSettingsToFrame() {
    if (!iframe || !iframe.contentWindow || !expectedOrigin || !state) return;
    try {
        iframe.contentWindow.postMessage({
            source: 'supermastermind-host',
            event: 'settings',
            progressionMode: state.progressionMode,
            defaultLength: state.defaultLength || 3,
            enabled: state.enabled || [3, 4, 5, 6, 7],
            unlocked: state.unlocked || [3]
        }, expectedOrigin);
    } catch (e) {
        // The frame may still be loading; load and gameReady events retry.
    }
}

function postAttemptTokenToFrame(tokenData) {
    if (!iframe || !iframe.contentWindow || !expectedOrigin || !tokenData) return;
    iframe.contentWindow.postMessage(Object.assign({
        source: 'supermastermind-host',
        event: 'attemptToken'
    }, tokenData), expectedOrigin);
}

function nextUnlockedLength(currentLength) {
    const enabled = (state.enabled || []).map((value) => parseInt(value, 10)).sort((a, b) => a - b);
    for (let i = 0; i < enabled.length; i++) {
        if (enabled[i] > currentLength && contains(state.unlocked, enabled[i])) {
            return enabled[i];
        }
    }
    return 0;
}

function requestAttemptToken(length) {
    length = parseInt(length, 10);
    if (!state || !contains(state.enabled, length) || !contains(state.unlocked, length)) {
        return;
    }
    if (pendingTokenRequests[length]) {
        return;
    }
    pendingTokenRequests[length] = true;
    const request = Ajax.call([{
        methodname: 'mod_supermastermind_start_attempt',
        args: {
            cmid: cmid,
            codelength: length
        }
    }])[0];
    request.then((res) => {
        delete pendingTokenRequests[length];
        postAttemptTokenToFrame(res);
        return res;
    }).catch((err) => {
        delete pendingTokenRequests[length];
        Notification.exception(err);
    });
}

function scoreGuess(data) {
    const length = parseInt(data.codelength, 10);
    const token = String(data.attempttoken || '');
    const code = String(data.code || '');
    if (!length || !token || !code) {
        return;
    }
    const request = Ajax.call([{
        methodname: 'mod_supermastermind_score_guess',
        args: {
            cmid: cmid,
            attempttoken: token,
            codelength: length,
            code: code
        }
    }])[0];
    request.then((res) => {
        if (!iframe || !iframe.contentWindow || !expectedOrigin) {
            return res;
        }
        iframe.contentWindow.postMessage(Object.assign({
            source: 'supermastermind-host',
            event: 'guessScore',
            attempttoken: token,
            codelength: length,
            code: code
        }, res), expectedOrigin);
        return res;
    }).catch(Notification.exception);
}

function postSecretColorRevealToFrame(token, length, data) {
    if (!iframe || !iframe.contentWindow || !expectedOrigin) {
        return;
    }
    iframe.contentWindow.postMessage(Object.assign({
        source: 'supermastermind-host',
        event: 'secretColorReveal',
        attempttoken: token,
        codelength: length
    }, data), expectedOrigin);
}

function postSecretColorRevealFailureToFrame(token, length) {
    if (!iframe || !iframe.contentWindow || !expectedOrigin) {
        return;
    }
    iframe.contentWindow.postMessage({
        source: 'supermastermind-host',
        event: 'secretColorRevealFailed',
        attempttoken: token,
        codelength: length
    }, expectedOrigin);
}

function revealSecretColor(data) {
    const length = parseInt(data.codelength, 10);
    const token = String(data.attempttoken || '');
    if (!length || !token) {
        return;
    }
    const request = Ajax.call([{
        methodname: 'mod_supermastermind_reveal_color',
        args: {
            cmid: cmid,
            attempttoken: token,
            codelength: length
        }
    }])[0];
    request.then((res) => {
        postSecretColorRevealToFrame(token, length, res);
        return res;
    }).catch((err) => {
        postSecretColorRevealFailureToFrame(token, length);
        Notification.exception(err);
    });
}

function normalizeAttempt(data) {
    return {
        cmid: cmid,
        codelength: parseInt(data.codelength, 10),
        colors: parseInt(data.colors, 10),
        won: !!data.won,
        guesses: parseInt(data.guesses, 10),
        clientpoints: parseFloat(data.points) || 0,
        timems: parseInt(data.timems, 10) || 0,
        timetext: String(data.timetext || ''),
        helped: !!data.helped,
        performancesummary: String(data.performancesummary || ''),
        gamesummary: String(data.gamesummary || ''),
        attempttoken: String(data.attempttoken || '')
    };
}

function handleGameComplete(data) {
    const args = normalizeAttempt(data);
    if (!args.codelength || !args.colors || !args.guesses) {
        return;
    }

    const request = Ajax.call([{
        methodname: 'mod_supermastermind_record_attempt',
        args: args
    }])[0];

    request.then((res) => {
        state.unlocked = res.unlocked || state.unlocked;
        try {
            state.best = JSON.parse(res.bestjson || '[]');
        } catch (e) {
            state.best = state.best || [];
        }
        renderProgress();
        postSettingsToFrame();
        const nextLength = args.won ? nextUnlockedLength(args.codelength) : 0;
        if (nextLength) {
            requestAttemptToken(nextLength);
        } else {
            requestAttemptToken(args.codelength);
        }
        return res;
    }).catch(Notification.exception);
}

function onMessage(e) {
    if (!iframe || e.source !== iframe.contentWindow) return;
    if (!expectedOrigin || e.origin !== expectedOrigin) return;
    const data = e.data;
    if (!data || data.source !== 'supermastermind') return;
    if (data.event === 'gameReady') {
        postSettingsToFrame();
        requestAttemptToken(state.defaultLength || 3);
    } else if (data.event === 'needAttemptToken') {
        requestAttemptToken(data.codelength || state.defaultLength || 3);
    } else if (data.event === 'scoreGuess') {
        scoreGuess(data);
    } else if (data.event === 'revealSecretColor') {
        revealSecretColor(data);
    } else if (data.event === 'gameComplete') {
        handleGameComplete(data);
    }
}

export const init = (payload) => {
    state = Object.assign({}, payload);
    cmid = payload.cmid;
    iframe = document.getElementById('supermastermind-iframe');
    if (!iframe) return;
    expectedOrigin = computeExpectedOrigin(iframe);
    window.addEventListener('message', onMessage);
    iframe.addEventListener('load', postSettingsToFrame);
    renderProgress();
    postSettingsToFrame();
};
