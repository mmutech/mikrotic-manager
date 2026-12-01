import { useRouter } from 'expo-router';
import { View } from 'react-native';
import { useState } from 'react';

import { api } from '@/src/api/endpoints';
import { useAuth } from '@/src/auth/AuthContext';
import {
  Button,
  Card,
  ErrorState,
  InfoRow,
  PageHeader,
  Screen,
  Section,
  TextField,
} from '@/src/components/ui';
import { useAction } from '@/src/hooks/useAction';

type FieldErrors = {
  current_password?: string;
  password?: string;
  password_confirmation?: string;
};

export default function ChangePasswordScreen() {
  const router = useRouter();
  const { user, refresh } = useAuth();
  const [currentPassword, setCurrentPassword] = useState('');
  const [newPassword, setNewPassword] = useState('');
  const [confirmPassword, setConfirmPassword] = useState('');
  const [localErrors, setLocalErrors] = useState<FieldErrors>({});
  const [notice, setNotice] = useState<string | null>(null);
  const action = useAction(api.auth.updatePassword);

  function clearFieldError(field: keyof FieldErrors): void {
    action.clearError();
    setNotice(null);
    setLocalErrors((current) => {
      if (!current[field]) return current;

      const next = { ...current };
      delete next[field];
      return next;
    });
  }

  function validate(): boolean {
    const errors: FieldErrors = {};

    if (!currentPassword) {
      errors.current_password = 'Enter your current password.';
    }

    if (!newPassword) {
      errors.password = 'Enter a new password.';
    } else if (newPassword === currentPassword) {
      errors.password = 'Choose a password different from the current one.';
    } else if (newPassword.length < 12) {
      errors.password = 'Use at least 12 characters.';
    } else if (!/[a-z]/.test(newPassword) || !/[A-Z]/.test(newPassword) || !/\d/.test(newPassword)) {
      errors.password = 'Include upper case, lower case, and a number.';
    }

    if (newPassword !== confirmPassword) {
      errors.password_confirmation = 'The passwords do not match.';
    }

    setLocalErrors(errors);
    return Object.keys(errors).length === 0;
  }

  async function submit(): Promise<void> {
    if (!validate()) return;

    setNotice(null);

    const updated = await action.run({
      current_password: currentPassword,
      password: newPassword,
      password_confirmation: confirmPassword,
    });

    if (!updated) return;

    await refresh();
    setCurrentPassword('');
    setNewPassword('');
    setConfirmPassword('');
    setLocalErrors({});
    setNotice('Password updated. Other devices have been signed out.');
  }

  const currentError = localErrors.current_password ?? action.error?.errors.current_password?.[0] ?? null;
  const passwordError = localErrors.password ?? action.error?.errors.password?.[0] ?? null;
  const confirmationError =
    localErrors.password_confirmation ?? action.error?.errors.password_confirmation?.[0] ?? null;
  const generalError =
    action.error && !currentError && !passwordError && !confirmationError
      ? action.error.message
      : null;

  return (
    <Screen
      header={
        <PageHeader
          back
          title="Change password"
          subtitle="Keep your NetPilot account secure"
        />
      }>
      {user?.must_change_password ? (
        <Card>
          <InfoRow
            label="Required"
            value="Your password was set by an administrator. Change it to continue."
          />
        </Card>
      ) : null}

      <Section title="Password">
        <Card>
          <TextField
            label="Current password"
            value={currentPassword}
            onChangeText={(value) => {
              setCurrentPassword(value);
              clearFieldError('current_password');
            }}
            secureTextEntry
            autoComplete="current-password"
            autoCapitalize="none"
            placeholder="Enter your current password"
            error={currentError}
          />
          <View style={{ height: 14 }} />
          <TextField
            label="New password"
            value={newPassword}
            onChangeText={(value) => {
              setNewPassword(value);
              clearFieldError('password');
            }}
            secureTextEntry
            autoComplete="new-password"
            autoCapitalize="none"
            placeholder="At least 12 characters"
            helper="Use upper and lower case letters and at least one number."
            error={passwordError}
          />
          <View style={{ height: 14 }} />
          <TextField
            label="Confirm new password"
            value={confirmPassword}
            onChangeText={(value) => {
              setConfirmPassword(value);
              clearFieldError('password_confirmation');
            }}
            secureTextEntry
            autoComplete="new-password"
            autoCapitalize="none"
            placeholder="Re-enter your new password"
            error={confirmationError}
          />
          <View style={{ height: 18 }} />
          <Button
            label="Update password"
            onPress={() => void submit()}
            loading={action.pending}
            disabled={!currentPassword || !newPassword || !confirmPassword}
          />
        </Card>
      </Section>

      {generalError ? <ErrorState message={generalError} onRetry={() => void submit()} /> : null}
      {notice ? (
        <Card>
          <InfoRow label="Result" value={notice} />
          <View style={{ height: 12 }} />
          <Button label="Back to account" variant="secondary" onPress={() => router.back()} />
        </Card>
      ) : null}
    </Screen>
  );
}
