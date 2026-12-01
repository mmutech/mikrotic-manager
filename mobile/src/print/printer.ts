import type {
  ConnectionChangedEvent,
  PrinterDevice,
} from '@ricka7x/expo-thermal-printer';
import Constants from 'expo-constants';
import * as IntentLauncher from 'expo-intent-launcher';
import { requireNativeModule } from 'expo';
import { Linking, Platform } from 'react-native';

type PrinterLibrary = typeof import('@ricka7x/expo-thermal-printer');

export type PrinterIssue =
  | 'none'
  | 'unsupported_platform'
  | 'expo_go'
  | 'native_module_missing'
  | 'unavailable';

export interface PrinterStatus {
  supported: boolean;
  bluetoothEnabled: boolean;
  connected: boolean;
  address: string | null;
  issue: PrinterIssue;
  message: string | null;
}

export type ConnectionSubscription = { remove: () => void };

const NATIVE_MODULE_MISSING_MESSAGE =
  'This NetPilot build does not include Bluetooth printing. Install the latest development build, or share the voucher PDF instead.';

function printerError(
  code: string,
  message: string,
): { code: string; message: string } {
  return { code, message };
}

function platformSupportsPrinting(): boolean {
  return Platform.OS === 'android' || Platform.OS === 'ios';
}

/**
 * Expo Go cannot load the thermal printer native module. We used to report
 * Android/iOS as supported there, which made paired printers "not show up"
 * even though the module was never installed in that binary.
 */
function assertNativePrinterAvailable(): void {
  if (!platformSupportsPrinting()) {
    throw printerError(
      'unsupported',
      'Bluetooth printing requires an Android or iOS device. Web uses browser printing.',
    );
  }

  if (Constants.appOwnership === 'expo') {
    throw printerError(
      'native_module_missing',
      'Expo Go cannot access the Bluetooth printer. Install the NetPilot development build, or share the voucher PDF instead.',
    );
  }

  try {
    requireNativeModule('ThermalPrinter');
  } catch {
    throw printerError('native_module_missing', NATIVE_MODULE_MISSING_MESSAGE);
  }
}

export function isBluetoothPrintingSupported(): boolean {
  return platformSupportsPrinting() && Constants.appOwnership !== 'expo';
}

async function printerLibrary(): Promise<PrinterLibrary> {
  assertNativePrinterAvailable();

  return import('@ricka7x/expo-thermal-printer');
}

export async function readPrinterStatus(): Promise<PrinterStatus> {
  const fallback: PrinterStatus = {
    supported: false,
    bluetoothEnabled: false,
    connected: false,
    address: null,
    issue: 'unsupported_platform',
    message: 'Bluetooth printing requires an Android or iOS device.',
  };

  if (!platformSupportsPrinting()) return fallback;

  if (Constants.appOwnership === 'expo') {
    return {
      ...fallback,
      issue: 'expo_go',
      message:
        'Expo Go cannot access the Bluetooth printer. Install the NetPilot development build, or share the voucher PDF instead.',
    };
  }

  try {
    const library = await printerLibrary();

    return {
      supported: true,
      bluetoothEnabled: library.isBluetoothEnabled(),
      connected: library.isConnected(),
      address: library.connectedAddress(),
      issue: 'none',
      message: null,
    };
  } catch (error) {
    const code =
      typeof error === 'object' && error !== null && 'code' in error
        ? String((error as { code?: unknown }).code ?? '')
        : '';

    return {
      ...fallback,
      issue: code === 'native_module_missing' ? 'native_module_missing' : 'unavailable',
      message: printerErrorText(error),
    };
  }
}

export async function ensureBluetoothPermission(): Promise<boolean> {
  try {
    const library = await printerLibrary();

    return await library.ensureBluetoothPermission();
  } catch {
    return false;
  }
}

export async function findAvailablePrinters(): Promise<PrinterDevice[]> {
  const library = await printerLibrary();

  return library.findPrinters({ scanTimeoutMs: 5000 });
}

export async function connectPrinter(address: string): Promise<void> {
  const library = await printerLibrary();

  await library.connectToPrinter(address);
}

export async function disconnectPrinter(): Promise<void> {
  const library = await printerLibrary();

  await library.disconnectPrinter();
}

export async function printEscPosBytes(bytes: Uint8Array): Promise<void> {
  const library = await printerLibrary();

  await library.printBytes(bytes);
}

export async function subscribeToConnectionChanged(
  listener: (event: ConnectionChangedEvent) => void,
): Promise<ConnectionSubscription> {
  try {
    const library = await printerLibrary();

    return library.onConnectionChanged(listener);
  } catch {
    return { remove: () => {} };
  }
}

/**
 * Android needs two different destinations: OS Bluetooth settings to pair a
 * printer, and app settings to allow the Nearby devices/Bluetooth permission.
 * iOS only offers the app settings entry point.
 *
 * `Linking.openURL('android.settings.BLUETOOTH_SETTINGS')` is not a valid URI,
 * and falling back to `Linking.openSettings()` inside Expo Go opens Expo Go's
 * app-info page. Use a real Android intent instead, and never fall back to the
 * Expo Go app-info page.
 */
export async function openBluetoothSettings(): Promise<void> {
  if (Platform.OS !== 'android') {
    await Linking.openSettings();
    return;
  }

  if (Constants.appOwnership === 'expo') {
    throw printerError(
      'settings_unavailable',
      'Bluetooth settings cannot be opened from Expo Go. Open Android Settings → Connected devices → Pair new device manually, then install the NetPilot development build.',
    );
  }

  try {
    await IntentLauncher.startActivityAsync(IntentLauncher.ActivityAction.BLUETOOTH_SETTINGS);
  } catch {
    throw printerError(
      'settings_unavailable',
      'Bluetooth settings could not be opened. Open Android Settings → Connected devices → Pair new device manually.',
    );
  }
}

export async function openAppSettings(): Promise<void> {
  if (Constants.appOwnership === 'expo') {
    throw printerError(
      'settings_unavailable',
      'App permissions cannot be opened from Expo Go. Install the NetPilot development build, then use Open app settings here.',
    );
  }

  await Linking.openSettings();
}

export function printerErrorText(error: unknown): string {
  const code = typeof error === 'object' && error !== null && 'code' in error
    ? String((error as { code?: unknown }).code ?? '')
    : '';
  const message = error instanceof Error && error.message
    ? error.message
    : typeof error === 'object' && error !== null && 'message' in error
      ? String((error as { message?: unknown }).message ?? '')
      : '';

  if (code === 'native_module_missing' || /native module|thermalprinter/i.test(message)) {
    return NATIVE_MODULE_MISSING_MESSAGE;
  }

  switch (code) {
    case 'bluetooth_off':
      return 'Turn on Bluetooth, then try again.';
    case 'permission_denied':
      return 'Bluetooth permission was denied. Open app settings, allow Nearby devices or Bluetooth, then scan again.';
    case 'not_connected':
      return 'The printer is not connected. Select it and try again.';
    case 'write_failed':
      return 'The printer could not receive the voucher. Check that it is powered on and within range.';
    case 'unsupported':
      return 'Bluetooth printing requires an Android or iOS development build.';
    default:
      return message || 'The printer request could not be completed.';
  }
}
