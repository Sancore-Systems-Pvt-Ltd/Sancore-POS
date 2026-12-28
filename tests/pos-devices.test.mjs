import test from 'node:test';
import assert from 'node:assert/strict';
import { afterSale, readScan, scanQueue, scanKey } from '../resources/js/pos/devices.ts';

const cash = { open_drawer: true, replayed: false };
const config = { getItem: () => JSON.stringify({id:'1234:0002', baud:9600}) };
function virtualPrinter(fail = false) {
    const events = [];
    const port = {
        getInfo: () => ({usbVendorId:0x1234, usbProductId:2}),
        open: async options => events.push(options),
        writable: new WritableStream({write(bytes) {
            if (fail) throw Error('unplugged');
            events.push([...bytes]);
        }}),
        close: async () => events.push('closed')
    };
    return { events, port, getPorts: async () => [port] };
}

test('cash checkout sends one pin 2 pulse, replay and card send none', async () => {
    const api = virtualPrinter();
    await afterSale(cash, config, api);
    await afterSale({...cash, replayed:true}, config, api);
    await afterSale({...cash, open_drawer:false}, config, api);
    await afterSale(cash, { getItem: () => null }, api);
    assert.deepEqual(api.events, [{baudRate:9600}, [27,112,0,50,250], 'closed']);
});

test('RJ11 output 2 opens once for a card tender when enabled, never for replay or credit only', async () => {
    const api = virtualPrinter();
    const all = { getItem: () => JSON.stringify({id:'1234:0002', baud:19200, pin:5, trigger:'all'}) };
    const card = {open_drawer:false, tendered:true, replayed:false};
    await afterSale(card, config, api);
    await afterSale(card, all, api);
    await afterSale({...card, replayed:true}, all, api);
    await afterSale({...card, tendered:false}, all, api);
    assert.deepEqual(api.events, [{baudRate:19200}, [27,112,1,50,250], 'closed']);
});

test('missing and ambiguous ports never receive a pulse', async () => {
    const api = virtualPrinter();
    for (const ports of [[], [api.port, api.port]]) {
        await assert.rejects(afterSale(cash, config, {getPorts: async () => ports}));
    }
    assert.deepEqual(api.events, []);
});

test('write failure releases port and does not retry', async () => {
    const api = virtualPrinter(true);
    await assert.rejects(afterSale(cash, config, api), /unplugged/);
    assert.equal(api.port.writable.locked, false);
    assert.deepEqual(api.events, [{baudRate:9600}, 'closed']);
});

test('rapid keyboard inputs preserve order, repeats and leading zeroes', async () => {
    const enqueue = scanQueue();
    const seen = [], saved = new Map();
    const codes = ['00017', '00017', 'LAP-SN-002'];
    await Promise.all(codes.map((code,i) => {
        const value = readScan(code + '\r\n', { setItem: saved.set.bind(saved) });
        return enqueue(async () => {
            if (!i) await new Promise(resolve => setTimeout(resolve, 20));
            seen.push(value);
        });
    }));
    assert.deepEqual(seen, codes);
    assert.deepEqual([...saved.keys()], [scanKey]);
    assert.ok(Date.parse(saved.get(scanKey)));
});
