import fr from '../../translations/mails/fr';
import en from '../../translations/mails/en';

export const boNavigation = {
  path: '/mails',
  label: { fr: fr.title, en: en.title },
  resource: 'mails',
  action: 'list',
  probe: '/apibo/mails/templates'
} as const;
