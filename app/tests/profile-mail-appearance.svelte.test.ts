import { beforeEach, describe, expect, it, vi } from 'vitest';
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

describe('App appearance editor', () => {
  it('uses the visual editor and previews and saves the same draft without owner input', async () => {
    const expected = { ...appearanceDraft(null), accentColor: '#112233' };
    api.mockImplementation(async (path, init) => {
      if (path === '/api/mails/templates') return catalogue;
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
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect.element(page.getByText('Changes saved.')).toBeVisible();
    await expect.element(page.getByRole('button', { name: 'Save', exact: true })).toBeDisabled();
  });
});
