
import './bootstrap';
import { createRoot } from 'react-dom/client';
import { CatalogueApp } from './catalogue/CatalogueApp';
import type { CatalogueBootstrap } from './catalogue/types';

const catalogueRoot = document.querySelector<HTMLElement>('#catalogue-app');
if (catalogueRoot) {
    const bootstrap = JSON.parse(catalogueRoot.dataset.bootstrap ?? '{}') as CatalogueBootstrap;
    createRoot(catalogueRoot).render(<CatalogueApp bootstrap={bootstrap} />);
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

if (quantity && item && unitPrice && tender && payment && editPayment && saleTotal && changeDue) {
    const updatePayment = () => {
        const total = quantity.validity.valid && Number.isSafeInteger(unitPrice.valueAsNumber)
            && unitPrice.valueAsNumber >= 1 && unitPrice.valueAsNumber <= 1000000000
            ? quantity.valueAsNumber * unitPrice.valueAsNumber
            : null;
        const canEditPayment = total !== null && tender.selectedOptions[0]?.dataset.tenderType === 'cash';
        if (!canEditPayment) {
            editPayment.checked = false;
        }

        const editing = canEditPayment && editPayment.checked;
        editPayment.disabled = !canEditPayment;
        payment.disabled = total === null;
        payment.readOnly = !editing;
        payment.required = editing;
        payment.min = String(total ?? 1);
        if (!editing) {
            payment.value = total === null ? '' : String(total);
        }
        saleTotal.value = total === null ? '—' : String(total);
        changeDue.value = total !== null && payment.validity.valid
            ? String(payment.valueAsNumber - total)
            : '—';
    };

    const loadPrice = () => {
        const savedPrice = item.selectedOptions[0]?.dataset.unitPrice ?? '';
        const editing = overridePrice?.checked === true;
        unitPrice.readOnly = !editing;
        unitPrice.required = editing;
        unitPrice.disabled = !item.value || (!savedPrice && !editing);
        unitPrice.placeholder = item.value ? 'Selling price needed' : 'Select an item';
        unitPrice.value = savedPrice;
        updatePayment();
    };

    quantity.addEventListener('input', updatePayment);
    unitPrice.addEventListener('input', updatePayment);
    tender.addEventListener('change', updatePayment);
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
    loadPrice();
}
