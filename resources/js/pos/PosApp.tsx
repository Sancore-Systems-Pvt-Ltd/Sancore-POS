import axios from 'axios';
import { FormEvent, useMemo, useRef, useState } from 'react';

type Register = { id: number; name: string; location_id: number };
type Session = { id: number; register_id: number };
type Customer = { id: number; display_name: string };
type Tender = { id: number; name: string; type: string; reference_required: boolean };
type Serial = { id: number; location_id: number; serial: string };
type Item = {
    id: number;
    sku: string;
    name: string;
    tracking_mode: string;
    sales_price_minor: number;
    identifiers: string[];
    availability: Record<string, string>;
    serials: Serial[];
};
type Bootstrap = {
    currency: string;
    registers: Register[];
    sessions: Session[];
    customers: Customer[];
    tenders: Tender[];
    items: Item[];
};
type CartLine = { item: Item; quantity: number; serialIds: number[] };

export function PosApp({ bootstrap }: { bootstrap: Bootstrap }) {
    const [registerId, setRegisterId] = useState(bootstrap.registers[0]?.id ?? 0);
    const [customerId, setCustomerId] = useState<number | null>(null);
    const [lines, setLines] = useState<CartLine[]>([]);
    const [scan, setScan] = useState('');
    const [tenderId, setTenderId] = useState(bootstrap.tenders[0]?.id ?? 0);
    const [tendered, setTendered] = useState(0);
    const [reference, setReference] = useState('');
    const [message, setMessage] = useState('');
    const [messageTone, setMessageTone] = useState<'success' | 'error'>('success');
    const [busy, setBusy] = useState(false);
    const scanRef = useRef<HTMLInputElement>(null);

    const register = bootstrap.registers.find((entry) => entry.id === registerId);
    const session = bootstrap.sessions.find((entry) => entry.register_id === registerId);
    const tender = bootstrap.tenders.find((entry) => entry.id === tenderId);
    const total = useMemo(
        () => lines.reduce((sum, line) => sum + line.item.sales_price_minor * line.quantity, 0),
        [lines],
    );
    const results = useMemo(
        () => bootstrap.items
            .filter((item) => !scan || `${item.sku} ${item.name} ${item.identifiers.join(' ')}`.toLowerCase().includes(scan.toLowerCase()))
            .slice(0, 20),
        [bootstrap.items, scan],
    );
    const canComplete = Boolean(
        session
        && lines.length
        && tender
        && (!tender.reference_required || reference.trim())
        && lines.every((line) => line.item.tracking_mode !== 'serialized' || line.serialIds.length === line.quantity),
    );

    const money = (minor: number) => {
        try {
            return new Intl.NumberFormat(undefined, { style: 'currency', currency: bootstrap.currency }).format(minor / 100);
        } catch {
            return `${bootstrap.currency} ${(minor / 100).toFixed(2)}`;
        }
    };

    const notify = (text: string, tone: 'success' | 'error' = 'success') => {
        setMessage(text);
        setMessageTone(tone);
    };

    const add = (item: Item) => {
        if (Number(item.availability[String(registerId)] ?? 0) <= 0) {
            notify('This item is not available at the selected register.', 'error');
            return;
        }
        setLines((current) => {
            const existing = current.find((line) => line.item.id === item.id);
            if (existing && item.tracking_mode !== 'serialized') {
                return current.map((line) => line.item.id === item.id ? { ...line, quantity: line.quantity + 1 } : line);
            }
            return [...current, { item, quantity: 1, serialIds: [] }];
        });
        setScan('');
        setMessage('');
        scanRef.current?.focus();
    };

    const scanItem = (event: FormEvent) => {
        event.preventDefault();
        const normalized = scan.trim().toUpperCase();
        const matches = bootstrap.items.filter((item) => item.sku.toUpperCase() === normalized
            || item.identifiers.some((identifier) => identifier.toUpperCase() === normalized));
        if (matches.length !== 1) {
            notify(matches.length ? 'That identifier matches more than one item. Select the item below.' : 'No item matches that barcode or SKU.', 'error');
            return;
        }
        add(matches[0]);
    };

    const payloadLines = lines.map((line) => ({
        item_variant_id: line.item.id,
        quantity: String(line.quantity),
        serial_holding_ids: line.serialIds,
    }));

    const hold = async () => {
        if (!registerId || !lines.length) return;
        setBusy(true);
        try {
            const response = await axios.post('/pos/carts', {
                register_id: registerId,
                customer_id: customerId,
                lines: payloadLines,
            });
            notify(`Cart #${response.data.data.cart_id} is held. Stock has not been reserved.`);
            setLines([]);
        } catch (error) {
            notify(axios.isAxiosError(error) ? error.response?.data?.message ?? 'Unable to hold this cart.' : 'Unable to hold this cart.', 'error');
        } finally {
            setBusy(false);
        }
    };

    const complete = async () => {
        if (!session || !lines.length || !tender) return;
        setBusy(true);
        try {
            const response = await axios.post('/pos/complete', {
                request_key: crypto.randomUUID(),
                register_id: registerId,
                cash_session_id: session.id,
                customer_id: customerId,
                lines: payloadLines,
                credit_minor: 0,
                tenders: [{
                    tender_id: tender.id,
                    amount_minor: total,
                    tendered_minor: tender.type === 'cash' ? Math.max(total, tendered || total) : total,
                    external_reference: reference || null,
                }],
            });
            const result = response.data.data;
            notify(`Sale ${result.invoice_number} completed. The receipt is ready.`);
            setLines([]);
            setTendered(0);
            setReference('');
            window.open(`/pos/receipts/${result.invoice_id}`, '_blank', 'noopener');
        } catch (error) {
            notify(axios.isAxiosError(error) ? error.response?.data?.message ?? 'Unable to complete this sale.' : 'Unable to complete this sale.', 'error');
        } finally {
            setBusy(false);
        }
    };

    if (!bootstrap.registers.length) {
        return <div className="app-panel"><div className="app-empty"><p className="font-bold text-slate-800">No register is assigned</p><p className="mt-1">Ask an administrator to assign your account to an active register.</p></div></div>;
    }

    return <div className="grid items-start gap-5 xl:grid-cols-[minmax(0,1fr)_24rem]">
        <div className="space-y-5">
            <section className="app-panel">
                <div className="grid gap-4 p-5 sm:grid-cols-2">
                    <label className="app-label">Register
                        <select value={registerId} onChange={(event) => setRegisterId(Number(event.target.value))} className="app-input">
                            {bootstrap.registers.map((entry) => <option key={entry.id} value={entry.id}>{entry.name}</option>)}
                        </select>
                    </label>
                    <label className="app-label">Customer
                        <select value={customerId ?? ''} onChange={(event) => setCustomerId(event.target.value ? Number(event.target.value) : null)} className="app-input">
                            <option value="">Walk-in customer</option>
                            {bootstrap.customers.map((customer) => <option key={customer.id} value={customer.id}>{customer.display_name}</option>)}
                        </select>
                    </label>
                </div>
                <div className={`flex items-center gap-2 border-t px-5 py-3 text-sm font-semibold ${session ? 'border-emerald-100 bg-emerald-50 text-emerald-800' : 'border-amber-100 bg-amber-50 text-amber-900'}`}>
                    <span className={`size-2 rounded-full ${session ? 'bg-emerald-500' : 'bg-amber-500'}`}></span>
                    {session ? `Session #${session.id} is open and ready` : 'Open an assigned cash session before taking payment'}
                </div>
            </section>

            <section className="app-panel">
                <div className="app-panel-header">
                    <div><p className="app-eyebrow">Find items</p><h2 className="app-section-title">Scan or search</h2></div>
                    <span className="app-badge">{bootstrap.items.length} items</span>
                </div>
                <div className="p-5">
                    <form onSubmit={scanItem} className="flex gap-2">
                        <label className="sr-only" htmlFor="pos-item-search">Barcode, SKU or item name</label>
                        <input id="pos-item-search" ref={scanRef} autoFocus value={scan} onChange={(event) => setScan(event.target.value)} placeholder="Scan barcode, enter SKU or search by name" className="app-input mt-0 min-w-0 flex-1"/>
                        <button className="app-button-primary shrink-0">Add item</button>
                    </form>
                    <div className="mt-4 grid max-h-72 gap-2 overflow-y-auto pr-1 sm:grid-cols-2 lg:grid-cols-3">
                        {results.map((item) => {
                            const available = Number(item.availability[String(registerId)] ?? 0);
                            return <button type="button" key={item.id} onClick={() => add(item)} disabled={available <= 0} className="rounded-2xl border border-slate-200 p-4 text-left transition hover:border-blue-300 hover:bg-blue-50/50 disabled:cursor-not-allowed disabled:bg-slate-50 disabled:opacity-55 dark:border-slate-700 dark:hover:border-blue-700 dark:hover:bg-blue-950/20 dark:disabled:bg-slate-900">
                                <span className="block truncate font-bold text-slate-950">{item.name}</span>
                                <span className="mt-1 block text-xs font-semibold uppercase tracking-wide text-slate-400">{item.sku}</span>
                                <span className="mt-3 flex items-center justify-between gap-3 text-sm"><span className="font-bold text-slate-900">{money(item.sales_price_minor)}</span><span className={available > 0 ? 'text-emerald-700' : 'text-red-700'}>{available} available</span></span>
                            </button>;
                        })}
                        {!results.length && <p className="app-empty sm:col-span-2 lg:col-span-3">No items match your search.</p>}
                    </div>
                </div>
            </section>

            <section className="app-panel">
                <div className="app-panel-header"><div><p className="app-eyebrow">Current sale</p><h2 className="app-section-title">Cart</h2></div><span className="app-badge">{lines.reduce((sum, line) => sum + line.quantity, 0)} units</span></div>
                {lines.length ? <div className="divide-y divide-slate-100">
                    {lines.map((line, index) => <article key={`${line.item.id}-${index}`} className="grid gap-4 p-5 sm:grid-cols-[minmax(0,1fr)_auto_auto] sm:items-center">
                        <div className="min-w-0"><p className="truncate font-bold text-slate-950">{line.item.name}</p><p className="mt-1 text-xs font-semibold uppercase tracking-wide text-slate-400">{line.item.sku} · {money(line.item.sales_price_minor)} each</p></div>
                        <label className="flex items-center gap-2 text-sm font-semibold text-slate-600">Qty
                            <input type="number" min="1" value={line.quantity} disabled={line.item.tracking_mode === 'serialized'} onChange={(event) => setLines((current) => current.map((entry, position) => position === index ? { ...entry, quantity: Math.max(1, Number(event.target.value)) } : entry))} className="h-10 w-20 rounded-xl border border-slate-300 px-2 text-center"/>
                        </label>
                        <div className="flex items-center justify-between gap-4 sm:justify-end"><span className="min-w-28 text-right font-black text-slate-950">{money(line.item.sales_price_minor * line.quantity)}</span><button type="button" onClick={() => setLines((current) => current.filter((_, position) => position !== index))} className="rounded-lg px-2 py-1 text-sm font-semibold text-red-700 hover:bg-red-50">Remove</button></div>
                        {line.item.tracking_mode === 'serialized' && <label className="app-label sm:col-span-3">Serial number
                            <select value={line.serialIds[0] ?? ''} onChange={(event) => setLines((current) => current.map((entry, position) => position === index ? { ...entry, serialIds: event.target.value ? [Number(event.target.value)] : [] } : entry))} className="app-input max-w-md">
                                <option value="">Select the dispatched serial</option>
                                {line.item.serials.filter((serial) => register?.location_id === serial.location_id).map((serial) => <option key={serial.id} value={serial.id}>{serial.serial}</option>)}
                            </select>
                        </label>}
                    </article>)}
                </div> : <div className="app-empty"><p className="font-bold text-slate-700">The cart is empty</p><p className="mt-1">Scan a barcode or select an item above to begin.</p></div>}
            </section>
        </div>

        <aside className="overflow-hidden rounded-3xl bg-slate-950 text-white shadow-xl shadow-slate-300/50 xl:sticky xl:top-20">
            <div className="border-b border-slate-800 p-6">
                <p className="text-sm font-semibold text-slate-400">Amount payable</p>
                <p className="mt-2 text-4xl font-black tracking-tight">{money(total)}</p>
                <div className="mt-4 flex justify-between text-sm text-slate-400"><span>{lines.length} cart lines</span><span>{customerId ? 'Named customer' : 'Walk-in'}</span></div>
            </div>
            <div className="space-y-4 p-6">
                <label className="block text-sm font-semibold text-slate-200">Payment method
                    <select value={tenderId} onChange={(event) => setTenderId(Number(event.target.value))} className="mt-1 min-h-11 w-full rounded-xl border border-slate-700 bg-slate-900 px-3 py-2 text-white">
                        {bootstrap.tenders.map((entry) => <option key={entry.id} value={entry.id}>{entry.name}</option>)}
                    </select>
                </label>
                {tender?.type === 'cash' && <label className="block text-sm font-semibold text-slate-200">Cash tendered
                    <input type="number" min={total} value={tendered || ''} onChange={(event) => setTendered(Number(event.target.value))} placeholder={(total / 100).toFixed(2)} className="mt-1 min-h-11 w-full rounded-xl border border-slate-700 bg-slate-900 px-3 py-2 text-white placeholder:text-slate-500"/>
                </label>}
                {tender?.reference_required && <label className="block text-sm font-semibold text-slate-200">External reference
                    <input value={reference} onChange={(event) => setReference(event.target.value)} placeholder="Required evidence or reference" className="mt-1 min-h-11 w-full rounded-xl border border-slate-700 bg-slate-900 px-3 py-2 text-white placeholder:text-slate-500"/>
                </label>}
                <div className="flex items-center justify-between rounded-xl bg-slate-900 px-4 py-3 text-sm"><span className="text-slate-400">Change due</span><span className="font-bold">{money(tender?.type === 'cash' ? Math.max(0, tendered - total) : 0)}</span></div>
                <button disabled={busy || !canComplete} onClick={complete} className="min-h-12 w-full rounded-xl bg-blue-500 px-4 font-bold text-white transition hover:bg-blue-400 disabled:cursor-not-allowed disabled:opacity-40">{busy ? 'Processing…' : 'Complete sale'}</button>
                <button disabled={busy || !lines.length} onClick={hold} className="min-h-11 w-full rounded-xl border border-slate-700 px-4 font-semibold text-slate-200 transition hover:bg-slate-900 disabled:cursor-not-allowed disabled:opacity-40">Hold cart</button>
                {message && <p role="status" className={`rounded-xl border p-3 text-sm leading-5 ${messageTone === 'error' ? 'border-red-800 bg-red-950/60 text-red-200' : 'border-emerald-800 bg-emerald-950/50 text-emerald-200'}`}>{message}</p>}
            </div>
        </aside>
    </div>;
}
