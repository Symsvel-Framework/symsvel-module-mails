// The editor's live DOM never contains an actual href, external resource or arbitrary attribute.
// The detached template parser is inert; allowed nodes are reconstructed individually.
const tags = new Set(['p', 'br', 'strong', 'b', 'em', 'i', 'u', 'ul', 'ol', 'li', 'blockquote', 'h1', 'h2', 'h3', 'div', 'span', 'a']);
const blockTags = new Set(['p', 'div', 'ul', 'ol', 'li', 'blockquote', 'h1', 'h2', 'h3']);
const token = /^\{\{\s*[a-zA-Z_][a-zA-Z0-9_]*\s*\}\}$/;

function validHref(value: string): boolean {
  if (token.test(value)) return true;
  if (/[{}]/.test(value)) return false;
  if (!/^https?:\/\//i.test(value) || Array.from(value).some(character => {
    const code = character.charCodeAt(0);
    return code <= 32 || code === 127 || character === '\\';
  })) return false;
  try {
    const url = new URL(value);
    return Boolean(url.hostname) && !url.username && !url.password;
  } catch {
    return false;
  }
}

function copyNode(doc: Document, node: Node, toEditor: boolean): Node | null {
  if (node.nodeType === Node.TEXT_NODE) return doc.createTextNode(node.textContent ?? '');
  if (!(node instanceof Element) || node.namespaceURI !== 'http://www.w3.org/1999/xhtml' || !tags.has(node.localName)) return null;
  const tag = node.localName;
  const out = doc.createElement(tag);
  const hrefKey = toEditor ? 'href' : 'data-mail-href';
  for (const attr of Array.from(node.attributes)) {
    if (tag !== 'a' || (attr.name !== hrefKey && !(attr.name === 'data-mail-button' && attr.value === 'true'))) return null;
  }
  if (tag === 'a') {
    const href = node.getAttribute(hrefKey);
    if (href === null || !validHref(href)) return null;
    out.setAttribute(toEditor ? 'data-mail-href' : 'href', href);
    if (node.getAttribute('data-mail-button') === 'true') out.setAttribute('data-mail-button', 'true');
  }
  for (const child of Array.from(node.childNodes)) {
    const safe = copyNode(doc, child, toEditor);
    if (safe === null) return null;
    out.append(safe);
  }
  return out;
}

function copyChildren(doc: Document, parent: ParentNode, toEditor: boolean): DocumentFragment | null {
  const result = doc.createDocumentFragment();
  for (const child of Array.from(parent.childNodes)) {
    const safe = copyNode(doc, child, toEditor);
    if (safe === null) return null;
    result.append(safe);
  }
  return result;
}

export function sourceToEditor(doc: Document, source: string): DocumentFragment | null {
  if (/<!|<\s*\/?\s*(?:html|head|body)\b|<\?|{%|{#/i.test(source)) return null;
  const template = doc.createElement('template');
  template.innerHTML = source;
  return copyChildren(doc, template.content, true);
}

/** The Svelte action owns this empty editor subtree; no declarative children are mounted here. */
export function replaceEditorContent(root: HTMLElement, source: string): boolean {
  const safe = sourceToEditor(root.ownerDocument, source);
  root.replaceChildren(...(safe ? [safe] : []));
  return safe !== null;
}

export function editorToSource(root: HTMLElement): string | null {
  const doc = root.ownerDocument;
  const result = copyChildren(doc, root, false);
  if (result === null) return null;
  const template = doc.createElement('template');
  template.content.append(result);
  return template.innerHTML;
}

export function rangeInside(root: HTMLElement, range: Range): boolean {
  return root.contains(range.startContainer) && root.contains(range.endContainer);
}

export function insertFragment(root: HTMLElement, range: Range, fragment: DocumentFragment): Range | null {
  if (!rangeInside(root, range)) return null;
  const last = fragment.lastChild;
  if (last === null) return range;
  range.deleteContents();
  range.insertNode(fragment);
  range.setStartAfter(last);
  range.collapse(true);
  return range;
}

/** Wrap an inline selection only. Refuse cross-block/link selections rather than damage markup. */
export function formatSelection(root: HTMLElement, range: Range, tag: 'strong' | 'em' | 'u' | 'p' | 'ul' | 'ol'): Range | null {
  if (!rangeInside(root, range) || range.collapsed) return null;
  const parentOf = (node: Node) => node instanceof Element ? node : node.parentElement;
  const start = parentOf(range.startContainer);
  const end = parentOf(range.endContainer);
  if (!start || !end || start.closest('a') || end.closest('a')) return null;
  const nearestBlock = (node: Element) => {
    let current: Element | null = node;
    while (current && current !== root) {
      if (blockTags.has(current.localName)) return current;
      current = current.parentElement;
    }
    return root;
  };
  if (nearestBlock(start) !== nearestBlock(end)) return null;
  const fragment = range.cloneContents();
  if (Array.from(fragment.querySelectorAll('*')).some(el => blockTags.has(el.localName) || el.localName === 'a')) return null;
  // Lists and paragraphs are block-level. Do not nest them inside an existing paragraph.
  if (['p', 'ul', 'ol'].includes(tag) && nearestBlock(start) !== root) return null;
  const doc = root.ownerDocument;
  const wrapper = doc.createElement(tag);
  if (tag === 'ul' || tag === 'ol') {
    const li = doc.createElement('li');
    li.append(fragment);
    wrapper.append(li);
  } else wrapper.append(fragment);
  range.deleteContents();
  range.insertNode(wrapper);
  range.selectNodeContents(wrapper);
  return range;
}

export function convertSelectedLink(root: HTMLElement, range: Range, asButton: boolean): boolean {
  if (!rangeInside(root, range)) return false;
  const closest = (node: Node) => (node instanceof Element ? node : node.parentElement)?.closest('a[data-mail-href]');
  const start = closest(range.startContainer);
  const end = closest(range.endContainer);
  let link = start === end ? start : null;
  if (!link && range.startContainer === range.endContainer && range.startContainer instanceof Element && range.endOffset === range.startOffset + 1) {
    const candidate = range.startContainer.childNodes[range.startOffset];
    if (candidate instanceof Element && candidate.matches('a[data-mail-href]')) link = candidate;
  }
  if (!link || !root.contains(link)) return false;
  if (asButton) link.setAttribute('data-mail-button', 'true');
  else link.removeAttribute('data-mail-button');
  return true;
}
