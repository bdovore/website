(function ($) {
    'use strict';

    var ALL_PER_PAGE = 24;
    var MOBILE_BREAKPOINT = 860;

    function init() {
        var appEl = document.getElementById('scApp');
        if (!appEl) {
            return;
        }

        var $app = $(appEl);
        var baseUrl = $app.attr('data-base-url') || (($.bdovore && $.bdovore.URL) ? $.bdovore.URL : '/');
        var couvUrl = $app.attr('data-couv-url') || (baseUrl + 'images/couv/');

        var state = {
            activeTab: $app.attr('data-active-tab') === 'all' ? 'all' : 'series',
            activeSerieId: parseInt($app.attr('data-active-serie') || '0', 10) || 0,
            hideWishlist: $app.attr('data-hide-wishlist') === '1',
            rayon: $('input[name="sc_rayon"]:checked').val() || 'Tous',
            search: $.trim($('#scSearchInput').val() || ''),
            seriesSort: $('#scSortSeries').val() || 'nom_asc',
            allSort: $('#scSortAll').val() || 'parution_desc',
            allPage: 1,
            allTotal: 0,
            exclusionsCount: parseInt($app.attr('data-exclusions-count') || '0', 10) || 0,
            activeSerieDirty: false,
            pendingDetailReq: null,
            pendingAllReq: null,
            pendingSeriesReq: null,
            searchTimer: null,
            toastTimer: null,
            lastDialogTrigger: null
        };

        var $tabSeries = $('#scTabSeries');
        var $tabAll = $('#scTabAll');
        var $panelSeries = $('#scPanelSeries');
        var $panelAll = $('#scPanelAll');
        var $sortSeriesWrap = $('#scSortSeriesWrap');
        var $sortAllWrap = $('#scSortAllWrap');
        var $sortSeries = $('#scSortSeries');
        var $sortAll = $('#scSortAll');
        var $searchInput = $('#scSearchInput');
        var $searchClear = $('#scSearchClear');
        var $hideWishlist = $('#scHideWishlist');

        var $masterDetail = $('#scMasterDetail');
        var $seriesList = $('#scSeriesList');
        var $seriesEmpty = $('#scSeriesEmpty');
        var $seriesEmptyText = $('#scSeriesEmptyText');
        var $visibleSeriesCount = $('#scVisibleSeriesCount');

        var $detailContent = $('#scDetailContent');
        var $detailPlaceholder = $('#scDetailPlaceholder');
        var $detailCover = $('#scDetailCover');
        var $detailLink = $('#scDetailLink');
        var $detailMissingBadge = $('#scDetailMissingBadge');
        var $detailGenre = $('#scDetailGenre');
        var $detailStatus = $('#scDetailStatus');
        var $detailList = $('#scDetailList');
        var $detailEmpty = $('#scDetailEmpty');
        var $excludeSerieIdInput = $('#scExcludeSerieIdInput');
        var $excludeTomeSerieInput = $('#scExcludeTomeSerieInput');

        var $allSummaryText = $('#scAllSummaryText');
        var $allList = $('#scAllList');
        var $allEmpty = $('#scAllEmpty');
        var $allPagination = $('#scAllPagination');
        var $allPrevBtn = $('#scAllPrevBtn');
        var $allNextBtn = $('#scAllNextBtn');
        var $allPageIndicator = $('#scAllPageIndicator');

        var dialogEl = document.getElementById('scExclusionsDialog');
        var $exclusionsBtn = $('#scExclusionsBtn');
        var $exclusionsList = $('#scExclusionsList');
        var $exclusionsEmpty = $('#scExclusionsEmpty');
        var $exclusionsStatus = $('#scExclusionsStatus');

        function getCsrfToken() {
            var tokenEl = appEl.querySelector('input[name="csrf_token"]');
            if (tokenEl && tokenEl.value) {
                return tokenEl.value;
            }
            return ($.bdovore && $.bdovore.CSRF) ? $.bdovore.CSRF : '';
        }

        function formatNumber(n) {
            return String(Math.max(0, parseInt(n, 10) || 0)).replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
        }

        function formatDateFr(rawDate) {
            if (!rawDate) {
                return '';
            }
            var d = String(rawDate).slice(0, 10);
            if (!/^\d{4}-\d{2}-\d{2}$/.test(d) || d === '0000-00-00') {
                return '';
            }
            return d.slice(8, 10) + '/' + d.slice(5, 7) + '/' + d.slice(0, 4);
        }

        function isFutureDate(rawDate) {
            if (!rawDate) {
                return false;
            }
            var d = String(rawDate).slice(0, 10);
            if (!/^\d{4}-\d{2}-\d{2}$/.test(d) || d === '0000-00-00') {
                return false;
            }
            var now = new Date();
            var today = now.getFullYear() + '-' +
                String(now.getMonth() + 1).padStart(2, '0') + '-' +
                String(now.getDate()).padStart(2, '0');
            return d > today;
        }

        function setExclusionsCount(count) {
            state.exclusionsCount = Math.max(0, parseInt(count, 10) || 0);
            $('[data-sc-exclusions-count]').text('(' + state.exclusionsCount + ')');
        }

        function syncExclusionsCount() {
            $.getJSON(baseUrl + 'getjson', { data: 'ListExclusion' })
                .done(function (data) {
                    if ($.isArray(data)) {
                        setExclusionsCount(data.length);
                    }
                });
        }

        function updateHeaderTotals() {
            var $items = $seriesList.children('.sc-series-item');
            var totalSeries = $items.length;
            var totalMissing = 0;
            $items.each(function () {
                totalMissing += parseInt($(this).attr('data-nb-album') || '0', 10) || 0;
            });

            $('[data-sc-series-count]').text(formatNumber(totalSeries));
            $('[data-sc-series-label]').text(totalSeries > 1 ? 'séries' : 'série');
            $('[data-sc-missing-count]').text(formatNumber(totalMissing));
            $('[data-sc-missing-label]').text(totalMissing > 1 ? 'albums manquants' : 'album manquant');
        }

        function syncHistoryUrl() {
            if (!window.history || typeof window.history.replaceState !== 'function') {
                return;
            }
            var url = new URL(window.location.href);
            url.searchParams.delete('flg_achat');
            if (state.activeTab === 'all') {
                url.searchParams.set('tab', 'all');
                url.searchParams.delete('lstSerie');
            } else {
                url.searchParams.delete('tab');
                if (state.activeSerieId > 0) {
                    url.searchParams.set('lstSerie', String(state.activeSerieId));
                } else {
                    url.searchParams.delete('lstSerie');
                }
            }
            if (state.hideWishlist) {
                url.searchParams.set('hide_wishlist', '1');
            } else {
                url.searchParams.delete('hide_wishlist');
            }
            if (state.rayon && state.rayon !== 'Tous') {
                url.searchParams.set('rayon', state.rayon);
            } else {
                url.searchParams.delete('rayon');
            }
            if (state.search) {
                url.searchParams.set('q', state.search);
            } else {
                url.searchParams.delete('q');
            }
            window.history.replaceState(null, '', url.pathname + url.search);
        }

        function showToast(message, type, undoCallback) {
            window.clearTimeout(state.toastTimer);
            $('.collec-toast.sc-toast').remove();

            var $toast = $('<div class="collec-toast sc-toast" role="status"></div>');
            if (type === 'success') {
                $toast.addClass('collec-toast--success');
            } else if (type === 'error') {
                $toast.addClass('collec-toast--error');
            }

            $('<span></span>').text(message).appendTo($toast);

            if (typeof undoCallback === 'function') {
                $('<button type="button" class="sc-toast-undo">Annuler</button>')
                    .on('click', function () {
                        window.clearTimeout(state.toastTimer);
                        $toast.remove();
                        undoCallback();
                    })
                    .appendTo($toast);
            }

            $toast.appendTo('body');
            state.toastTimer = window.setTimeout(function () {
                $toast.fadeOut(180, function () {
                    $toast.remove();
                });
            }, undoCallback ? 5500 : 3000);
        }

        function showConfirm(message) {
            if (window.bdovoreModal && typeof window.bdovoreModal.confirm === 'function') {
                return window.bdovoreModal.confirm({ message: message });
            }
            var def = $.Deferred();
            if (window.confirm(message)) {
                def.resolve();
            } else {
                def.reject();
            }
            return def.promise();
        }

        function postMutation(url, extraData) {
            var payload = $.extend({ csrf_token: getCsrfToken() }, extraData || {});
            return $.ajax({
                url: url,
                method: 'POST',
                dataType: 'json',
                data: payload
            });
        }

        function extractErrorMessage(xhr, fallback) {
            if (xhr && xhr.responseJSON && xhr.responseJSON.error) {
                return xhr.responseJSON.error;
            }
            return fallback || 'Une erreur est survenue. Veuillez réessayer.';
        }

        function buildAlbumCard(album, showSeriesName) {
            var idTome = parseInt(album.ID_TOME || '0', 10) || 0;
            var idEdition = parseInt(album.ID_EDITION || '0', 10) || 0;
            var idSerie = parseInt(album.ID_SERIE || state.activeSerieId || '0', 10) || 0;
            var titre = String(album.TITRE_TOME || album.TITRE || '');
            var numTome = album.NUM_TOME !== undefined && album.NUM_TOME !== null ? String(album.NUM_TOME) : '';
            var nomSerie = String(album.NOM_SERIE || '');
            var imgCouv = album.IMG_COUV ? String(album.IMG_COUV) : 'default.png';
            var parutionRaw = album.DTE_PARUTION || '';
            var formattedDate = formatDateFr(parutionRaw);
            var upcoming = isFutureDate(parutionRaw);
            var isCoffret = parseInt(album.FLG_TYPE_TOME || '0', 10) === 1;
            var isIntegrale = String(album.FLG_INT_TOME || '') === 'O';

            var albumUrl = baseUrl + 'Album?id_tome=' + idTome + (idEdition > 0 ? '&id_edition=' + idEdition : '');
            var displayTitle = (numTome !== '' ? 'T' + numTome + ' · ' : '') + titre;

            var $card = $('<article class="collec-album-card sc-album-card"></article>')
                .attr('data-id-tome', String(idTome))
                .attr('data-id-edition', String(idEdition))
                .attr('data-id-serie', String(idSerie));

            var $coverWrap = $('<div class="collec-album-cover-wrap"></div>');
            var $coverLink = $('<a class="fancybox fancybox.iframe {width:600,height:600} collec-album-cover-link"></a>')
                .attr('href', albumUrl)
                .attr('title', displayTitle);
            $('<img class="collec-album-cover" loading="lazy" />')
                .attr('src', couvUrl + imgCouv)
                .attr('alt', displayTitle || 'Couverture album')
                .appendTo($coverLink);
            $coverWrap.append($coverLink).appendTo($card);

            var $info = $('<div class="collec-album-info"></div>');
            var $titleEl = $('<h3 class="collec-album-title"></h3>');
            $('<a class="fancybox fancybox.iframe {width:600,height:600}"></a>')
                .attr('href', albumUrl)
                .attr('title', titre)
                .text(displayTitle)
                .appendTo($titleEl);
            $info.append($titleEl);

            if (showSeriesName && nomSerie !== '') {
                var $serieLine = $('<div class="collec-album-series"></div>');
                $('<a></a>')
                    .attr('href', baseUrl + 'Seriebd?id_serie=' + idSerie)
                    .text(nomSerie)
                    .appendTo($serieLine);
                $info.append($serieLine);
            }

            if (formattedDate !== '') {
                var $meta = $('<div class="collec-album-meta"></div>');
                $('<i class="far fa-calendar-alt" aria-hidden="true"></i>').appendTo($meta);
                $meta.append(document.createTextNode(' ' + formattedDate));
                $info.append($meta);
            }

            var $badges = $('<div class="collec-album-badges"></div>');
            if (upcoming) {
                $('<span class="collec-badge collec-badge--upcoming"><i class="far fa-clock" aria-hidden="true"></i> À paraître</span>').appendTo($badges);
            }
            if (isCoffret) {
                $('<span class="collec-badge collec-badge--wine">Coffret</span>').appendTo($badges);
            } else if (isIntegrale) {
                $('<span class="collec-badge collec-badge--wine">Intégrale</span>').appendTo($badges);
            }
            $info.append($badges);
            $card.append($info);

            var $actions = $('<div class="collec-album-actions sc-card-actions"></div>');
            $('<button type="button" class="collec-card-action collec-card-action--primary js-sc-own" title="Ajouter à ma collection"><i class="fas fa-check" aria-hidden="true"></i><span>J\'ai</span></button>').appendTo($actions);
            $('<button type="button" class="collec-card-action js-sc-wish" title="Ajouter à ma wishlist"><i class="far fa-heart" aria-hidden="true"></i><span>Je veux</span></button>').appendTo($actions);
            $('<button type="button" class="collec-card-action collec-card-action--danger js-sc-ignore-tome" title="Ignorer ce tome"><i class="fas fa-ban" aria-hidden="true"></i><span class="collec-sr-only">Ignorer ce tome</span></button>').appendTo($actions);
            $card.append($actions);

            return $card;
        }

        function refreshDetailHeaderFromItem($item, actualCount) {
            if (!$item || !$item.length) {
                $detailContent.prop('hidden', true);
                $detailPlaceholder.prop('hidden', false);
                return;
            }
            var idSerie = parseInt($item.attr('data-id-serie') || '0', 10) || 0;
            var nom = $item.attr('data-nom') || '';
            var couv = $item.attr('data-couv') || 'default.png';
            var origine = $item.attr('data-origine') || '';
            var genre = $item.attr('data-genre') || '';
            var serieUrl = $item.attr('data-serie-url') || (baseUrl + 'Seriebd?id_serie=' + idSerie);
            var nb = typeof actualCount === 'number'
                ? actualCount
                : (parseInt($item.attr('data-nb-album') || '0', 10) || 0);

            $detailCover.attr('src', couvUrl + couv).attr('alt', nom);
            $detailLink.attr('href', serieUrl).text(nom);
            $detailMissingBadge.text(nb + (nb > 1 ? ' manquants' : ' manquant'));
            var meta = [];
            if (origine) {
                meta.push(origine);
            }
            if (genre) {
                meta.push(genre);
            }
            $detailGenre.text(meta.join(' · '));
            $excludeSerieIdInput.val(String(idSerie));
            $excludeTomeSerieInput.val(String(idSerie));

            $detailContent.prop('hidden', false);
            $detailPlaceholder.prop('hidden', true);
        }

        function updateSerieItemCount(idSerie, newCount) {
            var $item = $seriesList.children('.sc-series-item[data-id-serie="' + idSerie + '"]');
            if (!$item.length) {
                return;
            }
            newCount = Math.max(0, newCount);
            if (newCount === 0) {
                $item.remove();
                filterAndSortSeries(false);
                if (state.activeSerieId === idSerie) {
                    var $next = $seriesList.children('.sc-series-item:not([hidden])').first();
                    if ($next.length) {
                        selectSerie(parseInt($next.attr('data-id-serie'), 10), false);
                    } else {
                        state.activeSerieId = 0;
                        refreshDetailHeaderFromItem(null);
                        $detailList.empty();
                        $detailEmpty.prop('hidden', true);
                        $masterDetail.removeClass('is-mobile-detail');
                        syncHistoryUrl();
                    }
                }
            } else {
                $item.attr('data-nb-album', String(newCount));
                $item.find('[data-serie-badge]')
                    .text(String(newCount))
                    .attr('title', newCount + (newCount > 1 ? ' albums manquants' : ' album manquant'));
                if (state.activeSerieId === idSerie) {
                    $detailMissingBadge.text(newCount + (newCount > 1 ? ' manquants' : ' manquant'));
                }
                if (state.seriesSort !== 'nom_asc') {
                    filterAndSortSeries(false);
                }
            }
            updateHeaderTotals();
        }

        function loadSeriesDetail(idSerie) {
            state.activeSerieDirty = false;
            if (!idSerie) {
                $detailList.empty();
                refreshDetailHeaderFromItem(null);
                return;
            }
            if (state.pendingDetailReq) {
                state.pendingDetailReq.abort();
                state.pendingDetailReq = null;
            }

            $detailStatus.text('Chargement des albums manquants…').prop('hidden', false);
            $detailList.addClass('is-loading');

            state.pendingDetailReq = $.getJSON(baseUrl + 'getjson', {
                data: 'Albummanquant',
                id_serie: idSerie,
                includeAchat: state.hideWishlist ? 0 : 1
            })
                .done(function (res) {
                    var rows = $.isArray(res && res.data) ? res.data : [];
                    $detailList.empty();
                    if (rows.length > 0) {
                        rows.forEach(function (album) {
                            $detailList.append(buildAlbumCard(album, false));
                        });
                        $detailEmpty.prop('hidden', true);
                    } else {
                        $detailEmpty.prop('hidden', false);
                    }
                    var $item = $seriesList.children('.sc-series-item[data-id-serie="' + idSerie + '"]');
                    if ($item.length) {
                        $item.attr('data-nb-album', String(rows.length));
                        $item.find('[data-serie-badge]').text(String(rows.length));
                        refreshDetailHeaderFromItem($item, rows.length);
                    }
                    updateHeaderTotals();
                })
                .fail(function (xhr, status) {
                    if (status !== 'abort') {
                        showToast('Impossible de charger les albums de cette série.', 'error');
                    }
                })
                .always(function () {
                    state.pendingDetailReq = null;
                    $detailStatus.prop('hidden', true).text('');
                    $detailList.removeClass('is-loading');
                });
        }

        function selectSerie(idSerie, enterMobileDetail) {
            idSerie = parseInt(idSerie || '0', 10) || 0;
            state.activeSerieId = idSerie;
            $seriesList.children('.sc-series-item').each(function () {
                var isCurrent = parseInt($(this).attr('data-id-serie') || '0', 10) === idSerie;
                $(this)
                    .toggleClass('is-active', isCurrent)
                    .attr('aria-current', isCurrent ? 'true' : 'false');
            });

            var $activeItem = $seriesList.children('.sc-series-item[data-id-serie="' + idSerie + '"]');
            refreshDetailHeaderFromItem($activeItem);
            syncHistoryUrl();
            loadSeriesDetail(idSerie);

            if (enterMobileDetail && window.innerWidth <= MOBILE_BREAKPOINT) {
                $masterDetail.addClass('is-mobile-detail');
                var detailTop = $detailContent.offset();
                if (detailTop) {
                    window.scrollTo({ top: Math.max(0, detailTop.top - 12), behavior: 'smooth' });
                }
            }
        }

        function filterAndSortSeries(autoSelectFallback) {
            var items = $seriesList.children('.sc-series-item').get();
            var term = state.search.toLowerCase();
            var rayon = state.rayon;
            var sort = state.seriesSort;

            items.sort(function (a, b) {
                var nomA = (a.getAttribute('data-nom') || '').toLowerCase();
                var nomB = (b.getAttribute('data-nom') || '').toLowerCase();
                var nbA = parseInt(a.getAttribute('data-nb-album') || '0', 10) || 0;
                var nbB = parseInt(b.getAttribute('data-nb-album') || '0', 10) || 0;

                if (sort === 'missing_desc') {
                    return nbB - nbA || nomA.localeCompare(nomB, 'fr');
                }
                if (sort === 'missing_asc') {
                    return nbA - nbB || nomA.localeCompare(nomB, 'fr');
                }
                return nomA.localeCompare(nomB, 'fr');
            });

            var visibleCount = 0;
            var firstVisibleId = 0;
            var activeStillVisible = false;
            var frag = document.createDocumentFragment();

            for (var i = 0; i < items.length; i++) {
                var el = items[i];
                var elId = parseInt(el.getAttribute('data-id-serie') || '0', 10) || 0;
                var elNom = (el.getAttribute('data-nom') || '').toLowerCase();
                var elOrigine = el.getAttribute('data-origine') || '';
                var elGenre = (el.getAttribute('data-genre') || '').toLowerCase();

                var matchesRayon = (rayon === 'Tous' || elOrigine === rayon);
                var matchesSearch = (term === '' || elNom.indexOf(term) !== -1 || elGenre.indexOf(term) !== -1);
                var visible = matchesRayon && matchesSearch;

                el.hidden = !visible;
                if (visible) {
                    visibleCount++;
                    if (firstVisibleId === 0) {
                        firstVisibleId = elId;
                    }
                    if (elId === state.activeSerieId) {
                        activeStillVisible = true;
                    }
                }
                frag.appendChild(el);
            }

            $seriesList[0].appendChild(frag);
            $visibleSeriesCount.text(String(visibleCount));

            if (visibleCount === 0) {
                $seriesEmptyText.text(
                    items.length === 0
                        ? 'Félicitations ! Aucune série à compléter pour le moment.'
                        : 'Aucune série ne correspond aux filtres sélectionnés.'
                );
                $seriesEmpty.prop('hidden', false);
            } else {
                $seriesEmpty.prop('hidden', true);
            }

            if (autoSelectFallback && state.activeTab === 'series') {
                if (!activeStillVisible && firstVisibleId > 0) {
                    selectSerie(firstVisibleId, false);
                } else if (visibleCount === 0) {
                    state.activeSerieId = 0;
                    refreshDetailHeaderFromItem(null);
                }
            }
        }

        function reloadSeriesListFromServer() {
            if (state.pendingSeriesReq) {
                state.pendingSeriesReq.abort();
                state.pendingSeriesReq = null;
            }

            state.pendingSeriesReq = $.getJSON(baseUrl + 'getjson', {
                data: 'Albummanquant',
                includeAchat: state.hideWishlist ? 0 : 1
            })
                .done(function (res) {
                    var rows = $.isArray(res && res.data) ? res.data : [];
                    $seriesList.empty();

                    rows.forEach(function (serie) {
                        var sId = parseInt(serie.ID_SERIE || '0', 10) || 0;
                        var sName = String(serie.NOM_SERIE || '');
                        var sNb = parseInt(serie.nb_album || '0', 10) || 0;
                        var sCouv = serie.IMG_COUV_SERIE ? String(serie.IMG_COUV_SERIE) : 'default.png';
                        var sRayon = String(serie.ORIGINE || '');
                        var sGenre = String(serie.NOM_GENRE || '');
                        var sUrl = baseUrl + 'Seriebd?id_serie=' + sId;

                        var $btn = $('<button type="button" role="listitem" class="sc-series-item"></button>')
                            .attr('data-id-serie', String(sId))
                            .attr('data-nom', sName)
                            .attr('data-origine', sRayon)
                            .attr('data-genre', sGenre)
                            .attr('data-nb-album', String(sNb))
                            .attr('data-couv', sCouv)
                            .attr('data-serie-url', sUrl);

                        $('<img alt="" class="sc-series-thumb" loading="lazy" />')
                            .attr('src', couvUrl + sCouv)
                            .appendTo($btn);

                        var $meta = $('<span class="sc-series-meta"></span>');
                        $('<span class="sc-series-name"></span>').text(sName).appendTo($meta);
                        if (sRayon || sGenre) {
                            $('<span class="sc-series-sub"></span>')
                                .text([sRayon, sGenre].filter(Boolean).join(' · '))
                                .appendTo($meta);
                        }
                        $btn.append($meta);

                        $('<span class="collec-badge collec-badge--wine sc-series-count"></span>')
                            .attr('data-serie-badge', String(sId))
                            .attr('title', sNb + (sNb > 1 ? ' albums manquants' : ' album manquant'))
                            .text(String(sNb))
                            .appendTo($btn);

                        $seriesList.append($btn);
                    });

                    filterAndSortSeries(false);
                    updateHeaderTotals();

                    if (state.activeTab === 'series') {
                        var $stillPresent = $seriesList.children('.sc-series-item[data-id-serie="' + state.activeSerieId + '"]:not([hidden])');
                        if ($stillPresent.length) {
                            selectSerie(state.activeSerieId, false);
                        } else {
                            var $first = $seriesList.children('.sc-series-item:not([hidden])').first();
                            if ($first.length) {
                                selectSerie(parseInt($first.attr('data-id-serie'), 10), false);
                            } else {
                                state.activeSerieId = 0;
                                refreshDetailHeaderFromItem(null);
                                $detailList.empty();
                                syncHistoryUrl();
                            }
                        }
                    }
                })
                .fail(function (xhr, status) {
                    if (status !== 'abort') {
                        showToast('Impossible d’actualiser la liste des séries.', 'error');
                    }
                })
                .always(function () {
                    state.pendingSeriesReq = null;
                });
        }

        function loadAllMissing() {
            if (state.pendingAllReq) {
                state.pendingAllReq.abort();
                state.pendingAllReq = null;
            }

            $allSummaryText.text('Chargement des albums manquants…');
            $allList.addClass('is-loading');

            state.pendingAllReq = $.getJSON(baseUrl + 'getjson', {
                data: 'Albummanquant',
                mode: 'all',
                includeAchat: state.hideWishlist ? 0 : 1,
                rayon: state.rayon === 'Tous' ? '' : state.rayon,
                term: state.search,
                sort: state.allSort,
                page: state.allPage,
                length: ALL_PER_PAGE
            })
                .done(function (res) {
                    var rows = $.isArray(res && res.data) ? res.data : [];
                    var total = parseInt((res && res.nbmanquant) || '0', 10) || 0;
                    state.allTotal = total;

                    $allList.empty();
                    if (rows.length > 0) {
                        rows.forEach(function (album) {
                            $allList.append(buildAlbumCard(album, true));
                        });
                        $allEmpty.prop('hidden', true);
                    } else {
                        $allEmpty.prop('hidden', false);
                    }

                    $allSummaryText.text(
                        formatNumber(total) + (total > 1 ? ' albums manquants' : ' album manquant')
                    );

                    var totalPages = Math.max(1, Math.ceil(total / ALL_PER_PAGE));
                    if (total > ALL_PER_PAGE) {
                        $allPagination.prop('hidden', false);
                        $allPageIndicator.text('Page ' + state.allPage + ' / ' + totalPages);
                        $allPrevBtn.prop('disabled', state.allPage <= 1);
                        $allNextBtn.prop('disabled', state.allPage >= totalPages);
                    } else {
                        $allPagination.prop('hidden', true);
                    }
                })
                .fail(function (xhr, status) {
                    if (status !== 'abort') {
                        $allSummaryText.text('Impossible de charger les albums manquants.');
                        showToast('Erreur lors du chargement des albums manquants.', 'error');
                    }
                })
                .always(function () {
                    state.pendingAllReq = null;
                    $allList.removeClass('is-loading');
                });
        }

        function switchTab(nextTab) {
            if (nextTab !== 'all') {
                nextTab = 'series';
            }
            state.activeTab = nextTab;

            var isSeries = nextTab === 'series';
            $tabSeries
                .toggleClass('is-active', isSeries)
                .attr('aria-selected', isSeries ? 'true' : 'false')
                .attr('tabindex', isSeries ? '0' : '-1');
            $tabAll
                .toggleClass('is-active', !isSeries)
                .attr('aria-selected', !isSeries ? 'true' : 'false')
                .attr('tabindex', !isSeries ? '0' : '-1');

            $panelSeries.prop('hidden', !isSeries);
            $panelAll.prop('hidden', isSeries);
            $sortSeriesWrap.prop('hidden', !isSeries);
            $sortAllWrap.prop('hidden', isSeries);

            syncHistoryUrl();

            if (isSeries) {
                filterAndSortSeries(true);
                if (state.activeSerieDirty && state.activeSerieId > 0) {
                    state.activeSerieDirty = false;
                    loadSeriesDetail(state.activeSerieId);
                }
            } else {
                loadAllMissing();
            }
        }

        // --- Événements onglets & navigation clavier ---
        $tabSeries.on('click', function () {
            if (state.activeTab !== 'series') {
                switchTab('series');
            }
        });

        $tabAll.on('click', function () {
            if (state.activeTab !== 'all') {
                state.allPage = 1;
                switchTab('all');
            }
        });

        $('.sc-tabs').on('keydown', '[role="tab"]', function (e) {
            var tabs = [$tabSeries[0], $tabAll[0]];
            var idx = tabs.indexOf(this);
            if (idx === -1) {
                return;
            }
            if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') {
                e.preventDefault();
                var nextIdx = (idx + (e.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length;
                tabs[nextIdx].focus();
            } else if (e.key === 'Home') {
                e.preventDefault();
                tabs[0].focus();
            } else if (e.key === 'End') {
                e.preventDefault();
                tabs[tabs.length - 1].focus();
            }
        });

        // --- Filtres & Tri ---
        $('input[name="sc_rayon"]').on('change', function () {
            state.rayon = $(this).val() || 'Tous';
            syncHistoryUrl();
            if (state.activeTab === 'series') {
                filterAndSortSeries(true);
            } else {
                state.allPage = 1;
                loadAllMissing();
            }
        });

        $searchInput.on('input', function () {
            state.search = $.trim($searchInput.val() || '');
            $searchClear.prop('hidden', state.search === '');
            syncHistoryUrl();
            if (state.activeTab === 'series') {
                filterAndSortSeries(true);
            } else {
                window.clearTimeout(state.searchTimer);
                state.searchTimer = window.setTimeout(function () {
                    state.allPage = 1;
                    loadAllMissing();
                }, 240);
            }
        });

        $searchClear.on('click', function () {
            $searchInput.val('');
            state.search = '';
            $searchClear.prop('hidden', true);
            syncHistoryUrl();
            if (state.activeTab === 'series') {
                filterAndSortSeries(true);
            } else {
                state.allPage = 1;
                loadAllMissing();
            }
            $searchInput.focus();
        });

        $hideWishlist.on('change', function () {
            state.hideWishlist = $hideWishlist.is(':checked');
            syncHistoryUrl();
            reloadSeriesListFromServer();
            if (state.activeTab === 'all') {
                state.allPage = 1;
                loadAllMissing();
            }
        });

        $sortSeries.on('change', function () {
            state.seriesSort = $sortSeries.val() || 'nom_asc';
            filterAndSortSeries(false);
        });

        $sortAll.on('change', function () {
            state.allSort = $sortAll.val() || 'parution_desc';
            state.allPage = 1;
            loadAllMissing();
        });

        // --- Maître-détail & pagination Tous les manquants ---
        $seriesList.on('click', '.sc-series-item', function () {
            var idSerie = parseInt($(this).attr('data-id-serie') || '0', 10) || 0;
            if (idSerie > 0) {
                selectSerie(idSerie, true);
            }
        });

        $('#scMobileBackBtn').on('click', function () {
            $masterDetail.removeClass('is-mobile-detail');
        });

        $allPrevBtn.on('click', function () {
            if (state.allPage > 1) {
                state.allPage--;
                loadAllMissing();
            }
        });

        $allNextBtn.on('click', function () {
            var totalPages = Math.max(1, Math.ceil(state.allTotal / ALL_PER_PAGE));
            if (state.allPage < totalPages) {
                state.allPage++;
                loadAllMissing();
            }
        });

        // --- Actions directes sur les albums (J'ai, Je veux, Ignorer ce tome) ---
        function removeAlbumCardSmoothly($card, idSerie, afterRemove) {
            $card.addClass('is-removing');
            window.setTimeout(function () {
                $card.remove();
                if (state.activeTab === 'series' && idSerie === state.activeSerieId) {
                    var remaining = $detailList.children('.sc-album-card').length;
                    $detailEmpty.prop('hidden', remaining > 0);
                    updateSerieItemCount(idSerie, remaining);
                } else {
                    if (idSerie === state.activeSerieId) {
                        state.activeSerieDirty = true;
                    }
                    var $item = $seriesList.children('.sc-series-item[data-id-serie="' + idSerie + '"]');
                    if ($item.length) {
                        var currentNb = parseInt($item.attr('data-nb-album') || '0', 10) || 0;
                        updateSerieItemCount(idSerie, Math.max(0, currentNb - 1));
                    }
                    if (state.activeTab === 'all') {
                        state.allTotal = Math.max(0, state.allTotal - 1);
                        $allSummaryText.text(
                            formatNumber(state.allTotal) + (state.allTotal > 1 ? ' albums manquants' : ' album manquant')
                        );
                        if ($allList.children('.sc-album-card').length === 0) {
                            if (state.allPage > 1) {
                                state.allPage--;
                            }
                            loadAllMissing();
                        }
                    }
                }
                if (typeof afterRemove === 'function') {
                    afterRemove();
                }
            }, 190);
        }

        $app.on('click', '.js-sc-own, .js-sc-wish', function () {
            var $btn = $(this);
            var $card = $btn.closest('.sc-album-card');
            var idEdition = parseInt($card.attr('data-id-edition') || '0', 10) || 0;
            var idTome = parseInt($card.attr('data-id-tome') || '0', 10) || 0;
            var idSerie = parseInt($card.attr('data-id-serie') || '0', 10) || 0;
            var isWish = $btn.hasClass('js-sc-wish');
            var flgAchat = isWish ? 'O' : 'N';

            if (!idEdition) {
                showToast('Édition introuvable pour cet album.', 'error');
                return;
            }

            $card.find('button').prop('disabled', true);

            postMutation(baseUrl + 'macollection/majcollection?api_version=2', {
                id_edition: idEdition,
                id_tome: idTome,
                flg_achat: flgAchat
            })
                .done(function (res) {
                    if (res && res.error === '') {
                        if (!isWish || state.hideWishlist) {
                            removeAlbumCardSmoothly($card, idSerie, function () {
                                showToast(isWish ? 'Ajouté à votre wishlist.' : 'Ajouté à votre collection.', 'success');
                            });
                        } else {
                            $card.find('button').prop('disabled', false);
                            $btn.prop('disabled', true).html('<i class="fas fa-heart" aria-hidden="true"></i><span>Wishlist</span>');
                            showToast('Ajouté à votre wishlist.', 'success');
                        }
                    } else {
                        $card.find('button').prop('disabled', false);
                        showToast((res && res.error) || 'Impossible de mettre à jour votre collection.', 'error');
                    }
                })
                .fail(function (xhr) {
                    $card.find('button').prop('disabled', false);
                    showToast(extractErrorMessage(xhr), 'error');
                });
        });

        $app.on('click', '.js-sc-ignore-tome', function () {
            var $btn = $(this);
            var $card = $btn.closest('.sc-album-card');
            var idTome = parseInt($card.attr('data-id-tome') || '0', 10) || 0;
            var idSerie = parseInt($card.attr('data-id-serie') || '0', 10) || 0;
            if (!idTome || !idSerie) {
                return;
            }

            $card.find('button').prop('disabled', true);

            postMutation(baseUrl + 'macollection/excludealbum?id_serie=' + idSerie + '&id_tome=' + idTome)
                .done(function () {
                    setExclusionsCount(state.exclusionsCount + 1);
                    syncExclusionsCount();
                    removeAlbumCardSmoothly($card, idSerie, function () {
                        showToast('Tome ignoré des albums manquants.', 'success', function () {
                            postMutation(baseUrl + 'macollection/includealbum?id_serie=' + idSerie + '&id_tome=' + idTome)
                                .done(function () {
                                    setExclusionsCount(Math.max(0, state.exclusionsCount - 1));
                                    syncExclusionsCount();
                                    reloadSeriesListFromServer();
                                    if (state.activeTab === 'all') {
                                        loadAllMissing();
                                    }
                                    showToast('Tome rétabli dans les manquants.', 'success');
                                })
                                .fail(function (xhr) {
                                    showToast(extractErrorMessage(xhr), 'error');
                                });
                        });
                    });
                })
                .fail(function (xhr) {
                    $card.find('button').prop('disabled', false);
                    showToast(extractErrorMessage(xhr), 'error');
                });
        });

        // --- Ignorer une série complète ---
        $('#scExcludeSerieForm').on('submit', function (e) {
            e.preventDefault();
            var idSerie = parseInt($excludeSerieIdInput.val() || state.activeSerieId || '0', 10) || 0;
            if (!idSerie) {
                return;
            }
            var serieName = $detailLink.text() || 'cette série';

            showConfirm('Ignorer « ' + serieName + ' » des séries à compléter ?').done(function () {
                postMutation(baseUrl + 'macollection/excludeserie?id_serie=' + idSerie)
                    .done(function () {
                        setExclusionsCount(state.exclusionsCount + 1);
                        syncExclusionsCount();
                        $seriesList.children('.sc-series-item[data-id-serie="' + idSerie + '"]').remove();
                        filterAndSortSeries(false);
                        updateHeaderTotals();

                        var $next = $seriesList.children('.sc-series-item:not([hidden])').first();
                        if ($next.length) {
                            selectSerie(parseInt($next.attr('data-id-serie'), 10), false);
                        } else {
                            state.activeSerieId = 0;
                            refreshDetailHeaderFromItem(null);
                            $detailList.empty();
                            $masterDetail.removeClass('is-mobile-detail');
                            syncHistoryUrl();
                        }
                        showToast('Série ignorée.', 'success');
                    })
                    .fail(function (xhr) {
                        showToast(extractErrorMessage(xhr), 'error');
                    });
            });
        });

        // --- Modale Exclusions (native <dialog> + fallback light-dismiss Safari) ---
        function setExclusionsStatus(msg, isError) {
            if (!msg) {
                $exclusionsStatus.prop('hidden', true).removeClass('sc-alert--error').text('');
                return;
            }
            $exclusionsStatus.toggleClass('sc-alert--error', !!isError).text(msg).prop('hidden', false);
        }

        function renderExclusions(items) {
            $exclusionsList.empty();
            setExclusionsCount(items.length);

            if (!items.length) {
                $exclusionsEmpty.prop('hidden', false);
                return;
            }
            $exclusionsEmpty.prop('hidden', true);

            items.forEach(function (entry) {
                var idSerie = parseInt(entry.ID_SERIE || '0', 10) || 0;
                var nomSerie = String(entry.NOM_SERIE || ('Série #' + idSerie));
                var isWholeSerie = String(entry.SOURCE || '') === 'serie';

                var $item = $('<div class="sc-exclu-item"></div>')
                    .attr('data-exclu-serie', String(idSerie));

                var $row = $('<div class="sc-exclu-row"></div>');
                var $info = $('<div class="sc-exclu-info"></div>');
                $('<span class="sc-exclu-name"></span>').text(nomSerie).appendTo($info);
                $('<span class="collec-badge"></span>')
                    .addClass(isWholeSerie ? 'collec-badge--wine' : 'collec-badge--muted')
                    .text(isWholeSerie ? 'Série complète ignorée' : 'Tomes ignorés')
                    .appendTo($info);
                $row.append($info);

                var $actions = $('<div class="sc-exclu-actions"></div>');
                if (!isWholeSerie) {
                    $('<button type="button" class="collec-btn collec-btn--sm js-sc-toggle-exclu-tomes" aria-expanded="false">Voir les tomes</button>')
                        .appendTo($actions);
                }
                $('<button type="button" class="collec-btn collec-btn--secondary collec-btn--sm js-sc-restore-serie"></button>')
                    .text(isWholeSerie ? 'Rétablir' : 'Tout rétablir')
                    .appendTo($actions);
                $row.append($actions);
                $item.append($row);

                if (!isWholeSerie) {
                    $('<div class="sc-exclu-tomes" hidden></div>').appendTo($item);
                }

                $exclusionsList.append($item);
            });
        }

        function loadExclusionsList() {
            setExclusionsStatus('Chargement des exclusions…', false);
            $exclusionsList.empty();
            $exclusionsEmpty.prop('hidden', true);

            $.getJSON(baseUrl + 'getjson', { data: 'ListExclusion' })
                .done(function (data) {
                    setExclusionsStatus('', false);
                    renderExclusions($.isArray(data) ? data : []);
                })
                .fail(function () {
                    setExclusionsStatus('Impossible de charger la liste des exclusions.', true);
                });
        }

        function openExclusionsDialog(triggerEl) {
            if (!dialogEl) {
                return;
            }
            state.lastDialogTrigger = triggerEl || document.activeElement;
            if (typeof dialogEl.showModal === 'function') {
                if (!dialogEl.open) {
                    dialogEl.showModal();
                }
            } else {
                dialogEl.setAttribute('open', 'open');
            }
            loadExclusionsList();
        }

        function closeExclusionsDialog() {
            if (!dialogEl) {
                return;
            }
            if (typeof dialogEl.close === 'function') {
                if (dialogEl.open) {
                    dialogEl.close();
                }
            } else {
                dialogEl.removeAttribute('open');
                if (state.lastDialogTrigger && typeof state.lastDialogTrigger.focus === 'function') {
                    state.lastDialogTrigger.focus();
                }
            }
        }

        if (dialogEl) {
            if (!('closedBy' in HTMLDialogElement.prototype)) {
                var outsideDialog = function (e) {
                    var r = dialogEl.getBoundingClientRect();
                    return e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom;
                };
                var pressedOutside = false;
                dialogEl.addEventListener('pointerdown', function (e) {
                    pressedOutside = outsideDialog(e);
                });
                dialogEl.addEventListener('pointerup', function (e) {
                    if (pressedOutside && outsideDialog(e)) {
                        dialogEl.close();
                    }
                    pressedOutside = false;
                });
            }

            dialogEl.addEventListener('close', function () {
                if (state.lastDialogTrigger && typeof state.lastDialogTrigger.focus === 'function') {
                    state.lastDialogTrigger.focus();
                }
            });
        }

        $exclusionsBtn.on('click', function () {
            openExclusionsDialog(this);
        });

        $app.on('click', '[data-sc-close-exclusions]', function () {
            closeExclusionsDialog();
        });

        $exclusionsList.on('click', '.js-sc-restore-serie', function () {
            var $btn = $(this);
            var $item = $btn.closest('.sc-exclu-item');
            var idSerie = parseInt($item.attr('data-exclu-serie') || '0', 10) || 0;
            if (!idSerie) {
                return;
            }

            $btn.prop('disabled', true);
            postMutation(baseUrl + 'macollection/includeserie?id_serie=' + idSerie)
                .done(function () {
                    $item.remove();
                    var remaining = $exclusionsList.children('.sc-exclu-item').length;
                    setExclusionsCount(remaining);
                    $exclusionsEmpty.prop('hidden', remaining > 0);
                    reloadSeriesListFromServer();
                    if (state.activeTab === 'all') {
                        loadAllMissing();
                    }
                    showToast('Exclusion annulée.', 'success');
                })
                .fail(function (xhr) {
                    $btn.prop('disabled', false);
                    setExclusionsStatus(extractErrorMessage(xhr), true);
                });
        });

        $exclusionsList.on('click', '.js-sc-toggle-exclu-tomes', function () {
            var $btn = $(this);
            var $item = $btn.closest('.sc-exclu-item');
            var $tomesBox = $item.children('.sc-exclu-tomes');
            var idSerie = parseInt($item.attr('data-exclu-serie') || '0', 10) || 0;

            if (!$tomesBox.prop('hidden')) {
                $tomesBox.prop('hidden', true);
                $btn.attr('aria-expanded', 'false').text('Voir les tomes');
                return;
            }

            $tomesBox.prop('hidden', false);
            $btn.attr('aria-expanded', 'true').text('Masquer les tomes');

            if ($tomesBox.attr('data-loaded') === '1') {
                return;
            }

            $tomesBox.empty().append($('<p class="sc-modal-hint">Chargement des tomes…</p>'));

            $.getJSON(baseUrl + 'getjson', {
                data: 'ListTomesExclus',
                id_serie: idSerie,
                with_details: 1
            })
                .done(function (tomes) {
                    $tomesBox.empty().attr('data-loaded', '1');
                    if (!$.isArray(tomes) || !tomes.length) {
                        $tomesBox.append($('<p class="sc-modal-hint">Aucun tome ignoré trouvé.</p>'));
                        return;
                    }

                    tomes.forEach(function (tome) {
                        var idTome = parseInt(tome.ID_TOME || '0', 10) || 0;
                        var num = tome.NUM_TOME !== undefined && tome.NUM_TOME !== null ? String(tome.NUM_TOME) : '';
                        var titre = String(tome.TITRE || ('Tome #' + idTome));
                        var couv = tome.IMG_COUV ? String(tome.IMG_COUV) : 'default.png';

                        var $tRow = $('<div class="sc-exclu-tome-row"></div>')
                            .attr('data-exclu-tome', String(idTome));

                        var $meta = $('<div class="sc-exclu-tome-meta"></div>');
                        $('<img alt="" class="sc-exclu-tome-cover" loading="lazy" />')
                            .attr('src', couvUrl + couv)
                            .appendTo($meta);
                        $('<span class="sc-exclu-tome-title"></span>')
                            .text((num !== '' ? 'T' + num + ' · ' : '') + titre)
                            .appendTo($meta);
                        $tRow.append($meta);

                        $('<button type="button" class="collec-btn collec-btn--secondary collec-btn--sm js-sc-restore-tome">Rétablir</button>')
                            .appendTo($tRow);

                        $tomesBox.append($tRow);
                    });
                })
                .fail(function () {
                    $tomesBox.empty().append($('<p class="sc-modal-hint">Erreur lors du chargement des tomes.</p>'));
                });
        });

        $exclusionsList.on('click', '.js-sc-restore-tome', function () {
            var $btn = $(this);
            var $tRow = $btn.closest('.sc-exclu-tome-row');
            var $item = $btn.closest('.sc-exclu-item');
            var idTome = parseInt($tRow.attr('data-exclu-tome') || '0', 10) || 0;
            var idSerie = parseInt($item.attr('data-exclu-serie') || '0', 10) || 0;
            if (!idTome || !idSerie) {
                return;
            }

            $btn.prop('disabled', true);
            postMutation(baseUrl + 'macollection/includealbum?id_serie=' + idSerie + '&id_tome=' + idTome)
                .done(function () {
                    $tRow.remove();
                    var $tomesBox = $item.children('.sc-exclu-tomes');
                    if ($tomesBox.children('.sc-exclu-tome-row').length === 0) {
                        $item.remove();
                        var remainingSeries = $exclusionsList.children('.sc-exclu-item').length;
                        setExclusionsCount(remainingSeries);
                        $exclusionsEmpty.prop('hidden', remainingSeries > 0);
                    }
                    syncExclusionsCount();
                    reloadSeriesListFromServer();
                    if (state.activeTab === 'all') {
                        loadAllMissing();
                    }
                    showToast('Tome rétabli.', 'success');
                })
                .fail(function (xhr) {
                    $btn.prop('disabled', false);
                    setExclusionsStatus(extractErrorMessage(xhr), true);
                });
        });

        // Initialisation cohérente avec les paramètres initiaux éventuels (?tab=all, ?rayon=..., ?q=...)
        if (state.activeTab === 'all') {
            loadAllMissing();
        } else if (state.rayon !== 'Tous' || state.search !== '') {
            filterAndSortSeries(true);
        }
    }

    $(init);
})(jQuery);
