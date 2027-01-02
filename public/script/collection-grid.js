(function ($) {
    'use strict';

    var STORAGE_KEY = 'bdo_collection_grid_size';
    var COOKIE_NAME = 'grid_size';
    var VALID_SIZES = ['small', 'medium', 'large'];
    var DEFAULT_SIZE = 'medium';

    function isValidSize(size) {
        return VALID_SIZES.indexOf(size) !== -1;
    }

    function readCookie(name) {
        var match = document.cookie.match(new RegExp('(?:^|;\\s*)' + name + '=([^;]*)'));
        return match ? decodeURIComponent(match[1]) : '';
    }

    function writeSizeCookie(size) {
        document.cookie = COOKIE_NAME + '=' + encodeURIComponent(size) + '; max-age=2592000; path=/';
    }

    function saveSizePreference(size) {
        if (!isValidSize(size)) {
            return;
        }
        try {
            window.localStorage.setItem(STORAGE_KEY, size);
        } catch (err) {
            // Ignore storage quota or private mode errors
        }
        writeSizeCookie(size);
    }

    function getSavedSize() {
        var fromStorage = '';
        try {
            fromStorage = window.localStorage.getItem(STORAGE_KEY) || '';
        } catch (err) {
            fromStorage = '';
        }
        if (isValidSize(fromStorage)) {
            return fromStorage;
        }
        var fromCookie = readCookie(COOKIE_NAME);
        if (isValidSize(fromCookie)) {
            return fromCookie;
        }
        return DEFAULT_SIZE;
    }

    function applyGridSize(size) {
        var normalized = isValidSize(size) ? size : DEFAULT_SIZE;
        var $grids = $('.collec-album-grid');
        $grids.removeClass('is-grid-small is-grid-medium is-grid-large').addClass('is-grid-' + normalized);

        $('[data-grid-density]').each(function () {
            var $btn = $(this);
            var active = $btn.attr('data-grid-density') === normalized;
            $btn.toggleClass('is-active', active);
            $btn.attr('aria-pressed', active ? 'true' : 'false');
        });
    }

    function decrementCollectionCount() {
        $('[data-collection-count]').each(function () {
            var $count = $(this);
            var raw = parseInt($count.attr('data-collection-count'), 10);
            if (isNaN(raw)) {
                raw = parseInt($count.text().replace(/\s+/g, ''), 10);
            }
            if (isNaN(raw) || raw <= 0) {
                return;
            }
            var next = Math.max(0, raw - 1);
            $count.attr('data-collection-count', String(next));
            $count.text(next.toLocaleString('fr-FR'));

            var $label = $count.siblings('[data-collection-count-label]');
            if ($label.length) {
                var singular = $label.attr('data-singular') || 'album';
                var plural = $label.attr('data-plural') || 'albums';
                $label.text(next > 1 ? plural : singular);
            }
        });
    }

    function removeCardFromGrid($card) {
        var $grid = $card.closest('.collec-album-grid');
        var context = $grid.attr('data-grid-context') || 'collection';
        $card.fadeOut(180, function () {
            $card.remove();
            decrementCollectionCount();
            if ($grid.length && $grid.children('.collec-album-card').length === 0) {
                var emptyText = context === 'wishlist'
                    ? 'Aucun album dans votre wishlist sur cette page.'
                    : 'Aucun album affiché sur cette page.';
                $grid.replaceWith($('<div class="collec-empty"><p></p></div>').find('p').text(emptyText).end());
            }
        });
    }

    function syncUnreadBadge($card, isRead) {
        var $badges = $card.find('.collec-album-badges');
        if (!$badges.length) {
            return;
        }
        var $unread = $badges.find('.collec-badge--unread');
        if (isRead) {
            $unread.remove();
        } else if (!$unread.length) {
            $badges.append(
                '<span class="collec-badge collec-badge--unread" title="Non lu">' +
                '<i class="fas fa-eye-slash" aria-hidden="true"></i>' +
                '<span class="collec-badge-label">Non lu</span>' +
                '</span>'
            );
        }
    }

    function syncReadButton($btn, isRead) {
        var nextLabel = isRead ? 'Marquer non lu' : 'Marquer lu';
        var nextIcon = isRead ? 'fa-eye-slash' : 'fa-check';
        $btn.attr('title', nextLabel);
        $btn.find('i').attr('class', 'fas ' + nextIcon);
        $btn.find('.collec-action-label').text(nextLabel);
    }

    function initGridDensity() {
        var $grid = $('.collec-album-grid');
        if (!$grid.length) {
            return;
        }

        var params = new URLSearchParams(window.location.search);
        var urlSize = params.get('grid_size') || '';
        if (isValidSize(urlSize)) {
            saveSizePreference(urlSize);
            applyGridSize(urlSize);
        } else {
            var preferred = getSavedSize();
            applyGridSize(preferred);
            writeSizeCookie(preferred);
        }

        $(document).on('click', '[data-grid-density]', function () {
            var size = $(this).attr('data-grid-density') || DEFAULT_SIZE;
            if (!isValidSize(size)) {
                return;
            }
            applyGridSize(size);
            saveSizePreference(size);
        });
    }

    function extractErrorMessage(data) {
        var raw = data && data.error;
        var msg = '';
        if (typeof raw === 'string') {
            msg = raw;
        } else if (Array.isArray(raw)) {
            msg = raw.filter(function (entry) {
                return typeof entry === 'string' && entry.trim() !== '';
            }).join(' ');
        } else if (raw && typeof raw === 'object' && typeof raw.MSG === 'string') {
            msg = raw.MSG;
        }
        if (typeof msg !== 'string' || !msg.trim()) {
            return bdovoreModal.defaultErrorMessage;
        }
        return msg.trim();
    }

    function initGridActions() {
        $(document).on('click', '.js-grid-toggle-read', function () {
            var $btn = $(this);
            var $card = $btn.closest('.collec-album-card');
            var idEdition = $card.attr('data-id-edition');
            var idTome = $card.attr('data-id-tome');
            if (!idEdition || $btn.prop('disabled')) {
                return;
            }

            var currentLu = $card.attr('data-flg-lu') === 'O' ? 'O' : 'N';
            var nextLu = currentLu === 'O' ? 'N' : 'O';
            $btn.prop('disabled', true);

            modifierCollection($.bdovore.URL + 'macollection/majcollection', null, {
                id_edition: idEdition,
                id_tome: idTome,
                flg_lu: nextLu,
                api_version: 2,
                csrf_token: $.bdovore.CSRF
            })
                .done(function (data) {
                    if (data && data.error === '') {
                        var isRead = nextLu === 'O';
                        $card.attr('data-flg-lu', nextLu);
                        syncReadButton($btn, isRead);
                        syncUnreadBadge($card, isRead);
                    } else {
                        bdovoreModal.alert(extractErrorMessage(data));
                    }
                })
                .fail(erreurCollection)
                .always(function () {
                    $btn.prop('disabled', false);
                });
        });

        $(document).on('click', '.js-grid-mark-owned', function () {
            var $btn = $(this);
            var $card = $btn.closest('.collec-album-card');
            var idEdition = $card.attr('data-id-edition');
            var idTome = $card.attr('data-id-tome');
            if (!idEdition || $btn.prop('disabled')) {
                return;
            }

            $btn.prop('disabled', true);

            modifierCollection($.bdovore.URL + 'macollection/majcollection', null, {
                id_edition: idEdition,
                id_tome: idTome,
                flg_achat: 'N',
                api_version: 2,
                csrf_token: $.bdovore.CSRF
            })
                .done(function (data) {
                    if (data && data.error === '') {
                        removeCardFromGrid($card);
                    } else {
                        $btn.prop('disabled', false);
                        bdovoreModal.alert(extractErrorMessage(data));
                    }
                })
                .fail(function (xhr) {
                    $btn.prop('disabled', false);
                    erreurCollection(xhr);
                });
        });

        $(document).on('click', '.js-grid-remove', function () {
            var $btn = $(this);
            var $card = $btn.closest('.collec-album-card');
            var $grid = $card.closest('.collec-album-grid');
            var context = $grid.attr('data-grid-context') || 'collection';
            var idEdition = $card.attr('data-id-edition');
            if (!idEdition || $btn.prop('disabled')) {
                return;
            }

            var message = context === 'wishlist'
                ? 'Retirer cet album de votre wishlist ?'
                : 'Retirer cette édition de votre collection ?';

            bdovoreModal.confirm({
                message: message
            }).done(function () {
                $btn.prop('disabled', true);
                var url = $.bdovore.URL + 'macollection/deleteAlbum?api_version=2&id_edition=' + encodeURIComponent(idEdition);

                modifierCollection(url, null, {
                    csrf_token: $.bdovore.CSRF
                })
                    .done(function (data) {
                        if (data && data.error === '') {
                            removeCardFromGrid($card);
                        } else {
                            $btn.prop('disabled', false);
                            bdovoreModal.alert(extractErrorMessage(data));
                        }
                    })
                    .fail(function (xhr) {
                        $btn.prop('disabled', false);
                        erreurCollection(xhr);
                    });
            });
        });
    }

    $(function () {
        initGridDensity();
        initGridActions();
    });
})(jQuery);
