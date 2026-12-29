<script lang="ts">
  import { onMount, tick } from 'svelte';
  import { goto } from '$app/navigation';
  import { resolve } from '$app/paths';
  import { getProjectBrand } from '../../../../branding';
  import Button from '../../../../components/Button.svelte';
  import Alert from '../../../../components/Alert.svelte';
  import Dropdown from '../../../../components/Dropdown.svelte';
  import VisualMailEditor from '../../VisualMailEditor.svelte';
  import { ApiError } from '../../../../api/client';
  import { boApi } from '../../../../api/session';
  import { uiLanguage } from '../../../../api/locales';
  import {
    parts, appearanceFields, copy, errorCopy, variableDescription, templateName, localeName,
    contentDraft, appearanceDraft, insertAt, variableToken, draftViolations, sameDraft, writeDraft, readMailSelection, selectionPath, previewDocument, linkMarkup, linkAtSelection, changeLinkPresentation,
    type Catalogue, type Detail, type AppearanceDetail, type Content, type Appearance,
    type Part, type Variable, type CopyKey, type Preview, type LoadedMailSelection
  } from '../../presentation';

  const brandName = getProjectBrand();
  const language = $derived($uiLanguage ?? 'en');
  const t = $derived((key: CopyKey) => copy(language, key));
  let catalogue = $state<Catalogue | null>(null);
  let mode = $state<'templates' | 'appearance'>('templates');
  let selected = $state('');
  let locale = $state('');
  let detail = $state<Detail | null>(null);
  let appearance = $state<AppearanceDetail | null>(null);
  let draft = $state<Content>(contentDraft(null));
  let appearanceValue = $state<Appearance>(appearanceDraft(null));
  let target = $state<Part>('html');
  let linkLabel = $state('');
  let linkUrl = $state('');
  let linkAsButton = $state(false);
  let linkEditor = $state(false);
  let sourceMode = $state(false);
  let visualEditor = $state<ReturnType<typeof VisualMailEditor>>();
  let subjectInput = $state<HTMLInputElement>();
  let htmlInput = $state<HTMLTextAreaElement>();
  let textInput = $state<HTMLTextAreaElement>();
  let busy = $state(false);
  let needsRefresh = $state(false);
  let error = $state('');
  let notice = $state('');
  let preview = $state<Preview | null>(null);
  let previewKey = $state('');
  const currentPreviewKey = $derived(JSON.stringify([mode, selected, locale, mode === 'templates' ? draft : appearanceValue]));
  const displayedPreview = $derived(!needsRefresh && previewKey === currentPreviewKey ? preview : null);
  const summary = $derived(catalogue?.data.find(item => item.id === selected));
  const locales = $derived(mode === 'templates' ? summary?.locales ?? [] : catalogue?.appearanceLocales ?? []);
  const mayEdit = $derived(Boolean(!needsRefresh && detail?.editable && catalogue?.permissions['templates:edit']));
  const mayReset = $derived(Boolean(!needsRefresh && catalogue?.permissions['templates:reset']));
  const mayAppearance = $derived(Boolean(!needsRefresh && catalogue?.permissions['appearance:edit']));
  const dirty = $derived(mode === 'templates'
    ? detail !== null && !sameDraft(draft, contentDraft(detail.customization))
    : appearance !== null && !sameDraft(appearanceValue, appearanceDraft(appearance.customization)));
  const problems = $derived(detail?.editable ? draftViolations(draft, detail.variables) : []);
  const resetForbidden = $derived(!mayReset && parts.some(part => detail?.customization?.[part] != null && draft[part] === null));

  function explain(cause: unknown): string {
    if (cause instanceof ApiError) {
      if (cause.status === 401) void goto(resolve('/login'), { replaceState: true });
      return errorCopy(language, cause.code ?? (cause.status === 403 ? 'forbidden' : cause.status === 401 ? 'unauthorized' : 'invalid_request'));
    }
    return t('failure');
  }
  function discard(): boolean { return !dirty || window.confirm(t('discard')); }
  function chooseLocale(options: string[], prior = ''): string {
    const preferred = language.toLowerCase().split(/[-_]/)[0];
    return options.includes(prior) ? prior : options.includes(preferred) ? preferred : options.includes('en') ? 'en' : options[0] ?? '';
  }
  function path(): string {
    return selectionPath({ mode, selected, locale });
  }
  function applySelection(next: LoadedMailSelection): void {
    mode = next.mode;
    selected = next.selected;
    locale = next.locale;
    detail = next.detail;
    appearance = next.appearance;
    preview = null;
    previewKey = '';
    linkLabel = '';
    linkUrl = '';
    linkAsButton = false;
    linkEditor = false;
    sourceMode = false;
    draft = contentDraft(next.detail?.customization ?? null);
    appearanceValue = appearanceDraft(next.appearance?.customization ?? null);
  }
  async function loadSelection(nextMode: 'templates' | 'appearance', nextSelected: string, nextLocale: string): Promise<void> {
    applySelection(await readMailSelection({ mode: nextMode, selected: nextSelected, locale: nextLocale }, boApi));
  }
  async function perform(task: () => Promise<void>): Promise<void> {
    if (busy) return;
    busy = true;
    error = '';
    notice = '';
    try { await task(); } catch (cause) { error = explain(cause); }
    finally { busy = false; }
  }
  async function reload(): Promise<void> {
    if (!discard()) return;
    await perform(async () => {
      // A failed catalogue refresh must not leave the old rights actionable.
      needsRefresh = true;
      const next = await boApi<Catalogue>('/apibo/mails/templates');
      const nextSelected = next.data.some(item => item.id === selected) ? selected : next.data[0]?.id ?? '';
      const nextLocale = chooseLocale(mode === 'templates' ? next.data.find(item => item.id === nextSelected)?.locales ?? [] : next.appearanceLocales, locale);
      const loaded = await readMailSelection({ mode, selected: nextSelected, locale: nextLocale }, boApi);
      catalogue = next;
      applySelection(loaded);
      needsRefresh = false;
    });
  }
  async function selectMode(value: 'templates' | 'appearance'): Promise<void> {
    if (needsRefresh || value === mode || !discard()) return;
    await perform(async () => {
      const nextLocale = chooseLocale(value === 'templates' ? summary?.locales ?? [] : catalogue?.appearanceLocales ?? [], locale);
      await loadSelection(value, selected, nextLocale);
    });
  }
  async function selectTemplate(value: string): Promise<void> {
    if (needsRefresh || !discard()) return;
    await perform(async () => {
      const nextLocale = chooseLocale(catalogue?.data.find(item => item.id === value)?.locales ?? [], locale);
      await loadSelection(mode, value, nextLocale);
    });
  }
  async function selectLocale(value: string): Promise<void> {
    if (needsRefresh || !discard()) return;
    await perform(async () => { await loadSelection(mode, selected, value); });
  }
  function toggleInheritance(part: Part, inherit: boolean): void {
    if (!mayEdit || busy || (inherit && detail?.customization?.[part] != null && !mayReset)) return;
    draft[part] = inherit ? null : detail?.native[part] ?? '';
  }
  async function insert(value: string, part: Part = target): Promise<void> {
    if (!mayEdit || busy || !detail || draft[part] === null) return;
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
    if (!mayEdit || busy || draft.html === null) return;
    if (!sourceMode) {
      error = visualEditor?.convertLink(asButton) ? '' : t('selectLink');
      return;
    }
    if (!htmlInput) return;
    const found = linkAtSelection(draft.html, htmlInput.selectionStart, htmlInput.selectionEnd);
    if (!found) {
      error = t('selectLink');
      return;
    }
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
    if (mode === 'templates' ? !mayEdit || problems.length > 0 : !mayAppearance) return;
    await perform(async () => {
      preview = null;
      const key = currentPreviewKey;
      const response = await boApi<{data: Preview}>(path() + '/preview', {
        method: 'POST', body: JSON.stringify(mode === 'templates' ? draft : appearanceValue)
      });
      preview = response.data;
      previewKey = key;
    });
  }
  async function sendTest(): Promise<void> {
    if (!displayedPreview || !catalogue?.testSendAvailable || !catalogue.permissions['test:send'] || busy || !window.confirm(t('confirmTestSend'))) return;
    await perform(async () => {
      await boApi(path() + '/test-send', {
        method: 'POST', body: JSON.stringify(mode === 'templates' ? draft : appearanceValue)
      });
      notice = t('testAccepted');
    });
  }
  async function afterWrite(message: CopyKey): Promise<void> {
    notice = t(message);
    needsRefresh = true;
    window.dispatchEvent(new Event('symsvel:alerts-changed'));
    try {
      await loadSelection(mode, selected, locale);
      needsRefresh = false;
    } catch (cause) {
      // The write already succeeded. Preserve the visible draft and its old revision.
      error = t('refreshAfterWriteFailed') + ' ' + explain(cause);
    }
  }
  async function save(): Promise<void> {
    if (!dirty || (mode === 'templates' ? !mayEdit || resetForbidden || problems.length > 0 : !mayAppearance)) return;
    await perform(async () => {
      const current = mode === 'templates' ? detail : appearance;
      if (!current) return;
      await boApi(path(), { method: 'PUT', body: writeDraft(mode === 'templates' ? draft : appearanceValue, current.revision) });
      await afterWrite('saved');
    });
  }
  async function reset(): Promise<void> {
    if ((mode === 'templates' ? !mayReset : !mayAppearance) || !window.confirm(t('confirmReset'))) return;
    await perform(async () => {
      const current = mode === 'templates' ? detail : appearance;
      if (!current) return;
      await boApi(path(), { method: 'DELETE', body: writeDraft(null, current.revision) });
      await afterWrite('restored');
    });
  }
  onMount(() => { void reload(); });
</script>

<svelte:head><title>{t('title')} | {$brandName} BO</title></svelte:head>
<div class="mails-page bo-stack bo-u-gap-4">
  <header class="heading bo-cluster bo-u-between">
    <div><h1>{t('heading')}</h1><p>{t('intro')}</p></div>
    <Button variant="secondary" onclick={reload} disabled={busy}>{t('refresh')}</Button>
  </header>
  {#if error}<Alert kind="error">{error}</Alert>{/if}
  {#if notice}<Alert kind="success">{notice}</Alert>{/if}
  {#if needsRefresh && !busy}<Alert kind="info">{t('refreshRequired')}</Alert>{/if}
  {#if busy}<p role="status">{t('loading')}</p>{/if}
  {#if catalogue}
    <nav class="tabs bo-cluster" aria-label={t('title')}>
      <Button variant={mode === 'templates' ? 'primary' : 'secondary'} aria-pressed={mode === 'templates'} onclick={() => selectMode('templates')} disabled={busy || needsRefresh}>{t('templates')}</Button>
      <Button variant={mode === 'appearance' ? 'primary' : 'secondary'} aria-pressed={mode === 'appearance'} onclick={() => selectMode('appearance')} disabled={busy || needsRefresh}>{t('appearance')}</Button>
    </nav>
    <section class="panel bo-panel bo-stack bo-u-gap-4">
      <div class="selectors">
        {#if mode === 'templates'}
          <Dropdown value={selected} label={t('template')} options={catalogue.data.map(item => ({ value: item.id, label: templateName(language, item.id) }))} onChange={value => { void selectTemplate(value); }} disabled={busy || needsRefresh || catalogue.data.length === 0}/>
        {/if}
        <Dropdown value={locale} label={t('locale')} options={locales.map(value => ({ value, label: localeName(language, value), code: value }))} placeholder={t('languageUnavailable')} onChange={value => { void selectLocale(value); }} disabled={busy || needsRefresh || locales.length === 0}/>
      </div>
      {#if mode === 'templates' && !detail && !busy && catalogue.data.length === 0}<p>{t('empty')}</p>{/if}
      {#if mode === 'templates' && detail}
        {#if !detail.editable}<Alert kind="info">{t('readOnly')}</Alert>
        {:else if !needsRefresh && !mayEdit}<Alert kind="info">{t('noEdit')}</Alert>{/if}
        {#if detail.violation}<Alert kind="error">{t('incompatible')} {errorCopy(language, detail.violation.code)}</Alert>{/if}
        <p>{t('nativeHint')}</p>
        <div class="editor-grid">
          <div class="fields">
            {#each parts as part (part)}
              <section class="field">
                <label for={'mail-' + part}>{t(part)}</label>
                {#if mayEdit}
                  <label class="inherit"><input type="checkbox" checked={draft[part] === null} disabled={busy || (detail.customization?.[part] != null && !mayReset)} onchange={event => toggleInheritance(part, event.currentTarget.checked)}/> {t('inherit')}</label>
                {/if}
                {#if part === 'subject'}
                  <input id="mail-subject" type="text" bind:this={subjectInput} value={draft.subject ?? detail.native.subject} oninput={event => draft.subject = event.currentTarget.value} onfocus={() => target = 'subject'} readonly={!mayEdit || draft.subject === null || busy}/>
                {:else if part === 'html'}
                  {#if mayEdit && draft.html !== null}
                    <div class="toolbar bo-cluster">
                      <Button variant="secondary" onclick={() => { sourceMode = !sourceMode; error = ''; }} disabled={busy}>{sourceMode ? t('visualMode') : t('sourceMode')}</Button>
                      <Button variant="secondary" onclick={() => addFormat('p')} disabled={busy}>{t('formatParagraph')}</Button>
                      <Button variant="secondary" onclick={() => addFormat('strong')} disabled={busy}>{t('formatBold')}</Button>
                      <Button variant="secondary" onclick={() => addFormat('em')} disabled={busy}>{t('formatItalic')}</Button>
                      <Button variant="secondary" onclick={() => addFormat('u')} disabled={busy}>{t('formatUnderline')}</Button>
                      <Button variant="secondary" onclick={() => addFormat('ul')} disabled={busy}>{t('formatList')}</Button>
                      <Button variant="secondary" onclick={() => addFormat('ol')} disabled={busy}>{t('formatOrderedList')}</Button>
                      <Button variant="secondary" onclick={() => { linkEditor = !linkEditor; }} disabled={busy}>{t('addLink')}</Button>
                      <Button variant="secondary" onclick={() => convertLink(true)} disabled={busy}>{t('convertButton')}</Button>
                      <Button variant="secondary" onclick={() => convertLink(false)} disabled={busy}>{t('convertLink')}</Button>
                    </div>
                    {#if linkEditor}
                      <div class="field">
                        <label for="mail-link-label">{t('linkLabel')}</label>
                        <input id="mail-link-label" bind:value={linkLabel} disabled={busy}/>
                        <label for="mail-link-url">{t('linkUrl')}</label>
                        <input id="mail-link-url" bind:value={linkUrl} disabled={busy}/>
                        <label class="inherit"><input type="checkbox" bind:checked={linkAsButton} disabled={busy}/> {t('asButton')}</label>
                        <Button variant="secondary" onclick={insertLink} disabled={busy || !linkLabel.trim() || !linkUrl.trim()}>{t('insertLink')}</Button>
                      </div>
                    {/if}
                  {/if}
                  {#if mayEdit && draft.html !== null && !sourceMode}
                    <VisualMailEditor bind:this={visualEditor} source={draft.html} {language} disabled={busy} onChange={value => draft.html = value} onFocus={() => target = 'html'}/>
                  {:else}
                    <textarea id="mail-html" rows="10" bind:this={htmlInput} value={draft.html ?? detail.native.html} oninput={event => draft.html = event.currentTarget.value} onfocus={() => target = 'html'} readonly={!mayEdit || draft.html === null || busy}></textarea>
                  {/if}
                {:else}
                  <textarea id="mail-text" rows="8" bind:this={textInput} value={draft.text ?? detail.native.text} oninput={event => draft.text = event.currentTarget.value} onfocus={() => target = 'text'} readonly={!mayEdit || draft.text === null || busy}></textarea>
                {/if}
                {#if draft[part] !== null}<details><summary>{t('native')}</summary><pre>{detail.native[part]}</pre></details>{/if}
              </section>
            {/each}
          </div>
          <aside class="variables bo-panel bo-panel-muted bo-stack bo-u-p-4 bo-u-gap-2">
            <h2>{t('variables')}</h2><p>{t('editorHint')}</p>
            {#if mayEdit}
              <Dropdown value={target} label={t('selectPart')} options={parts.map(part => ({value: part, label: t(part)}))} onChange={value => { target = value as Part; }} disabled={busy}/>
            {/if}
            {#each detail.variables as variable (variable.name)}
              <div class="variable">
                <code>{'{{ ' + variable.name + ' }}'}</code>
                <small>{variableDescription(language, variable)}</small>
                <small>{variable.kind === null ? t('unknownRequirement') : variable.requiredIn.length ? t('required') + ' : ' + variable.requiredIn.map(part => t(part)).join(', ') : t('optional')}</small>
                {#if mayEdit}
                  <Button variant="secondary" disabled={busy || draft[target] === null} onclick={() => addVariable(variable)}>{t('insert')} {t(target)}</Button>
                  {#if target === 'html' && variable.kind === 'url'}
                    <Button variant="secondary" disabled={busy || draft.html === null} onclick={() => addVariable(variable, true)}>{t('insertButton')}</Button>
                  {/if}
                {/if}
              </div>
            {:else}<p>{t('noVariables')}</p>{/each}
          </aside>
        </div>
        {#each problems as problem, index (index)}
          <Alert kind="error">{errorCopy(language, problem.code)} {problem.part ? t(problem.part as Part) : ''} {problem.variable ?? ''}</Alert>
        {/each}
        <div class="actions bo-cluster">
          {#if mayReset && detail.customization !== null}<Button variant="secondary" onclick={reset} disabled={busy}>{t('reset')}</Button>{/if}
          {#if mayEdit}<Button variant="secondary" onclick={showPreview} disabled={busy || problems.length > 0}>{t('preview')}</Button>{/if}
          {#if mayEdit}<Button variant="success" onclick={save} disabled={busy || !dirty || resetForbidden || problems.length > 0}>{t('save')}</Button>{/if}
        </div>
      {:else if mode === 'appearance' && appearance}
        {#if !needsRefresh && !mayAppearance}<Alert kind="info">{t('noEdit')}</Alert>{/if}
        {#if appearance.inherited}<Alert kind="info">{t('inherited')}</Alert>
        {:else if appearance.effective === null}<p>{t('noAppearance')}</p>{/if}
        {#if appearance.violation}<Alert kind="error">{t('incompatible')} {errorCopy(language, appearance.violation.code)}</Alert>{/if}
        <p>{t('appearanceHint')}</p>
        <div class="appearance-fields">
          {#each appearanceFields as field (field)}
            <div class="field">
              <label for={'appearance-' + field}>{t(field)}</label>
              {#if field.endsWith('Html') || field.endsWith('Text')}
                <textarea id={'appearance-' + field} rows="5" value={appearanceValue[field] ?? ''} placeholder={appearance.inherited ? appearance.effective?.[field] ?? '' : ''} oninput={event => appearanceValue[field] = event.currentTarget.value || null} readonly={!mayAppearance || busy}></textarea>
              {:else}
                <input id={'appearance-' + field} type="text" value={appearanceValue[field] ?? ''} placeholder={appearance.inherited ? appearance.effective?.[field] ?? '' : ''} oninput={event => appearanceValue[field] = event.currentTarget.value || null} readonly={!mayAppearance || busy}/>
              {/if}
            </div>
          {/each}
        </div>
        {#if mayAppearance}
          <div class="actions bo-cluster">
            {#if appearance.customization !== null}<Button variant="secondary" onclick={reset} disabled={busy}>{t('reset')}</Button>{/if}
            <Button variant="secondary" onclick={showPreview} disabled={busy}>{t('preview')}</Button>
            <Button variant="success" onclick={save} disabled={busy || !dirty}>{t('save')}</Button>
          </div>
        {/if}
      {/if}
      {#if displayedPreview}
        <section class="preview-panel bo-stack">
          <h2>{t('preview')}</h2>
          <p>{t('previewHint')}</p>
          <strong>{t('subject')} : {displayedPreview.subject}</strong>
          <div inert>
            <iframe title={t('preview')} sandbox="" referrerpolicy="no-referrer" srcdoc={previewDocument(displayedPreview.html)}></iframe>
          </div>
          <details><summary>{t('text')}</summary><pre>{displayedPreview.text}</pre></details>
          <div class="actions bo-cluster">
            {#if catalogue.permissions['test:send']}
              {#if catalogue.testSendAvailable}
                <Button variant="secondary" onclick={sendTest} disabled={busy}>{t('sendTest')}</Button>
              {:else}
                <p>{t('testUnavailable')}</p>
              {/if}
            {/if}
            <Button variant="secondary" onclick={() => { preview = null; }}>{t('closePreview')}</Button>
          </div>
        </section>
      {/if}
    </section>
  {/if}
</div>

<style>
  .mails-page { max-width: 1200px; margin: 0 auto; }
  .heading h1 { margin: 0; }
  .heading p, small, .field details, .variables p { color: var(--bo-muted); }
  .selectors, .appearance-fields { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: var(--bo-space-4); }
  .editor-grid { display: grid; grid-template-columns: minmax(0, 2fr) minmax(220px, 1fr); gap: var(--bo-space-6); align-items: start; }
  .fields, .field, .variable { display: grid; gap: var(--bo-space-2); min-width: 0; }
  .field { padding: var(--bo-space-3) 0; }
  .field label { font-weight: var(--bo-font-weight-action); }
  .field .inherit { font-weight: 400; }
  input:not([type='checkbox']), textarea { width: 100%; box-sizing: border-box; padding: var(--bo-space-3); border: 1px solid var(--bo-border); border-radius: var(--bo-radius-control); font: inherit; background: var(--bo-input); color: var(--bo-text); min-width: 0; min-height: var(--bo-control-height); }
  textarea, pre { white-space: pre-wrap; overflow-wrap: anywhere; }
  textarea { resize: vertical; }
  input:focus-visible, textarea:focus-visible { outline: var(--bo-focus-width) solid var(--bo-focus); outline-offset: var(--bo-focus-offset); }
  .variables h2 { margin: 0; font-size: var(--bo-font-size-lg); }
  .variable { border-top: 1px solid var(--bo-border); padding-top: var(--bo-space-3); }
  .variable code { overflow-wrap: anywhere; }
  .actions { justify-content: flex-end; }
  .preview-panel { border-top: 1px solid var(--bo-border); padding-top: var(--bo-space-4); }
  /* Email preview is a separate document, not a BO theme surface. */
  .preview-panel iframe { width: 100%; height: 440px; border: 1px solid var(--bo-border); background: white; pointer-events: none; }
  @media (max-width: 800px) { .editor-grid, .selectors, .appearance-fields { grid-template-columns: 1fr; } .panel { padding: var(--bo-space-4); } }
</style>
