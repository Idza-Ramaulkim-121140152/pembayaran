const test = require('node:test');
const assert = require('node:assert/strict');
const { readGroupHeaders } = require('./read-groups');

const id = '111-222@g.us';
const group = { id: { _serialized: id }, groupMetadata: { subject: 'NOC' },
    get participants() { throw new Error('Do not serialize'); } };
const expected = [{ id, name: 'NOC', unread_count: 0 }];

function client(page) {
    return { pupPage: { async evaluate(fn, target) {
        global.window = page;
        try { return await fn(target); } finally { delete global.window; }
    } } };
}

test('read only matching headers from current group collection', async () => {
    const rows = [group, { id: '123@c.us', name: 'NOC' }, { id: '333@g.us', name: 'NOC' }];
    const session = client({ require: () => ({ Chat: { getModelsArray: () => rows } }) });
    assert.deepEqual(await readGroupHeaders(session, id), expected);
    assert.equal((await readGroupHeaders(session)).length, 2);
    assert.deepEqual(await readGroupHeaders(session, '444@g.us'), []);
});

test('legacy store ignores missing names and invalid group IDs', async () => {
    const rows = [group, { id: 'x@g.us', name: 'NOC' }, { id: '333@g.us' }];
    assert.deepEqual(await readGroupHeaders(client({ Store: { Chat: { getModelsArray: () => rows } } })), expected);
});

test('raw lookup still verifies the returned ID', async () => {
    const session = client({ WWebJS: { getChat: async (_, options) => {
        assert.equal(options.getAsModel, false);
        return group;
    } } });
    assert.deepEqual(await readGroupHeaders(session, id), expected);
    assert.deepEqual(await readGroupHeaders(session, '333@g.us'), []);
});

test('missing store fails closed', async () => {
    await assert.rejects(readGroupHeaders(client({}), id), { code: 'NO_GROUP_STORE' });
});
