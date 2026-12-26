// Mini CRM UI — shared DOM helpers: modal dialogs, forms, toasts, pagination,
// loading/error/empty states. Server-rendered role checks are UX only; the
// API re-validates every request (handoff §2).

import { ApiError } from './api.js';
import { esc } from './format.js';

function el(node) {
  return typeof node === 'string'
    ? Object.assign(document.createElement('div'), { innerHTML: node })
    : node;
}

/* ---------------- Toast ---------------- */

export function toast(message, type = 'success') {
  const host = document.querySelector('[data-toast-host]') ?? document.body;
  const node = document.createElement('div');
  node.className = `toast toast--${type}`;
  node.setAttribute('role', type === 'error' ? 'alert' : 'status');
  node.textContent = message;
  host.append(node);
  setTimeout(() => node.remove(), 4500);
}

/* ---------------- State blocks ---------------- */

export function showLoading(container, label = 'Đang tải dữ liệu…') {
  container.innerHTML = `<div class="state-block" aria-busy="true"><span class="spinner" aria-hidden="true"></span>${esc(label)}</div>`;
}

export function showEmpty(container, message) {
  container.innerHTML = `<div class="state-block state-block--empty">${esc(message)}</div>`;
}

export function showError(container, error, retry) {
  const message = error instanceof ApiError ? error.message : 'Đã xảy ra lỗi. Vui lòng thử lại.';
  container.innerHTML = `
    <div class="state-block state-block--error" role="alert">
      <p>${esc(message)}</p>
      ${retry ? '<button type="button" class="btn btn--secondary" data-retry>Thử lại</button>' : ''}
    </div>`;
  if (retry) container.querySelector('[data-retry]')?.addEventListener('click', retry);
}

/* ---------------- Pagination ---------------- */

export function renderPagination(container, meta, onPage) {
  container.innerHTML = '';
  if (!meta || meta.lastPage <= 1) {
    container.innerHTML = meta?.total
      ? `<span class="pager__info">Tổng ${esc(meta.total)} mục</span>` : '';
    return;
  }
  const prev = document.createElement('button');
  prev.type = 'button';
  prev.className = 'btn btn--secondary btn--sm';
  prev.textContent = '← Trước';
  prev.disabled = meta.currentPage <= 1;
  prev.addEventListener('click', () => onPage(meta.currentPage - 1));

  const next = document.createElement('button');
  next.type = 'button';
  next.className = 'btn btn--secondary btn--sm';
  next.textContent = 'Tiếp →';
  next.disabled = meta.currentPage >= meta.lastPage;
  next.addEventListener('click', () => onPage(meta.currentPage + 1));

  const info = document.createElement('span');
  info.className = 'pager__info';
  info.textContent = `Trang ${meta.currentPage}/${meta.lastPage} · Tổng ${meta.total} mục`;

  container.replaceChildren(prev, info, next);
}

/* ---------------- Modal ---------------- */

let dialogEl = null;

function ensureDialog() {
  if (dialogEl) return dialogEl;
  dialogEl = document.createElement('dialog');
  dialogEl.className = 'crm-dialog';
  dialogEl.addEventListener('click', (event) => {
    if (event.target === dialogEl) dialogEl.close('cancel');
  });
  document.body.append(dialogEl);
  return dialogEl;
}

export function openDialog(content, { labelledBy } = {}) {
  const dialog = ensureDialog();
  dialog.innerHTML = '';
  dialog.append(content);
  if (labelledBy) dialog.setAttribute('aria-labelledby', labelledBy);
  if (!dialog.open) dialog.showModal();
  const focusTarget = dialog.querySelector('input:not([type=hidden]), select, textarea, button:not([data-dialog-cancel])');
  focusTarget?.focus();
  return dialog;
}

export function closeDialog(result) {
  if (dialogEl?.open) dialogEl.close(result);
}

/** Promise<boolean>: true when the user confirms. */
export function confirmDialog({ title, message, confirmLabel = 'Xác nhận', danger = false }) {
  return new Promise((resolve) => {
    let settled = false;
    const finish = (value) => { if (!settled) { settled = true; resolve(value); } };
    const wrap = document.createElement('div');
    wrap.className = 'dialog-body';
    wrap.innerHTML = `
      <h2 class="dialog-title">${esc(title)}</h2>
      <p class="dialog-text">${esc(message)}</p>
      <div class="dialog-actions">
        <button type="button" class="btn btn--secondary" data-dialog-cancel>Hủy</button>
        <button type="button" class="btn ${danger ? 'btn--danger' : 'btn--primary'}" data-dialog-confirm>${esc(confirmLabel)}</button>
      </div>`;
    const dialog = openDialog(wrap);
    const cleanup = () => { dialog.removeEventListener('close', onClose); };
    const onClose = () => { if (dialog.open) return; cleanup(); finish(false); };
    dialog.addEventListener('close', onClose);
    wrap.querySelector('[data-dialog-cancel]').addEventListener('click', () => { cleanup(); closeDialog('cancel'); finish(false); });
    wrap.querySelector('[data-dialog-confirm]').addEventListener('click', () => { cleanup(); closeDialog('confirm'); finish(true); });
  });
}

/**
 * Form modal. Field spec:
 * {name, label, type: text|textarea|select|datetime-local|date|number|checkboxes,
 *  required, value, options:[{value,label}], hint, showIf:(values)=>bool, disabled, rows}
 * onSubmit(values) may throw ApiError; validation errors are shown per-field
 * and the dialog stays open. Resolves with values on success, null on cancel.
 */
export function formDialog({ title, fields, submitLabel = 'Lưu', onSubmit, renderExtra }) {
  return new Promise((resolve) => {
    let settled = false;
    const finish = (value) => { if (!settled) { settled = true; resolve(value); } };

    const form = document.createElement('form');
    form.className = 'dialog-form';
    form.noValidate = true;
    const fieldsHost = document.createElement('div');
    fieldsHost.className = 'form-fields';

    const buildField = (field) => {
      const wrapper = document.createElement('div');
      wrapper.className = 'field';
      wrapper.dataset.field = field.name;
      if (field.showIf) wrapper.hidden = true;
      const id = `crm-field-${field.name}-${Math.random().toString(36).slice(2, 8)}`;
      const label = document.createElement('label');
      label.htmlFor = id;
      label.textContent = field.label + (field.required ? ' *' : '');
      let input;
      if (field.type === 'textarea') {
        input = document.createElement('textarea');
        input.rows = field.rows ?? 3;
      } else if (field.type === 'select') {
        input = document.createElement('select');
        for (const option of field.options ?? []) {
          const opt = document.createElement('option');
          opt.value = option.value;
          opt.textContent = option.label;
          input.append(opt);
        }
      } else if (field.type === 'checkboxes') {
        input = document.createElement('div');
        input.className = 'checkbox-set';
        for (const option of field.options ?? []) {
          const lab = document.createElement('label');
          lab.className = 'checkbox';
          const box = document.createElement('input');
          box.type = 'checkbox';
          box.name = field.name;
          box.value = option.value;
          box.checked = Array.isArray(field.value) && field.value.map(String).includes(String(option.value));
          const span = document.createElement('span');
          span.textContent = option.label;
          lab.append(box, span);
          input.append(lab);
        }
      } else {
        input = document.createElement('input');
        input.type = field.type ?? 'text';
      }
      if (field.type !== 'checkboxes') {
        input.name = field.name;
        input.id = id;
        if (field.accept) input.accept = field.accept;
        if (field.value !== undefined && field.value !== null) input.value = field.value;
        if (field.disabled) input.disabled = true;
        if (field.required && field.type !== 'checkboxes') input.required = true;
      }
      if (field.hint) {
        const hint = document.createElement('small');
        hint.className = 'field-hint';
        hint.textContent = field.hint;
        wrapper.append(label, input, hint);
      } else {
        wrapper.append(label, input);
      }
      const error = document.createElement('small');
      error.className = 'field-error';
      error.dataset.errorFor = field.name;
      error.hidden = true;
      wrapper.append(error);
      return wrapper;
    };

    const wrappers = fields.map(buildField);
    wrappers.forEach((w) => fieldsHost.append(w));

    const summary = document.createElement('p');
    summary.className = 'form-summary feedback-error';
    summary.setAttribute('role', 'alert');
    summary.hidden = true;
    fieldsHost.prepend(summary);

    const actions = document.createElement('div');
    actions.className = 'dialog-actions';
    actions.innerHTML = `
      <button type="button" class="btn btn--secondary" data-dialog-cancel>Hủy</button>
      <button type="submit" class="btn btn--primary">${esc(submitLabel)}</button>`;

    const heading = document.createElement('h2');
    heading.className = 'dialog-title';
    heading.textContent = title;
    form.prepend(heading);
    if (renderExtra) renderExtra(fieldsHost, form);
    form.append(fieldsHost, actions);

    const readValues = () => {
      const values = {};
      for (const field of fields) {
        if (field.type === 'checkboxes') {
          values[field.name] = [...form.querySelectorAll(`input[name="${field.name}"]:checked`)].map((b) => b.value);
        } else if (field.type === 'file') {
          values[field.name] = form.elements.namedItem(field.name)?.files?.[0] ?? null;
        } else {
          values[field.name] = form.elements.namedItem(field.name)?.value ?? '';
        }
      }
      return values;
    };

    const applyVisibility = () => {
      const values = readValues();
      for (const field of fields) {
        if (!field.showIf) continue;
        const wrapper = form.querySelector(`[data-field="${field.name}"]`);
        if (wrapper) wrapper.hidden = !field.showIf(values);
      }
    };
    form.addEventListener('input', applyVisibility);
    form.addEventListener('change', applyVisibility);

    const dialog = openDialog(form);
    applyVisibility();

    const cleanup = () => dialog.removeEventListener('close', onClose);
    const onClose = () => { if (dialog.open) return; cleanup(); finish(null); };
    dialog.addEventListener('close', onClose);

    actions.querySelector('[data-dialog-cancel]').addEventListener('click', () => {
      cleanup();
      closeDialog('cancel');
      finish(null);
    });

    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      const values = readValues();
      const submitBtn = form.querySelector('[type=submit]');
      submitBtn.disabled = true;
      summary.hidden = true;
      form.querySelectorAll('.field-error').forEach((n) => { n.hidden = true; n.textContent = ''; });
      try {
        await onSubmit(values);
        cleanup();
        closeDialog('submit');
        finish(values);
      } catch (error) {
        submitBtn.disabled = false;
        if (error instanceof ApiError) {
          summary.textContent = error.message;
          summary.hidden = false;
          for (const [fieldName, messages] of Object.entries(error.fieldErrors())) {
            const node = form.querySelector(`[data-error-for="${fieldName}"]`);
            if (node) { node.textContent = (messages ?? []).join(' '); node.hidden = false; }
          }
        } else {
          summary.textContent = error?.message ?? 'Đã xảy ra lỗi.';
          summary.hidden = false;
        }
      }
    });

    // Custom pickers (renderExtra) manage their own value via closure; the
    // standard `fields` values are passed to onSubmit.
  });
}

export { el };
