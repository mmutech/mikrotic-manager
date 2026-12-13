# NetPilot Mobile

Intelligent network management

Expo + TypeScript client for the NetPilot Laravel `/api/v1` mobile API. It uses Expo Router, secure token storage, and a small custom UI layer.

## Setup

```bash
cd mobile
npm install
cp .env.example .env
npm run start
```

Set `EXPO_PUBLIC_API_BASE_URL` to either the full API v1 URL or the Laravel root URL. If it does not end with `/api/v1`, the client appends it.

Recommended values:

- Android emulator: `http://10.0.2.2:8000/api/v1`
- iOS simulator / web: `http://localhost:8000/api/v1`
- Physical device: your computer's LAN address, for example `http://192.168.1.10:8000/api/v1`

## Scripts

```bash
npm run typecheck
npm run web
npm run android
npm run ios
npx expo export --platform web
```

## Over-the-air updates

`expo-updates` and EAS Update are configured. JavaScript, TypeScript, and asset changes can be published without rebuilding the native app.

One-time setup:

```bash
npx eas login
npm run eas:configure
npm run build:dev
```

Install that build once. It includes the native `expo-updates` module. After that, publish changes without a rebuild:

```bash
npm run update:dev
npm run update:preview
npm run update:production
```

Builds check for updates on launch and apply downloaded updates on the next cold start. **Account → App updates → Check for updates** forces a check and can restart immediately.

`app.config.js` also accepts `EXPO_PUBLIC_UPDATE_URL` and `EXPO_PUBLIC_EAS_PROJECT_ID` as alternatives to values written by `npm run eas:configure`.

Native changes still require a new build: adding/removing native packages, `app.json` native configuration, Expo SDK upgrades, or Bluetooth printer plugin changes. Changing `EXPO_PUBLIC_API_BASE_URL` only requires a new update.

## Screens

- Login with Sanctum personal access token storage
- Dashboard and subscription status
- Router list, detail, health checks, pending jobs, read-only HotSpot profile discovery, and tracked connection tests
- Plan list, create, edit, activate/deactivate, and deletion guard
- Voucher list, stats, detail, live RouterOS usage, generate, provision/revoke, and bulk actions
- Voucher lifecycle (`Available` → `Active` → `Exhausted`/`Expired`) shown separately from live connection (`Connected`/`Disconnected`/`Unknown`)
- Router status and permission-scoped reports
- Account/subscription management for admins, including automatic Topify checkout when a renewal is requested and **Pay now** to retry a pending request
- Bluetooth printer selection, connection status, and 58mm/80mm paper width

## Voucher printing

Native builds try the selected or connected Bluetooth ESC/POS printer first and fall back to sharing a PDF when no printer is available. If no printer has been selected yet, printing automatically uses the only paired printer found (or the connected one); when several are found, open **Printer settings** and choose one. Printer settings is available from the Vouchers screen, voucher detail screen, or Account screen.

Bluetooth printing uses `@ricka7x/expo-thermal-printer` and requires an Android or iOS development build on a real device. Expo Go and web use PDF/browser printing; the app now detects Expo Go and reports it instead of showing an empty printer list. On Android, paired printers load automatically when Printer settings opens; use **Open Bluetooth settings** to jump to system pairing (via `expo-intent-launcher`), allow Nearby devices/Bluetooth permission with **Open app settings**, then refresh the list if needed. Expo Go cannot open those Android settings, so the screen shows manual instructions instead. On iOS, leave the printer powered on and nearby while the app scans for BLE devices.

Connected time and consumption are displayed from live RouterOS reads. The app never submits `login_address` or `connected_time_allowance`. A plan value of `0` is shown as “No maximum time limit”.
