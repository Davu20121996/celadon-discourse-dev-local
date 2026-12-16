(() => {
    const form = document.querySelector('#resident-form');
    const select = form.querySelector('select');
    const query = form.querySelector('input[type=search]');
    const results = form.querySelector('#resident-options');
    const tags = form.querySelector('.resident-tags');
    const submit = form.querySelector('[type=submit]');
    const fold = value => value.toLowerCase().normalize('NFD').replace(/\p{M}/gu, '').replaceAll('đ', 'd');
    for (const option of select.options) option.text = (option.text + ' @' + option.dataset.username).trim();
    const options = Array.from(select.options, option => ({ option, key: fold(option.text) }));
    select.hidden = true;
    const file = form.querySelector('#resident-file');
    const preview = form.querySelector('#resident-preview');
    const byId = new Map(options.map(({ option }) => [option.value, option]));
    file.onchange = async () => {
        if (!file.files.length) return;
        const body = new FormData();
        body.append('file', file.files[0]);
        body.append('forum_key', form.elements.forum_key.value);
        body.append('_token', form.elements._token.value);
        file.disabled = submit.disabled = true;
        preview.textContent = 'Đang đối chiếu số điện thoại…';
        try {
            const response = await fetch(file.dataset.url, { method: 'POST', body, headers: { Accept: 'application/json' } });
            if (!response.ok) {
                preview.textContent = response.status === 422 ? (await response.json()).message : 'Không đọc được tệp. Kiểm tra tệp và tải lại trang.';
                return;
            }
            const rows = await response.json();
            const details = document.createElement('details');
            const summary = document.createElement('summary');
            details.append(summary);
            let added = 0, skipped = 0;
            for (const row of rows) {
                const option = byId.get(row.id);
                let label = row.error;
                if (!option || (!option.selected && select.selectedOptions.length >= 500)) {
                    skipped++;
                    label ||= option ? 'Đã đủ 500 tài khoản' : 'Tài khoản không có trong danh sách hoạt động';
                } else if (option.selected) {
                    label = option.text + ' (đã chọn trước đó)';
                } else {
                    option.selected = true;
                    label = option.text;
                    added++;
                }
                const line = document.createElement('div');
                line.textContent = 'Dòng ' + row.row + ' · ' + row.phone + ' · ' + label;
                details.append(line);
            }
            summary.textContent = 'Chọn thêm ' + added + ' tài khoản · Bỏ qua ' + skipped + ' dòng lỗi · Xem đối chiếu';
            details.open = skipped > 0;
            preview.replaceChildren(details);
        } catch {
            preview.textContent = 'Không thể đối chiếu. Hãy kiểm tra kết nối và tệp Excel.';
        } finally {
            file.disabled = false;
            file.value = '';
            render();
            results.hidden = true;
        }
    };

    function buttonFor(option, remove) {
        const button = document.createElement('button');
        button.type = 'button';
        button.textContent = option.text + (remove ? ' ×' : '');
        if (remove) button.setAttribute('aria-label', 'Bỏ ' + option.text);
        button.onclick = () => {
            option.selected = !remove;
            query.value = '';
            query.focus();
            render();
        };
        return button;
    }

    function render() {
        const chosen = Array.from(select.selectedOptions);
        tags.replaceChildren(...chosen.map(option => buttonFor(option, true)));
        submit.disabled = file.disabled || !chosen.length;
        form.querySelector('small').textContent = 'Đã chọn ' + chosen.length + '/500 tài khoản';
        results.replaceChildren();
        results.hidden = chosen.length >= 500;
        if (results.hidden) return;
        const term = fold(query.value.trim());
        for (const { option, key } of options) {
            if (!option.selected && key.includes(term)) results.append(buttonFor(option, false));
            if (results.childElementCount === 20) break;
        }
        if (!results.childElementCount) results.textContent = 'Không có tài khoản phù hợp';
    }

    query.onfocus = query.oninput = render;
    form.addEventListener('keydown', event => {
        if (event.key === 'Escape') {
            query.focus();
            results.hidden = true;
        }
        if (event.target === query && event.key === 'Enter') {
            event.preventDefault();
            if (!results.hidden) {
                const term = query.value.trim().toLowerCase();
                const exact = options.find(({ option }) => !option.selected && '@' + option.dataset.username.toLowerCase() === term);

                if (term.startsWith('@') && exact) buttonFor(exact.option, false).click();
                else if (term && !term.startsWith('@')) results.firstElementChild?.click();
            }
        }
        if (event.key === 'ArrowDown' && !results.hidden) {
            event.preventDefault();
            (event.target === query ? results.firstElementChild : event.target.nextElementSibling)?.focus();
        }
        if (event.key === 'ArrowUp' && results.contains(event.target)) {
            event.preventDefault();
            (event.target.previousElementSibling || query).focus();
        }
    });
    document.addEventListener('click', event => {
        if (!event.composedPath().includes(form)) results.hidden = true;
    });
    form.addEventListener('focusout', event => {
        if (event.relatedTarget && !form.contains(event.relatedTarget)) results.hidden = true;
    });
    form.onsubmit = () => { submit.disabled = true; };
    render();
    results.hidden = true;
})();
