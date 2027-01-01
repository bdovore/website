// Page Découverte : fresque d'albums similaires construite en spirale de proche en proche.
(function ($) {
    // Nombre de cases d'un carré de rayon k : (2k + 1)^2.
    function gridCapacity(radius) {
        var side = 2 * radius + 1;
        return side * side;
    }

    // Rayon k (k >= 1) de l'anneau contenant l'indice de spirale n (n >= 1).
    function spiralRing(n) {
        var k = 1;
        while (gridCapacity(k) <= n) {
            k++;
        }
        return k;
    }

    // Coordonnées [dRow, dCol] relatives au centre (0, 0) pour l'indice n >= 1.
    function spiralPos(n) {
        var k = spiralRing(n);
        var perimeter = 8 * k;
        var h = (perimeter + (n - gridCapacity(k)) + 1) % perimeter;
        var side = 2 * k;
        var q = Math.floor(h / side);
        var r = h - q * side;
        var row = -k;
        var col = -k;

        if (q === 0) {
            col += r;
        } else if (q === 1) {
            col += side;
            row += r;
        } else if (q === 2) {
            row += side;
            col += side - r;
        } else {
            row += side - r;
        }
        return [row, col];
    }

    function initDiscovery() {
        var page = document.getElementById('discovery-page');
        var grid = document.getElementById('disco_couv');
        var stage = document.getElementById('disco-stage');
        var centerTile = document.getElementById('disco-center-tile');
        var expandBtn = document.getElementById('disco-expand');
        var centerBtn = document.getElementById('disco-center');
        var fullscreenBtn = document.getElementById('disco-fullscreen');
        var statusEl = document.getElementById('disco-status');

        if (!page || !grid || !stage || !centerTile) return null;

        var startId = String(page.dataset.tome || '');
        var couvertures = page.dataset.couvertures || '';
        var isMobile = !!($.browser && $.browser.mobile);
        var radius = 2;
        var maxRadius = 5;
        var maxInFlight = 3;
        var inFlight = 0;
        var seenIds = {};
        var queue = [];
        var pending = [];
        var placedCount = 0;
        var isFullscreen = false;
        var tiles = [{ el: centerTile, dRow: 0, dCol: 0 }];

        if (startId) {
            seenIds[startId] = true;
            queue.push(startId);
        }

        function maxNeighbors() {
            return gridCapacity(radius) - 1;
        }

        function applyPositions() {
            var side = 2 * radius + 1;
            var centerIndex = radius + 1;
            grid.style.setProperty('--disco-size', String(side));
            for (var i = 0; i < tiles.length; i++) {
                tiles[i].el.style.gridRow = String(centerIndex + tiles[i].dRow);
                tiles[i].el.style.gridColumn = String(centerIndex + tiles[i].dCol);
            }
        }

        function centerView(smooth) {
            if (!stage || !centerTile) return;
            var targetLeft = centerTile.offsetLeft + (centerTile.offsetWidth - stage.clientWidth) / 2;
            var left = Math.max(0, targetLeft);
            var top = isFullscreen
                ? Math.max(0, centerTile.offsetTop + (centerTile.offsetHeight - stage.clientHeight) / 2)
                : stage.scrollTop;
            var reduceMotion = typeof window !== 'undefined'
                && typeof window.matchMedia === 'function'
                && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            var behavior = smooth && !reduceMotion ? 'smooth' : 'auto';

            if (typeof stage.scrollTo === 'function') {
                stage.scrollTo({
                    left: left,
                    top: top,
                    behavior: behavior
                });
            } else {
                stage.scrollLeft = left;
                if (isFullscreen) stage.scrollTop = top;
            }

            if (smooth && !isFullscreen && typeof centerTile.scrollIntoView === 'function') {
                centerTile.scrollIntoView({
                    block: 'center',
                    inline: 'nearest',
                    behavior: behavior
                });
            }
        }

        function updateUi() {
            var atMaxRadius = radius >= maxRadius;
            var exhausted = queue.length === 0 && pending.length === 0 && inFlight === 0;
            if (expandBtn) {
                expandBtn.disabled = inFlight > 0 || exhausted || atMaxRadius;
                expandBtn.setAttribute('aria-busy', inFlight > 0 ? 'true' : 'false');
            }
            if (!statusEl) return;

            var cercles = radius === 1 ? '1 cercle' : radius + ' cercles';
            var albumsTxt = placedCount > 1
                ? placedCount + ' albums proches'
                : (placedCount === 1 ? '1 album proche' : 'Aucun album proche');

            if (inFlight > 0) {
                statusEl.textContent = 'Chargement… (' + albumsTxt + ' · ' + cercles + ')';
            } else if (exhausted && placedCount === 0) {
                statusEl.textContent = 'Aucune suggestion similaire disponible pour cet album.';
            } else if (atMaxRadius) {
                statusEl.textContent = albumsTxt + ' · taille maximale atteinte (' + cercles + ')';
            } else if (exhausted) {
                statusEl.textContent = albumsTxt + ' · toutes les suggestions proches sont affichées';
            } else {
                statusEl.textContent = albumsTxt + ' · ' + cercles;
            }
        }

        function buildTileElement(album) {
            var id = String(album.ID_TOME);
            var titre = album.TITRE_TOME || album.NOM_SERIE || '';
            var serie = album.NOM_SERIE && album.NOM_SERIE !== titre ? album.NOM_SERIE : '';
            var libelle = echapper(titre + (serie ? ' (' + serie + ')' : ''));
            var params = isMobile ? { id_tome: id, mobile: 'T' } : { id_tome: id };
            var albumHref = $.bdovore.URL + 'Album?' + $.param(params);
            var discoHref = $.bdovore.URL + 'discovery?' + $.param({ ID_TOME: id });
            var imgSrc = couvertures + (album.IMG_COUV || 'default.png');
            var linkClass = isMobile
                ? 'disco-cover-link'
                : 'disco-cover-link fancybox fancybox.iframe {width:600,height:600}';

            var wrapper = document.createElement('div');
            wrapper.className = 'disco-tile';
            wrapper.innerHTML =
                '<a class="' + linkClass + '" href="' + echapper(albumHref) + '" title="' + libelle + '">'
                + '<img src="' + echapper(imgSrc) + '" alt="' + libelle + '" loading="lazy">'
                + '</a>'
                + '<a class="disco-recenter-link" href="' + echapper(discoHref) + '"'
                + ' title="Recentrer la fresque sur ' + libelle + '"'
                + ' aria-label="Recentrer la fresque sur ' + libelle + '">'
                + '<i class="fas fa-compass" aria-hidden="true"></i>'
                + '</a>';
            return wrapper;
        }

        function placeNextFromBuffer() {
            var centerIndex = radius + 1;
            while (pending.length > 0 && placedCount < maxNeighbors()) {
                var album = pending.shift();
                placedCount++;
                var coords = spiralPos(placedCount);
                var tileEl = buildTileElement(album);
                tileEl.style.gridRow = String(centerIndex + coords[0]);
                tileEl.style.gridColumn = String(centerIndex + coords[1]);
                grid.appendChild(tileEl);
                tiles.push({ el: tileEl, dRow: coords[0], dCol: coords[1] });
            }
        }

        function pumpQueue() {
            placeNextFromBuffer();

            while (inFlight < maxInFlight && placedCount + pending.length < maxNeighbors() && queue.length > 0) {
                var nextId = queue.shift();
                inFlight++;
                (function (idTome) {
                    var req = $.getJSON($.bdovore.URL + 'simil/getTopSimil', { ID_TOME: idTome }, function (albums) {
                        if (Array.isArray(albums)) {
                            for (var i = 0; i < albums.length; i++) {
                                var item = albums[i];
                                if (!item || !item.ID_TOME) continue;
                                var key = String(item.ID_TOME);
                                if (seenIds[key]) continue;
                                seenIds[key] = true;
                                pending.push(item);
                                queue.push(key);
                            }
                        }
                    });
                    if (req && typeof req.always === 'function') {
                        req.always(function () {
                            inFlight--;
                            pumpQueue();
                        });
                    } else {
                        inFlight--;
                        pumpQueue();
                    }
                })(nextId);
            }

            updateUi();
        }

        function expand() {
            if (inFlight > 0 || radius >= maxRadius) return;
            var prevLeft = centerTile.offsetLeft;
            var prevTop = centerTile.offsetTop;

            radius++;
            applyPositions();

            // Conserve la position visuelle de l'album au centre dans le viewport scrollable.
            var deltaX = centerTile.offsetLeft - prevLeft;
            var deltaY = centerTile.offsetTop - prevTop;
            if (deltaX !== 0) {
                stage.scrollLeft = Math.max(0, stage.scrollLeft + deltaX);
            }
            if (isFullscreen && deltaY !== 0) {
                stage.scrollTop = Math.max(0, stage.scrollTop + deltaY);
            }

            pumpQueue();
        }

        function setFullscreen(active) {
            isFullscreen = !!active;
            if (page.classList) {
                page.classList.toggle('is-fullscreen', isFullscreen);
            }
            if (document.body && document.body.classList) {
                document.body.classList.toggle('disco-fullscreen-open', isFullscreen);
            }
            if (fullscreenBtn) {
                fullscreenBtn.setAttribute('aria-pressed', isFullscreen ? 'true' : 'false');
                var icon = fullscreenBtn.querySelector ? fullscreenBtn.querySelector('i') : null;
                var label = fullscreenBtn.querySelector ? fullscreenBtn.querySelector('span') : null;
                if (icon) {
                    icon.className = isFullscreen ? 'fas fa-compress' : 'fas fa-expand';
                }
                if (label) {
                    label.textContent = isFullscreen ? 'Quitter le plein écran' : 'Plein écran';
                }
            }
            centerView(false);
        }

        if (expandBtn) {
            expandBtn.addEventListener('click', expand);
        }
        if (centerBtn) {
            centerBtn.addEventListener('click', function () {
                centerView(true);
            });
        }
        if (fullscreenBtn) {
            fullscreenBtn.addEventListener('click', function () {
                setFullscreen(!isFullscreen);
            });
        }
        if (typeof document.addEventListener === 'function') {
            document.addEventListener('keydown', function (event) {
                if (!isFullscreen || event.key !== 'Escape') return;
                if ($.fancybox && $.fancybox.isOpen) return;
                if (document.querySelector && document.querySelector('.fancybox-overlay')) return;
                setFullscreen(false);
            });
        }

        applyPositions();
        centerView(false);
        pumpQueue();

        return {
            expand: expand,
            centerView: centerView,
            setFullscreen: setFullscreen,
            getState: function () {
                return {
                    radius: radius,
                    placedCount: placedCount,
                    pendingCount: pending.length,
                    queueCount: queue.length,
                    isFullscreen: isFullscreen
                };
            }
        };
    }

    // API exportée pour les tests unitaires et la rétrocompatibilité.
    var api = {
        gridCapacity: gridCapacity,
        spiralRing: spiralRing,
        spiralPos: spiralPos,
        initDiscovery: initDiscovery
    };
    if (typeof window !== 'undefined') {
        window.BdoDiscovery = api;
    }

    var instance = initDiscovery();
    if (typeof window !== 'undefined') {
        window.addCircle = function () {
            if (instance) instance.expand();
        };
    }
})(jQuery);
