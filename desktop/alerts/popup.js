/* Alert pop-up page: shows the alerts it is given, styled like the CRM's
   Notifications panel, with Open, Snooze 1 hour and Mark as read. DOM calls only. */
(function () {
  "use strict";
  var list = document.getElementById("list");
  var count = document.getElementById("count");
  var shown = [];
  var dark = window.matchMedia ? window.matchMedia("(prefers-color-scheme: dark)") : null;
  var theme = "";

  function el(tag, cls, text) {
    var e = document.createElement(tag);
    if (cls) e.className = cls;
    if (text !== undefined) e.textContent = text;
    return e;
  }

  function button(label, op, id, cls) {
    var b = el("button", "btn" + (cls ? " " + cls : ""), label);
    b.type = "button";
    b.addEventListener("click", function () { window.itolAlerts.act(op, id); });
    return b;
  }

  function applyTheme() {
    var t = theme || (dark && dark.matches ? "dark" : "light");
    document.documentElement.setAttribute("data-theme", t);
  }
  if (dark && dark.addEventListener) dark.addEventListener("change", applyTheme);

  function render(payload) {
    var alerts = Array.isArray(payload) ? payload : (payload && payload.alerts) || [];
    theme = payload && !Array.isArray(payload) ? payload.theme || "" : "";
    applyTheme();
    shown = alerts;
    list.replaceChildren();
    count.textContent = alerts.length > 1 ? alerts.length + " new" : "";
    alerts.forEach(function (a) {
      var item = el("li", "item");
      item.setAttribute("aria-label", a.title);
      var main = el("div", "item__main");
      main.appendChild(el("span", "item__title", a.title));
      if (a.body) main.appendChild(el("span", "item__body", a.body));
      main.appendChild(el("span", "item__time", a.meta || "Just now"));
      var actions = el("div", "item__actions");
      actions.appendChild(button(a.isStudent ? "Open student" : "Open", "open", a.id, "btn--primary"));
      actions.appendChild(button("Snooze 1 hour", "snooze", a.id));
      actions.appendChild(button("Mark as read", "read", a.id));
      main.appendChild(actions);
      var dot = el("span", "item__dot");
      dot.setAttribute("aria-hidden", "true");
      item.appendChild(main);
      item.appendChild(dot);
      list.appendChild(item);
    });
    window.itolAlerts.size(Math.ceil(document.body.getBoundingClientRect().height));
  }

  document.getElementById("closeAll").addEventListener("click", function () {
    shown.forEach(function (a) { window.itolAlerts.act("dismiss", a.id); });
  });
  document.addEventListener("mouseenter", function () { window.itolAlerts.hover(true); });
  document.addEventListener("mouseleave", function () { window.itolAlerts.hover(false); });
  window.itolAlerts.onShow(render);
})();
