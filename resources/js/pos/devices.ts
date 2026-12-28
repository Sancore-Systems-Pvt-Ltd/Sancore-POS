export interface Port {
    getInfo(): { usbVendorId?: number; usbProductId?: number };
    open(options: { baudRate: number }): Promise<void>;
    writable: WritableStream<Uint8Array> | null;
    close(): Promise<void>;
}
interface Serial extends EventTarget {
    getPorts(): Promise<Port[]>;
    requestPort(): Promise<Port>;
}
export const serial = (globalThis.navigator as Navigator & { serial?: Serial })?.serial;
export const drawerKey = 'pos.drawer.v1';
export const scanKey = 'pos.lastInput';
export function identity(port: Port) {
    const { usbVendorId, usbProductId } = port.getInfo();
    if (usbVendorId == null || usbProductId == null) throw Error('Select a USB serial printer with a vendor and product ID.');
    return [usbVendorId, usbProductId].map(n => n.toString(16).padStart(4, '0')).join(':');
}

export async function printer(id: string, api = serial) {
    if (!api) throw Error('Web Serial unavailable. Use desktop Chrome or Edge over HTTPS.');
    const matches = (await api.getPorts()).filter(port => {
        try { return identity(port) === id; } catch { return false; }
    });
    if (matches.length !== 1) throw Error(matches.length ? 'Multiple matching ports. Disconnect duplicates.' : 'Disconnected or permission lost.');
    return matches[0];
}

export async function pulse(port: Port, baudRate: number, pin = 2) {
    if (pin !== 2 && pin !== 5) throw Error('Check the drawer kick pin.');
    await port.open({ baudRate });
    try {
        const writer = port.writable!.getWriter();
        try {
            // ESC p selects one kick output. Never pulse both to probe the wiring.
            await writer.write(new Uint8Array([27, 112, pin === 2 ? 0 : 1, 50, 250]));
        } finally { writer.releaseLock(); }
    } finally { await port.close(); }
}

export async function afterSale(sale: { open_drawer?: boolean; tendered?: boolean; replayed: boolean }, storage = localStorage, api = serial) {
    if (sale.replayed !== false || (!sale.open_drawer && !sale.tendered)) return;
    const config = storage.getItem(drawerKey);
    if (!config) return;
    const { id, baud, pin, trigger } = JSON.parse(config);
    if (!sale.open_drawer && trigger !== 'all') return;
    await pulse(await printer(id, api), baud, pin);
}

export function readScan(value: string, storage = localStorage) {
    const code = value.trim();
    if (code) {
        try { storage.setItem(scanKey, new Date().toISOString()); } catch { /* Optional diagnostic */ }
    }
    return code;
}

export function scanQueue() {
    let tail = Promise.resolve();
    return (task: () => Promise<void>) => {
        const next = tail.then(task);
        tail = next.catch(() => {});
        return next;
    };
}
