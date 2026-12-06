import { generatedTranslation } from '../../i18n/generated-translations';
import en from '../../translations/mails/en';

export const parts = ['subject', 'html', 'text'] as const;
export type Part = typeof parts[number];
export const appearanceFields = ['headerHtml', 'headerText', 'footerHtml', 'footerText', 'logoUrl', 'logoAlt', 'accentColor', 'backgroundColor'] as const;
export type AppearanceField = typeof appearanceFields[number];
export type Content = Record<Part, string | null>;
export type Appearance = Record<AppearanceField, string | null>;
export type Permissions = Record<'list' | 'appearance:edit' | 'templates:edit' | 'templates:reset' | 'test:send', boolean>;
export type Violation = { code: string; part?: string; variable?: string | null };
export type Variable = { name: string; descriptionKey: string | null; requiredIn: Part[]; kind: 'text' | 'url' | null };
export type TemplateSummary = { id: string; locales: string[]; editable: boolean; variables: string[] };
export type Catalogue = { data: TemplateSummary[]; appearanceLocales: string[]; permissions: Permissions; testSendAvailable: boolean };
export type Detail = { id: string; locale: string; editable: boolean; variables: Variable[]; native: Record<Part, string>; revision: string | null; customization: Content | null; violation: Violation | null };
export type AppearanceDetail = { locale: string; revision: string | null; customization: Appearance | null; effective: Appearance | null; inherited: boolean; violation: Violation | null };
export type CopyKey = Exclude<keyof typeof en, 'errors' | 'permissions' | 'settingMetadata'>;

export function copy(language: string | null, key: CopyKey): string {
  return generatedTranslation(language, 'bo.mails.' + key) ?? en[key];
}
export function errorCopy(language: string | null, code: string): string {
  return generatedTranslation(language, 'bo.mails.errors.' + code) ?? copy(language, 'failure');
}
export function variableDescription(language: string | null, variable: Variable): string {
  return (variable.descriptionKey && generatedTranslation(language, variable.descriptionKey)) || copy(language, 'missingTranslation');
}
export function templateName(language: string | null, id: string): string {
  const owner = id.split('.')[0];
  return generatedTranslation(language, 'bo.' + owner + '.mailTemplates.' + id.slice(owner.length + 1)) ?? id;
}
export function localeName(language: string | null, locale: string): string {
  try {
    return new Intl.DisplayNames([language?.replace(/_/g, '-') || 'en'], { type: 'language' }).of(locale.replace(/_/g, '-')) ?? locale;
  } catch {
    return locale;
  }
}
export function contentDraft(value: Content | null): Content {
  return { subject: value?.subject ?? null, html: value?.html ?? null, text: value?.text ?? null };
}
export function appearanceDraft(value: Appearance | null): Appearance {
  return Object.fromEntries(appearanceFields.map(field => [field, value?.[field] ?? null])) as Appearance;
}
export function insertAt(source: string, value: string, start: number, end: number): string {
  return source.slice(0, start) + value + source.slice(end);
}
export function linkMarkup(href: string, label: string, asButton = false): string {
  const escape = (value: string) => value.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  return '<a href="' + escape(href) + '"' + (asButton ? ' data-mail-button="true"' : '') + '>' + escape(label) + '</a>';
}
export function variableToken(variable: Variable, part: Part, label: string, asButton = false): string {
  const token = '{{ ' + variable.name + ' }}';
  return part === 'html' && variable.kind === 'url' ? linkMarkup(token, label, asButton) : token;
}
/** UI convenience only: the server still parses and validates the whole fragment. */
export function linkAtSelection(source: string, start: number, end: number): {start: number; end: number; markup: string} | null {
  const links = [...source.matchAll(/<a\s+href=(?:"[^"]*"|'[^']*')(?:\s+data-mail-button="true")?\s*>[\s\S]*?<\/a\s*>/gi)];
  for (const match of links) {
    const from = match.index ?? 0;
    const to = from + match[0].length;
    if (start >= from && end <= to && start < to && end > from) return {start: from, end: to, markup: match[0]};
  }
  return null;
}
export function changeLinkPresentation(markup: string, asButton: boolean): string {
  return markup.replace(/^<a\s+href=(?:"[^"]*"|'[^']*')(?:\s+data-mail-button="true")?\s*>/i, opening =>
    opening.replace(/\s+data-mail-button="true"(?=\s*>$)/i, '').replace(/\s*>$/, asButton ? ' data-mail-button="true">' : '>'));
}
/** Advisory checks only; the server parses HTML and enforces the full contract. */
export function draftViolations(draft: Content, variables: Variable[]): Violation[] {
  const problems: Violation[] = [];
  for (const part of parts) {
    const source = draft[part];
    if (source === null) continue;
    const matches = [...source.matchAll(/\{\{\s*([a-zA-Z_][a-zA-Z0-9_]*)\s*\}\}/g)];
    const names = new Set(matches.map(match => match[1]));
    if (/\{\{|\}\}|\{%|%\}|\{#|#\}/.test(source.replace(/\{\{\s*[a-zA-Z_][a-zA-Z0-9_]*\s*\}\}/g, ''))) problems.push({ code: 'invalid_placeholder', part });
    for (const name of names) {
      if (!variables.some(variable => variable.name === name)) problems.push({ code: 'unknown_variable', part, variable: name });
    }
    for (const variable of variables) {
      if (variable.requiredIn.includes(part) && !names.has(variable.name)) problems.push({ code: 'missing_required_variable', part, variable: variable.name });
    }
  }
  return problems;
}
export function sameDraft(a: Content | Appearance, b: Content | Appearance): boolean {
  return JSON.stringify(a) === JSON.stringify(b);
}

export type Preview = {subject: string; html: string; text: string};
/** The sandboxed iframe has no script, external resource or active navigation. */
export function previewDocument(html: string): string {
  return '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; style-src \'unsafe-inline\'; img-src \'none\'; base-uri \'none\'; form-action \'none\'">' + html;
}

/** Only persistent writes carry a revision; previews and test sends keep their original payload. */
export function writeDraft(draft: Content | Appearance | null, revision: string | null): string {
  return JSON.stringify({ ...(draft ?? {}), revision });
}

export type MailSelection = { mode: 'templates' | 'appearance'; selected: string; locale: string };
export type LoadedMailSelection = MailSelection & { detail: Detail | null; appearance: AppearanceDetail | null };
export function selectionPath(selection: MailSelection): string {
  return selection.mode === 'templates'
    ? '/apibo/mails/templates/' + encodeURIComponent(selection.selected) + '/' + encodeURIComponent(selection.locale)
    : '/apibo/mails/appearance/' + encodeURIComponent(selection.locale);
}
/** Stage the read before changing the live selection or clearing its draft. */
export async function readMailSelection(
  selection: MailSelection,
  fetchDetail: <T>(path: string) => Promise<{ data: T }>,
): Promise<LoadedMailSelection> {
  const result: LoadedMailSelection = { ...selection, detail: null, appearance: null };
  if (!selection.locale || (selection.mode === 'templates' && !selection.selected)) return result;
  if (selection.mode === 'templates') result.detail = (await fetchDetail<Detail>(selectionPath(selection))).data;
  else result.appearance = (await fetchDetail<AppearanceDetail>(selectionPath(selection))).data;
  return result;
}
