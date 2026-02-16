(function () {
  "use strict";

  function showMessage(form, text, ok) {
    var box = form.querySelector("[data-mailflow-msg]");
    if (!box) {
      return;
    }
    box.hidden = false;
    box.textContent = text || (ok ? "操作成功" : "操作失败");
    box.classList.remove("is-ok", "is-error");
    box.classList.add(ok ? "is-ok" : "is-error");
  }

  function requestJson(formData, action) {
    return fetch(action, {
      method: "POST",
      body: formData,
      headers: {
        "X-Requested-With": "XMLHttpRequest",
        Accept: "application/json",
      },
      credentials: "same-origin",
    }).then(function (res) {
      return res.json().catch(function () {
        return { ok: false, message: "返回格式错误" };
      });
    });
  }

  function bindForms(root) {
    var forms = (root || document).querySelectorAll(".mailflow-form");
    forms.forEach(function (form) {
      if (form.dataset.mailflowBound === "1") {
        return;
      }
      form.dataset.mailflowBound = "1";

      form.addEventListener("submit", function (ev) {
        ev.preventDefault();
        var btn = form.querySelector('button[type="submit"],button');
        if (btn) {
          btn.disabled = true;
        }

        var fd = new FormData(form);
        var action = form.getAttribute("action") || "";
        requestJson(fd, action)
          .then(function (json) {
            var ok = !!(json && json.ok);
            var msg = (json && json.message) || (ok ? "提交成功" : "提交失败");
            showMessage(form, msg, ok);
            if (ok) {
              try {
                document.dispatchEvent(new CustomEvent("mailflow:subscribed", { detail: json || {} }));
              } catch (e) {}
              form.reset();
            }
          })
          .catch(function () {
            showMessage(form, "网络请求失败，请稍后再试", false);
          })
          .finally(function () {
            if (btn) {
              btn.disabled = false;
            }
          });
      });
    });
  }

  function setupPopup(root) {
    if (!root || root.dataset.mailflowPopup !== "1") {
      return;
    }

    try {
      if (localStorage.getItem("mailflow-popup-seen") === "1") {
        return;
      }
    } catch (e) {}

    var card = root.querySelector(".mailflow-card");
    if (!card) {
      return;
    }

    var mask = document.createElement("div");
    mask.className = "mailflow-popup-mask";
    mask.innerHTML = '<div class="mailflow-popup-panel"></div>';
    var panel = mask.querySelector(".mailflow-popup-panel");
    panel.appendChild(card.cloneNode(true));

    var close = document.createElement("button");
    close.type = "button";
    close.className = "mailflow-popup-close";
    close.setAttribute("aria-label", "关闭");
    close.innerHTML =
      '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="lucide lucide-x-icon lucide-x"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>';
    panel.appendChild(close);

    function closePopup(markSeen) {
      mask.classList.remove("is-open");
      setTimeout(function () {
        if (mask.parentNode) {
          mask.parentNode.removeChild(mask);
        }
      }, 180);
      if (markSeen) {
        try {
          localStorage.setItem("mailflow-popup-seen", "1");
        } catch (e) {}
      }
    }

    close.addEventListener("click", function () {
      closePopup(true);
    });
    mask.addEventListener("click", function (ev) {
      if (ev.target === mask) {
        closePopup(true);
      }
    });
    document.addEventListener("mailflow:subscribed", function () {
      closePopup(true);
    });

    document.body.appendChild(mask);
    bindForms(mask);
    setTimeout(function () {
      mask.classList.add("is-open");
    }, 1200);
  }

  function setupCommentOptIn(root) {
    if (!root || root.dataset.mailflowComment !== "1") {
      return;
    }

    var form =
      document.querySelector("form#comment-form") ||
      document.querySelector('form[action*="comment"]') ||
      document.querySelector('form[action*="feedback"]');
    if (!form || form.querySelector('input[name="mailflow_comment_subscribe"]')) {
      return;
    }

    var wrap = document.createElement("label");
    wrap.className = "mailflow-comment-optin";
    wrap.innerHTML =
      '<input type="checkbox" name="mailflow_comment_subscribe" value="1" checked style="margin-right:6px;">评论后订阅更新';
    form.appendChild(wrap);
  }

  function init() {
    bindForms(document);
    var root = document.getElementById("mailflow-root");
    setupPopup(root);
    setupCommentOptIn(root);
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }
})();
