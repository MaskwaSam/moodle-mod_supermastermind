/* Token-keyed local recovery storage for completed Moodle games. */
(function(root) {
    'use strict';

    function create(storage, prefix, now) {
        const clock = typeof now === 'function' ? now : Date.now;

        function key(token) {
            return String(prefix) + String(token || '');
        }

        function normalize(saved, storageKey) {
            const token = String(saved && saved.token || '');
            if (!saved || !saved.payload || !token
                    || String(saved.payload.attempttoken || '') !== token
                    || storageKey !== key(token)) {
                return null;
            }
            return {
                token: token,
                payload: saved.payload,
                retries: 0,
                manual: false,
                waiting: false,
                restored: true,
                savedat: Number(saved.savedat || 0),
                timer: null
            };
        }

        function save(completion) {
            if (!completion || !completion.token || !completion.payload
                    || String(completion.payload.attempttoken || '') !== String(completion.token)) {
                return false;
            }
            storage.setItem(key(completion.token), JSON.stringify({
                token: String(completion.token),
                payload: completion.payload,
                retries: Number(completion.retries || 0),
                manual: !!completion.manual,
                savedat: clock()
            }));
            return true;
        }

        function remove(token) {
            storage.removeItem(key(token));
        }

        function restore() {
            const restored = [];
            for (let index = 0; index < storage.length; index++) {
                const storageKey = storage.key(index);
                if (!storageKey || !storageKey.startsWith(prefix)) {
                    continue;
                }
                let saved = null;
                try {
                    saved = JSON.parse(storage.getItem(storageKey) || 'null');
                } catch (error) {
                    // Invalid entries are removed below.
                }
                const completion = normalize(saved, storageKey);
                if (!completion) {
                    storage.removeItem(storageKey);
                    index--;
                    continue;
                }
                restored.push(completion);
            }
            restored.sort(function(left, right) {
                return left.savedat - right.savedat;
            });
            return restored;
        }

        function migrateLegacy(legacyKey) {
            let saved = null;
            try {
                saved = JSON.parse(storage.getItem(legacyKey) || 'null');
            } catch (error) {
                // Invalid legacy state is removed below.
            }
            if (saved && saved.payload && saved.token
                    && String(saved.payload.attempttoken || '') === String(saved.token)) {
                save({
                    token: String(saved.token),
                    payload: saved.payload,
                    retries: 0,
                    manual: false
                });
            }
            storage.removeItem(legacyKey);
        }

        return {
            key: key,
            save: save,
            remove: remove,
            restore: restore,
            migrateLegacy: migrateLegacy
        };
    }

    root.SupermastermindMoodleRecoveryStore = {create: create};
}(typeof window !== 'undefined' ? window : globalThis));
