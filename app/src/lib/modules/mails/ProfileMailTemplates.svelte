<script lang="ts">
  import { onMount, tick } from 'svelte';
  import { appApi } from '../../api/session';
  import { explain, loadMailCatalogue, type AppMailCatalogue } from './profile-mails';
  import VisualMailEditor from './VisualMailEditor.svelte';
  import { parts, copy, errorCopy, variableDescription, templateName, localeName, contentDraft,
    insertAt, variableToken, draftViolations, sameDraft, writeDraft, previewDocument, linkMarkup,
    linkAtSelection, changeLinkPresentation, type Detail, type Content, type Part, type Variable,
    type CopyKey, type Preview } from './presentation';

  let { language }: { language: string } = $props();
  const t = $derived((key: CopyKey) => copy(language, key));
  let catalogue = $state<AppMailCatalogue | null>(null);
  let selected = $state('');
  let locale = $state('');
  let detail = $state<Detail | null>(null);
  let draft = $state<Content>(contentDraft(null));
  let busy = $state(false);
  let needsRefresh = $state(true);
  let error = $state('');
  let notice = $state('');
  let target = $state<Part>('html');
  let sourceMode = $state(false);
  let linkEditor = $state(false);
  let linkLabel = $state('');
  let linkUrl = $state('');
  let linkAsButton = $state(false);
  let visualEditor = $state<ReturnType<typeof VisualMailEditor>>();
  let subjectInput = $state<HTMLInputElement>();
  let htmlInput = $state<HTMLTextAreaElement>();
  let textInput = $state<HTMLTextAreaElement>();
  let preview = $state<Preview | null>(null);
  let previewKey = $state('');
  const currentPreviewKey = $derived(JSON.stringify([selected, locale, draft]));
  const displayedPreview = $derived(!needsRefresh && previewKey === currentPreviewKey ? preview : null);
  const editable = $derived(catalogue !== null && detail !== null && !needsRefresh && !busy);
  const dirty = $derived(detail !== null && !sameDraft(draft, contentDraft(detail.customization)));
  const problems = $derived(detail ? draftViolations(draft, detail.variables) : []);
  const locales = $derived(catalogue?.data.find(item => item.id === selected)?.locales ?? []);

  function path(id = selected, lang = locale): string {
    return '/api/mails/templates/' + encodeURIComponent(id) + '/' + encodeURIComponent(lang);
  }
  function chooseLocale(options: string[], prior: string): string {
    const preferred = language.toLowerCase().split(/[-_]/)[0];
    return options.includes(prior) ? prior : options.includes(preferred) ? preferred : options.includes('en') ? 'en' : options[0] ?? '';
  }
  function discard(): boolean { return !dirty || window.confirm(t('discard')); }
  function apply(id: string, lang: string, value: Detail | null): void {
    selected = id;
    locale = lang;
    detail = value;
    draft = contentDraft(value?.customization ?? null);
    sourceMode = false;
    target = 'html';
    linkEditor = false;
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
  async function fetchDetail(id: string, lang: string): Promise<Detail | null> {
    return id && lang ? (await appApi<{ data: Detail }>(path(id, lang))).data : null;
  }
  async function reload(): Promise<void> {
    if (busy || !discard()) return;
    await perform(async () => {
      needsRefresh = true;
      const next = await loadMailCatalogue();
      if (!next) { error = t('failure'); return; }
      const id = next.data.some(item => item.id === selected) ? selected : next.data[0]?.id ?? '';
      const lang = chooseLocale(next.data.find(item => item.id === id)?.locales ?? [], locale);
      const value = await fetchDetail(id, lang);
      catalogue = next;
      apply(id, lang, value);
      needsRefresh = false;
    });
  }
  async function select(id: string, lang: string): Promise<void> {
    if (busy || needsRefresh || !discard()) return;
    await perform(async () => { apply(id, lang, await fetchDetail(id, lang)); });
  }
  function selectTemplate(id: string): void {
    void select(id, chooseLocale(catalogue?.data.find(item => item.id === id)?.locales ?? [], locale));
  }
  function toggleInheritance(part: Part, inherit: boolean): void {
    if (!editable || !detail) return;
    draft[part] = inherit ? null : detail.native[part];
  }
  async function insert(value: string, part: Part = target): Promise<void> {
    if (!editable || draft[part] === null) return;
    if (part === 'html' && !sourceMode) {
      if (!visualEditor?.insertMarkup(value)) error = t('visualSelection');
      return;
    }
    const input = part === 'subject' ? subjectInput : part === 'html' ? htmlInput : textInput;
    const source = draft[part] ?? '';
    const start = input?.selectionStart ?? source.length;
    const end = input?.selectionEnd ?? start;
    draft[part] = insertAt(source, value, start, end);
    await tick();
    input?.focus();
    input?.setSelectionRange(start + value.length, start + value.length);
  }
  function addVariable(variable: Variable, asButton = false): void {
    void insert(variableToken(variable, target, copy(locale, 'linkText'), asButton));
  }
  function insertLink(): void {
    if (!linkLabel.trim() || !linkUrl.trim()) return;
    void insert(linkMarkup(linkUrl.trim(), linkLabel.trim(), linkAsButton), 'html');
    linkLabel = '';
    linkUrl = '';
    linkEditor = false;
  }
  async function convertLink(asButton: boolean): Promise<void> {
    if (!editable || draft.html === null) return;
    if (!sourceMode) {
      error = visualEditor?.convertLink(asButton) ? '' : t('selectLink');
      return;
    }
    if (!htmlInput) return;
    const found = linkAtSelection(draft.html, htmlInput.selectionStart, htmlInput.selectionEnd);
    if (!found) { error = t('selectLink'); return; }
    const next = changeLinkPresentation(found.markup, asButton);
    draft.html = insertAt(draft.html, next, found.start, found.end);
    error = '';
    await tick();
    htmlInput.focus();
    htmlInput.setSelectionRange(found.start, found.start + next.length);
  }
  function addFormat(tag: 'p' | 'strong' | 'em' | 'u' | 'ul' | 'ol'): void {
    if (!sourceMode) {
      error = visualEditor?.format(tag) ? '' : t('visualSelection');
      return;
    }
    const source = draft.html ?? '';
    const start = htmlInput?.selectionStart ?? source.length;
    const end = htmlInput?.selectionEnd ?? start;
    const content = source.slice(start, end) || copy(locale, 'formatText');
    void insert(tag === 'ul' || tag === 'ol' ? '<' + tag + '><li>' + content + '</li></' + tag + '>' : '<' + tag + '>' + content + '</' + tag + '>', 'html');
  }
  async function showPreview(): Promise<void> {
    if (!editable || problems.length) return;
    await perform(async () => {
      preview = null;
      const key = currentPreviewKey;
      preview = (await appApi<{ data: Preview }>(path() + '/preview', { method: 'POST', body: JSON.stringify(draft) })).data;
      previewKey = key;
    });
  }
  async function afterWrite(message: CopyKey): Promise<void> {
    notice = t(message);
    needsRefresh = true;
    try {
      apply(selected, locale, await fetchDetail(selected, locale));
      needsRefresh = false;
    } catch (cause) {
      error = t('refreshAfterWriteFailed') + ' ' + explain(language, cause);
    }
  }
  async function save(): Promise<void> {
    if (!editable || !detail || !dirty || problems.length) return;
    const revision = detail.revision;
    await perform(async () => {
      await appApi(path(), { method: 'PUT', body: writeDraft(draft, revision) });
      await afterWrite('saved');
    });
  }
  async function reset(): Promise<void> {
    if (!editable || !detail || !window.confirm(t('confirmTemplateReset'))) return;
    const revision = detail.revision;
    await perform(async () => {
      await appApi(path(), { method: 'DELETE', body: writeDraft(null, revision) });
      await afterWrite('restored');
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

<section class="mail-templates" data-profile-mail-templates>
  <header><h2>{t('templates')}</h2><button type="button" disabled={busy} onclick={reload}>{t('refresh')}</button></header>
  {#if error}<p role="alert">{error}</p>{/if}
  {#if notice}<p role="status">{notice}</p>{/if}
  {#if busy}<p role="status">{t('loading')}</p>{/if}
  {#if detail && needsRefresh && !busy}<p role="status">{t('refreshRequired')}</p>{/if}
  {#if catalogue}
    {#if !catalogue.data.length}<p>{t('empty')}</p>{:else}
      <div class="selectors">
        <label for="app-mail-template">{t('template')}</label>
        <select id="app-mail-template" value={selected} disabled={busy || needsRefresh} onchange={event => {
          const value = event.currentTarget.value;
          event.currentTarget.value = selected;
          selectTemplate(value);
        }}>
          {#each catalogue.data as item (item.id)}<option value={item.id}>{templateName(language, item.id)}</option>{/each}
        </select>
        <label for="app-mail-locale">{t('locale')}</label>
        <select id="app-mail-locale" value={locale} disabled={busy || needsRefresh} onchange={event => {
          const value = event.currentTarget.value;
          event.currentTarget.value = locale;
          void select(selected, value);
        }}>
          {#each locales as item (item)}<option value={item}>{localeName(language, item)}</option>{/each}
        </select>
      </div>
    {/if}
  {/if}
  {#if detail}
    {#if detail.violation}<p role="alert">{t('incompatible')} {errorCopy(language, detail.violation.code)}</p>{/if}
    <p>{t('nativeHint')}</p>
    <div class="editor-grid">
      <div class="fields">
        {#each parts as part (part)}
          <section class="field">
            <label for={'mail-' + part}>{t(part)}</label>
            <label class="inherit"><input type="checkbox" checked={draft[part] === null} disabled={!editable} onchange={event => toggleInheritance(part, event.currentTarget.checked)} /> {t('inherit')}</label>
            {#if part === 'subject'}
              <input id="mail-subject" type="text" bind:this={subjectInput} value={draft.subject ?? detail.native.subject} oninput={event => draft.subject = event.currentTarget.value} onfocus={() => target = 'subject'} readonly={!editable || draft.subject === null} />
            {:else if part === 'html'}
              {#if draft.html !== null}
                <div class="toolbar">
                  <button type="button" onclick={() => { sourceMode = !sourceMode; error = ''; }} disabled={!editable}>{sourceMode ? t('visualMode') : t('sourceMode')}</button>
                  {#each [['p','formatParagraph'], ['strong','formatBold'], ['em','formatItalic'], ['u','formatUnderline'], ['ul','formatList'], ['ol','formatOrderedList']] as [tag, key] (tag)}
                    <button type="button" disabled={!editable} onclick={() => addFormat(tag as 'p' | 'strong' | 'em' | 'u' | 'ul' | 'ol')}>{t(key as CopyKey)}</button>
                  {/each}
                  <button type="button" disabled={!editable} onclick={() => linkEditor = !linkEditor}>{t('addLink')}</button>
                  <button type="button" disabled={!editable} onclick={() => convertLink(true)}>{t('convertButton')}</button>
                  <button type="button" disabled={!editable} onclick={() => convertLink(false)}>{t('convertLink')}</button>
                </div>
                {#if linkEditor}
                  <label for="mail-link-label">{t('linkLabel')}</label><input id="mail-link-label" bind:value={linkLabel} disabled={!editable} />
                  <label for="mail-link-url">{t('linkUrl')}</label><input id="mail-link-url" bind:value={linkUrl} disabled={!editable} />
                  <label class="inherit"><input type="checkbox" bind:checked={linkAsButton} disabled={!editable} /> {t('asButton')}</label>
                  <button type="button" disabled={!editable || !linkLabel.trim() || !linkUrl.trim()} onclick={insertLink}>{t('insertLink')}</button>
                {/if}
              {/if}
              {#if draft.html !== null && !sourceMode}
                <VisualMailEditor bind:this={visualEditor} source={draft.html} {language} disabled={!editable} onChange={value => draft.html = value} onFocus={() => target = 'html'} />
              {:else}
                <textarea id="mail-html" rows="10" bind:this={htmlInput} value={draft.html ?? detail.native.html} oninput={event => draft.html = event.currentTarget.value} onfocus={() => target = 'html'} readonly={!editable || draft.html === null}></textarea>
              {/if}
            {:else}
              <textarea id="mail-text" rows="8" bind:this={textInput} value={draft.text ?? detail.native.text} oninput={event => draft.text = event.currentTarget.value} onfocus={() => target = 'text'} readonly={!editable || draft.text === null}></textarea>
            {/if}
            {#if draft[part] !== null}<details><summary>{t('native')}</summary><pre>{detail.native[part]}</pre></details>{/if}
          </section>
        {/each}
      </div>
      <aside class="variables">
        <h3>{t('variables')}</h3><p>{t('editorHint')}</p>
        <label for="mail-target">{t('selectPart')}</label>
        <select id="mail-target" bind:value={target} disabled={!editable}>
          {#each parts as part (part)}<option value={part}>{t(part)}</option>{/each}
        </select>
        {#each detail.variables as variable (variable.name)}
          <div class="field">
            <code>{'{{ ' + variable.name + ' }}'}</code>
            <small>{variableDescription(language, variable)}</small>
            <small>{variable.requiredIn.length ? t('required') + ' : ' + variable.requiredIn.map(part => t(part)).join(', ') : t('optional')}</small>
            <button type="button" disabled={!editable || draft[target] === null} onclick={() => addVariable(variable)}>{t('insert')} {t(target)}</button>
            {#if target === 'html' && variable.kind === 'url'}<button type="button" disabled={!editable || draft.html === null} onclick={() => addVariable(variable, true)}>{t('insertButton')}</button>{/if}
          </div>
        {:else}<p>{t('noVariables')}</p>{/each}
      </aside>
    </div>
    {#each problems as problem, index (index)}
      <p role="alert">{errorCopy(language, problem.code)} {problem.part ? t(problem.part as Part) : ''} {problem.variable ?? ''}</p>
    {/each}
    <div class="toolbar">
      {#if detail.customization !== null}<button type="button" disabled={!editable} onclick={reset}>{t('reset')}</button>{/if}
      <button type="button" disabled={!editable || problems.length > 0} onclick={showPreview}>{t('preview')}</button>
      <button type="button" disabled={!editable || !dirty || problems.length > 0} onclick={save}>{t('save')}</button>
    </div>
    {#if displayedPreview}
      <section class="preview-panel">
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
  .mail-templates, .fields, .field, .variables, .selectors, .preview-panel { display: grid; gap: .75rem; min-width: 0; }
  header, .toolbar { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; }
  header { justify-content: space-between; }
  h2, h3, p { margin: 0; }
  .editor-grid { display: grid; grid-template-columns: minmax(0, 2fr) minmax(200px, 1fr); gap: 1rem; align-items: start; }
  .variables { padding: .8rem; border: 1px solid #ccd4df; border-radius: .5rem; }
  label { font-weight: 600; }
  .inherit { font-weight: 400; }
  input:not([type='checkbox']), textarea, select { width: 100%; box-sizing: border-box; padding: .65rem; border: 1px solid #ccd4df; border-radius: .5rem; font: inherit; }
  textarea, pre, code { white-space: pre-wrap; overflow-wrap: anywhere; }
  button { font: inherit; padding: .55rem .75rem; border: 1px solid currentColor; border-radius: .5rem; cursor: pointer; }
  button:disabled { opacity: .55; cursor: default; }
  [role='alert'] { color: #b42318; }
  iframe { width: 100%; height: 380px; border: 1px solid #ccd4df; background: white; pointer-events: none; }
  @media(max-width: 800px) { .editor-grid { grid-template-columns: 1fr; } }
</style>
