(() => {
  "use strict";

  const meta = document.querySelector('meta[name="csrf-token"]');
  const csrf = meta ? meta.content : "";
  const baseMeta = document.querySelector('meta[name="app-base"]');
  const appBase = baseMeta ? baseMeta.content : "";

  function withBase(path) {
    return path.startsWith("/api/") || path.startsWith("/channels") ? appBase + path : path;
  }

  function toast(message, kind = "") {
    const root = document.getElementById("toast");
    if (!root) {
      return;
    }
    const item = document.createElement("div");
    item.className = "toast-item" + (kind ? " " + kind : "");
    item.textContent = message;
    root.appendChild(item);
    setTimeout(() => item.remove(), 3600);
  }

  async function api(url, options = {}) {
    const headers = Object.assign({ Accept: "application/json" }, options.headers || {});
    if (options.body && !headers["Content-Type"]) {
      headers["Content-Type"] = "application/json";
    }
    if (options.method && options.method !== "GET") {
      headers["X-CSRF-Token"] = csrf;
    }
    const response = await fetch(withBase(url), Object.assign({ credentials: "same-origin" }, options, { headers }));
    let data = null;
    try {
      data = await response.json();
    } catch (e) {
      data = null;
    }
    return { response, data };
  }

  function channelUrl(name) {
    return "/api/v1/channels/" + encodeURIComponent(name);
  }

  async function runAction(button, path, successText) {
    const name = button.dataset.channel || "";
    button.disabled = true;
    try {
      const { response, data } = await api(channelUrl(name) + path, { method: "POST" });
      if (response.ok && data && data.ok) {
        toast(successText || "操作成功", "ok");
        setTimeout(() => window.location.reload(), 700);
        return;
      }
      toast((data && data.message) || "操作失败", "error");
    } catch (e) {
      toast("请求失败：" + e.message, "error");
    } finally {
      button.disabled = false;
    }
  }

  function escapeHtml(value) {
    return String(value).replace(/[&<>"']/g, (ch) => ({
      "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;",
    }[ch]));
  }

  function feedback(el, kind, message, extraHtml) {
    if (!el) {
      return;
    }
    el.innerHTML = '<div class="inline-note ' + kind + '"><div style="flex:1">' + escapeHtml(message) + "</div>" + (extraHtml || "") + "</div>";
  }

  function closeModal() {
    const root = document.getElementById("modal-root");
    if (root) root.innerHTML = "";
  }

  function diffTable(diff) {
    if (!diff || !diff.length) return '<div class="hint">无字段变更</div>';
    const label = (change) => change === "added" ? "新增" : change === "removed" ? "删除" : "修改";
    const cell = (value) => value === null || value === undefined ? "（无）" : escapeHtml(String(value));
    return '<div class="table-wrap"><table><thead><tr>'
      + '<th>字段</th><th>变更</th><th>磁盘当前</th><th>待保存</th>'
      + '</tr></thead><tbody>'
      + diff.map((d) => '<tr>'
        + '<td class="mono">' + escapeHtml(d.field) + '</td>'
        + '<td><span class="pill ' + (d.change === "removed" ? "bad" : d.change === "added" ? "ok" : "warn") + '">' + label(d.change) + '</span></td>'
        + '<td class="mono">' + cell(d.current) + '</td>'
        + '<td class="mono">' + cell(d.next) + '</td>'
        + '</tr>').join("")
      + '</tbody></table></div>';
  }

  function showDiffModal(title, note, diff, confirmLabel, onConfirm, onCancel) {
    const root = document.getElementById("modal-root");
    if (!root) return;
    root.innerHTML = '<div class="modal-backdrop">'
      + '<div class="modal" role="dialog" aria-modal="true">'
      + '<div class="modal-hd"><h3 class="modal-title">' + escapeHtml(title) + '</h3>'
      + '<button class="btn btn-sm" data-modal="cancel">关闭</button></div>'
      + '<div class="modal-bd">' + note + diffTable(diff) + '</div>'
      + '<div class="modal-ft">'
      + '<button class="btn" data-modal="cancel">' + escapeHtml(onCancel ? onCancel.label : "取消") + '</button>'
      + '<button class="btn btn-primary" data-modal="confirm">' + escapeHtml(confirmLabel) + '</button>'
      + '</div></div></div>';
    root.querySelectorAll('[data-modal="cancel"]').forEach((btn) => btn.addEventListener("click", () => {
      closeModal();
      if (onCancel && onCancel.fn) onCancel.fn();
    }));
    const confirm = root.querySelector('[data-modal="confirm"]');
    if (confirm) confirm.addEventListener("click", () => {
      closeModal();
      onConfirm();
    });
  }

  function formatPlanWarnings(warnings) {
    return (Array.isArray(warnings) ? warnings : []).map((w) => {
      if (typeof w === "string") return w;
      const msg = String((w && w.message) || "");
      const field = String((w && w.field) || "");
      const code = String((w && w.code) || "");
      return (field ? field + ": " : "") + msg + (code ? "（" + code + "）" : "");
    }).filter((s) => s !== "");
  }

  async function putConfig(form, raw, digest, force, box, button) {
    const { response, data } = await api(channelUrl(form.dataset.channel) + "/config", {
      method: "PUT",
      body: JSON.stringify({ raw: raw, if_digest: digest, force: !!force }),
    });
    if (response.ok && data && data.ok) {
      const newDigest = String(data.data.digest || "");
      const saveWarnings = formatPlanWarnings(data.data && data.data.warnings);
      toast("配置已保存，正在生效", saveWarnings.length ? "warn" : "ok");
      feedback(box, saveWarnings.length ? "warn" : "ok",
        "已保存，正在等待新配置生效…" + (saveWarnings.length ? "（" + saveWarnings.length + " 条警告：" + saveWarnings.join("；") + "）" : ""));
      const channelName = form.dataset.channel || "";
      let tries = 0;
      const poll = setInterval(async () => {
        tries += 1;
        try {
          const res = await api(channelUrl(channelName));
          const payload = res.data && res.data.data ? res.data.data : {};
          const row = payload.channel || {};
          const committed = String(row.digest || "") !== "" && String(row.digest).slice(0, 12) === newDigest.slice(0, 12);
          if (committed || tries >= 12) {
            clearInterval(poll);
            feedback(box, committed ? "ok" : "warn", committed
              ? "新配置已生效"
              : "配置生效较慢，请稍后刷新查看进度");
            form.dataset.digest = newDigest;
          }
        } catch (e) {
          clearInterval(poll);
        }
      }, 2500);
      return;
    }
    const errors = (data && data.errors ? data.errors : [])
      .map((item) => (item.field ? item.field + ": " : "") + (item.message || ""))
      .join("；");
    const message = ((data && data.message) || "保存失败") + (errors ? " — " + errors : "");
    if (response.status === 409) {
      // 三列差异弹窗：表单值 / 当前配置 / 字段。覆盖或放弃重载。
      showDiffModal("配置已被修改",
        '<div class="inline-note warn">配置已在别处被修改。本次保存未生效，请确认差异后重新保存。</div>',
        data && data.diff ? data.diff : [],
        "覆盖保存",
        () => putConfig(form, raw, digest, true, box, button),
        { label: "放弃并重新加载", fn: () => window.location.reload() });
      toast("配置冲突", "error");
    } else {
      feedback(box, "bad", message);
      toast(message, "error");
    }
  }

  async function saveConfig(button, force) {
    const form = configForm(button);
    if (!form) {
      return;
    }
    const textarea = form.querySelector("#config-raw");
    const box = form.querySelector("#config-feedback") || form.querySelector("[data-feedback]");
    const raw = textarea ? textarea.value : "";
    const digest = form.dataset.digest || "";
    const channelName = form.dataset.channel || formChannelName(form);
    const nameInput = form.querySelector('input[name="channel"]');
    const nameError = channelNameError(channelName);
    if (nameError) {
      setFieldError(nameInput, nameError);
      feedback(box, "bad", nameError);
      return;
    }
    setFieldError(nameInput, "");
    form.dataset.channel = channelName;
    const policySel = form.querySelector("#wiz-publish-policy");
    if (formMode(form) === "edit" && policySel && policySel.getAttribute("data-original") === "auto" && policySel.value === "none") {
      if (!window.confirm("切换为“只处理，不发布”会移除此前自动创建的发布入口并应用映射，是否继续保存？")) {
        return;
      }
    }

    button.disabled = true;
    try {
      // 保存前自动 dry-run：拿到字段级 diff 后弹确认框，确认后才真正 PUT。
      const { response, data } = await api(channelUrl(form.dataset.channel) + "/validate", {
        method: "POST",
        body: JSON.stringify({ raw: raw }),
      });
      if (!response.ok || !data || !data.ok) {
        const errors = errorText(data);
        const msg = ((data && data.message) || "预检失败") + (errors ? " — " + errors : "");
        feedback(box, "bad", msg, storageFixButton(msg + ((data && data.code) || "")));
        toast("预检失败，未保存", "error");
        return;
      }
      const diff = data.data.diff || [];
      if (!force && diff.length) {
        showDiffModal("保存前确认",
          '<div class="inline-note">保存前请确认以下变更，确认后才会提交。</div>',
          diff, "确认保存", () => putConfig(form, raw, digest, false, box, button));
        return;
      }
      await putConfig(form, raw, digest, force, box, button);
    } catch (e) {
      feedback(box, "bad", "请求失败：" + e.message);
      toast("请求失败", "error");
    } finally {
      button.disabled = false;
    }
  }

  function configForm(button) {
    return button.closest("#config-form") || button.closest("#new-channel-form");
  }

  function formMode(form) {
    return form && form.dataset.mode === "edit" ? "edit" : "new";
  }

  function formChannelName(form) {
    const input = form.querySelector('input[name="channel"]');
    if (input) {
      return input.value.trim();
    }
    return form.dataset.channel || "";
  }

  // 2026-12-24：频道名规则（仅字母、数字、点、下划线、短横线，以字母或数字开头，最长 128 字符）。
  const CHANNEL_NAME_RE = /^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/;
  function channelNameError(name) {
    const value = String(name || "").trim();
    if (value === "") return "请填写频道名";
    if (!CHANNEL_NAME_RE.test(value)) {
      return "频道名仅允许字母、数字、点、下划线、短横线，且以字母或数字开头；不支持中文和空格，最长 128 字符";
    }
    return "";
  }
  function setFieldError(input, message) {
    if (!input) return;
    const field = input.closest(".field") || input.parentElement;
    let node = field ? field.querySelector('[data-field-error="1"]') : null;
    if (!node && field && message) {
      node = document.createElement("div");
      node.className = "hint";
      node.setAttribute("data-field-error", "1");
      node.style.color = "#b91c1c";
      field.appendChild(node);
    }
    if (node) node.textContent = message || "";
    if (message) input.setAttribute("aria-invalid", "true");
    else input.removeAttribute("aria-invalid");
    if (message && typeof input.focus === "function") {
      try { input.focus(); } catch (e) { /* 忽略聚焦失败 */ }
    }
  }
  document.addEventListener("input", (event) => {
    const target = event.target;
    if (target && target.matches && target.matches('input[name="channel"], #new-channel-name')) {
      setFieldError(target, "");
    }
  });

  function errorText(data) {
    return (data && data.errors ? data.errors : [])
      .map((item) => (item.field ? item.field + ": " : "") + (item.message || ""))
      .join("；");
  }

  async function validateConfig(button) {
    const form = configForm(button);
    if (!form) {
      return false;
    }
    const box = form.querySelector("#config-feedback") || form.querySelector("[data-feedback]");
    const name = formChannelName(form);
    const nameInput = form.querySelector('input[name="channel"]');
    const nameError = channelNameError(name);
    if (nameError) {
      setFieldError(nameInput, nameError);
      feedback(box, "bad", nameError);
      return false;
    }
    setFieldError(nameInput, "");
    const textarea = form.querySelector("textarea");
    const raw = textarea ? textarea.value : "";

    button.disabled = true;
    try {
      const { response, data } = await api(channelUrl(name) + "/validate", {
        method: "POST",
        body: JSON.stringify({ raw: raw }),
      });
      if (response.ok && data && data.ok) {
        const plan = data.data.plan || {};
        const warningList = formatPlanWarnings(plan.warnings);
        const warnings = warningList.length;
        const processes = (plan.processes || []).length;
        const diff = data.data.diff || [];
        const diffHtml = diff.length
          ? '<div class="diff-box">'
            + diff.map((d) => {
              const label = d.change === "added" ? "新增" : d.change === "removed" ? "删除" : "修改";
              const before = d.current === null ? "（无）" : escapeHtml(String(d.current));
              const after = d.next === null ? "（无）" : escapeHtml(String(d.next));
              return '<div class="diff-line"><span class="pill ' + (d.change === "removed" ? "bad" : d.change === "added" ? "ok" : "warn") + '">' + label + '</span>'
                + ' <span class="mono">' + escapeHtml(d.field) + '</span>: ' + before + ' → ' + after + '</div>';
            }).join("")
          + '</div>'
          + (warningList.length
            ? '<div class="inline-note warn">警告：' + warningList.map((w) => escapeHtml(w)).join("；") + '</div>'
            : '')
          : '<div class="hint">无字段变更</div>'
          + (warningList.length
            ? '<div class="inline-note warn">警告：' + warningList.map((w) => escapeHtml(w)).join("；") + '</div>'
            : '');
        const kindText = ({ service: "服务", batch: "批处理", mixed: "混合" })[String(plan.kind || "")] || String(plan.kind || "");
        feedback(
          box,
          warnings ? "warn" : "ok",
          "预检通过 · " + kindText + " · " + processes + " 个进程 · " + warnings + " 条警告"
            + " · 变更 " + diff.length + " 处",
          diffHtml
        );
        return true;
      }
      const errors = errorText(data);
      const msg = ((data && data.message) || "预检失败") + (errors ? " — " + errors : "");
      feedback(box, "warn", msg, storageFixButton(msg + ((data && data.code) || "")));
      return false;
    } catch (e) {
      feedback(box, "bad", "请求失败：" + e.message);
      return false;
    } finally {
      button.disabled = false;
    }
  }

  async function suggestChannelId(button) {
    const nameInput = document.getElementById("new-channel-name");
    const idInput = document.getElementById("new-channel-id");
    if (!idInput) {
      return;
    }
    const name = nameInput ? String(nameInput.value || "").trim() : "";
    if (!name) {
      if (button) toast("先填写频道名", "error");
      return;
    }
    const { response, data } = await api("/api/v1/channels/id/suggest?channel=" + encodeURIComponent(name));
    if (response.ok && data && data.ok) {
      idInput.value = String((data.data || {}).channel_id || "");
      idInput.removeAttribute("data-manual");
      if (button) toast("已重新生成频道 ID", "ok");
    } else if (button) {
      toast((data && data.message) || "生成频道 ID 失败", "error");
    }
  }

  function copyText(text) {
    if (!text) {
      return;
    }
    const done = () => toast("已复制", "ok");
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(text).then(done).catch(() => {});
      return;
    }
    const area = document.createElement("textarea");
    area.value = text;
    document.body.appendChild(area);
    area.select();
    document.execCommand("copy");
    area.remove();
    done();
  }

  async function createChannel(button) {
    const form = button.closest("#new-channel-form");
    if (!form) {
      return;
    }
    const passed = await validateConfig(button);
    if (!passed) {
      toast("预检未通过，请修正配置", "error");
      return;
    }

    const name = formChannelName(form);
    const textarea = form.querySelector("textarea");
    const raw = textarea ? textarea.value : "";
    const box = form.querySelector("[data-feedback]");
    const idInput = document.getElementById("new-channel-id");
    const channelId = idInput ? String(idInput.value || "").trim() : "";

    button.disabled = true;
    try {
      const { response, data } = await api(channelUrl(name) + "/config", {
        method: "PUT",
        body: JSON.stringify({ raw: raw, if_digest: "", force: false, channel_id: channelId }),
      });
      if (response.ok && data && data.ok) {
        const publishInfo = data.data && data.data.publish ? data.data.publish : null;
        const publishFailed = !!(publishInfo && publishInfo.attempted && publishInfo.ok === false);
        const publishOk = !!(publishInfo && publishInfo.ok === true);
        const publishText = publishOk
          ? (publishInfo.status === "publishing" ? "发布中（稍后生效）" : "已发布（启动后可访问）")
          : (publishFailed ? "未发布 · 发布失败" : "");
        const startInfo = data.data && data.data.auto_start ? data.data.auto_start : null;
        const startFailed = !!(startInfo && startInfo.attempted && startInfo.ok === false);
        const startText = startFailed
          ? ("自动启动失败" + (startInfo.reason ? "：" + startInfo.reason : ""))
          : ((startInfo && startInfo.attempted && startInfo.ok) ? "已自动启动" : "");
        toast("频道已创建"
          + (startText !== "" ? " · " + startText : "")
          + (publishText !== "" ? " · " + publishText : ""),
          (publishFailed || startFailed) ? "error" : "ok");
        setTimeout(() => {
          window.location.href = withBase("/channels/" + encodeURIComponent(name) + "?tab=config");
        }, (publishFailed || startFailed) ? 1600 : 700);
        return;
      }
      const errors = errorText(data);
      feedback(box, "bad", ((data && data.message) || "创建失败") + (errors ? " — " + errors : ""));
      toast("创建失败", "error");
    } catch (e) {
      feedback(box, "bad", "请求失败：" + e.message);
    } finally {
      button.disabled = false;
    }
  }

  // 2026-12-24：删除频道确认对话框（不使用浏览器原生 confirm）。
  // 展示频道名/ID、运行实例与 PID、归档目标与清理范围；必须输入频道名才能确认；
  // 执行中禁用防重复，失败保留配置并可重试，成功提示后回频道列表。
  async function openDeleteChannelDialog(button) {
    const name = String(button.dataset.channel || "");
    const root = document.getElementById("modal-root");
    if (!name || !root) {
      return;
    }
    let payload = null;
    let loadError = "";
    try {
      const res = await api(channelUrl(name));
      if (res.response.ok && res.data && res.data.ok && res.data.data) {
        payload = res.data.data;
      } else {
        loadError = (res.data && res.data.message) || "无法读取频道信息";
      }
    } catch (e) {
      loadError = "请求失败：" + (e.message || "未知错误");
    }
    const channel = payload && payload.channel ? payload.channel : {};
    const channelId = String(channel.channel_id || "");
    const tasks = payload && Array.isArray(payload.tasks) ? payload.tasks : null;
    let instancesHtml = "";
    if (loadError !== "") {
      instancesHtml = '<div class="inline-note warn"><div style="flex:1">无法获取运行实例信息（'
        + escapeHtml(loadError) + "）；删除时仍会先尝试停止该频道任务。</div></div>";
    } else if (!tasks) {
      instancesHtml = '<div class="inline-note warn"><div style="flex:1">无法获取运行实例信息；删除时仍会先尝试停止该频道任务。</div></div>';
    } else {
      const instances = [];
      tasks.forEach((task) => {
        const pid = Number(task.pid || 0);
        if (pid > 0) {
          instances.push({ role: String(task.role || "任务"), state: String(task.state || ""), pid: pid });
        }
      });
      if (instances.length === 0) {
        instancesHtml = "<div>当前无运行实例</div>";
      } else {
        instancesHtml = '<div>当前运行实例 ' + instances.length + " 个：</div>"
          + '<div class="mono" style="margin-top:4px">' + instances.map((inst) =>
            escapeHtml(inst.role + " · " + (inst.state || "运行中") + " · PID " + inst.pid)
          ).join("<br>") + "</div>";
      }
    }
    const archiveText = "config/tvlist/.archive/" + name + ".<时间戳>.tvlist";
    root.innerHTML = '<div class="modal-backdrop">'
      + '<div class="modal" role="dialog" aria-modal="true" aria-labelledby="delete-channel-title">'
      + '<div class="modal-hd"><h3 class="modal-title" id="delete-channel-title">删除频道：' + escapeHtml(name) + "</h3>"
      + '<button class="btn btn-sm" data-modal="cancel" type="button">取消</button></div>'
      + '<div class="modal-bd">'
      + '<div class="inline-note bad" style="margin-bottom:12px"><div style="flex:1">危险操作：删除后该频道将停止；'
      + "频道 ID 不会复用，旧地址不会指向新频道。</div></div>"
      + '<div class="kv">'
      + '<div class="k">频道</div><div class="v mono">' + escapeHtml(name) + "</div>"
      + '<div class="k">频道 ID</div><div class="v mono">' + (channelId !== "" ? escapeHtml(channelId) : "—") + "</div>"
      + '<div class="k">运行实例</div><div class="v">' + instancesHtml + "</div>"
      + '<div class="k">归档目标</div><div class="v mono">' + escapeHtml(archiveText) + "</div>"
      + "</div>"
      + '<div style="margin-top:12px"><strong>将执行：</strong>'
      + "<ol style=\"margin:6px 0 0 20px\">"
      + "<li>停止该频道全部运行任务</li>"
      + "<li>将频道配置归档到 <code>config/tvlist/.archive/</code>，归档后可在此目录找回原配置</li>"
      + "<li>清理该频道的内存盘输出目录</li>"
      + "<li>清理该频道的源池记录</li>"
      + "<li>移除该频道的发布入口并重新应用映射（旧访问地址失效）</li>"
      + "</ol>"
      + '<div class="hint" style="margin-top:6px">磁盘/自定义输出目录不自动删除；重新创建时不能复用原频道 ID，需要使用新 ID。</div></div>'
      + '<div class="field" style="margin-top:14px"><label for="delete-confirm-input">输入频道名确认</label>'
      + '<input id="delete-confirm-input" data-delete-confirm type="text" autocomplete="off" placeholder="输入 '
      + escapeHtml(name) + '"></div>'
      + '<div id="delete-dialog-status" style="margin-top:10px"></div>'
      + "</div>"
      + '<div class="modal-ft">'
      + '<button class="btn" data-modal="cancel" type="button">取消</button>'
      + '<button class="btn btn-danger" data-modal="confirm" type="button" disabled>确认删除</button>'
      + "</div></div></div>";
    const input = root.querySelector("[data-delete-confirm]");
    const confirmBtn = root.querySelector('[data-modal="confirm"]');
    const cancelBtns = root.querySelectorAll('[data-modal="cancel"]');
    const statusBox = document.getElementById("delete-dialog-status");
    const syncConfirm = () => {
      if (confirmBtn) {
        confirmBtn.disabled = !input || String(input.value || "").trim() !== name;
      }
    };
    if (input) {
      input.addEventListener("input", syncConfirm);
      input.addEventListener("keydown", (event) => {
        if (event.key === "Enter") {
          event.preventDefault();
          if (confirmBtn && !confirmBtn.disabled) confirmBtn.click();
        }
      });
      setTimeout(() => input.focus(), 0);
    }
    cancelBtns.forEach((btn) => btn.addEventListener("click", closeModal));
    if (confirmBtn) {
      confirmBtn.addEventListener("click", async () => {
        if (!input || String(input.value || "").trim() !== name) {
          return;
        }
        const setBusy = (busy) => {
          cancelBtns.forEach((btn) => { btn.disabled = busy; });
          confirmBtn.disabled = busy || !input || String(input.value || "").trim() !== name;
        };
        setBusy(true);
        confirmBtn.textContent = "正在删除…";
        if (statusBox) {
          statusBox.innerHTML = '<div class="inline-note"><div style="flex:1">正在删除频道并归档配置…</div></div>';
        }
        try {
          const { response, data } = await api(channelUrl(name) + "/config", { method: "DELETE" });
          if (response.ok && data && data.ok) {
            if (statusBox) {
              statusBox.innerHTML = '<div class="inline-note ok"><div style="flex:1">频道已删除并归档，正在返回频道列表…</div></div>';
            }
            toast("频道已删除并归档", "ok");
            setTimeout(() => {
              closeModal();
              window.location.href = withBase("/channels");
            }, 700);
            return;
          }
          const message = (data && data.message) || "删除失败";
          const code = String((data && data.code) || "");
          if (code === "config.delete_partial") {
            // 配置已归档、但归档后的清理未完成：不能再提示“配置已保留，可重试”（重试会 404）。
            if (statusBox) {
              statusBox.innerHTML = '<div class="inline-note bad"><div style="flex:1">'
                + escapeHtml(message + " 配置已归档；请刷新频道列表确认，不要重复删除。") + "</div></div>";
            }
            toast("配置已归档，但清理未完成，请刷新列表", "error");
            confirmBtn.textContent = "已归档";
            confirmBtn.disabled = true;
            cancelBtns.forEach((btn) => { btn.disabled = false; });
            return;
          }
          if (code === "config.not_found" || response.status === 404) {
            if (statusBox) {
              statusBox.innerHTML = '<div class="inline-note bad"><div style="flex:1">'
                + escapeHtml(message + " 频道配置不存在或已归档；请刷新频道列表确认。") + "</div></div>";
            }
            toast("频道配置不存在或已归档，请刷新列表", "error");
            confirmBtn.textContent = "已不存在";
            confirmBtn.disabled = true;
            cancelBtns.forEach((btn) => { btn.disabled = false; });
            return;
          }
          const timeoutLike = /未停止|超时|忙碌|busy|timeout/i.test(message);
          // 仅已知的“归档前失败”保留配置；其余失败提示刷新确认，避免误判。
          const hint = timeoutLike
            ? "仍有实例未停止，配置已保留，可重试。"
            : "请刷新频道列表确认：频道仍在时可重试；已消失则无需重复删除。";
          if (statusBox) {
            statusBox.innerHTML = '<div class="inline-note bad"><div style="flex:1">'
              + escapeHtml(message + " " + hint) + "</div></div>";
          }
          toast(timeoutLike ? "仍有实例未停止，可重试" : "删除失败，请刷新确认后重试", "error");
          confirmBtn.textContent = "重试删除";
          setBusy(false);
        } catch (e) {
          if (statusBox) {
            statusBox.innerHTML = '<div class="inline-note bad"><div style="flex:1">请求结果未知：'
              + escapeHtml((e.message || "未知错误") + "；请刷新频道列表确认，频道仍在时才可重试，不要重复删除。") + "</div></div>";
          }
          toast("请求结果未知，请刷新列表确认", "error");
          confirmBtn.textContent = "刷新后重试";
          setBusy(false);
        }
      });
    }
  }

  document.addEventListener("click", async (event) => {
    const target = event.target.closest("[data-action]");
    if (!target) {
      return;
    }
    const action = target.dataset.action;

    if (action === "refresh") {
      window.location.reload();
      return;
    }
    if (action === "start") {
      runAction(target, "/actions/start", "已提交启动");
      return;
    }
    if (action === "stop") {
      runAction(target, "/actions/stop", "已停止");
      return;
    }
    if (action === "restart") {
      runAction(target, "/actions/restart", "已提交重启");
      return;
    }
    if (action === "retry") {
      // W58：解除隔离并立即重试（restart 不会自动清隔离）
      runAction(target, "/actions/retry", "已提交重试");
      return;
    }
    if (action === "quality-check") {
      const name = target.dataset.channel || "";
      target.disabled = true;
      try {
        const { response, data } = await api(channelUrl(name) + "/quality-check", { method: "POST" });
        if (response.ok && data && data.ok) {
          const result = data.data.result || {};
          toast(result.ok ? "质量检查通过" : "质量检查发现异常", result.ok ? "ok" : "error");
          setTimeout(() => window.location.reload(), 700);
        } else {
          toast((data && data.message) || "质量检查失败", "error");
        }
      } catch (e) {
        toast("请求失败：" + e.message, "error");
      } finally {
        target.disabled = false;
      }
      return;
    }
    if (action === "validate-config") {
      validateConfig(target);
      return;
    }
    if (action === "create-channel") {
      createChannel(target);
      return;
    }
    if (action === "suggest-channel-id") {
      suggestChannelId(target);
      return;
    }
    if (action === "copy-text") {
      copyText(target.getAttribute("data-copy") || "");
      return;
    }
    if (action === "config-save") {
      saveConfig(target, false);
      return;
    }
    if (action === "config-save-force") {
      saveConfig(target, true);
      return;
    }
    if (action === "publish-channel") {
      const channel = target.dataset.channel || "";
      if (!channel) {
        return;
      }
      const originalLabel = target.textContent || "发布";
      target.disabled = true;
      target.textContent = "正在发布…";
      try {
        const { response, data } = await api(channelUrl(channel) + "/publish", { method: "POST" });
        if (response.ok && data && data.ok) {
          toast("已发布，正在生效…", "ok");
          if (target.closest("#quick-create-result")) {
            target.textContent = "已发布";
            return;
          }
          setTimeout(() => window.location.reload(), 900);
          return;
        }
        toast((data && data.message) || "发布失败", "error");
        target.disabled = false;
        target.textContent = originalLabel;
      } catch (e) {
        toast("请求失败：" + e.message, "error");
        target.disabled = false;
        target.textContent = originalLabel;
      }
      return;
    }
    if (action === "config-delete") {
      openDeleteChannelDialog(target);
      return;
    }
  });

  document.addEventListener("keydown", (event) => {
    if ((event.metaKey || event.ctrlKey) && String(event.key).toLowerCase() === "s") {
      const button = document.querySelector('[data-action="config-save"]');
      if (button) {
        event.preventDefault();
        button.click();
      }
    }
  });

  const search = document.getElementById("channel-search");
  if (search) {
    const filterButtons = Array.from(document.querySelectorAll("#status-filter button"));
    let status = "all";

    const apply = () => {
      const keyword = search.value.trim().toLowerCase();
      let visible = 0;
      document.querySelectorAll("#channel-rows tr").forEach((row) => {
        const okStatus = status === "all" || row.dataset.status === status;
        const okSearch = !keyword || (row.dataset.search || "").includes(keyword);
        const show = okStatus && okSearch;
        row.style.display = show ? "" : "none";
        if (show) {
          visible++;
        }
      });
      const empty = document.getElementById("channel-empty");
      if (empty) {
        empty.style.display = visible ? "none" : "block";
      }
    };

    search.addEventListener("input", apply);
    filterButtons.forEach((button) => {
      button.addEventListener("click", () => {
        status = button.dataset.filter || "all";
        filterButtons.forEach((item) => item.classList.toggle("active", item === button));
        apply();
      });
    });
  }

  // 新建/编辑频道分步向导（多输入/多输出）：把各步骤序列化为 tvlist 原文，写操作仍走控制面。
  const wizardForm = document.getElementById("new-channel-form");
  if (wizardForm && document.getElementById("wizard-steps")) {
    let step = 0;
    const steps = Array.from(document.querySelectorAll("#wizard-steps .wizard-step"));
    const panes = Array.from(document.querySelectorAll(".wizard-pane"));
    const nextBtn = document.querySelector('[data-wizard="next"]');
    const prevBtn = document.querySelector('[data-wizard="prev"]');
    const raw = document.getElementById("config-raw");
    const inputsBox = document.getElementById("wiz-inputs");
    const outputsBox = document.getElementById("wiz-outputs");
    const mergeBox = document.getElementById("wiz-merge-preview");

    // 新建频道：频道 ID 默认随频道名派生；用户手改过后不再自动覆盖（「重新生成」仍可强制刷新）。
    const wizardNameInput = document.getElementById("new-channel-name");
    const wizardIdInput = document.getElementById("new-channel-id");
    if (wizardNameInput && wizardIdInput && !wizardIdInput.hasAttribute("readonly")) {
      let idTimer = null;
      wizardIdInput.addEventListener("input", () => wizardIdInput.setAttribute("data-manual", "1"));
      wizardNameInput.addEventListener("input", () => {
        if (wizardIdInput.hasAttribute("data-manual")) {
          return;
        }
        clearTimeout(idTimer);
        idTimer = setTimeout(() => {
          if (wizardNameInput.value.trim() !== "") {
            suggestChannelId(null);
          }
        }, 350);
      });
    }

    const initEl = document.getElementById("wiz-init");
    function newOutputRow() {
      const memory = defaultOutputStorage.mode === "memory" && defaultOutputStorage.mount;
      return {
        name: "hls", type: "hls", profile: "",
        target: "",
        segment: "10", list: "6",
        deleteThreshold: memory ? "1" : (defaultOutputStorage.threshold || "3"),
        pathMode: "follow",
        storageMode: memory ? "memory" : "disk",
        storageMount: memory ? defaultOutputStorage.mount : "",
        storageRoot: "",
      };
    }
    const emptyInput = () => ({
      kind: "url", url: "", loop: "false", proto: "auto", priority: "10",
      role: "video", format: "auto", rtspTransport: "tcp", bufferSize: "0", timeout: "0",
      pattern: "smptebars", size: "1280x720", rate: "25", duration: "",
      audio: "sine", frequency: "1000", timecode: "true", font: "",
    });
    let inputs = [];
    let outputs = [];
    let profiles = [];
    let mediaRoot = "";
    let storage = { type: "disk", root: "", maxBytes: "", maxAge: "0" };
    let preview = { enabled: "false", interval: "60s", size: "320x180", format: "jpg", retention: "6h", path: "" };
    let tmpfsInfo = { mounts: [], default: null, serviceRoot: "", hint: "", memorySweepSeconds: 15, memoryHotInterval: 1 };
    let defaultOutputStorage = { mode: "disk", mount: "", threshold: "3" };
    let publishInfo = { settings: { defaultPath: "/", aliases: [] }, defaultPath: "/", followRootType: "disk", followRoot: "" };
    let pathHintTimer = null;
    try {
      const init = initEl ? JSON.parse(initEl.textContent || "{}") : {};
      inputs = Array.isArray(init.inputs) && init.inputs.length ? init.inputs : [emptyInput()];
      outputs = Array.isArray(init.outputs) && init.outputs.length ? init.outputs : [newOutputRow()];
      profiles = Array.isArray(init.profiles) ? init.profiles : [];
      mediaRoot = String(init.media || "").replace(/\/+$/, "");
      storage = Object.assign({ type: "disk", root: "", maxBytes: "", maxAge: "0" }, init.storage || {});
      preview = Object.assign({ enabled: "false", interval: "60s", size: "320x180", format: "jpg", retention: "6h", path: "" }, init.preview || {});
      tmpfsInfo = Object.assign(tmpfsInfo, init.tmpfs || {});
      defaultOutputStorage = Object.assign(defaultOutputStorage, init.defaultOutputStorage || {});
      publishInfo = Object.assign(publishInfo, init.publish || {});
    } catch (e) {
      inputs = [emptyInput()];
      outputs = [newOutputRow()];
    }
    const INPUT_KEYS = ["kind", "url", "loop", "proto", "priority", "role", "format", "rtspTransport", "bufferSize", "timeout", "pattern", "size", "rate", "duration", "audio", "frequency", "timecode", "font"];
    const OUTPUT_KEYS = ["name", "type", "profile", "target", "segment", "list", "deleteThreshold", "storageMode", "storageMount", "storageRoot", "pathMode"];
    const typeOptions = (selected) => ["hls", "dash", "rtmp", "udp", "image2"]
      .map((t) => '<option value="' + t + '"' + (t === selected ? " selected" : "") + ">" + t + "</option>").join("");
    const inputTypeOptions = (selected) => [["url", "网络流 / 本地文件"], ["test", "测试信号"]]
      .map(([v, label]) => '<option value="' + v + '"' + (v === selected ? " selected" : "") + ">" + label + "</option>").join("");
    const patternOptions = (selected) => ["smptebars", "testsrc2", "testsrc", "color"]
      .map((p) => '<option value="' + p + '"' + (p === selected ? " selected" : "") + ">" + p + "</option>").join("");
    const protocolOptions = (selected) => ["auto", "rtsp", "rtmp", "srt", "http", "https", "udp", "rtp", "file"]
      .map((p) => '<option value="' + p + '"' + (p === selected ? " selected" : "") + ">" + (p === "auto" ? "自动识别" : p) + "</option>").join("");
    const roleOptions = (selected) => [["video", "视频"], ["audio", "音频"], ["data", "数据"]]
      .map(([v, label]) => '<option value="' + v + '"' + (v === selected ? " selected" : "") + ">" + label + "</option>").join("");
    const profileOptions = (selected) => {
      const options = ['<option value="">（选择编码参数）</option>'];
      profiles.forEach((p) => {
        options.push('<option value="' + escapeHtml(p.name) + '@' + Number(p.latest || 0) + '"' + (selected === p.name + "@" + p.latest ? " selected" : "") + ">" + escapeHtml(p.name) + "（v" + Number(p.latest || 0) + "）</option>");
      });
      if (selected && !profiles.some((p) => p.name + "@" + p.latest === selected)) {
        options.push('<option value="' + escapeHtml(selected) + '" selected>' + escapeHtml(selected) + "（当前）</option>");
      }
      return options.join("");
    };

    const renderInputs = () => {
      if (!inputsBox) return;
      inputsBox.innerHTML = inputs.map((row, i) => {
        const kind = row.kind === "test" ? "test" : "url";
        const testFields = kind === "test" ? ("" +
          '<div class="field"><label>测试图案</label><select data-field="pattern">' + patternOptions(row.pattern || "smptebars") + "</select></div>" +
          '<div class="field"><label>分辨率</label><input type="text" data-field="size" value="' + escapeHtml(row.size || "1280x720") + '"></div>' +
          '<div class="field"><label>帧率</label><input type="number" data-field="rate" value="' + escapeHtml(row.rate || "25") + '"></div>' +
          '<div class="field"><label>时长（秒，留空为持续）</label><input type="text" data-field="duration" value="' + escapeHtml(row.duration || "") + '"></div>' +
          '<div class="field"><label>音频</label><select data-field="audio">' +
          '<option value="sine"' + ((row.audio || "sine") === "sine" ? " selected" : "") + ">正弦音</option>" +
          '<option value="none"' + (row.audio === "none" ? " selected" : "") + ">无音频</option></select></div>" +
          '<div class="field"><label>频率（Hz）</label><input type="number" data-field="frequency" value="' + escapeHtml(row.frequency || "1000") + '"></div>' +
          '<div class="field"><label>时间码</label><select data-field="timecode">' +
          '<option value="true"' + (row.timecode !== "false" ? " selected" : "") + ">显示</option>" +
          '<option value="false"' + (row.timecode === "false" ? " selected" : "") + ">不显示</option></select></div>" +
          '<div class="field"><label>字体文件（可选）</label><input type="text" data-field="font" value="' + escapeHtml(row.font || "") + '" placeholder="/usr/share/fonts/..."></div>"') : ("" +
          '<div class="field full"><label>输入 ' + (i + 1) + ' · 地址</label>' +
          '<input type="text" data-field="url" value="' + escapeHtml(row.url || "") + '" placeholder="rtsp:// / udp:// / http:// / /path/file.mp4"></div>' +
          '<div class="field"><label>协议</label><select data-field="format">' + protocolOptions(row.format || "auto") + "</select></div>" +
          '<div class="field"><label>用途</label><select data-field="role">' + roleOptions(row.role || "video") + "</select></div>" +
          '<div class="field"><label>循环播放（本地文件）</label><select data-field="loop">' +
          '<option value="false"' + (row.loop === "true" ? "" : " selected") + ">否</option>" +
          '<option value="true"' + (row.loop === "true" ? " selected" : "") + ">是</option></select></div>" +
          '<div class="field"><label>RTSP 传输</label><select data-field="rtspTransport">' +
          '<option value="tcp"' + ((row.rtspTransport || "tcp") === "tcp" ? " selected" : "") + ">TCP</option>" +
          '<option value="udp"' + (row.rtspTransport === "udp" ? " selected" : "") + ">UDP</option></select></div>" +
          '<div class="field"><label>UDP 缓冲（字节，0 默认）</label><input type="number" data-field="bufferSize" value="' + escapeHtml(row.bufferSize || "0") + '"></div>' +
          '<div class="field"><label>读超时（秒，0 默认）</label><input type="number" data-field="timeout" value="' + escapeHtml(row.timeout || "0") + '"></div>');
        return "" +
          '<div class="wiz-row" data-input-row="' + i + '">' +
          '<div class="form-grid">' +
          '<div class="field"><label>输入 ' + (i + 1) + ' · 类型</label><select data-field="kind">' + inputTypeOptions(kind) + "</select></div>" +
          '<div class="field"><label>优先级</label><input type="number" data-field="priority" value="' + escapeHtml(row.priority || "10") + '"></div>' +
          testFields +
          '</div>' +
          (inputs.length > 1 ? '<button type="button" class="btn btn-sm btn-danger" data-wiz-remove="input" data-index="' + i + '">移除</button>' : "") +
          "</div>";
      }).join("");
    };

    const tmpfsMountOptions = (selected) => {
      const mounts = Array.isArray(tmpfsInfo.mounts) ? tmpfsInfo.mounts.filter((m) => m && m.writable) : [];
      const opts = ['<option value="">自动选择</option>'];
      mounts.forEach((m) => {
        const sel = selected === m.mount ? " selected" : "";
        const free = window.TVA_fmtBytes ? window.TVA_fmtBytes(m.free) : String(m.free || 0) + " B";
        opts.push('<option value="' + escapeHtml(m.mount) + '"' + sel + ">" + escapeHtml(m.mount) + "（可用 " + escapeHtml(free) + "）</option>");
      });
      return opts.join("");
    };
    const renderOutputs = () => {
      if (!outputsBox) return;
      const sweepSec = Number(tmpfsInfo.memorySweepSeconds || 15);
      const hotSec = Number(tmpfsInfo.memoryHotInterval || 1);
      outputsBox.innerHTML = outputs.map((row, i) => {
        const type = row.type || "hls";
        const isFileType = ["hls", "dash"].includes(type);
        const mode = row.storageMode || defaultOutputStorage.mode || "disk";
        const memory = isFileType && mode === "memory";
        const storageFields = !isFileType ? "" : ("" +
          '<div class="field"><label>输出存储</label><select data-field="storageMode">' +
          '<option value="memory"' + (mode === "memory" ? " selected" : "") + ">内存盘（推荐）</option>" +
          '<option value="disk"' + (mode !== "memory" ? " selected" : "") + ">磁盘</option></select></div>" +
          (memory
            ? '<div class="field"><label>内存盘挂载点</label><select data-field="storageMount">' + tmpfsMountOptions(row.storageMount || "") + "</select></div>"
            : "") +
          '<div class="field"><label>自定义目录（可选）</label><input type="text" data-field="storageRoot" value="' + escapeHtml(row.storageRoot || "") + '" placeholder="' + (memory ? "留空自动使用服务目录下的频道目录" : "留空使用 媒体目录/hls/频道名") + '"></div>' +
          '<div class="field full"><span class="hint">' +
          (memory
            ? "输出写内存盘；停止或删除频道会清空内存输出；兜底清理 " + sweepSec + " 秒、健康检查 " + hotSec + " 秒；容器共享内存可能较小，需预留足够容量。"
            : "输出写磁盘目录；可用内存盘时建议改用内存盘以提升出流性能。") +
          "</span></div>");
        const pathMode = isFileType ? ((row.pathMode === "custom" || (!row.pathMode && (row.target || row.storageRoot))) ? "custom" : "follow") : "";
        const pathFields = !isFileType ? "" : ("" +
          '<div class="field"><label>输出目录</label><select data-field="pathMode">' +
          '<option value="follow"' + (pathMode === "follow" ? " selected" : "") + ">跟随服务访问（默认）</option>" +
          '<option value="custom"' + (pathMode === "custom" ? " selected" : "") + ">自定义目录</option></select></div>" +
          (pathMode === "custom"
            ? '<div class="field"><label>自定义目录</label><input type="text" data-field="target" value="' + escapeHtml(row.target || "") + '" placeholder="绝对路径，例如 /dev/shm/... 或 /var/media/..."></div>'
            : "") +
          '<div class="field full"><span class="hint" data-path-hint="' + i + '">跟随服务访问（缺省根下 &lt;频道ID&gt;/，类型由服务访问存储根决定）</span></div>' +
          (pathMode === "custom" ? storageFields : ""));
        return "" +
          '<div class="wiz-row" data-output-row="' + i + '">' +
          '<div class="form-grid">' +
          '<div class="field"><label>输出 ' + (i + 1) + ' · 名称</label>' +
          '<input type="text" data-field="name" value="' + escapeHtml(row.name || "") + '"></div>' +
          '<div class="field"><label>类型</label><select data-field="type">' + typeOptions(type) + "</select></div>" +
          '<div class="field"><label>编码参数</label>' +
          '<select data-field="profile">' + profileOptions(row.profile || "") + "</select></div>" +
          pathFields +
          '<div class="field"><label>切片时长</label>' +
          '<input type="number" data-field="segment" value="' + escapeHtml(row.segment || "10") + '"></div>' +
          '<div class="field"><label>列表长度</label>' +
          '<input type="number" data-field="list" value="' + escapeHtml(row.list || "6") + '"></div>' +
          '<div class="field"><label>过期删除余量</label>' +
          '<input type="number" data-field="deleteThreshold" min="1" max="100" value="' + escapeHtml(row.deleteThreshold === undefined || row.deleteThreshold === "" ? (memory ? "1" : "3") : row.deleteThreshold) + '" title="列表之外再多保留几个切片后删除（内存默认 1 / 磁盘默认 3；0 不允许）"></div>' +
          '</div>' +
          (outputs.length > 1 ? '<button type="button" class="btn btn-sm btn-danger" data-wiz-remove="output" data-index="' + i + '">移除</button>' : "") +
          "</div>";
      }).join("");
    };

    const mergePreview = () => {
      if (!mergeBox) return;
      const groups = {};
      outputs.forEach((o) => {
        const p = (o.profile || "（未填参数）").trim();
        if (!groups[p]) groups[p] = [];
        groups[p].push(o.name || "未命名");
      });
      const parts = Object.keys(groups).map((p) => groups[p].length > 1
        ? p + "：" + groups[p].join(" + ") + " → 合并为 1 个编码单元"
        : p + "：" + groups[p][0] + "（独立单元）");
      mergeBox.textContent = "合并预览：" + (parts.length ? parts.join("；") : "尚无输出") + "。相同编码参数的多路输出只编码一次。";
    };

    const buildRaw = () => {
      const lines = [];
      const desc = (document.getElementById("wiz-desc") || {}).value || "";
      lines.push("#type " + ((document.getElementById("wiz-type") || {}).value || "transcode"));
      if (desc.trim()) lines.push("#description " + desc.trim());
      lines.push("#enabled " + ((document.getElementById("wiz-enabled") || {}).value || "false"));
      const publishPolicy = (document.getElementById("wiz-publish-policy") || {}).value || "auto";
      if (publishPolicy === "none") lines.push("#publish.policy none");
      inputs.forEach((row, i) => {
        if (row.kind === "test") {
          lines.push("#inputs." + i + ".kind test");
          lines.push("#inputs." + i + ".test.pattern " + (row.pattern || "smptebars"));
          if (row.size) lines.push("#inputs." + i + ".test.size " + row.size);
          if (row.rate) lines.push("#inputs." + i + ".test.rate " + row.rate);
          if (row.duration) lines.push("#inputs." + i + ".test.duration " + row.duration);
          if (row.audio === "none") {
            lines.push("#inputs." + i + ".test.audio none");
          } else {
            lines.push("#inputs." + i + ".test.audio sine");
            if (row.frequency) lines.push("#inputs." + i + ".test.frequency " + row.frequency);
          }
          if (row.timecode === "false") lines.push("#inputs." + i + ".test.timecode false");
          if (row.font) lines.push("#inputs." + i + ".test.fontFile " + row.font);
          if (row.priority) lines.push("#inputs." + i + ".priority " + row.priority);
          return;
        }
        if (!row.url) return;
        lines.push("#inputs." + i + ".url " + row.url);
        if (row.format && row.format !== "auto") lines.push("#inputs." + i + ".format " + row.format);
        if (row.role && row.role !== "video") lines.push("#inputs." + i + ".role " + row.role);
        if (row.loop === "true") lines.push("#inputs." + i + ".loop true");
        if (row.priority) lines.push("#inputs." + i + ".priority " + row.priority);
        if (row.rtspTransport && row.rtspTransport !== "tcp") lines.push("#inputs." + i + ".rtspTransport " + row.rtspTransport);
        if (Number(row.bufferSize || 0) > 0) lines.push("#inputs." + i + ".bufferSize " + row.bufferSize);
        if (Number(row.timeout || 0) > 0) lines.push("#inputs." + i + ".timeout " + row.timeout);
      });
      outputs.forEach((row, i) => {
        lines.push("#outputs." + i + ".name " + (row.name || "hls"));
        lines.push("#outputs." + i + ".type " + (row.type || "hls"));
        if (row.profile) lines.push("#outputs." + i + ".profile " + row.profile);
        const isSvcFile = ["hls", "dash"].includes(row.type || "hls");
        const rowPathMode = isSvcFile ? ((row.pathMode === "custom" || (!row.pathMode && (row.target || row.storageRoot))) ? "custom" : "follow") : "";
        if (isSvcFile) lines.push("#outputs." + i + ".pathMode " + rowPathMode);
        if (rowPathMode !== "follow") {
          if (row.target) {
            if (["hls", "dash", "image2"].includes(row.type)) lines.push("#outputs." + i + ".path " + row.target);
            else lines.push("#outputs." + i + ".url " + row.target);
          }
          if (isSvcFile) {
            const sm = row.storageMode || defaultOutputStorage.mode || "disk";
            lines.push("#outputs." + i + ".storage.mode " + (sm === "memory" ? "memory" : "disk"));
            if (sm === "memory" && row.storageMount) lines.push("#outputs." + i + ".storage.mount " + row.storageMount);
            if (row.storageRoot) lines.push("#outputs." + i + ".storage.root " + row.storageRoot);
          }
        }
        if (row.segment) lines.push("#outputs." + i + ".segment " + row.segment);
        if (row.list) lines.push("#outputs." + i + ".list " + row.list);
        if (row.deleteThreshold !== undefined && row.deleteThreshold !== "") lines.push("#outputs." + i + ".deleteThreshold " + row.deleteThreshold);
      });
      // W70/T4-46：存储类型/根目录/配额/保留期。
      if (storage.type === "tmpfs") lines.push("#storage.type tmpfs");
      if (storage.root) lines.push("#storage.root " + storage.root);
      if (storage.maxBytes !== undefined && storage.maxBytes !== null && String(storage.maxBytes).trim() !== "") lines.push("#storage.maxBytes " + String(storage.maxBytes).trim());
      if (storage.maxAge && String(storage.maxAge).trim() !== "" && String(storage.maxAge).trim() !== "0") lines.push("#storage.maxAge " + String(storage.maxAge).trim());
      // 2026-12-31（1.0.5）：预览图生成配置（默认关闭；只在启用或显式非默认值时写入，避免改动已有频道默认）。
      const previewOn = String(preview.enabled || "false") === "true";
      const previewInterval = String(preview.interval || "").trim();
      const previewSize = String(preview.size || "").trim();
      const previewFormat = String(preview.format || "jpg").trim();
      const previewRetention = String(preview.retention || "").trim();
      const previewPath = String(preview.path || "").trim();
      const previewNonDefault = (previewInterval !== "" && previewInterval !== "60s")
        || (previewSize !== "" && previewSize !== "320x180")
        || (previewFormat !== "" && previewFormat !== "jpg")
        || (previewRetention !== "" && previewRetention !== "6h")
        || previewPath !== "";
      if (previewOn || previewNonDefault) {
        lines.push("#preview.enabled " + (previewOn ? "true" : "false"));
        if (previewInterval !== "") lines.push("#preview.interval " + previewInterval);
        if (previewSize !== "") lines.push("#preview.size " + previewSize);
        if (previewFormat !== "") lines.push("#preview.format " + previewFormat);
        if (previewRetention !== "") lines.push("#preview.retention " + previewRetention);
        if (previewPath !== "") lines.push("#preview.path " + previewPath);
      }
      if (raw) raw.value = lines.join("\n") + "\n";
    };

    const rootTypeText = (t) => (t === "memory" ? "内存盘" : t === "disk" ? "磁盘" : "自定义目录");
    const refreshPathHints = async () => {
      if (!outputsBox) return;
      const channelName = (wizardNameInput && wizardNameInput.value || "").trim();
      for (let i = 0; i < outputs.length; i++) {
        const row = outputs[i];
        const type = row.type || "hls";
        if (!["hls", "dash"].includes(type)) continue;
        const hintEl = outputsBox.querySelector('[data-path-hint="' + i + '"]');
        if (!hintEl) continue;
        const pathMode = (row.pathMode === "custom" || (!row.pathMode && (row.target || row.storageRoot))) ? "custom" : "follow";
        const payload = { channel: channelName, kind: type.toUpperCase(), mode: pathMode, storageMode: row.storageMode || defaultOutputStorage.mode || "disk" };
        if (pathMode === "custom") {
          const path = String(row.target || row.storageRoot || "").trim();
          if (!path) { hintEl.textContent = "自定义目录（用户管理）：请填写绝对路径"; continue; }
          payload.path = path;
        }
        try {
          const { response, data } = await api(appBase + "/api/v1/publish/path-check", { method: "POST", body: JSON.stringify(payload) });
          if (!(response.ok && data && data.ok)) { hintEl.textContent = (data && data.message) || "目录无效"; hintEl.style.color = "var(--bad, #c33)"; continue; }
          hintEl.style.color = "";
          const d = data.data || {};
          if (pathMode === "follow") {
            const ft = d.followRootType || d.rootType || publishInfo.followRootType || "disk";
            hintEl.textContent = "跟随服务访问（缺省根下 " + (channelName || "频道ID") + "/，" + rootTypeText(ft)
              + (ft === "memory" ? "；配额未填写时自动派生，可显式覆盖" : "") + "）";
          } else if (d.exposed) {
            hintEl.textContent = "服务访问子目录 · " + (d.prefix === "/" ? "缺省路径 /" : "额外前缀 " + d.prefix) + " · " + rootTypeText(d.rootType);
          } else {
            hintEl.textContent = "自定义目录（用户管理）：不在服务访问根下，不通过服务访问提供";
          }
        } catch (e) {
          hintEl.textContent = "目录检查失败：" + e.message;
        }
      }
    };
    const schedulePathHints = () => { if (pathHintTimer) clearTimeout(pathHintTimer); pathHintTimer = setTimeout(() => { pathHintTimer = null; refreshPathHints(); }, 350); };
    const refresh = () => {
      renderInputs();
      renderOutputs();
      mergePreview();
      buildRaw();
      schedulePathHints();
    };

    const show = (index) => {
      step = Math.max(0, Math.min(steps.length - 1, index));
      panes.forEach((pane) => pane.classList.toggle("active", Number(pane.dataset.pane) === step));
      steps.forEach((item) => {
        const i = Number(item.dataset.step);
        item.classList.toggle("active", i === step);
        item.classList.toggle("done", i < step);
      });
      if (prevBtn) prevBtn.disabled = step === 0;
      if (nextBtn) nextBtn.style.display = step === steps.length - 1 ? "none" : "";
      buildRaw();
    };

    // 输入/输出行的事件委托：输入即写回数组并重建原文与合并预览。
    const bindRowEvents = (box, list, keys) => {
      if (!box) return;
      box.addEventListener("input", (event) => {
        const row = event.target.closest("[data-input-row],[data-output-row]");
        const field = event.target.getAttribute("data-field");
        if (!row || !field || !keys.includes(field)) return;
        const index = Number(row.getAttribute("data-input-row") || row.getAttribute("data-output-row"));
        if (list[index]) {
          list[index][field] = event.target.value;
          mergePreview();
          buildRaw();
          if (field === "target" || field === "storageRoot") schedulePathHints();
        }
      });
      box.addEventListener("change", (event) => {
        const row = event.target.closest("[data-input-row],[data-output-row]");
        const field = event.target.getAttribute("data-field");
        if (!row || !field) return;
        const index = Number(row.getAttribute("data-input-row") || row.getAttribute("data-output-row"));
        if (list[index]) {
          list[index][field] = event.target.value;
          if (field === "kind" || field === "storageMode" || field === "type" || field === "pathMode") {
            refresh();
            return;
          }
          mergePreview();
          buildRaw();
        }
      });
    };
    bindRowEvents(inputsBox, inputs, INPUT_KEYS);
    bindRowEvents(outputsBox, outputs, OUTPUT_KEYS);
    if (wizardNameInput) wizardNameInput.addEventListener("input", schedulePathHints);
    setTimeout(schedulePathHints, 0);

    // W70/T4-46：存储保护字段（磁盘/内存盘、根目录、容量上限、保留期）。
    const storageTypeEl = document.getElementById("wiz-storage-type");
    const storageRootEl = document.getElementById("wiz-storage-root");
    const storageMaxBytesEl = document.getElementById("wiz-storage-max-bytes");
    const storageMaxAgeEl = document.getElementById("wiz-storage-max-age");
    const syncStorageFields = () => {
      if (storageTypeEl) storageTypeEl.value = storage.type === "tmpfs" ? "tmpfs" : "disk";
      if (storageRootEl) storageRootEl.value = storage.root || "";
      if (storageMaxBytesEl) storageMaxBytesEl.value = storage.maxBytes === undefined || storage.maxBytes === null ? "" : storage.maxBytes;
      if (storageMaxAgeEl) storageMaxAgeEl.value = storage.maxAge === undefined || storage.maxAge === null ? "0" : storage.maxAge;
    };
    const readStorageFields = () => {
      storage = {
        type: storageTypeEl ? storageTypeEl.value : "disk",
        root: storageRootEl ? storageRootEl.value.trim() : "",
        maxBytes: storageMaxBytesEl ? storageMaxBytesEl.value.trim() : "",
        maxAge: storageMaxAgeEl ? storageMaxAgeEl.value.trim() : "0",
      };
    };
    [storageTypeEl, storageRootEl, storageMaxBytesEl, storageMaxAgeEl].forEach((el) => {
      if (!el) return;
      el.addEventListener("input", () => { readStorageFields(); buildRaw(); });
      el.addEventListener("change", () => { readStorageFields(); buildRaw(); });
    });
    syncStorageFields();

    // 2026-12-31（1.0.5）：预览图生成配置字段（频道高级配置向导）。
    const previewEnabledEl = document.getElementById("wiz-preview-enabled");
    const previewIntervalEl = document.getElementById("wiz-preview-interval");
    const previewSizeEl = document.getElementById("wiz-preview-size");
    const previewFormatEl = document.getElementById("wiz-preview-format");
    const previewRetentionEl = document.getElementById("wiz-preview-retention");
    const previewPathEl = document.getElementById("wiz-preview-path");
    const syncPreviewFields = () => {
      if (previewEnabledEl) previewEnabledEl.value = String(preview.enabled) === "true" ? "true" : "false";
      if (previewIntervalEl) previewIntervalEl.value = preview.interval || "60s";
      if (previewSizeEl) previewSizeEl.value = preview.size || "320x180";
      if (previewFormatEl) previewFormatEl.value = ["jpg", "png", "webp"].includes(String(preview.format)) ? String(preview.format) : "jpg";
      if (previewRetentionEl) previewRetentionEl.value = preview.retention || "6h";
      if (previewPathEl) previewPathEl.value = preview.path || "";
    };
    const readPreviewFields = () => {
      preview = {
        enabled: previewEnabledEl ? previewEnabledEl.value : "false",
        interval: previewIntervalEl ? previewIntervalEl.value.trim() : "60s",
        size: previewSizeEl ? previewSizeEl.value.trim() : "320x180",
        format: previewFormatEl ? previewFormatEl.value : "jpg",
        retention: previewRetentionEl ? previewRetentionEl.value.trim() : "6h",
        path: previewPathEl ? previewPathEl.value.trim() : "",
      };
    };
    [previewEnabledEl, previewIntervalEl, previewSizeEl, previewFormatEl, previewRetentionEl, previewPathEl].forEach((el) => {
      if (!el) return;
      el.addEventListener("input", () => { readPreviewFields(); buildRaw(); });
      el.addEventListener("change", () => { readPreviewFields(); buildRaw(); });
    });
    syncPreviewFields();

    // W65：新建频道时默认输出路径跟随频道名（<媒体根目录>/hls/<频道名>）；用户手改过 target 后不再覆盖。
    let autoTargetName = "new-channel";
    const autoTargetFor = (name) => (mediaRoot ? mediaRoot + "/hls/" + (name || "new-channel") : "");
    const syncAutoTarget = (name) => {
      if (!mediaRoot || !wizardNameInput || wizardNameInput.readOnly) return;
      const prev = autoTargetFor(autoTargetName);
      const next = autoTargetFor(name);
      let changed = false;
      outputs.forEach((o, i) => {
        if (String(o.storageMode || "") === "memory") return;
        const cur = String(o.target || "");
        if (cur === "" || cur === prev) {
          o.target = next;
          const input = outputsBox ? outputsBox.querySelector('[data-output-row="' + i + '"] [data-field="target"]') : null;
          if (input) input.value = next;
          changed = true;
        }
      });
      autoTargetName = name || "new-channel";
      if (changed) buildRaw();
    };
    if (wizardNameInput && !wizardNameInput.readOnly) {
      wizardNameInput.addEventListener("input", () => syncAutoTarget(String(wizardNameInput.value || "").trim()));
    }

    // 增删行。
    const addRow = (kind) => {
      if (kind === "input") inputs.push(emptyInput());
      else outputs.push(newOutputRow());
      refresh();
    };
    const removeRow = (kind, index) => {
      if (kind === "input" && inputs.length > 1) inputs.splice(index, 1);
      if (kind === "output" && outputs.length > 1) outputs.splice(index, 1);
      refresh();
    };
    document.addEventListener("click", (event) => {
      const add = event.target.closest("[data-wiz-add]");
      if (add) {
        addRow(add.getAttribute("data-wiz-add"));
        return;
      }
      const remove = event.target.closest("[data-wiz-remove]");
      if (remove) {
        removeRow(remove.getAttribute("data-wiz-remove"), Number(remove.getAttribute("data-index")));
      }
    });

    document.getElementById("wiz-desc")?.addEventListener("input", buildRaw);
    document.getElementById("wiz-type")?.addEventListener("change", buildRaw);
    document.getElementById("wiz-enabled")?.addEventListener("change", buildRaw);
    document.getElementById("wiz-publish-policy")?.addEventListener("change", buildRaw);

    steps.forEach((item) => item.addEventListener("click", () => show(Number(item.dataset.step))));
    if (prevBtn) prevBtn.addEventListener("click", () => show(step - 1));
    if (nextBtn) nextBtn.addEventListener("click", () => show(step + 1));

    refresh();
    show(0);
  }

  // 编码参数页：新建 / 新版本 / 切换版本 / 删除（写操作全部走 API -> 控制面）。
  const profilesInit = document.getElementById("profiles-init");
  if (profilesInit) {
    let pdata = { profiles: [], channels: [] };
    try {
      pdata = JSON.parse(profilesInit.textContent || "{}");
    } catch (e) {
      pdata = { profiles: [], channels: [] };
    }
    const val = (id) => {
      const el = document.getElementById(id);
      return el ? String(el.value || "").trim() : "";
    };
    const findProfile = (id) => (pdata.profiles || []).find((p) => p.id === id);
    const catalog = pdata.catalog || {};
    const videoEncoders = Array.isArray(catalog.videoEncoders) ? catalog.videoEncoders : [];
    const audioEncoders = Array.isArray(catalog.audioEncoders) ? catalog.audioEncoders : [];
    const vendorRows = Array.isArray(catalog.vendors) ? catalog.vendors : [];
    const rateControls = Array.isArray(catalog.rateControls) ? catalog.rateControls : [];
    const encRow = (list, value) => list.find((r) => r.value === value) || null;
    const stateText = (row) => row === null ? "" : (row.state === "absent" ? "（当前机器不可用）" : row.state === "detected" ? "（检测到，未验证）" : row.state === "unknown" ? "（未检测）" : "");
    const num = (v, d) => {
      if (v === "" || v === null || v === undefined) return d;
      const n = Number(v);
      return Number.isFinite(n) ? n : d;
    };
    const optionHtml = (row, selected) => '<option value="' + escapeHtml(row.value) + '"' + (row.value === selected ? " selected" : "") + (row.state === "absent" ? " disabled" : "") + ">" + escapeHtml(row.label + stateText(row)) + "</option>";
    const videoEncoderOptions = (selected) => {
      const groups = [];
      const order = [];
      videoEncoders.forEach((row) => {
        const key = row.vendorLabel || row.vendor;
        if (!groups[key]) {
          groups[key] = [];
          order.push(key);
        }
        groups[key].push(row);
      });
      let html = '<option value="copy"' + (selected === "copy" ? " selected" : "") + ">不编码（沿用源视频）</option>";
      order.forEach((key) => {
        html += '<optgroup label="' + escapeHtml(key) + '">';
        groups[key].forEach((row) => { html += optionHtml(row, selected); });
        html += "</optgroup>";
      });
      if (selected && selected !== "copy" && encRow(videoEncoders, selected) === null) {
        html += '<option value="' + escapeHtml(selected) + '" selected>' + escapeHtml(selected + "（自定义）") + "</option>";
      }
      return html;
    };
    const audioEncoderOptions = (selected) => {
      let html = '<option value="copy"' + (selected === "copy" ? " selected" : "") + ">不编码（沿用源音频）</option>";
      audioEncoders.forEach((row) => { html += optionHtml(row, selected); });
      if (selected && selected !== "copy" && encRow(audioEncoders, selected) === null) {
        html += '<option value="' + escapeHtml(selected) + '" selected>' + escapeHtml(selected + "（自定义）") + "</option>";
      }
      return html;
    };
    const vendorOptions = (selected) => {
      let html = "";
      vendorRows.forEach((row) => {
        html += '<option value="' + escapeHtml(row.value) + '"' + (row.value === selected ? " selected" : "") + (row.state === "absent" ? " disabled" : "") + ">" + escapeHtml(row.label + (row.state === "absent" ? "（当前机器不可用）" : "")) + "</option>";
      });
      if (selected && vendorRows.every((r) => r.value !== selected)) {
        html += '<option value="' + escapeHtml(selected) + '" selected>' + escapeHtml(selected) + "</option>";
      }
      return html;
    };
    const positionOptions = (selected) => {
      const list = [
        ["top-left", "左上"], ["top", "上中"], ["top-right", "右上"],
        ["left", "左中"], ["center", "居中"], ["right", "右中"],
        ["bottom-left", "左下"], ["bottom", "下中"], ["bottom-right", "右下"],
      ];
      return list.map(([value, label]) => '<option value="' + value + '"' + (value === selected ? " selected" : "") + ">" + label + "</option>").join("");
    };
    const WM_DEFAULT_IMAGE = { type: "image", files: [], mode: "static", interval: "10s", margin: 24, opacity: 0.8, scale: "", seed: 1, position: "top-right" };
    const WM_DEFAULT_TEXT = { type: "text", text: "", fontFile: "", fontSize: 28, fontColor: "white", box: true, boxColor: "black@0.5", opacity: 1, position: "bottom-right", lineSpacing: 4, enable: "" };
    const normalizeWmItems = (wm) => {
      if (!wm || !wm.enabled) return [];
      if (Array.isArray(wm.items) && wm.items.length) {
        return wm.items.map((item) => JSON.parse(JSON.stringify(item)));
      }
      if (wm.files && wm.files.length) {
        return [{
          type: "image",
          files: Array.isArray(wm.files) ? wm.files : [wm.files],
          mode: wm.mode || "static",
          interval: wm.interval || "10s",
          margin: wm.margin === undefined ? 24 : wm.margin,
          opacity: wm.opacity === undefined ? 0.8 : wm.opacity,
          scale: wm.scale || "",
          seed: wm.seed === undefined ? 1 : wm.seed,
          position: wm.position || "top-right",
        }];
      }
      return [];
    };
    const wmImageFields = (item, i) => {
      const idp = "wm-" + i + "-";
      return '<div class="field" style="grid-column:1/-1"><label>图片文件（每行一个，多个按周期轮换）</label><input id="' + idp + 'files" type="text" value="' + escapeHtml((item.files || []).join(", ")) + '" placeholder="logo-main.png, logo-alt.png"></div>'
        + '<div class="field"><label>轮换/位置</label><select id="' + idp + 'mode">'
        + [["static", "固定"], ["rotate", "文件轮换"], ["random", "随机位置"], ["rotate-random", "轮换 + 随机位置"]]
          .map(([v, l]) => '<option value="' + v + '"' + (v === (item.mode || "static") ? " selected" : "") + ">" + l + "</option>").join("")
        + "</select></div>"
        + '<div class="field"><label>周期</label><input id="' + idp + 'interval" type="text" value="' + escapeHtml(String(item.interval || "10s")) + '" placeholder="10s"></div>'
        + '<div class="field"><label>边距</label><input id="' + idp + 'margin" type="number" min="0" value="' + escapeHtml(String(item.margin === undefined ? 24 : item.margin)) + '"></div>'
        + '<div class="field"><label>透明度（0-1）</label><input id="' + idp + 'opacity" type="number" step="0.05" min="0" max="1" value="' + escapeHtml(String(item.opacity === undefined ? 0.8 : item.opacity)) + '"></div>'
        + '<div class="field"><label>缩放（如 12% 或 240:-1）</label><input id="' + idp + 'scale" type="text" value="' + escapeHtml(String(item.scale || "")) + '"></div>'
        + '<div class="field"><label>随机种子</label><input id="' + idp + 'seed" type="number" value="' + escapeHtml(String(item.seed === undefined ? 1 : item.seed)) + '"></div>'
        + '<div class="field"><label>位置</label><select id="' + idp + 'position">' + positionOptions(item.position || "top-right") + "</select></div>";
    };
    const wmTextFields = (item, i) => {
      const idp = "wm-" + i + "-";
      return '<div class="field" style="grid-column:1/-1"><label>文字内容（支持 %{pts} 等时间变量）</label><input id="' + idp + 'text" type="text" maxlength="200" value="' + escapeHtml(String(item.text || "")) + '" placeholder="Live %{pts\\:hms}"></div>'
        + '<div class="field"><label>字体文件</label><input id="' + idp + 'font" type="text" value="' + escapeHtml(String(item.fontFile || "")) + '" placeholder="DejaVuSans.ttf 或绝对路径"></div>'
        + '<div class="field"><label>字号</label><input id="' + idp + 'size" type="number" min="8" max="200" value="' + escapeHtml(String(item.fontSize || 28)) + '"></div>'
        + '<div class="field"><label>颜色</label><input id="' + idp + 'color" type="text" value="' + escapeHtml(String(item.fontColor || "white")) + '"></div>'
        + '<div class="field"><label>位置</label><select id="' + idp + 'position">' + positionOptions(item.position || "bottom-right") + "</select></div>"
        + '<div class="field"><label>透明度（0-1）</label><input id="' + idp + 'opacity" type="number" step="0.05" min="0" max="1" value="' + escapeHtml(String(item.opacity === undefined ? 1 : item.opacity)) + '"></div>'
        + '<div class="field"><label>行距</label><input id="' + idp + 'lineSpacing" type="number" min="0" value="' + escapeHtml(String(item.lineSpacing === undefined ? 4 : item.lineSpacing)) + '"></div>'
        + '<div class="field"><label>时间窗（可空）</label><input id="' + idp + 'enable" type="text" value="' + escapeHtml(String(item.enable || "")) + '" placeholder="between(t,0,10)"></div>'
        + '<div class="field"><label>背景框</label><label style="font-weight:400"><input id="' + idp + 'box" type="checkbox"' + (item.box ? " checked" : "") + "> 显示背景框</label></div>"
        + '<div class="field"><label>背景颜色</label><input id="' + idp + 'boxColor" type="text" value="' + escapeHtml(String(item.boxColor || "black@0.5")) + '"></div>';
    };
    const wmCard = (item, i) => '<div class="wm-item" data-wm-index="' + i + '" data-wm-type="' + (item.type === "text" ? "text" : "image") + '" style="border:1px solid var(--line);border-radius:10px;padding:12px;margin-bottom:10px">'
      + '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px"><b>' + (item.type === "text" ? "文字水印 " : "图片水印 ") + (i + 1) + "</b>"
      + '<button type="button" class="btn btn-sm btn-danger" data-wm-del="' + i + '">删除</button></div>'
      + '<div class="form-grid">' + (item.type === "text" ? wmTextFields(item, i) : wmImageFields(item, i)) + "</div></div>";

    const profileFields = (p) => {
      p = p || {};
      const v = p.video || {};
      const a = p.audio || {};
      const h = p.hw || {};
      const hwModes = [["off", "关闭（CPU）"], ["auto", "自动"], ["force", "强制指定"]];
      const presetRow = encRow(videoEncoders, v.codec || "libx264");
      const presets = presetRow && Array.isArray(presetRow.presets) ? presetRow.presets : [];
      let presetOptions = '<option value="">默认</option>' + presets.map((x) => '<option value="' + x + '"' + (x === (v.preset || "") ? " selected" : "") + ">" + x + "</option>").join("");
      if (v.preset && presets.indexOf(v.preset) < 0) {
        presetOptions += '<option value="' + escapeHtml(v.preset) + '" selected>' + escapeHtml(v.preset) + "</option>";
      }
      const profileOptions = ["", "baseline", "main", "high", "high10", "high422", "high444"]
        .map((x) => '<option value="' + x + '"' + (x === (v.profile || "") ? " selected" : "") + ">" + (x === "" ? "默认" : x) + "</option>").join("");
      const tuneOptions = ["", "film", "animation", "grain", "stillimage", "fastdecode", "zerolatency"]
        .map((x) => '<option value="' + x + '"' + (x === (v.tune || "") ? " selected" : "") + ">" + (x === "" ? "默认" : x) + "</option>").join("");
      const rcOptions = '<option value="">按码率</option>' + rateControls.map((row) => '<option value="' + escapeHtml(row.value) + '"' + (row.value === (v.rateControl || "") ? " selected" : "") + ">" + escapeHtml(row.label) + "</option>").join("");
      return '<div class="card-sub" style="margin:0 0 8px;font-weight:700;color:#344054">基本信息</div>'
        + '<div class="form-grid">'
        + '<div class="field"><label>参数 ID</label><input id="pf-id" type="text" value="' + escapeHtml(p.id || "") + '" placeholder="h264-1080"></div>'
        + '<div class="field"><label>显示名</label><input id="pf-name" type="text" value="' + escapeHtml(p.name || "") + '"></div>'
        + "</div>"
        + '<div class="card-sub" style="margin:14px 0 8px;font-weight:700;color:#344054">视频</div>'
        + '<div class="form-grid">'
        + '<div class="field"><label>编码器</label><select id="pf-codec">' + videoEncoderOptions(v.codec || "libx264") + "</select></div>"
        + '<div class="field"><label>码控</label><select id="pf-rc">' + rcOptions + "</select></div>"
        + '<div class="field"><label>码率</label><input id="pf-bitrate" type="text" value="' + escapeHtml(String(v.bitrate || "2500k")) + '"></div>'
        + '<div class="field"><label>上限码率</label><input id="pf-maxbitrate" type="text" value="' + escapeHtml(String(v.maxBitrate || "")) + '" placeholder="仅 CBR/VBR"></div>'
        + '<div class="field"><label>缓冲区</label><input id="pf-bufsize" type="text" value="' + escapeHtml(String(v.bufSize || "")) + '" placeholder="如 5000k"></div>'
        + '<div class="field"><label>CRF</label><input id="pf-crf" type="text" value="' + escapeHtml(String(v.crf || "")) + '" placeholder="0-51"></div>'
        + '<div class="field"><label>CQ</label><input id="pf-cq" type="text" value="' + escapeHtml(String(v.cq || "")) + '" placeholder="0-51"></div>'
        + '<div class="field"><label>分辨率</label><input id="pf-res" type="text" value="' + escapeHtml(String(v.resolution || "1280x720")) + '"></div>'
        + '<div class="field"><label>帧率</label><input id="pf-fps" type="number" value="' + escapeHtml(String(v.fps || 25)) + '"></div>'
        + '<div class="field"><label>像素格式</label><input id="pf-pixfmt" type="text" value="' + escapeHtml(String(v.pixFmt || "")) + '" placeholder="yuv420p"></div>'
        + '<div class="field"><label>preset</label><select id="pf-preset">' + presetOptions + "</select></div>"
        + '<div class="field"><label>profile</label><select id="pf-profile">' + profileOptions + "</select></div>"
        + '<div class="field"><label>level</label><input id="pf-level" type="text" value="' + escapeHtml(String(v.level || "")) + '" placeholder="4.1"></div>'
        + '<div class="field"><label>GOP（帧）</label><input id="pf-gop" type="number" min="0" value="' + escapeHtml(String(v.gop || "")) + '" placeholder="留空跟随切片"></div>'
        + '<div class="field"><label>tune</label><select id="pf-tune">' + tuneOptions + "</select></div>"
        + '<div class="field" style="grid-column:1/-1"><label>x264 / x265 参数</label><input id="pf-x264" type="text" value="' + escapeHtml(String(v.x264Params || "")) + '" placeholder="如 ref=4:bframes=3"></div>'
        + "</div>"
        + '<div class="card-sub" style="margin:14px 0 8px;font-weight:700;color:#344054">音频</div>'
        + '<div class="form-grid">'
        + '<div class="field"><label>编码器</label><select id="pf-acodec">' + audioEncoderOptions(a.codec || "aac") + "</select></div>"
        + '<div class="field"><label>码率</label><input id="pf-abitrate" type="text" value="' + escapeHtml(String(a.bitrate || "96k")) + '"></div>'
        + '<div class="field"><label>采样率</label><input id="pf-asamplerate" type="text" value="' + escapeHtml(String(a.samplerate || "")) + '" placeholder="48000"></div>'
        + '<div class="field"><label>声道数</label><input id="pf-achannels" type="text" value="' + escapeHtml(String(a.channels || "")) + '" placeholder="2"></div>'
        + '<div class="field"><label>声道布局</label><input id="pf-alayout" type="text" value="' + escapeHtml(String(a.layout || "")) + '" placeholder="stereo"></div>'
        + '<div class="field"><label>响度归一（LUFS，可空）</label><input id="pf-aloudness" type="text" value="' + escapeHtml(String(a.loudness || "")) + '" placeholder="-16"></div>'
        + "</div>"
        + '<div class="card-sub" style="margin:14px 0 8px;font-weight:700;color:#344054">硬件</div>'
        + '<div class="form-grid">'
        + '<div class="field"><label>硬件模式</label><select id="pf-hwmode">'
        + hwModes.map(([m, label]) => '<option value="' + m + '"' + (m === (h.mode || "off") ? " selected" : "") + ">" + label + "</option>").join("")
        + "</select></div>"
        + '<div class="field"><label>GPU 厂商</label><select id="pf-vendor">' + vendorOptions(h.vendor || "cpu") + "</select></div>"
        + '<div class="field" style="grid-column:1/-1"><div class="hint">只显示当前机器检测到的厂商；未检测到的置灰。检测到但未实测的编码器保存后会在列表标注。</div></div>'
        + "</div>"
        + '<div class="card-sub" style="margin:14px 0 8px;font-weight:700;color:#344054">水印</div>'
        + '<div class="field" style="margin-bottom:8px"><label style="font-weight:400"><input id="pf-wm-enabled" type="checkbox"' + (p.watermark && p.watermark.enabled ? " checked" : "") + "> 启用图片 / 文字水印（按顺序叠加）</label></div>"
        + '<div id="pf-wm-list"></div>'
        + '<div class="row-actions"><button type="button" class="btn btn-sm" data-wm-add="image">添加图片水印</button>'
        + '<button type="button" class="btn btn-sm" data-wm-add="text">添加文字水印</button></div>';
    };

    const buildProfile = () => {
      const checked = document.getElementById("pf-wm-enabled");
      const wmEnabled = !!(checked && checked.checked);
      const items = wmEnabled ? readWmItems() : [];
      return {
        video: {
          codec: val("pf-codec") || "libx264",
          preset: val("pf-preset"),
          resolution: val("pf-res") || "1280x720",
          fps: Number(val("pf-fps")) || 25,
          pixFmt: val("pf-pixfmt"),
          rateControl: val("pf-rc"),
          bitrate: val("pf-bitrate"),
          maxBitrate: val("pf-maxbitrate"),
          bufSize: val("pf-bufsize"),
          crf: val("pf-crf"),
          cq: val("pf-cq"),
          profile: val("pf-profile"),
          level: val("pf-level"),
          tune: val("pf-tune"),
          gop: val("pf-gop") === "" ? "" : Number(val("pf-gop")),
          x264Params: val("pf-x264"),
        },
        audio: {
          codec: val("pf-acodec") || "aac",
          bitrate: val("pf-abitrate"),
          samplerate: val("pf-asamplerate"),
          channels: val("pf-achannels"),
          layout: val("pf-alayout"),
          loudness: val("pf-aloudness"),
        },
        hwaccel: { mode: val("pf-hwmode") || "off", vendor: val("pf-vendor") || "cpu" },
        filters: [],
        watermark: { enabled: wmEnabled && items.length > 0, items: items },
      };
    };

    let wmState = [];

    function renderWmList() {
      const list = document.getElementById("pf-wm-list");
      if (!list) return;
      if (!wmState.length) {
        list.innerHTML = '<div class="inline-note" style="margin:0 0 8px">还没有水印项。图片与文字可以同时添加。</div>';
      } else {
        list.innerHTML = wmState.map((item, i) => wmCard(item, i)).join("");
      }
    }

    function readWmItems() {
      const list = document.getElementById("pf-wm-list");
      if (!list) return wmState;
      const items = [];
      list.querySelectorAll("[data-wm-index]").forEach((card) => {
        const i = card.getAttribute("data-wm-index");
        const type = card.getAttribute("data-wm-type");
        const g = (name) => {
          const el = document.getElementById("wm-" + i + "-" + name);
          return el ? String(el.value || "").trim() : "";
        };
        const c = (name) => {
          const el = document.getElementById("wm-" + i + "-" + name);
          return !!(el && el.checked);
        };
        if (type === "text") {
          items.push({
            type: "text",
            text: g("text"),
            fontFile: g("font"),
            fontSize: num(g("size"), 28),
            fontColor: g("color") || "white",
            box: c("box"),
            boxColor: g("boxColor") || "black@0.5",
            opacity: num(g("opacity"), 1),
            position: g("position") || "bottom-right",
            lineSpacing: num(g("lineSpacing"), 4),
            enable: g("enable"),
          });
        } else {
          items.push({
            type: "image",
            files: g("files").split(/[\n,]+/).map((s) => s.trim()).filter(Boolean),
            mode: g("mode") || "static",
            interval: g("interval") || "10s",
            margin: num(g("margin"), 24),
            opacity: num(g("opacity"), 0.8),
            scale: g("scale"),
            seed: num(g("seed"), 1),
            position: g("position") || "top-right",
          });
        }
      });
      wmState = items;
      return items;
    }

    const openProfileModal = (mode, id) => {
      const profile = mode === "version" ? findProfile(id) : null;
      const title = mode === "new" ? "新建编码参数" : "编辑编码参数（生成新版本）";
      const root = document.getElementById("modal-root");
      if (!root) return;
      wmState = normalizeWmItems(profile ? profile.watermark : null);
      root.innerHTML = '<div class="modal-backdrop"><div class="modal" role="dialog" aria-modal="true" style="width:min(880px,100%)">'
        + '<div class="modal-hd"><h3 class="modal-title">' + title + '</h3><button class="btn btn-sm" data-modal="cancel">关闭</button></div>'
        + '<div class="modal-bd">'
        + (mode === "new"
          ? '<div class="inline-note">保存后生成 v1；已有频道继续使用原版本。</div>'
          : '<div class="inline-note warn">当前最新 <b>' + escapeHtml(id) + '@v' + (profile ? profile.version : 1) + '</b>；保存生成 v' + (profile ? profile.version + 1 : 2) + '，已有频道继续使用原版本。</div>')
        + profileFields(mode === "new" ? {} : profile)
        + '</div><div class="modal-ft"><button class="btn" data-modal="cancel">取消</button>'
        + '<button class="btn btn-primary" data-modal="save">' + (mode === "new" ? "创建" : "保存新版本") + "</button>"
        + "</div></div></div>";
      renderWmList();

      const codecSel = document.getElementById("pf-codec");
      if (codecSel) {
        codecSel.addEventListener("change", () => {
          const row = encRow(videoEncoders, codecSel.value);
          const presets = row && Array.isArray(row.presets) ? row.presets : [];
          const presetSel = document.getElementById("pf-preset");
          if (presetSel) {
            presetSel.innerHTML = '<option value="">默认</option>' + presets.map((x) => '<option value="' + x + '">' + x + "</option>").join("");
          }
        });
      }
      root.querySelectorAll("[data-wm-add]").forEach((btn) => {
        btn.addEventListener("click", () => {
          readWmItems();
          wmState.push(btn.getAttribute("data-wm-add") === "text"
            ? JSON.parse(JSON.stringify(WM_DEFAULT_TEXT))
            : JSON.parse(JSON.stringify(WM_DEFAULT_IMAGE)));
          renderWmList();
        });
      });
      // 用 onclick 覆盖而不是 addEventListener：modal-root 是常驻节点，重复打开会叠加处理器。
      root.onclick = (event) => {
        const del = event.target.closest("[data-wm-del]");
        if (!del) return;
        readWmItems();
        wmState.splice(Number(del.getAttribute("data-wm-del")), 1);
        renderWmList();
      };
      root.querySelectorAll('[data-modal="cancel"]').forEach((b) => b.addEventListener("click", closeModal));
      root.querySelector('[data-modal="save"]').addEventListener("click", async () => {
        const name = val("pf-id");
        if (!name) {
          toast("请填写参数 ID", "error");
          return;
        }
        const checked = document.getElementById("pf-wm-enabled");
        const items = checked && checked.checked ? readWmItems() : [];
        if (checked && checked.checked && items.length === 0) {
          toast("已启用水印，请至少添加一项", "error");
          return;
        }
        const url = mode === "new" ? "/api/v1/profiles" : "/api/v1/profiles/" + encodeURIComponent(id) + "/versions";
        const body = mode === "new" ? { name: name, profile: buildProfile() } : { profile: buildProfile() };
        const { response, data } = await api(url, { method: "POST", body: JSON.stringify(body) });
        if (response.ok && data && data.ok) {
          closeModal();
          toast("已保存 " + (data.data.reference || name), "ok");
          setTimeout(() => window.location.reload(), 600);
        } else {
          toast((data && data.message) || "保存失败", "error");
        }
      });
    };

    const openAssignModal = (id) => {
      const profile = findProfile(id);
      const root = document.getElementById("modal-root");
      if (!root) return;
      const channelOptions = '<option value="all">全部频道（所有引用）</option>'
        + (pdata.channels || []).map((c) => '<option value="' + escapeHtml(c.name) + '">' + escapeHtml(c.name) + "</option>").join("");
      const versionOptions = [];
      for (let v = 1; v <= (profile ? profile.version : 1); v += 1) {
        versionOptions.push('<option value="' + v + '"' + (v === (profile ? profile.version : 1) ? " selected" : "") + ">v" + v + "</option>");
      }
      const baseName = (reference) => String(reference || "").replace(/@\d+$/, "");
      root.innerHTML = '<div class="modal-backdrop"><div class="modal" role="dialog" aria-modal="true">'
        + '<div class="modal-hd"><h3 class="modal-title">切换版本：' + escapeHtml(id) + '</h3><button class="btn btn-sm" data-modal="cancel">关闭</button></div>'
        + '<div class="modal-bd"><div class="form-grid">'
        + '<div class="field"><label>频道</label><select id="as-channel">' + channelOptions + "</select></div>"
        + '<div class="field"><label>输出</label><select id="as-output"></select></div>'
        + '<div class="field"><label>版本</label><select id="as-version">' + versionOptions.join("") + "</select></div>"
        + '</div><div class="inline-note" id="as-note" style="margin-top:12px">切换只影响所选输出，并触发滚动重启。</div>'
        + '<div id="as-results"></div></div>'
        + '<div class="modal-ft"><button class="btn" data-modal="cancel">取消</button><button class="btn btn-primary" data-modal="save">应用</button></div></div></div>';
      const fillOutputs = () => {
        const channel = val("as-channel");
        const sel = document.getElementById("as-output");
        const note = document.getElementById("as-note");
        if (!sel) return;
        if (channel === "all") {
          const affected = (pdata.channels || []).filter((c) => (c.outputs || []).some((o) => baseName(o.profile) === id));
          const outputCount = affected.reduce((sum, c) => sum + (c.outputs || []).filter((o) => baseName(o.profile) === id).length, 0);
          sel.innerHTML = '<option value="all">全部引用输出（' + outputCount + " 个）</option>";
          sel.disabled = true;
          if (note) {
            note.className = "inline-note warn";
            note.textContent = affected.length === 0
              ? "当前没有频道引用该参数。"
              : "将把 " + affected.length + " 个频道的 " + outputCount + " 个输出切换到所选版本，并逐频道滚动重启。部分失败不回滚已完成项。";
          }
          return;
        }
        sel.disabled = false;
        const row = (pdata.channels || []).find((c) => c.name === channel);
        sel.innerHTML = (row && row.outputs ? row.outputs : [])
          .map((o) => '<option value="' + escapeHtml(o.name) + '">' + escapeHtml(o.name + " (" + (o.type || "") + ")") + "</option>").join("");
        if (note) {
          note.className = "inline-note";
          note.textContent = "切换只影响所选输出，并触发滚动重启。";
        }
      };
      fillOutputs();
      const channelSel = document.getElementById("as-channel");
      if (channelSel) channelSel.addEventListener("change", fillOutputs);
      root.querySelectorAll('[data-modal="cancel"]').forEach((b) => b.addEventListener("click", closeModal));
      root.querySelector('[data-modal="save"]').addEventListener("click", async () => {
        const channel = val("as-channel");
        const output = val("as-output");
        const version = val("as-version") || "1";
        if (!channel || !output) {
          toast("请选择频道与输出", "error");
          return;
        }
        if (channel === "all" && !window.confirm("确认切换全部引用频道到 " + id + "@" + version + "？将逐频道滚动重启。")) {
          return;
        }
        const { response, data } = await api("/api/v1/profiles/" + encodeURIComponent(id) + "/assign", {
          method: "POST",
          body: JSON.stringify({ channel: channel, output: output, profile: id + "@" + version }),
        });
        if (response.ok && data && data.ok) {
          const result = data.data || {};
          if (Array.isArray(result.results)) {
            const rows = result.results.map((row) => '<tr><td>' + escapeHtml(row.channel || "") + "</td><td>"
              + escapeHtml((row.outputs || []).join(", ")) + "</td><td>"
              + (row.ok ? '<span class="pill ok">成功</span>' : '<span class="pill bad">失败</span><div class="sub">' + escapeHtml(row.message || row.code || "") + "</div>")
              + "</td></tr>").join("");
            document.getElementById("as-results").innerHTML = '<div class="card-sub" style="margin:12px 0 6px;font-weight:700">执行结果：成功 '
              + (result.updated || 0) + "，失败 " + (result.failed || 0) + "</div>"
              + '<div class="table-wrap"><table><thead><tr><th>频道</th><th>输出</th><th>结果</th></tr></thead><tbody>' + rows + "</tbody></table></div>";
            const saveBtn = root.querySelector('[data-modal="save"]');
            if (saveBtn) saveBtn.remove();
            return;
          }
          closeModal();
          toast("已切换 " + channel + "/" + output + " 到 " + id + "@" + version, "ok");
          setTimeout(() => window.location.reload(), 600);
        } else {
          toast((data && data.message) || "切换失败", "error");
        }
      });
    };

    const deleteProfile = async (id) => {
      const profile = findProfile(id);
      const version = profile ? profile.version : 1;
      if (!window.confirm("删除 " + id + "@v" + version + " ？被引用时会拒绝。")) {
        return;
      }
      const { response, data } = await api("/api/v1/profiles/" + encodeURIComponent(id) + "?version=" + version, { method: "DELETE" });
      if (response.ok && data && data.ok) {
        toast("已删除 " + id + "@v" + version, "ok");
        setTimeout(() => window.location.reload(), 600);
      } else {
        toast((data && data.message) || "删除失败", "error");
      }
    };

    document.addEventListener("click", (event) => {
      const btn = event.target.closest("[data-action]");
      if (!btn) return;
      const action = btn.getAttribute("data-action");
      const id = btn.getAttribute("data-profile") || "";
      if (action === "profile-new") {
        openProfileModal("new", "");
      } else if (action === "profile-version") {
        openProfileModal("version", id);
      } else if (action === "profile-assign") {
        openAssignModal(id);
      } else if (action === "profile-delete") {
        deleteProfile(id);
      }
    });
  }

  // 服务访问页：新建/编辑入口、删除、IP 访问测试（写操作经控制面）。
  const publishInit = document.getElementById("publish-init");
  if (publishInit) {
    let pub = { services: [], channels: [] };
    try {
      pub = JSON.parse(publishInit.textContent || "{}");
    } catch (e) {
      pub = { services: [], channels: [] };
    }
    const pval = (id) => {
      const el = document.getElementById(id);
      return el ? String(el.value || "").trim() : "";
    };
    const findService = (id) => (pub.services || []).find((s) => s.id === id);
    // 2026-12-29（QA）：paths 与 access 面板各有保存按钮；错误/状态同时写入两个提示元素，确保当前可见面板能看到 422 原因。
    const setPublishHint = (text) => {
      ["publish-settings-hint", "publish-access-hint"].forEach((hintId) => {
        const el = document.getElementById(hintId);
        if (el) el.textContent = text;
      });
    };
    // 2026-12-29：服务访问 4 标签切换；URL hash 保存当前标签，刷新/保存后留在原标签。
    const servicesTabNames = ["entries", "paths", "access", "test"];
    const servicesTabs = Array.from(document.querySelectorAll("[data-services-tab]"));
    const servicesPanels = Array.from(document.querySelectorAll("[data-services-panel]"));
    const activateServicesTab = (name) => {
      const active = servicesTabNames.includes(name) ? name : "entries";
      servicesTabs.forEach((el) => {
        const on = el.getAttribute("data-services-tab") === active;
        el.classList.toggle("active", on);
        el.setAttribute("aria-selected", on ? "true" : "false");
      });
      servicesPanels.forEach((panel) => {
        panel.hidden = panel.getAttribute("data-services-panel") !== active;
      });
      return active;
    };
    const tabFromHash = () => String(window.location.hash || "").replace(/^#/, "");
    activateServicesTab(tabFromHash());
    servicesTabs.forEach((el) => el.addEventListener("click", (event) => {
      event.preventDefault();
      const name = activateServicesTab(el.getAttribute("data-services-tab") || "entries");
      if (String(window.location.hash || "") !== "#" + name) {
        try { window.history.replaceState(null, "", "#" + name); } catch (e) { window.location.hash = name; }
      }
    }));
    window.addEventListener("hashchange", () => activateServicesTab(tabFromHash()));
    // 2026-12-28 新口径：读取流协议与流/管理访问控制（证书由管理员自行管理，不再有证书表单）。
    const splitAccessList = (id) => {
      const el = document.getElementById(id);
      return String((el && el.value) || "").split(/[\s,]+/).map((x) => x.trim()).filter((x) => x !== "");
    };
    const readPublishSettingsPayload = () => {
      const modeEl = document.getElementById("pub-root-mode");
      const rootPathEl = document.getElementById("pub-root-path");
      const defaultPathEl = document.getElementById("pub-default-path");
      const aliases = [];
      document.querySelectorAll("#pub-alias-list .pub-alias-row").forEach((row) => {
        const p = row.querySelector('[data-alias-field="prefix"]');
        const r = row.querySelector('[data-alias-field="root"]');
        if (p && String(p.value || "").trim() !== "") aliases.push({ prefix: String(p.value).trim(), root: String((r && r.value) || "auto").trim() || "auto" });
      });
      const protocolEl = document.getElementById("pub-protocol");
      return {
        defaultPath: String((defaultPathEl && defaultPathEl.value) || "/").trim() || "/",
        root: (modeEl && modeEl.value === "custom") ? String((rootPathEl && rootPathEl.value) || "").trim() : "auto",
        aliases,
        protocol: protocolEl ? String(protocolEl.value || "both") : "both",
        access: {
          stream: { allow: splitAccessList("pub-access-stream-allow"), deny: splitAccessList("pub-access-stream-deny") },
          admin: { allow: splitAccessList("pub-access-admin-allow"), deny: splitAccessList("pub-access-admin-deny") },
        },
      };
    };

    const openPublishModal = (id) => {
      const s = id ? findService(id) : null;
      const root = document.getElementById("modal-root");
      if (!root) return;
      // 2026-12-25（QA）：自动入口的访问策略由同频道/同 target 的手动入口决定时，禁用本处编辑并提示。
      const manualConflict = !!(s && s.auto_publish && (pub.services || []).some((x) =>
        x && x.id !== s.id && x.channel === s.channel && !x.auto_publish
        && String(x.target || "") === String(s.target || "")));
      const channelOptions = (pub.channels || []).map((c) => '<option value="' + escapeHtml(c.name) + '"' + (s && s.channel === c.name ? " selected" : "") + ">" + escapeHtml(c.name) + "</option>").join("");
      const opt = (value, label, current) => '<option value="' + value + '"' + (value === current ? " selected" : "") + ">" + label + "</option>";
      root.innerHTML = '<div class="modal-backdrop"><div class="modal" role="dialog" aria-modal="true">'
        + '<div class="modal-hd"><h3 class="modal-title">' + (s ? "编辑访问入口" : "新建访问入口") + '</h3><button class="btn btn-sm" data-modal="cancel">关闭</button></div>'
        + '<div class="modal-bd"><div class="form-grid">'
        + '<div class="field"><label>频道</label><select id="pb-channel">' + channelOptions + "</select></div>"
        + '<div class="field"><label>输出名</label><input id="pb-output" type="text" value="' + escapeHtml(s ? s.output : "hls") + '"></div>'
        + '<div class="field"><label>媒体类型</label><select id="pb-kind">' + opt("HLS", "HLS", s ? s.kind : "HLS") + opt("DASH", "DASH", s ? s.kind : "HLS") + "</select></div>"
        + '<div class="field"><label>发布模式</label><select id="pb-mode">'
        + opt("frampp-subpath", "frampp 子路径", s ? s.mode : "frampp-subpath")
        + opt("none", "不发布", s ? s.mode : "frampp-subpath") + "</select></div>"
        + '<div class="field"><label>子路径</label><input id="pb-path" type="text" value="' + escapeHtml(s ? (s.path || "") : "/live/channel") + '"></div>'
        + '<div class="field"><label>访问策略</label><select id="pb-access"' + (manualConflict ? " disabled" : "") + '>'
        + opt("public", "public（公开）", s ? s.access : "intranet")
        + opt("intranet", "intranet（仅内网）", s ? s.access : "intranet")
        + opt("custom", "custom（自定义）", s ? s.access : "intranet") + "</select></div>"
        + '<div class="field full"><label>allow IP/CIDR（每行一个，也可逗号分隔）</label><textarea id="pb-allow" class="acl-textarea" rows="3"' + (manualConflict ? " disabled" : "") + ' placeholder="每行一个 IP/CIDR">' + escapeHtml(s && Array.isArray(s.allow) ? s.allow.join("\n") : "") + '</textarea></div>'
        + '<div class="field full"><label>deny IP/CIDR（优先，每行一个）</label><textarea id="pb-deny" class="acl-textarea" rows="3"' + (manualConflict ? " disabled" : "") + ' placeholder="每行一个 IP/CIDR">' + escapeHtml(s && Array.isArray(s.deny) ? s.deny.join("\n") : "") + '</textarea></div>'
        + '</div>' + (manualConflict ? '<div class="inline-note" style="margin-top:12px">该自动入口的访问策略跟随同频道/同目标的手动入口（当前存在手动入口）；此处修改不会生效，请在手动入口上修改。</div>' : '') + '<div class="inline-note" style="margin-top:12px">子路径需唯一；独立端口发布已取消；deny 优先。</div></div>'
        + '<div class="modal-ft"><button class="btn" data-modal="cancel">取消</button><button class="btn btn-primary" data-modal="save">保存</button></div></div></div>';
      root.querySelectorAll('[data-modal="cancel"]').forEach((b) => b.addEventListener("click", closeModal));
      root.querySelector('[data-modal="save"]').addEventListener("click", async () => {
        const body = {
          id: s ? s.id : "",
          channel: pval("pb-channel"),
          output: pval("pb-output"),
          kind: pval("pb-kind"),
          mode: pval("pb-mode"),
          path: pval("pb-path"),
          port: 0,
          access: pval("pb-access"),
          allow: pval("pb-allow"),
          deny: pval("pb-deny"),
        };
        const { response, data } = await api("/api/v1/publish", { method: "POST", body: JSON.stringify(body) });
        if (response.ok && data && data.ok) {
          closeModal();
          toast("已保存访问入口", "ok");
          setTimeout(() => window.location.reload(), 600);
        } else {
          toast((data && data.message) || "保存失败", "error");
        }
      });
    };

    const deletePublish = async (id) => {
      if (!window.confirm("删除该访问入口？")) return;
      const { response, data } = await api("/api/v1/publish/" + encodeURIComponent(id), { method: "DELETE" });
      if (response.ok && data && data.ok) {
        toast("已删除", "ok");
        setTimeout(() => window.location.reload(), 600);
      } else {
        toast((data && data.message) || "删除失败", "error");
      }
    };

    const testPublish = async () => {
      const out = document.getElementById("pub-test-result");
      const body = {
        ip: pval("pub-test-ip"),
        policy: pval("pub-test-policy") || "custom",
        allow: pval("pub-test-allow"),
        deny: pval("pub-test-deny"),
      };
      if (!body.ip) {
        if (out) out.textContent = "请输入 IP";
        return;
      }
      const { response, data } = await api("/api/v1/publish/test", { method: "POST", body: JSON.stringify(body) });
      if (response.ok && data && data.ok) {
        const allowed = !!data.data.allowed;
        if (out) out.textContent = body.ip + " → " + (allowed ? "允许访问" : "拒绝访问") + "（deny 优先）";
      } else if (out) {
        out.textContent = (data && data.message) || "测试失败";
      }
    };

    document.addEventListener("click", async (event) => {
      const btn = event.target.closest("[data-action]");
      if (!btn) return;
      const action = btn.getAttribute("data-action");
      const id = btn.getAttribute("data-publish") || "";
      if (action === "pub-alias-add") {
        const list = document.getElementById("pub-alias-list");
        if (list) {
          const row = document.createElement("div");
          row.className = "form-grid pub-alias-row";
          row.style.marginTop = "8px";
          row.innerHTML = '<div class="field"><label>额外前缀</label><input type="text" data-alias-field="prefix" placeholder="/live"></div>'
            + '<div class="field"><label>指向的存储根</label><input type="text" data-alias-field="root" value="auto" placeholder="auto 或绝对目录"></div>'
            + '<div class="field" style="align-self:end"><button class="btn btn-sm btn-danger" type="button" data-action="pub-alias-remove">移除前缀</button></div>';
          list.appendChild(row);
        }
        return;
      }
      if (action === "pub-alias-remove") {
        const row = btn.closest(".pub-alias-row");
        if (row) row.remove();
        return;
      }
      if (action === "publish-settings-save" || action === "publish-settings-apply") {
        const initEl = document.getElementById("publish-settings-init");
        let psInit = {};
        try { psInit = JSON.parse((initEl && initEl.textContent) || "{}"); } catch (e) { psInit = {}; }
        if (action === "publish-settings-apply") {
          if (!window.confirm("按当前映射设置重新生成并应用站点映射？")) return;
          btn.disabled = true;
          try {
            const { response, data } = await api(appBase + "/api/v1/publish/apply", { method: "POST", body: JSON.stringify({}) });
            setPublishHint((data && data.message) || (response.ok ? "已应用并发布" : "应用失败"));
            if (response.ok && data && data.ok) { window.setTimeout(() => window.location.reload(), 800); }
          } catch (e) { setPublishHint("请求失败：" + e.message); } finally { btn.disabled = false; }
          return;
        }
        const payload = Object.assign(readPublishSettingsPayload(), {
          if_digest: String(psInit.digest || ""),
        });
        const fmtAffected = (list) => (Array.isArray(list) ? list : []).map((a) => "· " + a.channel + "/" + a.output + "：" + ((a.old_urls || []).join(", ") || "未暴露") + " → " + ((a.new_urls || []).join(", ") || "未暴露")).join("\n");
        btn.disabled = true;
        try {
          const pv = await api(appBase + "/api/v1/publish/settings", { method: "PUT", body: JSON.stringify(Object.assign({}, payload, { preview: true })) });
          if (!(pv.response.ok && pv.data && pv.data.ok)) {
            setPublishHint((pv.data && pv.data.message) || "保存失败");
            return;
          }
          const affected = (pv.data.data && pv.data.data.affected) || [];
          const msg = affected.length > 0 ? "修改映射将影响以下频道/输出，确认保存并应用？\n\n" + fmtAffected(affected) : "映射无变化或未影响已暴露 URL，确认保存？";
          if (!window.confirm(msg)) return;
          const { response, data } = await api(appBase + "/api/v1/publish/settings", { method: "PUT", body: JSON.stringify(payload) });
          if (response.ok && data && data.ok) {
            setPublishHint("已保存，应用并发布后生效（未发布 404 属预期）");
            window.setTimeout(() => window.location.reload(), 800);
          } else {
            setPublishHint((data && data.message) || "保存失败");
          }
        } catch (e) { setPublishHint("请求失败：" + e.message); } finally { btn.disabled = false; }
        return;
      }
      if (action === "publish-new") openPublishModal("");
      else if (action === "publish-edit") openPublishModal(id);
      else if (action === "publish-delete") deletePublish(id);
      else if (action === "publish-test") testPublish();
      else if (action === "publish-publish") {
        // W58：推导入口一键发布（内网策略 + frampp 子路径），保存后由控制面下发并重载。
        btn.disabled = true;
        try {
          const { response, data } = await api("/api/v1/publish", {
            method: "POST",
            body: JSON.stringify({
              channel: btn.getAttribute("data-channel") || "",
              output: btn.getAttribute("data-output") || "",
              kind: btn.getAttribute("data-kind") || "HLS",
              mode: "frampp-subpath",
              access: "intranet",
            }),
          });
          if (response.ok && data && data.ok) {
            toast("已发布，正在生效…", "ok");
            setTimeout(() => window.location.reload(), 1600);
          } else {
            toast((data && data.message) || "发布失败", "error");
          }
        } catch (e) {
          toast("请求失败：" + e.message, "error");
        } finally {
          btn.disabled = false;
        }
      }
    });
  }

  // 系统页运行设置：只提交白名单键，写入经控制面。
  if (document.querySelector('[data-action="save-settings"]')) {
    document.addEventListener("click", async (event) => {
      const btn = event.target.closest('[data-action="save-settings"]');
      if (!btn) return;
      const runtime = {};
      // 页面用中性标识（T4-50 不允许出现技术栈字样），提交前映射回真实配置键。
      const RUNTIME_KEY_ALIASES = { log_level: "log_ffmpeg_level", log_full: "log_ffmpeg_full" };
      document.querySelectorAll("[data-runtime]").forEach((input) => {
        const attr = input.getAttribute("data-runtime");
        if (!attr) return;
        const key = RUNTIME_KEY_ALIASES[attr] || attr;
        // 枚举类设置（如下拉）直接提交字符串；T4-78 布尔开关提交 JSON 布尔；数值类仍转成数字。
        const runtimeType = input.getAttribute("data-runtime-type");
        if (runtimeType === "bool") {
          runtime[key] = String(input.value) === "true" || String(input.value) === "1";
        } else if (runtimeType === "string" || input.tagName === "SELECT") {
          runtime[key] = String(input.value);
        } else {
          runtime[key] = Number(input.value);
        }
      });
      const { response, data } = await api("/api/v1/system/settings", {
        method: "POST",
        body: JSON.stringify({ runtime: runtime }),
      });
      if (response.ok && data && data.ok) {
        toast("设置已保存：" + (data.data.note || "重启后生效"), "ok");
      } else {
        toast((data && data.message) || "保存失败", "error");
      }
    });
  }

  // API 令牌轮换（T4-50b）：确认后生成新令牌，只显示一次，旧令牌立即失效。
  if (document.querySelector('[data-action="rotate-token"]')) {
    document.addEventListener("click", async (event) => {
      const btn = event.target.closest('[data-action="rotate-token"]');
      if (!btn || btn.disabled) return;
      if (!window.confirm("轮换后旧令牌立即失效，调用方需要更新。确认轮换？")) return;
      btn.disabled = true;
      const { response, data } = await api("/api/v1/system/token/rotate", { method: "POST" });
      if (!(response.ok && data && data.ok)) {
        toast((data && data.message) || "轮换失败", "error");
        btn.disabled = false;
        return;
      }
      const token = String((data.data || {}).token || "");
      const box = document.getElementById("token-result");
      if (box) {
        box.innerHTML = "";
        const label = document.createElement("div");
        label.className = "card-sub";
        label.textContent = "新令牌（只显示一次，请立即复制）";
        const wrap = document.createElement("div");
        wrap.className = "config-actions";
        const input = document.createElement("input");
        input.type = "text";
        input.readOnly = true;
        input.value = token;
        input.style.minWidth = "360px";
        const copy = document.createElement("button");
        copy.type = "button";
        copy.className = "btn";
        copy.textContent = "复制";
        copy.addEventListener("click", () => {
          input.select();
          if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(token).then(() => toast("已复制", "ok")).catch(() => {});
          } else {
            document.execCommand("copy");
            toast("已复制", "ok");
          }
        });
        wrap.appendChild(input);
        wrap.appendChild(copy);
        box.appendChild(label);
        box.appendChild(wrap);
      }
      toast("令牌已轮换，旧令牌已失效", "ok");
    });
  }

  // 「API 与集成」页标签（BL-10，2026-12-30）：hash #keys（默认）/#docs 切换，无 JS 时两个面板全部可读。
  if (document.querySelector("[data-api-tab]")) {
    const apiTabButtons = Array.from(document.querySelectorAll("[data-api-tab]"));
    const apiTabPanels = Array.from(document.querySelectorAll("[data-api-panel]"));
    const activateApiTab = (name) => {
      let target = String(name || "keys");
      if (!apiTabButtons.some((tab) => tab.dataset.apiTab === target)) {
        target = "keys";
      }
      apiTabButtons.forEach((tab) => {
        const on = tab.dataset.apiTab === target;
        tab.classList.toggle("active", on);
        tab.setAttribute("aria-selected", on ? "true" : "false");
      });
      apiTabPanels.forEach((panel) => {
        panel.hidden = panel.dataset.apiPanel !== target;
      });
    };
    activateApiTab((window.location.hash || "#keys").replace("#", ""));
    document.addEventListener("click", (event) => {
      const tab = event.target.closest("[data-api-tab]");
      if (!tab) return;
      const name = String(tab.dataset.apiTab || "keys");
      activateApiTab(name);
      if (window.location.hash !== "#" + name) {
        window.location.hash = name;
      }
    });
    window.addEventListener("hashchange", () => {
      activateApiTab((window.location.hash || "#keys").replace("#", ""));
    });
  }

  // 系统 API Key 管理（BL-10，2026-12-30）：创建/轮换只显示一次明文，列表不回显；吊销/删除后刷新。
  if (document.querySelector('[data-action="api-key-create"]')) {
    const resultBox = document.getElementById("api-key-result");
    const showApiKeySecret = (secret, note) => {
      if (!resultBox || !secret) return;
      resultBox.innerHTML = "";
      const label = document.createElement("div");
      label.className = "inline-note warn";
      label.textContent = note || "新 API Key 只显示一次，请立即复制保存；刷新页面后不再显示";
      const wrap = document.createElement("div");
      wrap.className = "config-actions";
      const input = document.createElement("input");
      input.type = "text";
      input.readOnly = true;
      input.id = "api-key-secret";
      input.value = secret;
      input.style.minWidth = "420px";
      const copy = document.createElement("button");
      copy.type = "button";
      copy.className = "btn";
      copy.textContent = "复制";
      copy.addEventListener("click", () => {
        input.select();
        if (navigator.clipboard && window.isSecureContext) {
          navigator.clipboard.writeText(secret).then(() => toast("已复制", "ok")).catch(() => {});
        } else {
          document.execCommand("copy");
          toast("已复制", "ok");
        }
      });
      const refresh = document.createElement("button");
      refresh.type = "button";
      refresh.className = "btn btn-primary";
      refresh.textContent = "我已保存，刷新列表";
      refresh.addEventListener("click", () => window.location.reload());
      wrap.appendChild(input);
      wrap.appendChild(copy);
      wrap.appendChild(refresh);
      resultBox.appendChild(label);
      resultBox.appendChild(wrap);
    };

    document.addEventListener("click", async (event) => {
      const createBtn = event.target.closest('[data-action="api-key-create"]');
      if (createBtn) {
        const nameInput = document.getElementById("api-key-name");
        const name = nameInput ? nameInput.value.trim() : "";
        if (!name) {
          toast("请填写 API Key 名称", "error");
          return;
        }
        const scopeSel = document.getElementById("api-key-scope");
        const expirySel = document.getElementById("api-key-expiry");
        const scope = scopeSel ? scopeSel.value : "channels:read";
        const daysRaw = expirySel ? expirySel.value : "";
        createBtn.disabled = true;
        try {
          const payload = {
            name: name,
            scopes: [scope],
            expires_in_days: daysRaw === "" ? 0 : Number(daysRaw),
          };
          const { response, data } = await api("/api/v1/system/api-keys", { method: "POST", body: JSON.stringify(payload) });
          if (!(response.ok && data && data.ok)) {
            toast((data && data.message) || "创建失败", "error");
            createBtn.disabled = false;
            return;
          }
          const result = (data.data || {});
          showApiKeySecret(String(result.key || ""), String(result.note || ""));
          toast("API Key 已创建，请立即保存明文", "ok");
          if (nameInput) {
            nameInput.value = "";
          }
        } catch (e) {
          toast("请求失败：" + e.message, "error");
        }
        createBtn.disabled = false;
        return;
      }

      const rotateBtn = event.target.closest('[data-action="api-key-rotate"]');
      if (rotateBtn) {
        const id = String(rotateBtn.dataset.keyId || "");
        const name = String(rotateBtn.dataset.keyName || id);
        if (!id || !window.confirm("轮换后旧 API Key 立即失效，调用方需更新为新的 Key：" + name + "。确认轮换？")) return;
        // 有效期：留空保留原值；已过期 Key 必须填写新的有效天数（由后端 422 兜底校验）。
        const daysInput = window.prompt("轮换 " + name + "：输入新的有效期天数（1-3650）；留空保留原有效期（已过期 Key 必须填写）", "");
        if (daysInput === null) return;
        const daysText = daysInput.trim();
        const rotatePayload = {};
        if (daysText !== "") {
          if (!/^\d+$/.test(daysText) || Number(daysText) < 1 || Number(daysText) > 3650) {
            toast("有效期需为 1-3650 的整数天数", "error");
            return;
          }
          rotatePayload.expires_in_days = Number(daysText);
        }
        rotateBtn.disabled = true;
        try {
          const { response, data } = await api("/api/v1/system/api-keys/" + encodeURIComponent(id) + "/rotate", { method: "POST", body: JSON.stringify(rotatePayload) });
          if (!(response.ok && data && data.ok)) {
            toast((data && data.message) || "轮换失败", "error");
            rotateBtn.disabled = false;
            return;
          }
          const result = (data.data || {});
          showApiKeySecret(String(result.key || ""), String(result.note || ""));
          toast("API Key 已轮换，旧 Key 已失效", "ok");
        } catch (e) {
          toast("请求失败：" + e.message, "error");
        }
        rotateBtn.disabled = false;
        return;
      }

      const revokeBtn = event.target.closest('[data-action="api-key-revoke"]');
      if (revokeBtn) {
        const id = String(revokeBtn.dataset.keyId || "");
        const name = String(revokeBtn.dataset.keyName || id);
        if (!id || !window.confirm("吊销后该 API Key 立即不可用，且不能恢复：" + name + "。确认吊销？")) return;
        revokeBtn.disabled = true;
        try {
          const { response, data } = await api("/api/v1/system/api-keys/" + encodeURIComponent(id) + "/revoke", { method: "POST", body: "{}" });
          if (response.ok && data && data.ok) {
            toast("API Key 已吊销", "ok");
            setTimeout(() => window.location.reload(), 500);
            return;
          }
          toast((data && data.message) || "吊销失败", "error");
        } catch (e) {
          toast("请求失败：" + e.message, "error");
        }
        revokeBtn.disabled = false;
        return;
      }

      const deleteBtn = event.target.closest('[data-action="api-key-delete"]');
      if (deleteBtn) {
        const id = String(deleteBtn.dataset.keyId || "");
        const name = String(deleteBtn.dataset.keyName || id);
        if (!id || !window.confirm("删除后将移除 API Key 记录（已吊销的 Key 不再出现在列表）：" + name + "。确认删除？")) return;
        deleteBtn.disabled = true;
        try {
          const { response, data } = await api("/api/v1/system/api-keys/" + encodeURIComponent(id), { method: "DELETE" });
          if (response.ok && data && data.ok) {
            toast("API Key 已删除", "ok");
            setTimeout(() => window.location.reload(), 500);
            return;
          }
          toast((data && data.message) || "删除失败", "error");
        } catch (e) {
          toast("请求失败：" + e.message, "error");
        }
        deleteBtn.disabled = false;
      }
    });
  }

  // 转码能力重新检测（T4-19）：刷新探测缓存后重载页面。
  if (document.querySelector('[data-action="refresh-capabilities"]')) {
    document.addEventListener("click", async (event) => {
      const btn = event.target.closest('[data-action="refresh-capabilities"]');
      if (!btn) return;
      btn.disabled = true;
      const { response, data } = await api("/api/v1/system/capabilities/refresh", { method: "POST" });
      if (response.ok && data && data.ok) {
        toast("能力检测已刷新", "ok");
        setTimeout(() => window.location.reload(), 400);
      } else {
        toast((data && data.message) || "重新检测失败", "error");
        btn.disabled = false;
      }
    });
  }

  // 系统工具路径（T4-48）：保存路径并立即检测，状态就地更新。
  if (document.querySelector('[data-action="save-tools"]')) {
    const toolsHint = document.getElementById("tools-hint");
    const setToolsHint = (text) => { if (toolsHint) toolsHint.textContent = text; };
    const renderToolItems = (items) => {
      (Array.isArray(items) ? items : []).forEach((item) => {
        const key = String(item.key || "");
        if (!key) return;
        const stateEl = document.querySelector('[data-tool-state="' + key + '"]');
        const versionEl = document.querySelector('[data-tool-version="' + key + '"]');
        const path = String(item.path || "");
        const state = path === "" ? "未配置" : (item.available ? "可用" : "不可用");
        if (stateEl) {
          stateEl.textContent = state;
          stateEl.className = "pill " + (path === "" ? "warn" : (item.available ? "ok" : "bad"));
        }
        if (versionEl) versionEl.textContent = String(item.version || item.note || "");
      });
    };
    document.addEventListener("click", async (event) => {
      const btn = event.target.closest('[data-action="save-tools"], [data-action="detect-tools"]');
      if (!btn) return;
      const isSave = btn.getAttribute("data-action") === "save-tools";
      if (isSave) {
        const tools = {};
        document.querySelectorAll("[data-tool]").forEach((input) => {
          tools[input.getAttribute("data-tool")] = String(input.value || "").trim();
        });
        const { response, data } = await api("/api/v1/system/settings", {
          method: "POST",
          body: JSON.stringify({ tools: tools }),
        });
        if (!(response.ok && data && data.ok)) {
          toast((data && data.message) || "保存失败", "error");
          return;
        }
      }
      const { response, data } = await api("/api/v1/tools");
      if (response.ok && data && data.ok) {
        renderToolItems((data.data || {}).items || []);
        setToolsHint("检测完成");
        if (isSave) toast("工具路径已保存并检测", "ok");
      } else {
        toast((data && data.message) || "检测失败", "error");
      }
    });
  }

  // 频道生成工具（T4-38）：解析流与抓包由服务端执行，这里只展示结果并填入草稿。
  const toolsCard = document.getElementById("tools-card");
  if (toolsCard) {
    const resultBox = document.getElementById("tool-result");
    const hint = document.getElementById("tool-hint");
    const setHint = (text, kind) => {
      if (!hint) return;
      hint.textContent = text;
      hint.className = "hint" + (kind ? " " + kind : "");
    };
    const fillFirstInput = (url) => {
      const box = document.getElementById("wiz-inputs");
      if (!box || !url) return false;
      const input = box.querySelector('[data-field="url"]');
      if (!input) return false;
      input.value = url;
      input.dispatchEvent(new Event("input", { bubbles: true }));
      return true;
    };
    const applyDraft = (draft) => {
      const raw = document.getElementById("config-raw");
      if (!raw || !draft) return false;
      raw.value = draft;
      raw.dispatchEvent(new Event("input", { bubbles: true }));
      const step = document.querySelector('[data-step="3"]');
      if (step) step.click();
      return true;
    };
    const renderProbe = (data) => {
      const streams = Array.isArray(data.streams) ? data.streams : [];
      const programs = Array.isArray(data.programs) ? data.programs : [];
      let html = '<div class="card-sub" style="margin-top:12px;font-weight:700">解析结果' + (data.suggested_name ? " · 建议频道名 " + escapeHtml(data.suggested_name) : "") + "</div>";
      if (programs.length) {
        html += '<div class="table-wrap"><table><thead><tr><th>节目</th><th>服务名</th><th>PMT PID</th></tr></thead><tbody>'
          + programs.map((p) => '<tr><td>' + escapeHtml(String(p.program_id || "")) + "</td><td>" + escapeHtml(p.service_name || "—") + "</td><td>" + escapeHtml(String(p.pmt_pid === null || p.pmt_pid === undefined ? "—" : p.pmt_pid)) + "</td></tr>").join("")
          + "</tbody></table></div>";
      }
      if (streams.length) {
        html += '<div class="table-wrap" style="margin-top:8px"><table><thead><tr><th>流索引</th><th>PID</th><th>类型</th><th>编码</th><th>语言</th></tr></thead><tbody>'
          + streams.map((s) => '<tr><td>' + escapeHtml(String(s.index)) + "</td><td>" + escapeHtml(s.pid === null || s.pid === undefined ? "—" : String(s.pid)) + "</td><td>" + escapeHtml(s.type || "") + "</td><td>" + escapeHtml(s.codec || "") + "</td><td>" + escapeHtml(s.language || "—") + "</td></tr>").join("")
          + "</tbody></table></div>";
      } else {
        html += '<div class="inline-note warn">没有解析到节目/PID；可直接使用输入地址。</div>';
      }
      if (data.draft) {
        html += '<div class="field" style="margin-top:12px"><label>草稿（默认停用）</label><textarea id="tool-draft" rows="8" spellcheck="false">' + escapeHtml(data.draft) + "</textarea></div>"
          + '<div class="config-actions"><button class="btn btn-sm" type="button" data-tool-apply="draft">写入配置内容（第 4 步）</button>'
          + (data.target ? '<button class="btn btn-sm" type="button" data-tool-apply="url">填入输入 URL</button>' : "") + "</div>";
      }
      resultBox.innerHTML = html;
      resultBox.querySelectorAll("[data-tool-apply]").forEach((btn) => {
        btn.addEventListener("click", () => {
          const draft = document.getElementById("tool-draft");
          if (btn.getAttribute("data-tool-apply") === "url") {
            const target = document.getElementById("tool-probe-target");
            const ok = fillFirstInput(target ? target.value.trim() : "");
            toast(ok ? "已填入第一个输入地址" : "没有可填写的输入", ok ? "ok" : "error");
          } else {
            const ok = applyDraft(draft ? draft.value : "");
            toast(ok ? "草稿已写入配置内容" : "未找到配置内容编辑框", ok ? "ok" : "error");
          }
        });
      });
    };
    const renderCapture = (data) => {
      const sessions = Array.isArray(data.sessions) ? data.sessions : [];
      let html = '<div class="card-sub" style="margin-top:12px;font-weight:700">抓包结果 · ' + escapeHtml(String(data.bytes || 0)) + " 字节</div>";
      if (data.note) {
        html += '<div class="inline-note warn">' + escapeHtml(data.note) + "</div>";
      }
      if (sessions.length) {
        html += '<div class="table-wrap"><table><thead><tr><th>源</th><th>目标</th><th>包数</th><th>地址</th><th class="right">操作</th></tr></thead><tbody>'
          + sessions.map((s) => '<tr><td>' + escapeHtml(s.src + ":" + s.src_port) + "</td><td>" + escapeHtml(s.dst + ":" + s.dst_port) + "</td><td>" + escapeHtml(String(s.packets)) + "</td><td><span class=\"source-url\">" + escapeHtml(s.url || "") + "</span></td><td class=\"right\"><button class=\"btn btn-sm\" type=\"button\" data-tool-session=\"" + escapeHtml(s.url || "") + "\">解析此会话</button></td></tr>").join("")
          + "</tbody></table></div>";
      } else {
        html += '<div class="inline-note warn">没有会话列表；可手填输入地址，或安装解析工具后重试。</div>';
      }
      if (data.suggested_name) {
        html += '<div class="hint" style="margin-top:8px">建议频道名：' + escapeHtml(data.suggested_name) + "</div>";
      }
      if (data.draft) {
        html += '<div class="field" style="margin-top:12px"><label>草稿（默认停用）</label><textarea id="tool-draft" rows="8" spellcheck="false">' + escapeHtml(data.draft) + "</textarea></div>"
          + '<div class="config-actions"><button class="btn btn-sm" type="button" data-tool-apply="draft">写入配置内容（第 4 步）</button></div>';
      }
      resultBox.innerHTML = html;
      resultBox.querySelectorAll("[data-tool-session]").forEach((btn) => {
        btn.addEventListener("click", () => {
          const target = document.getElementById("tool-probe-target");
          if (target) target.value = btn.getAttribute("data-tool-session") || "";
          probe();
        });
      });
      resultBox.querySelectorAll("[data-tool-apply]").forEach((btn) => {
        btn.addEventListener("click", () => {
          const draft = document.getElementById("tool-draft");
          const ok = applyDraft(draft ? draft.value : "");
          toast(ok ? "草稿已写入配置内容" : "未找到配置内容编辑框", ok ? "ok" : "error");
        });
      });
    };
    const probe = async () => {
      const target = (document.getElementById("tool-probe-target") || {}).value || "";
      if (!String(target).trim()) {
        toast("请填写解析地址", "error");
        return;
      }
      setHint("解析中…");
      const { response, data } = await api("/api/v1/tools/probe", {
        method: "POST",
        body: JSON.stringify({ target: String(target).trim() }),
      });
      if (response.ok && data && data.ok) {
        renderProbe(data.data || {});
        setHint("解析完成；可把草稿写入第 4 步");
      } else {
        setHint("解析失败：" + ((data && data.message) || "未知错误"), "bad");
        toast((data && data.message) || "解析失败", "error");
      }
    };
    const capture = async () => {
      const iface = ((document.getElementById("tool-capture-iface") || {}).value || "").trim();
      const seconds = Number(((document.getElementById("tool-capture-seconds") || {}).value || "30"));
      if (!iface) {
        toast("请填写网卡名", "error");
        return;
      }
      setHint("抓包中（最多 " + Math.max(5, Math.min(300, seconds || 30)) + " 秒）…");
      const { response, data } = await api("/api/v1/tools/capture", {
        method: "POST",
        body: JSON.stringify({ iface: iface, seconds: seconds || 30 }),
      });
      if (response.ok && data && data.ok) {
        renderCapture(data.data || {});
        setHint("抓包完成；选一路会话可继续解析");
      } else {
        setHint("抓包失败：" + ((data && data.message) || "未知错误"), "bad");
        toast((data && data.message) || "抓包失败", "error");
      }
    };
    document.addEventListener("click", (event) => {
      const btn = event.target.closest("[data-action]");
      if (!btn) return;
      const action = btn.getAttribute("data-action");
      if (action === "tool-probe") probe();
      else if (action === "tool-capture") capture();
    });
  }

  // T4-89：简单模式 / 高级模式（只改界面呈现；浏览器记住偏好；可随时切换、不丢配置）。
  const applyUiMode = (mode) => {
    const advanced = mode === "advanced";
    document.documentElement.className = advanced ? "mode-advanced" : "mode-simple";
    const toggle = document.querySelector('[data-action="toggle-ui-mode"]');
    if (toggle) toggle.textContent = advanced ? "简单模式" : "高级模式";
  };
  try { applyUiMode(localStorage.getItem("tva_ui_mode") === "advanced" ? "advanced" : "simple"); } catch (e) { applyUiMode("simple"); }
  document.addEventListener("click", (event) => {
    const toggle = event.target.closest('[data-action="toggle-ui-mode"]');
    if (!toggle) return;
    const next = document.documentElement.classList.contains("mode-advanced") ? "simple" : "advanced";
    try { localStorage.setItem("tva_ui_mode", next); } catch (e) { /* 隐私模式忽略 */ }
    applyUiMode(next);
  });

  // T4-81：存储相关错误提示附「改用磁盘」动作；T4-80：系统页内存盘按钮。
  function storageFixButton(message) {
    const msg = String(message || "");
    if (msg.indexOf("storage.tmpfs.") !== -1 || msg.indexOf("内存盘") !== -1 || msg.indexOf("改用磁盘") !== -1 || msg.indexOf("preview.retention") !== -1) {
      return '<button class="btn btn-sm" type="button" data-action="outputs-use-disk">改用磁盘</button>';
    }
    return "";
  }
  function switchOutputsToDisk() {
    document.querySelectorAll('[data-field="storageMode"]').forEach((el) => {
      el.value = "disk";
      el.dispatchEvent(new Event("change", { bubbles: true }));
    });
    const hint = document.getElementById("outputs-hint");
    if (hint) hint.textContent = "已切换为磁盘输出，请重新校验或保存";
  }
  const quickForm = document.getElementById("quick-create-form");
  if (quickForm) {
    quickForm.addEventListener("submit", async (event) => {
      event.preventDefault();
      const box = document.getElementById("quick-create-result");
      const button = quickForm.querySelector('[data-action="quick-create"]');
      const name = String((document.getElementById("new-channel-name") || {}).value || "").trim();
      const channelId = String((document.getElementById("new-channel-id") || {}).value || "").trim();
      const url = String((document.getElementById("new-channel-url") || {}).value || "").trim();
      const profile = String((document.getElementById("new-channel-profile") || {}).value || "");
      const description = String((document.getElementById("new-channel-desc") || {}).value || "").trim();
      const nameInput = document.getElementById("new-channel-name");
      const nameError = channelNameError(name);
      if (nameError) {
        setFieldError(nameInput, nameError);
        feedback(box, "warn", nameError);
        if (nameInput) nameInput.focus();
        return;
      }
      setFieldError(nameInput, "");
      if (!url) { feedback(box, "warn", "请填写输入地址"); return; }
      if (button) button.disabled = true;
      const quickPayload = { name, channel_id: channelId, inputs: [{ url }], profile, description };
      if (quickForm.dataset.storageMode) quickPayload.storageMode = quickForm.dataset.storageMode;
      try {
        const { response, data } = await api("/api/v1/channels", { method: "POST", body: JSON.stringify(quickPayload) });
        if (response.ok && data && data.ok) {
          const created = data.data || {};
          const createdName = String(created.channel || name);
          const createdId = String(created.channel_id || channelId || "");
          const publishInfo = created.publish && typeof created.publish === "object" ? created.publish : null;
          const publishFailed = !!(publishInfo && publishInfo.attempted && publishInfo.ok === false);
          const publishOk = !!(publishInfo && publishInfo.ok === true);
          const startInfo = created.auto_start && typeof created.auto_start === "object" ? created.auto_start : null;
          const startFailed = !!(startInfo && startInfo.attempted && startInfo.ok === false);
          const startOk = !!(startInfo && startInfo.attempted && startInfo.ok === true);
          if (box) {
            const publishNote = publishFailed
              ? '<div class="inline-note warn" style="margin-top:8px"><div style="flex:1">未发布 · 发布失败：'
                + escapeHtml(publishInfo.reason || publishInfo.message || "未知原因")
                + ' <button class="btn btn-sm" type="button" data-action="publish-channel" data-channel="'
                + escapeHtml(createdName) + '">重试发布</button></div></div>'
              : (publishOk
                ? '<div class="inline-note ok" style="margin-top:8px"><div style="flex:1">'
                  + escapeHtml(publishInfo.status === "publishing" ? "发布中（稍后生效）" : "已发布（启动后可访问）")
                  + (publishInfo.url ? " · " + escapeHtml(publishInfo.url) : "")
                  + "</div></div>"
                : "");
            const startMsg = startInfo
              ? (startFailed
                ? (startInfo.message || ("自动启动失败：" + (startInfo.reason || "未知原因")))
                : (startInfo.message || "频道已创建并自动启动"))
              : "已创建";
            const startNote = '<div class="inline-note ' + (startFailed ? "warn" : "ok") + '"><div style="flex:1">'
              + escapeHtml(startMsg) + (createdId ? " · 频道 ID #" + escapeHtml(createdId) : "")
              + (startFailed ? ' <button class="btn btn-sm" type="button" data-action="quick-start" data-channel="' + escapeHtml(createdName) + '">重试启动</button>' : "")
              + "</div></div>";
            box.innerHTML = startNote
              + publishNote
              + '<div class="config-actions" style="margin-top:8px">'
              + (!startOk ? '<button class="btn btn-primary btn-sm" type="button" data-action="quick-start" data-channel="' + escapeHtml(createdName) + '">' + (startFailed ? "重试启动" : "启动") + '</button>' : "")
              + '<a class="btn btn-sm" href="' + appBase + "/channels/" + encodeURIComponent(createdName) + '/edit">进入高级配置</a>'
              + '<a class="btn btn-sm" href="' + appBase + '/services">服务访问</a>'
              + '<a class="btn btn-sm" href="' + appBase + "/channels/" + encodeURIComponent(createdName) + '">查看频道</a>'
              + "</div>";
          }
          const publishLabel = publishFailed ? "未发布 · 发布失败" : (publishOk ? (publishInfo.status === "publishing" ? "发布中" : "已发布") : "");
          const startLabel = startFailed ? "启动失败" : (startOk ? "已启动" : "");
          toast("频道已创建"
            + (startLabel !== "" ? " · " + startLabel : "")
            + (publishLabel !== "" ? " · " + publishLabel : ""),
            (publishFailed || startFailed) ? "error" : "ok");
          return;
        }
        const errors = errorText(data);
        const msg = ((data && data.message) || "创建失败") + (errors ? " — " + errors : "");
        const storageFail = data && typeof data.code === "string" && data.code.indexOf("storage.tmpfs.") === 0;
        feedback(box, "bad", msg, storageFail ? '<button class="btn btn-sm" type="button" data-action="quick-use-disk">改用磁盘</button>' : "");
      } catch (e) {
        feedback(box, "bad", "请求失败：" + e.message);
      } finally {
        if (button) button.disabled = false;
      }
    });
    const expand = quickForm.querySelector('[data-action="quick-expand-advanced"]');
    if (expand) {
      expand.addEventListener("click", () => {
        const params = new URLSearchParams();
        params.set("advanced", "1");
        const fieldMap = { name: "new-channel-name", channel_id: "new-channel-id", url: "new-channel-url", profile: "new-channel-profile", description: "new-channel-desc" };
        Object.keys(fieldMap).forEach((key) => {
          const el = document.getElementById(fieldMap[key]);
          if (el && String(el.value || "").trim() !== "") params.set(key, String(el.value).trim());
        });
        window.location.href = appBase + "/channels/new?" + params.toString();
      });
    }
  }
  document.addEventListener("click", async (event) => {
    const quickDisk = event.target.closest('[data-action="quick-use-disk"]');
    if (quickDisk) {
      if (quickForm) {
        quickForm.dataset.storageMode = "disk";
        quickForm.requestSubmit();
      }
      return;
    }
    if (event.target.closest('[data-action="outputs-use-disk"]')) {
      switchOutputsToDisk();
      return;
    }
    const tmpfsRefresh = event.target.closest('[data-action="tmpfs-refresh"]');
    if (tmpfsRefresh) {
      window.location.reload();
      return;
    }
    const tmpfsPrepare = event.target.closest('[data-action="tmpfs-prepare"]');
    if (tmpfsPrepare) {
      const hint = document.getElementById("tmpfs-hint");
      tmpfsPrepare.disabled = true;
      try {
        const { response, data } = await api(appBase + "/api/v1/system/tmpfs/prepare", { method: "POST", body: JSON.stringify({}) });
        if (hint) hint.textContent = (data && data.message) || (response.ok ? "服务目录已初始化" : "初始化失败");
        if (response.ok) {
          toast("服务目录已初始化", "ok");
          setTimeout(() => window.location.reload(), 600);
        } else {
          toast((data && data.message) || "初始化失败", "error");
        }
      } catch (e) {
        if (hint) hint.textContent = "请求失败：" + e.message;
      } finally {
        tmpfsPrepare.disabled = false;
      }
      return;
    }
    const tmpfsCleanup = event.target.closest('[data-action="tmpfs-cleanup"]');
    if (tmpfsCleanup) {
      const hint = document.getElementById("tmpfs-hint");
      if (!window.confirm("将删除服务目录下无对应频道的残留目录，不影响运行中的频道。确认清理？")) return;
      tmpfsCleanup.disabled = true;
      try {
        const { response, data } = await api(appBase + "/api/v1/system/tmpfs/cleanup", { method: "POST", body: JSON.stringify({}) });
        if (response.ok && data && data.ok) {
          const d = data.data || {};
          if (hint) hint.textContent = "已清理 " + Number(d.dirs || 0) + " 个目录，释放 " + Number(d.bytes || 0) + " 字节";
          toast("未引用目录已清理", "ok");
          setTimeout(() => window.location.reload(), 600);
        } else {
          if (hint) hint.textContent = (data && data.message) || "清理失败";
        }
      } catch (e) {
        if (hint) hint.textContent = "请求失败：" + e.message;
      } finally {
        tmpfsCleanup.disabled = false;
      }
      return;
    }
    const btn = event.target.closest('[data-action="quick-start"]');
    if (!btn) return;
    btn.disabled = true;
    const name = btn.getAttribute("data-channel") || "";
    try {
      const { response, data } = await api(channelUrl(name) + "/actions/start", { method: "POST" });
      if (response.ok && data && data.ok) {
        toast("已提交启动", "ok");
        setTimeout(() => { window.location.href = appBase + "/channels/" + encodeURIComponent(name); }, 600);
        return;
      }
      toast((data && data.message) || "启动失败", "error");
    } catch (e) {
      toast("请求失败：" + e.message, "error");
    }
    btn.disabled = false;
  });

  // T4-85：频道「配置」tab 顶部快速修改（基础字段；不重置高级配置）。
  const basicForm = document.getElementById("basic-edit-form");
  if (basicForm) {
    basicForm.addEventListener("submit", async (event) => {
      event.preventDefault();
      const box = document.getElementById("basic-feedback");
      const btn = basicForm.querySelector('[data-action="basic-save"]');
      const name = basicForm.getAttribute("data-channel") || "";
      const digest = basicForm.getAttribute("data-digest") || "";
      const urlEl = document.getElementById("basic-input-url");
      const profileEl = document.getElementById("basic-profile");
      const descEl = document.getElementById("basic-desc");
      const body = { if_digest: digest, description: descEl ? descEl.value.trim() : "" };
      if (urlEl && urlEl.value.trim() !== "") body.inputUrl = urlEl.value.trim();
      if (profileEl && profileEl.value) body.profile = profileEl.value;
      if (btn) btn.disabled = true;
      try {
        const { response, data } = await api(channelUrl(name) + "/basic", { method: "PATCH", body: JSON.stringify(body) });
        if (response.ok && data && data.ok) {
          const newDigest = String((data.data || {}).digest || "");
          if (newDigest) {
            basicForm.setAttribute("data-digest", newDigest);
            const rawForm = document.getElementById("config-form");
            if (rawForm) rawForm.setAttribute("data-digest", newDigest);
          }
          feedback(box, "ok", "基础字段已保存");
          toast("已保存", "ok");
        } else {
          const errors = errorText(data);
          feedback(box, "bad", ((data && data.message) || "保存失败") + (errors ? " — " + errors : ""));
        }
      } catch (e) {
        feedback(box, "bad", "请求失败：" + e.message);
      } finally {
        if (btn) btn.disabled = false;
      }
    });
  }

  // T4-90：详情「服务基本视图」5 秒刷新（页面隐藏暂停）与更新历史按需加载/筛选。
  const svcBox = document.getElementById("svc-basic");
  if (svcBox) {
    const svcChannel = svcBox.getAttribute("data-channel") || "";
    const svcFmtBytes = (n) => {
      n = Number(n || 0);
      if (n < 1024) return n + " B";
      if (n < 1048576) return (n / 1024).toFixed(1) + " KiB";
      if (n < 1073741824) return (n / 1048576).toFixed(1) + " MiB";
      return (n / 1073741824).toFixed(1) + " GiB";
    };
    const svcFmtSec = (n) => {
      const v = Number(n || 0);
      const t = v.toFixed(2).replace(/\.?0+$/, "");
      return t === "" ? "0" : t;
    };
    const svcFmtAge = (ms) => {
      ms = Number(ms || 0);
      if (ms < 1000) return (Math.round(ms / 100) / 10) + " 秒";
      const s = Math.round(ms / 1000);
      if (s < 60) return s + " 秒";
      if (s < 3600) return Math.round(s / 60) + " 分钟";
      if (s < 86400) return Math.round(s / 3600) + " 小时";
      return Math.round(s / 86400) + " 天";
    };
    const svcStateLabel = (s) => ({ normal: "正常", slow: "偏慢", bad: "异常", stalled: "停更", stopped: "已停止", paused: "已暂停", idle: "按需待机", unknown: "未知" }[s] || s || "未知");
    const svcStatePill = (s) => {
      const cls = s === "normal" ? "ok" : (s === "slow" ? "warn" : ((s === "bad" || s === "stalled") ? "bad" : "idle"));
      return '<span class="pill ' + cls + '">' + escapeHtml(svcStateLabel(s)) + "</span>";
    };
    const svcKindLabel = (k) => ({ sample: "采样", segment: "切片更新", playlist: "播放列表更新", anomaly: "异常", restart: "重启", cleanup: "清理", pause: "暂停", resume: "恢复", "source.switch": "源切换" }[k] || k || "—");
    const svcSetText = (id, text) => { const el = document.getElementById(id); if (el) el.textContent = text; };
    const svcEventsUrl = appBase + "/channels/" + encodeURIComponent(svcChannel) + "?tab=events";
    const svcRenderHistory = (items) => {
      if (!Array.isArray(items) || items.length === 0) return '<div class="empty">暂无更新记录</div>';
      const now = Date.now() / 1000;
      let rows = "";
      items.forEach((it) => {
        const kind = String(it.kind || "sample");
        const status = String(it.status || "unknown");
        const at = Number(it.at || 0);
        const bad = kind === "anomaly" || status === "bad" || status === "stalled";
        const ageSec = at > 0 ? Math.max(0, now - at) : 0;
        let noteCell = escapeHtml(it.note || "—");
        if (kind === "anomaly") {
          noteCell += ' <a class="btn btn-sm" href="' + svcEventsUrl + '">查看事件</a>';
        }
        rows += "<tr" + (bad ? ' class="row-bad"' : "") + ">"
          + '<td class="mono">' + escapeHtml(at > 0 ? new Date(at * 1000).toLocaleString("zh-CN", { hour12: false }) : "—") + "</td>"
          + "<td>" + escapeHtml(svcKindLabel(kind)) + "</td>"
          + "<td>" + (it.latest_seq != null ? "#" + Number(it.latest_seq) : "—") + "</td>"
          + "<td>" + (it.actual_segment_duration != null ? escapeHtml(svcFmtSec(it.actual_segment_duration)) + " 秒" : "—") + "</td>"
          + "<td>" + (at > 0 ? escapeHtml(svcFmtAge(ageSec * 1000)) + "前" : "—") + "</td>"
          + "<td>" + (it.cache_bytes != null ? escapeHtml(svcFmtBytes(it.cache_bytes)) : "—") + "</td>"
          + "<td>" + svcStatePill(status) + "</td>"
          + "<td>" + noteCell + "</td></tr>";
      });
      return '<div class="table-wrap"><table><thead><tr><th>时间</th><th>类型</th><th>最新切片</th><th>切片时长</th><th>距今</th><th>缓存</th><th>状态</th><th>备注</th></tr></thead><tbody>' + rows + "</tbody></table></div>";
    };
    const svcRowsHtml = (items) => {
      if (!Array.isArray(items) || items.length === 0) return "";
      const now = Date.now() / 1000;
      let rows = "";
      items.forEach((it) => {
        const kind = String(it.kind || "sample");
        const status = String(it.status || "unknown");
        const at = Number(it.at || 0);
        const bad = kind === "anomaly" || status === "bad" || status === "stalled";
        const ageSec = at > 0 ? Math.max(0, now - at) : 0;
        let noteCell = escapeHtml(it.note || "—");
        if (kind === "anomaly") {
          noteCell += ' <a class="btn btn-sm" href="' + svcEventsUrl + '">查看事件</a>';
        }
        rows += "<tr" + (bad ? ' class="row-bad"' : "") + ">"
          + '<td class="mono">' + escapeHtml(at > 0 ? new Date(at * 1000).toLocaleString("zh-CN", { hour12: false }) : "—") + "</td>"
          + "<td>" + escapeHtml(svcKindLabel(kind)) + "</td>"
          + "<td>" + (it.latest_seq != null ? "#" + Number(it.latest_seq) : "—") + "</td>"
          + "<td>" + (it.actual_segment_duration != null ? escapeHtml(svcFmtSec(it.actual_segment_duration)) + " 秒" : "—") + "</td>"
          + "<td>" + (at > 0 ? escapeHtml(svcFmtAge(ageSec * 1000)) + "前" : "—") + "</td>"
          + "<td>" + (it.cache_bytes != null ? escapeHtml(svcFmtBytes(it.cache_bytes)) : "—") + "</td>"
          + "<td>" + svcStatePill(status) + "</td>"
          + "<td>" + noteCell + "</td></tr>";
      });
      return rows;
    };
    let svcHistoryLimit = 10;
    let svcHistoryOffset = 0;
    let svcHistoryTotal = 0;
    const svcHistoryNextBtn = document.querySelector('[data-action="svc-history-next"]');
    const svcLoadHistory = async (limit, offset, append) => {
      const kindEl = document.getElementById("svc-history-kind");
      const kind = kindEl ? kindEl.value : "";
      const listBox = document.getElementById("svc-history-list");
      const hint = document.getElementById("svc-history-hint");
      const off = Math.max(0, Number(offset || 0));
      try {
        const qs = "?limit=" + encodeURIComponent(String(limit)) + (off > 0 ? "&offset=" + encodeURIComponent(String(off)) : "") + (kind ? "&kind=" + encodeURIComponent(kind) : "");
        const { response, data } = await api(channelUrl(svcChannel) + "/update-history" + qs);
        if (!(response.ok && data && data.ok)) {
          if (hint) hint.textContent = (data && data.message) || "加载失败";
          return;
        }
        const d = data.data || {};
        const items = Array.isArray(d.items) ? d.items : [];
        svcHistoryTotal = Number(d.total || 0);
        if (append && off > 0) {
          svcHistoryOffset = off + items.length;
          const tbody = listBox ? listBox.querySelector("tbody") : null;
          if (tbody && items.length > 0) {
            tbody.insertAdjacentHTML("beforeend", svcRowsHtml(items));
          } else if (listBox && items.length > 0) {
            listBox.innerHTML = svcRenderHistory(items);
          }
        } else {
          svcHistoryOffset = items.length;
          if (listBox) listBox.innerHTML = svcRenderHistory(items);
        }
        if (hint) hint.textContent = items.length === 0 && off === 0
          ? "暂无更新记录"
          : "已加载 " + svcHistoryOffset + " / " + svcHistoryTotal + " 条（保留 24 小时 / 最多 500 条）";
        if (svcHistoryNextBtn) {
          svcHistoryNextBtn.style.display = svcHistoryOffset > 0 && svcHistoryOffset < svcHistoryTotal ? "" : "none";
        }
      } catch (e) {
        if (hint) hint.textContent = "请求失败：" + e.message;
      }
    };
    const svcKindEl = document.getElementById("svc-history-kind");
    if (svcKindEl) svcKindEl.addEventListener("change", () => svcLoadHistory(svcHistoryLimit, 0, false));
    document.addEventListener("click", (event) => {
      const more = event.target.closest('[data-action="svc-history-more"]');
      if (more) {
        svcHistoryLimit = 50;
        more.textContent = "近 50 条";
        svcLoadHistory(50, 0, false);
        return;
      }
      const nextPage = event.target.closest('[data-action="svc-history-next"]');
      if (nextPage) {
        svcLoadHistory(svcHistoryLimit, svcHistoryOffset, true);
        return;
      }
      const refreshHistory = event.target.closest('[data-action="svc-history-refresh"]');
      if (refreshHistory) {
        svcLoadHistory(svcHistoryLimit, 0, false);
      }
    });
    const svcRefresh = async () => {
      try {
        const { response, data } = await api(channelUrl(svcChannel) + "/service-summary");
        if (!(response.ok && data && data.ok)) return;
        const d = data.data || {};
        const slices = d.slices || null;
        const cache = d.cache || null;
        const update = d.update || null;
        const nowMs = Date.now();
        if (slices && slices.available) {
          svcSetText("svc-slices-entries", String(slices.entries != null ? slices.entries : "—"));
          svcSetText("svc-slices-duration", (slices.target_duration != null ? svcFmtSec(slices.target_duration) + " 秒" : "—") + " / " + (slices.actual_duration != null ? svcFmtSec(slices.actual_duration) + " 秒" : "—"));
          svcSetText("svc-slices-latest", (slices.latest_seq != null ? "#" + slices.latest_seq : "—") + " · " + (slices.latest_at ? svcFmtAge(nowMs - slices.latest_at * 1000) + "前" : "—"));
          svcSetText("svc-slices-window", slices.window_seconds != null ? svcFmtSec(slices.window_seconds) + " 秒" : "—");
          svcSetText("svc-slices-playlist", slices.playlist_updated_at ? svcFmtAge(nowMs - slices.playlist_updated_at * 1000) + "前" : "—");
        }
        if (cache) {
          let ctext = svcFmtBytes(cache.bytes || 0);
          if (cache.quota != null) ctext += " / " + svcFmtBytes(cache.quota) + (cache.ratio != null ? " · " + (Number(cache.ratio) * 100).toFixed(1) + "%" : "");
          svcSetText("svc-cache-bytes", ctext);
          if (cache.kind === "memory") {
            svcSetText("svc-cache-memory", (cache.mount || "—") + " · 总量 " + svcFmtBytes(cache.total || 0) + " · 可用 " + svcFmtBytes(cache.free || 0) + " · 本频道 " + svcFmtBytes(cache.bytes || 0));
            const prot = document.getElementById("svc-cache-protection");
            if (prot) {
              const map = { ok: ["正常", "ok"], warn: ["预警（≥80%）", "warn"], high: ["清理（≥90%）", "warn"], emergency: ["暂停（≥95%）", "bad"], unknown: ["未知", "idle"] };
              let pair = map[cache.protection] || [cache.protection || "未知", "idle"];
              if (cache.paused) pair = ["已暂停（等待自动恢复）", "bad"];
              prot.innerHTML = '<span class="pill ' + pair[1] + '">' + escapeHtml(pair[0]) + "</span>";
            }
          }
        }
        if (update) {
          const st = document.getElementById("svc-update-state");
          if (st) st.innerHTML = svcStatePill(update.state || "unknown");
          let ageText = "—";
          if (["stopped", "paused", "idle"].includes(update.state)) ageText = svcStateLabel(update.state);
          else if (update.age_ms != null) ageText = svcFmtAge(update.age_ms) + "前";
          svcSetText("svc-update-age", ageText);
          svcSetText("svc-update-interval", update.expected_interval_ms != null ? svcFmtSec(Number(update.expected_interval_ms) / 1000) + " 秒" : "—");
        }
      } catch (e) { /* 轮询失败保留上次显示 */ }
    };
    setInterval(() => { if (!document.hidden) svcRefresh(); }, 5000);
    document.addEventListener("visibilitychange", () => { if (!document.hidden) svcRefresh(); });
  }

  // T4-78：运行输出（完整输出分块查看、输出记录设置、最大程度记录）。
  const runOutputSettings = document.getElementById("run-output-settings");
  const runOutputChannel = runOutputSettings ? (runOutputSettings.getAttribute("data-channel") || "") : "";
  const runOutputLog = document.getElementById("run-output-log");
  const runOutputLogBox = document.getElementById("run-output-log-content");
  const runOutputLogHint = document.getElementById("run-output-log-hint");
  const runLogChannel = runOutputLog ? (runOutputLog.getAttribute("data-channel") || runOutputChannel) : runOutputChannel;
  const runLogId = runOutputLog ? (runOutputLog.getAttribute("data-run-id") || "") : "";
  let runLogOffset = 0;
  let runLogTotal = runOutputLog ? Number(runOutputLog.getAttribute("data-total-bytes") || 0) : 0;
  let runLogMode = "head";
  let runLogEof = false;
  let runLogLoading = false;
  const runLogSetHint = (text) => { if (runOutputLogHint) runOutputLogHint.textContent = text; };
  const runLogFetch = async (offset, mode) => {
    if (!runOutputLog || !runOutputLogBox || !runLogId || runLogLoading) return;
    runLogLoading = true;
    try {
      const { response, data } = await api(channelUrl(runLogChannel) + "/runs/" + encodeURIComponent(runLogId)
        + "/log?offset=" + Math.max(0, Number(offset) || 0) + "&limit=65536");
      const d = data && data.data ? data.data : {};
      if (!(response.ok && data && data.ok)) {
        runLogSetHint((data && data.message) || "加载完整输出失败");
        return;
      }
      if (!d.available) {
        runOutputLogBox.textContent = "";
        runLogSetHint(d.message || "日志文件不可用（已按保留策略清理或尚未生成）");
        return;
      }
      const text = String(d.content || "");
      if (mode === "head" || mode === "tail") {
        runOutputLogBox.textContent = text;
      } else if (text !== "") {
        runOutputLogBox.textContent += text;
      }
      runLogMode = mode;
      runLogOffset = Number(d.next_offset || 0);
      runLogTotal = Number(d.total_bytes || 0);
      runLogEof = d.eof === true;
      const totalLines = d.total_lines != null ? " · 共 " + Number(d.total_lines) + " 行" : "";
      const lacking = runOutputLog.getAttribute("data-log-full") === "0" ? " · 本次未开启完整记录（不保证完整）" : "";
      if (text === "" && runLogTotal === 0) {
        runLogSetHint("暂无输出" + lacking);
      } else {
        runLogSetHint((mode === "tail" ? "已跳到尾部附近 · " : "") + "已显示至第 " + runLogOffset
          + " / " + runLogTotal + " 字节" + totalLines + lacking);
      }
    } catch (e) {
      runLogSetHint("请求失败：" + e.message);
    } finally {
      runLogLoading = false;
    }
  };
  if (runOutputLog && runOutputLogBox && runLogId) {
    runLogFetch(0, "head");
  }
  async function saveRunOutputSettings(levelOverride, fullOverride) {
    const box = document.getElementById("run-output-settings-hint");
    const channel = runOutputChannel;
    if (!channel) return;
    const levelEl = document.getElementById("run-output-level");
    const fullEl = document.getElementById("run-output-full");
    const level = levelOverride != null ? String(levelOverride) : (levelEl ? String(levelEl.value || "inherit") : "inherit");
    const full = fullOverride != null ? String(fullOverride) : (fullEl ? String(fullEl.value || "inherit") : "inherit");
    if (levelOverride != null && levelEl) levelEl.value = level;
    if (fullOverride != null && fullEl) fullEl.value = full;
    const buttons = document.querySelectorAll('[data-action="run-output-save"],[data-action="run-output-max"]');
    buttons.forEach((b) => { b.disabled = true; });
    try {
      const cfgRes = await api(channelUrl(channel) + "/config");
      const cfg = cfgRes.data && cfgRes.data.ok && cfgRes.data.data && cfgRes.data.data.config ? cfgRes.data.data.config : null;
      if (!cfg) {
        feedback(box, "bad", (cfgRes.data && cfgRes.data.message) || "无法读取当前配置");
        return;
      }
      const lines = String(cfg.raw || "").split(/\r?\n/).filter((line) => !/^\s*#log\.(ffmpegLevel|fullOutput)(\s|$)/.test(line));
      while (lines.length && lines[lines.length - 1] === "") lines.pop();
      if (level && level !== "inherit") lines.push("#log.ffmpegLevel " + level);
      if (full && full !== "inherit") lines.push("#log.fullOutput " + full);
      const raw = lines.join("\n") + "\n";
      const { response, data } = await api(channelUrl(channel) + "/config", {
        method: "PUT",
        body: JSON.stringify({ raw: raw, if_digest: String(cfg.digest || "") }),
      });
      if (response.ok && data && data.ok) {
        feedback(box, "ok", "记录设置已保存，频道正在滚动重启，下次运行生效");
        toast("记录设置已保存，下次运行生效", "ok");
        setTimeout(() => window.location.reload(), 1000);
        return;
      }
      if (response.status === 409) {
        feedback(box, "warn", "配置已被修改，请刷新页面后重试");
        return;
      }
      const errors = errorText(data);
      const message = ((data && data.message) || "保存失败") + (errors ? " — " + errors : "");
      feedback(box, "bad", message);
      toast((data && data.message) || "保存失败", "error");
    } catch (e) {
      feedback(box, "bad", "请求失败：" + e.message);
    } finally {
      buttons.forEach((b) => { b.disabled = false; });
    }
  }
  document.addEventListener("click", (event) => {
    const target = event.target.closest("[data-action]");
    if (!target) return;
    const action = target.getAttribute("data-action");
    if (action === "run-output-save") {
      saveRunOutputSettings(null, null);
      return;
    }
    if (action === "run-output-max") {
      if (!window.confirm("将本频道设为：保存完整输出=开、日志级别=跟踪（最高程度）。\n保存后频道会滚动重启，下次运行生效；跟踪级别日志量很大，可能迅速占用磁盘（仍按保留天数与每频道上限清理）。\n确认继续？")) {
        return;
      }
      saveRunOutputSettings("trace", "true");
      return;
    }
    if (!runOutputLog) return;
    if (action === "run-output-log-head") {
      runLogOffset = 0;
      runLogFetch(0, "head");
      return;
    }
    if (action === "run-output-log-more") {
      if (runLogEof) {
        runLogSetHint("已到文件末尾");
        return;
      }
      runLogFetch(runLogOffset, "more");
      return;
    }
    if (action === "run-output-log-tail") {
      runLogFetch(Math.max(0, runLogTotal - 65536), "tail");
      return;
    }
    if (action === "run-output-log-refresh") {
      if (runLogMode === "tail") {
        runLogFetch(Math.max(0, runLogTotal - 65536), "tail");
      } else {
        runLogFetch(runLogOffset, "more");
      }
    }
  });

  // 2026-12-31（1.0.5）：预览图手动清理（按 preview.retention 删除过期预览图；管理员会话 + CSRF）。
  // 只移除接口返回的已删除缩略图，不重载页面、不打断 HLS 播放器。
  function previewCleanupFmtBytes(value) {
    let n = Number(value || 0);
    if (n < 1024) return n + " B";
    if (n < 1048576) return (n / 1024).toFixed(1) + " KiB";
    if (n < 1073741824) return (n / 1048576).toFixed(1) + " MiB";
    return (n / 1073741824).toFixed(1) + " GiB";
  }
  document.addEventListener("click", async (event) => {
    const btn = event.target.closest('[data-action="preview-cleanup"]');
    if (!btn || btn.disabled) return;
    const channel = String(btn.dataset.channel || "");
    if (!channel) return;
    if (!window.confirm("按频道预览图保留期清理已过期的预览图？正在生成的预览图不会被删除。")) return;
    btn.disabled = true;
    try {
      const { response, data } = await api("/api/v1/channels/" + encodeURIComponent(channel) + "/previews/cleanup", { method: "POST", body: "{}" });
      if (!(response.ok && data && data.ok)) {
        toast((data && data.message) || "清理预览图失败", "error");
        return;
      }
      const result = data.data || {};
      if (result.reason === "retention_off") {
        toast(result.message || "预览图保留期为 off/0，未清理任何图片", "warn");
        return;
      }
      if (result.reason === "no_dir") {
        toast(result.message || "当前频道没有预览图目录", "warn");
        return;
      }
      const deleted = Array.isArray(result.deleted_files) ? result.deleted_files.map(String) : [];
      toast("已清理 " + Number(result.deleted || 0) + " 张过期预览图（" + previewCleanupFmtBytes(result.bytes) + "）", "ok");
      deleted.forEach((name) => {
        document.querySelectorAll("[data-preview-file]").forEach((el) => {
          if (String(el.getAttribute("data-preview-file") || "") === name) el.remove();
        });
      });
      // 清理后若相册已空，按频道状态重绘空态（未开启 / 无 HLS / 暂无图片），与服务端首屏口径一致。
      document.querySelectorAll("[data-preview-gallery-wrap]").forEach((wrap) => {
        if (wrap.querySelector("[data-preview-file]")) return;
        const enabled = wrap.getAttribute("data-preview-enabled") === "1";
        const hasHls = wrap.getAttribute("data-preview-has-hls") === "1";
        const editUrl = wrap.getAttribute("data-preview-edit-url") || "";
        let emptyHtml = "";
        if (!enabled) {
          emptyHtml = '<div class="empty preview-empty" data-preview-empty><div>未开启预览图生成</div>'
            + (editUrl ? '<div class="hint"><a href="' + editUrl + '">高级配置 → 预览图</a></div>' : "")
            + "</div>";
        } else if (!hasHls) {
          emptyHtml = '<div class="empty preview-empty" data-preview-empty>该频道没有 HLS 输出，无法生成预览图</div>';
        } else {
          emptyHtml = '<div class="empty preview-empty" data-preview-empty>暂无预览图，生成后会显示</div>';
        }
        wrap.innerHTML = emptyHtml;
      });
    } catch (e) {
      toast("请求失败：" + e.message, "error");
    } finally {
      btn.disabled = false;
    }
  });

  // 监控页 10 秒自动刷新；页面隐藏时不刷新。总览/频道页保留手动刷新，避免打断筛选与输入。
  const page = document.body.dataset.page || "";
  if (page === "monitor") {
    setInterval(() => {
      if (document.hidden) return;
      window.location.reload();
    }, 10000);
  }
})();

/* 2026-12-28：总览页主机资源（Netdata 风格自绘 SVG 曲线；无外部依赖）。
   轮询 /admin/api/v1/system/host-series?range=...；页面隐藏时暂停。 */
(() => {
  "use strict";
  const root = document.getElementById("host-monitor");
  if (!root) return;
  const chartsEl = document.getElementById("host-charts");
  const emptyEl = document.getElementById("host-empty");
  const liveEl = document.getElementById("host-live");
  const tooltip = document.getElementById("host-tooltip");
  const baseMeta = document.querySelector('meta[name="app-base"]');
  const appBase = baseMeta ? baseMeta.content : "";
  const endpoint = appBase + (root.dataset.endpoint || "/api/v1/system/host-series");
  const initEl = document.getElementById("host-series-init");
  const rangeButtons = Array.from(root.querySelectorAll("[data-host-range]"));
  let currentRange = root.dataset.range || "30m";
  let currentData = null;
  let pollTimer = null;
  let resizeTimer = null;
  const POLL_MS = 3000;

  const METRICS = {
    cpu: { unit: "%", fixedMax: 100, status: (v) => v >= 80 ? "high" : "",
      series: [{ key: "cpu", label: "CPU", color: "#38bdf8" }] },
    memory: { unit: "%", fixedMax: 100, status: (v) => v >= 80 ? "high" : "",
      series: [{ key: "memory", label: "内存", color: "#a78bfa" }] },
    network: { unit: "B/s", fixedMax: null, status: (v) => v >= 80 ? "high" : "",
      series: [{ key: "net_rx", label: "接收", color: "#34d399" }, { key: "net_tx", label: "发送", color: "#fbbf24" }] },
    gpu: { unit: "%", fixedMax: 100, status: (v) => v >= 80 ? "high" : "",
      series: [{ key: "gpu", label: "GPU", color: "#fbbf24" }, { key: "gpu_mem", label: "显存", color: "#fb923c" }] },
  };

  function num(value) {
    if (value === null || value === undefined || value === "") return null;
    const n = Number(value);
    return Number.isFinite(n) ? n : null;
  }
  function fmtNumber(value, digits) {
    const n = num(value);
    return n === null ? "—" : n.toFixed(digits === undefined ? 1 : digits);
  }
  function fmtPct(value) {
    const n = num(value);
    return n === null ? "—" : n.toFixed(1) + "%";
  }
  function fmtRate(value) {
    const n = num(value);
    if (n === null) return "—";
    if (n < 1024) return n.toFixed(0) + " B/s";
    if (n < 1048576) return (n / 1024).toFixed(1) + " KiB/s";
    if (n < 1073741824) return (n / 1048576).toFixed(1) + " MiB/s";
    return (n / 1073741824).toFixed(2) + " GiB/s";
  }
  function fmtBytes(value) {
    const n = num(value);
    if (n === null) return "—";
    if (n < 1048576) return (n / 1024).toFixed(0) + " KiB";
    if (n < 1073741824) return (n / 1048576).toFixed(1) + " MiB";
    return (n / 1073741824).toFixed(2) + " GiB";
  }
  function fmtClock(t) {
    const n = num(t);
    if (n === null) return "—";
    const d = new Date(n * 1000);
    const hh = String(d.getHours()).padStart(2, "0");
    const mm = String(d.getMinutes()).padStart(2, "0");
    const ss = String(d.getSeconds()).padStart(2, "0");
    return hh + ":" + mm + ":" + ss;
  }
  function fmtAxis(t, span) {
    const n = num(t);
    if (n === null) return "";
    const d = new Date(n * 1000);
    const hh = String(d.getHours()).padStart(2, "0");
    const mm = String(d.getMinutes()).padStart(2, "0");
    if (span > 900) return hh + ":" + mm;
    return hh + ":" + mm + ":" + String(d.getSeconds()).padStart(2, "0");
  }
  function fmtTimeRange(t) {
    const n = num(t);
    if (n === null) return "—";
    const d = new Date(n * 1000);
    return d.toLocaleDateString([], { month: "2-digit", day: "2-digit" }) + " " + fmtClock(n);
  }
  function niceMax(maxValue) {
    if (!Number.isFinite(maxValue) || maxValue <= 0) return 1;
    const exp = Math.floor(Math.log10(maxValue));
    const base = Math.pow(10, exp);
    const frac = maxValue / base;
    const nice = frac <= 1 ? 1 : (frac <= 2 ? 2 : (frac <= 5 ? 5 : 10));
    return nice * base;
  }
  function buildSegments(points, bucket) {
    const out = [];
    let seg = [];
    let prev = null;
    const limit = Math.max(2, bucket || 2) * 3.5;
    for (const p of points) {
      if (!p || !Number.isFinite(p[0]) || !Number.isFinite(p[1])) continue;
      if (prev !== null && p[0] - prev > limit) {
        if (seg.length) out.push(seg);
        seg = [];
      }
      seg.push(p);
      prev = p[0];
    }
    if (seg.length) out.push(seg);
    return out;
  }
  function deriveGpuMem(data) {
    if (!data || !data.series) return;
    const used = data.series.gpu_mem_used || [];
    const total = data.series.gpu_mem_total || [];
    const totalByTime = new Map();
    for (const p of total) {
      if (p && Number.isFinite(p[0]) && Number.isFinite(p[1]) && p[1] > 0) totalByTime.set(p[0], p[1]);
    }
    const derived = [];
    for (const p of used) {
      if (!p || !Number.isFinite(p[0]) || !Number.isFinite(p[1])) continue;
      const totalValue = totalByTime.get(p[0]);
      if (totalValue) derived.push([p[0], p[1] / totalValue * 100]);
    }
    data.series.gpu_mem = derived;
  }
  function metricSeries(card, data) {
    const key = card.dataset.hostMetric;
    const def = METRICS[key];
    if (!def) return [];
    return def.series.map((s) => ({
      key: s.key, label: s.label, color: s.color,
      points: ((data.series && data.series[s.key]) || []).filter((p) => Array.isArray(p) && p.length >= 2),
    }));
  }
  function statusText(cls) {
    return cls === "high" ? "高负载" : (cls === "warn" ? "较高负载" : "正常");
  }
  function updateLive(data) {
    if (!liveEl) return;
    const sampling = data.sampling || {};
    const sampleAt = data.sample_at;
    liveEl.classList.remove("stale", "offline");
    if (sampling.active) {
      liveEl.innerHTML = '<span class="host-live-dot"></span>实时 · 最近采样 ' + fmtClock(sampleAt);
    } else if (sampleAt) {
      liveEl.classList.add("stale");
      liveEl.innerHTML = '<span class="host-live-dot"></span>采样停止 · 最近采样 ' + fmtClock(sampleAt);
    } else {
      liveEl.classList.add("offline");
      liveEl.innerHTML = '<span class="host-live-dot"></span>采样未开始';
    }
  }
  function renderCard(card, data) {
    const key = card.dataset.hostMetric;
    const def = METRICS[key];
    if (!def) return;
    const latest = data.latest || null;
    const available = (data.available || {})[key] === true;
    const reason = (data.reasons || {})[key] || "";
    const emptyNode = card.querySelector("[data-host-empty]");
    const svg = card.querySelector("svg.host-svg");
    const currentEl = card.querySelector("[data-host-current]");
    const unitEl = card.querySelector("[data-host-current-unit]");
    const metaEl = card.querySelector("[data-host-meta]");
    const noteEl = card.querySelector("[data-host-note]");
    card.classList.remove("host-warn", "host-high");
    if (emptyNode) emptyNode.hidden = true;
    if (!available || !latest) {
      if (svg) svg.innerHTML = "";
      if (currentEl) currentEl.textContent = "—";
      if (unitEl) unitEl.textContent = def.unit;
      if (metaEl) metaEl.textContent = "峰值 — · 均值 —";
      if (noteEl) noteEl.textContent = reason || "暂不可用";
      if (emptyNode) {
        emptyNode.hidden = false;
        emptyNode.textContent = reason || (key === "gpu" ? "未检测到 GPU" : "暂不可用");
      }
      return;
    }
    const seriesList = metricSeries(card, data);
    const primary = seriesList[0];
    const points = primary ? primary.points : [];
    const values = points.map((p) => Number(p[1])).filter((v) => Number.isFinite(v));
    const peak = values.length ? Math.max.apply(null, values) : null;
    const avg = values.length ? values.reduce((a, b) => a + b, 0) / values.length : null;
    let currentValue = null;
    let noteParts = [];
    if (key === "cpu") currentValue = latest.cpu_pct;
    else if (key === "memory") currentValue = latest.mem_pct;
    else if (key === "gpu") currentValue = latest.gpu_pct;
    else if (key === "network") currentValue = latest.net_rx_bps;

    if (key === "network") {
      if (currentEl) currentEl.textContent = "↓ " + fmtRate(latest.net_rx_bps);
      if (unitEl) unitEl.textContent = "↑ " + fmtRate(latest.net_tx_bps);
    } else if (key === "gpu") {
      if (currentEl) currentEl.textContent = fmtNumber(currentValue, 1);
      if (unitEl) unitEl.textContent = "%";
    } else {
      if (currentEl) currentEl.textContent = fmtNumber(currentValue, 1);
      if (unitEl) unitEl.textContent = "%";
    }
    if (key === "memory") {
      noteParts.push("已用 " + fmtBytes(latest.mem_used_bytes) + " / " + fmtBytes(latest.mem_total_bytes));
    } else if (key === "gpu") {
      if (latest.gpu_mem_used_mb !== null && latest.gpu_mem_total_mb !== null) {
        noteParts.push("显存 " + fmtNumber(latest.gpu_mem_used_mb, 0) + " / " + fmtNumber(latest.gpu_mem_total_mb, 0) + " MB");
      }
    } else if (key === "network") {
      if (available && data.available && data.available.net_link && latest.net_link_pct !== null) {
        noteParts.push("链路 " + fmtNumber(latest.net_link_pct, 1) + "%");
      } else {
        noteParts.push(((data.reasons || {}).net_link) || "链路速率不可用（仅显示速率）");
      }
    } else if (key === "cpu") {
      noteParts.push("采样 " + fmtClock(latest.at));
    }
    const statusMetric = key === "network"
      ? (data.available && data.available.net_link ? latest.net_link_pct : null)
      : currentValue;
    const status = def.status ? def.status(num(statusMetric) === null ? -1 : num(statusMetric)) : "";
    if (status) {
      card.classList.add(status === "high" ? "host-high" : "host-warn");
      noteParts.unshift(statusText(status));
    }
    if (metaEl) {
      const fmt = key === "network" ? fmtRate : (key === "gpu" ? fmtPct : fmtPct);
      metaEl.textContent = "峰值 " + fmt(peak) + " · 均值 " + fmt(avg);
    }
    if (noteEl) noteEl.textContent = noteParts.join(" · ");
    drawChart(card, data, seriesList, def.fixedMax, key);
  }
  function drawChart(card, data, seriesList, fixedMax, metricKey) {
    const svg = card.querySelector("svg.host-svg");
    const canvas = card.querySelector("[data-host-canvas]");
    if (!svg || !canvas) return;
    const W = Math.max(220, Math.floor(canvas.clientWidth || 320));
    const H = Math.max(84, Math.floor(canvas.clientHeight || 100));
    svg.setAttribute("viewBox", "0 0 " + W + " " + H);
    const padL = 44, padR = 10, padT = 10, padB = 20;
    const plotW = Math.max(10, W - padL - padR);
    const plotH = Math.max(10, H - padT - padB);
    const from = Number(data.from) || 0;
    const to = Number(data.to) || (from + 1);
    const span = Math.max(1, to - from);
    const bucket = Number(data.bucket_seconds) || Number(data.interval) || 2;
    const allValues = [];
    for (const s of seriesList) for (const p of s.points) {
      const v = Number(p[1]);
      if (Number.isFinite(v)) allValues.push(v);
    }
    const maxVal = fixedMax !== null && fixedMax !== undefined ? fixedMax : niceMax(allValues.length ? Math.max.apply(null, allValues) : 1);
    const xOf = (t) => padL + Math.max(0, Math.min(1, (t - from) / span)) * plotW;
    const yOf = (v) => padT + (1 - Math.max(0, Math.min(1, v / maxVal))) * plotH;
    const isRate = metricKey === "network";
    const axisFormat = (v) => isRate ? fmtRate(v) : (Math.round(v) + "%");
    let svgHtml = "";
    for (let i = 0; i <= 4; i++) {
      const y = padT + plotH * (i / 4);
      const value = maxVal * (1 - i / 4);
      svgHtml += '<line x1="' + padL + '" y1="' + y.toFixed(1) + '" x2="' + (padL + plotW) + '" y2="' + y.toFixed(1) + '" stroke="rgba(148,163,184,.16)" stroke-width="1"/>';
      svgHtml += '<text x="' + (padL - 6) + '" y="' + (y + 3).toFixed(1) + '" text-anchor="end" fill="#7f93ad" font-size="9">' + axisFormat(value) + '</text>';
    }
    for (let i = 0; i < 4; i++) {
      const t = from + span * (i / 3);
      const x = xOf(t);
      svgHtml += '<line x1="' + x.toFixed(1) + '" y1="' + padT + '" x2="' + x.toFixed(1) + '" y2="' + (padT + plotH) + '" stroke="rgba(148,163,184,.08)" stroke-width="1"/>';
      if (i % 2 === 0 || i === 3) {
        svgHtml += '<text x="' + x.toFixed(1) + '" y="' + (H - 5) + '" text-anchor="' + (i === 0 ? "start" : (i === 3 ? "end" : "middle")) + '" fill="#7f93ad" font-size="9">' + fmtAxis(t, span) + '</text>';
      }
    }
    let defs = "";
    let paths = "";
    seriesList.forEach((s, idx) => {
      const points = s.points.filter((p) => Number.isFinite(Number(p[0])) && Number.isFinite(Number(p[1])));
      if (!points.length) return;
      const gradId = "host-grad-" + metricKey + "-" + idx;
      defs += '<linearGradient id="' + gradId + '" x1="0" y1="0" x2="0" y2="1">'
        + '<stop offset="0%" stop-color="' + s.color + '" stop-opacity="0.38"/>'
        + '<stop offset="100%" stop-color="' + s.color + '" stop-opacity="0.02"/></linearGradient>';
      for (const segment of buildSegments(points.map((p) => [Number(p[0]), Number(p[1])]), bucket)) {
        if (segment.length === 1) {
          paths += '<circle cx="' + xOf(segment[0][0]).toFixed(1) + '" cy="' + yOf(segment[0][1]).toFixed(1) + '" r="2" fill="' + s.color + '"/>';
          continue;
        }
        let line = "";
        let area = "";
        segment.forEach((p, i) => {
          const x = xOf(p[0]).toFixed(1);
          const y = yOf(p[1]).toFixed(1);
          line += (i === 0 ? "M" : "L") + x + "," + y;
          area += (i === 0 ? "M" : "L") + x + "," + y;
        });
        area += "L" + xOf(segment[segment.length - 1][0]).toFixed(1) + "," + (padT + plotH).toFixed(1)
          + "L" + xOf(segment[0][0]).toFixed(1) + "," + (padT + plotH).toFixed(1) + "Z";
        paths += '<path d="' + area + '" fill="url(#' + gradId + ')" stroke="none"/>';
        paths += '<path d="' + line + '" fill="none" stroke="' + s.color + '" stroke-width="1.8" stroke-linejoin="round" stroke-linecap="round"/>';
      }
      const lastPoint = points[points.length - 1];
      const lx = Number(lastPoint[0]);
      const ly = Number(lastPoint[1]);
      if (Number.isFinite(lx) && Number.isFinite(ly)) {
        paths += '<circle cx="' + xOf(lx).toFixed(1) + '" cy="' + yOf(ly).toFixed(1) + '" r="2.6" fill="' + s.color + '" stroke="#0d1728" stroke-width="1.2"/>';
      }
    });
    svgHtml = '<defs>' + defs + '</defs>' + svgHtml + paths
      + '<line class="host-hover-line" x1="0" y1="' + padT + '" x2="0" y2="' + (padT + plotH) + '" stroke="rgba(226,232,240,.28)" stroke-width="1" style="display:none"/>'
      + '<g class="host-hover-dots"></g>'
      + '<rect class="host-hover-area" x="' + padL + '" y="' + padT + '" width="' + plotW + '" height="' + plotH + '" fill="transparent" style="cursor:crosshair"/>';
    svg.innerHTML = svgHtml;

    const hoverLine = svg.querySelector(".host-hover-line");
    const hoverDots = svg.querySelector(".host-hover-dots");
    const hoverArea = svg.querySelector(".host-hover-area");
    if (!hoverArea) return;
    hoverArea.addEventListener("mousemove", (event) => {
      const rect = svg.getBoundingClientRect();
      if (!rect.width) return;
      const sx = (event.clientX - rect.left) * (W / rect.width);
      const t = from + Math.max(0, Math.min(1, (sx - padL) / plotW)) * span;
      if (hoverLine) {
        const hx = padL + Math.max(0, Math.min(1, (t - from) / span)) * plotW;
        hoverLine.setAttribute("x1", hx.toFixed(1));
        hoverLine.setAttribute("x2", hx.toFixed(1));
        hoverLine.style.display = "";
      }
      const rows = [];
      let dots = "";
      for (const s of seriesList) {
        const pts = s.points.filter((p) => Number.isFinite(Number(p[0])) && Number.isFinite(Number(p[1])));
        if (!pts.length) continue;
        let nearest = pts[0];
        let best = Math.abs(Number(nearest[0]) - t);
        for (const p of pts) {
          const d = Math.abs(Number(p[0]) - t);
          if (d < best) { best = d; nearest = p; }
        }
        const px = xOf(Number(nearest[0]));
        const py = yOf(Number(nearest[1]));
        dots += '<circle cx="' + px.toFixed(1) + '" cy="' + py.toFixed(1) + '" r="3" fill="' + s.color + '" stroke="#0d1728" stroke-width="1.2"/>';
        rows.push({ label: s.label, color: s.color, value: s.key.includes("net_rx") || s.key.includes("net_tx") ? fmtRate(nearest[1]) : fmtPct(nearest[1]), time: Number(nearest[0]) });
      }
      if (hoverDots) hoverDots.innerHTML = dots;
      if (tooltip) {
        let html = '<div><b>' + fmtTimeRange(rows.length ? rows[0].time : t) + '</b></div>';
        for (const row of rows) {
          html += '<div class="host-tt-row"><span><span class="host-tt-dot" style="background:' + row.color + '"></span>' + row.label + '</span><span>' + row.value + '</span></div>';
        }
        tooltip.innerHTML = html;
        tooltip.hidden = false;
        const rootRect = root.getBoundingClientRect();
        let left = event.clientX - rootRect.left + 14;
        let top = event.clientY - rootRect.top + 14;
        const tipW = tooltip.offsetWidth || 160;
        const tipH = tooltip.offsetHeight || 70;
        if (left + tipW > rootRect.width - 8) left = Math.max(8, event.clientX - rootRect.left - tipW - 14);
        if (top + tipH > rootRect.height - 8) top = Math.max(8, event.clientY - rootRect.top - tipH - 14);
        tooltip.style.left = left + "px";
        tooltip.style.top = top + "px";
      }
    });
    hoverArea.addEventListener("mouseleave", () => {
      if (hoverLine) hoverLine.style.display = "none";
      if (hoverDots) hoverDots.innerHTML = "";
      if (tooltip) tooltip.hidden = true;
    });
  }
  function render(data) {
    if (!data || typeof data !== "object") return;
    currentData = data;
    deriveGpuMem(data);
    const hasSamples = Number(data.sample_count || 0) > 0 && !!data.latest;
    if (chartsEl) chartsEl.hidden = !hasSamples;
    if (emptyEl) {
      emptyEl.hidden = hasSamples;
      if (!hasSamples) {
        emptyEl.textContent = ((data.reasons || {}).cpu)
          || (data.latest
            ? ("所选时间范围内暂无采样数据（最近采样 " + fmtClock(data.sample_at) + "）")
            : "暂无采样数据（daemon 未运行或尚未开始采样）");
      }
    }
    updateLive(data);
    if (!hasSamples) return;
    Array.from(root.querySelectorAll(".host-chart-card")).forEach((card) => renderCard(card, data));
  }
  async function load(range, silent) {
    const url = endpoint + "?range=" + encodeURIComponent(range);
    try {
      const response = await fetch(url, { headers: { Accept: "application/json" }, credentials: "same-origin" });
      const payload = await response.json().catch(() => null);
      if (!response.ok || !payload || payload.ok !== true || !payload.data) {
        throw new Error((payload && payload.message) || "加载主机监控失败");
      }
      render(payload.data);
    } catch (error) {
      if (liveEl) {
        liveEl.classList.remove("stale");
        liveEl.classList.add("offline");
        liveEl.innerHTML = '<span class="host-live-dot"></span>采集不可用' + (currentData ? "（显示上次数据）" : "");
      }
      if (!currentData && emptyEl) {
        emptyEl.hidden = false;
        emptyEl.textContent = "主机监控加载失败：" + ((error && error.message) || "未知错误");
      }
    }
  }
  function stopPolling() {
    if (pollTimer) {
      clearInterval(pollTimer);
      pollTimer = null;
    }
  }
  function startPolling() {
    stopPolling();
    pollTimer = setInterval(() => {
      if (!document.hidden) load(currentRange, true);
    }, POLL_MS);
  }
  rangeButtons.forEach((button) => {
    button.addEventListener("click", () => {
      const range = button.dataset.hostRange || "30m";
      if (range === currentRange) return;
      currentRange = range;
      root.dataset.range = range;
      rangeButtons.forEach((b) => b.classList.toggle("active", b === button));
      load(range);
    });
  });
  document.addEventListener("visibilitychange", () => {
    if (document.hidden) {
      stopPolling();
    } else {
      load(currentRange, true);
      startPolling();
    }
  });
  window.addEventListener("resize", () => {
    if (resizeTimer) clearTimeout(resizeTimer);
    resizeTimer = setTimeout(() => {
      if (currentData) render(currentData);
    }, 150);
  });
  let initial = null;
  try {
    initial = initEl ? JSON.parse(initEl.textContent || "{}") : null;
  } catch (error) {
    initial = null;
  }
  if (initial && initial.range && typeof initial.series === "object") {
    currentRange = initial.range || currentRange;
    root.dataset.range = currentRange;
    rangeButtons.forEach((b) => b.classList.toggle("active", b.dataset.hostRange === currentRange));
    render(initial);
  } else {
    load(currentRange);
  }
  startPolling();
})();

/* ===== 2026-12-31（1.0.4）：频道 HLS 预览播放器 =====
 * 浏览器原生 HLS 优先；否则懒加载随包本地 hls.js（不引用外部 CDN）。
 * 不自动播放；加载失败/浏览器不支持给明确原因与重试；页面隐藏时暂停。 */
(() => {
  "use strict";

  const hlsScripts = new Map();
  const hlsInstances = new Map();

  function loadHlsScript(src) {
    if (window.Hls) {
      return Promise.resolve(window.Hls);
    }
    if (hlsScripts.has(src)) {
      return hlsScripts.get(src);
    }
    const promise = new Promise((resolve, reject) => {
      const script = document.createElement("script");
      script.src = src;
      script.async = true;
      script.dataset.hlsLoader = "1";
      script.addEventListener("load", () => {
        if (window.Hls) {
          resolve(window.Hls);
        } else {
          hlsScripts.delete(src);
          reject(new Error("hls.js 未初始化"));
        }
      });
      script.addEventListener("error", () => {
        hlsScripts.delete(src);
        reject(new Error("hls.js 加载失败"));
      });
      document.head.appendChild(script);
    });
    hlsScripts.set(src, promise);
    return promise;
  }

  function setStatus(player, text, isError = false, withRetry = false) {
    const status = player.querySelector("[data-preview-status]");
    if (!status) {
      return;
    }
    status.textContent = text;
    status.classList.toggle("warn", isError);
    if (!withRetry) {
      return;
    }
    const retry = document.createElement("button");
    retry.type = "button";
    retry.className = "btn btn-sm";
    retry.textContent = "重试";
    retry.addEventListener("click", () => {
      teardown(player);
      initPlayer(player);
    });
    status.appendChild(document.createTextNode(" "));
    status.appendChild(retry);
  }

  function teardown(player) {
    const video = player.querySelector("[data-preview-video]");
    if (!video) {
      return;
    }
    const hls = hlsInstances.get(video);
    if (hls) {
      try {
        hls.destroy();
      } catch (e) {
        /* 忽略释放异常 */
      }
      hlsInstances.delete(video);
    }
    video.onerror = null;
    video.removeAttribute("src");
    try {
      video.load();
    } catch (e) {
      /* 忽略 */
    }
    delete video.dataset.previewInit;
  }

  function initPlayer(player) {
    const video = player.querySelector("[data-preview-video]");
    if (!video || video.dataset.previewInit === "1") {
      return;
    }
    const src = video.dataset.src || "";
    if (!src) {
      setStatus(player, "暂无可播放的输出");
      return;
    }
    video.dataset.previewInit = "1";
    setStatus(player, "加载预览…");

    const fail = (message) => {
      setStatus(player, "预览加载失败：" + message, true, true);
    };
    const nativeHls = video.canPlayType("application/vnd.apple.mpegurl") !== ""
      || video.canPlayType("application/x-mpegURL") !== "";
    if (nativeHls) {
      video.src = src;
      video.onerror = () => fail("无法加载预览流");
      setStatus(player, "使用浏览器原生 HLS 播放（不自动播放）");
      return;
    }

    loadHlsScript(video.dataset.hlsSrc || "/assets/vendor/hls.light.min.js")
      .then((Hls) => {
        if (!Hls || typeof Hls.isSupported !== "function" || !Hls.isSupported()) {
          setStatus(player, "当前浏览器不支持 HLS 播放，请更换浏览器或检查设备解码能力", true, true);
          return;
        }
        const hls = new Hls({ enableWorker: true, lowLatencyMode: false });
        hlsInstances.set(video, hls);
        let recovered = false;
        hls.on(Hls.Events.ERROR, (event, data) => {
          if (!data || !data.fatal) {
            return;
          }
          if (data.type === Hls.ErrorTypes.NETWORK_ERROR && !recovered) {
            recovered = true;
            setStatus(player, "预览加载失败：网络错误，正在重试…", true);
            hls.startLoad();
            return;
          }
          if (data.type === Hls.ErrorTypes.MEDIA_ERROR && !recovered) {
            recovered = true;
            setStatus(player, "预览加载失败：媒体错误，正在恢复…", true);
            hls.recoverMediaError();
            return;
          }
          fail(data.details || data.type || "未知错误");
        });
        hls.on(Hls.Events.MANIFEST_PARSED, () => {
          setStatus(player, "预览已就绪（不自动播放）");
        });
        hls.loadSource(src);
        hls.attachMedia(video);
      })
      .catch((error) => {
        fail((error && error.message) || "hls.js 加载失败");
      });
  }

  function initAll() {
    document.querySelectorAll("[data-preview-player]").forEach(initPlayer);
  }

  document.addEventListener("visibilitychange", () => {
    if (document.hidden) {
      document.querySelectorAll("[data-preview-video]").forEach((video) => {
        try {
          video.pause();
        } catch (e) {
          /* 忽略 */
        }
      });
    }
  });

  window.addEventListener("pagehide", () => {
    hlsInstances.forEach((hls) => {
      try {
        hls.destroy();
      } catch (e) {
        /* 忽略 */
      }
    });
    hlsInstances.clear();
  });

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", initAll);
  } else {
    initAll();
  }
})();
