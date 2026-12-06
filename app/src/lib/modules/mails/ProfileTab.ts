import ProfileMailTab from './ProfileMailTab.svelte';
import { copy, loadMailCatalogue } from './profile-mails';

/** Optional profile extension. Its availability is never inferred from installation alone. */
export default {
  id: 'mails',
  title: (language: string): string => copy(language, 'title'),
  available: async (): Promise<boolean> => (await loadMailCatalogue()) !== null,
  component: ProfileMailTab
};
