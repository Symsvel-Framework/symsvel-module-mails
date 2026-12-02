import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { render } from 'vitest-browser-svelte';
import { page } from 'vitest/browser';
import { appApi } from '../../api/session';
import ProfileMailAppearance from './ProfileMailAppearance.svelte';
import { appearanceDraft } from './presentation';

vi.mock('../../api/session', () => ({ appApi: vi.fn() }));
const api = vi.mocked(appApi);
const catalogue = { data: [], appearanceLocales: ['en', 'fr'], customTransportEnabled: false };
const initial = { locale: 'en', revision: null, customization: null, effective: null, inherited: false, violation: null };
beforeEach(() => { api.mockReset(); });
afterEach(() => { vi.restoreAllMocks(); });

describe('App appearance editor', () => {
  it('uses the visual editor and previews and saves the same draft without owner input', async () => {
    const expected = { ...appearanceDraft(null), accentColor: '#112233' };
    api.mockImplementation(async (path, init) => {
      if (path === '/api/mails/templates') return catalogue;
      if (path.endsWith('/test-send')) {
        expect(init?.method).toBe('POST');
        expect(JSON.parse(String(init?.body))).toEqual(expected);
        return { status: 'accepted' };
      }
      if (path.endsWith('/preview')) {
        expect(JSON.parse(String(init?.body))).toEqual(expected);
        return { data: { subject: 'Sample', html: '<p>Sample</p>', text: 'Sample' } };
      }
      if (path === '/api/mails/appearance/en') {
        if (init?.method === 'PUT') {
          expect(JSON.parse(String(init.body))).toEqual({ ...expected, revision: null });
          return { status: 'updated' };
        }
        const wrote = api.mock.calls.some(([, request]) => request?.method === 'PUT');
        return { data: wrote ? { ...initial, customization: expected, effective: expected, revision: 'a'.repeat(32) } : initial };
      }
      throw new Error('Unexpected request');
    });
    render(ProfileMailAppearance, { language: 'en' });
    await expect.element(page.getByRole('textbox', { name: 'HTML header' })).toBeVisible();
    await expect.element(page.getByRole('textbox', { name: 'HTML footer' })).toBeVisible();
    await page.getByLabelText('Accent color (#RRGGBB)').fill('#112233');
    await page.getByRole('button', { name: 'Preview', exact: true }).click();
    await expect.element(page.getByRole('button', { name: 'Close preview' })).toBeVisible();
    const send = page.getByRole('button', { name: 'Send test email', exact: true });
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
    await send.click();
    expect(confirm).toHaveBeenCalledOnce();
    expect(api.mock.calls.filter(([path]) => path.endsWith('/test-send'))).toHaveLength(0);
    await page.getByLabelText('Accent color (#RRGGBB)', { exact: true }).fill('#334455');
    await expect.element(send).not.toBeInTheDocument();
    await page.getByLabelText('Accent color (#RRGGBB)', { exact: true }).fill('#112233');
    await page.getByRole('button', { name: 'Preview', exact: true }).click();
    confirm.mockReturnValue(true);
    await send.click();
    await expect.element(page.getByText('Test email accepted by the delivery service. Check your inbox.')).toBeVisible();
    expect(api.mock.calls.filter(([path]) => path.endsWith('/test-send'))).toHaveLength(1);
    expect(api.mock.calls.filter(([, request]) => request?.method === 'PUT')).toHaveLength(0);
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect.element(page.getByText('Changes saved.')).toBeVisible();
    await expect.element(page.getByRole('button', { name: 'Save', exact: true })).toBeDisabled();
  });
});
