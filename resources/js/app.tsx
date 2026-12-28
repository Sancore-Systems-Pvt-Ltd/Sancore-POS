import './bootstrap';
import './pos/settings';
import './theme';
import './sidebar';
import axios from 'axios';
import { createRoot } from 'react-dom/client';
import { CatalogueApp } from './catalogue/CatalogueApp';
import type { CatalogueBootstrap } from './catalogue/types';
import { PosApp } from './pos/PosApp';

// Irreversible business actions ask for confirmation before the form is submitted (RS 11.2).
document.addEventListener('submit', (event) => {
    const form = event.target as HTMLFormElement;
    const message = form.dataset.confirm;
    if (message && !window.confirm(message)) {
        event.preventDefault();
        event.stopImmediatePropagation();
    }
}, true);

const catalogueRoot =document.querySelector<HTMLElement>('#catalogue-app');
if (catalogueRoot) {
    const bootstrap = JSON.parse(catalogueRoot.dataset.bootstrap ?? '{}') as CatalogueBootstrap;
    createRoot(catalogueRoot).render(<CatalogueApp bootstrap={bootstrap} />);
}

const posRoot = document.querySelector<HTMLElement>('#pos-app');
if (posRoot) {
    const bootstrap = JSON.parse(posRoot.dataset.bootstrap ?? '{}');
    createRoot(posRoot).render(<PosApp bootstrap={bootstrap} />);
}

const saleForm = document.querySelector<HTMLFormElement>('[data-sample-sale]');
const quantity = saleForm?.querySelector<HTMLInputElement>('[name="quantity"]');
const item = saleForm?.querySelector<HTMLSelectElement>('[name="opening_stock_id"]');
const unitPrice = saleForm?.querySelector<HTMLInputElement>('[name="unit_price_minor"]');
const overridePrice = saleForm?.querySelector<HTMLInputElement>('[name="override_price"]');
const tender = saleForm?.querySelector<HTMLSelectElement>('[name="tender_id"]');
const payment = saleForm?.querySelector<HTMLInputElement>('[name="amount_minor"]');
const editPayment = saleForm?.querySelector<HTMLInputElement>('[data-edit-payment]');
const saleTotal = saleForm?.querySelector<HTMLOutputElement>('[data-sale-total]');
const changeDue = saleForm?.querySelector<HTMLOutputElement>('[data-sale-change]');
const customer = saleForm?.querySelector<HTMLSelectElement>('[name="customer_id"]');
const settlement = saleForm?.querySelector<HTMLSelectElement>('[name="settlement_type"]');
const delivery = saleForm?.querySelector<HTMLSelectElement>('[name="delivery_address_id"]');

if (saleForm && quantity && item && unitPrice && tender && payment && editPayment && saleTotal && changeDue) {
    const previewSubtotal = saleForm.querySelector<HTMLElement>('[data-preview-subtotal]');
    const previewDiscounts = saleForm.querySelector<HTMLElement>('[data-preview-discounts]');
    const previewCharges = saleForm.querySelector<HTMLElement>('[data-preview-charges]');
    const previewTax = saleForm.querySelector<HTMLElement>('[data-preview-tax]');
    const previewRounding = saleForm.querySelector<HTMLElement>('[data-preview-rounding]');
    const previewPayable = saleForm.querySelector<HTMLElement>('[data-preview-payable]');
    let quotedTotal: number | null = null;
    let quoteTimer = 0;

    const updatePayment = () => {
        const total = quotedTotal;
        const isCredit = settlement?.value === 'credit';
        tender.disabled = isCredit;
        tender.required = !isCredit;
        const canEditPayment = !isCredit && total !== null && tender.selectedOptions[0]?.dataset.tenderType === 'cash';
        if (!canEditPayment) editPayment.checked = false;
        const editing = canEditPayment && editPayment.checked;
        editPayment.disabled = !canEditPayment;
        payment.disabled = isCredit || total === null;
        payment.readOnly = !editing;
        payment.required = editing;
        payment.min = String(total ?? 1);
        if (!editing) payment.value = isCredit || total === null ? '' : String(total);
        saleTotal.value = total === null ? '—' : String(total);
        changeDue.value = total !== null && payment.validity.valid
            ? String(payment.valueAsNumber - total)
            : '—';
    };

    const discount = (prefix: 'line' | 'document') => {
        const method = saleForm.querySelector<HTMLSelectElement>(`[data-${prefix}-discount-method]`);
        const amount = saleForm.querySelector<HTMLInputElement>(`[data-${prefix}-discount-amount]`);
        const percentage = saleForm.querySelector<HTMLInputElement>(`[data-${prefix}-discount-percentage]`);
        if (!method?.value) return null;
        if (method.value === 'amount' && amount?.validity.valid && amount.value !== '') {
            return { method: 'amount', amount_minor: amount.valueAsNumber };
        }
        if (method.value === 'percentage' && percentage?.validity.valid && percentage.value !== '') {
            return { method: 'percentage', percentage: percentage.value };
        }
        return null;
    };

    const renderQuote = (quote: Record<string, number>) => {
        if (previewSubtotal) previewSubtotal.textContent = String(quote.subtotal_minor);
        if (previewDiscounts) previewDiscounts.textContent = String(quote.line_discount_minor + quote.document_discount_minor);
        if (previewCharges) previewCharges.textContent = String(quote.charge_minor);
        if (previewTax) previewTax.textContent = String(quote.tax_minor);
        if (previewRounding) previewRounding.textContent = String(quote.rounding_adjustment_minor);
        if (previewPayable) previewPayable.textContent = String(quote.payable_minor);
    };

    const loadQuote = async () => {
        const selected = item.selectedOptions[0];
        const variantId = Number(selected?.dataset.variantId ?? 0);
        if (!variantId || !quantity.validity.valid || quantity.value === '') {
            quotedTotal = null;
            updatePayment();
            return;
        }
        const line: Record<string, unknown> = { item_variant_id: variantId, quantity: quantity.value };
        if (overridePrice?.checked && unitPrice.validity.valid) {
            line.override_unit_price_minor = unitPrice.valueAsNumber;
            line.override_reason = 'Cashier-entered sample-sale override';
        }
        const lineDiscount = discount('line');
        if (lineDiscount) line.line_discount = lineDiscount;
        const exemption = saleForm.querySelector<HTMLSelectElement>('[name="tax_exemption_code"]')?.value;
        if (exemption) line.tax_exemption_code = exemption;
        line.charges = Array.from(saleForm.querySelectorAll<HTMLInputElement>('[name="charges[]"]:checked'))
            .map((field) => field.value);

        try {
            const response = await axios.post('/pricing/quote', {
                customer_id: customer?.value || null,
                lines: [line],
                document_discount: discount('document'),
                document_charges: Array.from(saleForm.querySelectorAll<HTMLInputElement>('[name="document_charges[]"]:checked'))
                    .map((field) => field.value),
            });
            const quote = response.data.data as Record<string, number>;
            quotedTotal = quote.payable_minor;
            renderQuote(quote);
        } catch {
            quotedTotal = null;
            if (previewPayable) previewPayable.textContent = 'Unable to calculate';
        }
        updatePayment();
    };

    const scheduleQuote = () => {
        window.clearTimeout(quoteTimer);
        quoteTimer = window.setTimeout(() => void loadQuote(), 150);
    };

    const loadPrice = () => {
        const savedPrice = item.selectedOptions[0]?.dataset.unitPrice ?? '';
        const editing = overridePrice?.checked === true;
        unitPrice.readOnly = !editing;
        unitPrice.required = editing;
        unitPrice.disabled = !item.value || (!savedPrice && !editing);
        unitPrice.placeholder = item.value ? 'Selling price needed' : 'Select an item';
        unitPrice.value = savedPrice;
        quotedTotal = null;
        scheduleQuote();
    };

    quantity.addEventListener('input', scheduleQuote);
    unitPrice.addEventListener('input', scheduleQuote);
    tender.addEventListener('change', updatePayment);
    settlement?.addEventListener('change', updatePayment);
    customer?.addEventListener('change', () => {
        if (delivery) {
            for (const option of Array.from(delivery.options)) {
                option.hidden = Boolean(option.value) && option.dataset.customerId !== customer.value;
            }
            if (delivery.selectedOptions[0]?.hidden) delivery.value = '';
        }
        scheduleQuote();
    });
    editPayment.addEventListener('change', updatePayment);
    payment.addEventListener('input', updatePayment);
    item.addEventListener('change', () => {
        if (overridePrice) {
            overridePrice.checked = false;
            overridePrice.disabled = !item.value;
        }
        loadPrice();
    });
    if (overridePrice) {
        overridePrice.disabled = !item.value;
        overridePrice.addEventListener('change', loadPrice);
    }
    for (const method of saleForm.querySelectorAll<HTMLSelectElement>('[data-line-discount-method], [data-document-discount-method]')) {
        method.addEventListener('change', () => {
            const prefix = method.hasAttribute('data-line-discount-method') ? 'line' : 'document';
            const amount = saleForm.querySelector<HTMLInputElement>(`[data-${prefix}-discount-amount]`);
            const percentage = saleForm.querySelector<HTMLInputElement>(`[data-${prefix}-discount-percentage]`);
            if (amount) amount.disabled = method.value !== 'amount';
            if (percentage) percentage.disabled = method.value !== 'percentage';
            scheduleQuote();
        });
    }
    for (const control of saleForm.querySelectorAll<HTMLInputElement | HTMLSelectElement>('[data-line-discount-amount], [data-line-discount-percentage], [data-document-discount-amount], [data-document-discount-percentage], [data-pricing-control]')) {
        control.addEventListener('input', scheduleQuote);
        control.addEventListener('change', scheduleQuote);
    }
    loadPrice();
    customer?.dispatchEvent(new Event('change'));
    updatePayment();
}
