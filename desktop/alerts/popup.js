/* Alert pop-up page: shows the alerts it is given, with Open, Snooze 1 hour and Mark as read. DOM calls only. */
(function () {
  "use strict";
  var list = document.getElementById("list");

  function el(tag, cls, text) {
    var e = document.createElement(tag);
    if (cls) e.className = cls;
    if (text !== undefined) e.textContent = text;
    return e;
  }

  function button(label, op, id, cls) {
    var b = el("button", cls || "", label);
    b.type = "button";
    b.addEventListener("click", function () { window.itolAlerts.act(op, id); });
    return b;
  }

  function render(alerts) {
    list.replaceChildren();
    (alerts || []).forEach(function (a) {
      var card = el("section", "alert");
      card.setAttribute("aria-label", a.title);
      var close = button("×", "dismiss", a.id, "close");
      close.setAttribute("aria-label", "Close");
      card.appendChild(close);
      card.appendChild(el("p", "app", "ITOL CRM"));
      card.appendChild(el("p", "title", a.title));
      if (a.body) card.appendChild(el("p", "body", a.body));
      var actions = el("div", "actions");
      actions.appendChild(button(a.isStudent ? "Open student" : "Open", "open", a.id, "primary"));
      actions.appendChild(button("Snooze 1 hour", "snooze", a.id));
      actions.appendChild(button("Mark as read", "read", a.id));
      card.appendChild(actions);
      list.appendChild(card);
    });
    window.itolAlerts.size(Math.ceil(list.getBoundingClientRect().height));
  }

  document.addEventListener("mouseenter", function () { window.itolAlerts.hover(true); });
  document.addEventListener("mouseleave", function () { window.itolAlerts.hover(false); });
  window.itolAlerts.onShow(render);
})();
