import { afterSale, readScan, scanQueue } from './devices';
import axios from 'axios';
import { FormEvent, KeyboardEvent as ReactKeyboardEvent, useCallback, useEffect, useMemo, useRef, useState } from 'react';

type Register = { id: number; name: string; code: string; location_id: number };
type Session = { id: number; register_id: number; opened_at: string };
type Customer = { id: number; display_name: string; account_number: string | null; phone?: string | null; email?: string | null; purchase_count?: number; last_purchase_at?: string | null; history_url?: string };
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
    category_id?: number;
    category_name?: string;
    brand_name?: string | null;
};
type Category = { id: number; name: string; item_count: number };
type Permissions = { allow_override: boolean; allow_discount: boolean; allow_charge: boolean; allow_credit: boolean; can_reprint: boolean; can_register_customer?: boolean };
type Routes = Record<'quote' | 'complete' | 'carts' | 'hold' | 'completions' | 'customers' | 'credit_notes' | 'receipts' | 'sessions' | 'approvals' | 'items' | 'item_lookup' | 'customer_search' | 'customer_register' | 'customer_pages', string>;
type Bootstrap = {
    currency: string;
    registers: Register[];
    sessions: Session[];
    customers: Customer[];
    tenders: Tender[];
    categories: Category[];
    permissions: Permissions;
    routes: Routes;
};
type Discount = { method: 'percentage' | 'amount'; value: string } | null;
type CartLine = {
    key: string;
    item: Item;
    quantity: string;
    serialIds: number[];
    override: { price: string; reason: string; approvalId: string } | null;
    discount: Discount;
};
type QuoteLine = { item_variant_id: number; unit_price_minor: number; base_minor: number; line_discount_minor: number; document_discount_minor: number; tax_minor: number; total_minor: number };
type Quote = {
    subtotal_minor: number;
    line_discount_minor: number;
    document_discount_minor: number;
    charge_minor: number;
    tax_minor: number;
    rounding_adjustment_minor: number;
    payable_minor: number;
    lines: QuoteLine[];
};
/** auto: the amount follows the amount payable until the cashier types their own. */
type TenderRow = { key: string; tenderId: number; amount: string; tendered: string; reference: string; auto?: boolean };
type Funds = {
    credit: { eligible: boolean; on_hold: boolean; limit_minor: number; balance_minor: number; available_minor: number };
    advances: { id: number; number: string; available_minor: number }[];
    credit_notes: { id: number; number: string; available_minor: number }[];
};
type CreditUse = { id: number; number: string; available: number; amount: string };
type HeldCart = { id: number; held_at: string; customer_name: string | null; quote_total_minor: number | null; line_count: number };
type RecallIssue = { type: string; message: string };
type SaleResult = { invoice_id: number; invoice_number: string; total_minor: number; change_minor: number; outstanding_minor: number; replayed: boolean };
type Pending = { request_key: string; payload: Record<string, unknown>; at: string };

const PENDING_KEY = 'sancore.pos.pending-completion';
const LAST_SALE_KEY = 'sancore.pos.last-sale';
const QUANTITY = /^\d{1,9}(\.\d{1,6})?$/;

/** Converts a major-unit string such as "1,500.50" into integer minor units; null when invalid. */
export function toMinor(value: string): number | null {
    const cleaned = value.replace(/[,\s]/g, '');
    if (cleaned === '') return 0;
    const match = /^(\d{1,13})(?:\.(\d{1,2}))?$/.exec(cleaned);
    if (!match) return null;
    return Number(match[1]) * 100 + Number((match[2] ?? '').padEnd(2, '0'));
}
const toMajor = (minor: number) => (minor / 100).toFixed(2);
const uid = () => crypto.randomUUID();
const errorMessage = (error: unknown, fallback: string) => {
    if (!axios.isAxiosError(error)) return fallback;
    const data = error.response?.data as { message?: string; errors?: Record<string, string[]> } | undefined;
    const first = data?.errors ? Object.values(data.errors)[0]?.[0] : undefined;
    return first ?? data?.message ?? (error.response ? fallback : 'The connection was lost. Check the sale status before trying again.');
};

export function PosApp({ bootstrap }: { bootstrap: Bootstrap }) {
    const { permissions, routes } = bootstrap;
    const [registerId, setRegisterId] = useState(bootstrap.registers[0]?.id ?? 0);
    const [customerId, setCustomerId] = useState<number | null>(null);
    const [lines, setLines] = useState<CartLine[]>([]);
    const [documentDiscount, setDocumentDiscount] = useState<Discount>(null);
    const [discountApprovalId, setDiscountApprovalId] = useState('');
    const queue = useMemo(scanQueue, []);
    const generation = useRef(0);
    const [lookingUp, setLookingUp] = useState(0);
    const [drawerError, setDrawerError] = useState(false);
    const [scan, setScan] = useState('');
    const [choices, setChoices] = useState<Item[]>([]);
    const [suggestions, setSuggestions] = useState<Item[]>([]);
    const [suggestOpen, setSuggestOpen] = useState(false);
    const [activeIndex, setActiveIndex] = useState(-1);
    const [gridItems, setGridItems] = useState<Item[]>([]);
    const [gridCategory, setGridCategory] = useState<number | null>(null);
    const [inStockOnly, setInStockOnly] = useState(true);
    const [gridLimit, setGridLimit] = useState(24);
    const [gridHasMore, setGridHasMore] = useState(false);
    const [gridLoading, setGridLoading] = useState(false);
    const [gridError, setGridError] = useState('');
    const [stockVersion, setStockVersion] = useState(0);
    const [quote, setQuote] = useState<Quote | null>(null);
    const [quoteError, setQuoteError] = useState('');
    const [quoting, setQuoting] = useState(false);
    const defaultTenderId = (bootstrap.tenders.find((entry) => entry.type === 'cash') ?? bootstrap.tenders[0])?.id ?? 0;
    const [tenderRows, setTenderRows] = useState<TenderRow[]>(() => [{ key: uid(), tenderId: defaultTenderId, amount: '', tendered: '', reference: '', auto: true }]);
    const [creditAmount, setCreditAmount] = useState('');
    const [creditApprovalId, setCreditApprovalId] = useState('');
    const [funds, setFunds] = useState<Funds | null>(null);
    const [advanceUses, setAdvanceUses] = useState<CreditUse[]>([]);
    const [creditUses, setCreditUses] = useState<CreditUse[]>([]);
    const [creditLookup, setCreditLookup] = useState('');
    const [heldCarts, setHeldCarts] = useState<HeldCart[]>([]);
    const [heldCartId, setHeldCartId] = useState<number | null>(null);
    const [recallIssues, setRecallIssues] = useState<RecallIssue[] | null>(null);
    const [pending, setPending] = useState<Pending | null>(() => {
        try { return JSON.parse(localStorage.getItem(PENDING_KEY) ?? 'null'); } catch { return null; }
    });
    const [lastSale, setLastSale] = useState<SaleResult | null>(() => {
        try { return JSON.parse(localStorage.getItem(LAST_SALE_KEY) ?? 'null'); } catch { return null; }
    });
    const [message, setMessage] = useState('');
    const [messageTone, setMessageTone] = useState<'success' | 'error'>('success');
    const [busy, setBusy] = useState(false);
    const scanRef = useRef<HTMLInputElement>(null);
    const customerRef = useRef<HTMLInputElement>(null);
    const [customer, setCustomer] = useState<Customer | null>(null);
    const [customerQuery, setCustomerQuery] = useState('');
    const [customerResults, setCustomerResults] = useState<Customer[]>([]);
    const [customerOpen, setCustomerOpen] = useState(false);
    const [customerActive, setCustomerActive] = useState(-1);
    const [registering, setRegistering] = useState<{ name: string; phone: string; email: string; error: string; busy: boolean } | null>(null);

    const register = bootstrap.registers.find((entry) => entry.id === registerId);
    const session = bootstrap.sessions.find((entry) => entry.register_id === registerId);
    const money = useCallback((minor: number) => {
        try {
            return new Intl.NumberFormat(undefined, { style: 'currency', currency: bootstrap.currency }).format(minor / 100);
        } catch {
            return `${bootstrap.currency} ${toMajor(minor)}`;
        }
    }, [bootstrap.currency]);
    const notify = (text: string, tone: 'success' | 'error' = 'success') => { setMessage(text); setMessageTone(tone); };

    const discountPayload = (discount: Discount) => {
        if (!discount || discount.value.trim() === '') return null;
        return discount.method === 'percentage'
            ? { method: 'percentage', percentage: discount.value.trim() }
            : { method: 'amount', amount_minor: toMinor(discount.value) ?? -1 };
    };
    const cartPayload = useMemo(() => ({
        register_id: registerId,
        customer_id: customerId,
        document_discount: discountPayload(documentDiscount),
        discount_approval_id: discountApprovalId ? Number(discountApprovalId) : null,
        lines: lines.map((line) => ({
            item_variant_id: line.item.id,
            quantity: line.quantity,
            serial_holding_ids: line.serialIds,
            ...(line.override ? {
                override_unit_price_minor: toMinor(line.override.price) ?? -1,
                override_reason: line.override.reason,
                override_approval_id: line.override.approvalId ? Number(line.override.approvalId) : null,
            } : {}),
            ...(discountPayload(line.discount) ? { line_discount: discountPayload(line.discount) } : {}),
        })),
    }), [registerId, customerId, documentDiscount, discountApprovalId, lines]);

    const linesValid = lines.every((line) => QUANTITY.test(line.quantity) && Number(line.quantity) > 0
        && (line.item.tracking_mode !== 'serialized' || line.serialIds.length === Number(line.quantity))
        && (!line.override || (toMinor(line.override.price) !== null && line.override.reason.trim() !== '')));

    // Server quote: the cart total always comes from the server pricing engine (FR-POS-03).
    useEffect(() => {
        if (!lines.length || !linesValid) {
            setQuote(null);
            setQuoteError(lines.length ? 'Complete each line (quantity, serials, override reason) to see the total.' : '');
            return;
        }
        const timer = window.setTimeout(async () => {
            setQuoting(true);
            try {
                const response = await axios.post(routes.quote, cartPayload);
                setQuote(response.data.data);
                setQuoteError('');
            } catch (error) {
                setQuote(null);
                setQuoteError(errorMessage(error, 'The total could not be calculated.'));
            } finally {
                setQuoting(false);
            }
        }, 250);
        return () => window.clearTimeout(timer);
    }, [cartPayload, lines.length, linesValid, routes.quote]);

    useEffect(() => {
        setFunds(null);
        setAdvanceUses([]);
        setCreditUses([]);
        setCreditAmount('');
        if (!customerId) return;
        axios.get(`${routes.customers}/${customerId}/funds`).then((response) => setFunds(response.data.data)).catch(() => setFunds(null));
    }, [customerId, routes.customers]);

    // Customer lookup by name, account number or mobile number.
    useEffect(() => {
        const term = customerQuery.trim();
        setCustomerActive(-1);
        if (term.length < 2) { setCustomerResults([]); return; }
        const controller = new AbortController();
        const timer = window.setTimeout(async () => {
            try {
                const response = await axios.get(routes.customer_search, { params: { q: term }, signal: controller.signal });
                setCustomerResults(response.data.data);
                setCustomerOpen(true);
            } catch (error) {
                if (!axios.isCancel(error)) setCustomerResults([]);
            }
        }, 200);
        return () => { window.clearTimeout(timer); controller.abort(); };
    }, [customerQuery, routes.customer_search]);

    // Live suggestions while typing (FR-POS-01). A scanner's Enter is still handled by scanItem on the exact code.
    useEffect(() => {
        const term = scan.trim();
        setActiveIndex(-1);
        if (term.length < 2 || !registerId) {
            setSuggestions([]);
            setSuggestOpen(false);
            return;
        }
        const controller = new AbortController();
        const timer = window.setTimeout(async () => {
            try {
                const response = await axios.get(routes.items, { params: { register_id: registerId, q: term, limit: 8 }, signal: controller.signal });
                setSuggestions(response.data.data);
                setSuggestOpen(true);
            } catch (error) {
                if (!axios.isCancel(error)) setSuggestions([]);
            }
        }, 180);
        return () => { window.clearTimeout(timer); controller.abort(); };
    }, [scan, registerId, routes.items]);

    // Pick-from grid: availability is for the selected register's location and refreshes after each sale.
    useEffect(() => {
        if (!registerId) return;
        const controller = new AbortController();
        setGridLoading(true);
        axios.get(routes.items, { params: { register_id: registerId, category_id: gridCategory ?? undefined, in_stock: inStockOnly ? 1 : 0, limit: gridLimit }, signal: controller.signal })
            .then((response) => { setGridItems(response.data.data); setGridHasMore(Boolean(response.data.meta?.has_more)); setGridError(''); })
            .catch((error) => { if (!axios.isCancel(error)) setGridError(errorMessage(error, 'Items could not be loaded.')); })
            .finally(() => { if (!controller.signal.aborted) setGridLoading(false); });
        return () => controller.abort();
    }, [registerId, gridCategory, inStockOnly, gridLimit, stockVersion, routes.items]);

    const loadHeld = useCallback(() => {
        if (!registerId) return;
        axios.get(routes.carts, { params: { register_id: registerId } }).then((response) => setHeldCarts(response.data.data)).catch(() => setHeldCarts([]));
    }, [registerId, routes.carts]);
    useEffect(loadHeld, [loadHeld]);

    const payable = quote?.payable_minor ?? 0;
    // A single payment line fills itself with the amount payable as items are added, until the cashier types over it.
    useEffect(() => {
        const amount = payable > 0 ? toMajor(payable) : '';
        setTenderRows((rows) => rows.length === 1 && rows[0].auto && rows[0].amount !== amount ? [{ ...rows[0], amount }] : rows);
    }, [payable]);
    const tenderMinor = tenderRows.map((row) => toMinor(row.amount));
    const isCash = (row: TenderRow) => bootstrap.tenders.find((entry) => entry.id === row.tenderId)?.type === 'cash';
    const otherApplied = tenderRows.reduce((sum, row, index) => isCash(row) ? sum : sum + (tenderMinor[index] ?? 0), 0)
        + (toMinor(creditAmount) ?? 0)
        + advanceUses.reduce((sum, use) => sum + (toMinor(use.amount) ?? 0), 0)
        + creditUses.reduce((sum, use) => sum + (toMinor(use.amount) ?? 0), 0);
    // Cash typed above what is still due is money handed over, not an overpayment: only the due part is applied to
    // the sale and the rest is given back as change. Card, bank and account amounts must still match exactly.
    let cashSoFar = 0;
    const tenderPlan = tenderRows.map((row, index) => {
        const typed = tenderMinor[index] ?? 0;
        if (!isCash(row)) return { applied: typed, tendered: typed, change: 0, excess: 0 };
        const due = Math.max(0, payable - otherApplied - cashSoFar);
        const applied = Math.min(typed, due);
        cashSoFar += applied;
        const tendered = row.tendered.trim() === '' ? typed : (toMinor(row.tendered) ?? 0);
        return { applied, tendered, change: Math.max(0, tendered - applied), excess: typed - applied };
    });
    const appliedMinor = otherApplied + cashSoFar;
    const remaining = payable - appliedMinor;
    const change = tenderPlan.reduce((sum, plan) => sum + plan.change, 0);
    const tenderProblems = tenderRows.flatMap((row, index) => {
        const tender = bootstrap.tenders.find((entry) => entry.id === row.tenderId);
        const amount = tenderMinor[index];
        if (row.amount.trim() === '') return [];
        if (amount === null || amount < 1) return [`Enter a valid amount for ${tender?.name ?? 'the payment'}.`];
        if (tender?.reference_required && !row.reference.trim()) return [`${tender.name} needs the authorisation or transfer reference.`];
        if (tender?.type === 'cash' && row.tendered.trim() !== '' && tenderPlan[index].tendered < tenderPlan[index].applied) return ['Cash received cannot be less than the cash amount applied.'];
        return [];
    });
    const duplicateTender = new Set(tenderRows.map((row) => row.tenderId)).size !== tenderRows.length;
    const creditMinor = toMinor(creditAmount) ?? 0;
    const creditNeedsApproval = creditMinor > 0 && !permissions.allow_credit && !creditApprovalId;
    const canComplete = Boolean(!lookingUp && session && lines.length && quote && !quoting && !quoteError && remaining === 0
        && !tenderProblems.length && !duplicateTender && !creditNeedsApproval && !pending && !busy);

    const resetSale = () => {
        generation.current++;
        setScan('');
        setChoices([]);
        setLines([]);
        setDocumentDiscount(null);
        setDiscountApprovalId('');
        setTenderRows([{ key: uid(), tenderId: defaultTenderId, amount: '', tendered: '', reference: '', auto: true }]);
        setCreditAmount('');
        setCreditApprovalId('');
        setAdvanceUses([]);
        setCreditUses([]);
        setHeldCartId(null);
        setRecallIssues(null);
        setCustomerId(null);
        setCustomer(null);
        setCustomerQuery('');
        setRegistering(null);
    };

    const available = (item: Item) => Number(item.availability[String(registerId)] ?? 0);
    const add = (item: Item, serialId?: number, scanned = false) => {
        if (available(item) <= 0) {
            notify(`${item.name} is not available at ${register?.name ?? 'this register'}.`, 'error');
            return;
        }
        setLines((current) => {
            if (item.tracking_mode === 'serialized') {
                const existing = current.find((line) => line.item.id === item.id);
                if (existing) {
                    if (serialId && existing.serialIds.includes(serialId)) return current;
                    return current.map((line) => line === existing ? {
                        ...line,
                        serialIds: serialId ? [...line.serialIds, serialId] : line.serialIds,
                        quantity: String(serialId ? line.serialIds.length + 1 : Number(line.quantity) + 1),
                    } : line);
                }
                return [...current, { key: uid(), item, quantity: '1', serialIds: serialId ? [serialId] : [], override: null, discount: null }];
            }
            const existing = current.find((line) => line.item.id === item.id && !line.override && !line.discount);
            if (existing) {
                return current.map((line) => line === existing ? { ...line, quantity: String(Number(line.quantity) + 1) } : line);
            }
            return [...current, { key: uid(), item, quantity: '1', serialIds: [], override: null, discount: null }];
        });
        if (scanned) return;
        setScan('');
        setChoices([]);
        setSuggestions([]);
        setSuggestOpen(false);
        setMessage('');
        scanRef.current?.focus();
    };

    // Scans resolve on the server so the counter never downloads the whole catalogue (NFR-01, FR-POS-02).
    const scanItem = (event: FormEvent) => {
        event.preventDefault();
        if (busy || pending) return;
        const code = readScan(scan);
        if (!code || !registerId) return;
        if (activeIndex >= 0 && suggestions[activeIndex]) {
            add(suggestions[activeIndex]);
            return;
        }
        setScan('');
        setSuggestOpen(false);
        setActiveIndex(-1);
        const current = generation.current;
        setLookingUp(count => count + 1);
        void queue(async () => {
            if (generation.current !== current) return;
            await lookup(code, current);
        }).finally(() => setLookingUp(count => count - 1));
    };

    const lookup = async (code: string, current: number) => {
        try {
            const exact = (await axios.get(routes.item_lookup, { params: { register_id: registerId, code } })).data;
            if (generation.current !== current) return;
            const matches: Item[] = exact.data;
            const serialId: number | null = exact.meta?.serial_holding_id ?? null;
            if (matches.length === 1) {
                add(matches[0], serialId ?? undefined, true);
                return;
            }
            if (matches.length > 1) {
                setChoices(matches);
                notify('That code matches more than one item. Choose the correct item.', 'error');
                return;
            }
            const searched: Item[] = (await axios.get(routes.items, { params: { register_id: registerId, q: code, limit: 12 } })).data.data;
            if (generation.current !== current) return;
            setChoices(searched);
            notify(searched.length ? 'Choose an item from the search results.' : 'No item matches that barcode, serial, SKU or name.', 'error');
        } catch (error) {
            notify(errorMessage(error, 'The item could not be looked up.'), 'error');
        }
    };

    const onSearchKey = (event: ReactKeyboardEvent<HTMLInputElement>) => {
        if (!suggestOpen || !suggestions.length) return;
        if (event.key === 'ArrowDown') { event.preventDefault(); setActiveIndex((index) => (index + 1) % suggestions.length); }
        if (event.key === 'ArrowUp') { event.preventDefault(); setActiveIndex((index) => (index <= 0 ? suggestions.length : index) - 1); }
        if (event.key === 'Escape') { event.preventDefault(); setSuggestOpen(false); setActiveIndex(-1); }
    };
    const inCart = (item: Item) => lines.filter((line) => line.item.id === item.id).reduce((sum, line) => sum + Number(line.quantity || 0), 0);

    const chooseCustomer = (chosen: Customer | null) => {
        setCustomer(chosen);
        setCustomerId(chosen?.id ?? null);
        setCustomerQuery('');
        setCustomerResults([]);
        setCustomerOpen(false);
        setRegistering(null);
        if (!chosen) window.setTimeout(() => customerRef.current?.focus(), 0);
    };
    const startRegistering = () => {
        const term = customerQuery.trim();
        const looksLikePhone = /^[0-9+()\-\s]{3,}$/.test(term);
        setRegistering({ name: looksLikePhone ? '' : term, phone: looksLikePhone ? term : '', email: '', error: '', busy: false });
        setCustomerOpen(false);
    };
    const registerCustomer = async (event: FormEvent) => {
        event.preventDefault();
        if (!registering || registering.busy) return;
        setRegistering({ ...registering, busy: true, error: '' });
        try {
            const response = await axios.post(routes.customer_register, { name: registering.name, phone: registering.phone, email: registering.email || null });
            chooseCustomer(response.data.data);
            notify(`${response.data.data.display_name} is registered and added to this sale.`);
        } catch (error) {
            const code = axios.isAxiosError(error) ? (error.response?.data as { code?: string })?.code : undefined;
            setRegistering({ ...registering, busy: false, error: errorMessage(error, 'The customer could not be registered.') });
            if (code === 'customer_phone_exists') setCustomerQuery(registering.phone);
        }
    };
    const onCustomerKey = (event: ReactKeyboardEvent<HTMLInputElement>) => {
        const options = customerResults.length;
        if (event.key === 'ArrowDown' && options) { event.preventDefault(); setCustomerOpen(true); setCustomerActive((index) => (index + 1) % options); }
        if (event.key === 'ArrowUp' && options) { event.preventDefault(); setCustomerActive((index) => (index <= 0 ? options : index) - 1); }
        if (event.key === 'Enter') {
            event.preventDefault();
            if (customerActive >= 0 && customerResults[customerActive]) chooseCustomer(customerResults[customerActive]);
            else if (customerResults.length === 1) chooseCustomer(customerResults[0]);
        }
        if (event.key === 'Escape') { setCustomerOpen(false); setCustomerActive(-1); }
    };

    const updateLine = (key: string, change: Partial<CartLine>) => setLines((current) => current.map((line) => line.key === key ? { ...line, ...change } : line));

    const hold = async () => {
        if (!registerId || !lines.length || busy) return;
        setBusy(true);
        try {
            const response = await axios.post(routes.hold, cartPayload);
            notify(`Cart #${response.data.data.cart_id} is held. Held carts do not reserve stock.`);
            if (heldCartId) await axios.delete(`${routes.carts}/${heldCartId}`).catch(() => undefined);
            resetSale();
            loadHeld();
        } catch (error) {
            notify(errorMessage(error, 'Unable to hold this cart.'), 'error');
        } finally {
            setBusy(false);
        }
    };

    const recall = async (cartId: number) => {
        if (lines.length && !window.confirm('Replace the current cart with the held cart?')) return;
        setBusy(true);
        try {
            const data = (await axios.get(`${routes.carts}/${cartId}`)).data.data;
            const ids = [...new Set((data.lines as Record<string, unknown>[]).map((line) => Number(line.item_variant_id)))];
            const current: Item[] = ids.length ? (await axios.get(routes.items, { params: { register_id: registerId, ids } })).data.data : [];
            const recalled: CartLine[] = data.lines.flatMap((line: Record<string, unknown>) => {
                const item = current.find((entry) => entry.id === Number(line.item_variant_id));
                if (!item) return [];
                const override = line.override_unit_price_minor !== undefined
                    ? { price: toMajor(Number(line.override_unit_price_minor)), reason: String(line.override_reason ?? ''), approvalId: '' } : null;
                const discount = line.line_discount as { method: 'percentage' | 'amount'; percentage?: string; amount_minor?: number } | undefined;
                return [{
                    key: uid(), item, quantity: String(line.quantity).replace(/\.?0+$/, '') || '0',
                    serialIds: (line.serial_holding_ids as number[]) ?? [], override,
                    discount: discount ? { method: discount.method, value: discount.method === 'percentage' ? String(discount.percentage ?? '') : toMajor(discount.amount_minor ?? 0) } : null,
                }];
            });
            resetSale();
            setLines(recalled);
            setCustomerId(data.cart.customer_id ?? null);
            setCustomer(bootstrap.customers.find((entry) => entry.id === data.cart.customer_id) ?? (data.cart.customer_id ? { id: data.cart.customer_id, display_name: `Customer #${data.cart.customer_id}`, account_number: null } : null));
            const docDiscount = data.document_discount as { method: 'percentage' | 'amount'; percentage?: string; amount_minor?: number } | null;
            setDocumentDiscount(docDiscount ? { method: docDiscount.method, value: docDiscount.method === 'percentage' ? String(docDiscount.percentage ?? '') : toMajor(docDiscount.amount_minor ?? 0) } : null);
            setHeldCartId(cartId);
            const issues: RecallIssue[] = [...data.issues];
            if (data.held_total_minor !== null && data.current_total_minor !== null && data.held_total_minor !== data.current_total_minor) {
                issues.push({ type: 'total', message: `The total changed from ${money(data.held_total_minor)} to ${money(data.current_total_minor)}.` });
            }
            setRecallIssues(issues);
            notify(issues.length ? 'Cart recalled. Review the changes before taking payment.' : 'Cart recalled. Nothing changed since it was held.', issues.length ? 'error' : 'success');
        } catch (error) {
            notify(errorMessage(error, 'Unable to recall this cart.'), 'error');
        } finally {
            setBusy(false);
        }
    };

    const discard = async (cartId: number) => {
        if (!window.confirm(`Discard held cart #${cartId}? This cannot be undone.`)) return;
        try {
            await axios.delete(`${routes.carts}/${cartId}`);
            notify(`Held cart #${cartId} discarded.`);
            loadHeld();
        } catch (error) {
            notify(errorMessage(error, 'Unable to discard this cart.'), 'error');
        }
    };

    const finishSale = (result: SaleResult) => {
        localStorage.removeItem(PENDING_KEY);
        localStorage.setItem(LAST_SALE_KEY, JSON.stringify(result));
        setPending(null);
        setLastSale(result);
        resetSale();
        loadHeld();
        setStockVersion((version) => version + 1);
        notify(`${result.replayed ? 'Sale already recorded' : 'Sale completed'}: ${result.invoice_number}.${result.change_minor ? ` Give change ${money(result.change_minor)}.` : ''}`);
        scanRef.current?.focus();
    };

    const submit = async (payload: Record<string, unknown>) => {
        setBusy(true);
        try {
            const response = await axios.post(routes.complete, payload);
            finishSale(response.data.data);
            setDrawerError(false);
            try {
                await afterSale(response.data.data);
            } catch {
                setDrawerError(true);
            }
        } catch (error) {
            if (axios.isAxiosError(error) && error.response && error.response.status < 500) {
                // The server rejected the sale; nothing was posted, so the cart can be corrected and retried.
                localStorage.removeItem(PENDING_KEY);
                setPending(null);
            }
            notify(errorMessage(error, 'Unable to complete this sale.'), 'error');
        } finally {
            setBusy(false);
        }
    };

    const complete = async () => {
        if (!canComplete || !session || !quote) return;
        const payload = {
            ...cartPayload,
            request_key: uid(),
            cash_session_id: session.id,
            held_cart_id: heldCartId,
            expected_payable_minor: quote.payable_minor,
            credit_minor: creditMinor,
            credit_approval_id: creditApprovalId ? Number(creditApprovalId) : null,
            tenders: tenderRows.flatMap((row, index) => {
                const plan = tenderPlan[index];
                if (plan.applied < 1) return [];
                return [{
                    tender_id: row.tenderId,
                    amount_minor: plan.applied,
                    tendered_minor: Math.max(plan.tendered, plan.applied),
                    external_reference: row.reference.trim() || null,
                }];
            }),
            advance_applications: advanceUses.filter((use) => (toMinor(use.amount) ?? 0) > 0).map((use) => ({ customer_payment_id: use.id, amount_minor: toMinor(use.amount) })),
            credit_note_applications: creditUses.filter((use) => (toMinor(use.amount) ?? 0) > 0).map((use) => ({ credit_note_id: use.id, amount_minor: toMinor(use.amount) })),
        };
        const record: Pending = { request_key: payload.request_key, payload, at: new Date().toISOString() };
        localStorage.setItem(PENDING_KEY, JSON.stringify(record));
        setPending(record);
        await submit(payload);
    };

    const checkPending = async () => {
        if (!pending) return;
        setBusy(true);
        try {
            const data = (await axios.get(`${routes.completions}/${pending.request_key}`)).data.data;
            if (data.status === 'completed') {
                finishSale(data);
            } else {
                notify('The previous sale was not recorded. Retry it, or cancel it and start again.', 'error');
                setPending({ ...pending, at: 'checked' });
            }
        } catch (error) {
            notify(errorMessage(error, 'The sale status could not be checked.'), 'error');
        } finally {
            setBusy(false);
        }
    };

    const printReceipt = async (sale: SaleResult) => {
        try {
            await axios.post(`${routes.receipts}/${sale.invoice_id}/prints`, {});
            window.open(`${routes.receipts}/${sale.invoice_id}?print=1`, '_blank', 'noopener');
        } catch (error) {
            if (axios.isAxiosError(error) && (error.response?.data as { code?: string })?.code === 'receipt_reprint_reason_required') {
                window.open(`${routes.receipts}/${sale.invoice_id}`, '_blank', 'noopener');
                notify('This receipt was already printed. Give a reprint reason on the receipt page.', 'error');
            } else {
                notify(errorMessage(error, 'The receipt could not be printed. Try again; the sale is safely recorded.'), 'error');
            }
        }
    };

    const lookupCredit = async (event: FormEvent) => {
        event.preventDefault();
        if (!creditLookup.trim()) return;
        try {
            const data = (await axios.get(routes.credit_notes, { params: { number: creditLookup.trim(), customer_id: customerId } })).data.data;
            if (creditUses.some((use) => use.id === data.id)) return;
            setCreditUses((current) => [...current, { id: data.id, number: data.number, available: data.available_minor, amount: '' }]);
            setCreditLookup('');
        } catch (error) {
            notify(errorMessage(error, 'Credit note not found.'), 'error');
        }
    };

    const fillRemaining = (key: string) => {
        const index = tenderRows.findIndex((entry) => entry.key === key);
        if (index < 0) return;
        const current = tenderPlan[index].applied;
        const amount = Math.max(0, current + remaining);
        setTenderRows((rows) => rows.map((entry) => entry.key === key ? { ...entry, amount: toMajor(amount) } : entry));
    };

    useEffect(() => {
        const onKey = (event: KeyboardEvent) => {
            if (event.key === 'F2') { event.preventDefault(); scanRef.current?.focus(); }
            if (event.key === 'F4') { event.preventDefault(); customerRef.current?.focus(); }
            if (event.key === 'F9') { event.preventDefault(); void hold(); }
            if (event.key === 'F8' || (event.key === 'Enter' && (event.ctrlKey || event.metaKey))) { event.preventDefault(); void complete(); }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    });

    if (!bootstrap.registers.length) {
        return <div className="app-panel"><div className="app-empty"><p className="font-bold">No register is assigned</p><p className="mt-1">Ask an administrator to assign your account to an active register.</p></div></div>;
    }

    const inputDark = 'mt-1 min-h-10 w-full rounded-lg border border-slate-600 bg-slate-900 px-3 py-2 text-white placeholder:text-slate-500 focus:outline-none focus:ring-2 focus:ring-blue-400';
    const stopEnter = (event: ReactKeyboardEvent) => {
        if (event.key === 'Enter' && !event.ctrlKey && !(event.target as HTMLElement).closest('form')) event.preventDefault();
    };

    return <div className="pos-layout grid items-start gap-4 xl:grid-cols-[minmax(0,1fr)_26rem]">
        <div className="space-y-4">
            {pending && <section role="alert" className="rounded-xl border-2 border-amber-500 bg-amber-50 p-4 text-amber-950 dark:bg-amber-950/40 dark:text-amber-100">
                <h2 className="font-bold">! A sale may not have finished</h2>
                <p className="mt-1 text-sm">A completion was sent at {pending.at === 'checked' ? 'an earlier time' : new Date(pending.at).toLocaleTimeString()} without a confirmed result. Check its status before starting another sale so it is not posted twice.</p>
                <div className="mt-3 flex flex-wrap gap-2">
                    <button type="button" className="app-button-primary" disabled={busy} onClick={checkPending}>Check sale status</button>
                    {pending.at === 'checked' && <>
                        <button type="button" className="app-button-secondary" disabled={busy} onClick={() => submit(pending.payload)}>Retry the same sale</button>
                        <button type="button" className="app-button-secondary" disabled={busy} onClick={() => { localStorage.removeItem(PENDING_KEY); setPending(null); }}>Cancel it</button>
                    </>}
                </div>
            </section>}

            <section className="app-panel overflow-visible">
                <div className="grid gap-4 p-4 sm:grid-cols-2">
                    <label className="app-label" htmlFor="pos-register">Register
                        <select id="pos-register" value={registerId} onChange={(event) => { setRegisterId(Number(event.target.value)); resetSale(); }} className="app-input">
                            {bootstrap.registers.map((entry) => <option key={entry.id} value={entry.id}>{entry.name} ({entry.code})</option>)}
                        </select>
                    </label>
                    <div className="app-label">
                        <label htmlFor="pos-customer">Customer <span className="font-normal text-slate-500 dark:text-slate-400">(F4)</span></label>
                        {customer ? <div className="mt-1 flex min-h-10 flex-wrap items-center justify-between gap-2 rounded-lg border border-blue-300 bg-blue-50 px-3 py-2 dark:border-blue-800 dark:bg-blue-950/40">
                            <span className="min-w-0">
                                <span className="block truncate font-semibold">{customer.display_name}</span>
                                <span className="block truncate text-xs font-normal text-slate-600 dark:text-slate-300">{[customer.phone, customer.account_number].filter(Boolean).join(' · ') || 'No mobile number recorded'}</span>
                            </span>
                            <span className="flex shrink-0 gap-2 text-sm font-semibold">
                                <a className="app-link" href={`${routes.customer_pages}/${customer.id}`} target="_blank" rel="noopener">History</a>
                                <button type="button" className="app-link" onClick={() => chooseCustomer(null)}>Change</button>
                            </span>
                        </div> : <div className="relative mt-1">
                            <input id="pos-customer" ref={customerRef} value={customerQuery} onChange={(event) => setCustomerQuery(event.target.value)} onKeyDown={onCustomerKey}
                                onFocus={() => { if (customerResults.length) setCustomerOpen(true); }} onBlur={() => window.setTimeout(() => setCustomerOpen(false), 150)}
                                placeholder="Walk-in · search name or mobile number" className="app-input mt-0 w-full" autoComplete="off"
                                role="combobox" aria-autocomplete="list" aria-expanded={customerOpen && customerQuery.trim().length >= 2} aria-controls="pos-customer-results"
                                aria-activedescendant={customerActive >= 0 ? `pos-customer-${customerResults[customerActive]?.id}` : undefined}/>
                            {customerOpen && customerQuery.trim().length >= 2 && <ul id="pos-customer-results" role="listbox" aria-label="Matching customers"
                                className="absolute inset-x-0 top-full z-40 mt-1 max-h-80 overflow-y-auto rounded-lg border border-slate-200 bg-white text-sm font-normal shadow-xl dark:border-slate-700 dark:bg-slate-900">
                                {customerResults.map((entry, index) => <li key={entry.id} id={`pos-customer-${entry.id}`} role="option" aria-selected={index === customerActive}
                                    onMouseDown={(event) => { event.preventDefault(); chooseCustomer(entry); }} onMouseEnter={() => setCustomerActive(index)}
                                    className={`cursor-pointer px-3 py-2 ${index === customerActive ? 'bg-blue-50 dark:bg-blue-950/50' : ''}`}>
                                    <span className="block font-semibold">{entry.display_name}</span>
                                    <span className="block text-xs text-slate-500 dark:text-slate-400">{[entry.phone, entry.account_number, entry.purchase_count ? `${entry.purchase_count} purchase(s)` : 'no purchases yet'].filter(Boolean).join(' · ')}</span>
                                </li>)}
                                {!customerResults.length && <li className="px-3 py-2 text-slate-500 dark:text-slate-400">No customer found.</li>}
                                {permissions.can_register_customer && <li role="option" aria-selected={false} onMouseDown={(event) => { event.preventDefault(); startRegistering(); }}
                                    className="cursor-pointer border-t border-slate-200 px-3 py-2 font-semibold text-blue-700 hover:bg-blue-50 dark:border-slate-700 dark:text-blue-300 dark:hover:bg-blue-950/50">+ Register “{customerQuery.trim()}” as a new customer</li>}
                            </ul>}
                            {permissions.can_register_customer && !registering && <button type="button" className="app-link mt-1 text-sm" onClick={startRegistering}>+ New customer</button>}
                        </div>}
                    </div>
                    {registering && <form onSubmit={registerCustomer} className="space-y-3 rounded-lg border border-blue-300 p-3 sm:col-span-2 dark:border-blue-800" aria-label="Register a new customer">
                        <p className="text-sm font-semibold">Register a new customer <span className="font-normal text-slate-500 dark:text-slate-400">— their name and mobile number will print on the receipt.</span></p>
                        <div className="grid gap-3 sm:grid-cols-3">
                            <label className="app-label">Full name (required)<input className="app-input" required minLength={2} maxLength={160} autoFocus value={registering.name} onChange={(event) => setRegistering({ ...registering, name: event.target.value })}/></label>
                            <label className="app-label">Mobile number (required)<input className="app-input" required inputMode="tel" maxLength={30} value={registering.phone} placeholder="077 123 4567" onChange={(event) => setRegistering({ ...registering, phone: event.target.value })}/></label>
                            <label className="app-label">Email (optional)<input className="app-input" type="email" maxLength={190} value={registering.email} onChange={(event) => setRegistering({ ...registering, email: event.target.value })}/></label>
                        </div>
                        {registering.error && <p role="alert" className="text-sm text-red-700 dark:text-red-300">✕ {registering.error}</p>}
                        <div className="flex gap-2">
                            <button className="app-button-primary" disabled={registering.busy}>{registering.busy ? 'Saving…' : 'Save and use for this sale'}</button>
                            <button type="button" className="app-button-secondary" onClick={() => setRegistering(null)}>Cancel</button>
                        </div>
                    </form>}
                </div>
                <div className={`flex flex-wrap items-center justify-between gap-2 rounded-b-2xl border-t px-4 py-2 text-sm font-semibold ${session ? 'border-emerald-200 bg-emerald-50 text-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-100' : 'border-amber-200 bg-amber-50 text-amber-950 dark:bg-amber-950/40 dark:text-amber-100'}`}>
                    <span>{session ? `✓ Cash session #${session.id} open since ${new Date(session.opened_at).toLocaleTimeString()}` : '! No open cash session for this register. You can build and hold carts, but not take payment.'}</span>
                    <a className="app-link" href={session ? `${routes.sessions}/${session.id}` : routes.sessions}>{session ? 'View session' : 'Open a session'}</a>
                </div>
            </section>

            <section className="app-panel">
                <div className="app-panel-header"><div><p className="app-eyebrow">Find items</p><h2 className="app-section-title">Scan, search or pick <span className="text-sm font-normal text-[var(--app-muted)]">(F2)</span></h2></div></div>
                <div className="p-4">
                    <form onSubmit={scanItem} className="flex gap-2">
                        <div className="relative min-w-0 flex-1">
                            <label className="sr-only" htmlFor="pos-item-search">Barcode, serial, SKU or item name</label>
                            <input id="pos-item-search" ref={scanRef} autoFocus value={scan} onChange={(event) => { setActiveIndex(-1); setScan(event.target.value); }} onKeyDown={onSearchKey}
                                onFocus={() => { if (suggestions.length) setSuggestOpen(true); }} onBlur={() => window.setTimeout(() => setSuggestOpen(false), 150)}
                                placeholder="Scan barcode or serial, enter SKU, or type a name" className="app-input mt-0 w-full" autoComplete="off"
                                role="combobox" aria-autocomplete="list" aria-expanded={suggestOpen && suggestions.length > 0} aria-controls="pos-suggestions"
                                aria-activedescendant={activeIndex >= 0 ? `pos-suggestion-${suggestions[activeIndex]?.id}` : undefined}/>
                            {suggestOpen && scan.trim().length >= 2 && <ul id="pos-suggestions" role="listbox" aria-label="Suggested items"
                                className="absolute inset-x-0 top-full z-30 mt-1 max-h-80 overflow-y-auto rounded-lg border border-slate-200 bg-white shadow-xl dark:border-slate-700 dark:bg-slate-900">
                                {suggestions.length ? suggestions.map((item, index) => <li key={item.id} id={`pos-suggestion-${item.id}`} role="option" aria-selected={index === activeIndex} aria-disabled={available(item) <= 0}
                                    onMouseDown={(event) => { event.preventDefault(); add(item); }}
                                    className={`flex cursor-pointer items-center justify-between gap-3 px-3 py-2 text-sm ${index === activeIndex ? 'bg-blue-50 dark:bg-blue-950/50' : ''} ${available(item) <= 0 ? 'opacity-60' : ''}`}>
                                    <span className="min-w-0"><span className="block truncate font-semibold">{item.name}</span>
                                        <span className="block truncate text-xs text-[var(--app-muted)]">{item.sku}{item.brand_name ? ` · ${item.brand_name}` : ''}{item.category_name ? ` · ${item.category_name}` : ''}</span></span>
                                    <span className="shrink-0 text-right"><span className="block font-bold tabular-nums">{money(item.sales_price_minor)}</span>
                                        <span className={`block text-xs ${available(item) > 0 ? 'text-emerald-700 dark:text-emerald-300' : 'text-red-700 dark:text-red-300'}`}>{available(item) > 0 ? `✓ ${available(item)} in stock` : '✕ Out of stock'}</span></span>
                                </li>) : <li className="px-3 py-2 text-sm text-[var(--app-muted)]">No matching items.</li>}
                            </ul>}
                        </div>
                        <button className="app-button-primary shrink-0">Add</button>
                    </form>
                    <p className="app-help mt-1">Type two or more letters for suggestions. Use ↑ ↓ and Enter to pick, Esc to close.</p>
                    {choices.length > 0 && <ul className="mt-3 grid gap-2 sm:grid-cols-2" aria-label="Matching items">
                        {choices.map((item) => <li key={item.id}><button type="button" onClick={() => add(item)} disabled={available(item) <= 0} className="w-full rounded-lg border border-[var(--app-border)] p-3 text-left hover:border-blue-400 focus:outline-none focus:ring-2 focus:ring-blue-500 disabled:opacity-50">
                            <span className="block font-semibold">{item.name}</span>
                            <span className="text-xs text-[var(--app-muted)]">{item.sku} · {money(item.sales_price_minor)} · {available(item) > 0 ? `${available(item)} available` : 'Out of stock'}</span>
                        </button></li>)}
                    </ul>}

                    <div className="mt-4 border-t border-slate-200 pt-4 dark:border-slate-700">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <div className="flex flex-wrap gap-2" role="group" aria-label="Filter items by category">
                                {[{ id: null as number | null, name: 'All items', item_count: 0 }, ...bootstrap.categories].map((category) => <button key={category.id ?? 'all'} type="button"
                                    aria-pressed={gridCategory === category.id} onClick={() => { setGridCategory(category.id); setGridLimit(24); }}
                                    className={`rounded-full border px-3 py-1 text-sm font-semibold focus:outline-none focus:ring-2 focus:ring-blue-500 ${gridCategory === category.id ? 'border-blue-600 bg-blue-600 text-white' : 'border-slate-300 hover:border-blue-400 dark:border-slate-600'}`}>
                                    {category.name}{category.id !== null ? <span className="ml-1 font-normal opacity-80">({category.item_count})</span> : null}
                                </button>)}
                            </div>
                            <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={inStockOnly} onChange={(event) => { setInStockOnly(event.target.checked); setGridLimit(24); }}/>In stock only</label>
                        </div>
                        {gridError && <p role="alert" className="mt-3 text-sm text-red-700 dark:text-red-300">✕ {gridError}</p>}
                        <ul className="pos-item-grid mt-3 grid max-h-[30rem] grid-cols-2 gap-2 overflow-y-auto pr-1 sm:grid-cols-3 2xl:grid-cols-4" aria-label="Available items" aria-busy={gridLoading}>
                            {gridItems.map((item) => {
                                const stock = available(item);
                                const count = inCart(item);
                                return <li key={item.id}><button type="button" onClick={() => add(item)} disabled={stock <= 0}
                                    title={`${item.name} · ${item.sku}`}
                                    className="relative flex h-full w-full flex-col rounded-xl border border-slate-200 bg-white p-3 dark:border-slate-700 dark:bg-slate-900 text-left transition hover:border-blue-400 hover:shadow focus:outline-none focus:ring-2 focus:ring-blue-500 disabled:cursor-not-allowed disabled:opacity-50">
                                    {count > 0 && <span className="absolute right-2 top-2 rounded-full bg-blue-600 px-2 text-xs font-bold text-white" aria-label={`${count} in cart`}>×{count}</span>}
                                    <span className="text-[0.7rem] font-semibold uppercase tracking-wide text-[var(--app-muted)]">{item.brand_name ?? item.category_name ?? ''}</span>
                                    <span className="mt-0.5 line-clamp-2 pr-6 text-sm font-semibold leading-snug">{item.name}</span>
                                    <span className="mt-auto pt-2 text-xs text-[var(--app-muted)]">{item.sku}{item.tracking_mode === 'serialized' ? ' · serial' : ''}</span>
                                    <span className="flex items-end justify-between gap-2">
                                        <span className="font-bold tabular-nums">{money(item.sales_price_minor)}</span>
                                        <span className={`text-xs font-semibold ${stock > 0 ? 'text-emerald-700 dark:text-emerald-300' : 'text-red-700 dark:text-red-300'}`}>{stock > 0 ? `✓ ${stock}` : '✕ None'}</span>
                                    </span>
                                </button></li>;
                            })}
                        </ul>
                        {!gridLoading && !gridItems.length && !gridError && <p className="app-empty">No items {inStockOnly ? 'in stock ' : ''}in this category.</p>}
                        <div className="mt-2 flex items-center justify-between text-sm text-[var(--app-muted)]">
                            <span aria-live="polite">{gridLoading ? 'Loading items…' : `${gridItems.length} item(s) shown`}</span>
                            {gridHasMore && <button type="button" className="app-link" onClick={() => setGridLimit((limit) => Math.min(60, limit + 24))} disabled={gridLimit >= 60}>{gridLimit >= 60 ? 'Search to narrow the list' : 'Show more'}</button>}
                        </div>
                    </div>
                </div>
            </section>

            {recallIssues && recallIssues.length > 0 && <section role="alert" className="rounded-xl border border-amber-500 bg-amber-50 p-4 text-sm text-amber-950 dark:bg-amber-950/40 dark:text-amber-100">
                <h2 className="font-bold">! Review the recalled cart</h2>
                <ul className="mt-2 list-disc space-y-1 pl-5">{recallIssues.map((issue, index) => <li key={index}>{issue.message}</li>)}</ul>
                <button type="button" className="app-button-secondary mt-3" onClick={() => setRecallIssues([])}>I have reviewed these changes</button>
            </section>}

            <section className="app-panel">
                <div className="app-panel-header"><div><p className="app-eyebrow">Current sale{heldCartId ? ` · recalled cart #${heldCartId}` : ''}</p><h2 className="app-section-title">Cart</h2></div>
                    {lines.length > 0 && <button type="button" className="app-link text-sm" onClick={() => { if (window.confirm('Clear the current cart?')) resetSale(); }}>Clear cart</button>}
                </div>
                {lines.length ? <ul className="divide-y divide-[var(--app-border)]">
                    {lines.map((line, index) => {
                        const quoted = quote?.lines[index];
                        const locationSerials = line.item.serials.filter((serial) => serial.location_id === register?.location_id);
                        return <li key={line.key} className="space-y-3 p-4">
                            <div className="flex flex-wrap items-start justify-between gap-3">
                                <div className="min-w-0"><p className="font-semibold">{line.item.name}</p><p className="text-xs text-[var(--app-muted)]">{line.item.sku} · list {money(line.item.sales_price_minor)} · {available(line.item)} available</p></div>
                                <div className="flex items-center gap-3">
                                    <label className="flex items-center gap-2 text-sm">Qty
                                        <input aria-label={`Quantity of ${line.item.name}`} inputMode="decimal" value={line.quantity} disabled={line.item.tracking_mode === 'serialized'}
                                            onChange={(event) => updateLine(line.key, { quantity: event.target.value })}
                                            className={`app-input-sm w-20 text-center ${QUANTITY.test(line.quantity) ? '' : 'border-red-600'}`}/>
                                    </label>
                                    <span className="min-w-24 text-right font-bold tabular-nums">{quoted ? money(quoted.total_minor) : '—'}</span>
                                    <button type="button" onClick={() => setLines((current) => current.filter((entry) => entry.key !== line.key))} className="rounded px-2 py-1 text-sm font-semibold text-red-700 hover:bg-red-50 focus:outline-none focus:ring-2 focus:ring-red-500 dark:text-red-300 dark:hover:bg-red-950/40">Remove</button>
                                </div>
                            </div>
                            {quoted && (quoted.line_discount_minor > 0 || quoted.document_discount_minor > 0 || quoted.unit_price_minor !== line.item.sales_price_minor) && <p className="text-xs text-[var(--app-muted)]">
                                Unit {money(quoted.unit_price_minor)}{quoted.line_discount_minor > 0 ? ` · line discount −${money(quoted.line_discount_minor)}` : ''}{quoted.document_discount_minor > 0 ? ` · sale discount −${money(quoted.document_discount_minor)}` : ''} · tax {money(quoted.tax_minor)}
                            </p>}
                            {line.item.tracking_mode === 'serialized' && <fieldset>
                                <legend className="text-sm font-semibold">Serial numbers <span className="font-normal text-[var(--app-muted)]">— select one per unit sold ({line.serialIds.length} selected)</span></legend>
                                <div className="mt-1 flex flex-wrap gap-2">
                                    {locationSerials.map((serial) => <label key={serial.id} className="flex items-center gap-1 rounded border border-[var(--app-border)] px-2 py-1 font-mono text-xs">
                                        <input type="checkbox" checked={line.serialIds.includes(serial.id)} onChange={(event) => {
                                            const ids = event.target.checked ? [...line.serialIds, serial.id] : line.serialIds.filter((id) => id !== serial.id);
                                            updateLine(line.key, { serialIds: ids, quantity: String(Math.max(1, ids.length)) });
                                        }}/>{serial.serial}
                                    </label>)}
                                    {!locationSerials.length && <span className="text-sm text-red-700 dark:text-red-300">No sellable serial at this location.</span>}
                                </div>
                            </fieldset>}
                            <details className="text-sm" open={Boolean(line.override || line.discount)}>
                                <summary className="cursor-pointer font-semibold text-[var(--app-muted)]">Price override or line discount</summary>
                                <div className="mt-2 grid gap-3 sm:grid-cols-2">
                                    <div className="space-y-2 rounded-lg border border-[var(--app-border)] p-3">
                                        <label className="flex items-center gap-2 font-semibold"><input type="checkbox" checked={Boolean(line.override)} onChange={(event) => updateLine(line.key, { override: event.target.checked ? { price: toMajor(line.item.sales_price_minor), reason: '', approvalId: '' } : null })}/>Override unit price</label>
                                        {line.override && <>
                                            <label className="app-label">New unit price<input className="app-input" inputMode="decimal" value={line.override.price} onChange={(event) => updateLine(line.key, { override: { ...line.override!, price: event.target.value } })}/></label>
                                            <label className="app-label">Reason (required)<input className="app-input" value={line.override.reason} maxLength={240} onChange={(event) => updateLine(line.key, { override: { ...line.override!, reason: event.target.value } })} placeholder="Price match with competitor"/></label>
                                            {!permissions.allow_override && <label className="app-label">Approval number<input className="app-input" inputMode="numeric" value={line.override.approvalId} onChange={(event) => updateLine(line.key, { override: { ...line.override!, approvalId: event.target.value.replace(/\D/g, '') } })}/><span className="app-help">You need a supervisor approval for this exact price. <a className="app-link" href={routes.approvals} target="_blank" rel="noopener">Request one</a>.</span></label>}
                                        </>}
                                    </div>
                                    <DiscountEditor label="Line discount" discount={line.discount} onChange={(discount) => updateLine(line.key, { discount })} money={money} />
                                </div>
                            </details>
                        </li>;
                    })}
                </ul> : <div className="app-empty"><p className="font-semibold">The cart is empty</p><p className="mt-1">Scan a barcode or serial, or search for an item, to begin.</p></div>}
                {lines.length > 0 && <div className="border-t border-[var(--app-border)] p-4">
                    <div className="grid gap-3 sm:grid-cols-2">
                        <DiscountEditor label="Discount on the whole sale" discount={documentDiscount} onChange={setDocumentDiscount} money={money} />
                        {!permissions.allow_discount && (documentDiscount || lines.some((line) => line.discount)) && <label className="app-label">Discount approval number
                            <input className="app-input" inputMode="numeric" value={discountApprovalId} onChange={(event) => setDiscountApprovalId(event.target.value.replace(/\D/g, ''))}/>
                            <span className="app-help">The approval must match the total discount amount. <a className="app-link" href={routes.approvals} target="_blank" rel="noopener">Request one</a>.</span>
                        </label>}
                    </div>
                </div>}
            </section>

            <section className="app-panel">
                <div className="app-panel-header"><div><p className="app-eyebrow">Parked sales</p><h2 className="app-section-title">Held carts</h2></div><button type="button" className="app-link text-sm" onClick={loadHeld}>Refresh</button></div>
                {heldCarts.length ? <ul className="divide-y divide-[var(--app-border)]">{heldCarts.map((cart) => <li key={cart.id} className="flex flex-wrap items-center justify-between gap-2 p-3 text-sm">
                    <span><span className="font-semibold">#{cart.id}</span> · {cart.customer_name ?? 'Walk-in'} · {cart.line_count} line(s) · {cart.quote_total_minor !== null ? money(cart.quote_total_minor) : 'total to review'} · held {new Date(cart.held_at).toLocaleString()}</span>
                    <span className="flex gap-2"><button type="button" className="app-button-secondary" disabled={busy} onClick={() => recall(cart.id)}>Recall</button><button type="button" className="app-button-secondary" onClick={() => discard(cart.id)}>Discard</button></span>
                </li>)}</ul> : <p className="app-empty">No held carts for this register.</p>}
            </section>
        </div>

        <aside className="overflow-hidden rounded-2xl bg-slate-950 text-white shadow-xl xl:sticky xl:top-20" aria-label="Payment">
            <div className="border-b border-slate-800 p-5">
                <p className="text-sm font-semibold text-slate-400">Amount payable {quoting && <span aria-live="polite">· updating…</span>}</p>
                <p className="mt-1 text-4xl font-black tabular-nums tracking-tight">{quote ? money(quote.payable_minor) : '—'}</p>
                {quote && <dl className="mt-3 grid grid-cols-2 gap-y-1 text-sm text-slate-300 tabular-nums">
                    <dt>Subtotal</dt><dd className="text-right">{money(quote.subtotal_minor)}</dd>
                    {(quote.line_discount_minor + quote.document_discount_minor) > 0 && <><dt>Discounts</dt><dd className="text-right">−{money(quote.line_discount_minor + quote.document_discount_minor)}</dd></>}
                    {quote.charge_minor > 0 && <><dt>Charges</dt><dd className="text-right">{money(quote.charge_minor)}</dd></>}
                    <dt>Tax</dt><dd className="text-right">{money(quote.tax_minor)}</dd>
                    {quote.rounding_adjustment_minor !== 0 && <><dt>Rounding</dt><dd className="text-right">{money(quote.rounding_adjustment_minor)}</dd></>}
                </dl>}
                {quoteError && <p role="alert" className="mt-2 text-sm text-red-300">✕ {quoteError}</p>}
            </div>
            <div className="space-y-4 p-5" onKeyDown={stopEnter}>
                <fieldset className="space-y-3">
                    <legend className="text-sm font-semibold text-slate-200">Payments</legend>
                    {tenderRows.map((row, index) => {
                        const tender = bootstrap.tenders.find((entry) => entry.id === row.tenderId);
                        const plan = tenderPlan[index];
                        return <div key={row.key} className="space-y-2 rounded-lg border border-slate-700 p-3">
                            <div className="flex gap-2">
                                <label className="flex-1 text-xs text-slate-300">Method
                                    <select value={row.tenderId} onChange={(event) => setTenderRows((rows) => rows.map((entry) => entry.key === row.key ? { ...entry, tenderId: Number(event.target.value) } : entry))} className={inputDark}>
                                        {bootstrap.tenders.map((entry) => <option key={entry.id} value={entry.id}>{entry.name}</option>)}
                                    </select>
                                </label>
                                <label className="w-32 text-xs text-slate-300">Amount
                                    <input inputMode="decimal" value={row.amount} onChange={(event) => setTenderRows((rows) => rows.map((entry) => entry.key === row.key ? { ...entry, amount: event.target.value, auto: false } : entry))} className={inputDark} placeholder="0.00"/>
                                </label>
                            </div>
                            <div className="flex flex-wrap gap-2 text-xs">
                                <button type="button" className="rounded border border-slate-600 px-2 py-1 hover:bg-slate-800 focus:outline-none focus:ring-2 focus:ring-blue-400" onClick={() => fillRemaining(row.key)}>Pay remaining</button>
                                {tenderRows.length > 1 && <button type="button" className="rounded border border-slate-600 px-2 py-1 hover:bg-slate-800" onClick={() => setTenderRows((rows) => rows.filter((entry) => entry.key !== row.key))}>Remove</button>}
                            </div>
                            {tender?.type === 'cash' && <label className="block text-xs text-slate-300">Cash received (for change)
                                <input inputMode="decimal" value={row.tendered} onChange={(event) => setTenderRows((rows) => rows.map((entry) => entry.key === row.key ? { ...entry, tendered: event.target.value } : entry))} className={inputDark} placeholder={row.amount || '0.00'}/>
                            </label>}
                            {tender?.type === 'cash' && plan.excess > 0 && <p className="text-xs text-emerald-300">LKR {toMajor(plan.applied)} applied to this sale · give back LKR {toMajor(plan.change)} change</p>}
                            {Boolean(tender?.reference_required) && <label className="block text-xs text-slate-300">Authorisation or transfer reference (required)
                                <input value={row.reference} maxLength={160} onChange={(event) => setTenderRows((rows) => rows.map((entry) => entry.key === row.key ? { ...entry, reference: event.target.value } : entry))} className={inputDark}/>
                            </label>}
                        </div>;
                    })}
                    {tenderRows.length < bootstrap.tenders.length && <button type="button" className="w-full rounded-lg border border-dashed border-slate-600 py-2 text-sm hover:bg-slate-900 focus:outline-none focus:ring-2 focus:ring-blue-400" onClick={() => {
                        const unused = bootstrap.tenders.find((tender) => !tenderRows.some((row) => row.tenderId === tender.id));
                        if (unused) setTenderRows((rows) => [...rows.map((entry) => ({ ...entry, auto: false })), { key: uid(), tenderId: unused.id, amount: '', tendered: '', reference: '' }]);
                    }}>+ Split with another method</button>}
                </fieldset>

                {customerId && funds && <fieldset className="space-y-2 rounded-lg border border-slate-700 p-3 text-sm">
                    <legend className="px-1 font-semibold text-slate-200">Customer account</legend>
                    <p className="text-xs text-slate-300">Credit {funds.credit.on_hold ? 'on hold' : funds.credit.eligible ? `available ${money(funds.credit.available_minor)} of ${money(funds.credit.limit_minor)}` : 'not enabled'} · balance {money(funds.credit.balance_minor)}</p>
                    {funds.credit.eligible && !funds.credit.on_hold && <label className="block text-xs text-slate-300">Charge to account
                        <input inputMode="decimal" value={creditAmount} onChange={(event) => setCreditAmount(event.target.value)} className={inputDark} placeholder="0.00"/>
                    </label>}
                    {creditMinor > 0 && !permissions.allow_credit && <label className="block text-xs text-slate-300">Credit approval number (required)
                        <input inputMode="numeric" value={creditApprovalId} onChange={(event) => setCreditApprovalId(event.target.value.replace(/\D/g, ''))} className={inputDark}/>
                    </label>}
                    {funds.advances.map((advance) => {
                        const use = advanceUses.find((entry) => entry.id === advance.id);
                        return <label key={advance.id} className="block text-xs text-slate-300">Advance {advance.number} (available {money(advance.available_minor)})
                            <input inputMode="decimal" value={use?.amount ?? ''} onChange={(event) => setAdvanceUses((current) => [...current.filter((entry) => entry.id !== advance.id), { id: advance.id, number: advance.number, available: advance.available_minor, amount: event.target.value }])} className={inputDark} placeholder="0.00"/>
                        </label>;
                    })}
                    {funds.credit_notes.filter((credit) => !creditUses.some((use) => use.id === credit.id)).map((credit) => <button key={credit.id} type="button" className="mr-2 rounded border border-slate-600 px-2 py-1 text-xs hover:bg-slate-800" onClick={() => setCreditUses((current) => [...current, { id: credit.id, number: credit.number, available: credit.available_minor, amount: '' }])}>Use credit note {credit.number} ({money(credit.available_minor)})</button>)}
                </fieldset>}

                <div className="space-y-2 text-sm">
                    <form onSubmit={lookupCredit} className="flex items-end gap-2">
                        <label className="flex-1 text-xs text-slate-300">Credit note number<input value={creditLookup} onChange={(event) => setCreditLookup(event.target.value)} className={inputDark} placeholder="CN-…"/></label>
                        <button className="min-h-10 rounded-lg border border-slate-600 px-3 text-xs hover:bg-slate-800">Find</button>
                    </form>
                    {creditUses.map((use) => <div key={use.id} className="flex items-end gap-2">
                        <label className="flex-1 text-xs text-slate-300">Apply {use.number} (available {money(use.available)})
                            <input inputMode="decimal" value={use.amount} onChange={(event) => setCreditUses((current) => current.map((entry) => entry.id === use.id ? { ...entry, amount: event.target.value } : entry))} className={inputDark} placeholder="0.00"/>
                        </label>
                        <button type="button" className="min-h-10 rounded-lg border border-slate-600 px-2 text-xs" onClick={() => setCreditUses((current) => current.filter((entry) => entry.id !== use.id))}>Remove</button>
                    </div>)}
                </div>

                <dl className="space-y-1 rounded-lg bg-slate-900 p-3 text-sm tabular-nums">
                    <div className="flex justify-between"><dt className="text-slate-400">Applied</dt><dd>{money(appliedMinor)}</dd></div>
                    <div className="flex justify-between font-semibold"><dt>{remaining >= 0 ? 'Remaining due' : 'Over-applied'}</dt><dd className={remaining === 0 ? 'text-emerald-300' : 'text-amber-300'}>{remaining === 0 ? '✓ ' : '! '}{money(Math.abs(remaining))}</dd></div>
                    <div className="flex justify-between text-lg font-bold"><dt>Change (cash only)</dt><dd>{money(change)}</dd></div>
                </dl>
                {[...tenderProblems, ...(duplicateTender ? ['Each payment method can be used once per sale.'] : []), ...(creditNeedsApproval ? ['A credit sale needs your credit permission or an approval number.'] : [])].map((problem) => <p key={problem} className="text-sm text-amber-300">! {problem}</p>)}

                <button type="button" disabled={!canComplete} onClick={complete} className="min-h-12 w-full rounded-xl bg-blue-500 px-4 text-lg font-bold text-white hover:bg-blue-400 focus:outline-none focus:ring-4 focus:ring-blue-300 disabled:cursor-not-allowed disabled:opacity-40">{busy ? 'Processing…' : 'Complete sale (F8)'}</button>
                <button type="button" disabled={busy || !lines.length} onClick={hold} className="min-h-11 w-full rounded-xl border border-slate-600 px-4 font-semibold text-slate-200 hover:bg-slate-900 focus:outline-none focus:ring-2 focus:ring-blue-400 disabled:cursor-not-allowed disabled:opacity-40">Hold cart (F9)</button>
                {lookingUp > 0 && <p role="status">Looking up {lookingUp} item(s)...</p>}
                {drawerError && <p role="alert">Sale recorded. Check the drawer manually and review Connected devices. Do not repeat the sale.</p>}
                {message && <p role="status" aria-live="polite" className={`rounded-lg border p-3 text-sm ${messageTone === 'error' ? 'border-red-700 bg-red-950/60 text-red-100' : 'border-emerald-700 bg-emerald-950/50 text-emerald-100'}`}>{messageTone === 'error' ? '✕ ' : '✓ '}{message}</p>}
                {lastSale && <div className="rounded-lg border border-slate-700 p-3 text-sm">
                    <p className="font-semibold">Last sale {lastSale.invoice_number} · {money(lastSale.total_minor)}</p>
                    {lastSale.outstanding_minor > 0 && <p className="text-xs text-slate-300">On account: {money(lastSale.outstanding_minor)}</p>}
                    <div className="mt-2 flex gap-2">
                        <button type="button" className="rounded-lg border border-slate-600 px-3 py-2 text-xs hover:bg-slate-800 focus:outline-none focus:ring-2 focus:ring-blue-400" onClick={() => printReceipt(lastSale)}>Print receipt</button>
                        <a className="rounded-lg border border-slate-600 px-3 py-2 text-xs hover:bg-slate-800" href={`${routes.receipts}/${lastSale.invoice_id}`} target="_blank" rel="noopener">{permissions.can_reprint ? 'View or reprint' : 'View receipt'}</a>
                    </div>
                </div>}
                <p className="text-xs text-slate-500">Keys: F2 scan · F4 customer · F8 or Ctrl+Enter complete · F9 hold</p>
            </div>
        </aside>
    </div>;
}

function DiscountEditor({ label, discount, onChange, money }: { label: string; discount: Discount; onChange: (discount: Discount) => void; money: (minor: number) => string }) {
    const amount = discount?.method === 'amount' ? toMinor(discount.value) : null;
    return <div className="space-y-2 rounded-lg border border-[var(--app-border)] p-3 text-sm">
        <label className="flex items-center gap-2 font-semibold"><input type="checkbox" checked={Boolean(discount)} onChange={(event) => onChange(event.target.checked ? { method: 'percentage', value: '' } : null)}/>{label}</label>
        {discount && <div className="flex gap-2">
            <label className="app-label flex-1">Type
                <select className="app-input" value={discount.method} onChange={(event) => onChange({ method: event.target.value as 'percentage' | 'amount', value: '' })}>
                    <option value="percentage">Percentage</option><option value="amount">Fixed amount</option>
                </select>
            </label>
            <label className="app-label flex-1">{discount.method === 'percentage' ? 'Percent' : 'Amount'}
                <input className="app-input" inputMode="decimal" value={discount.value} onChange={(event) => onChange({ ...discount, value: event.target.value })}/>
                {amount !== null && amount > 0 && <span className="app-help">{money(amount)}</span>}
            </label>
        </div>}
    </div>;
}
