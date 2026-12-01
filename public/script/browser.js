document.addEventListener('DOMContentLoaded', () => {
    const browser = document.querySelector('.bdo-browser');
    if (!browser) return;

    const search = browser.querySelector('.browser-search');
    const input = search.elements.q;
    const clearQueryBtn = search.querySelector('.browser-clear-query');
    const tabsNav = browser.querySelector('.browser-tabs');
    const allTab = tabsNav.querySelector('button[data-type="all"]');
    const filters = browser.querySelector('.browser-filters');
    const rayonFieldset = filters.querySelector('.browser-rayons');
    const genresDetails = filters.querySelector('.browser-genres');
    const genresSummary = genresDetails.querySelector('summary');
    const genreCount = genresDetails.querySelector('.browser-genre-count');
    const genreSearch = genresDetails.querySelector('input[type="search"]');
    const genreLimit = genresDetails.querySelector('.browser-limit');
    const genresClearBtn = genresDetails.querySelector('.browser-genres-clear');
    const chipsContainer = browser.querySelector('.browser-chips');
    const results = browser.querySelector('.browser-results');

    const children = {ser: 'alb', aut: 'ser', edit: 'col', col: 'ser'};
    const validBrowseTypes = ['ser', 'alb', 'aut', 'edit'];
    const validScopes = ['all', ...validBrowseTypes];
    const requests = new WeakMap();

    let browseType = validBrowseTypes.includes(filters.elements.rb_browse.value)
        ? filters.elements.rb_browse.value
        : 'ser';
    const initialParams = new URLSearchParams(location.search);
    const savedScope = initialParams.get('scope');
    let searchScope = input.value.trim() && validScopes.includes(savedScope)
        ? savedScope
        : (browseType === 'ser' ? 'all' : browseType);
    let wasSearching = Boolean(input.value.trim());
    let timer;

    function activeType() {
        return input.value.trim() ? searchScope : browseType;
    }

    function selectedRayon() {
        return filters.querySelector('input[name="origine"]:checked');
    }

    function checkedGenreInputs() {
        return Array.from(filters.querySelectorAll('input[name="a_idGenre[]"]:checked:not(:disabled)'));
    }

    function updateSearchChrome() {
        const searching = Boolean(input.value.trim());
        clearQueryBtn.hidden = !searching;
        const rayonName = selectedRayon()?.dataset.name || '';
        input.placeholder = rayonName
            ? `Rechercher dans ${rayonName}…`
            : input.dataset.defaultPlaceholder;
        filters.elements.q.value = input.value.trim();
        filters.elements.rb_browse.value = browseType;
    }

    function updateTabs() {
        const searching = Boolean(input.value.trim());
        allTab.hidden = !searching;
        const current = activeType();
        tabsNav.querySelectorAll('button[data-type]').forEach(tab => {
            tab.setAttribute('aria-pressed', String(tab.dataset.type === current));
        });
    }

    function updateGenresVisibility() {
        const name = selectedRayon()?.dataset.name || '';
        const term = genreSearch.value.trim().toLocaleLowerCase('fr');
        for (const label of filters.querySelectorAll('label[data-rayon]')) {
            const outside = Boolean(name && label.dataset.rayon !== name);
            label.querySelector('input').disabled = outside;
            label.hidden = outside || !label.textContent.toLocaleLowerCase('fr').includes(term);
        }
    }

    function syncGenreChipsAndBadge() {
        const checked = checkedGenreInputs();
        genreCount.textContent = checked.length ? ` (${checked.length})` : '';
        genresSummary.classList.toggle('is-active', checked.length > 0);
        genresClearBtn.hidden = checked.length === 0;
        if (!checked.length) {
            chipsContainer.replaceChildren();
            chipsContainer.hidden = true;
            return;
        }
        const fragment = document.createDocumentFragment();
        for (const box of checked) {
            const labelText = box.closest('label').textContent.trim();
            const chip = document.createElement('button');
            chip.type = 'button';
            chip.className = 'browser-chip';
            chip.dataset.genreId = box.value;
            chip.setAttribute('aria-label', `Retirer ${labelText}`);
            chip.textContent = `${labelText} `;
            const cross = document.createElement('span');
            cross.setAttribute('aria-hidden', 'true');
            cross.textContent = '×';
            chip.appendChild(cross);
            fragment.appendChild(chip);
        }
        chipsContainer.replaceChildren(fragment);
        chipsContainer.hidden = false;
    }

    function updateUrl() {
        const url = new URL(location.href);
        url.searchParams.delete('let');
        url.searchParams.set('rb_browse', browseType);

        const rayonValue = selectedRayon()?.value || '';
        if (rayonValue) url.searchParams.set('origine', rayonValue);
        else url.searchParams.delete('origine');

        for (const key of Array.from(url.searchParams.keys())) {
            if (/^a_idGenre(?:\[\d*\])?$/.test(key)) url.searchParams.delete(key);
        }
        for (const box of checkedGenreInputs()) {
            url.searchParams.append('a_idGenre[]', box.value);
        }

        const q = input.value.trim();
        if (q) {
            url.searchParams.set('q', q);
            url.searchParams.set('scope', searchScope);
        } else {
            url.searchParams.delete('q');
            url.searchParams.delete('scope');
        }
        history.replaceState(null, '', url);
    }

    function params(target, type) {
        const query = new URLSearchParams();
        const rayonValue = selectedRayon()?.value || '';
        if (rayonValue) query.set('origine', rayonValue);
        for (const box of checkedGenreInputs()) {
            query.append('a_idGenre[]', box.value);
        }
        query.set('type', type);
        if (window.jQuery?.browser?.mobile) query.set('mobile', 'T');
        const node = target.closest('.browser-node');
        if (node) {
            query.set('parent', node.dataset.kind);
            query.set('id', node.dataset.id);
            const collection = node.closest('[data-kind=col]');
            if (collection) {
                query.set('publisher', collection.dataset.publisher);
                if (node.dataset.kind === 'ser') query.set('collection', collection.dataset.id);
            }
        } else {
            const q = input.value.trim();
            if (q) query.set('q', q);
        }
        return query;
    }

    async function load(target, query, append = false) {
        requests.get(target)?.abort();
        const controller = new AbortController();
        requests.set(target, controller);
        target.setAttribute('aria-busy', 'true');
        if (append) target.disabled = true;
        else target.textContent = 'Chargement…';
        try {
            const response = await fetch(browser.dataset.endpoint + '?' + query, {signal: controller.signal});
            if (!response.ok) throw new Error();
            const html = await response.text();
            if (requests.get(target) !== controller) return;
            if (append) {
                target.insertAdjacentHTML('beforebegin', html);
                target.remove();
            } else {
                target.innerHTML = html;
                target.dataset.loaded = '1';
            }
            window.lazyInfoCollection?.init();
        } catch (error) {
            if (error.name === 'AbortError') return;
            if (append) {
                target.disabled = false;
                target.textContent = 'Réessayer';
            } else {
                const retry = document.createElement('button');
                retry.type = 'button';
                retry.textContent = 'Réessayer le chargement';
                retry.onclick = () => load(target, query);
                target.replaceChildren(retry);
            }
        } finally {
            if (requests.get(target) === controller) target.removeAttribute('aria-busy');
        }
    }

    function refresh() {
        clearTimeout(timer);
        const searching = Boolean(input.value.trim());
        if (!wasSearching && searching) {
            searchScope = browseType === 'ser' ? 'all' : browseType;
        }
        wasSearching = searching;
        updateSearchChrome();
        updateTabs();
        updateUrl();
        load(results, params(results, activeType()));
    }

    function clearAllFilters() {
        const allRadio = filters.querySelector('input[name="origine"][value=""]');
        if (allRadio) allRadio.checked = true;
        filters.querySelectorAll('input[name="a_idGenre[]"]:checked').forEach(box => { box.checked = false; });
        genreSearch.value = '';
        genreLimit.hidden = true;
        updateGenresVisibility();
        syncGenreChipsAndBadge();
        genresDetails.open = false;
        refresh();
    }

    search.onsubmit = event => {
        event.preventDefault();
        refresh();
    };

    input.oninput = () => {
        clearTimeout(timer);
        requests.get(results)?.abort();
        clearQueryBtn.hidden = !input.value.trim();
        if (!input.value.trim()) refresh();
        else timer = setTimeout(refresh, 300);
    };

    clearQueryBtn.onclick = () => {
        input.value = '';
        input.focus();
        refresh();
    };

    filters.onsubmit = event => {
        event.preventDefault();
        syncGenreChipsAndBadge();
        genresDetails.open = false;
        refresh();
    };

    filters.addEventListener('change', event => {
        if (event.target.type !== 'checkbox') return;
        const overflow = checkedGenreInputs().length > 10;
        if (overflow) event.target.checked = false;
        genreLimit.hidden = !overflow;
        syncGenreChipsAndBadge();
        clearTimeout(timer);
        timer = setTimeout(refresh, 200);
    });

    rayonFieldset.onchange = () => {
        filters.querySelectorAll('input[name="a_idGenre[]"]:checked').forEach(box => { box.checked = false; });
        genreSearch.value = '';
        genreLimit.hidden = true;
        updateGenresVisibility();
        syncGenreChipsAndBadge();
        genresDetails.open = false;
        refresh();
    };

    genreSearch.oninput = updateGenresVisibility;

    genresClearBtn.onclick = () => {
        filters.querySelectorAll('input[name="a_idGenre[]"]:checked').forEach(box => { box.checked = false; });
        genreLimit.hidden = true;
        syncGenreChipsAndBadge();
        genresDetails.open = false;
        refresh();
    };

    // Close Genres popover on outside click or Escape
    document.addEventListener('click', event => {
        if (genresDetails.open && !genresDetails.contains(event.target)) {
            genresDetails.open = false;
        }
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && genresDetails.open) {
            genresDetails.open = false;
            genresSummary.focus();
        }
    });

    browser.addEventListener('toggle', event => {
        const node = event.target;
        if (!node.matches('.browser-node[open]')) return;
        const target = node.querySelector('.browser-children');
        if (!target.dataset.loaded && !target.hasAttribute('aria-busy')) {
            load(target, params(target, children[node.dataset.kind]));
        }
    }, true);

    browser.addEventListener('click', event => {
        const button = event.target.closest('button');
        if (!button) return;

        if (button.matches('.browser-tabs button')) {
            const type = button.dataset.type;
            if (input.value.trim()) {
                searchScope = type;
                if (type !== 'all') browseType = type;
            } else {
                browseType = type;
                searchScope = type === 'ser' ? 'all' : type;
            }
            refresh();
        } else if (button.matches('.browser-chip')) {
            const box = filters.querySelector(`input[name="a_idGenre[]"][value="${CSS.escape(button.dataset.genreId)}"]`);
            if (box) box.checked = false;
            genreLimit.hidden = true;
            syncGenreChipsAndBadge();
            refresh();
        } else if (button.matches('.browser-clear-filters')) {
            clearAllFilters();
        } else if (button.matches('.browser-more')) {
            const query = params(button, button.dataset.type);
            query.set('offset', button.dataset.offset);
            load(button, query, true);
        } else if (button.dataset.scroll) {
            const rail = button.closest('.browser-branch').querySelector('.browser-rail');
            rail.scrollBy({left: Number(button.dataset.scroll) * rail.clientWidth, behavior: 'smooth'});
        }
    });

    updateGenresVisibility();
    syncGenreChipsAndBadge();
    refresh();
});
