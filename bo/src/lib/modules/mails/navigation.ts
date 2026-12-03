import fr from '../../translations/mails/fr';
import en from '../../translations/mails/en';
import { copy, localeName, templateName } from './presentation';

export const boNavigation = {
  path: '/mails',
  label: { fr: fr.title, en: en.title },
  resource: 'mails',
  action: 'list',
  probe: '/apibo/mails/templates'
} as const;

type OverrideAlert = { kind: 'template'; id: string; locale: string } | { kind: 'appearance'; locale: string };

/** The native BO discovers this provider only when mails.list is authorized. */
export async function boAlerts(check: <T>(path: string) => Promise<T>): Promise<{ id: string; path: string; message: { fr: string; en: string } }[]> {
  const response = await check<{ data: OverrideAlert[] }>('/apibo/mails/alerts');
  return response.data.map((alert) => {
    const message = (language: 'fr' | 'en'): string => {
      const label = alert.kind === 'template' ? templateName(language, alert.id) : '';
      return copy(language, alert.kind === 'template' ? 'alertInvalidTemplate' : 'alertInvalidAppearance')
        .replace(/\{(template|locale)\}/g, (_match, field: string) => field === 'template' ? label : localeName(language, alert.locale));
    };
    return {
      id: 'mails:' + (alert.kind === 'template' ? 'template:' + alert.id : 'appearance') + ':' + alert.locale,
      path: boNavigation.path,
      message: { fr: message('fr'), en: message('en') }
    };
  });
}
