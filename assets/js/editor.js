/**
 * Jinx Translate – shared side-by-side translation editor for strings and content.
 * Configuration comes from window.JinxTranslateEditor (see Admin\TranslationEditor::render).
 *
 * Formatted texts are edited in a small rich text field. Tags taken over from the original
 * carry a data-jt reference and are written back byte for byte (with all attributes), new
 * formatting is reduced to clean minimal tags. For the AI and the validation every original
 * tag is represented by a numbered placeholder (<1>…</1>, <2/>), so attributes like href or
 * class can't be changed by the machine translation.
 */
(function () {
  'use strict';

  var cfg = window.JinxTranslateEditor;
  var root = document.getElementById('jinx-editor');
  if (!cfg || !root) {
    return;
  }

  var i18n = cfg.i18n;
  var request = Object.assign({ page: 1, filter: '', search: '' }, cfg.request);
  var rowsEl = document.getElementById('jinx-editor-rows');
  var messageEl = root.querySelector('.jinx-editor__message');
  var countEl = root.querySelector('.jinx-editor__count');
  var progressEl = root.querySelector('.jinx-editor__progress');
  var paginationEl = root.querySelector('.jinx-editor__pagination');

  var state = {
    items: [],
    pages: 1,
    dirty: {},      // id => translation as real HTML (survives paging, filtering)
    busy: false,
    cancelled: false,
    running: false  // a multi page job keeps the editor locked
  };

  var has = function (object, key) {
    return Object.prototype.hasOwnProperty.call(object, key);
  };

  function sprintf(format) {
    var args = Array.prototype.slice.call(arguments, 1);
    var index = 0;
    return format.replace(/%(?:(\d+)\$)?[sd]/g, function (match, position) {
      return String(args[position ? position - 1 : index++]);
    });
  }

  /* ---------- Tag placeholders ---------- */

  var TAG_RE = /(<!--[\s\S]*?-->|<\/?[a-zA-Z][a-zA-Z0-9-]*(?:\s[^>]*)?\/?>)/;
  var HAS_TAG_RE = /<[a-zA-Z][^>]*>/;
  var PLACEHOLDER_RE = /(<\/?\d+\/?>)/;
  var PLACEHOLDER_PARSE_RE = /^<(\/?)(\d+)(\/?)>$/;
  var PRINTF_RE = /(%(?:\d+\$)?[-+0#]*\d*(?:\.\d+)?[bcdeEfFgGosuxX]|\{\{?\s*[\w.-]+\s*\}?\}|\[[a-z_-]+[^\]]*\])/g;
  var VOID_TAGS = ['br', 'wbr', 'img', 'hr', 'input', 'source', 'embed', 'col', 'area', 'track', 'meta', 'link'];

  var decoder = document.createElement('textarea');
  function decodeEntities(text) {
    if (text.indexOf('&') === -1) {
      return text;
    }
    decoder.innerHTML = text;
    return decoder.value;
  }

  function encodeText(text) {
    return text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
  }

  function encodeAttr(text) {
    return encodeText(text).replace(/"/g, '&quot;');
  }

  /**
   * Maps the tags of one source text to numbered placeholders
   *
   * @param {string}  source   Original text (HTML)
   * @param {boolean} entities Whether text is HTML encoded (content) or raw (gettext strings)
   */
  function TagModel(source, entities) {
    this.entities = entities;
    this.tags = {};
    this.byRaw = {};
    this.next = 1;
    this.source = this.toSimple(source);
    this.sourceTokens = tokens(this.source);
    this.sourcePlaceholders = (this.source.match(PRINTF_RE) || []);
    this.sourceNbsp = source.indexOf('&nbsp;') !== -1 || source.indexOf(' ') !== -1;
  }

  TagModel.prototype.find = function (raw, kind, name, used) {
    var list = this.byRaw[raw] || (this.byRaw[raw] = []);
    var index = used[raw] || 0;
    used[raw] = index + 1;
    if (list[index]) {
      return list[index];
    }
    var id = this.next++;
    this.tags[id] = { raw: raw, kind: kind, name: name || '', close: name ? '</' + name + '>' : '' };
    list.push(id);
    return id;
  };

  TagModel.prototype.toSimple = function (html) {
    var self = this;
    var used = {};
    var stack = [];
    var out = '';

    (html || '').split(TAG_RE).forEach(function (part, index) {
      if (index % 2 === 0) {
        out += self.entities ? decodeEntities(part) : part;
        return;
      }
      var match = /^<(\/?)([a-zA-Z][a-zA-Z0-9-]*)/.exec(part);
      if (!match) {
        out += '<' + self.find(part, 'void', '', used) + '/>'; // HTML comment
        return;
      }
      var name = match[2].toLowerCase();
      if (match[1]) {
        if (stack.length && stack[stack.length - 1].name === name) {
          out += '</' + stack.pop().id + '>';
        } else {
          out += '<' + self.find(part, 'void', '', used) + '/>';
        }
        return;
      }
      if (VOID_TAGS.indexOf(name) !== -1 || /\/>$/.test(part)) {
        out += '<' + self.find(part, 'void', name, used) + '/>';
        return;
      }
      var id = self.find(part, 'open', name, used);
      stack.push({ id: id, name: name });
      out += '<' + id + '>';
    });

    return out;
  };

  /**
   * Placeholder form back to HTML. With `withIds` the tags carry a data-jt reference (rich text field).
   */
  TagModel.prototype.toHtml = function (simple, withIds) {
    var self = this;
    var out = '';
    (simple || '').split(PLACEHOLDER_RE).forEach(function (part, index) {
      if (index % 2 === 0) {
        out += self.entities ? encodeText(part) : part;
        return;
      }
      var match = PLACEHOLDER_PARSE_RE.exec(part);
      var tag = match && self.tags[match[2]];
      if (!tag) {
        out += encodeText(part); // keep unknown placeholders visible as text
      } else if (match[1]) {
        out += tag.close;
      } else {
        out += withIds ? tag.raw.replace(/^<([a-zA-Z][a-zA-Z0-9-]*)/, '<$1 data-jt="' + match[2] + '"') : tag.raw;
      }
    });
    return out;
  };

  /**
   * Problems of a translation compared to the source: missing/unknown tags, nesting, placeholders
   */
  TagModel.prototype.validate = function (simple) {
    var issues = { missing: [], unknown: [], unbalanced: false, placeholders: [], count: 0 };
    if (!simple || !simple.trim()) {
      return issues;
    }
    var self = this;
    var found = tokens(simple);

    var remaining = found.slice();
    this.sourceTokens.forEach(function (token) {
      var position = remaining.indexOf(token);
      if (position === -1) {
        issues.missing.push(token);
      } else {
        remaining.splice(position, 1);
      }
    });
    remaining.forEach(function (token) {
      var match = PLACEHOLDER_PARSE_RE.exec(token);
      if (!self.tags[match[2]]) {
        issues.unknown.push(token);
      }
    });

    var stack = [];
    found.forEach(function (token) {
      var match = PLACEHOLDER_PARSE_RE.exec(token);
      var tag = self.tags[match[2]];
      if (!tag || tag.kind !== 'open' || match[3]) {
        return;
      }
      if (!match[1]) {
        stack.push(match[2]);
      } else if (stack.pop() !== match[2]) {
        issues.unbalanced = true;
      }
    });
    if (stack.length) {
      issues.unbalanced = true;
    }

    var placeholders = simple.match(PRINTF_RE) || [];
    this.sourcePlaceholders.forEach(function (placeholder) {
      var position = placeholders.indexOf(placeholder);
      if (position === -1) {
        issues.placeholders.push(placeholder);
      } else {
        placeholders.splice(position, 1);
      }
    });

    issues.count = issues.missing.length + issues.unknown.length + issues.placeholders.length + (issues.unbalanced ? 1 : 0);
    return issues;
  };

  /**
   * Formatting of the original that can be taken over: [ { id, tag, text } ]
   */
  TagModel.prototype.sourceFormats = function () {
    var self = this;
    var formats = [];
    this.sourceTokens.forEach(function (token) {
      var match = PLACEHOLDER_PARSE_RE.exec(token);
      var tag = self.tags[match[2]];
      if (match[1] || !tag || !tag.name) {
        return;
      }
      var text = '';
      if (tag.kind === 'open') {
        var start = self.source.indexOf(token) + token.length;
        var end = self.source.indexOf('</' + match[2] + '>', start);
        text = self.source.slice(start, end).replace(new RegExp(PLACEHOLDER_RE.source, 'g'), '').trim();
      }
      formats.push({ id: match[2], tag: tag, text: text });
    });
    return formats;
  };

  function tokens(simple) {
    return simple.match(new RegExp(PLACEHOLDER_RE.source, 'g')) || [];
  }

  function modelFor(item) {
    if (!item._model) {
      item._model = new TagModel(item.source, !!item.html);
    }
    return item._model;
  }

  /* ---------- Rich text field ---------- */

  var NEW_INLINE = { strong: 'strong', b: 'strong', em: 'em', i: 'em', u: 'u', s: 's', sub: 'sub', sup: 'sup', code: 'code', mark: 'mark' };
  var FORMAT_LABELS = {
    a: i18n.fmtLink, strong: i18n.fmtBold, b: i18n.fmtBold, em: i18n.fmtItalic, i: i18n.fmtItalic,
    br: i18n.fmtBreak, code: 'Code', mark: i18n.fmtMark, span: 'Span', sub: 'Sub', sup: 'Sup', u: 'U', s: 'S', img: i18n.fmtImage
  };

  function isRich(item) {
    return !!item.html || HAS_TAG_RE.test(item.source);
  }

  /**
   * Copy sanitized nodes of an HTML string into the editable element
   */
  function fillRich(input, html) {
    var doc = new DOMParser().parseFromString('<body>' + html, 'text/html');
    input.innerHTML = '';
    input.appendChild(cleanNodes(doc.body));
  }

  function cleanNodes(parent) {
    var fragment = document.createDocumentFragment();
    Array.prototype.forEach.call(parent.childNodes, function (node) {
      if (node.nodeType === 3) {
        fragment.appendChild(document.createTextNode(node.nodeValue));
        return;
      }
      if (node.nodeType !== 1) {
        return;
      }
      var name = node.nodeName.toLowerCase();
      if (['script', 'style', 'iframe', 'object', 'embed', 'template'].indexOf(name) !== -1) {
        return;
      }
      var el = document.createElement(name);
      Array.prototype.forEach.call(node.attributes, function (attribute) {
        if (!/^on/i.test(attribute.name) && !/^\s*javascript:/i.test(attribute.value)) {
          el.setAttribute(attribute.name, attribute.value);
        }
      });
      el.appendChild(cleanNodes(node));
      fragment.appendChild(el);
    });
    return fragment;
  }

  /**
   * Editable element back to HTML: referenced original tags are restored exactly,
   * everything the browser added is reduced to minimal markup
   */
  function serializeRich(input, model) {
    function text(value) {
      if (!model.sourceNbsp) {
        value = value.replace(/ /g, ' ');
      }
      return model.entities ? encodeText(value) : value;
    }

    function walk(parent) {
      var out = '';
      Array.prototype.forEach.call(parent.childNodes, function (node, index) {
        if (node.nodeType === 3) {
          out += text(node.nodeValue);
          return;
        }
        if (node.nodeType !== 1) {
          return;
        }
        var name = node.nodeName.toLowerCase();
        var tag = node.dataset.jt && model.tags[node.dataset.jt];
        if (tag && tag.name === name) {
          out += tag.kind === 'void' ? tag.raw : tag.raw + walk(node) + tag.close;
        } else if (name === 'br') {
          out += '<br>';
        } else if (NEW_INLINE[name]) {
          var inner = walk(node);
          out += inner ? '<' + NEW_INLINE[name] + '>' + inner + '</' + NEW_INLINE[name] + '>' : '';
        } else if (name === 'a' && node.getAttribute('href')) {
          out += '<a href="' + encodeAttr(node.getAttribute('href')) + '">' + walk(node) + '</a>';
        } else if (name === 'div' || name === 'p') {
          out += (index > 0 ? '<br>' : '') + walk(node); // line breaks created by the browser
        } else {
          out += walk(node); // unknown wrappers (e.g. pasted spans) are dropped
        }
      });
      return out;
    }

    return walk(input).replace(/(<br>\s*)+$/, '');
  }

  /**
   * Wrap the current selection (or insert at the cursor) with a tag of the original
   */
  function applySourceFormat(input, model, format) {
    var selection = window.getSelection();
    if (!selection.rangeCount || !input.contains(selection.anchorNode)) {
      input.focus();
      placeCaretAtEnd(input);
    }
    var range = selection.getRangeAt(0);

    var template = document.createElement('template');
    template.innerHTML = format.tag.raw + (format.tag.kind === 'open' ? format.tag.close : '');
    var source = template.content.firstElementChild;
    if (!source) {
      return;
    }
    var el = cleanNodes(template.content).firstElementChild;
    el.setAttribute('data-jt', format.id);

    if (format.tag.kind !== 'open') {
      range.deleteContents();
      range.insertNode(el);
      range.setStartAfter(el);
      range.collapse(true);
    } else {
      if (range.collapsed) {
        el.textContent = format.text || format.tag.name;
      } else {
        el.appendChild(range.extractContents());
      }
      range.insertNode(el);
      range.selectNodeContents(el);
    }
    selection.removeAllRanges();
    selection.addRange(range);
    input.dispatchEvent(new Event('input', { bubbles: true }));
  }

  function placeCaretAtEnd(el) {
    var range = document.createRange();
    range.selectNodeContents(el);
    range.collapse(false);
    var selection = window.getSelection();
    selection.removeAllRanges();
    selection.addRange(range);
  }

  function formatLabel(format) {
    var label = FORMAT_LABELS[format.tag.name] || format.tag.name;
    if (format.text) {
      label += ': ' + (format.text.length > 24 ? format.text.slice(0, 22) + '…' : format.text);
    }
    return label;
  }

  /* ---------- Input abstraction (rich field or textarea) ---------- */

  function inputOf(row) {
    return row.querySelector('.jinx-input');
  }

  function getHtml(row, item) {
    var input = inputOf(row);
    return input.tagName === 'TEXTAREA' ? input.value : serializeRich(input, modelFor(item));
  }

  function setHtml(row, item, html) {
    var input = inputOf(row);
    if (input.tagName === 'TEXTAREA') {
      input.value = html;
      autosize(input);
    } else {
      var model = modelFor(item);
      fillRich(input, model.toHtml(model.toSimple(html), true));
    }
  }

  function inputText(row) {
    var input = inputOf(row);
    return (input.tagName === 'TEXTAREA' ? input.value : input.textContent).trim();
  }

  /* ---------- Requests & status ---------- */

  function post(action, extra) {
    var body = new FormData();
    body.append('action', action);
    body.append('nonce', cfg.nonce);
    body.append('mode', cfg.mode);
    Object.keys(request).forEach(function (key) {
      body.append('request[' + key + ']', request[key] == null ? '' : request[key]);
    });
    Object.keys(extra || {}).forEach(function (key) {
      body.append(key, extra[key]);
    });

    return fetch(cfg.ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin' })
      .then(function (response) { return response.json(); })
      .then(function (json) {
        if (!json || !json.success) {
          throw new Error((json && json.data) || 'Request failed');
        }
        return json.data;
      });
  }

  function setMessage(text, type, links) {
    messageEl.className = 'jinx-editor__message' + (type ? ' is-' + type : '');
    messageEl.textContent = text || '';
    (links || []).forEach(function (link) {
      var a = document.createElement('a');
      a.href = link.url;
      a.textContent = link.label;
      if (link.target) {
        a.target = link.target;
      }
      messageEl.appendChild(document.createTextNode(' '));
      messageEl.appendChild(a);
    });
  }

  function setProgress(done, total) {
    if (total === null) {
      progressEl.hidden = true;
      return;
    }
    progressEl.hidden = false;
    progressEl.firstElementChild.style.width = (total ? Math.round(done / total * 100) : 0) + '%';
  }

  function setBusy(busy) {
    busy = busy || state.running;
    state.busy = busy;
    root.classList.toggle('is-busy', busy);
    root.querySelectorAll('.jinx-editor__actions [data-action]').forEach(function (button) {
      if (button.dataset.action === 'cancel') {
        button.hidden = !busy;
      } else {
        button.disabled = busy || (button.dataset.action === 'ai-selected' && !selectedIds().length);
      }
    });
  }

  function isDirty() {
    return Object.keys(state.dirty).length > 0;
  }

  /* ---------- Draft buffer (unsaved changes survive reloads) ---------- */

  var storage = (function () {
    try {
      window.localStorage.setItem('__jinx', '1');
      window.localStorage.removeItem('__jinx');
      return window.localStorage;
    } catch (e) {
      return null;
    }
  })();

  var saveButton = root.querySelector('.jinx-editor__actions [data-action="save"]');
  var saveLabel = saveButton.textContent;

  function bufferKey() {
    return 'jinx-translate:' + cfg.mode + ':' + (request.post_id || request.domain || '') + ':' + request.lang;
  }

  /**
   * Store unsaved changes for the current page/domain and language
   */
  function persist() {
    var count = Object.keys(state.dirty).length;
    saveButton.textContent = count ? sprintf(i18n.saveAll, count) : saveLabel;
    if (!storage) {
      return;
    }
    try {
      if (count) {
        storage.setItem(bufferKey(), JSON.stringify({ time: Date.now(), dirty: state.dirty }));
      } else {
        storage.removeItem(bufferKey());
      }
    } catch (e) {
      // Storage full or blocked: changes stay in memory only
    }
  }

  function restoreBuffer() {
    state.dirty = {};
    if (storage) {
      try {
        var data = JSON.parse(storage.getItem(bufferKey()) || 'null');
        if (data && data.dirty) {
          state.dirty = data.dirty;
        }
      } catch (e) {
        // Ignore broken buffer
      }
    }
    persist();
    return Object.keys(state.dirty).length;
  }

  function showRestored(count) {
    if (!count) {
      return;
    }
    setMessage(sprintf(i18n.restored, count));
    var discard = document.createElement('button');
    discard.type = 'button';
    discard.className = 'button-link';
    discard.textContent = i18n.discard;
    discard.addEventListener('click', function () {
      state.dirty = {};
      persist();
      render();
      setMessage('');
    });
    messageEl.appendChild(document.createTextNode(' '));
    messageEl.appendChild(discard);
  }

  function renderStats(stats) {
    countEl.innerHTML = '';
    if (!stats || !stats.total) {
      return;
    }
    var bar = document.createElement('span');
    bar.className = 'jinx-editor__stat-bar';
    bar.innerHTML = '<span></span>';
    bar.firstChild.style.width = Math.round(stats.done / stats.total * 100) + '%';
    countEl.appendChild(bar);
    countEl.appendChild(document.createTextNode(sprintf(i18n.count, stats.done, stats.total)));
  }

  /* ---------- Rendering ---------- */

  function autosize(textarea) {
    textarea.style.height = 'auto';
    textarea.style.height = (textarea.scrollHeight + 2) + 'px';
  }

  function currentValue(item) {
    return has(state.dirty, item.id) ? state.dirty[item.id] : item.translation;
  }

  function button(className, icon, label, title) {
    var el = document.createElement('button');
    el.type = 'button';
    el.className = className;
    if (title) {
      el.title = title;
    }
    if (icon) {
      var span = document.createElement('span');
      span.className = 'dashicons ' + icon;
      span.setAttribute('aria-hidden', 'true');
      el.appendChild(span);
    }
    if (label) {
      el.appendChild(document.createTextNode(label));
    }
    return el;
  }

  /**
   * Highlight printf/shortcode placeholders inside the text nodes of an element
   */
  function markPlaceholders(container) {
    var walker = document.createTreeWalker(container, NodeFilter.SHOW_TEXT);
    var nodes = [];
    while (walker.nextNode()) {
      nodes.push(walker.currentNode);
    }
    nodes.forEach(function (node) {
      var parts = node.nodeValue.split(PRINTF_RE);
      if (parts.length < 2) {
        return;
      }
      var fragment = document.createDocumentFragment();
      parts.forEach(function (part, index) {
        if (!part) {
          return;
        }
        if (index % 2 === 1) {
          var mark = document.createElement('span');
          mark.className = 'jinx-ph';
          mark.textContent = part;
          fragment.appendChild(mark);
        } else {
          fragment.appendChild(document.createTextNode(part));
        }
      });
      node.parentNode.replaceChild(fragment, node);
    });
  }

  function renderIssues(row, item) {
    var model = modelFor(item);
    var issuesEl = row.querySelector('.jinx-row__issues');
    var issues = model.validate(model.toSimple(getHtml(row, item)));
    issuesEl.innerHTML = '';
    row.classList.toggle('has-issues', !!issues.count);
    if (!issues.count) {
      return issues;
    }

    var icon = document.createElement('span');
    icon.className = 'dashicons dashicons-warning';
    issuesEl.appendChild(icon);

    var missingFormats = model.sourceFormats().filter(function (format) {
      return issues.missing.indexOf('<' + format.id + '>') !== -1 || issues.missing.indexOf('<' + format.id + '/>') !== -1;
    });
    if (missingFormats.length) {
      issuesEl.appendChild(document.createTextNode(i18n.missingFormats + ' '));
      missingFormats.forEach(function (format) {
        var fix = button('jinx-format is-missing', '', formatLabel(format), i18n.applyFormat);
        fix.dataset.format = format.id;
        issuesEl.appendChild(fix);
      });
    }
    if (issues.placeholders.length) {
      issuesEl.appendChild(document.createTextNode(' ' + i18n.missingPlaceholders + ' '));
      issues.placeholders.forEach(function (placeholder) {
        var mark = button('jinx-ph', '', placeholder, i18n.insert);
        mark.dataset.insertText = placeholder;
        issuesEl.appendChild(mark);
      });
    }
    if (issues.unbalanced && !missingFormats.length) {
      issuesEl.appendChild(document.createTextNode(' ' + i18n.unbalanced));
    }
    return issues;
  }

  function renderToolbar(model) {
    var bar = document.createElement('div');
    bar.className = 'jinx-rich__bar';

    [['bold', 'editor-bold', i18n.fmtBold], ['italic', 'editor-italic', i18n.fmtItalic], ['link', 'admin-links', i18n.fmtLink], ['clear', 'editor-removeformatting', i18n.fmtClear]].forEach(function (command) {
      var el = button('jinx-rich__cmd', 'dashicons-' + command[1], '', command[2]);
      el.dataset.command = command[0];
      bar.appendChild(el);
    });

    var formats = model.sourceFormats();
    if (formats.length) {
      var label = document.createElement('span');
      label.className = 'jinx-rich__label';
      label.textContent = i18n.fromOriginal;
      bar.appendChild(label);
      var seen = {};
      formats.forEach(function (format) {
        if (seen[format.id]) {
          return;
        }
        seen[format.id] = true;
        var el = button('jinx-format', '', formatLabel(format), format.tag.raw);
        el.dataset.format = format.id;
        bar.appendChild(el);
      });
    }
    return bar;
  }

  function renderRow(item, number) {
    var model = modelFor(item);
    var rich = isRich(item);
    var row = document.createElement('div');
    row.className = 'jinx-row is-' + item.status;
    row.dataset.id = item.id;

    /* Checkbox + number */
    var check = document.createElement('label');
    check.className = 'jinx-editor__check';
    check.innerHTML = '<input type="checkbox"><span class="jinx-row__number"></span>';
    check.lastChild.textContent = number;

    /* Source */
    var source = document.createElement('div');
    source.className = 'jinx-row__source';

    var meta = document.createElement('div');
    meta.className = 'jinx-row__meta';
    if (item.context) {
      var context = document.createElement('span');
      context.className = 'jinx-row__context';
      context.textContent = item.context;
      meta.appendChild(context);
    }
    if (item.status === 'outdated') {
      var badge = document.createElement('span');
      badge.className = 'jinx-badge is-outdated';
      badge.textContent = i18n.outdated;
      meta.appendChild(badge);
    }
    if (item.status === 'copy') {
      var copyBadge = document.createElement('span');
      copyBadge.className = 'jinx-badge is-copy';
      copyBadge.textContent = i18n.copyBadge;
      copyBadge.title = i18n.copyHint;
      meta.appendChild(copyBadge);
    }

    var text = document.createElement('div');
    text.className = 'jinx-row__text' + (rich ? ' is-rich' : '');
    if (rich && item.source_html) {
      text.innerHTML = item.source_html; // sanitized server side (wp_kses_post)
    } else if (rich) {
      fillRich(text, item.source);
    } else {
      text.textContent = item.source;
    }
    markPlaceholders(text);

    source.appendChild(meta);
    source.appendChild(text);

    /* Translation */
    var target = document.createElement('div');
    target.className = 'jinx-row__target';

    var input;
    if (rich) {
      var wrap = document.createElement('div');
      wrap.className = 'jinx-rich';
      wrap.appendChild(renderToolbar(model));
      input = document.createElement('div');
      input.className = 'jinx-input jinx-rich__field';
      input.contentEditable = 'true';
      input.setAttribute('role', 'textbox');
      input.setAttribute('aria-multiline', 'true');
      wrap.appendChild(input);
      target.appendChild(wrap);
    } else {
      input = document.createElement('textarea');
      input.className = 'jinx-input';
      input.rows = 1;
      target.appendChild(input);
    }
    input.setAttribute('lang', request.lang);
    input.spellcheck = true;

    var issues = document.createElement('div');
    issues.className = 'jinx-row__issues';

    var tools = document.createElement('div');
    tools.className = 'jinx-row__tools';
    if (cfg.aiEnabled) {
      var ai = button('jinx-tool', 'dashicons-superhero-alt', i18n.aiRow, i18n.aiRowTitle);
      ai.dataset.rowAction = 'ai';
      tools.appendChild(ai);
    }
    var copy = button('jinx-tool', 'dashicons-admin-page', i18n.copyRow, i18n.copyRowTitle);
    copy.dataset.rowAction = 'copy';
    tools.appendChild(copy);
    var saveRow = button('jinx-tool jinx-tool--save', 'dashicons-saved', i18n.saveRow, i18n.saveRowTitle);
    saveRow.dataset.rowAction = 'save';
    tools.appendChild(saveRow);
    var revert = button('jinx-tool jinx-tool--revert', 'dashicons-undo', i18n.revert, i18n.revertTitle);
    revert.dataset.rowAction = 'revert';
    tools.appendChild(revert);
    var aiBadge = document.createElement('span');
    aiBadge.className = 'jinx-badge is-ai';
    aiBadge.textContent = i18n.aiBadge;
    tools.appendChild(aiBadge);

    target.appendChild(issues);
    target.appendChild(tools);

    row.appendChild(check);
    row.appendChild(source);
    row.appendChild(target);

    setHtml(row, item, currentValue(item) || '');
    if (has(state.dirty, item.id)) {
      row.classList.add('is-dirty');
    }
    return row;
  }

  /* ---------- Collapsible sections (Allgemein / Inhalt / Weitere Felder) ---------- */

  var collapsedKey = 'jinx-translate:collapsed:' + cfg.mode;

  function collapsedGroups() {
    try {
      return JSON.parse((storage && storage.getItem(collapsedKey)) || '[]');
    } catch (e) {
      return [];
    }
  }

  function setCollapsed(group, collapsed) {
    var list = collapsedGroups().filter(function (name) { return name !== group; });
    if (collapsed) {
      list.push(group);
    }
    try {
      if (storage) {
        storage.setItem(collapsedKey, JSON.stringify(list));
      }
    } catch (e) {
      // Not persisted
    }
  }

  function renderGroup(item, items) {
    var section = document.createElement('section');
    section.className = 'jinx-group';
    section.dataset.group = item.group;
    var collapsed = collapsedGroups().indexOf(item.group) !== -1;
    section.classList.toggle('is-collapsed', collapsed);

    var header = document.createElement('div');
    header.className = 'jinx-editor__group';

    var toggle = document.createElement('button');
    toggle.type = 'button';
    toggle.className = 'jinx-group__toggle';
    toggle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
    toggle.innerHTML = '<span class="jinx-group__caret" aria-hidden="true"></span><span class="jinx-group__title"></span><span class="jinx-group__count"></span>';
    toggle.querySelector('.jinx-group__title').textContent = item.group;
    var done = items.filter(function (entry) { return entry.status === 'done' || entry.status === 'copy'; }).length;
    toggle.querySelector('.jinx-group__count').textContent = done + '/' + items.length;
    toggle.addEventListener('click', function () {
      var isCollapsed = section.classList.toggle('is-collapsed');
      toggle.setAttribute('aria-expanded', isCollapsed ? 'false' : 'true');
      setCollapsed(item.group, isCollapsed);
      if (!isCollapsed) {
        body.querySelectorAll('textarea.jinx-input').forEach(autosize);
      }
    });
    header.appendChild(toggle);

    if (item.id.indexOf('meta:') === 0 && cfg.metaSettingsUrl) {
      var link = document.createElement('a');
      link.href = cfg.metaSettingsUrl;
      link.textContent = i18n.metaSettings;
      header.appendChild(link);
    }

    var body = document.createElement('div');
    body.className = 'jinx-group__body';
    section.appendChild(header);
    section.appendChild(body);
    return section;
  }

  /**
   * Rows in collapsed sections are skipped by keyboard navigation
   */
  function visibleRows() {
    return Array.prototype.filter.call(rowsEl.querySelectorAll('.jinx-row'), function (row) {
      return !row.closest('.jinx-group.is-collapsed');
    });
  }

  function render() {
    rowsEl.innerHTML = '';
    if (!state.items.length) {
      var empty = document.createElement('p');
      empty.className = 'jinx-editor__empty';
      empty.textContent = i18n.empty;
      rowsEl.appendChild(empty);
    }

    var offset = cfg.mode === 'strings' ? (request.page - 1) * (cfg.perPage || 50) : 0;
    var fragment = document.createDocumentFragment();
    var groups = state.items.map(function (item) { return item.group || ''; }).filter(function (group, index, all) {
      return group && all.indexOf(group) === index;
    });
    var lastGroup = null;
    var target = fragment;
    state.items.forEach(function (item, index) {
      // Collapsible sections (Allgemein / Inhalt / Weitere Felder) when there is more than one
      if (groups.length > 1 && item.group !== lastGroup) {
        var section = renderGroup(item, state.items.filter(function (entry) { return entry.group === item.group; }));
        fragment.appendChild(section);
        target = section.querySelector('.jinx-group__body');
        lastGroup = item.group;
      }
      target.appendChild(renderRow(item, offset + index + 1));
    });
    rowsEl.appendChild(fragment);
    rowsEl.querySelectorAll('.jinx-row').forEach(function (row) {
      var input = inputOf(row);
      if (input.tagName === 'TEXTAREA') {
        autosize(input);
      }
      renderIssues(row, itemFor(row.dataset.id));
    });

    document.getElementById('jinx-editor-check-all').checked = false;
    paginationEl.hidden = state.pages <= 1;
    root.querySelector('.jinx-editor__page').textContent = sprintf(i18n.page, request.page, state.pages, state.total);
    paginationEl.querySelector('[data-action="prev"]').disabled = request.page <= 1;
    paginationEl.querySelector('[data-action="next"]').disabled = request.page >= state.pages;
    setBusy(false);
  }

  function rowFor(id) {
    return rowsEl.querySelector('.jinx-row[data-id="' + CSS.escape(id) + '"]');
  }

  function itemFor(id) {
    for (var i = 0; i < state.items.length; i++) {
      if (state.items[i].id === id) {
        return state.items[i];
      }
    }
    return null;
  }

  /**
   * Set a translation (real HTML) from outside, e.g. AI or "copy original"
   */
  function setTranslation(item, html, fromAi) {
    state.dirty[item.id] = html;
    var row = rowFor(item.id);
    if (row) {
      setHtml(row, item, html);
      state.dirty[item.id] = getHtml(row, item);
      row.classList.add('is-dirty');
      row.classList.toggle('is-ai', !!fromAi);
      renderIssues(row, item);
    }
    persist();
  }

  function revertRow(item) {
    delete state.dirty[item.id];
    var row = rowFor(item.id);
    if (row) {
      setHtml(row, item, item.translation || '');
      row.classList.remove('is-dirty', 'is-ai');
      renderIssues(row, item);
    }
    persist();
  }

  function selectedIds() {
    return Array.prototype.map.call(rowsEl.querySelectorAll('.jinx-row input[type="checkbox"]:checked'), function (input) {
      return input.closest('.jinx-row').dataset.id;
    });
  }

  /* ---------- Data ---------- */

  function load() {
    setBusy(true);
    setMessage(i18n.loading);
    return post('jinx_editor_load').then(function (data) {
      state.items = data.items || [];
      state.pages = data.pages || 1;
      state.total = data.total || state.items.length;
      render();
      renderStats(data.stats);
      setMessage('');
    }).catch(function (error) {
      setBusy(false);
      setMessage(i18n.error + ' ' + error.message, 'error');
    });
  }

  /**
   * Save unsaved changes; with options.ids only those rows, the rest stays in the buffer
   */
  function save(options) {
    options = options || {};
    var ids = (options.ids || Object.keys(state.dirty)).filter(function (id) {
      return has(state.dirty, id);
    });
    if (!ids.length) {
      setMessage(i18n.saved, 'success');
      return Promise.resolve();
    }

    if (!options.silent) {
      var problems = ids.filter(function (id) {
        var item = itemFor(id);
        return item && modelFor(item).validate(modelFor(item).toSimple(state.dirty[id])).count;
      });
      if (problems.length && !window.confirm(sprintf(i18n.confirmIssues, problems.length))) {
        var first = rowFor(problems[0]);
        if (first) {
          inputOf(first).focus();
        }
        return Promise.resolve();
      }
    }

    var payload = {};
    ids.forEach(function (id) {
      payload[id] = state.dirty[id];
    });
    setBusy(true);
    setMessage(i18n.saving);

    return post('jinx_editor_save', { translations: JSON.stringify(payload) }).then(function (data) {
      Object.keys(payload).forEach(function (id) {
        if (state.dirty[id] === payload[id]) {
          delete state.dirty[id];
        }
        var item = itemFor(id);
        if (item) {
          item.translation = payload[id];
          item.status = payload[id].trim() ? 'done' : 'new';
        }
        var row = rowFor(id);
        if (row) {
          row.classList.remove('is-dirty', 'is-ai', 'is-new', 'is-outdated', 'is-done');
          row.classList.add(payload[id].trim() ? 'is-done' : 'is-new');
          var badge = row.querySelector('.jinx-badge.is-outdated');
          if (badge) {
            badge.remove();
          }
        }
      });
      persist();
      setBusy(false);
      renderStats(data.stats);
      setMessage(data.message || i18n.saved, 'success', data.links);
      if (isDirty() && !options.silent) {
        messageEl.appendChild(document.createTextNode(' · ' + sprintf(i18n.stillBuffered, Object.keys(state.dirty).length)));
      }
    }).catch(function (error) {
      setBusy(false);
      setMessage(i18n.error + ' ' + error.message, 'error');
      throw error;
    });
  }

  /**
   * Machine translate the given items in batches.
   * The AI works on the placeholder form, DeepL/Google get real HTML.
   */
  function translateItems(items, options) {
    options = options || {};
    var usePlaceholders = cfg.aiProvider === 'ai';
    var queue = items.filter(function (item) { return item && item.source && item.source.trim(); });
    if (!queue.length) {
      if (!options.silent) {
        setMessage(i18n.nothing);
      }
      return Promise.resolve(0);
    }

    var batches = [];
    var current = [];
    var chars = 0;
    queue.forEach(function (item) {
      if (current.length && (current.length >= cfg.aiBatch || chars + item.source.length > cfg.aiChars)) {
        batches.push(current);
        current = [];
        chars = 0;
      }
      current.push(item);
      chars += item.source.length;
    });
    batches.push(current);

    var done = 0;
    var translated = 0;
    if (!options.silent) {
      state.cancelled = false;
    }
    setBusy(true);
    queue.forEach(function (item) {
      var row = rowFor(item.id);
      if (row) {
        row.classList.add('is-translating');
      }
    });

    function next(index) {
      if (index >= batches.length || state.cancelled) {
        return Promise.resolve(translated);
      }
      if (!options.silent) {
        setMessage(sprintf(i18n.translating, Math.min(done + batches[index].length, queue.length), queue.length));
      }
      setProgress(done, queue.length);

      var byId = {};
      var payload = batches[index].map(function (item) {
        byId[item.id] = item;
        return {
          id: item.id,
          text: usePlaceholders ? modelFor(item).source : item.source,
          context: item.context || ''
        };
      });

      return post('jinx_editor_ai', { items: JSON.stringify(payload) }).then(function (data) {
        var translations = data.translations || {};
        Object.keys(translations).forEach(function (id) {
          var item = byId[id];
          if (!item) {
            return;
          }
          var html = usePlaceholders ? modelFor(item).toHtml(translations[id]) : translations[id];
          setTranslation(item, html, true);
          translated++;
        });
        batches[index].forEach(function (item) {
          var row = rowFor(item.id);
          if (row) {
            row.classList.remove('is-translating');
          }
        });
        done += batches[index].length;
        return next(index + 1);
      });
    }

    function finish() {
      setProgress(0, null);
      setBusy(false);
      rowsEl.querySelectorAll('.is-translating').forEach(function (row) {
        row.classList.remove('is-translating');
      });
    }

    return next(0).then(function (count) {
      finish();
      if (!options.silent) {
        setMessage(state.cancelled ? i18n.cancelled : sprintf(i18n.translated, count), state.cancelled ? '' : 'success');
      }
      return count;
    }).catch(function (error) {
      finish();
      setMessage(i18n.error + ' ' + error.message, 'error');
      throw error;
    });
  }

  function emptyItems() {
    return state.items.filter(function (item) {
      var value = (currentValue(item) || '').replace(/<[^>]*>/g, '');
      return !value.trim() || (item.status === 'outdated' && !has(state.dirty, item.id));
    });
  }

  /**
   * Strings only: walk all pages of the domain, translate untranslated strings and save each page
   */
  function translateDomain() {
    if (!window.confirm(i18n.confirmAll)) {
      return;
    }
    var original = { page: request.page, filter: request.filter, search: request.search };
    var total = 0;
    var pages = 1;
    state.cancelled = false;

    function step(page) {
      if (page > pages || state.cancelled) {
        return Promise.resolve();
      }
      Object.assign(request, { page: page, filter: '', search: '' });
      return post('jinx_editor_load').then(function (data) {
        pages = data.pages || 1;
        setMessage(sprintf(i18n.domainPage, page, pages));
        setProgress(page - 1, pages);
        state.items = data.items || [];
        var todo = state.items.filter(function (item) { return !item.translation; });
        return translateItems(todo, { silent: true });
      }).then(function (count) {
        total += count;
        return isDirty() ? save({ silent: true }) : null;
      }).then(function () {
        return step(page + 1);
      });
    }

    state.running = true;
    setBusy(true);
    step(1).then(function () {
      state.running = false;
      Object.assign(request, original);
      return load();
    }).then(function () {
      setMessage(state.cancelled ? i18n.cancelled : sprintf(i18n.domainDone, total), 'success');
    }).catch(function (error) {
      state.running = false;
      Object.assign(request, original);
      setProgress(0, null);
      load().then(function () {
        setMessage(i18n.error + ' ' + error.message, 'error');
      });
    });
  }

  /* ---------- Keyboard navigation ---------- */

  function focusRow(row) {
    if (!row) {
      return false;
    }
    var input = inputOf(row);
    input.focus();
    if (input.tagName === 'TEXTAREA') {
      input.setSelectionRange(input.value.length, input.value.length);
    } else {
      placeCaretAtEnd(input);
    }
    row.scrollIntoView({ block: 'center', behavior: 'smooth' });
    return true;
  }

  /**
   * Next row after the given one, preferring rows without translation
   */
  function nextRow(row) {
    var rows = visibleRows();
    var index = rows.indexOf(row);
    for (var i = index + 1; i < rows.length; i++) {
      if (!inputText(rows[i])) {
        return rows[i];
      }
    }
    return rows[index + 1] || null;
  }

  rowsEl.addEventListener('keydown', function (event) {
    var input = event.target.closest('.jinx-input');
    if (!input) {
      return;
    }
    var row = input.closest('.jinx-row');
    var mod = event.metaKey || event.ctrlKey;

    if (mod && event.shiftKey && event.key.toLowerCase() === 's') {
      event.preventDefault();
      event.stopPropagation();
      if (!state.busy) {
        save({ ids: [row.dataset.id] }).catch(function () {});
      }
    } else if (mod && event.key === 'Enter') {
      event.preventDefault();
      if (event.shiftKey) {
        if (cfg.aiEnabled && !state.busy) {
          translateItems([itemFor(row.dataset.id)]).catch(function () {});
        }
      } else {
        focusRow(nextRow(row));
      }
    } else if (event.altKey && (event.key === 'ArrowDown' || event.key === 'ArrowUp')) {
      event.preventDefault();
      var rows = visibleRows();
      focusRow(rows[rows.indexOf(row) + (event.key === 'ArrowDown' ? 1 : -1)]);
    } else if (input.isContentEditable && event.key === 'Enter') {
      // Line break instead of a new <div>
      event.preventDefault();
      document.execCommand('insertLineBreak');
    } else if (input.isContentEditable && mod && event.key.toLowerCase() === 'k') {
      event.preventDefault();
      runCommand(input, 'link');
    }
  });

  rowsEl.addEventListener('input', function (event) {
    var input = event.target.closest('.jinx-input');
    if (!input) {
      return;
    }
    var row = input.closest('.jinx-row');
    var item = itemFor(row.dataset.id);
    state.dirty[item.id] = getHtml(row, item);
    persist();
    row.classList.add('is-dirty');
    row.classList.remove('is-ai');
    if (input.tagName === 'TEXTAREA') {
      autosize(input);
    }
    renderIssues(row, item);
  });

  // Paste as plain text so no foreign markup ends up in the translation
  rowsEl.addEventListener('paste', function (event) {
    var input = event.target.closest('.jinx-rich__field');
    if (!input) {
      return;
    }
    event.preventDefault();
    document.execCommand('insertText', false, (event.clipboardData || window.clipboardData).getData('text/plain'));
  });

  rowsEl.addEventListener('drop', function (event) {
    if (event.target.closest('.jinx-rich__field')) {
      event.preventDefault();
    }
  });

  // Keep the selection in the field while clicking toolbar buttons
  rowsEl.addEventListener('mousedown', function (event) {
    if (event.target.closest('.jinx-rich__bar button, .jinx-row__issues button')) {
      event.preventDefault();
    }
  });

  function runCommand(input, command) {
    input.focus();
    if (command === 'link') {
      var url = window.prompt(i18n.linkPrompt, 'https://');
      if (url && url !== 'https://') {
        document.execCommand('createLink', false, url);
      }
    } else if (command === 'clear') {
      document.execCommand('removeFormat');
      document.execCommand('unlink');
    } else {
      document.execCommand(command);
    }
    input.dispatchEvent(new Event('input', { bubbles: true }));
  }

  /* ---------- Events ---------- */

  function updateUrl(params) {
    var url = new URL(window.location.href);
    Object.keys(params).forEach(function (key) {
      url.searchParams.set(key, params[key]);
    });
    window.history.replaceState(null, '', url);
  }

  root.addEventListener('click', function (event) {
    var button = event.target.closest('[data-action]');
    if (!button || button.disabled) {
      return;
    }
    switch (button.dataset.action) {
      case 'save':
        save().catch(function () {});
        break;
      case 'ai-empty':
        translateItems(emptyItems()).catch(function () {});
        break;
      case 'ai-selected':
        var ids = selectedIds();
        translateItems(state.items.filter(function (item) { return ids.indexOf(item.id) !== -1; })).catch(function () {});
        break;
      case 'ai-domain':
        translateDomain();
        break;
      case 'cancel':
        state.cancelled = true;
        break;
      case 'prev':
      case 'next':
        request.page += button.dataset.action === 'next' ? 1 : -1;
        load().then(function () {
          root.scrollIntoView({ behavior: 'smooth' });
        });
        break;
    }
  });

  rowsEl.addEventListener('click', function (event) {
    var row = event.target.closest('.jinx-row');
    if (!row) {
      return;
    }
    var item = itemFor(row.dataset.id);
    var input = inputOf(row);

    var command = event.target.closest('[data-command]');
    if (command) {
      runCommand(input, command.dataset.command);
      return;
    }

    var format = event.target.closest('[data-format]');
    if (format) {
      var model = modelFor(item);
      var found = model.sourceFormats().filter(function (entry) { return entry.id === format.dataset.format; })[0];
      if (found) {
        applySourceFormat(input, model, found);
      }
      return;
    }

    var insert = event.target.closest('[data-insert-text]');
    if (insert) {
      input.focus();
      if (input.tagName === 'TEXTAREA') {
        input.setRangeText(insert.dataset.insertText, input.selectionStart, input.selectionEnd, 'end');
        input.dispatchEvent(new Event('input', { bubbles: true }));
      } else {
        document.execCommand('insertText', false, insert.dataset.insertText);
      }
      return;
    }

    var action = event.target.closest('[data-row-action]');
    if (!action || state.busy) {
      return;
    }
    switch (action.dataset.rowAction) {
      case 'ai':
        translateItems([item]).catch(function () {});
        break;
      case 'copy':
        setTranslation(item, item.source, false);
        focusRow(row);
        break;
      case 'revert':
        revertRow(item);
        break;
      case 'save':
        save({ ids: [item.id] }).catch(function () {});
        break;
    }
  });

  rowsEl.addEventListener('change', function (event) {
    if (event.target.type === 'checkbox') {
      event.target.closest('.jinx-row').classList.toggle('is-selected', event.target.checked);
      setBusy(state.busy);
    }
  });

  document.getElementById('jinx-editor-check-all').addEventListener('change', function () {
    var checked = this.checked;
    rowsEl.querySelectorAll('.jinx-row input[type="checkbox"]').forEach(function (input) {
      input.checked = checked;
      input.closest('.jinx-row').classList.toggle('is-selected', checked);
    });
    setBusy(state.busy);
  });

  document.getElementById('jinx-editor-lang').addEventListener('change', function () {
    // Unsaved changes stay in the buffer of the previous language
    persist();
    request.lang = this.value;
    request.page = 1;
    updateUrl({ lang: this.value });
    var xliff = root.querySelector('.jinx-editor__xliff');
    if (xliff) {
      var link = new URL(xliff.href);
      link.searchParams.set('lang', this.value);
      xliff.href = link.toString();
    }
    var restored = restoreBuffer();
    load().then(function () {
      showRestored(restored);
    });
  });

  document.getElementById('jinx-editor-filter').addEventListener('change', function () {
    request.filter = this.value;
    request.page = 1;
    load();
  });

  var domainSelect = document.getElementById('jinx-editor-domain');
  if (domainSelect) {
    domainSelect.addEventListener('change', function () {
      var url = new URL(window.location.href);
      url.searchParams.set('domain', this.value);
      url.searchParams.set('lang', request.lang);
      window.location.href = url.toString();
    });
  }

  var searchInput = document.getElementById('jinx-editor-search');
  if (searchInput) {
    var timer;
    searchInput.addEventListener('input', function () {
      clearTimeout(timer);
      timer = setTimeout(function () {
        request.search = searchInput.value;
        request.page = 1;
        load();
      }, 300);
    });
  }

  document.addEventListener('keydown', function (event) {
    if ((event.metaKey || event.ctrlKey) && event.key === 's') {
      event.preventDefault();
      if (!state.busy) {
        save().catch(function () {});
      }
    }
  });

  window.addEventListener('beforeunload', function (event) {
    if (isDirty() && !storage) {
      event.preventDefault();
      event.returnValue = i18n.unsaved;
    }
  });

  var restored = restoreBuffer();
  load().then(function () {
    showRestored(restored);
  });
})();
