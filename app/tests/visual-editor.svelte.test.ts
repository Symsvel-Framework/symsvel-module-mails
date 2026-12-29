import { describe, expect, it } from 'vitest';
import { render } from 'vitest-browser-svelte';
import { page } from 'vitest/browser';
import VisualMailEditor from './VisualMailEditor.svelte';
import { sourceToEditor, replaceEditorContent, editorToSource, formatSelection, convertSelectedLink, insertFragment } from './visual-editor';

describe('Restricted visual mail editor', () => {
  it('reconstructs links without navigating or loading external resources', () => {
    const root = document.createElement('div');
    const fragment = sourceToEditor(document, '<p>Bonjour <strong>{{ name }}</strong></p><a href="{{ resetUrl }}" data-mail-button="true">Reset</a>');
    expect(fragment).not.toBeNull();
    root.append(fragment!);
    expect(root.querySelector('a')?.hasAttribute('href')).toBe(false);
    expect(root.querySelector('a')?.getAttribute('data-mail-href')).toBe('{{ resetUrl }}');
    expect(editorToSource(root)).toBe('<p>Bonjour <strong>{{ name }}</strong></p><a href="{{ resetUrl }}" data-mail-button="true">Reset</a>');
  });
  it('rejects unsafe or unrepresentable source rather than silently dropping it', () => {
    for (const source of [
      '<img src="https://example.test/a" onerror="alert(1)">',
      '<p style="color:red">Text</p>',
      '<a href="javascript:alert(1)">Bad</a>',
      '<a href="https://example.test" target="_blank">Bad</a>',
      '<a href="https://example.test" data-mail-button="false">Bad</a>',
      '<script>alert(1)</script>',
      '{% if value %}<p>Text</p>{% endif %}',
      '<html><body>Text</body></html>',
      '<a href="https://example.test/?q={{name}}">Mixed</a>',
      '<a href="https://example.test/?q=&#123;&#123;name&#125;&#125;">Mixed</a>',
      '<p>Hello</p><!-- comment -->'
    ]) expect(sourceToEditor(document, source)).toBeNull();
  });
  it('rejects whitespace, ASCII controls and backslashes in link destinations', () => {
    for (const character of [' ', '\t', '\n', '\r', String.fromCharCode(31), String.fromCharCode(127), '\\']) {
      expect(sourceToEditor(document, '<a href="https://example.test/a' + character + 'b">Link</a>')).toBeNull();
    }
    expect(sourceToEditor(document, '<a href="https://example.test/a%20b">Link</a>')).not.toBeNull();
  });
  it('preserves escaped document markup and encoded static URLs', () => {
    const source = '<p>&lt;body&gt;</p><a href="https://example.test/?q=%7Btext%7D">Help</a>';
    const root = document.createElement('div');
    const fragment = sourceToEditor(document, source);
    expect(fragment).not.toBeNull();
    root.append(fragment!);
    expect(editorToSource(root)).toBe(source);
  });
  it('replaces only the owned editable children and clears unsupported content', () => {
    const root = document.createElement('div');
    expect(replaceEditorContent(root, '<p>One</p>')).toBe(true);
    expect(replaceEditorContent(root, '<p>Two</p>')).toBe(true);
    expect(editorToSource(root)).toBe('<p>Two</p>');
    expect(replaceEditorContent(root, '<img src="https://example.test/image">')).toBe(false);
    expect(root.childNodes.length).toBe(0);
  });
  it('wraps a selected word and converts the link without changing its destination', () => {
    const root = document.createElement('div');
    root.append(sourceToEditor(document, '<p>Hello there</p><a href="{{ url }}">Reset</a>')!);
    const range = document.createRange();
    range.setStart(root.firstChild!.firstChild!, 0);
    range.setEnd(root.firstChild!.firstChild!, 5);
    expect(formatSelection(root, range, 'strong')).not.toBeNull();
    expect(editorToSource(root)).toContain('<strong>Hello</strong>');
    range.selectNodeContents(root.lastChild!);
    expect(convertSelectedLink(root, range, true)).toBe(true);
    expect(editorToSource(root)).toContain('href="{{ url }}" data-mail-button="true"');
    expect(convertSelectedLink(root, range, false)).toBe(true);
    expect(editorToSource(root)).not.toContain('data-mail-button');
  });
  it('inserts a validated fragment only inside the editor', () => {
    const root = document.createElement('div');
    root.append(document.createTextNode('Hello '));
    const range = document.createRange();
    range.selectNodeContents(root);
    range.collapse(false);
    expect(insertFragment(root, range, sourceToEditor(document, '{{ name }}')!)).not.toBeNull();
    expect(editorToSource(root)).toBe('Hello {{ name }}');
    const external = document.createElement('p');
    range.selectNodeContents(external);
    expect(insertFragment(root, range, sourceToEditor(document, 'Bad')!)).toBeNull();
  });
  it('renders the actual editable component and publishes typing', async () => {
    let changed = '';
    render(VisualMailEditor, { source: '<p>Hello</p>', language: 'en', onChange: value => { changed = value; }, onFocus: () => {} });
    const editor = page.getByRole('textbox', { name: 'HTML body' });
    await expect.element(editor).toHaveTextContent('Hello');
    const editable = editor.element() as HTMLElement;
    editable.style.setProperty('--bo-radius-control', '13px');
    editable.style.setProperty('--bo-space-3-5', '19px');
    expect(getComputedStyle(editable).borderRadius).toBe('13px');
    expect(getComputedStyle(editable).paddingTop).toBe('19px');
    await editor.fill('Updated');
    expect(changed).toContain('Updated');
  });
  it('refuses unsupported native markup without changing the source', async () => {
    let changed = false;
    render(VisualMailEditor, { source: '{% if x %}Hello{% endif %}', language: 'en', onChange: () => { changed = true; }, onFocus: () => {} });
    await expect.element(page.getByRole('status')).toHaveTextContent('Use source mode');
    expect(changed).toBe(false);
  });
});
