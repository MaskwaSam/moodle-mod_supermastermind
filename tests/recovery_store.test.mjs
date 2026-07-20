import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import vm from 'node:vm';
import {dirname, resolve} from 'node:path';
import {fileURLToPath} from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const source = readFileSync(resolve(root, 'game/moodle-recovery-store.js'), 'utf8');
const context = {globalThis: {}};
vm.runInNewContext(source, context);
const {create} = context.globalThis.SupermastermindMoodleRecoveryStore;

class MemoryStorage {
    constructor() {
        this.values = new Map();
    }

    get length() {
        return this.values.size;
    }

    key(index) {
        return Array.from(this.values.keys())[index] ?? null;
    }

    getItem(key) {
        return this.values.has(key) ? this.values.get(key) : null;
    }

    setItem(key, value) {
        this.values.set(String(key), String(value));
    }

    removeItem(key) {
        this.values.delete(String(key));
    }
}

function completion(token, marker) {
    return {
        token,
        payload: {attempttoken: token, marker},
        retries: 0,
        manual: false
    };
}

const storage = new MemoryStorage();
let now = 100;
const store = create(storage, 'pending:activity:', () => now++);

assert.equal(store.save(completion('token-a', 'first')), true);
assert.equal(store.save(completion('token-b', 'second')), true);
assert.equal(storage.length, 2, 'each token must have an independent storage entry');
assert.equal(Array.from(store.restore(), (item) => item.token).join(','), 'token-a,token-b');

store.remove('token-a');
assert.equal(Array.from(store.restore(), (item) => item.token).join(','), 'token-b',
    'acknowledging one tab must not remove another tab\'s completion');

storage.setItem('legacy', JSON.stringify({
    gameCnt: 1,
    token: 'token-old',
    payload: {attempttoken: 'token-old', marker: 'legacy'}
}));
store.migrateLegacy('legacy');
assert.equal(storage.getItem('legacy'), null);
assert.equal(Array.from(store.restore(), (item) => item.token).join(','), 'token-b,token-old');

storage.setItem('pending:activity:broken', '{not json');
assert.equal(Array.from(store.restore(), (item) => item.token).join(','), 'token-b,token-old');
assert.equal(storage.getItem('pending:activity:broken'), null, 'invalid recovery state must be removed');

assert.equal(store.save({token: 'mismatch', payload: {attempttoken: 'other'}}), false);
assert.equal(storage.getItem('pending:activity:mismatch'), null);

console.log('Super Master Mind recovery store behavior checks passed.');
