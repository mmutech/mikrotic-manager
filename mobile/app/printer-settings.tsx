import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Linking, Platform, View } from 'react-native';

import {
  Badge,
  Button,
  Card,
  InfoRow,
  ListRow,
  LoadingState,
  PageHeader,
  Screen,
  Section,
  SelectChips,
} from '@/src/components/ui';
import { useRefresh } from '@/src/hooks/useRefresh';
import {
  connectPrinter,
  disconnectPrinter,
  findAvailablePrinters,
  openAppSettings,
  openBluetoothSettings,
  printerErrorText,
  readPrinterStatus,
  subscribeToConnectionChanged,
  type ConnectionSubscription,
  type PrinterStatus,
} from '@/src/print/printer';
import {
  clearPrinterSelection,
  DEFAULT_PRINTER_SETTINGS,
  readPrinterSettings,
  savePaperWidth,
  savePrinterSelection,
  type PaperWidth,
  type PrinterSettings,
} from '@/src/print/printerSettings';
import type { PrinterDevice } from '@ricka7x/expo-thermal-printer';

const PAPER_OPTIONS: Array<{ label: string; value: PaperWidth }> = [
  { label: '58mm', value: '58mm' },
  { label: '80mm', value: '80mm' },
];

const INITIAL_STATUS: PrinterStatus = {
  supported: false,
  bluetoothEnabled: false,
  connected: false,
  address: null,
  issue: 'unsupported_platform',
  message: null,
};

export default function PrinterSettingsScreen() {
  const { register } = useRefresh();
  const [settings, setSettings] = useState<PrinterSettings>(DEFAULT_PRINTER_SETTINGS);
  const [status, setStatus] = useState<PrinterStatus>(INITIAL_STATUS);
  const [devices, setDevices] = useState<PrinterDevice[]>([]);
  const [scanned, setScanned] = useState(false);
  const [loadingInitial, setLoadingInitial] = useState(true);
  const [busy, setBusy] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const autoScanned = useRef(false);

  const reload = useCallback(async () => {
    const [nextSettings, nextStatus] = await Promise.all([
      readPrinterSettings(),
      readPrinterStatus(),
    ]);

    setSettings(nextSettings);
    setStatus(nextStatus);
    setLoadingInitial(false);
  }, []);

  useEffect(() => {
    void reload();
  }, [reload]);

  useEffect(() => register(reload), [register, reload]);

  useEffect(() => {
    let active = true;
    let subscription: ConnectionSubscription | null = null;

    void subscribeToConnectionChanged(() => {
      void reload();
    }).then((next) => {
      if (active) {
        subscription = next;
      } else {
        next.remove();
      }
    });

    return () => {
      active = false;
      subscription?.remove();
    };
  }, [reload]);

  async function run(
    key: string,
    action: () => Promise<void>,
    silent = false,
  ): Promise<void> {
    if (busy) return;

    setBusy(key);

    if (!silent) setNotice(null);

    try {
      await action();
    } catch (error) {
      if (!silent) setNotice(printerErrorText(error));
    } finally {
      setBusy(null);
    }
  }

  const scanPrinters = useCallback(async (silent = false): Promise<void> => {
    await run('scan', async () => {
      const found = await findAvailablePrinters();

      setDevices(found);
      setScanned(true);

      if (!silent) {
        setNotice(
          found.length > 0
            ? `${found.length} printer(s) found.`
            : Platform.OS === 'android'
              ? 'No paired printers found. Pair the printer in Android Bluetooth settings, allow Nearby devices, then scan again.'
              : 'No printers found. Keep the printer on and nearby, then scan again.',
        );
      }
    }, silent);
  }, [busy]);

  useEffect(() => {
    if (loadingInitial || !status.supported || autoScanned.current) return;

    autoScanned.current = true;
    void scanPrinters(true);
  }, [loadingInitial, status.supported, scanPrinters]);

  const visibleDevices = useMemo(() => {
    const list = [...devices];
    const addresses = [status.address, settings.address].filter(
      (address): address is string => Boolean(address),
    );

    for (const address of addresses) {
      if (list.some((device) => device.address === address)) continue;

      list.unshift({
        name: settings.name ?? (address === status.address ? 'Connected printer' : 'Selected printer'),
        address,
        bonded: true,
      });
    }

    return list;
  }, [devices, settings.address, settings.name, status.address]);

  function handleScan(): void {
    void scanPrinters(false);
  }

  function handleConnect(device: PrinterDevice): void {
    void run(`connect-${device.address}`, async () => {
      await connectPrinter(device.address);
      await savePrinterSelection(device.address, device.name);
      await reload();
      setNotice(`${device.name || device.address} selected and connected.`);
    });
  }

  function handleConnectSelected(): void {
    const address = settings.address ?? status.address;

    if (!address) {
      setNotice('Scan for printers, then select one. A printer paired in system Bluetooth settings will appear in the list.');
      return;
    }

    void run('connect-selected', async () => {
      await connectPrinter(address);
      if (!settings.name) {
        await savePrinterSelection(address, 'Printer');
      }
      await reload();
      setNotice('Printer connected.');
    });
  }

  function handleDisconnect(): void {
    void run('disconnect', async () => {
      await disconnectPrinter();
      await reload();
      setNotice('Printer disconnected. The selection is kept for next time.');
    });
  }

  function handleForget(): void {
    void run('forget', async () => {
      await disconnectPrinter().catch(() => {});
      await clearPrinterSelection();
      await reload();
      setNotice('Printer selection cleared.');
    });
  }

  function handlePaperWidth(width: PaperWidth): void {
    if (width === settings.paperWidth) return;

    void run(`width-${width}`, async () => {
      await savePaperWidth(width);
      await reload();
      setNotice(`Paper width set to ${width}.`);
    });
  }

  function handleOpenBluetoothSettings(): void {
    void openBluetoothSettings().catch((error) => {
      setNotice(printerErrorText(error));
    });
  }

  function handleOpenAppSettings(): void {
    void openAppSettings().catch((error) => {
      setNotice(printerErrorText(error));
    });
  }

  const availabilityLabel = status.supported
    ? 'Ready'
    : status.issue === 'expo_go'
      ? 'Dev build required'
      : status.issue === 'native_module_missing'
        ? 'Build update required'
        : 'Not available';

  return (
    <Screen
      header={
        <PageHeader
          back
          title="Bluetooth printer"
          subtitle="Select a printer and paper width"
        />
      }>
      {notice ? (
        <Card>
          <InfoRow label="Result" value={notice} />
        </Card>
      ) : null}

      <Section title="Printer status">
        <Card>
          {loadingInitial ? (
            <LoadingState label="Loading printer settings…" />
          ) : (
            <>
              <InfoRow
                label="Availability"
                value={
                  <Badge
                    label={availabilityLabel}
                    tone={status.supported ? 'success' : 'warning'}
                  />
                }
              />
              <InfoRow label="Bluetooth" value={status.bluetoothEnabled ? 'On' : 'Off or unavailable'} />
              <InfoRow
                label="Connection"
                value={
                  <Badge
                    label={status.connected ? 'Connected' : 'Not connected'}
                    tone={status.connected ? 'success' : 'neutral'}
                  />
                }
              />
              <InfoRow
                label="Selected printer"
                value={settings.name ?? (settings.address ? 'Selected by address' : 'None')}
              />
              <InfoRow label="Address" value={settings.address ?? status.address ?? '—'} />
              <InfoRow label="Paper width" value={settings.paperWidth} />
              {status.message ? <InfoRow label="Note" value={status.message} /> : null}
            </>
          )}
        </Card>
      </Section>

      {!status.supported ? (
        <Section title="Printer setup">
          <Card>
            {status.issue === 'expo_go' ? (
              <InfoRow
                label="Expo Go"
                value="Bluetooth settings and permissions cannot be opened from Expo Go. Open Android Settings → Connected devices → Pair new device manually, then install the NetVouch development build."
              />
            ) : (
              <>
                {Platform.OS === 'android' ? (
                  <>
                    <Button
                      label="Open Bluetooth settings"
                      variant="secondary"
                      compact
                      onPress={handleOpenBluetoothSettings}
                    />
                    <View style={{ height: 10 }} />
                  </>
                ) : null}
                <Button
                  label="Open app settings"
                  variant="ghost"
                  compact
                  onPress={handleOpenAppSettings}
                />
                <View style={{ height: 10 }} />
              </>
            )}
            <InfoRow
              label="Pairing"
              value="Bluetooth printing needs the NetVouch development build on a real device. Expo Go and web use PDF printing."
            />
          </Card>
        </Section>
      ) : null}

      <Section title="Paper width">
        <Card>
          <SelectChips
            options={PAPER_OPTIONS}
            value={settings.paperWidth}
            onChange={(value) => {
              if (value) handlePaperWidth(value);
            }}
          />
          <InfoRow label="Layout" value="58mm uses 32 columns; 80mm uses 48 columns." />
        </Card>
      </Section>

      <Section title="Find printers">
        <Card>
          <Button
            label={scanned ? 'Refresh printer list' : 'Scan for printers'}
            variant="secondary"
            compact
            loading={busy === 'scan'}
            disabled={!status.supported || busy !== null}
            onPress={handleScan}
          />
          <View style={{ height: 10 }} />
          <InfoRow
            label="Android"
            value="Paired Bluetooth printers are loaded automatically. Pair in system Bluetooth settings, allow Nearby devices, then refresh here."
          />
          <InfoRow
            label="iOS"
            value="Keep the printer on and nearby. Scanning takes about five seconds."
          />

          {visibleDevices.length > 0 ? (
            visibleDevices.map((device) => {
              const isConnected = status.address === device.address && status.connected;

              return (
                <ListRow
                  key={device.address}
                  title={device.name || device.address}
                  subtitle={`${device.address}${device.bonded ? ' · paired' : ''}`}
                  trailing={
                    isConnected ? (
                      <Badge label="Connected" tone="success" />
                    ) : (
                      <Button
                        label="Select"
                        compact
                        disabled={busy !== null}
                        loading={busy === `connect-${device.address}`}
                        onPress={() => handleConnect(device)}
                      />
                    )
                  }
                />
              );
            })
          ) : (
            <ListRow
              title={scanned ? 'No printers found.' : 'No printers found yet.'}
              subtitle={
                scanned
                  ? 'Pair the printer in system Bluetooth settings, then refresh.'
                  : 'Run a scan to see available devices.'
              }
            />
          )}
        </Card>
      </Section>

      <Section title="Connection">
        <Card>
          <Button
            label="Connect selected printer"
            compact
            loading={busy === 'connect-selected'}
            disabled={!status.supported || (!settings.address && !status.address) || status.connected || busy !== null}
            onPress={handleConnectSelected}
          />
          <View style={{ height: 10 }} />
          <Button
            label="Disconnect"
            variant="secondary"
            compact
            loading={busy === 'disconnect'}
            disabled={!status.connected || busy !== null}
            onPress={handleDisconnect}
          />
          <View style={{ height: 10 }} />
          <Button
            label="Forget printer"
            variant="danger"
            compact
            loading={busy === 'forget'}
            disabled={(!settings.address && !status.connected) || busy !== null}
            onPress={handleForget}
          />
        </Card>
      </Section>
    </Screen>
  );
}
