<script lang="ts">
  import { onMount } from 'svelte';
  import { appApi } from '../../api/session';
  import { explain, loadMailCatalogue, type AppMailCatalogue } from './profile-mails';
  import VisualMailEditor from './VisualMailEditor.svelte';
  import { appearanceFields, appearanceDraft, sameDraft, writeDraft, copy, errorCopy, localeName, previewDocument, linkMarkup,
    type Appearance, type AppearanceDetail, type CopyKey, type Preview } from './presentation';

  let { language }: { language: string } = $props();
  const t = $derived((key: CopyKey) => copy(language, key));
  let catalogue = $state<AppMailCatalogue | null>(null);
  let locale = $state('');
  let detail = $state<AppearanceDetail | null>(null);
  let draft = $state<Appearance>(appearanceDraft(null));
  let busy = $state(false);
  let needsRefresh = $state(true);
  let error = $state('');
  let notice = $state('');
  let preview = $state<Preview | null>(null);
  let previewKey = $state('');
  let htmlField = $state<'headerHtml' | 'footerHtml'>('headerHtml');
  let headerEditor = $state<ReturnType<typeof VisualMailEditor>>();
  let footerEditor = $state<ReturnType<typeof VisualMailEditor>>();
  let sourceMode = $state(false);
  let linkLabel = $state('');
  let linkUrl = $state('');
  let linkAsButton = $state(false);
  const currentPreviewKey = $derived(JSON.stringify([locale, draft]));
  const displayedPreview = $derived(!needsRefresh && previewKey === currentPreviewKey ? preview : null);
  const editable = $derived(catalogue !== null && detail !== null && !needsRefresh && !busy);
  const dirty = $derived(detail !== null && !sameDraft(draft, appearanceDraft(detail.customization)));

  function path(lang = locale): string { return '/api/mails/appearance/' + encodeURIComponent(lang); }
  function discard(): boolean { return !dirty || window.confirm(t('discard')); }
  function apply(lang: string, value: AppearanceDetail): void {
    locale = lang;
    detail = value;
    draft = appearanceDraft(value.customization);
    sourceMode = false;
    htmlField = 'headerHtml';
    linkLabel = '';
    linkUrl = '';
    linkAsButton = false;
    preview = null;
    previewKey = '';
  }
  async function perform(task: () => Promise<void>): Promise<void> {
    if (busy) return;
    busy = true;
    error = '';
    notice = '';
    try { await task(); } catch (cause) { error = explain(language, cause); }
    finally { busy = false; }
  }
  async function fetchDetail(lang: string): Promise<AppearanceDetail> {
    return (await appApi<{ data: AppearanceDetail }>(path(lang))).data;
  }
  async function reload(): Promise<void> {
    if (busy || !discard()) return;
    await perform(async () => {
      needsRefresh = true;
      const next = await loadMailCatalogue();
      if (!next || !next.appearanceLocales.length) { error = t('failure'); return; }
      const preferred = language.toLowerCase().split(/[-_]/)[0];
      const lang = next.appearanceLocales.includes(locale) ? locale : next.appearanceLocales.includes(preferred) ? preferred
        : next.appearanceLocales.includes('en') ? 'en' : next.appearanceLocales[0];
      const value = await fetchDetail(lang);
      catalogue = next;
      apply(lang, value);
      needsRefresh = false;
    });
  }
  async function select(lang: string): Promise<void> {
    if (busy || needsRefresh || !discard()) return;
    await perform(async () => { apply(lang, await fetchDetail(lang)); });
  }
  function format(tag: 'p' | 'strong' | 'em' | 'u' | 'ul' | 'ol'): void {
    if (!editable || sourceMode) return;
    const editor = htmlField === 'headerHtml' ? headerEditor : footerEditor;
    error = editor?.format(tag) ? '' : t('visualSelection');
  }
  function addLink(): void {
    if (!editable || sourceMode || !linkLabel.trim() || !linkUrl.trim()) return;
    const editor = htmlField === 'headerHtml' ? headerEditor : footerEditor;
    if (!editor?.insertMarkup(linkMarkup(linkUrl.trim(), linkLabel.trim(), linkAsButton))) {
      error = t('visualSelection');
      return;
    }
    error = '';
    linkLabel = '';
    linkUrl = '';
  }
  function convertLink(asButton: boolean): void {
    if (!editable || sourceMode) return;
    const editor = htmlField === 'headerHtml' ? headerEditor : footerEditor;
    error = editor?.convertLink(asButton) ? '' : t('selectLink');
  }
  async function afterWrite(message: CopyKey): Promise<void> {
    notice = t(message);
    needsRefresh = true;
    try { apply(locale, await fetchDetail(locale)); needsRefresh = false; }
    catch (cause) { error = t('refreshAfterWriteFailed') + ' ' + explain(language, cause); }
  }
  async function save(): Promise<void> {
    if (!editable || !dirty || !detail) return;
    const revision = detail.revision;
    await perform(async () => {
      await appApi(path(), { method: 'PUT', body: writeDraft(draft, revision) });
      await afterWrite('saved');
    });
  }
  async function reset(): Promise<void> {
    if (!editable || !detail || !window.confirm(t('confirmAppearanceReset'))) return;
    const revision = detail.revision;
    await perform(async () => {
      await appApi(path(), { method: 'DELETE', body: writeDraft(null, revision) });
      await afterWrite('restored');
    });
  }
  async function showPreview(): Promise<void> {
    if (!editable) return;
    await perform(async () => {
      preview = null;
      const key = currentPreviewKey;
      preview = (await appApi<{ data: Preview }>(path() + '/preview', { method: 'POST', body: JSON.stringify(draft) })).data;
      previewKey = key;
    });
  }
  async function sendTest(): Promise<void> {
    if (!editable || !displayedPreview || !window.confirm(t('confirmTestSend'))) return;
    await perform(async () => {
      await appApi(path() + '/test-send', { method: 'POST', body: JSON.stringify(draft) });
      notice = t('testAccepted');
    });
  }
  // Public lifecycle contract for the profile tab; no draft leaves this component.
  export function hasUnsavedChanges(): boolean { return dirty; }
  export function isBusy(): boolean { return busy; }
  onMount(() => { void reload(); });
</script>

<section class="appearance-panel" data-profile-mail-appearance>
  <header><h2>{t('appearance')}</h2><button type="button" disabled={busy} onclick={reload}>{t('refresh')}</button></header>
  {#if error}<p role="alert">{error}</p>{/if}
  {#if notice}<p role="status">{notice}</p>{/if}
  {#if busy}<p role="status">{t('loading')}</p>{/if}
  {#if detail && needsRefresh && !busy}<p role="status">{t('refreshRequired')}</p>{/if}
  {#if catalogue}
    <label for="app-mail-appearance-locale">{t('locale')}</label>
    <select id="app-mail-appearance-locale" value={locale} disabled={busy || needsRefresh} onchange={event => {
      const value = event.currentTarget.value;
      event.currentTarget.value = locale;
      void select(value);
    }}>
      {#each catalogue.appearanceLocales as item (item)}<option value={item}>{localeName(language, item)}</option>{/each}
    </select>
  {/if}
  {#if detail}
    {#if detail.inherited}<p>{t('inherited')}</p>{:else if !detail.effective}<p>{t('noAppearance')}</p>{/if}
    {#if detail.violation}<p role="alert">{t('incompatible')} {errorCopy(language, detail.violation.code)}</p>{/if}
    <p>{t('appearanceHint')}</p>
    <div class="toolbar">
      <button type="button" disabled={!editable} onclick={() => sourceMode = !sourceMode}>{sourceMode ? t('visualMode') : t('sourceMode')}</button>
      {#if !sourceMode}
        <label for="appearance-html-target">{t('selectPart')}</label>
        <select id="appearance-html-target" bind:value={htmlField} disabled={!editable}><option value="headerHtml">{t('headerHtml')}</option><option value="footerHtml">{t('footerHtml')}</option></select>
        {#each [['p','formatParagraph'], ['strong','formatBold'], ['em','formatItalic'], ['u','formatUnderline'], ['ul','formatList'], ['ol','formatOrderedList']] as [tag, key] (tag)}
          <button type="button" disabled={!editable} onclick={() => format(tag as 'p' | 'strong' | 'em' | 'u' | 'ul' | 'ol')}>{t(key as CopyKey)}</button>
        {/each}
        <button type="button" disabled={!editable} onclick={() => convertLink(true)}>{t('convertButton')}</button>
        <button type="button" disabled={!editable} onclick={() => convertLink(false)}>{t('convertLink')}</button>
      {/if}
    </div>
    {#if !sourceMode}
      <div class="link-fields">
        <label for="appearance-link-label">{t('linkLabel')}</label><input id="appearance-link-label" bind:value={linkLabel} disabled={!editable} />
        <label for="appearance-link-url">{t('linkUrl')}</label><input id="appearance-link-url" bind:value={linkUrl} disabled={!editable} />
        <label><input type="checkbox" bind:checked={linkAsButton} disabled={!editable} /> {t('asButton')}</label>
        <button type="button" disabled={!editable || !linkLabel.trim() || !linkUrl.trim()} onclick={addLink}>{t('insertLink')}</button>
      </div>
    {/if}
    <div class="fields">
      {#each appearanceFields as field (field)}
        <div class="field">
          <label for={'appearance-' + field}>{t(field)}</label>
          {#if field === 'headerHtml' && !sourceMode}
            <VisualMailEditor bind:this={headerEditor} editorId={'appearance-' + field} label={t(field)} source={draft[field] ?? ''} {language} disabled={!editable} onChange={value => draft[field] = value || null} onFocus={() => htmlField = 'headerHtml'} />
          {:else if field === 'footerHtml' && !sourceMode}
            <VisualMailEditor bind:this={footerEditor} editorId={'appearance-' + field} label={t(field)} source={draft[field] ?? ''} {language} disabled={!editable} onChange={value => draft[field] = value || null} onFocus={() => htmlField = 'footerHtml'} />
          {:else if field.endsWith('Html') || field.endsWith('Text')}
            <textarea id={'appearance-' + field} rows="4" value={draft[field] ?? ''} placeholder={detail.inherited ? detail.effective?.[field] ?? '' : ''} oninput={event => draft[field] = event.currentTarget.value || null} readonly={!editable}></textarea>
          {:else}
            <input id={'appearance-' + field} value={draft[field] ?? ''} placeholder={detail.inherited ? detail.effective?.[field] ?? '' : ''} oninput={event => draft[field] = event.currentTarget.value || null} readonly={!editable} />
          {/if}
          {#if draft[field] !== null}<button type="button" disabled={!editable} onclick={() => draft[field] = null}>{t('clearField')}</button>{/if}
        </div>
      {/each}
    </div>
    <div class="toolbar">
      {#if detail.customization !== null}<button type="button" disabled={!editable} onclick={reset}>{t('reset')}</button>{/if}
      <button type="button" disabled={!editable} onclick={showPreview}>{t('preview')}</button>
      <button type="button" disabled={!editable || !dirty} onclick={save}>{t('save')}</button>
    </div>
    {#if displayedPreview}
      <section class="field">
        <h3>{t('preview')}</h3><p>{t('previewHint')}</p>
        <strong>{t('subject')} : {displayedPreview.subject}</strong>
        <div inert><iframe title={t('preview')} sandbox="" referrerpolicy="no-referrer" srcdoc={previewDocument(displayedPreview.html)}></iframe></div>
        <details><summary>{t('text')}</summary><pre>{displayedPreview.text}</pre></details>
        <button type="button" disabled={!editable} onclick={sendTest}>{t('sendTest')}</button>
        <button type="button" disabled={busy} onclick={() => preview = null}>{t('closePreview')}</button>
      </section>
    {/if}
  {/if}
</section>

<style>
  .appearance-panel, .field, .link-fields { display: grid; gap: .75rem; min-width: 0; }
  header, .toolbar { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; }
  header { justify-content: space-between; }
  .fields { display: grid; grid-template-columns: repeat(2, minmax(0,1fr)); gap: 1rem; }
  h2, h3, p { margin: 0; }
  label { font-weight: 600; }
  input:not([type='checkbox']), textarea, select { width: 100%; box-sizing: border-box; padding: .65rem; border: 1px solid #ccd4df; border-radius: .5rem; font: inherit; }
  textarea, pre { white-space: pre-wrap; overflow-wrap: anywhere; }
  button { font: inherit; padding: .55rem .75rem; border: 1px solid currentColor; border-radius: .5rem; cursor: pointer; }
  button:disabled { opacity: .55; cursor: default; }
  [role='alert'] { color: #b42318; }
  iframe { width: 100%; height: 380px; border: 1px solid #ccd4df; background: white; pointer-events: none; }
  @media(max-width: 800px) { .fields { grid-template-columns: 1fr; } }
</style>
