import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { render } from 'vitest-browser-svelte';
import { page } from 'vitest/browser';
import { appApi } from '../../api/session';
import ProfileMailTemplates from './ProfileMailTemplates.svelte';

vi.mock('../../api/session', () => ({ appApi: vi.fn() }));
const api = vi.mocked(appApi);
const catalogue = { data: [{ id: 'orders.confirmation', locales: ['en'], editable: true, variables: ['url'] }], appearanceLocales: ['en', 'fr'], customTransportEnabled: false };
const detail = {
  id: 'orders.confirmation', locale: 'en', editable: true,
  variables: [{ name: 'url', descriptionKey: 'app.orders.mail.url', requiredIn: ['html', 'text'], kind: 'url' }],
  native: { subject: 'Order', html: '<p><a href="{{ url }}">Open</a></p>', text: '{{ url }}' },
  revision: null, customization: null, violation: null
};
beforeEach(() => { api.mockReset(); });
afterEach(() => { vi.restoreAllMocks(); });

describe('App template editor', () => {
  it('preserves inheritance, previews with synthetic data and saves only the current revision', async () => {
    api.mockImplementation(async (path, init) => {
      if (path === '/api/mails/templates') return catalogue;
      if (path.endsWith('/test-send')) {
        expect(init?.method).toBe('POST');
        expect(JSON.parse(String(init?.body))).toEqual({ subject: 'My order', html: null, text: null });
        return { status: 'accepted' };
      }
      if (path.endsWith('/preview')) {
        expect(JSON.parse(String(init?.body))).toEqual({ subject: 'My order', html: null, text: null });
        return { data: { subject: 'My order', html: '<p>Sample</p>', text: 'Sample' } };
      }
      if (path === '/api/mails/templates/orders.confirmation/en') {
        if (init?.method === 'PUT') {
          expect(JSON.parse(String(init.body))).toEqual({ subject: 'My order', html: null, text: null, revision: null });
          return { status: 'updated' };
        }
        const wrote = api.mock.calls.some(([, request]) => request?.method === 'PUT');
        return { data: wrote ? { ...detail, revision: 'a'.repeat(32), customization: { subject: 'My order', html: null, text: null } } : detail };
      }
      throw new Error('Unexpected request');
    });
    render(ProfileMailTemplates, { language: 'en' });
    await page.getByRole('checkbox', { name: 'Use native value' }).first().click();
    await page.getByLabelText('Subject', { exact: true }).fill('My order');
    await page.getByRole('button', { name: 'Preview', exact: true }).click();
    await expect.element(page.getByRole('button', { name: 'Close preview' })).toBeVisible();
    const send = page.getByRole('button', { name: 'Send test email', exact: true });
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
    await send.click();
    expect(confirm).toHaveBeenCalledOnce();
    expect(api.mock.calls.filter(([path]) => path.endsWith('/test-send'))).toHaveLength(0);
    await page.getByLabelText('Subject', { exact: true }).fill('Changed after preview');
    await expect.element(send).not.toBeInTheDocument();
    await page.getByLabelText('Subject', { exact: true }).fill('My order');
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

  it('rejects a missing required variable before calling save or preview', async () => {
    api.mockImplementation(async path => {
      if (path === '/api/mails/templates') return catalogue;
      return { data: { ...detail, customization: { subject: null, html: '<p>Missing</p>', text: null }, revision: 'a'.repeat(32) } };
    });
    render(ProfileMailTemplates, { language: 'en' });
    await expect.element(page.getByRole('alert')).toHaveTextContent('A required variable is missing.');
    await expect.element(page.getByRole('button', { name: 'Preview', exact: true })).toBeDisabled();
    await expect.element(page.getByRole('button', { name: 'Save', exact: true })).toBeDisabled();
  });
});
