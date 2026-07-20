// Reliable, origin-bound Moodle bridge for the embedded Super Master Mind game.
import Ajax from 'core/ajax';

let cmid = null;
let iframe = null;
let expectedOrigin = null;
let state = null;
let pendingTokenRequests = {};
let pendingCompletions = {};
const REQUEST_TIMEOUT_MS = 15000;

function computeExpectedOrigin(el) {
    try {
        return new URL(el.src, window.location.href).origin;
    } catch (e) {
        return null;
    }
}

function postToFrame(message) {
    if (iframe && iframe.contentWindow && expectedOrigin) {
        iframe.contentWindow.postMessage(Object.assign({source: 'supermastermind-host'}, message), expectedOrigin);
    }
}

function contains(list, value) {
    return (list || []).map((item) => parseInt(item, 10)).indexOf(parseInt(value, 10)) !== -1;
}

function bestForLength(length) {
    return (state.best || []).find((item) => parseInt(item.codelength, 10) === length) || null;
}

function progressSpan(className, text) {
    const span = document.createElement('span');
    span.className = className;
    span.textContent = text;
    return span;
}

function appendDetailPart(container, part) {
    if (container.childNodes.length) {
        container.appendChild(document.createTextNode(' | '));
    }
    container.appendChild(typeof part === 'string' ? document.createTextNode(part) : part);
}

function renderProgress() {
    if (!state) {
        return;
    }
    document.querySelectorAll('.supermastermind-best').forEach((el) => {
        const length = parseInt(el.dataset.length, 10);
        const enabled = contains(state.enabled, length);
        const unlocked = contains(state.unlocked, length);
        const best = bestForLength(length);
        const detail = progressSpan('supermastermind-progress-detail', '');
        el.textContent = '';
        el.style.opacity = enabled ? (unlocked ? '1' : '0.6') : '0.45';
        el.appendChild(progressSpan('supermastermind-progress-length', String(length)));
        el.appendChild(progressSpan('supermastermind-progress-status',
            enabled && unlocked ? state.strings.available : state.strings.locked));
        if (!enabled || !unlocked || !best) {
            detail.textContent = state.strings.noattempt;
        } else {
            if (best.won) {
                const marker = progressSpan('supermastermind-result-won', '✓');
                marker.setAttribute('aria-label', state.strings.won);
                marker.title = state.strings.won;
                appendDetailPart(detail, marker);
            } else {
                appendDetailPart(detail, state.strings.lost);
            }
            appendDetailPart(detail, state.strings.solvedinprefix + ' ' + parseInt(best.guesses, 10));
            appendDetailPart(detail, Math.round(parseFloat(best.points) * 10) / 10 + ' ' + state.strings.points);
            if (String(best.timetext || '').trim()) {
                appendDetailPart(detail, String(best.timetext));
            }
        }
        el.appendChild(detail);
    });
}

function postSettingsToFrame() {
    if (!state) {
        return;
    }
    postToFrame({
        event: 'settings',
        progressionMode: state.progressionMode,
        defaultLength: state.defaultLength || 3,
        enabled: state.enabled || [3, 4, 5, 6, 7],
        unlocked: state.unlocked || [3]
    });
}

function requestAttemptToken(data) {
    const length = parseInt(data.codelength, 10);
    const clienttoken = String(data.clienttoken || '').toLowerCase();
    const requestid = String(data.requestid || '').toLowerCase();
    const replacetoken = String(data.replacetoken || '').toLowerCase();
    const tabsessionid = String(data.tabsessionid || '').toLowerCase();
    if (!/^[a-f0-9]{64}$/.test(clienttoken) || !/^[a-f0-9]{32}$/.test(requestid)
            || !/^[a-f0-9]{32}$/.test(tabsessionid)
            || (replacetoken && !/^[a-f0-9]{64}$/.test(replacetoken))) {
        return;
    }
    if (!state || !contains(state.enabled, length) || !contains(state.unlocked, length) || pendingTokenRequests[length]) {
        return;
    }
    pendingTokenRequests[length] = requestid;
    Ajax.call([{
        methodname: 'mod_supermastermind_start_attempt',
        args: {
            cmid: cmid,
            codelength: length,
            clienttoken: clienttoken,
            requestid: requestid,
            tabsessionid: tabsessionid,
            replacetoken: replacetoken
        }
    }], true, true, false, REQUEST_TIMEOUT_MS)[0].then((res) => {
        if (pendingTokenRequests[length] !== requestid) {
            return res;
        }
        delete pendingTokenRequests[length];
        postToFrame(Object.assign({event: 'attemptToken'}, res));
        return res;
    }).catch((err) => {
        if (pendingTokenRequests[length] === requestid) {
            delete pendingTokenRequests[length];
        }
        const errorcode = String(err && (err.errorcode || err.errorCode) || '');
        const message = errorcode === 'toomanyunfinished'
            ? 'Eight games already have guesses in progress. Finish one of those games before starting another.'
            : 'Moodle could not start the game. Check your connection and try again.';
        postToFrame({
            event: 'attemptTokenFailed',
            codelength: length,
            requestid: requestid,
            message: message
        });
    });
}

function scoreGuess(data) {
    const length = parseInt(data.codelength, 10);
    const token = String(data.attempttoken || '');
    const code = String(data.code || '');
    const requestid = String(data.requestid || '').toLowerCase();
    if (!length || !token || !code || !/^[a-f0-9]{32}$/.test(requestid)) {
        return;
    }
    Ajax.call([{
        methodname: 'mod_supermastermind_score_guess',
        args: {cmid: cmid, attempttoken: token, codelength: length, code: code, requestid: requestid}
    }], true, true, false, REQUEST_TIMEOUT_MS)[0].then((res) => {
        postToFrame(Object.assign({
            event: 'guessScore', attempttoken: token, codelength: length, code: code, requestid: requestid
        }, res));
        return res;
    }).catch((err) => {
        postToFrame({
            event: 'guessScoreFailed',
            attempttoken: token,
            codelength: length,
            code: code,
            requestid: requestid
        });
        return err;
    });
}

function revealSecretColor(data) {
    const length = parseInt(data.codelength, 10);
    const token = String(data.attempttoken || '');
    const requestid = String(data.requestid || '').toLowerCase();
    if (!length || !token || !/^[a-f0-9]{32}$/.test(requestid)) {
        return;
    }
    Ajax.call([{
        methodname: 'mod_supermastermind_reveal_color',
        args: {cmid: cmid, attempttoken: token, codelength: length, requestid: requestid}
    }], true, true, false, REQUEST_TIMEOUT_MS)[0].then((res) => {
        postToFrame(Object.assign({
            event: 'secretColorReveal', attempttoken: token, codelength: length, requestid: requestid
        }, res));
        return res;
    }).catch((err) => {
        postToFrame({
            event: 'secretColorRevealFailed',
            attempttoken: token,
            codelength: length,
            requestid: requestid
        });
        return err;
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
    const completionKey = args.attempttoken;
    if (!args.codelength || !args.colors || !args.guesses || !completionKey || pendingCompletions[completionKey]) {
        return;
    }
    pendingCompletions[completionKey] = true;
    Ajax.call([{
        methodname: 'mod_supermastermind_record_attempt',
        args: args
    }], true, true, false, REQUEST_TIMEOUT_MS)[0].then((res) => {
        delete pendingCompletions[completionKey];
        state.unlocked = res.unlocked || state.unlocked;
        try {
            state.best = JSON.parse(res.bestjson || '[]');
        } catch (e) {
            state.best = state.best || [];
        }
        renderProgress();
        postToFrame({event: 'attemptSaved', attempttoken: completionKey, codelength: args.codelength});
        postSettingsToFrame();
        return res;
    }).catch((err) => {
        delete pendingCompletions[completionKey];
        postToFrame({event: 'attemptSaveFailed', attempttoken: completionKey, codelength: args.codelength});
        return err;
    });
}

function injectIntegration() {
    if (!iframe || !iframe.contentDocument || !iframe.contentDocument.head
            || iframe.contentDocument.getElementById('smm-moodle-integration')) {
        return;
    }
    if (!iframe.contentWindow.SupermastermindMoodleRecoveryStore) {
        if (iframe.contentDocument.getElementById('smm-moodle-recovery-store')) {
            return;
        }
        const recovery = iframe.contentDocument.createElement('script');
        recovery.id = 'smm-moodle-recovery-store';
        recovery.src = new URL('moodle-recovery-store.js', iframe.src).href;
        recovery.onload = injectIntegration;
        iframe.contentDocument.head.appendChild(recovery);
        return;
    }
    const script = iframe.contentDocument.createElement('script');
    script.id = 'smm-moodle-integration';
    script.src = new URL('moodle-integration.js', iframe.src).href;
    script.onload = postSettingsToFrame;
    iframe.contentDocument.head.appendChild(script);
}

function onFrameLoad() {
    injectIntegration();
    postSettingsToFrame();
}

function onMessage(e) {
    if (!iframe || e.source !== iframe.contentWindow || !expectedOrigin || e.origin !== expectedOrigin) {
        return;
    }
    const data = e.data;
    if (!data || data.source !== 'supermastermind') {
        return;
    }
    if (data.event === 'gameReady') {
        postSettingsToFrame();
    } else if (data.event === 'needAttemptToken') {
        requestAttemptToken(data);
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
    if (!iframe) {
        return;
    }
    expectedOrigin = computeExpectedOrigin(iframe);
    window.addEventListener('message', onMessage);
    iframe.addEventListener('load', onFrameLoad);
    renderProgress();
    onFrameLoad();
};
