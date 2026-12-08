/* Project Assistant chat widget.
 * All bot text is inserted with textContent, never innerHTML, so database
 * values can't inject markup. The conversation is kept in sessionStorage so it
 * survives moving between portal pages, and is cleared when the tab closes.
 */
(function () {
  "use strict";

  const root = document.getElementById("mujbot");
  if (!root) return;

  const role = root.dataset.role;
  const csrf = root.dataset.csrf;
  const endpoint = root.dataset.endpoint;
  const storeKey = "mujbot:" + role;

  const toggle = root.querySelector(".mujbot-toggle");
  const panel = root.querySelector(".mujbot-panel");
  const closeBtn = root.querySelector(".mujbot-close");
  const log = root.querySelector(".mujbot-log");
  const form = root.querySelector(".mujbot-form");
  const input = form.querySelector("input");
  const sendBtn = form.querySelector("button");

  let history = load();
  let busy = false;

  // ---------------------------------------------------------------- storage
  function load() {
    try {
      const saved = JSON.parse(sessionStorage.getItem(storeKey) || "null");
      return saved && Array.isArray(saved.messages) ? saved : { open: false, messages: [] };
    } catch (e) {
      return { open: false, messages: [] };
    }
  }
  function save() {
    try {
      history.messages = history.messages.slice(-40);
      sessionStorage.setItem(storeKey, JSON.stringify(history));
    } catch (e) { /* storage unavailable: keep in memory only */ }
  }

  // ---------------------------------------------------------------- rendering
  function scrollDown() { log.scrollTop = log.scrollHeight; }

  function safeHref(href) {
    // Only links to pages inside the portal.
    return typeof href === "string" && /^\.\.\/[\w\-/]+\.php$/.test(href) ? href : null;
  }

  function renderMessage(msg) {
    const el = document.createElement("div");
    el.className = "mujbot-msg " + msg.from + (msg.error ? " error" : "");
    if (msg.from === "user") {
      el.textContent = msg.text;
      log.appendChild(el);
      return;
    }
    const reply = msg.reply || {};
    el.appendChild(document.createTextNode(reply.text || ""));
    if (Array.isArray(reply.items) && reply.items.length) {
      const ul = document.createElement("ul");
      reply.items.forEach(function (item) {
        const li = document.createElement("li");
        li.textContent = item;
        ul.appendChild(li);
      });
      el.appendChild(ul);
    }
    (reply.links || []).forEach(function (link) {
      const href = safeHref(link.href);
      if (!href) return;
      const row = document.createElement("div");
      const a = document.createElement("a");
      a.href = href;
      a.textContent = link.label + " →";
      row.appendChild(a);
      el.appendChild(row);
    });
    if (reply.via && reply.via.source) {
      const note = document.createElement("div");
      note.className = "mujbot-via";
      note.textContent = reply.via.source === "llm" ? "Answered by AI from your portal data"
        : reply.via.source === "model" ? "MujNet · " + Math.round(reply.via.confidence * 100) + "% sure"
        : reply.via.source === "model_guess" ? "MujNet guess · " + Math.round(reply.via.confidence * 100) + "% sure"
        : "";
      if (note.textContent) el.appendChild(note);
    }
    log.appendChild(el);
  }

  function renderChips(suggestions) {
    removeChips();
    if (!Array.isArray(suggestions) || !suggestions.length) return;
    const wrap = document.createElement("div");
    wrap.className = "mujbot-chips";
    suggestions.slice(0, 4).forEach(function (s) {
      const b = document.createElement("button");
      b.type = "button";
      b.textContent = s;
      b.addEventListener("click", function () { send(s); });
      wrap.appendChild(b);
    });
    log.appendChild(wrap);
  }
  function removeChips() {
    log.querySelectorAll(".mujbot-chips").forEach(function (c) { c.remove(); });
  }

  function showTyping() {
    const el = document.createElement("div");
    el.className = "mujbot-msg bot mujbot-typing";
    el.setAttribute("aria-label", "Assistant is typing");
    el.innerHTML = "<span></span><span></span><span></span>"; // static markup only
    log.appendChild(el);
    scrollDown();
    return el;
  }

  function renderAll() {
    log.textContent = "";
    if (!history.messages.length) {
      const welcome = {
        from: "bot",
        reply: {
          text: role === "faculty"
            ? "Hi! I can tell you about your projects, allocated students, feedback tickets and notices."
            : "Hi! I can help you find open projects and check your allocation, guide, team, marks and notifications.",
          suggestions: role === "faculty"
            ? ["Show my projects", "Which students are allocated to me?", "Any open seats?"]
            : ["Show open projects", "What is my project?", "Who is my guide?"]
        }
      };
      history.messages.push(welcome);
      save();
    }
    history.messages.forEach(renderMessage);
    const last = history.messages[history.messages.length - 1];
    if (last && last.from === "bot" && last.reply) renderChips(last.reply.suggestions);
    scrollDown();
  }

  // ---------------------------------------------------------------- open/close
  function setOpen(open) {
    panel.hidden = !open;
    toggle.setAttribute("aria-expanded", String(open));
    history.open = open;
    save();
    if (open) {
      renderAll();
      input.focus();
    }
  }
  toggle.addEventListener("click", function () { setOpen(panel.hidden); });
  closeBtn.addEventListener("click", function () { setOpen(false); toggle.focus(); });
  document.addEventListener("keydown", function (e) {
    if (e.key === "Escape" && !panel.hidden) { setOpen(false); toggle.focus(); }
  });

  // ---------------------------------------------------------------- sending
  /** The last few turns before the current question, as plain text, for follow-up context. */
  function recentTurns() {
    return history.messages.slice(0, -1).filter(function (m) { return !m.error; }).slice(-6).map(function (m) {
      if (m.from === "user") return { from: "user", text: m.text };
      const r = m.reply || {};
      return { from: "bot", text: [r.text || ""].concat(r.items || []).join("\n").slice(0, 400) };
    });
  }

  async function send(text) {
    text = (text || "").trim();
    if (!text || busy) return;
    busy = true;
    sendBtn.disabled = true;
    removeChips();

    const userMsg = { from: "user", text: text };
    history.messages.push(userMsg);
    renderMessage(userMsg);
    input.value = "";
    const typing = showTyping();

    let botMsg;
    try {
      const res = await fetch(endpoint, {
        method: "POST",
        credentials: "same-origin",
        headers: { "Content-Type": "application/json", "X-CSRF-Token": csrf },
        body: JSON.stringify({ message: text, role: role, history: recentTurns() })
      });
      const data = await res.json().catch(function () { return {}; });
      botMsg = res.ok
        ? { from: "bot", reply: data }
        : { from: "bot", error: true, reply: { text: data.error || "Sorry, something went wrong. Please try again." } };
    } catch (e) {
      botMsg = { from: "bot", error: true, reply: { text: "I couldn't reach the server. Check your connection and try again." } };
    }

    typing.remove();
    history.messages.push(botMsg);
    save();
    renderMessage(botMsg);
    if (!botMsg.error) renderChips(botMsg.reply.suggestions);
    scrollDown();
    busy = false;
    sendBtn.disabled = false;
    input.focus();
  }

  form.addEventListener("submit", function (e) {
    e.preventDefault();
    send(input.value);
  });

  if (history.open) setOpen(true);
})();
