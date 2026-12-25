(() => {
  "use strict";
  const form = document.querySelector("[data-campaign-form]");
  if (!form) return;
  const preview = document.querySelector("[data-preview-card]");
  const title = document.querySelector("[data-preview-title]");
  const badge = document.querySelector("[data-preview-badge]");
  const body = document.querySelector("[data-preview-body]");
  const action = document.querySelector("[data-preview-action]");
  const image = document.querySelector("[data-preview-image]");
  const error = document.querySelector("[data-image-error]");
  const field = name => form.elements.namedItem(name);
  const topicField = form.querySelector("[data-topic-field]");
  const targetField = form.querySelector("[data-target-field]");
  const targetHint = form.querySelector("[data-target-hint]");
  const limitedField = form.querySelector("[data-limited-field]");
  const original = image?.dataset.original || "";
  let previewUrl = "";
  const hints = {
    role: "Nhập owner, co_owner, tenant_representative hoặc resident.",
    building: "Nhập đúng mã tòa nhà, ví dụ A6.",
    apartment: "Nhập ID căn hộ có trong Admin.",
    group: "Nhập ID nhóm có trong Admin.",
    user: "Nhập ID tài khoản có trong Admin.",
  };
  function updateCount(name) {
    const input=field(name);
    const count=Array.from(input.value).length;
    const max=input.maxLength;
    const counter=form.querySelector('[data-count="'+name+'"]');
    if(counter){counter.textContent=count+'/'+max+' ký tự';counter.classList.toggle('is-over-limit',count>max);}
    input.setCustomValidity(count>max?'Nội dung vượt quá '+max+' ký tự.':'');
  }
  function previewText(name,kind) {
    const input=field(name);
    const value=input.value;
    if(kind!=='banner')return value;
    const chars=Array.from(value.replace(/\s+/gu,' ').trim());
    return chars.length>input.maxLength?chars.slice(0,input.maxLength-1).join('').trimEnd()+'…':chars.join('');
  }
  function update() {
    const kind = field("kind").value;
    updateCount('title');updateCount('body');
    if (badge && field('badge')) {
      updateCount('badge');
      badge.textContent = previewText('badge',kind).trim() || badge.dataset.default;
    }
    if (title) title.textContent = previewText('title',kind).trim() || (kind === "popup" ? "Tiêu đề popup" : "Tiêu đề banner");
    if (body) {
      body.textContent = previewText('body',kind);
      body.hidden = !field("body").value.trim();
    }
    const destination = field("destination").value;
    if (action) action.hidden = !destination;
    if (topicField) topicField.hidden = destination !== "topic";
    field("topic_id").required = destination === "topic";
    field("topic_id").disabled = destination !== "topic";
    const target = field("target_type").value;
    if (targetField) targetField.hidden = !Object.prototype.hasOwnProperty.call(hints,target);
    if (targetHint && hints[target]) targetHint.textContent = hints[target];
    field("target_value").disabled = !!targetField?.hidden;
    if (limitedField) {
      limitedField.hidden = field("frequency").value !== "limited";
      if (limitedField.hidden && !field("max_views").validity.valid) field("max_views").value = "1";
    }
  }
  function showImage(src) {
    if (!image || !preview) return;
    if (src) image.src = src;
    else image.removeAttribute("src");
    image.hidden = !src;
    preview.classList.toggle("campaign-has-image", Boolean(src));
  }
  function updateImage() {
    if (previewUrl) URL.revokeObjectURL(previewUrl);
    previewUrl = "";
    const file = field("image").files?.[0];
    if (error) {
      error.hidden = true;
      error.textContent = "";
    }
    if (!file) {
      showImage(original);
      return;
    }
    if (!["image/jpeg","image/png","image/webp"].includes(file.type) || file.size > 1024 * 1024) {
      showImage(original);
      if (error) {
        error.textContent = "Chỉ xem trước ảnh JPG, PNG hoặc WebP tối đa 1 MB.";
        error.hidden = false;
      }
      return;
    }
    previewUrl = URL.createObjectURL(file);
    showImage(previewUrl);
  }
  form.addEventListener("input", update);
  form.addEventListener("change", update);
  field("image").addEventListener("change", updateImage);
  window.addEventListener("pagehide", event => {
    if (!event.persisted && previewUrl) URL.revokeObjectURL(previewUrl);
  });
  update();
})();
