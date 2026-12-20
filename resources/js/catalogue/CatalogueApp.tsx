import axios from 'axios';
import { FormEvent, useEffect, useMemo, useState } from 'react';
import { createItem, errorMessage, searchItems, setItemStatus } from './api';
import type { CatalogueBootstrap, CatalogueItem, ItemType, TrackingMode } from './types';

interface AxisDraft { name: string; values: string; }
interface VariantDraft { key: string; attributes: Record<string, string>; sku: string; barcode: string; }

const inputClass = 'app-input';
const buttonClass = 'app-button-primary';

function combinations(axes: AxisDraft[]): VariantDraft[] {
    const valid = axes
        .map((axis) => ({ name: axis.name.trim(), values: axis.values.split(',').map((value) => value.trim()).filter(Boolean) }))
        .filter((axis) => axis.name && axis.values.length);
    if (!valid.length) return [{ key: 'default', attributes: {}, sku: '', barcode: '' }];
    return valid.reduce<VariantDraft[]>((rows, axis) => rows.flatMap((row) => axis.values.map((value) => {
        const attributes = { ...row.attributes, [axis.name]: value };
        return { key: Object.entries(attributes).map(([name, selected]) => `${name}=${selected}`).join('|'), attributes, sku: '', barcode: '' };
    })), [{ key: '', attributes: {}, sku: '', barcode: '' }]);
}

export function CatalogueApp({ bootstrap }: { bootstrap: CatalogueBootstrap }) {
    const [items, setItems] = useState<CatalogueItem[]>([]);
    const [query, setQuery] = useState('');
    const [status, setStatus] = useState('active');
    const [loading, setLoading] = useState(true);
    const [notice, setNotice] = useState('');
    const [error, setError] = useState('');
    const [showEditor, setShowEditor] = useState(false);
    const [selectedItem, setSelectedItem] = useState<CatalogueItem | null>(null);

    const load = async () => {
        setLoading(true);
        setError('');
        try {
            const result = await searchItems({ query, status, per_page: 100 });
            setItems(result.data);
            setSelectedItem((current) => current ? result.data.find((item) => item.id === current.id) ?? null : null);
        } catch (requestError) {
            setError(errorMessage(requestError));
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => {
        const timeout = window.setTimeout(() => void load(), 300);
        return () => window.clearTimeout(timeout);
    }, [query, status]);

    const changeStatus = async (item: CatalogueItem) => {
        const action = item.active ? 'deactivate' : 'reactivate';
        const reason = window.prompt(`Reason to ${action} ${item.name}:`);
        if (!reason) return;
        try {
            await setItemStatus(item.id, !item.active, reason);
            setNotice(`${item.name} was ${item.active ? 'deactivated' : 'reactivated'}.`);
            await load();
        } catch (requestError) {
            setError(errorMessage(requestError));
        }
    };

    return <div className="app-page space-y-6">
        <header className="app-page-header">
            <div>
                <p className="app-eyebrow">Stock &amp; supply</p>
                <h1 className="app-page-title">Item catalogue</h1>
                <p className="app-page-description">Manage sellable identity, variants, barcodes, prices and stock tracking rules.</p>
            </div>
            <div className="flex flex-wrap gap-2">
                {bootstrap.permissions.printStickers && <a className="app-button-secondary" href="/catalogue/stickers">Print stickers</a>}
                {bootstrap.permissions.create && <button className={buttonClass} onClick={() => setShowEditor((shown) => !shown)}>
                    {showEditor ? 'Close editor' : 'New item'}
                </button>}
            </div>
        </header>

        <main className="space-y-6">
            {(notice || error) && <p role={error ? 'alert' : 'status'} className={`rounded-md border px-4 py-3 ${error ? 'border-red-300 bg-red-50 text-red-900' : 'border-green-300 bg-green-50 text-green-900'}`}>
                {error || notice}
            </p>}
            {showEditor && <ItemEditor bootstrap={bootstrap} onCreated={(item) => {
                setNotice(`${item.name} was created with ${item.variants.length} sellable variant(s).`);
                setShowEditor(false);
                void load();
            }} onError={setError} />}
            {selectedItem && <ItemManager item={selectedItem} canUpdate={bootstrap.permissions.update} onClose={() => setSelectedItem(null)} onChanged={() => void load()} onError={setError} />}

            <section className="rounded-xl border border-stone-200 bg-white p-5">
                <div className="grid gap-4 sm:grid-cols-[1fr_13rem]">
                    <label className="font-semibold">Search name, SKU, category, or barcode
                        <input className={inputClass} value={query} onChange={(event) => setQuery(event.target.value)} placeholder="Search catalogue" />
                    </label>
                    <label className="font-semibold">Status
                        <select className={inputClass} value={status} onChange={(event) => setStatus(event.target.value)}>
                            <option value="active">Active</option><option value="inactive">Inactive</option><option value="all">All</option>
                        </select>
                    </label>
                </div>
            </section>

            <section className="overflow-hidden rounded-xl border border-stone-200 bg-white">
                {loading ? <p className="p-6" role="status">Loading items…</p> : items.length === 0 ? <p className="p-6">No matching catalogue items.</p> :
                    <div className="overflow-x-auto"><table className="w-full text-left">
                        <thead className="bg-stone-100 text-sm uppercase"><tr><th className="p-3">Item</th><th className="p-3">Sellable identity</th><th className="p-3">Price</th><th className="p-3">Available</th><th className="p-3">Status</th><th className="p-3">Actions</th></tr></thead>
                        <tbody>{items.flatMap((item) => item.variants.map((variant, index) => <tr className="border-t border-stone-200 align-top" key={variant.id}>
                            <td className="p-3">{index === 0 && <><strong>{item.name}</strong>{(item.brand || item.model) && <div className="text-sm">{[item.brand?.name, item.model].filter(Boolean).join(' · ')}</div>}<div className="text-sm text-stone-600">{item.category.path} · {item.type}</div></>}</td>
                            <td className="p-3"><strong>{variant.sku}</strong><div className="text-sm text-stone-600">{Object.values(variant.attributes).join(' / ') || 'Default'}</div><div className="text-xs text-stone-500">{variant.identifiers.filter((identifier) => identifier.active).map((identifier) => identifier.value).join(', ')}</div></td>
                            <td className="p-3">{variant.sales_price_minor} <span className="text-xs">{bootstrap.currency} minor</span>{bootstrap.permissions.viewPurchasePrices && <div className="text-xs text-stone-500">Cost {variant.purchase_price_minor ?? '—'}</div>}</td>
                            <td className="p-3">{variant.available_quantity ?? 'Not tracked'}</td>
                            <td className="p-3">{item.active && variant.active ? 'Active' : 'Inactive'}{bootstrap.permissions.printStickers && item.active && variant.active && <div><a className="text-sm text-blue-700 underline dark:text-blue-300" href={`/catalogue/stickers?variant=${variant.id}`}>Print sticker</a></div>}</td>
                            <td className="p-3">{index === 0 && <div className="flex flex-col items-start gap-2">{bootstrap.permissions.update && <button className="font-semibold text-blue-700 underline dark:text-blue-300" onClick={() => setSelectedItem(item)}>Manage</button>}{bootstrap.permissions.deactivate && <button className="font-semibold text-blue-700 underline dark:text-blue-300" onClick={() => void changeStatus(item)}>{item.active ? 'Deactivate' : 'Reactivate'}</button>}</div>}</td>
                        </tr>))}</tbody>
                    </table></div>}
            </section>

            {bootstrap.permissions.manageCategories && <CategoryCreator categories={bootstrap.categories} onSaved={() => window.location.reload()} onError={setError} />}
            {bootstrap.permissions.manageReferenceData && <ReferenceDataCreator onSaved={() => window.location.reload()} onError={setError} />}
            {bootstrap.permissions.manageSettings && <ImageSettings onError={setError} onSaved={setNotice} />}
        </main>
    </div>;
}

function ItemManager({ item, canUpdate, onClose, onChanged, onError }: { item: CatalogueItem; canUpdate: boolean; onClose: () => void; onChanged: () => void; onError: (message: string) => void }) {
    const [identifierValues, setIdentifierValues] = useState<Record<number, string>>({});
    const [identifierTypes, setIdentifierTypes] = useState<Record<number, string>>({});
    const [uploading, setUploading] = useState<number | null>(null);
    const [model, setModel] = useState(item.model ?? '');
    const [savingModel, setSavingModel] = useState(false);
    const saveModel = async (event: FormEvent) => {
        event.preventDefault(); setSavingModel(true);
        try { await axios.patch(`/catalogue/items/${item.id}/model`, { model: model.trim() || null }); onChanged(); } catch (requestError) { onError(errorMessage(requestError)); } finally { setSavingModel(false); }
    };
    const addIdentifier = async (event: FormEvent, variantId: number) => {
        event.preventDefault();
        try {
            await axios.post(`/catalogue/variants/${variantId}/identifiers`, { type: identifierTypes[variantId] ?? 'barcode', value: identifierValues[variantId] ?? '', active: true });
            setIdentifierValues((current) => ({ ...current, [variantId]: '' })); onChanged();
        } catch (requestError) { onError(errorMessage(requestError)); }
    };
    const uploadImage = async (event: FormEvent<HTMLFormElement>, variantId: number) => {
        event.preventDefault(); setUploading(variantId);
        try {
            const form = new FormData(event.currentTarget);
            await axios.post(`/catalogue/variants/${variantId}/images`, form);
            event.currentTarget.reset(); onChanged();
        } catch (requestError) { onError(errorMessage(requestError)); } finally { setUploading(null); }
    };
    const removeImage = async (imageId: number) => {
        try { await axios.delete(`/catalogue/images/${imageId}`); onChanged(); } catch (requestError) { onError(errorMessage(requestError)); }
    };
    return <section className="space-y-5 rounded-xl border border-blue-200 bg-white p-6 dark:border-blue-900 dark:bg-slate-900">
        <div className="flex items-start justify-between gap-4"><div><h2 className="text-2xl font-bold">Manage {item.name}</h2><p className="text-stone-600">Identifiers and private product images belong to a sellable SKU.</p></div><button className="underline" onClick={onClose}>Close</button></div>
        <div className="flex flex-wrap items-end gap-3">
            {canUpdate ? <form className="flex flex-wrap items-end gap-2" onSubmit={(event) => void saveModel(event)}>
                <label>Model (printed on stickers)<input className={inputClass} maxLength={120} value={model} onChange={(event) => setModel(event.target.value)} placeholder="e.g. MX Master 3S" /></label>
                <button className={buttonClass} disabled={savingModel}>Save model</button>
            </form> : <p className="text-sm">Model: {item.model ?? '—'}</p>}
            <a className="app-button-secondary" href={`/catalogue/stickers?${item.variants.filter((variant) => variant.active).map((variant, index) => `lines[${index}][variant_id]=${variant.id}&lines[${index}][quantity]=1`).join('&')}`}>Print stickers</a>
        </div>
        {item.variants.map((variant) => <article className="rounded-lg border border-stone-200 p-4" key={variant.id}>
            <h3 className="text-lg font-bold">{variant.sku} <span className="text-sm font-normal text-stone-600">{Object.values(variant.attributes).join(' / ')}</span></h3>
            <div className="mt-4 grid gap-5 lg:grid-cols-2">
                <div><h4 className="font-semibold">Identifiers</h4><ul className="mt-2 space-y-1 text-sm">{variant.identifiers.length ? variant.identifiers.map((identifier) => <li key={identifier.id}>{identifier.type}: {identifier.value} {identifier.active ? '' : '(inactive)'}</li>) : <li>No identifiers</li>}</ul>
                    {canUpdate && <form className="mt-3 grid grid-cols-[9rem_1fr_auto] gap-2" onSubmit={(event) => void addIdentifier(event, variant.id)}><select aria-label={`Identifier type for ${variant.sku}`} className={inputClass} value={identifierTypes[variant.id] ?? 'barcode'} onChange={(event) => setIdentifierTypes((current) => ({ ...current, [variant.id]: event.target.value }))}><option value="barcode">Barcode</option><option value="supplier">Supplier</option><option value="internal">Internal</option></select><input aria-label={`New identifier for ${variant.sku}`} className={inputClass} required value={identifierValues[variant.id] ?? ''} onChange={(event) => setIdentifierValues((current) => ({ ...current, [variant.id]: event.target.value }))} /><button className={`${buttonClass} self-end`}>Add</button></form>}
                </div>
                <div><h4 className="font-semibold">Images</h4><div className="mt-2 flex flex-wrap gap-3">{variant.images.map((image) => <figure key={image.id} className="w-28"><img className="aspect-square w-28 rounded border object-cover" src={image.url} alt={image.alt_text ?? item.name} />{canUpdate && <button className="mt-1 text-sm text-red-800 underline" onClick={() => void removeImage(image.id)}>Remove</button>}</figure>)}{!variant.images.length && <p className="text-sm">No images</p>}</div>
                    {canUpdate && <form className="mt-3 flex flex-wrap items-end gap-2" onSubmit={(event) => void uploadImage(event, variant.id)}><label>Image<input className={inputClass} name="image" type="file" accept="image/jpeg,image/png,image/webp" required /></label><label>Alt text<input className={inputClass} name="alt_text" /></label><button className={buttonClass} disabled={uploading === variant.id}>{uploading === variant.id ? 'Uploading…' : 'Upload'}</button></form>}
                </div>
            </div>
        </article>)}
    </section>;
}

function ItemEditor({ bootstrap, onCreated, onError }: { bootstrap: CatalogueBootstrap; onCreated: (item: CatalogueItem) => void; onError: (message: string) => void }) {
    const [type, setType] = useState<ItemType>('goods');
    const [name, setName] = useState('');
    const [model, setModel] = useState('');
    const [description, setDescription] = useState('');
    const [categoryId, setCategoryId] = useState(String(bootstrap.categories.find((entry) => entry.active)?.id ?? ''));
    const [brandId, setBrandId] = useState('');
    const [unitId, setUnitId] = useState(String(bootstrap.units.find((entry) => entry.active)?.id ?? ''));
    const [salesPrice, setSalesPrice] = useState('0');
    const [purchasePrice, setPurchasePrice] = useState('');
    const [taxCode, setTaxCode] = useState(bootstrap.taxProfiles[0]?.code ?? '');
    const [tracking, setTracking] = useState<TrackingMode>('quantity');
    const [reorder, setReorder] = useState('');
    const [preferredSupplier, setPreferredSupplier] = useState('');
    const [returnable, setReturnable] = useState(true);
    const [warranty, setWarranty] = useState('');
    const [axes, setAxes] = useState<AxisDraft[]>([]);
    const generated = useMemo(() => combinations(axes), [axes]);
    const [variantInputs, setVariantInputs] = useState<Record<string, { sku: string; barcode: string }>>({});
    const [saving, setSaving] = useState(false);

    const setVariant = (key: string, field: 'sku' | 'barcode', value: string) => setVariantInputs((current) => ({ ...current, [key]: { sku: current[key]?.sku ?? '', barcode: current[key]?.barcode ?? '', [field]: value } }));
    const submit = async (event: FormEvent) => {
        event.preventDefault(); setSaving(true); onError('');
        try {
            const mode = type === 'service' ? 'untracked' : tracking;
            const defaults = {
                sales_price_minor: Number(salesPrice), purchase_price_minor: purchasePrice ? Number(purchasePrice) : null,
                tax_code: taxCode || null, tracking_mode: mode, reorder_level: reorder || null,
                preferred_supplier_id: preferredSupplier ? Number(preferredSupplier) : null, returnable, warranty_duration_days: warranty ? Number(warranty) : null,
            };
            const payload = {
                type, name, model: model.trim() || null, description: description || null, category_id: Number(categoryId), brand_id: brandId ? Number(brandId) : null,
                unit_id: Number(unitId), defaults,
                attributes: axes.filter((axis) => axis.name.trim() && axis.values.trim()).map((axis) => ({ name: axis.name.trim(), values: axis.values.split(',').map((value) => value.trim()).filter(Boolean) })),
                variants: generated.map((variant) => ({ ...defaults, sku: variantInputs[variant.key]?.sku ?? '', attributes: variant.attributes, identifiers: variantInputs[variant.key]?.barcode ? [{ type: 'barcode', value: variantInputs[variant.key].barcode, active: true }] : [], active: true })),
                active: true,
            };
            onCreated(await createItem(payload));
        } catch (requestError) { onError(errorMessage(requestError)); } finally { setSaving(false); }
    };

    return <form onSubmit={(event) => void submit(event)} className="space-y-6 rounded-xl border border-blue-200 bg-white p-6 dark:border-blue-900 dark:bg-slate-900">
        <div><h2 className="text-2xl font-bold">Create item or service</h2><p className="text-stone-600">The parent describes the product. Every stock or sale identity is a variant with its own SKU.</p></div>
        <div className="grid gap-4 md:grid-cols-3">
            <label>Type<select className={inputClass} value={type} onChange={(event) => { const next = event.target.value as ItemType; setType(next); if (next === 'service') setTracking('untracked'); }}><option value="goods">Goods</option><option value="service">Service</option></select></label>
            <label className="md:col-span-2">Name<input className={inputClass} required maxLength={160} value={name} onChange={(event) => setName(event.target.value)} /></label>
            <label>Model<input className={inputClass} maxLength={120} value={model} onChange={(event) => setModel(event.target.value)} placeholder="e.g. MX Master 3S" /></label>
            <label className="md:col-span-2">Description<textarea className={inputClass} value={description} onChange={(event) => setDescription(event.target.value)} /></label>
            <label>Category<select className={inputClass} required value={categoryId} onChange={(event) => setCategoryId(event.target.value)}><option value="">Choose</option>{bootstrap.categories.filter((entry) => entry.active).map((entry) => <option key={entry.id} value={entry.id}>{entry.name}</option>)}</select></label>
            <label>Brand<select className={inputClass} value={brandId} onChange={(event) => setBrandId(event.target.value)}><option value="">No brand</option>{bootstrap.brands.filter((entry) => entry.active).map((entry) => <option key={entry.id} value={entry.id}>{entry.name}</option>)}</select></label>
            <label>Unit<select className={inputClass} required value={unitId} onChange={(event) => setUnitId(event.target.value)}><option value="">Choose</option>{bootstrap.units.filter((entry) => entry.active).map((entry) => <option key={entry.id} value={entry.id}>{entry.code} — {entry.name}</option>)}</select></label>
            <label>Sales price ({bootstrap.currency} minor)<input className={inputClass} type="number" min="0" required value={salesPrice} onChange={(event) => setSalesPrice(event.target.value)} /></label>
            <label>Purchase default ({bootstrap.currency} minor)<input className={inputClass} type="number" min="0" value={purchasePrice} onChange={(event) => setPurchasePrice(event.target.value)} /></label>
            <label>Tax default<select className={inputClass} value={taxCode} onChange={(event) => setTaxCode(event.target.value)}><option value="">None</option>{bootstrap.taxProfiles.map((entry) => <option key={entry.id} value={entry.code}>{entry.name}</option>)}</select></label>
            <label>Tracking<select className={inputClass} disabled={type === 'service'} value={type === 'service' ? 'untracked' : tracking} onChange={(event) => setTracking(event.target.value as TrackingMode)}><option value="untracked">Untracked</option><option value="quantity">Quantity</option><option value="serialized">Serialized</option></select></label>
            <label>Reorder level<input className={inputClass} type="number" min="0" step="0.000001" value={reorder} onChange={(event) => setReorder(event.target.value)} /></label>
            <label>Preferred supplier<select className={inputClass} value={preferredSupplier} onChange={(event) => setPreferredSupplier(event.target.value)}><option value="">None</option>{bootstrap.suppliers.filter((entry) => entry.active).map((entry) => <option key={entry.id} value={entry.id}>{entry.code} — {entry.name}</option>)}</select></label>
            <label>Warranty days<input className={inputClass} type="number" min="1" value={warranty} onChange={(event) => setWarranty(event.target.value)} /></label>
            <label className="flex items-center gap-2 self-end pb-2"><input type="checkbox" checked={returnable} onChange={(event) => setReturnable(event.target.checked)} /> Returnable</label>
        </div>

        <fieldset className="space-y-3 border-t border-stone-200 pt-5"><legend className="text-lg font-bold">Variant attributes</legend><p className="text-sm text-stone-600">Leave empty for one default SKU, or add axes such as Color and Size. Separate values with commas.</p>
            {axes.map((axis, index) => <div className="grid gap-3 sm:grid-cols-[1fr_2fr_auto]" key={index}><input aria-label={`Attribute ${index + 1} name`} className={inputClass} placeholder="Attribute name" value={axis.name} onChange={(event) => setAxes((current) => current.map((entry, position) => position === index ? { ...entry, name: event.target.value } : entry))} /><input aria-label={`Attribute ${index + 1} values`} className={inputClass} placeholder="Small, Medium, Large" value={axis.values} onChange={(event) => setAxes((current) => current.map((entry, position) => position === index ? { ...entry, values: event.target.value } : entry))} /><button type="button" className="self-end px-3 py-2 text-red-800 underline" onClick={() => setAxes((current) => current.filter((_, position) => position !== index))}>Remove</button></div>)}
            {axes.length < 3 && <button type="button" className="font-semibold text-blue-700 underline dark:text-blue-300" onClick={() => setAxes((current) => [...current, { name: '', values: '' }])}>Add attribute</button>}
        </fieldset>

        <fieldset className="space-y-3 border-t border-stone-200 pt-5"><legend className="text-lg font-bold">Sellable variants ({generated.length})</legend>
            {generated.map((variant) => <div className="grid gap-3 rounded-md bg-stone-50 p-3 sm:grid-cols-[1fr_1fr_1fr]" key={variant.key}><div className="self-center font-semibold">{Object.values(variant.attributes).join(' / ') || 'Default item'}</div><label>SKU<input className={inputClass} required pattern="[A-Za-z0-9._-]+" value={variantInputs[variant.key]?.sku ?? ''} onChange={(event) => setVariant(variant.key, 'sku', event.target.value.toUpperCase())} /></label><label>Barcode (optional)<input className={inputClass} value={variantInputs[variant.key]?.barcode ?? ''} onChange={(event) => setVariant(variant.key, 'barcode', event.target.value)} /></label></div>)}
        </fieldset>
        <button className={buttonClass} disabled={saving}>{saving ? 'Saving…' : 'Create catalogue item'}</button>
    </form>;
}

function CategoryCreator({ categories, onSaved, onError }: { categories: CatalogueBootstrap['categories']; onSaved: () => void; onError: (message: string) => void }) {
    const [name, setName] = useState(''); const [parent, setParent] = useState(''); const [saving, setSaving] = useState(false);
    const submit = async (event: FormEvent) => { event.preventDefault(); setSaving(true); try { await axios.post('/catalogue/categories', { name, description: null, parent_id: parent ? Number(parent) : null, active: true }); onSaved(); } catch (requestError) { onError(errorMessage(requestError)); } finally { setSaving(false); } };
    return <form onSubmit={(event) => void submit(event)} className="rounded-xl border border-stone-200 bg-white p-5"><h2 className="text-xl font-bold">Add category</h2><div className="mt-3 grid gap-3 sm:grid-cols-[1fr_1fr_auto]"><label>Name<input className={inputClass} value={name} onChange={(event) => setName(event.target.value)} required /></label><label>Parent<select className={inputClass} value={parent} onChange={(event) => setParent(event.target.value)}><option value="">Root category</option>{categories.filter((entry) => entry.active).map((entry) => <option key={entry.id} value={entry.id}>{entry.name}</option>)}</select></label><button className={`${buttonClass} self-end`} disabled={saving}>Add category</button></div></form>;
}

function ReferenceDataCreator({ onSaved, onError }: { onSaved: () => void; onError: (message: string) => void }) {
    const [brand, setBrand] = useState(''); const [unitCode, setUnitCode] = useState(''); const [unitName, setUnitName] = useState(''); const [supplierCode, setSupplierCode] = useState(''); const [supplierName, setSupplierName] = useState('');
    const saveBrand = async (event: FormEvent) => { event.preventDefault(); try { await axios.post('/catalogue/brands', { name: brand, active: true }); onSaved(); } catch (requestError) { onError(errorMessage(requestError)); } };
    const saveUnit = async (event: FormEvent) => { event.preventDefault(); try { await axios.post('/catalogue/units', { code: unitCode, name: unitName, allows_fractional: false, active: true }); onSaved(); } catch (requestError) { onError(errorMessage(requestError)); } };
    const saveSupplier = async (event: FormEvent) => { event.preventDefault(); try { await axios.post('/catalogue/suppliers', { code: supplierCode, name: supplierName, active: true }); onSaved(); } catch (requestError) { onError(errorMessage(requestError)); } };
    return <section className="grid gap-5 md:grid-cols-2"><form onSubmit={(event) => void saveBrand(event)} className="rounded-xl border border-stone-200 bg-white p-5"><h2 className="text-xl font-bold">Add brand</h2><div className="mt-3 flex items-end gap-3"><label className="grow">Name<input className={inputClass} required value={brand} onChange={(event) => setBrand(event.target.value)} /></label><button className={buttonClass}>Add</button></div></form><form onSubmit={(event) => void saveUnit(event)} className="rounded-xl border border-stone-200 bg-white p-5"><h2 className="text-xl font-bold">Add unit</h2><div className="mt-3 grid grid-cols-[7rem_1fr_auto] items-end gap-3"><label>Code<input className={inputClass} required value={unitCode} onChange={(event) => setUnitCode(event.target.value.toUpperCase())} /></label><label>Name<input className={inputClass} required value={unitName} onChange={(event) => setUnitName(event.target.value)} /></label><button className={buttonClass}>Add</button></div></form><form onSubmit={(event) => void saveSupplier(event)} className="rounded-xl border border-stone-200 bg-white p-5 md:col-span-2"><h2 className="text-xl font-bold">Add supplier reference</h2><div className="mt-3 grid max-w-2xl grid-cols-[9rem_1fr_auto] items-end gap-3"><label>Code<input className={inputClass} required value={supplierCode} onChange={(event) => setSupplierCode(event.target.value.toUpperCase())} /></label><label>Name<input className={inputClass} required value={supplierName} onChange={(event) => setSupplierName(event.target.value)} /></label><button className={buttonClass}>Add</button></div></form></section>;
}

function ImageSettings({ onError, onSaved }: { onError: (message: string) => void; onSaved: (message: string) => void }) {
    const [maximum, setMaximum] = useState('8'); const [megabytes, setMegabytes] = useState('5'); const [saving, setSaving] = useState(false);
    const save = async (event: FormEvent) => { event.preventDefault(); setSaving(true); try { await axios.patch('/catalogue/settings', { max_images_per_variant: Number(maximum), max_image_bytes: Number(megabytes) * 1024 * 1024, accepted_image_mime_types: ['image/jpeg', 'image/png', 'image/webp'] }); onSaved('Catalogue image settings saved.'); } catch (requestError) { onError(errorMessage(requestError)); } finally { setSaving(false); } };
    return <form onSubmit={(event) => void save(event)} className="rounded-xl border border-stone-200 bg-white p-5"><h2 className="text-xl font-bold">Product image policy</h2><div className="mt-3 grid max-w-2xl gap-3 sm:grid-cols-[1fr_1fr_auto]"><label>Images per SKU<input className={inputClass} type="number" min="1" max="50" value={maximum} onChange={(event) => setMaximum(event.target.value)} /></label><label>Maximum size (MB)<input className={inputClass} type="number" min="1" max="50" value={megabytes} onChange={(event) => setMegabytes(event.target.value)} /></label><button className={`${buttonClass} self-end`} disabled={saving}>Save policy</button></div><p className="mt-2 text-sm text-stone-600">Accepted formats: JPEG, PNG, and WebP.</p></form>;
}
