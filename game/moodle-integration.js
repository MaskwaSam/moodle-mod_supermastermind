/* Moodle-only reliability, message security, and keyboard access layer. */
(function() {
    'use strict';

    if (new URLSearchParams(window.location.search).get('moodle') !== '1') {
        return;
    }

    const earlyParentOrigin = new URL(document.referrer || window.location.href).origin;
    window.addEventListener('message', function(event) {
        if (event.source !== window.parent || event.origin !== earlyParentOrigin) {
            event.stopImmediatePropagation();
        }
    }, true);

    // The parent may inject this file while the parser is still loading the legacy game.
    if (typeof supermastermindMoodleMode !== 'function') {
        const scriptUrl = document.currentScript.src;
        const waitForGame = function() {
            if (typeof supermastermindMoodleMode === 'function') {
                const script = document.createElement('script');
                script.src = scriptUrl + (scriptUrl.includes('?') ? '&' : '?') + 'ready=1';
                document.head.appendChild(script);
            } else {
                window.setTimeout(waitForGame, 25);
            }
        };
        window.setTimeout(waitForGame, 0);
        return;
    }
    if (!supermastermindMoodleMode()) {
        return;
    }

    const parentOrigin = earlyParentOrigin;
    const retryLimit = 3;
    const tokenRetries = {};
    const tokenStartOperations = {};
    const settledCompletionTokens = new Set();
    const restoredCompletionQueue = [];
    let pendingCompletion = null;
    let completionPreparing = null;
    let forcedResetInProgress = false;
    const completionStoragePrefix = 'supermastermind.pending-completion.v2:'
        + String(window.location.hash || window.location.search || window.location.pathname) + ':';
    const legacyCompletionStorageKey = 'supermastermind.pending-completion.v1:'
        + String(window.location.hash || window.location.search || window.location.pathname);
    const recoveryStore = window.SupermastermindMoodleRecoveryStore.create(
        window.localStorage,
        completionStoragePrefix
    );

    function randomHex(byteLength) {
        if (!window.crypto || typeof window.crypto.getRandomValues !== 'function') {
            throw new Error('Secure random generation is unavailable.');
        }
        const bytes = new Uint8Array(byteLength);
        window.crypto.getRandomValues(bytes);
        return Array.from(bytes, function(value) {
            return value.toString(16).padStart(2, '0');
        }).join('');
    }

    function requestId() {
        return randomHex(16);
    }

    function tabSessionId() {
        const key = 'supermastermind.tab-session.v1';
        let value = window.sessionStorage.getItem(key) || '';
        if (!/^[a-f0-9]{32}$/.test(value)) {
            value = randomHex(16);
            window.sessionStorage.setItem(key, value);
        }
        return value;
    }

    function clearAccessibleGameFeedback() {
        const summary = document.getElementById('smm-accessible-summary');
        const history = document.getElementById('smm-accessible-history');
        if (summary) {
            summary.textContent = 'A new game is ready. No guesses have been scored.';
        }
        if (history) {
            history.textContent = '';
        }
    }

    function recordAccessibleScore(data, pending) {
        const history = document.getElementById('smm-accessible-history');
        const summary = document.getElementById('smm-accessible-summary');
        const guesses = Number(data.guesses);
        const black = Number(data.black);
        const white = Number(data.white);
        const detail = 'Guess ' + guesses + ': ' + pending.code + '. '
            + black + ' black, ' + white + ' white.';
        if (history) {
            const item = document.createElement('li');
            item.textContent = detail;
            history.appendChild(item);
        }
        let stateText;
        if (data.completed) {
            stateText = data.won ? 'Game won in ' + guesses + ' guesses.' : 'Game over. The code was not solved.';
        } else {
            stateText = (nbMaxAttempts - guesses) + ' guesses remain.';
        }
        if (summary) {
            summary.textContent = stateText;
        }
        announce(detail + ' ' + stateText);
    }

    function postToParent(message) {
        window.parent.postMessage(message, parentOrigin);
    }

    function announce(message) {
        const live = document.getElementById('smm-keyboard-status');
        if (live) {
            live.textContent = '';
            window.setTimeout(function() {
                live.textContent = message;
            }, 10);
        }
    }

    function clearOperationTimer(operation) {
        if (operation && operation.timer) {
            window.clearTimeout(operation.timer);
            operation.timer = null;
        }
    }

    function postPendingScore() {
        const pending = supermastermindMoodlePendingScoreCode;
        if (!pending || pending.manual) {
            return;
        }
        clearOperationTimer(pending);
        try {
            pending.waiting = true;
            postToParent({
                source: 'supermastermind',
                event: 'scoreGuess',
                attempttoken: pending.token,
                codelength: pending.codelength,
                code: pending.code,
                requestid: pending.requestid
            });
            pending.timer = window.setTimeout(handleScoreFailure, 20000);
        } catch (error) {
            handleScoreFailure();
        }
    }

    function handleScoreFailure() {
        const pending = supermastermindMoodlePendingScoreCode;
        if (!pending || !pending.waiting) {
            return;
        }
        pending.waiting = false;
        clearOperationTimer(pending);
        scheduleScoreRetry();
    }

    function scheduleScoreRetry() {
        const pending = supermastermindMoodlePendingScoreCode;
        if (!pending || pending.manual || pending.timer) {
            return;
        }
        if (pending.retries >= retryLimit) {
            pending.manual = true;
            announce('The guess could not be scored. Retry it or discard this game.');
            refreshKeyboardControls();
            return;
        }
        pending.retries++;
        announce('Scoring the guess. Retrying automatically.');
        pending.timer = window.setTimeout(function() {
            pending.timer = null;
            postPendingScore();
        }, pending.retries * 750);
    }

    function postPendingReveal() {
        const pending = supermastermindMoodlePendingReveal;
        if (!pending || pending.manual) {
            return;
        }
        clearOperationTimer(pending);
        try {
            pending.waiting = true;
            postToParent({
                source: 'supermastermind',
                event: 'revealSecretColor',
                attempttoken: pending.token,
                codelength: pending.codelength,
                requestid: pending.requestid
            });
            pending.timer = window.setTimeout(handleRevealFailure, 20000);
        } catch (error) {
            handleRevealFailure();
        }
    }

    function handleRevealFailure() {
        const pending = supermastermindMoodlePendingReveal;
        if (!pending || !pending.waiting) {
            return;
        }
        pending.waiting = false;
        clearOperationTimer(pending);
        scheduleRevealRetry();
    }

    function scheduleRevealRetry() {
        const pending = supermastermindMoodlePendingReveal;
        if (!pending || pending.manual || pending.timer) {
            return;
        }
        if (pending.retries >= retryLimit) {
            pending.manual = true;
            announce('The color could not be revealed. Retry it or discard this game.');
            refreshKeyboardControls();
            return;
        }
        pending.retries++;
        announce('Revealing a color. Retrying automatically.');
        pending.timer = window.setTimeout(function() {
            pending.timer = null;
            postPendingReveal();
        }, pending.retries * 750);
    }

    function removePersistedCompletion(token) {
        try {
            recoveryStore.remove(token);
        } catch (error) {
            // Recovery remains available in memory for the current page.
        }
    }

    function persistCompletion(completion) {
        completion = completion || pendingCompletion;
        if (!completion || !completion.token || !completion.payload) {
            return;
        }
        try {
            recoveryStore.save(completion);
        } catch (error) {
            // The game already requires storage; keep the in-memory recovery path available.
        }
    }

    function restoreCompletions() {
        try {
            recoveryStore.migrateLegacy(legacyCompletionStorageKey);
            return recoveryStore.restore();
        } catch (error) {
            return [];
        }
    }

    function activateNextRestoredCompletion() {
        if (pendingCompletion || !restoredCompletionQueue.length) {
            return;
        }
        pendingCompletion = restoredCompletionQueue.shift();
        announce('Restoring an unsaved completed game.');
        persistCompletion();
        sendCompletion();
        refreshKeyboardControls();
    }

    // Reject forged host messages before the legacy bubble listener can see them.
    window.addEventListener('message', function(event) {
        if (event.source !== window.parent || event.origin !== parentOrigin) {
            event.stopImmediatePropagation();
            return;
        }
        const data = event.data;
        if (!data || data.source !== 'supermastermind-host') {
            return;
        }
        if (data.event === 'attemptTokenFailed') {
            const length = Number(data.codelength);
            const operation = tokenStartOperations[length];
            if (!operation || operation.requestid !== String(data.requestid || '')) {
                return;
            }
            delete supermastermindMoodleTokenRequests[length];
            operation.waiting = false;
            operation.failureMessage = String(data.message || '').trim();
            tokenRetries[length] = (tokenRetries[length] || 0) + 1;
            if (tokenRetries[length] <= retryLimit) {
                window.setTimeout(function() {
                    supermastermindRequestMoodleAttemptToken(length, operation.replacetoken);
                }, tokenRetries[length] * 750);
            } else {
                operation.manual = true;
                announce((operation.failureMessage || 'Could not start the game.')
                    + ' Use Retry start to try the same safe operation again.');
                refreshKeyboardControls();
            }
        } else if (data.event === 'guessScoreFailed') {
            const pending = supermastermindMoodlePendingScoreCode;
            if (pending && pending.token === String(data.attempttoken || '')
                    && pending.code === String(data.code || '')
                    && pending.requestid === String(data.requestid || '')) {
                handleScoreFailure();
            }
        } else if (data.event === 'attemptSaved') {
            if (pendingCompletion && pendingCompletion.token === String(data.attempttoken || '')) {
                const savedToken = pendingCompletion.token;
                clearOperationTimer(pendingCompletion);
                settledCompletionTokens.add(savedToken);
                removePersistedCompletion(savedToken);
                if (completionPreparing && completionPreparing.token === savedToken) {
                    clearOperationTimer(completionPreparing);
                    completionPreparing = null;
                }
                pendingCompletion = null;
                announce('Game saved.');
                main_graph_update_needed = true;
                draw_graphic();
                refreshKeyboardControls();
                activateNextRestoredCompletion();
            }
        } else if (data.event === 'attemptSaveFailed') {
            if (pendingCompletion && pendingCompletion.token === String(data.attempttoken || '')) {
                handleCompletionFailure();
            }
        } else if (data.event === 'attemptToken') {
            const length = Number(data.codelength);
            const operation = tokenStartOperations[length];
            if (operation && operation.requestid === String(data.requestid || '')) {
                delete tokenStartOperations[length];
            }
            tokenRetries[length] = 0;
        } else if (data.event === 'settings') {
            window.setTimeout(refreshKeyboardControls, 0);
        }
    }, true);

    // Override every gameplay message sender with an exact-origin version.
    supermastermindRequestMoodleAttemptToken = function(length, replaceToken) {
        length = Number(length || nbColumns || supermastermindMoodleSettings.defaultLength || 3);
        if (!supermastermindMoodleLengthAllowed(length)) {
            return;
        }
        const queue = supermastermindMoodleAttemptTokens[length] || [];
        if (queue.length || supermastermindMoodleTokenRequests[length]) {
            return;
        }
        replaceToken = String(replaceToken || '');
        let operation = tokenStartOperations[length];
        if (!operation || (replaceToken && operation.replacetoken !== replaceToken)) {
            try {
                operation = {
                    codelength: length,
                    clienttoken: randomHex(32),
                    requestid: requestId(),
                    tabsessionid: tabSessionId(),
                    replacetoken: replaceToken,
                    manual: false,
                    waiting: false
                };
            } catch (error) {
                announce('A secure game token could not be created in this browser.');
                return;
            }
            tokenStartOperations[length] = operation;
            tokenRetries[length] = 0;
        }
        if (operation.manual) {
            refreshKeyboardControls();
            return;
        }
        supermastermindMoodleTokenRequests[length] = true;
        operation.waiting = true;
        try {
            postToParent({
                source: 'supermastermind',
                event: 'needAttemptToken',
                codelength: length,
                clienttoken: operation.clienttoken,
                requestid: operation.requestid,
                tabsessionid: operation.tabsessionid,
                replacetoken: operation.replacetoken
            });
        } catch (error) {
            delete supermastermindMoodleTokenRequests[length];
            operation.waiting = false;
        }
    };

    supermastermindApplyMoodleAttemptToken = function(length) {
        if (currentAttemptNumber > 1) {
            return false;
        }
        length = Number(length);
        if (supermastermindMoodleActiveAttempt
                && supermastermindMoodleActiveAttempt.gameCnt === game_cnt
                && Number(supermastermindMoodleActiveAttempt.codelength) === length) {
            return true;
        }
        const queue = supermastermindMoodleAttemptTokens[length] || [];
        if (!queue.length) {
            return false;
        }
        const attempt = queue.shift();
        attempt.gameCnt = game_cnt;
        supermastermindMoodleActiveAttempt = attempt;
        supermastermindMoodlePendingScoreCode = null;
        supermastermindMoodleScoredGuess = null;
        forcedResetInProgress = false;
        delete tokenStartOperations[length];
        clearAccessibleGameFeedback();
        window.setTimeout(refreshKeyboardControls, 0);
        return true;
    };

    supermastermindRequestMoodleScore = function(code) {
        if (!supermastermindMoodleActiveAttempt || supermastermindMoodlePendingScoreCode !== null) {
            return;
        }
        const token = String(supermastermindMoodleActiveAttempt.token || '');
        if (!token || Number(supermastermindMoodleActiveAttempt.codelength) !== nbColumns) {
            return;
        }
        const codeString = supermastermindMoodleCodeToString(code);
        supermastermindMoodlePendingScoreCode = {
            token: token,
            codelength: nbColumns,
            code: codeString,
            rawcode: code,
            requestid: requestId(),
            retries: 0,
            manual: false,
            waiting: false,
            timer: null
        };
        postPendingScore();
    };

    supermastermindRequestMoodleReveal = function() {
        if (!supermastermindMoodleActiveAttempt || supermastermindMoodlePendingReveal !== null
                || supermastermindMoodlePendingScoreCode !== null) {
            return;
        }
        const token = String(supermastermindMoodleActiveAttempt.token || '');
        if (!token || Number(supermastermindMoodleActiveAttempt.codelength) !== nbColumns) {
            return;
        }
        supermastermindMoodlePendingReveal = {
            token: token,
            codelength: nbColumns,
            requestid: requestId(),
            retries: 0,
            manual: false,
            waiting: false,
            timer: null
        };
        main_graph_update_needed = true;
        draw_graphic();
        postPendingReveal();
    };

    function sendCompletion() {
        if (!pendingCompletion || pendingCompletion.manual) {
            return;
        }
        clearOperationTimer(pendingCompletion);
        try {
            pendingCompletion.waiting = true;
            postToParent(pendingCompletion.payload);
            pendingCompletion.timer = window.setTimeout(function() {
                handleCompletionFailure();
            }, 20000);
        } catch (error) {
            handleCompletionFailure();
        }
    }

    function handleCompletionFailure() {
        if (!pendingCompletion || !pendingCompletion.waiting) {
            return;
        }
        pendingCompletion.waiting = false;
        clearOperationTimer(pendingCompletion);
        if (pendingCompletion.retries >= retryLimit) {
            pendingCompletion.manual = true;
            persistCompletion();
            announce('The completed game could not be saved. Retry the save or discard it.');
            refreshKeyboardControls();
            return;
        }
        pendingCompletion.retries++;
        persistCompletion();
        announce('Saving game. Retrying automatically.');
        pendingCompletion.timer = window.setTimeout(sendCompletion,
            Math.min(15000, 1000 * Math.pow(2, pendingCompletion.retries)));
    }

    function setPayloadPerformanceComplete(payload, performanceComplete) {
        try {
            const performance = JSON.parse(payload.performancesummary || '{}');
            performance.complete = !!performanceComplete;
            payload.performancesummary = JSON.stringify(performance);
            const game = JSON.parse(payload.gamesummary || '{}');
            game.performanceComplete = !!performanceComplete;
            payload.gamesummary = JSON.stringify(game);
        } catch (error) {
            // The builders return JSON; the server bounds optional analysis if malformed.
        }
    }

    function finishCompletionPreparation(performanceComplete) {
        if (!completionPreparing || !pendingCompletion
                || completionPreparing.token !== pendingCompletion.token) {
            return;
        }
        clearOperationTimer(completionPreparing);
        const preparedToken = completionPreparing.token;
        completionPreparing = null;
        const payload = supermastermindBuildMoodleAttemptPayload();
        if (!payload.attempttoken || String(payload.attempttoken) !== preparedToken) {
            announce('This completed game has no server token and cannot be saved.');
            refreshKeyboardControls();
            return;
        }
        setPayloadPerformanceComplete(payload, performanceComplete);
        pendingCompletion.payload = payload;
        persistCompletion();
        announce(performanceComplete
            ? 'Saving completed game.'
            : 'Performance analysis timed out. Saving the completed game without final performance data.');
        sendCompletion();
        refreshKeyboardControls();
    }

    function pollCompletionPerformance() {
        if (!completionPreparing || completionPreparing.pageGameCnt !== game_cnt || gameOnGoing()
                || !supermastermindMoodleActiveAttempt
                || String(supermastermindMoodleActiveAttempt.token || '') !== completionPreparing.token) {
            if (completionPreparing) {
                clearOperationTimer(completionPreparing);
            }
            completionPreparing = null;
            refreshKeyboardControls();
            return;
        }
        if (allPerformancesFilled()) {
            finishCompletionPreparation(true);
            return;
        }
        if (Date.now() >= completionPreparing.deadline) {
            finishCompletionPreparation(false);
            return;
        }
        completionPreparing.timer = window.setTimeout(pollCompletionPerformance, 250);
    }

    supermastermindReportMoodleCompletion = function() {
        if (gameOnGoing() || !supermastermindMoodleActiveAttempt) {
            return;
        }
        const token = String(supermastermindMoodleActiveAttempt.token || '');
        if (!token || settledCompletionTokens.has(token)) {
            return;
        }
        if (pendingCompletion && pendingCompletion.token === token) {
            return;
        }
        if (completionPreparing && completionPreparing.token === token) {
            return;
        }
        const payload = supermastermindBuildMoodleAttemptPayload();
        if (!payload.attempttoken || String(payload.attempttoken) !== token) {
            announce('This completed game has no server token and cannot be saved.');
            refreshKeyboardControls();
            return;
        }
        const performanceComplete = allPerformancesFilled();
        setPayloadPerformanceComplete(payload, performanceComplete);
        pendingCompletion = {
            token: token,
            payload: payload,
            pageGameCnt: game_cnt,
            retries: 0,
            manual: false,
            waiting: false,
            restored: false,
            timer: null
        };
        // Persist before the optional performance wait so a reload can always resume the save.
        persistCompletion();
        if (performanceComplete) {
            announce('Saving completed game.');
            sendCompletion();
            refreshKeyboardControls();
            return;
        }
        completionPreparing = {
            token: token,
            pageGameCnt: game_cnt,
            deadline: Date.now() + 15000,
            timer: null
        };
        announce('Finishing performance analysis before saving.');
        pollCompletionPerformance();
        refreshKeyboardControls();
    };

    const originalBusy = supermastermindMoodleBusy;
    supermastermindMoodleBusy = function() {
        return originalBusy() || pendingCompletion !== null || completionPreparing !== null
            || forcedResetInProgress || !supermastermindMoodleActiveAttempt
            || supermastermindMoodleActiveAttempt.gameCnt !== game_cnt;
    };

    const originalNewGame = newGameButtonClick;
    const originalDelayedNewGame = newGameButtonClick_delayed;
    newGameButtonClick_delayed = function(skipTransition) {
        if (!forcedResetInProgress && (pendingCompletion !== null || completionPreparing !== null
                || supermastermindMoodlePendingScoreCode !== null
                || supermastermindMoodlePendingReveal !== null)) {
            announce('Resolve the pending game operation before resetting the board.');
            return;
        }
        originalDelayedNewGame(skipTransition);
    };

    newGameButtonClick = function(length, skipTransition) {
        if (pendingCompletion !== null || completionPreparing !== null
                || supermastermindMoodlePendingScoreCode !== null
                || supermastermindMoodlePendingReveal !== null) {
            announce('Resolve the pending game operation before starting a new game.');
            return;
        }
        originalNewGame(length, skipTransition);
    };

    const originalReceiveScore = supermastermindReceiveMoodleGuessScore;
    supermastermindReceiveMoodleGuessScore = function(data) {
        const pending = supermastermindMoodlePendingScoreCode;
        if (!pending || pending.token !== String(data.attempttoken || '')
                || pending.codelength !== Number(data.codelength)
                || pending.code !== String(data.code || '')
                || pending.requestid !== String(data.requestid || '')) {
            return;
        }
        clearOperationTimer(pending);
        pending.waiting = false;
        originalReceiveScore(data);
        recordAccessibleScore(data, pending);
        refreshKeyboardControls();
        supermastermindReportMoodleCompletion();
    };

    const originalReceiveReveal = supermastermindReceiveMoodleSecretColorReveal;
    supermastermindReceiveMoodleSecretColorReveal = function(data) {
        const pending = supermastermindMoodlePendingReveal;
        if (!pending || pending.token !== String(data.attempttoken || '')
                || pending.codelength !== Number(data.codelength)
                || pending.requestid !== String(data.requestid || '')) {
            return;
        }
        clearOperationTimer(pending);
        pending.waiting = false;
        originalReceiveReveal(data);
        announce('Color ' + Number(data.color) + ' revealed at position ' + Number(data.position) + '.');
        refreshKeyboardControls();
    };

    supermastermindReceiveMoodleSecretColorRevealFailed = function(data) {
        const pending = supermastermindMoodlePendingReveal;
        if (pending && pending.token === String(data.attempttoken || '')
                && pending.codelength === Number(data.codelength)
                && pending.requestid === String(data.requestid || '')) {
            handleRevealFailure();
        }
    };

    function pendingRecovery() {
        if (supermastermindMoodlePendingScoreCode && supermastermindMoodlePendingScoreCode.manual) {
            return {type: 'score', operation: supermastermindMoodlePendingScoreCode};
        }
        if (supermastermindMoodlePendingReveal && supermastermindMoodlePendingReveal.manual) {
            return {type: 'reveal', operation: supermastermindMoodlePendingReveal};
        }
        if (pendingCompletion && pendingCompletion.manual) {
            return {type: 'completion', operation: pendingCompletion};
        }
        const preferredStart = tokenStartOperations[Number(nbColumns)];
        if (preferredStart && preferredStart.manual) {
            return {type: 'start', operation: preferredStart};
        }
        const manualStart = Object.values(tokenStartOperations).find(function(operation) {
            return operation.manual;
        });
        if (manualStart) {
            return {type: 'start', operation: manualStart};
        }
        return null;
    }

    function retryPendingOperation() {
        const recovery = pendingRecovery();
        if (!recovery) {
            return;
        }
        recovery.operation.retries = 0;
        recovery.operation.manual = false;
        recovery.operation.waiting = false;
        clearOperationTimer(recovery.operation);
        if (recovery.type === 'score') {
            postPendingScore();
        } else if (recovery.type === 'reveal') {
            postPendingReveal();
        } else if (recovery.type === 'start') {
            tokenRetries[recovery.operation.codelength] = 0;
            delete supermastermindMoodleTokenRequests[recovery.operation.codelength];
            supermastermindRequestMoodleAttemptToken(
                recovery.operation.codelength,
                recovery.operation.replacetoken
            );
        } else {
            recovery.operation.waiting = false;
            persistCompletion();
            sendCompletion();
        }
        announce('Retrying the pending operation.');
        refreshKeyboardControls();
    }

    function discardPendingOperation() {
        const recovery = pendingRecovery();
        if (!recovery) {
            return;
        }
        clearOperationTimer(recovery.operation);
        if (recovery.type === 'completion') {
            const discardedToken = pendingCompletion.token;
            settledCompletionTokens.add(discardedToken);
            removePersistedCompletion(discardedToken);
            if (completionPreparing && completionPreparing.token === discardedToken) {
                clearOperationTimer(completionPreparing);
                completionPreparing = null;
            }
            pendingCompletion = null;
            announce('Pending game save discarded.');
            activateNextRestoredCompletion();
        } else {
            forcedResetInProgress = true;
            supermastermindMoodlePendingScoreCode = null;
            supermastermindMoodlePendingReveal = null;
            announce('Uncertain game discarded. Starting a fresh game.');
            // Discard is already explicit confirmation. Reset synchronously without the
            // legacy confirmation/delay path. The legacy reset keeps the abandoned token
            // addressable and passes it to the atomic replacement request.
            originalDelayedNewGame(true);
        }
        main_graph_update_needed = true;
        draw_graphic();
        refreshKeyboardControls();
    }

    function chooseColor(color) {
        if (!gameOnGoing() || supermastermindMoodleBusy() || !smmCodeHandler
                || color < 1 || color > nbColors) {
            return;
        }
        for (let column = 1; column <= nbColumns; column++) {
            if (smmCodeHandler.getColor(currentCode, column) === emptyColor) {
                playAColor(color, column);
                announce('Color ' + color + ' selected for position ' + column + '.');
                return;
            }
        }
    }

    function refreshKeyboardControls() {
        const select = document.getElementById('smm-keyboard-length');
        if (!select) {
            return;
        }
        const ready = typeof gamesolver_blob !== 'undefined' && gamesolver_blob !== null && scriptsFullyLoaded;
        select.textContent = '';
        (supermastermindMoodleSettings.enabled || []).forEach(function(length) {
            length = Number(length);
            const option = document.createElement('option');
            option.value = String(length);
            option.textContent = 'Code length ' + length + (supermastermindMoodleLengthAllowed(length) ? '' : ' (locked)');
            option.disabled = !supermastermindMoodleLengthAllowed(length);
            option.selected = length === Number(nbColumns);
            select.appendChild(option);
        });
        const unfinishedGame = gameOnGoing() && currentAttemptNumber > 1;
        select.disabled = !ready || supermastermindMoodleBusy() || unfinishedGame;
        document.querySelectorAll('[data-smm-color]').forEach(function(button) {
            const unavailable = Number(button.dataset.smmColor) > nbColors;
            button.hidden = unavailable;
            button.disabled = !ready || unavailable || supermastermindMoodleBusy();
        });
        const reset = document.getElementById('smm-keyboard-reset');
        const reveal = document.getElementById('smm-keyboard-reveal');
        const next = document.getElementById('smm-keyboard-new');
        const retry = document.getElementById('smm-keyboard-retry');
        const discard = document.getElementById('smm-keyboard-discard');
        const recovery = pendingRecovery();
        if (reset) {
            reset.disabled = !ready || !gameOnGoing() || supermastermindMoodleBusy();
        }
        if (reveal) {
            reveal.disabled = !ready || supermastermindMoodleBusy() || !gameOnGoing()
                || typeof revealSecretColorButtonObject === 'undefined'
                || revealSecretColorButtonObject.disabled;
        }
        if (next) {
            next.disabled = !ready || supermastermindMoodleBusy();
        }
        if (retry) {
            retry.hidden = !recovery;
            retry.disabled = !recovery;
            retry.textContent = recovery && recovery.type === 'completion'
                ? 'Retry save'
                : (recovery && recovery.type === 'start' ? 'Retry start' : 'Retry operation');
        }
        if (discard) {
            discard.hidden = !recovery || recovery.type === 'start';
            discard.disabled = !recovery || recovery.type === 'start';
            discard.textContent = recovery && recovery.type === 'completion' ? 'Discard save' : 'Discard game';
        }
    }

    function installKeyboardControls() {
        const canvas = document.getElementById('my_canvas_id');
        if (!canvas || document.getElementById('smm-keyboard-controls')) {
            return;
        }
        canvas.tabIndex = 0;
        canvas.setAttribute('role', 'img');
        canvas.setAttribute('aria-label',
            'Super Master Mind visual board. Game controls and a text history follow.');
        canvas.setAttribute('aria-describedby', 'smm-accessible-summary smm-accessible-history');
        document.querySelectorAll('[onfocus]').forEach(function(control) {
            control.removeAttribute('onfocus');
        });

        const panel = document.createElement('div');
        panel.id = 'smm-keyboard-controls';
        panel.setAttribute('role', 'group');
        panel.setAttribute('aria-label', 'Keyboard game controls');
        panel.style.cssText = 'position:fixed;left:0;right:0;bottom:0;z-index:100000;display:flex;flex-wrap:wrap;gap:6px;align-items:center;padding:8px;background:#f5f7f8;color:#111;box-shadow:0 -2px 6px rgba(0,0,0,.25);';

        const controlStyles = document.createElement('style');
        controlStyles.textContent = '#smm-keyboard-controls select,#smm-keyboard-controls button{box-sizing:border-box;min-height:44px;min-width:44px;padding:8px 10px;font-size:16px;line-height:1.2;border-radius:6px}'
            + '#smm-keyboard-controls select{max-width:100%}'
            + '#smm-keyboard-controls button:focus-visible,#smm-keyboard-controls select:focus-visible{outline:3px solid #0b57d0;outline-offset:2px}'
            + '@media(max-width:520px){#smm-keyboard-controls{gap:5px!important;padding:6px!important}'
            + '#smm-keyboard-controls select,#smm-keyboard-controls button{min-height:44px;padding:7px 9px}}';
        document.head.appendChild(controlStyles);

        const select = document.createElement('select');
        select.id = 'smm-keyboard-length';
        select.setAttribute('aria-label', 'Code length');
        select.addEventListener('change', function() {
            if (gameOnGoing() && currentAttemptNumber > 1) {
                announce('Finish or explicitly start a new game before changing code length.');
                refreshKeyboardControls();
                return;
            }
            const selectedLength = Number(select.value);
            if (typeof nbColumnsRadioObjects !== 'undefined') {
                Array.from(nbColumnsRadioObjects).forEach(function(radio) {
                    radio.checked = Number(radio.value) === selectedLength;
                });
            }
            localStorage.previousNbColumns = selectedLength;
            newGameButtonClick(selectedLength);
            window.setTimeout(refreshKeyboardControls, 0);
        });
        panel.appendChild(select);

        for (let color = 1; color <= 10; color++) {
            const button = document.createElement('button');
            button.type = 'button';
            button.dataset.smmColor = String(color);
            button.textContent = String(color);
            button.setAttribute('aria-label', 'Choose color ' + color);
            button.addEventListener('click', chooseColor.bind(null, color));
            panel.appendChild(button);
        }

        const reset = document.createElement('button');
        reset.id = 'smm-keyboard-reset';
        reset.type = 'button';
        reset.textContent = 'Reset code';
        reset.addEventListener('click', function() {
            if (!supermastermindMoodleBusy()) {
                resetCurrentCodeButtonClick();
            }
        });
        panel.appendChild(reset);

        const reveal = document.createElement('button');
        reveal.id = 'smm-keyboard-reveal';
        reveal.type = 'button';
        reveal.textContent = 'Reveal color';
        reveal.addEventListener('click', function() {
            if (!reveal.disabled) {
                revealSecretColorButtonClick();
            }
        });
        panel.appendChild(reveal);

        const next = document.createElement('button');
        next.id = 'smm-keyboard-new';
        next.type = 'button';
        next.textContent = 'New game';
        next.addEventListener('click', function() {
            if (!supermastermindMoodleBusy()) {
                newGameButtonClick(0);
            }
        });
        panel.appendChild(next);

        const retry = document.createElement('button');
        retry.id = 'smm-keyboard-retry';
        retry.type = 'button';
        retry.textContent = 'Retry operation';
        retry.hidden = true;
        retry.addEventListener('click', retryPendingOperation);
        panel.appendChild(retry);

        const discard = document.createElement('button');
        discard.id = 'smm-keyboard-discard';
        discard.type = 'button';
        discard.textContent = 'Discard game';
        discard.hidden = true;
        discard.addEventListener('click', discardPendingOperation);
        panel.appendChild(discard);

        const feedback = document.createElement('section');
        feedback.id = 'smm-accessible-feedback';
        feedback.setAttribute('role', 'region');
        feedback.setAttribute('aria-label', 'Game feedback');
        feedback.style.cssText = 'position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;';
        const summary = document.createElement('p');
        summary.id = 'smm-accessible-summary';
        summary.textContent = 'Waiting for a game token.';
        feedback.appendChild(summary);
        const history = document.createElement('ol');
        history.id = 'smm-accessible-history';
        history.setAttribute('aria-label', 'Scored guess history');
        feedback.appendChild(history);
        panel.appendChild(feedback);

        const live = document.createElement('span');
        live.id = 'smm-keyboard-status';
        live.setAttribute('role', 'status');
        live.setAttribute('aria-live', 'polite');
        live.style.cssText = 'position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0);';
        panel.appendChild(live);
        document.body.insertBefore(panel, document.body.firstChild);
        let lastPanelHeight = -1;
        const updatePanelInset = function() {
            const height = Math.ceil(panel.getBoundingClientRect().height);
            document.documentElement.style.setProperty('--smm-panel-height', height + 'px');
            // Recalculate when either the viewport or panel changes. The CSS variable owns
            // table height, so legacy compressed-mode inline styles cannot remove the inset.
            if (typeof current_innerHeight !== 'undefined' && height !== lastPanelHeight) {
                lastPanelHeight = height;
                current_innerHeight = -1;
                updateGameSizes();
                draw_graphic();
            }
        };
        updatePanelInset();
        if (typeof ResizeObserver === 'function') {
            new ResizeObserver(updatePanelInset).observe(panel);
        }
        window.addEventListener('resize', updatePanelInset);
        refreshKeyboardControls();
        window.setInterval(refreshKeyboardControls, 500);
        updateGameSizes();
        draw_graphic();

        document.addEventListener('keydown', function(event) {
            const tag = event.target && event.target.tagName ? event.target.tagName.toLowerCase() : '';
            if (tag === 'input' || tag === 'select' || tag === 'button' || tag === 'textarea') {
                return;
            }
            let color = null;
            if (/^[1-9]$/.test(event.key)) {
                color = Number(event.key);
            } else if (event.key === '0') {
                color = 10;
            }
            if (color !== null) {
                event.preventDefault();
                chooseColor(color);
            } else if (event.key === 'Backspace' || event.key === 'Delete') {
                event.preventDefault();
                if (!supermastermindMoodleBusy()) {
                    resetCurrentCodeButtonClick();
                }
            }
        });
    }

    function reannounceMissingAttemptRequest() {
        const length = Number(nbColumns || supermastermindMoodleSettings.defaultLength || 3);
        const queue = supermastermindMoodleAttemptTokens[length] || [];
        if (supermastermindMoodleActiveAttempt || queue.length || !supermastermindMoodleLengthAllowed(length)) {
            return;
        }
        // The legacy game can post its first request before the parent bridge installs its
        // listener. Reuse the exact operation so a duplicate server call remains idempotent.
        delete supermastermindMoodleTokenRequests[length];
        supermastermindRequestMoodleAttemptToken(length);
    }

    installKeyboardControls();
    restoredCompletionQueue.push.apply(restoredCompletionQueue, restoreCompletions());
    activateNextRestoredCompletion();
    postToParent({source: 'supermastermind', event: 'gameReady'});
    // Give a legitimate in-flight initial request time to deliver its token before
    // repairing only the lost-listener race.
    window.setTimeout(reannounceMissingAttemptRequest, 750);
}());
