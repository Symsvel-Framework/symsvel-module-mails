<script lang="ts">
  import { onMount } from 'svelte';
  import { appApi } from '../../api/session';
  import { copy, explain, type CopyKey } from './profile-mails';

  type TransportSummary = { host: string; port: 465 | 587; username: string; hasPassword: true };
  type TransportDetail = { configuration: TransportSummary | null; revision: string | null; unreadable: boolean; qualified: boolean; selected: boolean; active: boolean };
  let { language }: { language: string } = $props();
  const t = $derived((key: CopyKey) => copy(language, key));
  let snapshot = $state<TransportDetail | null>(null);
  let host = $state('');
  let port = $state('587');
  let username = $state('');
  let password = $state('');
  let busy = $state(false);
  let needsRefresh = $state(true);
  let error = $state('');
  let notice = $state('');
  const editable = $derived(snapshot !== null && !needsRefresh && !busy);
  const dirty = $derived(snapshot !== null && (
    host !== (snapshot.configuration?.host ?? '') ||
    port !== String(snapshot.configuration?.port ?? 587) ||
    username !== (snapshot.configuration?.username ?? '') ||
    password !== ''
  ));

  async function fetchDetail(): Promise<TransportDetail> {
    const { data } = await appApi<{ data: TransportDetail }>('/api/mails/transport');
    if (!data || typeof data.unreadable !== 'boolean'
      || typeof data.qualified !== 'boolean' || typeof data.selected !== 'boolean' || typeof data.active !== 'boolean'
      || (data.active && (!data.qualified || !data.selected))
      || (data.qualified && data.configuration === null)
      || (data.revision !== null && !/^[a-f0-9]{32}$/.test(data.revision))
      || (data.configuration !== null && (
        typeof data.configuration?.host !== 'string'
        || ![465, 587].includes(data.configuration.port)
        || typeof data.configuration.username !== 'string'
        || data.configuration.hasPassword !== true
        || data.revision === null || data.unreadable
      ))
      || (data.unreadable && data.revision === null)
      || (data.configuration === null && !data.unreadable && data.revision !== null)) {
      throw new Error('Invalid transport response');
    }
    // Explicit projection; never retain an unexpected secret or extra field.
    const value = data.configuration;
    return {
      configuration: value === null ? null : { host: value.host, port: value.port, username: value.username, hasPassword: true },
      revision: data.revision, unreadable: data.unreadable, qualified: data.qualified, selected: data.selected, active: data.active
    };
  }
  function apply(value: TransportDetail): void {
    snapshot = value;
    host = value.configuration?.host ?? '';
    port = String(value.configuration?.port ?? 587);
    username = value.configuration?.username ?? '';
    password = '';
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
    password = '';
    await perform(async () => {
      needsRefresh = true;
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
    if (!editable || !snapshot || !host.trim() || !username || !password || !['465', '587'].includes(port)) return;
    await perform(async () => {
      const body = JSON.stringify({ host: host.trim(), port, username, password, revision: snapshot?.revision });
      // Forget the credential on every attempt, including an uncertain response.
      password = '';
      needsRefresh = true;
      await appApi('/api/mails/transport', { method: 'PUT', body });
      await afterWrite('smtpSaved');
    });
  }
  async function reset(): Promise<void> {
    if (!editable || snapshot?.revision == null || !window.confirm(t('confirmSmtpReset'))) return;
    await perform(async () => {
      password = '';
      needsRefresh = true;
      await appApi('/api/mails/transport', { method: 'DELETE', body: JSON.stringify({ revision: snapshot?.revision }) });
      await afterWrite('restored');
    });
  }
  async function transportAction(action: 'test-send' | 'activate' | 'deactivate'): Promise<void> {
    if (!editable || dirty || !snapshot?.revision) return;
    if (action === 'test-send' && !snapshot.configuration) return;
    if (action === 'activate' && (!snapshot.qualified || snapshot.active)) return;
    if (action === 'deactivate' && !snapshot.selected) return;
    const message = action === 'test-send' ? 'confirmSmtpTest' : action === 'activate' ? 'confirmSmtpActivate' : 'confirmSmtpDeactivate';
    if (!window.confirm(t(message))) return;
    const revision = snapshot.revision;
    await perform(async () => {
      needsRefresh = true;
      const body = action === 'test-send' ? { revision, locale: language.toLowerCase().startsWith('fr') ? 'fr' : 'en' } : { revision };
      await appApi('/api/mails/transport/' + action, { method: 'POST', body: JSON.stringify(body) });
      await afterWrite(action === 'test-send' ? 'smtpTestAccepted' : action === 'activate' ? 'smtpActivated' : 'smtpDeactivated');
    });
  }
  export function hasUnsavedChanges(): boolean { return dirty; }
  export function isBusy(): boolean { return busy; }
  onMount(() => { void refresh(); return () => { password = ''; }; });
</script>

<section class="mail-transport" data-profile-mail-transport>
  <header>
    <div><h2>{t('transport')}</h2><p>{t('smtpIntro')}</p></div>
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
    <form onsubmit={save}>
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
      <div class="actions">
        <button type="submit" disabled={!editable || !host.trim() || !username || !password}>{t('save')}</button>
        <button type="button" disabled={!editable || snapshot.revision === null} onclick={reset}>{t('reset')}</button>
      </div>
    </form>
    {#if snapshot.revision !== null}
      <div class="actions">
        {#if snapshot.configuration}
          <button type="button" disabled={!editable || dirty} onclick={() => transportAction('test-send')}>{t('smtpTest')}</button>
          <button type="button" disabled={!editable || dirty || !snapshot.qualified || snapshot.active} onclick={() => transportAction('activate')}>{t('smtpActivate')}</button>
        {/if}
        {#if snapshot.selected}
          <button type="button" disabled={!editable || dirty} onclick={() => transportAction('deactivate')}>{t('smtpDeactivate')}</button>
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
