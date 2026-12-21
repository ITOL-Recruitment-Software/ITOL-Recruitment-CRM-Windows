/**
 * No-guarantee student fields on the contact forms (ITOL-Recruitment-CRM #10–#16).
 *
 * Markup contract, inside a <form data-no-guarantee>:
 *   [name=guaranteed]            select, "1" = Yes, "0" = No
 *   [data-ng]                    wrappers shown only when Guarantee = No; their
 *                                inputs are disabled while hidden, so they are
 *                                never submitted as stale values
 *   [data-ng-hidden-enrolled]    optional hidden enrolled_date used while the
 *                                visible one is hidden (create form)
 *   [data-ng-duration]           where "Time taken" is shown
 *
 * The server repeats every check (includes/no_guarantee.php); this only gives
 * immediate feedback. courseDuration() matches ng_course_duration() in PHP.
 */
(function () {
  "use strict";

  function parseDate(value) {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(value || "")) return null;
    const [y, m, d] = value.split("-").map(Number);
    const date = new Date(Date.UTC(y, m - 1, d));
    return date.getUTCFullYear() === y && date.getUTCMonth() === m - 1 && date.getUTCDate() === d ? { y, m, d, t: date.getTime() } : null;
  }

  const daysInMonth = (y, m) => new Date(Date.UTC(y, m, 0)).getUTCDate(); // m is 1-12

  function plural(n, unit) {
    return n + " " + unit + (n === 1 ? "" : "s");
  }

  /** { days, label } or null; same rules and wording as ng_course_duration(). */
  function courseDuration(enrolled, examPassed) {
    const a = parseDate(enrolled);
    const b = parseDate(examPassed);
    if (!a || !b || b.t < a.t) return null;
    const days = Math.round((b.t - a.t) / 86400000);

    // Whole calendar months from the enrolment date. A month that has no such
    // day ends on its last day (31 Jan + 1 month = 28 Feb). Same rule as PHP.
    const addMonths = (k) => {
      const total = a.m - 1 + k;
      const y = a.y + Math.floor(total / 12);
      const m = total % 12 + 1;
      return Date.UTC(y, m - 1, Math.min(a.d, daysInMonth(y, m)));
    };
    let months = (b.y - a.y) * 12 + (b.m - a.m);
    while (months > 0 && addMonths(months) > b.t) months -= 1;
    const restDays = Math.round((b.t - addMonths(months)) / 86400000);

    let label;
    if (days < 7) {
      label = plural(days, "day");
    } else if (months === 0) {
      label = plural(Math.floor(days / 7), "week") + (days % 7 ? ", " + plural(days % 7, "day") : "");
    } else {
      const y = Math.floor(months / 12), m = months % 12;
      label = [y && plural(y, "year"), m && plural(m, "month"), restDays && plural(restDays, "day")].filter(Boolean).join(", ");
    }
    return { days, label };
  }

  function setup(form) {
    const select = form.querySelector("[name=guaranteed]");
    if (!select) return;
    const groups = form.querySelectorAll("[data-ng]");
    const hiddenEnrolled = form.querySelector("[data-ng-hidden-enrolled]");
    const output = form.querySelector("[data-ng-duration]");
    const examInput = form.querySelector("[name=exams_passed_date]");

    function enrolledInput() {
      return form.querySelector("[name=enrolled_date]:not([disabled]):not([type=hidden])") ||
             form.querySelector("[name=enrolled_date]:not([disabled])");
    }

    function showDuration() {
      if (!output) return;
      const enrolled = enrolledInput()?.value || "";
      const exam = examInput?.value || "";
      examInput?.setCustomValidity("");
      if (!exam) {
        output.textContent = "Not completed yet: add the exam passed date.";
        return;
      }
      if (enrolled && exam < enrolled) {
        output.textContent = "The exam passed date is before the enrolled date.";
        examInput?.setCustomValidity("The exam passed date cannot be before the enrolled date.");
        return;
      }
      const result = courseDuration(enrolled, exam);
      output.textContent = result ? `${result.label} (${result.days} days)` : "Add the enrolled date to work this out.";
    }

    function apply() {
      const noGuarantee = select.value === "0";
      groups.forEach((group) => {
        group.hidden = !noGuarantee;
        group.querySelectorAll("input, select, textarea").forEach((el) => { el.disabled = !noGuarantee; });
      });
      if (hiddenEnrolled) hiddenEnrolled.disabled = noGuarantee;
      showDuration();
    }

    select.addEventListener("change", apply);
    form.addEventListener("input", (e) => {
      if (e.target.name === "enrolled_date" || e.target.name === "exams_passed_date") showDuration();
    });
    form.addEventListener("change", (e) => {
      if (e.target.name === "enrolled_date" || e.target.name === "exams_passed_date") showDuration();
    });
    apply();
  }

  if (typeof window !== "undefined") window.NoGuarantee = { courseDuration, setup };
  if (typeof document !== "undefined") {
    const init = () => document.querySelectorAll("form[data-no-guarantee]").forEach(setup);
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init);
    else init();
  }
  if (typeof module !== "undefined") module.exports = { courseDuration };
})();
