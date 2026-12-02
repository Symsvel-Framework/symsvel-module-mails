import { describe, expect, it } from 'vitest';
import { copy, errorCopy, contentDraft, appearanceDraft, draftViolations, variableToken, insertAt, type Variable } from './presentation';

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
