# ISP Billing — NB Customer Sync (Chrome / Edge Extension)

Read-only browser extension to import customer listings from an already logged-in National Broadband web panel session into **ISP Billing** without bypassing CAPTCHA, storing passwords, collecting CNICs, or transmitting browser cookies.

## Security & Privacy Design
- **Manual Login & CAPTCHA:** You sign in and solve any CAPTCHA yourself inside your normal browser tab.
- **No Sensitive Data Collected:** Headers matching `CNIC`, `NIC`, `Password`, `PIN`, `Secret`, `Token`, `Cookie`, `OTP`, or card numbers are automatically excluded during inspection and extraction, and stripped server-side as well.
- **No Cookies / No Portal Password in Extension:** Uses a revocable per-admin Extension Import Token generated from `External ISP Panel Sync` (`api_tokens` table).
- **Read-Only on NB Panel:** Only reads table DOM cells and follows read-only pagination (`GET` same-origin next links or verified pagination Next buttons). Never submits forms, edits records, or deletes anything.
- **Preserves Billing Data:** Existing `bills`, `payments`, `notes`, `cnic`, and already-set manual customer fields (`name`, `phone`, `address`, `package_id`) are never overwritten.

## Installation (Chrome / Edge)
1. Open `chrome://extensions` (or `edge://extensions`).
2. Enable **Developer mode** (top right).
3. Click **Load unpacked** and select:
   `c:\xampp\htdocs\isp_billing\extensions\nb-customer-sync`
4. Open **External ISP Panel Sync** (`dealer_panel_sync.php`) in ISP Billing and click **Generate Extension Token**.
5. Click the extension icon, paste your **Portal Base URL** (e.g. `http://localhost/isp_billing`) and **Token**, then click **Save & Load Connections**.

## Usage
1. Log in manually to National Broadband (including any CAPTCHA) and navigate to the **Customer Listing** table.
2. Open the extension popup, choose the target **Panel Connection** and **Ownership** (`Main Client Direct Customers` or `Dealer-Owned Customers`).
3. Click **Inspect Columns**, verify the suggested column mapping and pagination detection (add a custom CSS selector if the panel uses a custom Next icon).
4. Click **Fetch Customers** (reads all detected pages cleanly, or click **Stop** anytime).
5. Review the preview and click **Import to Portal**.
