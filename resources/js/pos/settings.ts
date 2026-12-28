import { drawerKey, identity, printer, pulse, readScan, scanKey, serial } from './devices';

if (document.getElementById('pos-devices')) {
    const element = (id: string) => document.getElementById(id)!;
    const baud = document.querySelector<HTMLSelectElement>('#baud');
    const pin = element('kick-pin') as HTMLSelectElement;
    const trigger = element('kick-trigger') as HTMLSelectElement;
    const result = element('drawer-result');
    const status = element('drawer-status');
    function showInput() {
        const last = localStorage.getItem(scanKey);
        element('scan-status').textContent = 'Keyboard connection cannot be detected. ' +
            (last ? 'Last input (includes typing) ' + new Date(last).toLocaleString() : 'No input recorded.');
    }
    element('test-scan').onsubmit = event => {
        event.preventDefault();
        const field = element('sample-code') as HTMLInputElement;
        element('scan-result').textContent = 'Received ' + readScan(field.value);
        field.value = '';
        showInput();
    };
    async function refresh() {
        showInput();
        status.textContent = 'Auto-open disabled';
        const config = localStorage.getItem(drawerKey);
        if (!config) return;
        try {
            const saved = JSON.parse(config);
            if (baud) {
                baud.value = String(saved.baud);
                pin.value = String(saved.pin ?? 2);
                trigger.value = saved.trigger ?? 'cash';
            }
            await printer(saved.id);
            const mode = saved.trigger === 'all' ? 'Every tendered sale' : 'Cash payments';
            status.textContent = `Printer connected - USB ${saved.id} - ${saved.baud} baud - Pin ${saved.pin ?? 2} - ${mode}`;
        } catch (error) { status.textContent = 'Auto-open configured - ' + String(error); }
    }
    if (baud) {
        element('pair').onclick = async () => {
            try {
                if (!serial) throw Error('Use desktop Chrome or Edge over HTTPS.');
                const port = await serial.requestPort();
                const id = identity(port);
                await printer(id);
                await port.open({ baudRate: Number(baud.value) });
                await port.close();
                localStorage.setItem(drawerKey, JSON.stringify({
                    id, baud: Number(baud.value), pin: Number(pin.value), trigger: trigger.value,
                }));
                result.textContent = 'Saved. Test the drawer before taking cash.';
                await refresh();
            } catch (error) { result.textContent = String(error); }
        };
        element('disable').onclick = () => {
            localStorage.removeItem(drawerKey);
            result.textContent = '';
            void refresh();
        };
        element('pulse').onclick = async () => {
            const config = localStorage.getItem(drawerKey);
            if (!config) { result.textContent = 'Select a printer first.'; return; }
            if (!confirm('Send a real drawer pulse now?')) return;
            const button = element('pulse') as HTMLButtonElement;
            button.disabled = true;
            try {
                const saved = JSON.parse(config);
                await pulse(await printer(saved.id), saved.baud, saved.pin);
                result.textContent = 'Pulse sent. Check that the drawer opened.';
            } catch (error) { result.textContent = String(error); }
            finally { button.disabled = false; }
        };
    }
    serial?.addEventListener('connect', refresh);
    serial?.addEventListener('disconnect', refresh);
    window.addEventListener('storage', refresh);
    void refresh();
}
