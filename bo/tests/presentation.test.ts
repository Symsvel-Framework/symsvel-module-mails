import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { copy, errorCopy, contentDraft, appearanceDraft, draftViolations, variableToken, insertAt, linkMarkup, linkAtSelection, changeLinkPresentation, previewDocument, writeDraft, readMailSelection, selectionPath, type Variable } from './presentation';

import { boAlerts } from './navigation';

describe('Native Mails alerts', () => {
  it('uses one protected endpoint, stable identifiers and bilingual messages', async () => {
    const paths: string[] = [];
    const data = [
      { kind: 'template', id: 'auth.bo.password_reset', locale: 'en' },
      { kind: 'appearance', locale: 'fr' }
    ];
    const alerts = await boAlerts(async <T>(path: string): Promise<T> => {
      paths.push(path);
      return { data } as T;
    });
    expect(paths).toEqual(['/apibo/mails/alerts']);
    expect(alerts.map(alert => [alert.id, alert.path])).toEqual([
      ['mails:template:auth.bo.password_reset:en', '/mails'],
      ['mails:appearance:fr', '/mails']
    ]);
    expect(alerts[0].message.fr).toContain('Modèle d’e-mail incompatible');
    expect(alerts[0].message.en).toContain('Incompatible email template');
    expect(alerts[1].message.fr).toContain('Apparence globale');
    expect(alerts[1].message.en).toContain('global email appearance');
    expect(alerts[0].message.fr).not.toContain('{template}');
    expect(alerts[1].message.en).not.toContain('{locale}');
    expect(copy('de', 'alertInvalidTemplate')).toBe(copy('en', 'alertInvalidTemplate'));
    expect(await boAlerts(async <T>() => ({ data: [] }) as T)).toEqual([]);
  });
  it('leaves request failure to the native host', async () => {
    await expect(boAlerts(async () => { throw new Error('denied'); })).rejects.toThrow('denied');
  });
});

const url: Variable = {name: 'resetUrl', kind: 'url', requiredIn: ['html', 'text'], descriptionKey: 'bo.auth.mail.reset_url'};
describe('Mails editor presentation', () => {
  it('uses the native dictionaries and English fallback', () => {
    expect(copy('fr', 'title')).toBe('E-mails');
    expect(copy('de', 'save')).toBe('Save');
    expect(errorCopy('fr', 'missing_required_variable')).toBe('Une variable obligatoire est manquante.');
  });
  it('keeps null distinct from empty content', () => {
    expect(contentDraft({subject: '', html: null, text: 'x'})).toEqual({subject: '', html: null, text: 'x'});
    expect(appearanceDraft(null).logoUrl).toBeNull();
  });
  it('checks required variables only in overridden parts', () => {
    expect(draftViolations({subject: 'New', html: null, text: null}, [url])).toEqual([]);
    expect(draftViolations({subject: null, html: '<p>Missing</p>', text: '{{ resetUrl }}'}, [url])).toEqual([{code:'missing_required_variable',part:'html',variable:'resetUrl'}]);
    expect(draftViolations({subject: '{{ unknown }}', html: null, text: null}, [url])[0].code).toBe('unknown_variable');
    expect(draftViolations({subject: '{{ resetUrl|raw }}', html: null, text: null}, [url])[0].code).toBe('invalid_placeholder');
  });
  it('inserts a complete URL anchor in HTML and a plain token in text', () => {
    expect(variableToken(url, 'html', 'A & B')).toBe('<a href="{{ resetUrl }}">A &amp; B</a>');
    expect(variableToken(url, 'text', 'A')).toBe('{{ resetUrl }}');
    expect(insertAt('abc', 'x', 1, 2)).toBe('axc');
  });
});

describe('Action links', () => {
  it('creates a button only in HTML, preserves text tokens and escapes labels', () => {
    expect(variableToken(url, 'html', 'Open & go', true)).toBe('<a href="{{ resetUrl }}" data-mail-button="true">Open &amp; go</a>');
    expect(variableToken(url, 'text', 'Open', true)).toBe('{{ resetUrl }}');
    expect(linkMarkup('https://example.test/a?x=1&y=2', '<Go>', true)).toBe('<a href="https://example.test/a?x=1&amp;y=2" data-mail-button="true">&lt;Go&gt;</a>');
  });
  it('changes an existing link without changing the URL or label', () => {
    const link = '<a href="{{ resetUrl }}">Reset</a>';
    const source = '<p>' + link + '</p>';
    const found = linkAtSelection(source, 15, 15);
    expect(found?.markup).toBe(link);
    const button = changeLinkPresentation(link, true);
    expect(button).toBe('<a href="{{ resetUrl }}" data-mail-button="true">Reset</a>');
    expect(changeLinkPresentation(button, false)).toBe(link);
    expect(linkAtSelection(source, 0, 0)).toBeNull();
  });
});

describe('Preview isolation', () => {
  it('places a restrictive CSP before the rendered content', () => {
    const source = previewDocument('<p>Draft</p>');
    expect(source).toContain("default-src 'none'");
    expect(source).toContain("img-src 'none'");
    expect(source.endsWith('<p>Draft</p>')).toBe(true);
  });
});

describe('Persistent draft revision', () => {
  it('sends the exact revision with saves and resets, including absent rows', () => {
    expect(JSON.parse(writeDraft({ subject: 'Draft', html: null, text: null }, null))).toEqual({ subject: 'Draft', html: null, text: null, revision: null });
    expect(JSON.parse(writeDraft(null, 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'))).toEqual({ revision: 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa' });
  });
});

describe('Staged mail selection', () => {
  it('does not fetch an empty selection and builds encoded paths', async () => {
    const selection = { mode: 'templates' as const, selected: '', locale: 'en' };
    const fetchDetail = async <T>(): Promise<{ data: T }> => { throw new Error('unexpected fetch'); };
    expect(await readMailSelection(selection, fetchDetail)).toEqual({ ...selection, detail: null, appearance: null });
    expect(selectionPath({ ...selection, selected: 'auth.bo.password_reset' })).toBe('/apibo/mails/templates/auth.bo.password_reset/en');
    expect(selectionPath({ mode: 'appearance', selected: '', locale: 'fr' })).toBe('/apibo/mails/appearance/fr');
  });
  it('stages the successful read and rejects failures without mutating the existing selection', async () => {
    const selection = { mode: 'templates' as const, selected: 'auth.bo.password_reset', locale: 'en' };
    const detail = { id: selection.selected, locale: 'en', revision: 'new', customization: { subject: 'Saved', html: null, text: null } };
    const loaded = await readMailSelection(selection, async <T>() => ({ data: detail as T }));
    expect(loaded.detail).toEqual(detail);
    expect(loaded.appearance).toBeNull();
    await expect(readMailSelection({ ...selection, locale: 'fr' }, async <T>(): Promise<{ data: T }> => { throw new Error('offline'); })).rejects.toThrow('offline');
    expect(loaded.detail).toEqual(detail);
    expect(selection.locale).toBe('en');
  });
  it('localizes the post-write refresh warning with English fallback', () => {
    expect(copy('fr', 'refreshAfterWriteFailed')).toContain('acceptée');
    expect(copy('de', 'refreshAfterWriteFailed')).toBe(copy('en', 'refreshAfterWriteFailed'));
  });
});

describe('Native Mails BO design system', () => {
  it('uses the native panels and form tokens without changing preview isolation', () => {
    const source = readFileSync(new URL('./routes/mails/+page.svelte', import.meta.url), 'utf8');
    expect(source).toContain('bo-panel bo-stack');
    expect(source).toContain('bo-panel-muted');
    expect(source).toContain('bo-label');
    expect(source).toMatch(/<textarea\s+class="bo-control"/);
    expect(source).toMatch(/<input\s+class="bo-control"/);
    expect(source).toMatch(/<input\s+type="checkbox"/);
    expect(source).not.toContain('var(--bo-control-height)');
    expect(source.split('<style>')[1]).not.toMatch(/#[0-9a-f]{3,8}\b/i);
  });
});
