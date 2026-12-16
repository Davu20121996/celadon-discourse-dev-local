(() => {
    const nav = document.querySelector('[data-admin-tabs]');
    const links = Array.from(nav.querySelectorAll('a'));
    const panels = links.map(link => document.getElementById(link.getAttribute('aria-controls')));
    if (panels.some(panel => !panel)) return;

    function activate(target) {
        const index = Math.max(0, panels.findIndex(panel => panel.contains(target)));
        panels.forEach((panel, i) => {
            panel.hidden = i !== index;
            if (i === index) links[i].setAttribute('aria-current', 'page');
            else links[i].removeAttribute('aria-current');
        });
        for (let node = target; node && node !== panels[index]; node = node.parentElement) {
            if (node.tagName === 'DETAILS') node.open = true;
        }
        return panels[index];
    }

    function showLocation() {
        const target = document.getElementById(location.hash.slice(1));
        const panel = activate(target);
        if (target && target !== panel && panel.contains(target)) target.scrollIntoView();
    }

    links.forEach(link => link.addEventListener('click', event => {
        if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        if (location.hash !== link.hash) history.pushState(null, '', link.hash);
        showLocation();
    }));
    window.addEventListener('hashchange', showLocation);
    document.addEventListener('invalid', event => {
        if (panels.some(panel => panel.contains(event.target))) activate(event.target);
    }, true);

    const feedback = panels.map(panel => panel.querySelector('.feedback.error, .feedback.success, [data-tab-error]')).find(Boolean);
    if (feedback) activate(feedback);
    else showLocation();
})();
