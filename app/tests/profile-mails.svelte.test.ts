import { beforeEach, describe, expect, it, vi } from 'vitest';
import { render } from 'vitest-browser-svelte';
import { page } from 'vitest/browser';
import { appApi } from '../../api/session';
import { ApiError } from '../../api/client';
import ProfileMails from './ProfileMails.svelte';
import { copy, loadMailCatalogue, normalizeSender, senderPayload } from './profile-mails';

vi.mock('../../api/session', () => ({ appApi: vi.fn() }));
const api = vi.mocked(appApi);
const catalogue = { data: [], appearanceLocales: ['en', 'fr'], customTransportEnabled: false };
const initial = { customization: null, revision: null, verified: false };

beforeEach(() => { api.mockReset(); });

describe('App sender preferences', () => {
  it('uses native dictionaries, EN fallback and exact write payload', () => {
    expect(copy('fr', 'sender')).toBe('Expéditeur');
    expect(copy('de', 'save')).toBe('Save');
    expect(JSON.parse(senderPayload(normalizeSender('  ', ' Shop '), null))).toEqual({ email: null, name: 'Shop', revision: null });
    expect(JSON.parse(senderPayload(null, 'a'.repeat(32)))).toEqual({ revision: 'a'.repeat(32) });
  });

  it('does not expose the feature after a denied or malformed catalogue', async () => {
    api.mockRejectedValueOnce(new ApiError('Forbidden', 403, 'app_customization_disabled'));
    expect(await loadMailCatalogue()).toBeNull();
    api.mockResolvedValueOnce({ data: [] });
    expect(await loadMailCatalogue()).toBeNull();
  });

  it('saves only the authenticated sender draft then reloads its revision', async () => {
    const revision = 'a'.repeat(32);
    api.mockImplementation(async (path, init) => {
      if (path === '/api/mails/templates') return catalogue;
      if (path === '/api/mails/sender' && init?.method === 'PUT') {
        expect(JSON.parse(String(init.body))).toEqual({ email: 'shop@example.test', name: 'Shop', revision: null });
        return { status: 'updated' };
      }
      if (path === '/api/mails/sender') {
        const wrote = api.mock.calls.some(([, request]) => request?.method === 'PUT');
        return { data: wrote ? { customization: { email: 'shop@example.test', name: 'Shop' }, revision, verified: false } : initial };
      }
      throw new Error('Unexpected request');
    });
    render(ProfileMails, { language: 'en' });
    await page.getByLabelText('Sender email address').fill('shop@example.test');
    await page.getByLabelText('Sender name').fill('Shop');
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect.element(page.getByText('Changes saved.')).toBeVisible();
    await expect.element(page.getByRole('button', { name: 'Send verification code' })).toBeEnabled();
  });

  it('preserves the draft and blocks repeated verification when delivery fails', async () => {
    api.mockImplementation(async (path) => {
      if (path === '/api/mails/templates') return catalogue;
      if (path === '/api/mails/sender') return { data: { customization: { email: 'shop@example.test', name: 'Shop' }, revision: 'b'.repeat(32), verified: false } };
      if (path === '/api/mails/sender/verification') throw new ApiError('Failure', 503, 'sender_verification_delivery_failed');
      throw new Error('Unexpected request');
    });
    render(ProfileMails, { language: 'en' });
    await page.getByRole('button', { name: 'Send verification code' }).click();
    await expect.element(page.getByRole('alert')).toHaveTextContent('The verification email could not be sent.');
    await expect.element(page.getByLabelText('Sender email address')).toHaveValue('shop@example.test');
    await expect.element(page.getByRole('button', { name: 'Send verification code' })).toBeDisabled();
    await expect.element(page.getByRole('button', { name: 'Refresh' })).toBeEnabled();
  });
});
