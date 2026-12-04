import axios from 'axios';
import { FormEvent, useMemo, useRef, useState } from 'react';

type Register = { id: number; name: string; location_id: number };
type Session = { id: number; register_id: number };
type Customer = { id: number; display_name: string };
type Tender = { id: number; name: string; type: string; reference_required: boolean };
type Serial = { id: number; location_id: number; serial: string };
type Item = { id: number; sku: string; name: string; tracking_mode: string; sales_price_minor: number; identifiers: string[]; availability: Record<string, string>; serials: Serial[] };
type Bootstrap = { registers: Register[]; sessions: Session[]; customers: Customer[]; tenders: Tender[]; items: Item[] };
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
    const [busy, setBusy] = useState(false);
    const scanRef = useRef<HTMLInputElement>(null);
    const session = bootstrap.sessions.find((entry) => entry.register_id === registerId);
    const total = useMemo(() => lines.reduce((sum, line) => sum + line.item.sales_price_minor * line.quantity, 0), [lines]);
    const tender = bootstrap.tenders.find((entry) => entry.id === tenderId);

    const add = (item: Item) => {
        setLines((current) => {
            const existing = current.find((line) => line.item.id === item.id);
            if (existing && item.tracking_mode !== 'serialized') {
                return current.map((line) => line.item.id === item.id ? { ...line, quantity: line.quantity + 1 } : line);
            }
            return [...current, { item, quantity: 1, serialIds: [] }];
        });
        setScan('');
        scanRef.current?.focus();
    };

    const scanItem = (event: FormEvent) => {
        event.preventDefault();
        const normalized = scan.trim().toUpperCase();
        const matches = bootstrap.items.filter((item) => item.sku.toUpperCase() === normalized
            || item.identifiers.some((identifier) => identifier.toUpperCase() === normalized));
        if (matches.length !== 1) {
            setMessage(matches.length ? 'Identifier is ambiguous; select the item explicitly.' : 'Unknown identifier.');
            return;
        }
        add(matches[0]);
        setMessage('');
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
            const response = await axios.post('/pos/carts', { register_id: registerId, customer_id: customerId, lines: payloadLines });
            setMessage(`Cart held as #${response.data.data.cart_id}. It has not reserved stock.`);
            setLines([]);
        } catch (error) {
            setMessage(axios.isAxiosError(error) ? error.response?.data?.message ?? 'Unable to hold cart.' : 'Unable to hold cart.');
        } finally { setBusy(false); }
    };

    const complete = async () => {
        if (!session || !lines.length || !tender) return;
        setBusy(true);
        try {
            const amount = total;
            const response = await axios.post('/pos/complete', {
                request_key: crypto.randomUUID(), register_id: registerId, cash_session_id: session.id,
                customer_id: customerId, lines: payloadLines, credit_minor: 0,
                tenders: [{ tender_id: tender.id, amount_minor: amount, tendered_minor: tender.type === 'cash' ? Math.max(amount, tendered || amount) : amount, external_reference: reference || null }],
            });
            const result = response.data.data;
            setMessage(`Sale ${result.invoice_number} posted once. Receipt is ready.`);
            setLines([]); setTendered(0); setReference('');
            window.open(`/pos/receipts/${result.invoice_id}`, '_blank', 'noopener');
        } catch (error) {
            setMessage(axios.isAxiosError(error) ? error.response?.data?.message ?? 'Unable to complete sale.' : 'Unable to complete sale.');
        } finally { setBusy(false); }
    };

    return <div className="grid gap-6 lg:grid-cols-[1fr_22rem]">
        <section className="rounded-2xl bg-white p-5 shadow-sm">
            <div className="grid gap-3 sm:grid-cols-2">
                <label className="text-sm font-semibold">Register<select value={registerId} onChange={(event) => setRegisterId(Number(event.target.value))} className="mt-1 w-full rounded-xl border p-3">{bootstrap.registers.map((register) => <option key={register.id} value={register.id}>{register.name}</option>)}</select></label>
                <label className="text-sm font-semibold">Customer<select value={customerId ?? ''} onChange={(event) => setCustomerId(event.target.value ? Number(event.target.value) : null)} className="mt-1 w-full rounded-xl border p-3"><option value="">Walk-in customer</option>{bootstrap.customers.map((customer) => <option key={customer.id} value={customer.id}>{customer.display_name}</option>)}</select></label>
            </div>
            {!session && <p className="mt-3 rounded-xl bg-amber-50 p-3 text-sm text-amber-900">Open an assigned cash session before completing a sale.</p>}
            <form onSubmit={scanItem} className="mt-5 flex gap-2"><input ref={scanRef} autoFocus value={scan} onChange={(event) => setScan(event.target.value)} placeholder="Scan barcode or enter SKU" className="min-w-0 flex-1 rounded-xl border p-3"/><button className="rounded-xl bg-slate-950 px-5 font-semibold text-white">Add</button></form>
            <div className="mt-4 grid max-h-48 gap-2 overflow-y-auto sm:grid-cols-2">{bootstrap.items.filter((item) => !scan || `${item.sku} ${item.name}`.toLowerCase().includes(scan.toLowerCase())).slice(0, 20).map((item) => <button type="button" key={item.id} onClick={() => add(item)} className="rounded-xl border p-3 text-left hover:border-orange-400"><span className="block font-bold">{item.name}</span><span className="text-xs text-slate-500">{item.sku} · available {item.availability[String(registerId)] ?? '0'}</span></button>)}</div>
            <div className="mt-6 space-y-3">{lines.map((line, index) => <article key={`${line.item.id}-${index}`} className="rounded-xl border p-4"><div className="flex items-start justify-between gap-3"><div><p className="font-bold">{line.item.name}</p><p className="text-xs text-slate-500">{line.item.sku}</p></div><button onClick={() => setLines((current) => current.filter((_, position) => position !== index))} className="text-sm text-red-700">Remove</button></div><div className="mt-3 flex items-center gap-3"><label className="text-sm">Qty <input type="number" min="1" value={line.quantity} disabled={line.item.tracking_mode === 'serialized'} onChange={(event) => setLines((current) => current.map((entry, position) => position === index ? { ...entry, quantity: Number(event.target.value) } : entry))} className="ml-2 w-20 rounded-lg border p-2"/></label><span className="ml-auto font-semibold">{line.item.sales_price_minor * line.quantity}</span></div>{line.item.tracking_mode === 'serialized' && <select value={line.serialIds[0] ?? ''} onChange={(event) => setLines((current) => current.map((entry, position) => position === index ? { ...entry, serialIds: event.target.value ? [Number(event.target.value)] : [] } : entry))} className="mt-3 w-full rounded-lg border p-2"><option value="">Select serial</option>{line.item.serials.filter((serial) => bootstrap.registers.find((register) => register.id === registerId)?.location_id === serial.location_id).map((serial) => <option key={serial.id} value={serial.id}>{serial.serial}</option>)}</select>}</article>)}</div>
        </section>
        <aside className="h-fit rounded-2xl bg-slate-950 p-5 text-white shadow-xl lg:sticky lg:top-6"><p className="text-sm text-slate-400">Amount payable</p><p className="mt-1 text-4xl font-black">{total}</p><label className="mt-6 block text-sm font-semibold">Tender<select value={tenderId} onChange={(event) => setTenderId(Number(event.target.value))} className="mt-1 w-full rounded-xl border border-slate-700 bg-slate-900 p-3">{bootstrap.tenders.map((entry) => <option key={entry.id} value={entry.id}>{entry.name}</option>)}</select></label>{tender?.type === 'cash' && <label className="mt-3 block text-sm font-semibold">Cash tendered<input type="number" min={total} value={tendered || ''} onChange={(event) => setTendered(Number(event.target.value))} className="mt-1 w-full rounded-xl border border-slate-700 bg-slate-900 p-3"/></label>}{tender?.reference_required && <label className="mt-3 block text-sm font-semibold">External reference<input value={reference} onChange={(event) => setReference(event.target.value)} className="mt-1 w-full rounded-xl border border-slate-700 bg-slate-900 p-3"/></label>}<p className="mt-3 text-sm text-slate-300">Change: {tender?.type === 'cash' ? Math.max(0, tendered - total) : 0}</p><button disabled={busy || !session || !lines.length} onClick={complete} className="mt-5 w-full rounded-xl bg-orange-500 px-4 py-3 font-bold disabled:opacity-40">Complete sale</button><button disabled={busy || !lines.length} onClick={hold} className="mt-2 w-full rounded-xl border border-slate-700 px-4 py-3 font-semibold disabled:opacity-40">Hold cart</button>{message && <p role="status" className="mt-4 rounded-xl bg-white/10 p-3 text-sm">{message}</p>}</aside>
    </div>;
}
