import { beforeEach, afterEach, describe, expect, it, vi } from 'vitest';
import { render } from 'vitest-browser-svelte';
import { page } from 'vitest/browser';
import { appApi } from '../../api/session';
import { ApiError } from '../../api/client';
import ProfileMailTab from './ProfileMailTab.svelte';
import extension from './ProfileTab';

vi.mock('../../api/session', () => ({ appApi: vi.fn() }));
const api = vi.mocked(appApi);
const catalogue = { data: [], appearanceLocales: ['en', 'fr'], customTransportEnabled: false };
beforeEach(() => { api.mockReset(); });
afterEach(() => { vi.restoreAllMocks(); });

describe('Optional native mail profile tab', () => {
  it('only declares availability after an authorized catalogue response', async () => {
    expect(extension.id).toBe('mails');
    expect(extension.title('fr')).toBe('E-mails');
    expect(extension.title('de')).toBe('Emails');
    api.mockRejectedValueOnce(new ApiError('Forbidden', 403, 'app_customization_disabled'));
    expect(await extension.available()).toBe(false);
    api.mockResolvedValueOnce(catalogue);
    expect(await extension.available()).toBe(true);
  });

  it('offers only sender and transport when no business template is authorized', async () => {
    api.mockImplementation(async (path) => {
      if (path === '/api/mails/templates') return { data: [], appearanceLocales: [], customTransportEnabled: true };
      if (path === '/api/mails/sender') return { data: { customization: null, revision: null, verified: false } };
      if (path.startsWith('/api/mails/transport/providers?')) return { data: [] };
      if (path === '/api/mails/transport') return { data: { configuration: null, revision: null, unreadable: false, qualified: false, selected: false, active: false } };
      throw new Error('Unexpected request');
    });
    expect(await extension.available()).toBe(true);
    render(ProfileMailTab, { language: 'en' });
    await expect.element(page.getByLabelText('Sender email address')).toBeVisible();
    await expect.element(page.getByRole('button', { name: 'Appearance', exact: true })).not.toBeInTheDocument();
    await expect.element(page.getByRole('button', { name: 'Templates', exact: true })).not.toBeInTheDocument();
    await page.getByRole('button', { name: 'Transport', exact: true }).click();
    await expect.element(page.getByLabelText('Transport choice')).toHaveValue('default');
  });

  it('keeps unsaved sender data until the user accepts switching sections', async () => {
    api.mockImplementation(async (path) => {
      if (path === '/api/mails/templates') return catalogue;
      if (path === '/api/mails/sender') return { data: { customization: null, revision: null, verified: false } };
      if (path === '/api/mails/appearance/en') return { data: {
        locale: 'en', revision: null, customization: null, effective: null, inherited: false, violation: null
      } };
      throw new Error('Unexpected request');
    });
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
    render(ProfileMailTab, { language: 'en' });
    await page.getByLabelText('Sender name').fill('Uncommitted shop');
    await page.getByRole('button', { name: 'Appearance', exact: true }).click();
    expect(confirm).toHaveBeenCalledOnce();
    await expect.element(page.getByLabelText('Sender name')).toHaveValue('Uncommitted shop');
    const event = new Event('beforeunload', { cancelable: true });
    window.dispatchEvent(event);
    expect(event.defaultPrevented).toBe(true);
    confirm.mockReturnValue(true);
    await page.getByRole('button', { name: 'Appearance', exact: true }).click();
    await expect.element(page.getByLabelText('Accent color (#RRGGBB)')).toBeVisible();
    await page.getByRole('button', { name: 'Templates', exact: true }).click();
    await expect.element(page.getByText('No registered templates.')).toBeVisible();
    expect(api.mock.calls.every(([, options]) => options?.method === undefined)).toBe(true);
  });
});
