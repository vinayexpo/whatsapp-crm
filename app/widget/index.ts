const API_BASE_URL = import.meta.env.VITE_API_URL ?? "https://mintcream-jellyfish-201700.hostingersite.com";
const POLL_INTERVAL_MS = 4000;
const VISITOR_ID_STORAGE_KEY = "omnichat_widget_visitor_id";

interface WidgetMessageButton {
  id: string;
  label: string;
  nextNodeId: string;
}

interface WidgetMessage {
  id: string;
  direction: "inbound" | "outbound";
  text: string;
  timestamp: string;
  buttons?: WidgetMessageButton[] | null;
}

interface WidgetChat {
  requiresProfile: false;
  welcomeMessage: string | null;
  messages: WidgetMessage[];
}

function getScriptTag(): HTMLScriptElement {
  const current = document.currentScript as HTMLScriptElement | null;
  if (current) return current;
  const scripts = document.getElementsByTagName("script");
  return scripts[scripts.length - 1] as HTMLScriptElement;
}

function getVisitorId(): string {
  let visitorId = window.localStorage.getItem(VISITOR_ID_STORAGE_KEY);
  if (!visitorId) {
    visitorId = crypto.randomUUID();
    window.localStorage.setItem(VISITOR_ID_STORAGE_KEY, visitorId);
  }
  return visitorId;
}

async function widgetRequest<T>(widgetKey: string, visitorId: string, path: string, init?: RequestInit): Promise<T> {
  const response = await fetch(`${API_BASE_URL}/api/widget${path}`, {
    ...init,
    headers: {
      "Content-Type": "application/json",
      "X-Widget-Key": widgetKey,
      "X-Visitor-Id": visitorId,
      ...init?.headers,
    },
  });
  if (response.status === 422) {
    const error: { message?: string } | null = await response.json().catch(() => null);
    throw new Error(error?.message ?? "Check your details and try again.");
  }
  if (!response.ok) throw new Error("Chat is temporarily unavailable. Please try again.");
  return response.json();
}

function injectStyles() {
  const style = document.createElement("style");
  style.textContent = `
    .omnichat-widget-launcher {
      position: fixed; bottom: 20px; right: 20px; width: 56px; height: 56px;
      border-radius: 50%; background: #5B6EF5; color: #fff; border: none;
      cursor: pointer; box-shadow: 0 4px 16px rgba(0,0,0,0.2); font-size: 24px;
      z-index: 999999; display: flex; align-items: center; justify-content: center;
    }
    .omnichat-widget-panel {
      position: fixed; bottom: 88px; right: 20px; width: 340px; max-width: calc(100vw - 40px);
      height: 480px; max-height: calc(100vh - 120px); background: #fff; border-radius: 12px;
      box-shadow: 0 8px 32px rgba(0,0,0,0.25); z-index: 999999; display: none;
      flex-direction: column; overflow: hidden; font-family: -apple-system, BlinkMacSystemFont, sans-serif;
    }
    .omnichat-widget-panel.open { display: flex; }
    .omnichat-widget-header {
      background: #5B6EF5; color: #fff; padding: 14px 16px; font-weight: 600; font-size: 15px;
    }
    .omnichat-widget-messages {
      flex: 1; overflow-y: auto; padding: 12px; display: flex; flex-direction: column; gap: 8px;
    }
    .omnichat-widget-bubble {
      max-width: 80%; padding: 8px 12px; border-radius: 12px; font-size: 13px; line-height: 1.4;
      white-space: pre-wrap; word-break: break-word;
    }
    .omnichat-widget-bubble.contact { align-self: flex-end; background: #5B6EF5; color: #fff; }
    .omnichat-widget-bubble.bot { align-self: flex-start; background: #f0f1f5; color: #1a1a1a; }
    .omnichat-widget-input-row {
      display: flex; gap: 8px; padding: 10px; border-top: 1px solid #eee;
    }
    .omnichat-widget-input {
      flex: 1; border: 1px solid #ddd; border-radius: 8px; padding: 8px 10px; font-size: 13px; outline: none;
    }
    .omnichat-widget-send {
      background: #5B6EF5; color: #fff; border: none; border-radius: 8px; padding: 0 14px; cursor: pointer; font-size: 13px;
    }
    .omnichat-widget-panel [hidden] { display: none !important; }
    .omnichat-widget-profile, .omnichat-widget-startup {
      padding: 16px; color: #1a1a1a; font-size: 14px; line-height: 1.5; overflow-y: auto;
    }
    .omnichat-widget-profile label { display: block; margin: 12px 0; font-weight: 600; }
    .omnichat-widget-profile input {
      display: block; box-sizing: border-box; width: 100%; margin-top: 4px;
      min-height: 42px; font-size: 16px; color: #1a1a1a; background: #fff;
    }
    .omnichat-widget-profile input:focus-visible { outline: 2px solid #5B6EF5; outline-offset: 2px; }
    .omnichat-widget-profile .omnichat-widget-send, .omnichat-widget-startup .omnichat-widget-send {
      min-height: 42px; margin-top: 8px; background: #4355cf;
    }
    .omnichat-widget-profile .omnichat-widget-send { width: 100%; }
    .omnichat-widget-profile .omnichat-widget-send:disabled { opacity: 0.65; cursor: default; }
    .omnichat-widget-profile-error { color: #a61b29; margin: 0; }
    .omnichat-widget-buttons {
      display: flex; flex-direction: column; gap: 6px; margin-top: 6px; align-self: flex-start; max-width: 80%;
    }
    .omnichat-widget-option {
      background: #fff; color: #5B6EF5; border: 1px solid #5B6EF5; border-radius: 8px;
      padding: 6px 10px; font-size: 13px; cursor: pointer; text-align: left;
    }
    .omnichat-widget-option:hover { background: #eef0ff; }
    .omnichat-widget-option:disabled { opacity: 0.5; cursor: default; }
  `;
  document.head.appendChild(style);
}

function renderBubble(
  container: HTMLElement,
  message: WidgetMessage,
  onButtonClick?: (button: WidgetMessageButton) => void,
) {
  const bubble = document.createElement("div");
  bubble.className = `omnichat-widget-bubble ${message.direction === "inbound" ? "contact" : "bot"}`;
  bubble.textContent = message.text;
  bubble.dataset.messageId = message.id;
  container.appendChild(bubble);

  if (message.buttons && message.buttons.length > 0 && onButtonClick) {
    const buttonsEl = document.createElement("div");
    buttonsEl.className = "omnichat-widget-buttons";
    message.buttons.forEach((button) => {
      const optionButton = document.createElement("button");
      optionButton.className = "omnichat-widget-option";
      optionButton.textContent = button.label;
      optionButton.addEventListener("click", () => {
        Array.from(buttonsEl.querySelectorAll("button")).forEach((el) => (el.disabled = true));
        onButtonClick(button);
      });
      buttonsEl.appendChild(optionButton);
    });
    container.appendChild(buttonsEl);
  }

  container.scrollTop = container.scrollHeight;

  return bubble;
}

function initWidget(script: HTMLScriptElement) {
  const widgetKey = script.dataset.widgetKey;
  if (!widgetKey) {
    console.error("Creative Connects widget: missing data-widget-key attribute");
    return;
  }

  injectStyles();

  const visitorId = getVisitorId();
  const seenMessageIds = new Set<string>();
  const pendingInboundBubbles: Array<{ text: string; element: HTMLDivElement }> = [];
  let lastMessageId: string | null = null;

  const launcher = document.createElement("button");
  launcher.className = "omnichat-widget-launcher";
  launcher.setAttribute("aria-label", "Open chat");
  launcher.textContent = "💬";

  const panel = document.createElement("div");
  panel.className = "omnichat-widget-panel";

  const header = document.createElement("div");
  header.className = "omnichat-widget-header";
  header.textContent = "Chat with us";

  const startup = document.createElement("div");
  startup.className = "omnichat-widget-startup";
  const startupMessage = document.createElement("div");
  startupMessage.setAttribute("role", "status");
  const retryButton = document.createElement("button");
  retryButton.type = "button";
  retryButton.className = "omnichat-widget-send";
  retryButton.textContent = "Try again";
  startup.append(startupMessage, retryButton);

  const profile = document.createElement("form");
  profile.className = "omnichat-widget-profile";
  profile.hidden = true;
  profile.innerHTML = `
    <div>Enter your name and phone number to start the chat.</div>
    <label>Your name
      <input class="omnichat-widget-input" name="name" autocomplete="name" maxlength="120" required>
    </label>
    <label>Phone number with country code
      <input class="omnichat-widget-input" type="tel" name="phone" autocomplete="tel"
        placeholder="+91 98765 43210" maxlength="32" required>
    </label>
    <div class="omnichat-widget-profile-error" role="alert"></div>
    <button class="omnichat-widget-send" type="submit">Start chat</button>
  `;
  const nameInput = profile.querySelector<HTMLInputElement>('input[name="name"]')!;
  const phoneInput = profile.querySelector<HTMLInputElement>('input[name="phone"]')!;
  const profileError = profile.querySelector<HTMLDivElement>('[role="alert"]')!;
  const profileButton = profile.querySelector<HTMLButtonElement>('button[type="submit"]')!;

  const messagesEl = document.createElement("div");
  messagesEl.className = "omnichat-widget-messages";
  messagesEl.hidden = true;

  const inputRow = document.createElement("div");
  inputRow.className = "omnichat-widget-input-row";
  inputRow.hidden = true;

  const input = document.createElement("input");
  input.className = "omnichat-widget-input";
  input.placeholder = "Type a message…";

  const sendButton = document.createElement("button");
  sendButton.className = "omnichat-widget-send";
  sendButton.textContent = "Send";

  inputRow.appendChild(input);
  inputRow.appendChild(sendButton);
  panel.append(header, startup, profile, messagesEl, inputRow);
  document.body.appendChild(launcher);
  document.body.appendChild(panel);

  let bootstrapped = false;
  let chatReady = false;

  function trackMessage(message: WidgetMessage) {
    if (seenMessageIds.has(message.id)) return;

    if (message.direction === "inbound" && pendingInboundBubbles.length > 0) {
      const pending = pendingInboundBubbles.shift()!;
      pending.element.remove();
    }

    seenMessageIds.add(message.id);
    lastMessageId = message.id;
    renderBubble(messagesEl, message, (button) => sendText(button.id, button.label, button.label));
  }

  async function pollForReplies() {
    if (!lastMessageId) return;
    try {
      const { data } = await widgetRequest<{ data: WidgetMessage[] }>(
        widgetKey!,
        visitorId,
        `/messages?since=${encodeURIComponent(lastMessageId)}`,
      );
      data.forEach(trackMessage);
    } catch {
      // ignore transient polling failures
    }
  }

  function openChat(data: WidgetChat) {
    startup.hidden = true;
    profile.hidden = true;
    profile.reset();
    messagesEl.hidden = false;
    inputRow.hidden = false;
    chatReady = true;

    if (data.messages.length === 0 && data.welcomeMessage) {
      renderBubble(messagesEl, {
        id: "welcome",
        direction: "outbound",
        text: data.welcomeMessage,
        timestamp: new Date().toISOString(),
      });
    }
    data.messages.forEach(trackMessage);
    setInterval(pollForReplies, POLL_INTERVAL_MS);
    if (panel.classList.contains("open")) input.focus();
  }

  async function bootstrap() {
    if (bootstrapped) return;
    bootstrapped = true;
    startupMessage.textContent = "Opening chat…";
    retryButton.hidden = true;
    try {
      const { data } = await widgetRequest<{
        data: WidgetChat | { requiresProfile: true };
      }>(widgetKey!, visitorId, "/bootstrap");

      if (data.requiresProfile) {
        startup.hidden = true;
        profile.hidden = false;
        if (panel.classList.contains("open")) nameInput.focus();
      } else {
        openChat(data);
      }
    } catch {
      startupMessage.textContent = "We couldn’t open the chat. Please try again.";
      retryButton.hidden = false;
      bootstrapped = false;
    }
  }

  retryButton.addEventListener("click", bootstrap);
  profile.addEventListener("submit", async (event) => {
    event.preventDefault();
    if (profileButton.disabled || chatReady) return;

    profileButton.disabled = true;
    profileButton.textContent = "Starting chat…";
    profileError.textContent = "";
    try {
      const { data } = await widgetRequest<{ data: WidgetChat }>(widgetKey, visitorId, "/profile", {
        method: "POST",
        body: JSON.stringify({ name: nameInput.value.trim(), phone: phoneInput.value.trim() }),
      });
      openChat(data);
    } catch (error) {
      profileError.textContent = error instanceof Error ? error.message : "We couldn’t start the chat. Please try again.";
    } finally {
      profileButton.disabled = false;
      profileButton.textContent = "Start chat";
    }
  });

  let sending = false;

  async function sendText(text: string, displayText?: string, buttonLabel?: string) {
    if (!chatReady || sending || !text) return;
    sending = true;
    input.disabled = true;
    sendButton.disabled = true;
    const pendingBubble = renderBubble(messagesEl, {
      id: `pending-${Date.now()}`,
      direction: "inbound",
      text: displayText ?? text,
      timestamp: new Date().toISOString(),
    });
    pendingInboundBubbles.push({ text: displayText ?? text, element: pendingBubble });
    try {
      const { data } = await widgetRequest<{ data: { reply: string; message: WidgetMessage } }>(
        widgetKey!,
        visitorId,
        "/messages",
        { method: "POST", body: JSON.stringify({ text, buttonLabel }) },
      );
      trackMessage(data.message);
    } catch {
      // best-effort: leave the composer usable for retry
    } finally {
      sending = false;
      input.disabled = false;
      sendButton.disabled = false;
      input.focus();
    }
  }

  async function handleSend() {
    const text = input.value.trim();
    if (!text) return;
    input.value = "";
    await sendText(text);
  }

  sendButton.addEventListener("click", handleSend);
  input.addEventListener("keydown", (e) => {
    if (e.key === "Enter") {
      e.preventDefault();
      handleSend();
    }
  });

  launcher.addEventListener("click", () => {
    const isOpen = panel.classList.toggle("open");
    launcher.setAttribute("aria-expanded", String(isOpen));
    launcher.setAttribute("aria-label", isOpen ? "Close chat" : "Open chat");
    if (isOpen) bootstrap();
  });
}

const widgetScript = getScriptTag();
if (document.readyState === "loading") {
  document.addEventListener("DOMContentLoaded", () => initWidget(widgetScript), { once: true });
} else {
  initWidget(widgetScript);
}
