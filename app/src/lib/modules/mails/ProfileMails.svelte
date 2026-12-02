<script lang="ts">
  import { onMount } from 'svelte';
  import { appApi } from '../../api/session';
  import { copy, explain, normalizeSender, sameSender, senderDraft, senderPayload, loadMailCatalogue,
    type CopyKey, type AppMailCatalogue, type SenderDetail } from './profile-mails';

  let { language, catalogue: initialCatalogue = null }: { language: string; catalogue?: AppMailCatalogue | null } = $props();
  const t = $derived((key: CopyKey) => copy(language, key));
  let catalogue = $state<AppMailCatalogue | null>(null);
  let snapshot = $state<SenderDetail | null>(null);
  let email = $state('');
  let name = $state('');
  let code = $state('');
  let busy = $state(false);
  let needsRefresh = $state(true);
  let error = $state('');
  let notice = $state('');
  const draft = $derived(normalizeSender(email, name));
  const dirty = $derived(snapshot !== null && !sameSender(draft, senderDraft(snapshot.customization)));
  const editable = $derived(catalogue !== null && snapshot !== null && !needsRefresh && !busy);
  const canVerify = $derived(editable && !dirty && snapshot?.revision != null && snapshot.customization?.email != null && !snapshot.verified);

  function apply(value: SenderDetail): void {
    snapshot = value;
    email = value.customization?.email ?? '';
    name = value.customization?.name ?? '';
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
  async function refresh(useInitial = false): Promise<void> {
    if (busy || (dirty && !window.confirm(t('discard')))) return;
    await perform(async () => {
      needsRefresh = true;
      const next = useInitial && initialCatalogue ? initialCatalogue : await loadMailCatalogue();
      if (!next) {
        catalogue = null;
        error = t('failure');
        return;
      }
      const result = await appApi<{ data: SenderDetail }>('/api/mails/sender');
      catalogue = next;
      apply(result.data);
    });
  }
  async function afterWrite(message: CopyKey): Promise<void> {
    notice = t(message);
    needsRefresh = true;
    try {
      apply((await appApi<{ data: SenderDetail }>('/api/mails/sender')).data);
    } catch (cause) {
      error = t('refreshAfterWriteFailed') + ' ' + explain(language, cause);
    }
  }
  async function save(event: SubmitEvent): Promise<void> {
    event.preventDefault();
    if (!editable || !dirty || !snapshot) return;
    const revision = snapshot.revision;
    await perform(async () => {
      await appApi('/api/mails/sender', { method: 'PUT', body: senderPayload(draft, revision) });
      code = '';
      await afterWrite('saved');
    });
  }
  async function reset(): Promise<void> {
    if (!editable || !snapshot || snapshot.revision === null || !window.confirm(t('confirmReset'))) return;
    const revision = snapshot.revision;
    await perform(async () => {
      await appApi('/api/mails/sender', { method: 'DELETE', body: senderPayload(null, revision) });
      code = '';
      await afterWrite('restored');
    });
  }
  async function verify(): Promise<void> {
    if (!canVerify || !snapshot?.revision) return;
    const revision = snapshot.revision;
    await perform(async () => {
      // Issuance changes the revision even when delivery fails.
      needsRefresh = true;
      code = '';
      try {
        const response = await appApi<{ status: 'accepted' | 'already_verified' }>('/api/mails/sender/verification', {
          method: 'POST', body: JSON.stringify({ revision, locale: language.toLowerCase().startsWith('fr') ? 'fr' : 'en' })
        });
        await afterWrite(response.status === 'accepted' ? 'verificationAccepted' : 'alreadyVerified');
      } catch (cause) {
        error = t('verificationRequestFailed') + ' ' + explain(language, cause);
      }
    });
  }
  async function confirm(event: SubmitEvent): Promise<void> {
    event.preventDefault();
    const value = code.trim();
    if (!canVerify || !/^[A-Za-z0-9_-]{43}$/.test(value)) return;
    await perform(async () => {
      // No automatic retry of a possibly accepted one-time confirmation.
      needsRefresh = true;
      try {
        await appApi('/api/mails/sender/verification/confirm', { method: 'POST', body: JSON.stringify({ code: value }) });
        code = '';
        await afterWrite('verifiedNotice');
      } catch (cause) {
        error = explain(language, cause);
      }
    });
  }
  // Public lifecycle contract for the profile tab; no draft leaves this component.
  export function hasUnsavedChanges(): boolean { return dirty; }
  export function isBusy(): boolean { return busy; }
  onMount(() => { void refresh(true); });
</script>

<section class="mail-preferences" data-profile-mails>
  <header>
    <div><h2>{t('sender')}</h2><p>{t('senderIntro')}</p></div>
    <button type="button" disabled={busy} onclick={() => refresh()}>{t('refresh')}</button>
  </header>
  {#if error}<p role="alert">{error}</p>{/if}
  {#if notice}<p role="status">{notice}</p>{/if}
  {#if busy}<p role="status">{t('loading')}</p>{/if}
  {#if snapshot && needsRefresh && !busy}<p role="status">{t('refreshRequired')}</p>{/if}
  {#if snapshot}
    <form class="sender-form" onsubmit={save}>
      <label for="app-mail-sender-email">{t('senderEmail')}</label>
      <input id="app-mail-sender-email" type="email" autocomplete="off" maxlength="254" bind:value={email} disabled={!editable} />
      <small>{t('senderEmailHint')}</small>
      <label for="app-mail-sender-name">{t('senderName')}</label>
      <input id="app-mail-sender-name" type="text" autocomplete="off" maxlength="190" bind:value={name} disabled={!editable} />
      <small>{t('senderNameHint')}</small>
      <p>{snapshot.customization?.email == null ? t('platformAddress') : snapshot.verified ? t('verified') : t('unverified')}</p>
      <div class="actions">
        <button type="submit" disabled={!editable || !dirty}>{t('save')}</button>
        <button type="button" disabled={!editable || snapshot.revision === null} onclick={reset}>{t('reset')}</button>
      </div>
    </form>
    {#if snapshot.customization?.email && !snapshot.verified}
      <div class="verify-form">
        <button type="button" disabled={!canVerify} onclick={verify}>{t('verify')}</button>
        <form class="sender-form" onsubmit={confirm}>
          <label for="app-mail-verification-code">{t('verificationCode')}</label>
          <input id="app-mail-verification-code" type="text" autocomplete="off" spellcheck={false} autocapitalize="off" maxlength="43" bind:value={code} disabled={!canVerify} />
          <button type="submit" disabled={!canVerify || !/^[A-Za-z0-9_-]{43}$/.test(code.trim())}>{t('confirmVerification')}</button>
        </form>
      </div>
    {/if}
    {#if catalogue}<p>{catalogue.customTransportEnabled ? t('customTransportAllowed') : t('platformTransport')}</p>{/if}
  {/if}
</section>

<style>
  .mail-preferences { min-width: 0; display: grid; gap: 1rem; }
  header { display: flex; flex-wrap: wrap; align-items: flex-start; justify-content: space-between; gap: 1rem; }
  h2, p { margin: 0; }
  .sender-form { display: grid; gap: .6rem; }
  label { font-weight: 600; }
  input { width: 100%; box-sizing: border-box; padding: .65rem; border: 1px solid #ccd4df; border-radius: .5rem; font: inherit; }
  small { opacity: .8; }
  button { font: inherit; padding: .65rem .9rem; border-radius: .5rem; border: 1px solid currentColor; cursor: pointer; }
  button:disabled { opacity: .55; cursor: default; }
  .actions { display: flex; flex-wrap: wrap; gap: .5rem; }
  .verify-form { display: grid; gap: .8rem; border-top: 1px solid #ccd4df; padding-top: 1rem; }
  [role='alert'] { color: #b42318; overflow-wrap: anywhere; }
</style>
