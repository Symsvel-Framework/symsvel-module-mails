<script lang="ts">
  import { onMount } from 'svelte';
  import ProfileMails from './ProfileMails.svelte';
  import ProfileMailAppearance from './ProfileMailAppearance.svelte';
  import ProfileMailTemplates from './ProfileMailTemplates.svelte';
  import ProfileMailTransport from './ProfileMailTransport.svelte';
  import { copy, loadMailCatalogue } from './profile-mails';

  let { language }: { language: string } = $props();
  type Section = 'sender' | 'appearance' | 'templates' | 'transport';
  let transportAllowed = $state(false);
  let contentAllowed = $state(false);
  let ready = $state(false);
  const sections = $derived<Section[]>([
    ...(contentAllowed || transportAllowed ? ['sender' as const] : []),
    ...(contentAllowed ? ['appearance' as const, 'templates' as const] : []),
    ...(transportAllowed ? ['transport' as const] : [])
  ]);
  let section = $state<Section>('sender');
  let sender = $state<ReturnType<typeof ProfileMails>>();
  let appearance = $state<ReturnType<typeof ProfileMailAppearance>>();
  let templates = $state<ReturnType<typeof ProfileMailTemplates>>();
  let transport = $state<ReturnType<typeof ProfileMailTransport>>();
  const current = $derived(section === 'sender' ? sender : section === 'appearance' ? appearance : section === 'templates' ? templates : transport);
  const busy = $derived(current?.isBusy() ?? false);

  export function hasUnsavedChanges(): boolean {
    return current?.hasUnsavedChanges() ?? false;
  }
  export function isBusy(): boolean {
    return current?.isBusy() ?? false;
  }

  /** The profile host must invoke this before internal navigation away. */
  export function canLeave(): boolean {
    if (isBusy()) return false;
    return !hasUnsavedChanges() || window.confirm(copy(language, 'discard'));
  }

  function select(next: Section): void {
    if (next !== section && sections.includes(next) && canLeave()) section = next;
  }

  onMount(() => {
    let mounted = true;
    void loadMailCatalogue().then(catalogue => {
      if (mounted) {
        transportAllowed = catalogue?.customTransportEnabled === true;
        contentAllowed = (catalogue?.appearanceLocales.length ?? 0) > 0;
        ready = true;
      }
    });
    const beforeUnload = (event: BeforeUnloadEvent): void => {
      if (hasUnsavedChanges() || isBusy()) {
        event.preventDefault();
        event.returnValue = '';
      }
    };
    window.addEventListener('beforeunload', beforeUnload);
    return () => { mounted = false; window.removeEventListener('beforeunload', beforeUnload); };
  });
</script>

<section class="profile-mail-tab" data-profile-mail-tab>
  <h2>{copy(language, 'profileHeading')}</h2>
  <p>{copy(language, 'profileIntro')}</p>
  <nav aria-label={copy(language, 'profileSections')}>
    {#each sections as item (item)}
      <button type="button" aria-pressed={section === item} disabled={busy} onclick={() => select(item)}>
        {copy(language, item)}
      </button>
    {/each}
  </nav>
  {#if busy}<p role="status">{copy(language, 'operationPending')}</p>{/if}
  {#if !ready}
    <p role="status">{copy(language, 'loading')}</p>
  {:else if sections.length === 0}
    <p role="alert">{copy(language, 'failure')}</p>
  {:else if section === 'sender'}
    <ProfileMails bind:this={sender} {language} />
  {:else if section === 'appearance'}
    <ProfileMailAppearance bind:this={appearance} {language} />
  {:else if section === 'templates'}
    <ProfileMailTemplates bind:this={templates} {language} />
  {:else if transportAllowed}
    <ProfileMailTransport bind:this={transport} {language} />
  {/if}
</section>

<style>
  .profile-mail-tab { display: grid; gap: 1rem; min-width: 0; }
  h2, p { margin: 0; }
  nav { display: flex; flex-wrap: wrap; gap: .5rem; border-bottom: 1px solid #ccd4df; padding-bottom: .75rem; }
  button { font: inherit; padding: .6rem .85rem; border: 1px solid currentColor; border-radius: .5rem; cursor: pointer; }
  button[aria-pressed='true'] { background: #e2e8f0; color: #1e293b; font-weight: 650; }
  button:disabled { opacity: .55; cursor: default; }
</style>
