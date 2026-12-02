import { generatedTranslation } from '../../i18n/generated-translations';
import { ApiError } from '../../api/client';
import { appApi } from '../../api/session';
import en from '../../translations/mails/en';

export type CopyKey = Exclude<keyof typeof en, 'errors'>;
export type SenderDraft = { email: string | null; name: string | null };
export type SenderDetail = { customization: SenderDraft | null; revision: string | null; verified: boolean };
export type AppMailCatalogue = {
  data: { id: string; locales: string[]; editable: boolean; variables: string[] }[];
  appearanceLocales: string[];
  customTransportEnabled: boolean;
};

export function copy(language: string, key: CopyKey): string {
  return generatedTranslation(language, 'app.mails.' + key) ?? en[key];
}
export function explain(language: string, cause: unknown): string {
  if (cause instanceof ApiError && cause.code) {
    return generatedTranslation(language, 'app.mails.errors.' + cause.code) ?? copy(language, 'failure');
  }
  return copy(language, 'failure');
}

export function senderDraft(value: SenderDraft | null): SenderDraft {
  return { email: value?.email ?? null, name: value?.name ?? null };
}

export function normalizeSender(email: string, name: string): SenderDraft {
  return { email: email.trim() || null, name: name.trim() || null };
}

export function sameSender(a: SenderDraft, b: SenderDraft): boolean {
  return a.email === b.email && a.name === b.name;
}

export function senderPayload(draft: SenderDraft | null, revision: string | null): string {
  return JSON.stringify({ ...(draft ?? {}), revision });
}

/** Fail closed: only a successful native catalogue read exposes the tab. */
export async function loadMailCatalogue(): Promise<AppMailCatalogue | null> {
  try {
    const data = await appApi<AppMailCatalogue>('/api/mails/templates');
    if (!Array.isArray(data.data) || !Array.isArray(data.appearanceLocales)
      || typeof data.customTransportEnabled !== 'boolean') return null;
    return data;
  } catch {
    return null;
  }
}
