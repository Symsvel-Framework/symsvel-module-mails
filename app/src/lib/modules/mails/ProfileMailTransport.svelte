<script lang="ts">
  import { onMount } from 'svelte';
  import { SvelteSet } from 'svelte/reactivity';
  import { appApi } from '../../api/session';
  import { copy, explain, type CopyKey } from './profile-mails';

  type SmtpSummary = { host: string; port: 465 | 587; username: string; hasPassword: true };
  type TransportSummary = SmtpSummary | { provider: string };
  type Provider = { id: string; label: string; fields: { key: string; label: string; type: 'text' | 'password' }[] };
  function smtp(value: TransportSummary | null | undefined): SmtpSummary | null {
    return value && 'host' in value ? value : null;
  }
  function providerId(value: TransportSummary | null | undefined): string {
    return value && 'provider' in value ? value.provider : value ? 'smtp' : 'default';
  }
  type TransportDetail = { configuration: TransportSummary | null; revision: string | null; unreadable: boolean; qualified: boolean; selected: boolean; active: boolean };
  let { language }: { language: string } = $props();
  const t = $derived((key: CopyKey) => copy(language, key));
  let snapshot = $state<TransportDetail | null>(null);
  let providers = $state<Provider[]>([]);
  let choice = $state('default');
  let parameters = $state<Record<string, string>>({});
  let host = $state('');
  let port = $state('587');
  let username = $state('');
  let password = $state('');
  let busy = $state(false);
  let needsRefresh = $state(true);
  let error = $state('');
  let notice = $state('');
  const editable = $derived(snapshot !== null && !needsRefresh && !busy);
  const selectedProvider = $derived(providers.find(item => item.id === choice));
  const storedProvider = $derived(providerId(snapshot?.configuration));
  const available = $derived(choice === 'default' || choice === 'smtp' || selectedProvider !== undefined);
  const storedAvailable = $derived(storedProvider === 'default' || storedProvider === 'smtp' || providers.some(item => item.id === storedProvider));
  const dirty = $derived(snapshot !== null && (choice !== storedProvider ||
    (choice === 'smtp' && (host !== (smtp(snapshot.configuration)?.host ?? '') ||
      port !== String(smtp(snapshot.configuration)?.port ?? 587) ||
      username !== (smtp(snapshot.configuration)?.username ?? '') || password !== '')) ||
    Object.values(parameters).some(value => value !== '')
  ));
  const canSave = $derived(editable && available && choice !== 'default' &&
    (choice === 'smtp' ? Boolean(host.trim() && username && password && ['465', '587'].includes(port)) :
      Boolean(selectedProvider && selectedProvider.fields.every(field => parameters[field.key]))));
  const locale = $derived(language.toLowerCase().startsWith('fr') ? 'fr' : 'en');

  async function fetchProviders(): Promise<Provider[]> {
    const { data } = await appApi<{ data: Provider[] }>('/api/mails/transport/providers?locale=' + locale);
    if (!Array.isArray(data)) throw new Error('Invalid provider catalogue');
    const seen = new SvelteSet<string>();
    return data.map(item => {
      if (!item || !/^[a-z][a-z0-9_-]{0,99}$/.test(item.id) || ['default', 'smtp'].includes(item.id)
        || seen.has(item.id) || typeof item.label !== 'string' || !Array.isArray(item.fields) || item.fields.length > 16) {
        throw new Error('Invalid provider descriptor');
      }
      seen.add(item.id);
      const keys = new SvelteSet<string>();
      return { id: item.id, label: item.label, fields: item.fields.map(field => {
        if (!field || !/^[a-z][a-z0-9_]{0,63}$/.test(field.key) || keys.has(field.key)
          || typeof field.label !== 'string' || !['text', 'password'].includes(field.type)) throw new Error('Invalid field descriptor');
        keys.add(field.key);
        return { key: field.key, label: field.label, type: field.type };
      }) };
    });
  }

  function clearSecrets(): void { password = ''; parameters = {}; }

  function selectProvider(event: Event): void {
    const next = (event.currentTarget as HTMLSelectElement).value;
    if (next === choice) return;
    if (dirty && !window.confirm(t('discard'))) {
      (event.currentTarget as HTMLSelectElement).value = choice;
      return;
    }
    clearSecrets();
    choice = next;
    host = smtp(snapshot?.configuration)?.host ?? '';
    port = String(smtp(snapshot?.configuration)?.port ?? 587);
    username = smtp(snapshot?.configuration)?.username ?? '';
  }

  async function fetchDetail(): Promise<TransportDetail> {
    const { data } = await appApi<{ data: TransportDetail }>('/api/mails/transport');
    if (!data || typeof data.unreadable !== 'boolean'
      || typeof data.qualified !== 'boolean' || typeof data.selected !== 'boolean' || typeof data.active !== 'boolean'
      || (data.active && (!data.qualified || !data.selected))
      || (data.qualified && data.configuration === null)
      || (data.revision !== null && !/^[a-f0-9]{32}$/.test(data.revision))
      || (data.configuration !== null && (
        (!data.configuration || ('provider' in data.configuration
          ? typeof data.configuration.provider !== 'string' || !/^[a-z][a-z0-9_-]{0,99}$/.test(data.configuration.provider) || ['default', 'smtp'].includes(data.configuration.provider)
          : typeof data.configuration.host !== 'string' || ![465, 587].includes(data.configuration.port)
            || typeof data.configuration.username !== 'string' || data.configuration.hasPassword !== true))
        || data.revision === null || data.unreadable
      ))
      || (data.unreadable && data.revision === null)
      || (data.configuration === null && !data.unreadable && data.revision !== null)) {
      throw new Error('Invalid transport response');
    }
    // Explicit projection; never retain an unexpected secret or extra field.
    const value = data.configuration;
    return {
      configuration: value === null ? null : ('provider' in value
        ? { provider: value.provider } : { host: value.host, port: value.port, username: value.username, hasPassword: true }),
      revision: data.revision, unreadable: data.unreadable, qualified: data.qualified, selected: data.selected, active: data.active
    };
  }
  function apply(value: TransportDetail): void {
    snapshot = value;
    choice = providerId(value.configuration);
    host = smtp(value.configuration)?.host ?? '';
    port = String(smtp(value.configuration)?.port ?? 587);
    username = smtp(value.configuration)?.username ?? '';
    clearSecrets();
    needsRefresh = false;
  }
  async function perform(task: () => Promise<void>): Promise<void> {
    if (busy) return;
    busy = true;
    error = '';
    notice = '';
    try { await task(); } catch (cause) { error = explain(language, cause); }
    finally { busy = false; }
  }
  async function refresh(): Promise<void> {
    if (busy || (dirty && !window.confirm(t('discard')))) return;
    clearSecrets();
    await perform(async () => {
      needsRefresh = true;
      providers = await fetchProviders();
      apply(await fetchDetail());
    });
  }
  async function afterWrite(message: CopyKey): Promise<void> {
    notice = t(message);
    try { apply(await fetchDetail()); }
    catch (cause) { error = t('refreshAfterWriteFailed') + ' ' + explain(language, cause); }
  }
  async function save(event: SubmitEvent): Promise<void> {
    event.preventDefault();
    if (!canSave || !snapshot) return;
    const nativeSmtp = choice === 'smtp';
    await perform(async () => {
      const body = JSON.stringify(nativeSmtp
        ? { host: host.trim(), port, username, password, revision: snapshot?.revision }
        : { provider: choice, parameters: Object.fromEntries((selectedProvider?.fields ?? []).map(field => [field.key, parameters[field.key]])), revision: snapshot?.revision });
      // Forget every credential on every attempt, including uncertain responses.
      clearSecrets();
      needsRefresh = true;
      await appApi(nativeSmtp ? '/api/mails/transport' : '/api/mails/transport/provider', { method: 'PUT', body });
      await afterWrite(nativeSmtp ? 'smtpSaved' : 'providerSaved');
    });
  }
  async function reset(): Promise<void> {
    if (!editable || snapshot?.revision == null || !window.confirm(t('confirmSmtpReset'))) return;
    await perform(async () => {
      clearSecrets();
      needsRefresh = true;
      await appApi('/api/mails/transport', { method: 'DELETE', body: JSON.stringify({ revision: snapshot?.revision }) });
      await afterWrite('restored');
    });
  }
  async function transportAction(action: 'test-send' | 'activate' | 'deactivate'): Promise<void> {
    if (!editable || !snapshot?.revision || (action !== 'deactivate' && (dirty || !storedAvailable))) return;
    if (action === 'deactivate' && dirty && !window.confirm(t('discard'))) return;
    if (action === 'test-send' && !snapshot.configuration) return;
    if (action === 'activate' && (!snapshot.qualified || snapshot.active)) return;
    if (action === 'deactivate' && !snapshot.selected) return;
    const message = action === 'test-send' ? 'confirmSmtpTest' : action === 'activate' ? 'confirmSmtpActivate' : 'confirmSmtpDeactivate';
    if (!window.confirm(t(message))) return;
    const revision = snapshot.revision;
    await perform(async () => {
      clearSecrets();
      needsRefresh = true;
      const body = action === 'test-send' ? { revision, locale: language.toLowerCase().startsWith('fr') ? 'fr' : 'en' } : { revision };
      await appApi('/api/mails/transport/' + action, { method: 'POST', body: JSON.stringify(body) });
      await afterWrite(action === 'test-send' ? (storedProvider === 'smtp' ? 'smtpTestAccepted' : 'providerTestAccepted') : action === 'activate' ? 'smtpActivated' : 'smtpDeactivated');
    });
  }
  export function hasUnsavedChanges(): boolean { return dirty; }
  export function isBusy(): boolean { return busy; }
  onMount(() => { void refresh(); return clearSecrets; });
</script>

<section class="mail-transport" data-profile-mail-transport>
  <header>
    <div><h2>{t('transport')}</h2><p>{t('providerIntro')}</p></div>
    <button type="button" disabled={busy} onclick={refresh}>{t('refresh')}</button>
  </header>
  {#if error}<p role="alert">{error}</p>{/if}
  {#if notice}<p role="status">{notice}</p>{/if}
  {#if busy}<p role="status">{t('loading')}</p>{/if}
  {#if snapshot && needsRefresh && !busy}<p role="status">{t('smtpRefreshRequired')}</p>{/if}
  {#if snapshot}
    {#if snapshot.unreadable}<p role="alert">{t('smtpUnreadable')}</p>
    {:else if snapshot.active}<p>{t('smtpActive')}</p>
    {:else if snapshot.selected}<p role="alert">{t('smtpStale')}</p>
    {:else if snapshot.qualified}<p>{t('smtpQualified')}</p>
    {:else if snapshot.configuration}<p>{t('smtpStored')}</p>
    {:else}<p>{t('smtpAbsent')}</p>{/if}
    {#if !snapshot.selected}<p>{t('platformTransportDefault')}</p>{/if}
    <label for="app-mail-provider">{t('transportChoice')}</label>
    <select id="app-mail-provider" value={choice} onchange={selectProvider} disabled={!editable}>
      <option value="default">{t('platformTransportDefault')}</option>
      <option value="smtp">{t('individualSmtp')}</option>
      {#each providers as provider (provider.id)}
        <option value={provider.id}>{provider.label}</option>
      {/each}
      {#if !available}<option value={choice} disabled>{t('providerUnavailable')}</option>{/if}
    </select>
    {#if !storedAvailable}<p role="alert">{t('providerUnavailable')}</p>{/if}
    <form onsubmit={save}>
      {#if choice === 'smtp'}
      <label for="app-smtp-host">{t('smtpHost')}</label>
      <input id="app-smtp-host" type="text" autocomplete="off" spellcheck={false} autocapitalize="off" maxlength="253" bind:value={host} disabled={!editable} required />
      <label for="app-smtp-port">{t('smtpPort')}</label>
      <select id="app-smtp-port" bind:value={port} disabled={!editable}>
        <option value="465">{t('smtpImplicitTls')}</option>
        <option value="587">{t('smtpStartTls')}</option>
      </select>
      <label for="app-smtp-username">{t('smtpUsername')}</label>
      <input id="app-smtp-username" type="text" autocomplete="off" spellcheck={false} autocapitalize="off" maxlength="320" bind:value={username} disabled={!editable} required />
      <label for="app-smtp-password">{t('smtpPassword')}</label>
      <input id="app-smtp-password" type="password" autocomplete="new-password" maxlength="1024" bind:value={password} disabled={!editable} required />
      <small>{t('smtpPasswordHint')}</small>
      {:else if selectedProvider}
        {#each selectedProvider.fields as field (field.key)}
          <label for={'app-mail-provider-' + field.key}>{field.label}</label>
          <input id={'app-mail-provider-' + field.key} type={field.type} autocomplete={field.type === 'password' ? 'new-password' : 'off'}
            spellcheck={false} autocapitalize="off" maxlength="1024" value={parameters[field.key] ?? ''}
            oninput={event => { parameters[field.key] = event.currentTarget.value; }} disabled={!editable} required />
        {/each}
        {#if selectedProvider.fields.length > 0}<small>{t('providerSecretHint')}</small>{/if}
      {/if}
      <div class="actions">
        {#if choice !== 'default'}<button type="submit" disabled={!canSave}>{t('save')}</button>{/if}
        <button type="button" disabled={!editable || snapshot.revision === null} onclick={reset}>{t('reset')}</button>
      </div>
    </form>
    {#if snapshot.revision !== null}
      <div class="actions">
        {#if snapshot.configuration}
          <button type="button" disabled={!editable || dirty || !storedAvailable} onclick={() => transportAction('test-send')}>{t(storedProvider === 'smtp' ? 'smtpTest' : 'providerTest')}</button>
          <button type="button" disabled={!editable || dirty || !storedAvailable || !snapshot.qualified || snapshot.active} onclick={() => transportAction('activate')}>{t('smtpActivate')}</button>
        {/if}
        {#if snapshot.selected}
          <button type="button" disabled={!editable} onclick={() => transportAction('deactivate')}>{t('smtpDeactivate')}</button>
        {/if}
      </div>
    {/if}
  {/if}
</section>

<style>
  .mail-transport { display: grid; gap: 1rem; min-width: 0; }
  header { display: flex; flex-wrap: wrap; align-items: flex-start; justify-content: space-between; gap: 1rem; }
  h2, p { margin: 0; }
  form { display: grid; gap: .6rem; }
  label { font-weight: 600; }
  input, select { width: 100%; box-sizing: border-box; padding: .65rem; border: 1px solid #ccd4df; border-radius: .5rem; font: inherit; }
  button { font: inherit; padding: .65rem .9rem; border-radius: .5rem; border: 1px solid currentColor; cursor: pointer; }
  button:disabled { opacity: .55; cursor: default; }
  .actions { display: flex; flex-wrap: wrap; gap: .5rem; }
  small { opacity: .8; }
  [role='alert'] { color: #b42318; overflow-wrap: anywhere; }
</style>
