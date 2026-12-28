# Counter device rollout

Use a dedicated browser profile per physical counter. Pair on the production HTTPS origin in desktop Chrome or Edge. Do not share one profile across tills. A browser reset or origin change requires pairing again.

## Scanner

1. Set USB HID keyboard mode, matching keyboard layout, Enter suffix and no prefix. Enable Code 128 for store labels.
2. In Settings > Connected devices, scan a known label. Compare every character, including leading zeroes. The timestamp records submitted input, including typing. A keyboard scanner does not expose reliable plug status.
3. In Counter POS press F2. Scan a stocked label twice quickly and verify quantity two. Check a serial number and an unknown label. Only exact matches should add automatically. Check focus again after editing payments or customer details.

## Drawer

1. Connect the steel drawer's RJ11 cable to the printer's drawer kick (DK) socket. Confirm both manuals agree on voltage, cable, output pin and ESC p timing (100 ms on, 500 ms off). Use a printer with a USB virtual COM port and 8N1. A Windows print queue, USB print-only interface or LAN printer alone will not work with this integration. Disable any driver pulse on print or cut.
2. As a user with organization update and POS view access, select the documented kick output (pin 2 or 5), payment trigger and printer baud rate. Select the printer to save. New profiles default to every tendered sale. Existing profiles stay cash-only until changed. Port identification uses USB vendor and product IDs, which can be shared across units. Recheck after swapping hardware. Browser permissions are local to the origin. Restrict workstation access.
3. Test open with an empty drawer and verify movement. A connected port or successful write cannot confirm the cable, latch or physical position. Check again after reboot and cashier sign-in.
4. On a staging till, complete cash and mixed payments. Expect one opening per sale. Card-only sales open only in every-tender mode. Credit-only sales without a tender, failed payments, reprints and replays should produce none. Disconnect the printer and complete a cash test. Confirm the warning and one recorded invoice. Recover manually if the response was lost or the drawer did not open. Never resubmit to open a drawer.
5. Disable auto-open if any check fails. Revoke port access in browser site settings when retiring the device.

## Automated checks

Run node --test tests/pos-devices.test.mjs with Node 22.18+ and php artisan test --filter="PosItemSearchTest|CounterPosAcceptanceTest" with the dedicated test database. Run npm run check before deploying assets. The virtual tests simulate input and serial writes without hardware or browser permission dialogs.
