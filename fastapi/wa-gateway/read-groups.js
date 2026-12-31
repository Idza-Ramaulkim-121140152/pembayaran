// Full chat serialization can fail on unrelated participant or message metadata.
// Keep model access inside the authenticated page and return only group headers.
async function readGroupHeaders(client, id) {
    const result = await client.pupPage.evaluate(async target => {
        let chats = window.Store?.Chat;
        try {
            chats ||= window.require('WAWebCollections').Chat;
        } catch {
            // Older clients may only expose WWebJS.getChat.
        }
        let rows = chats?.getModelsArray?.();
        if (target && !rows?.some(row => (row?.id?._serialized || row?.id) === target)
            && window.WWebJS?.getChat) {
            const chat = await window.WWebJS.getChat(target, { getAsModel: false });
            rows = chat ? [chat] : [];
        }
        if (!Array.isArray(rows)) return null;

        const groups = [];
        for (const row of rows) {
            const actual = row?.id?._serialized || row?.id;
            if (typeof actual !== 'string' || !/^\d+(?:-\d+)?@g\.us$/.test(actual)) continue;
            if (target && actual !== target) continue;
            const name = row.groupMetadata?.subject || row.name || row.formattedTitle;
            if (typeof name !== 'string' || !name.trim()) continue;
            groups.push({ id: actual, name: name.trim(), unread_count: Number(row.unreadCount) || 0 });
        }
        return groups;
    }, id ?? null);
    if (!Array.isArray(result)) {
        throw Object.assign(new Error('Group store unavailable'), { code: 'NO_GROUP_STORE' });
    }
    return result;
}

module.exports = { readGroupHeaders };
