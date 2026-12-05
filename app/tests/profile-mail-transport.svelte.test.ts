import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { render } from 'vitest-browser-svelte';
import { page } from 'vitest/browser';
import { appApi } from '../../api/session';
import { ApiError } from '../../api/client';
import ProfileMailTransport from './ProfileMailTransport.svelte';
import ProfileMailTab from './ProfileMailTab.svelte';

vi.mock('../../api/session', () => ({ appApi: vi.fn() }));
const api = vi.mocked(appApi);
const empty = { configuration: null, revision: null, unreadable: false, qualified: false, selected: false, active: false };
const revision = 'a'.repeat(32);
const summary = { ...empty, configuration: { host: 'smtp.example.com', port: 465, username: 'login', hasPassword: true }, revision };
beforeEach(() => { api.mockReset(); });
afterEach(() => { vi.restoreAllMocks(); });

describe('Individual transport configuration', () => {
  for (const enabled of [false, true]) {
    it('shows transport only when the server permits it: ' + enabled, async () => {
      api.mockImplementation(async path => {
        if (path === '/api/mails/templates') return { data: [], appearanceLocales: ['en'], customTransportEnabled: enabled };
        if (path === '/api/mails/sender') return { data: { customization: null, revision: null, verified: false } };
        if (path.startsWith('/api/mails/transport/providers?')) return { data: [] };
        if (path === '/api/mails/transport') return { data: empty };
        throw new Error('Unexpected request');
      });
      render(ProfileMailTab, { language: 'en' });
      await expect.element(page.getByLabelText('Sender name')).toBeEnabled();
      const link = page.getByRole('button', { name: 'Transport', exact: true });
      if (enabled) {
        await link.click();
        await page.getByLabelText('Transport choice').selectOptions('smtp');
        await expect.element(page.getByLabelText('SMTP server')).toBeEnabled();
      } else {
        await expect.element(link).not.toBeInTheDocument();
        expect(api.mock.calls.some(([path]) => path === '/api/mails/transport')).toBe(false);
      }
    });
  }

  it('saves exact configuration, clears password and never activates it', async () => {
    let saved = false;
    api.mockImplementation(async (path, init) => {
      if (path.startsWith('/api/mails/transport/providers?')) return { data: [] };
      expect(path).toBe('/api/mails/transport');
      if (init?.method === 'PUT') {
        expect(JSON.parse(String(init.body))).toEqual({ host: 'smtp.example.com', port: '465', username: 'login', password: 'fixture-secret', revision: null });
        saved = true;
        return { status: 'updated' };
      }
      return { data: saved ? summary : empty };
    });
    render(ProfileMailTransport, { language: 'en' });
    await page.getByLabelText('Transport choice').selectOptions('smtp');
    await page.getByLabelText('SMTP server').fill('smtp.example.com');
    await page.getByLabelText('Port and encryption').selectOptions('465');
    await page.getByLabelText('SMTP username').fill('login');
    await page.getByLabelText('SMTP password').fill('fixture-secret');
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect.element(page.getByText('SMTP configuration saved, not activated.')).toBeVisible();
    await expect.element(page.getByLabelText('SMTP password')).toHaveValue('');
    await expect.element(page.getByRole('button', { name: 'Save', exact: true })).toBeDisabled();
  });

  it('clears password and fences uncertain writes until refresh', async () => {
    api.mockImplementation(async (path, init) => {
      if (path.startsWith('/api/mails/transport/providers?')) return { data: [] };
      if (init?.method === 'PUT') throw new ApiError('Conflict', 409, 'revision_conflict');
      return { data: summary };
    });
    render(ProfileMailTransport, { language: 'en' });
    await page.getByLabelText('SMTP password').fill('fixture-secret');
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect.element(page.getByText('Refresh before making another change. The password has been cleared.')).toBeVisible();
    await expect.element(page.getByLabelText('SMTP password')).toHaveValue('');
    await expect.element(page.getByLabelText('SMTP server')).toBeDisabled();
    expect(api.mock.calls.filter(([, init]) => init?.method === 'PUT')).toHaveLength(1);
  });

  it('loads dynamic providers, sends write-only parameters and clears them after saving', async () => {
    let saved = false;
    api.mockImplementation(async (path, init) => {
      if (path.startsWith('/api/mails/transport/providers?')) return { data: [
        { id: 'fixture_api', label: 'API provider', fields: [{ key: 'api_key', label: 'API key', type: 'password' }] },
        { id: 'mailpit', label: 'Mailpit (development)', fields: [] }
      ] };
      if (path === '/api/mails/transport/provider') {
        expect(JSON.parse(String(init?.body))).toEqual({ provider: 'fixture_api', parameters: { api_key: 'fixture-secret' }, revision: null });
        saved = true;
        return { status: 'updated' };
      }
      return { data: saved ? { ...empty, configuration: { provider: 'fixture_api' }, revision } : empty };
    });
    render(ProfileMailTransport, { language: 'en' });
    await expect.element(page.getByLabelText('Transport choice')).toHaveValue('default');
    await page.getByLabelText('Transport choice').selectOptions('fixture_api');
    await page.getByLabelText('API key').fill('fixture-secret');
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect.element(page.getByText('Individual configuration saved, not activated.')).toBeVisible();
    await expect.element(page.getByLabelText('API key')).toHaveValue('');
    await expect.element(page.getByRole('button', { name: 'Activate transport', exact: true })).toBeDisabled();
    await expect.element(page.getByRole('button', { name: 'Test transport', exact: true })).toBeEnabled();
  });

  it('does not offer or test a previously selected unavailable sandbox', async () => {
    api.mockImplementation(async path => {
      if (path.startsWith('/api/mails/transport/providers?')) return { data: [] };
      return { data: { ...empty, configuration: { provider: 'mailpit' }, revision, selected: true } };
    });
    render(ProfileMailTransport, { language: 'en' });
    await expect.element(page.getByRole('alert').filter({ hasText: 'This transport is unavailable in the current environment.' })).toBeVisible();
    await expect.element(page.getByRole('button', { name: 'Test transport', exact: true })).toBeDisabled();
    await expect.element(page.getByRole('button', { name: 'Deactivate transport', exact: true })).toBeEnabled();
  });

  it('resets unreadable configuration with its own revision', async () => {
    let removed = false;
    api.mockImplementation(async (path, init) => {
      if (path.startsWith('/api/mails/transport/providers?')) return { data: [] };
      if (init?.method === 'DELETE') {
        expect(JSON.parse(String(init.body))).toEqual({ revision });
        removed = true;
        return { status: 'reset' };
      }
      return { data: removed ? empty : { ...empty, revision, unreadable: true } };
    });
    vi.spyOn(window, 'confirm').mockReturnValue(true);
    render(ProfileMailTransport, { language: 'en' });
    await expect.element(page.getByRole('alert')).toHaveTextContent('Configuration cannot be read.');
    await page.getByRole('button', { name: 'Restore defaults', exact: true }).click();
    await expect.element(page.getByText('No individual configuration.')).toBeVisible();
  });

  it('tests, explicitly activates and deactivates using fresh revisions', async () => {
    let current = { ...summary };
    let actions = 0;
    api.mockImplementation(async (path, init) => {
      if (path.startsWith('/api/mails/transport/providers?')) return { data: [] };
      if (init?.method === 'POST') {
        const payload = JSON.parse(String(init.body));
        expect(payload).toEqual(path.endsWith('/test-send') ? { revision: current.revision, locale: 'en' } : { revision: current.revision });
        const next = ['b', 'c', 'd'][actions++].repeat(32);
        if (path.endsWith('/test-send')) current = { ...current, revision: next, qualified: true, selected: false, active: false };
        else if (path.endsWith('/activate')) current = { ...current, revision: next, selected: true, active: true };
        else if (path.endsWith('/deactivate')) current = { ...current, revision: next, selected: false, active: false };
        else throw new Error('Unexpected request');
        return { status: 'accepted', revision: next };
      }
      return { data: current };
    });
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
    render(ProfileMailTransport, { language: 'en' });
    const test = page.getByRole('button', { name: 'Test SMTP transport', exact: true });
    const activate = page.getByRole('button', { name: 'Activate transport', exact: true });
    await expect.element(activate).toBeDisabled();
    await test.click();
    expect(actions).toBe(0);
    confirm.mockReturnValue(true);
    await test.click();
    await expect.element(activate).toBeEnabled();
    await activate.click();
    await expect.element(page.getByText('Individual transport active.')).toBeVisible();
    await page.getByRole('button', { name: 'Deactivate transport', exact: true }).click();
    await expect.element(page.getByText('Transport qualified, not activated.')).toBeVisible();
    expect(actions).toBe(3);
  });
});
