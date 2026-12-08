(() => {
  const $ = (s) => document.querySelector(s);
  const messagesEl = $('#messages');
  const inputEl = $('#input');
  const convListEl = $('#convList');
  const modelSelect = $('#modelSelect');

  let currentConvId = null;
  let busy = false;

  // ---------- Markdown rendering (minimal, safe) ----------
  function escapeHtml(s) {
    return s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
  }
  function renderMarkdown(text) {
    let html = escapeHtml(text);
    // fenced code blocks
    html = html.replace(/```(\w*)\n([\s\S]*?)```/g, (_, lang, code) =>
      `<pre><code class="lang-${lang}">${code}</code></pre>`);
    // inline code
    html = html.replace(/`([^`\n]+)`/g, '<code>$1</code>');
    // images
    html = html.replace(/!\[([^\]]*)\]\(([^)\s]+)\)/g, '<img src="$2" alt="$1">');
    // links
    html = html.replace(/\[([^\]]+)\]\((https?:[^)\s]+)\)/g, '<a href="$2" target="_blank" rel="noopener">$1</a>');
    // bold / italic
    html = html.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
    html = html.replace(/(^|\W)\*([^*\n]+)\*(?=\W|$)/g, '$1<em>$2</em>');
    // line breaks
    html = html.replace(/\n{2,}/g, '</p><p>').replace(/\n/g, '<br>');
    return `<p>${html}</p>`;
  }

  // ---------- Message rendering ----------
  function thinkingIconHtml() {
    if (window.APP.thinkingIcon) {
      return `<img src="${window.APP.thinkingIcon}" alt="thinking">`;
    }
    return '<span class="spin">💭</span>';
  }

  function addMessage(role, content, opts = {}) {
    const welcome = $('#welcome');
    if (welcome) welcome.remove();
    const div = document.createElement('div');
    div.className = `msg ${role}`;
    const avatar = role === 'user'
      ? '👤'
      : (window.APP.thinkingIcon ? `<img src="${window.APP.thinkingIcon}" alt="">` : '🤖');
    div.innerHTML = `
      <div class="msg-avatar">${avatar}</div>
      <div class="msg-content">
        ${opts.tools ? opts.tools.map(t => `<span class="tool-badge">🔧 ${t}</span>`).join('') : ''}
        ${opts.thinking ? `<div class="thinking">${thinkingIconHtml()} Thinking…</div>` : ''}
        <div class="msg-body">${renderMarkdown(content)}</div>
      </div>`;
    messagesEl.appendChild(div);
    messagesEl.scrollTop = messagesEl.scrollHeight;
    return div.querySelector('.msg-body');
  }

  // ---------- Conversations ----------
  async function loadConversations() {
    const res = await fetch('/api/conversations');
    const data = await res.json();
    convListEl.innerHTML = '';
    (data.conversations || []).forEach(c => {
      const div = document.createElement('div');
      div.className = 'conv-item' + (c.id === currentConvId ? ' active' : '');
      div.dataset.id = c.id;
      div.innerHTML = `<span class="conv-title"></span><button class="conv-delete" title="Delete">&times;</button>`;
      div.querySelector('.conv-title').textContent = c.title;
      div.addEventListener('click', (e) => {
        if (e.target.classList.contains('conv-delete')) return;
        openConversation(c.id);
      });
      div.querySelector('.conv-delete').addEventListener('click', async () => {
        await fetch(`/api/conversations/${c.id}`, { method: 'DELETE' });
        if (c.id === currentConvId) { currentConvId = null; location.reload(); }
        else loadConversations();
      });
      convListEl.appendChild(div);
    });
  }

  async function openConversation(id) {
    const res = await fetch(`/api/conversations/${id}`);
    const data = await res.json();
    if (data.error) return;
    currentConvId = id;
    messagesEl.innerHTML = '';
    if (data.conversation.model) modelSelect.value = data.conversation.model;
    data.messages.forEach(m => {
      if (m.role === 'user' || m.role === 'assistant') {
        addMessage(m.role === 'user' ? 'user' : 'assistant', m.content);
      }
    });
    document.querySelectorAll('.conv-item').forEach(el =>
      el.classList.toggle('active', el.dataset.id == id));
  }

  async function newConversation() {
    const res = await fetch('/api/conversations', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ model: modelSelect.value })
    });
    const data = await res.json();
    currentConvId = data.id;
    messagesEl.innerHTML = '';
    loadConversations();
  }

  // ---------- Models ----------
  async function loadModels() {
    try {
      const res = await fetch('/api/models');
      const data = await res.json();
      const models = data.models || [];
      models.forEach(m => {
        const opt = document.createElement('option');
        opt.value = m; opt.textContent = m;
        modelSelect.appendChild(opt);
      });
    } catch (e) { /* local provider may be offline */ }
    // provider-configured models
    (window.APP.providers || []).forEach(p => {
      (p.models || '').split(',').map(s => s.trim()).filter(Boolean).forEach(m => {
        if (![...modelSelect.options].some(o => o.value === m)) {
          const opt = document.createElement('option');
          opt.value = m; opt.textContent = `${m} (${p.name})`;
          modelSelect.appendChild(opt);
        }
      });
    });
  }

  // ---------- MCP server tool toggles ----------
  async function loadMcpToggles() {
    try {
      const res = await fetch('/api/mcp');
      const data = await res.json();
      const box = document.querySelector('.tool-toggles');
      (data.servers || []).forEach(s => {
        const label = document.createElement('label');
        label.innerHTML = `<input type="checkbox" data-tool="mcp:${s.id}"> 🔌 ${s.name.replace(/[<>&"]/g, '')}`;
        box.appendChild(label);
      });
    } catch (e) { /* MCP list optional */ }
  }

  // ---------- Send ----------
  function enabledTools() {
    return [...document.querySelectorAll('.tool-toggles input:checked')].map(i => i.dataset.tool);
  }

  async function send() {
    const text = inputEl.value.trim();
    if (!text || busy) return;
    busy = true;
    inputEl.value = '';
    inputEl.style.height = 'auto';

    if (!currentConvId) {
      const res = await fetch('/api/conversations', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          title: text.slice(0, 60),
          model: modelSelect.value,
          tools: enabledTools()
        })
      });
      currentConvId = (await res.json()).id;
      loadConversations();
    }

    addMessage('user', text);
    const assistantEl = addMessage('assistant', '', {
      thinking: true,
      tools: enabledTools().filter(t => t !== 'web_search')
    });
    const thinkingEl = assistantEl.querySelector('.thinking');

    const payload = {
      conversation_id: currentConvId,
      message: text,
      model: modelSelect.value || undefined,
      tools: enabledTools()
    };

    try {
      if ($('#streamToggle').checked) {
        await streamChat(payload, assistantEl, thinkingEl);
      } else {
        const res = await fetch('/api/chat', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(payload)
        });
        const data = await res.json();
        if (thinkingEl) thinkingEl.remove();
        if (data.error) {
          assistantEl.innerHTML = `<span style="color:var(--danger)">⚠️ ${escapeHtml(data.error)}</span>`;
        } else {
          assistantEl.innerHTML = renderMarkdown(data.content || '');
        }
      }
    } catch (e) {
      if (thinkingEl) thinkingEl.remove();
      assistantEl.innerHTML = `<span style="color:var(--danger)">⚠️ ${escapeHtml(e.message)}</span>`;
    }
    busy = false;
    messagesEl.scrollTop = messagesEl.scrollHeight;
  }

  async function streamChat(payload, bodyEl, thinkingEl) {
    const res = await fetch('/api/stream', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload)
    });
    const reader = res.body.getReader();
    const decoder = new TextDecoder();
    let buffer = '';
    let full = '';

    while (true) {
      const { done, value } = await reader.read();
      if (done) break;
      buffer += decoder.decode(value, { stream: true });
      const lines = buffer.split('\n');
      buffer = lines.pop();
      for (const line of lines) {
        if (!line.startsWith('data:')) continue;
        const data = line.slice(5).trim();
        if (data === '[DONE]') continue;
        const json = JSON.parse(data);
        if (json.delta) {
          if (thinkingEl) { thinkingEl.remove(); }
          full += json.delta;
          bodyEl.innerHTML = renderMarkdown(full);
          messagesEl.scrollTop = messagesEl.scrollHeight;
        }
        if (json.error) {
          if (thinkingEl) thinkingEl.remove();
          bodyEl.innerHTML = `<span style="color:var(--danger)">⚠️ ${escapeHtml(json.error)}</span>`;
        }
        if (json.done && Array.isArray(json.images)) {
          json.images.forEach(img => {
            const el = document.createElement('img');
            el.src = img;
            bodyEl.appendChild(el);
          });
        }
      }
    }
    if (thinkingEl) thinkingEl.remove();
  }

  // ---------- Wiring ----------
  $('#sendBtn').addEventListener('click', send);
  inputEl.addEventListener('keydown', (e) => {
    if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); send(); }
  });
  inputEl.addEventListener('input', () => {
    inputEl.style.height = 'auto';
    inputEl.style.height = Math.min(inputEl.scrollHeight, 200) + 'px';
  });
  $('#newChatBtn').addEventListener('click', newConversation);
  $('#sidebarToggle').addEventListener('click', () => $('#sidebar').classList.toggle('hidden'));

  loadConversations();
  loadModels();
  loadMcpToggles();
})();