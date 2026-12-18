import { apiInitializer } from "discourse/lib/api";
import LoginMethod from "discourse/models/login-method";

export default apiInitializer((api) => {
  const key = "alnata-zalo-popup";
  if (!window.BroadcastChannel || !window.crypto?.randomUUID) return;
  let marker;
  try {
    marker = sessionStorage.getItem(key);
  } catch {
    return;
  }
  if (marker) {
    // Only close a returning popup after the initiating tab acknowledges it.
    if (api.getCurrentUser()) {
      sessionStorage.removeItem(key);
      const reply = new BroadcastChannel(marker);
      reply.onmessage = ({ data }) => {
        if (data === "received") window.close();
      };
      reply.postMessage("signed-in");
      setTimeout(() => reply.close(), 5000);
    }
    return;
  }
  if (api.getCurrentUser() || !LoginMethod.buildPostForm) return;

  let topic, current, cancel;
  api.onPageChange(() => {
    const path = location.pathname;
    if (/^\/t\//.test(path)) topic = location.href;
    else if (!/^\/(login|signup)\/?$/.test(path)) topic = null;
  });

  document.addEventListener("click", (event) => {
    const button = event.target.closest?.("#login-buttons button.oauth2_basic");
    if (!button || !/zalo/i.test(button.textContent + button.getAttribute("aria-label")) ||
        !event.isTrusted || event.defaultPrevented || button.disabled ||
        !matchMedia("(min-width: 768px) and (pointer: fine)").matches) return;
    if (current && !current.closed) {
      event.preventDefault();
      event.stopImmediatePropagation();
      current.focus();
      return;
    }

    const left = Math.round(window.screenX + (window.outerWidth - 540) / 2);
    const top = Math.round(window.screenY + Math.max(0, (window.outerHeight - 740) / 2));
    const child = window.open("", "_blank", "popup,width=540,height=740,left=" + left + ",top=" + top);
    if (!child) return;
    const id = key + crypto.randomUUID();
    let channel;
    try {
      child.opener = null;
      child.sessionStorage.setItem(key, id);
      child.document.body.textContent = "Đang mở Zalo…";
      channel = new BroadcastChannel(id);
    } catch {
      child.close();
      return;
    }
    event.preventDefault();
    event.stopImmediatePropagation();
    cancel?.();
    current = child;
    const timer = setTimeout(() => cancel(), 600000);
    cancel = () => {
      clearTimeout(timer);
      channel.close();
      current = null;
    };
    channel.onmessage = ({ data }) => {
      if (data !== "signed-in") return;
      channel.postMessage("received");
      cancel();
      if (/^\/(login|signup)\/?$/.test(location.pathname)) {
        location.replace(topic || "/");
      } else {
        location.reload();
      }
    };

    LoginMethod.buildPostForm("/auth/oauth2_basic", { origin: "/" }).then((form) => {
      try {
        if (child.closed || child !== current) return;
        child.document.body.appendChild(form);
        form.submit();
      } finally {
        if (form.ownerDocument === document) form.remove();
      }
    }).catch(() => {
      if (child !== current || child.closed) return;
      child.close();
      cancel();
      button.click();
    });
  }, true);
});

