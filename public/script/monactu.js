(function ($) {
    'use strict';

    var COOKIE_NAME = 'monactu_nb_mois';
    var DEFAULT_MAX_AUTHORS = 20;

    function getBaseUrl() {
        return ($.bdovore && $.bdovore.URL) ? $.bdovore.URL : '/';
    }

    function getCsrfToken() {
        return ($.bdovore && $.bdovore.CSRF) ? $.bdovore.CSRF : '';
    }

    function writeWindowCookie(nbMois) {
        document.cookie = COOKIE_NAME + '=' + encodeURIComponent(String(nbMois)) + '; max-age=2592000; path=/';
    }

    function showToast(message, type) {
        $('.collec-toast.actu-toast').remove();
        var cls = 'collec-toast actu-toast';
        if (type === 'success') {
            cls += ' collec-toast--success';
        } else if (type === 'error') {
            cls += ' collec-toast--error';
        }
        var $toast = $('<div></div>')
            .addClass(cls)
            .attr('role', 'status')
            .text(message)
            .appendTo('body');

        window.setTimeout(function () {
            $toast.fadeOut(180, function () {
                $toast.remove();
            });
        }, 2800);
    }

    function initSettingsPopover() {
        var $btn = $('#actuSettingsBtn');
        var $panel = $('#actuSettingsPanel');
        if (!$btn.length || !$panel.length) {
            return;
        }

        function isOpen() {
            return !$panel.prop('hidden');
        }

        function openPanel() {
            $panel.prop('hidden', false);
            $btn.attr('aria-expanded', 'true');
            var $active = $panel.find('.actu-settings-option.is-active').first();
            if ($active.length) {
                $active.focus();
            }
        }

        function closePanel(restoreFocus) {
            if (!isOpen()) {
                return;
            }
            $panel.prop('hidden', true);
            $btn.attr('aria-expanded', 'false');
            if (restoreFocus) {
                $btn.focus();
            }
        }

        $btn.on('click', function (e) {
            e.stopPropagation();
            if (isOpen()) {
                closePanel(false);
            } else {
                openPanel();
            }
        });

        $panel.on('click', function (e) {
            e.stopPropagation();
        });

        $panel.on('click', '[data-nb-mois]', function () {
            var nbMois = $(this).attr('data-nb-mois');
            writeWindowCookie(nbMois);
            var url = new URL(window.location.href);
            url.searchParams.set('nb_mois', nbMois);
            url.searchParams.delete('page');
            window.location.href = url.href;
        });

        $(document).on('click', function (e) {
            if (isOpen() && !$(e.target).closest('#actuSettingsPanel, #actuSettingsBtn').length) {
                closePanel(false);
            }
        });

        $(document).on('keydown', function (e) {
            if (e.key === 'Escape' && isOpen()) {
                e.preventDefault();
                closePanel(true);
            }
        });
    }

    function initAuthorsModal() {
        var dialogEl = document.getElementById('actuAuthorsDialog');
        if (!dialogEl) {
            return;
        }

        var $dialog = $(dialogEl);
        var $status = $('#actuAuthorsStatus');
        var $countBadge = $('[data-authors-modal-count]');
        var $search = $('#actuAuthorSearch');
        var $results = $('#actuAuthorResults');
        var $selectedList = $('#actuAuthorsSelected');
        var $selectedEmpty = $('#actuAuthorsSelectedEmpty');
        var $suggestionsWrap = $('#actuSuggestionsWrap');
        var $suggestionsList = $('#actuAuthorsSuggestions');
        var $saveBtn = $('#actuAuthorsSaveBtn');

        var state = {
            auteurs: [],
            suggestions: [],
            max: DEFAULT_MAX_AUTHORS,
            loading: false,
            saving: false,
            lastTrigger: null,
            searchCache: Object.create(null),
            searchResults: [],
            highlightIndex: -1,
            debounceTimer: null,
            pendingSearch: null
        };

        function setStatus(message, type) {
            if (!message) {
                $status.prop('hidden', true).removeClass('actu-alert--error actu-alert--success').text('');
                return;
            }
            $status
                .removeClass('actu-alert--error actu-alert--success')
                .addClass(type === 'error' ? 'actu-alert--error' : (type === 'success' ? 'actu-alert--success' : ''))
                .text(message)
                .prop('hidden', false);
        }

        function hasAuthor(id) {
            id = Number(id);
            for (var i = 0; i < state.auteurs.length; i++) {
                if (Number(state.auteurs[i].id) === id) {
                    return true;
                }
            }
            return false;
        }

        function updateCounter() {
            var count = state.auteurs.length;
            $countBadge.text(count + ' / ' + state.max);
            $search.prop('disabled', state.loading || count >= state.max);
        }

        function renderSelected() {
            $selectedList.empty();
            var count = state.auteurs.length;
            $selectedEmpty.prop('hidden', count > 0);

            state.auteurs.forEach(function (auteur) {
                var $li = $('<li class="actu-author-chip"></li>').attr('data-author-id', String(auteur.id));
                $('<span></span>').text(auteur.pseudo).appendTo($li);
                $('<button type="button" class="actu-chip-remove" title="Retirer">×</button>')
                    .attr('aria-label', 'Retirer ' + auteur.pseudo)
                    .attr('data-remove-author-id', String(auteur.id))
                    .appendTo($li);
                $selectedList.append($li);
            });
            updateCounter();
        }

        function renderSuggestions() {
            $suggestionsList.empty();
            var visibleSuggestions = state.suggestions.filter(function (s) {
                return !hasAuthor(s.id);
            });
            $suggestionsWrap.prop('hidden', visibleSuggestions.length === 0);

            var limitReached = state.auteurs.length >= state.max;
            visibleSuggestions.forEach(function (s) {
                var $btn = $('<button type="button" class="actu-suggestion-chip"></button>')
                    .attr('data-suggest-id', String(s.id))
                    .attr('data-suggest-pseudo', s.pseudo)
                    .prop('disabled', limitReached);
                $('<i class="fas fa-plus" aria-hidden="true"></i>').appendTo($btn);
                $('<span></span>').text(s.pseudo).appendTo($btn);
                $suggestionsList.append($btn);
            });
        }

        function renderAll() {
            renderSelected();
            renderSuggestions();
        }

        function closeAutocomplete() {
            state.searchResults = [];
            state.highlightIndex = -1;
            $results.empty().prop('hidden', true);
            $search.attr('aria-expanded', 'false');
        }

        function renderAutocomplete(items) {
            state.searchResults = items;
            state.highlightIndex = -1;
            $results.empty();

            if (!items.length) {
                $('<li class="actu-autocomplete-empty" role="option" aria-disabled="true">Aucun auteur trouvé</li>')
                    .appendTo($results);
                $results.prop('hidden', false);
                $search.attr('aria-expanded', 'true');
                return;
            }

            items.forEach(function (item, index) {
                var id = Number(item.id);
                var label = String(item.label || item.pseudo || '');
                var already = hasAuthor(id);
                var $li = $('<li class="actu-autocomplete-option" role="option"></li>')
                    .attr('data-result-index', String(index))
                    .attr('aria-selected', 'false');
                if (already) {
                    $li.addClass('is-already');
                }
                $('<span></span>').text(label).appendTo($li);
                if (already) {
                    $('<small>Déjà suivi</small>').appendTo($li);
                }
                $results.append($li);
            });

            $results.prop('hidden', false);
            $search.attr('aria-expanded', 'true');
        }

        function addAuthor(id, pseudo) {
            id = Number(id);
            pseudo = $.trim(String(pseudo || ''));
            if (!id || id <= 0 || !pseudo) {
                return;
            }
            if (hasAuthor(id)) {
                setStatus(pseudo + ' est déjà dans votre liste.', '');
                return;
            }
            if (state.auteurs.length >= state.max) {
                setStatus('Vous avez atteint la limite de ' + state.max + ' auteurs favoris.', 'error');
                return;
            }
            setStatus('', '');
            state.auteurs.push({
                id: id,
                pseudo: pseudo,
                nom: '',
                prenom: ''
            });
            renderAll();
        }

        function removeAuthor(id) {
            id = Number(id);
            state.auteurs = state.auteurs.filter(function (a) {
                return Number(a.id) !== id;
            });
            setStatus('', '');
            renderAll();
        }

        function selectSearchItem(index) {
            var item = state.searchResults[index];
            if (!item) {
                return;
            }
            addAuthor(item.id, item.label || item.pseudo || '');
            $search.val('');
            closeAutocomplete();
            if (!$search.prop('disabled')) {
                $search.focus();
            }
        }

        function fetchListe() {
            state.loading = true;
            setStatus('Chargement de vos auteurs favoris…', '');
            updateCounter();
            $saveBtn.prop('disabled', true);

            $.getJSON(getBaseUrl() + 'Auteurfavoris/liste')
                .done(function (data) {
                    state.auteurs = $.isArray(data && data.auteurs) ? data.auteurs : [];
                    state.suggestions = $.isArray(data && data.suggestions) ? data.suggestions : [];
                    state.max = Number((data && data.max) || DEFAULT_MAX_AUTHORS);
                    setStatus('', '');
                    renderAll();
                    $saveBtn.prop('disabled', false);
                })
                .fail(function (xhr) {
                    var msg = (xhr.responseJSON && xhr.responseJSON.error) || 'Impossible de charger vos auteurs favoris.';
                    setStatus(msg, 'error');
                })
                .always(function () {
                    state.loading = false;
                    updateCounter();
                });
        }

        function openDialog(triggerEl) {
            state.lastTrigger = triggerEl || document.activeElement;
            closeAutocomplete();
            $search.val('');
            setStatus('', '');

            if (typeof dialogEl.showModal === 'function') {
                if (!dialogEl.open) {
                    dialogEl.showModal();
                }
            } else {
                dialogEl.setAttribute('open', 'open');
            }

            fetchListe();
            if (!$search.prop('disabled')) {
                $search.focus();
            }
        }

        function closeDialog() {
            closeAutocomplete();
            if (state.pendingSearch) {
                state.pendingSearch.abort();
                state.pendingSearch = null;
            }
            if (typeof dialogEl.close === 'function') {
                if (dialogEl.open) {
                    dialogEl.close();
                }
            } else {
                dialogEl.removeAttribute('open');
                if (state.lastTrigger && typeof state.lastTrigger.focus === 'function') {
                    state.lastTrigger.focus();
                }
            }
        }

        dialogEl.addEventListener('cancel', function (e) {
            if (!$results.prop('hidden')) {
                e.preventDefault();
                closeAutocomplete();
            }
        });

        dialogEl.addEventListener('close', function () {
            closeAutocomplete();
            if (state.lastTrigger && typeof state.lastTrigger.focus === 'function') {
                state.lastTrigger.focus();
            }
        });

        dialogEl.addEventListener('click', function (e) {
            if (e.target === dialogEl) {
                closeDialog();
            }
        });

        $(document).on('click', '[data-open-authors-modal]', function () {
            openDialog(this);
        });

        $dialog.on('click', '[data-close-authors-modal]', function () {
            closeDialog();
        });

        $selectedList.on('click', '[data-remove-author-id]', function () {
            var id = $(this).attr('data-remove-author-id');
            removeAuthor(id);
            var $nextBtn = $selectedList.find('[data-remove-author-id]').first();
            if ($nextBtn.length) {
                $nextBtn.focus();
            } else if (!$search.prop('disabled')) {
                $search.focus();
            }
        });

        $suggestionsList.on('click', '[data-suggest-id]', function () {
            var $btn = $(this);
            addAuthor($btn.attr('data-suggest-id'), $btn.attr('data-suggest-pseudo'));
        });

        $results.on('click', '.actu-autocomplete-option', function () {
            var index = parseInt($(this).attr('data-result-index'), 10);
            if (!isNaN(index)) {
                selectSearchItem(index);
            }
        });

        $search.on('input', function () {
            var term = $.trim($search.val() || '');
            window.clearTimeout(state.debounceTimer);
            if (state.pendingSearch) {
                state.pendingSearch.abort();
                state.pendingSearch = null;
            }
            if (term.length < 2) {
                closeAutocomplete();
                return;
            }
            if (term in state.searchCache) {
                renderAutocomplete(state.searchCache[term]);
                return;
            }

            state.debounceTimer = window.setTimeout(function () {
                state.pendingSearch = $.getJSON(getBaseUrl() + 'Getjson?data=Auteur', { term: term })
                    .done(function (data) {
                        var list = $.isArray(data) ? data : [];
                        state.searchCache[term] = list;
                        renderAutocomplete(list);
                    })
                    .fail(function (xhr, status) {
                        if (status !== 'abort') {
                            closeAutocomplete();
                        }
                    })
                    .always(function () {
                        state.pendingSearch = null;
                    });
            }, 220);
        });

        $search.on('keydown', function (e) {
            if ($results.prop('hidden') || !state.searchResults.length) {
                return;
            }
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                state.highlightIndex = (state.highlightIndex + 1) % state.searchResults.length;
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                state.highlightIndex = (state.highlightIndex - 1 + state.searchResults.length) % state.searchResults.length;
            } else if (e.key === 'Enter') {
                if (state.highlightIndex >= 0) {
                    e.preventDefault();
                    selectSearchItem(state.highlightIndex);
                }
                return;
            } else if (e.key === 'Escape') {
                e.preventDefault();
                e.stopPropagation();
                closeAutocomplete();
                return;
            } else {
                return;
            }

            $results.children('.actu-autocomplete-option').each(function (idx) {
                var active = idx === state.highlightIndex;
                $(this).toggleClass('is-highlighted', active).attr('aria-selected', active ? 'true' : 'false');
            });
        });

        $dialog.on('click', function (e) {
            if (!$(e.target).closest('.actu-autocomplete-wrap').length) {
                closeAutocomplete();
            }
        });

        $saveBtn.on('click', function () {
            if (state.saving) {
                return;
            }
            state.saving = true;
            $saveBtn.prop('disabled', true);
            setStatus('', '');

            var ids = state.auteurs.map(function (a) {
                return a.id;
            });

            $.ajax({
                url: getBaseUrl() + 'Auteurfavoris/save',
                method: 'POST',
                dataType: 'json',
                data: {
                    csrf_token: getCsrfToken(),
                    author_ids: ids
                }
            })
                .done(function (data) {
                    if (data && data.ok) {
                        var count = Number(data.count || 0);
                        $('[data-authors-count]').text('(' + count + ')');
                        closeDialog();
                        showToast('Liste d’auteurs favoris enregistrée.', 'success');
                        window.setTimeout(function () {
                            var reloadUrl = new URL(window.location.href);
                            if (String($('[data-actu-page]').attr('data-mode')) === '2') {
                                reloadUrl.searchParams.delete('page');
                            }
                            window.location.href = reloadUrl.href;
                        }, 300);
                    } else {
                        setStatus((data && data.error) || 'Erreur lors de l’enregistrement.', 'error');
                    }
                })
                .fail(function (xhr) {
                    var msg = (xhr.responseJSON && xhr.responseJSON.error) || 'Erreur lors de l’enregistrement.';
                    setStatus(msg, 'error');
                })
                .always(function () {
                    state.saving = false;
                    $saveBtn.prop('disabled', false);
                });
        });
    }

    $(function () {
        if (!$('[data-actu-page]').length) {
            return;
        }
        initSettingsPopover();
        initAuthorsModal();
    });
})(jQuery);
