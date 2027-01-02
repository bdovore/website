const div = d3.select("body").append("div")
        .attr("class", "tooltip")         
        .style("opacity", 0);

    function _bdoTruncateLabel(label, maxChars) {
        const str = String(label || "");
        if (!maxChars || str.length <= maxChars) {
            return str;
        }
        return str.slice(0, Math.max(1, maxChars - 1)).trimEnd() + "…";
    }

    function _bdoPositionTooltip(event) {
        const node = div.node();
        const tipWidth = node ? node.offsetWidth : 150;
        const tipHeight = node ? node.offsetHeight : 48;
        const maxLeft = Math.max(8, window.scrollX + document.documentElement.clientWidth - tipWidth - 12);
        const maxTop = Math.max(8, window.scrollY + document.documentElement.clientHeight - tipHeight - 12);
        const left = Math.min(Math.max(8, event.pageX + 12), maxLeft);
        const top = Math.min(Math.max(8, event.pageY - 38), maxTop);
        div.style("left", left + "px").style("top", top + "px");
    }

    function _bdoRenderTooltip(event, label, detailText) {
        div.text("");
        div.append("strong").text(label);
        div.append("br");
        div.append("span").text(detailText);
        div.transition().duration(120).style("opacity", 0.96);
        _bdoPositionTooltip(event);
    }

    function _bdoRenderEmptyChart(container, message) {
        container.append("p")
            .attr("class", "bdo-chart-empty")
            .text(message || "Aucune donnée à afficher.");
    }

    function hbarchart(mydivname, mymargin, data, getLabel, getValue, title = "Barchart", options = {}) {
        const containerNode = document.getElementById(mydivname);
        if (!containerNode) {
            return;
        }
        const container = d3.select(containerNode);
        container.selectAll("*").remove();

        const parsed = Array.isArray(data)
            ? data.map((d, idx) => {
                const rawVal = Number(getValue(d));
                return {
                    id: String(idx),
                    raw: d,
                    label: String(getLabel(d) ?? ""),
                    value: Number.isFinite(rawVal) ? Math.max(0, rawVal) : 0
                };
            })
            : [];
        const maxValue = d3.max(parsed, d => d.value) || 0;

        if (!Array.isArray(data) || data.length === 0 || maxValue <= 0) {
            _bdoRenderEmptyChart(container, options.emptyMessage);
            return;
        }

        const availableWidth = containerNode.clientWidth || 560;
        const showTitle = options.showTitle !== false && Boolean(title);
        const defaultLeft = availableWidth < 460 ? 116 : 156;
        const margin = Object.assign({
            top: showTitle ? 38 : 16,
            right: 48,
            bottom: 28,
            left: defaultLeft
        }, mymargin || {});
        if (availableWidth < 440 && margin.left > Math.floor(availableWidth * 0.45)) {
            margin.left = Math.max(88, Math.floor(availableWidth * 0.45));
        }

        const totalWidth = Math.max(availableWidth, 280);
        const width = Math.max(90, totalWidth - margin.left - margin.right);
        const rowHeight = options.rowHeight || 28;
        const height = Math.max(parsed.length * rowHeight, options.minHeight || 150);
        const totalHeight = height + margin.top + margin.bottom;

        const numFmt = new Intl.NumberFormat("fr-FR", { maximumFractionDigits: 1 });
        const pctFmt = new Intl.NumberFormat("fr-FR", { maximumFractionDigits: 1 });
        const formatBarValue = typeof options.formatValue === "function"
            ? options.formatValue
            : (v => numFmt.format(v));
        const formatTooltipValue = typeof options.formatTooltipValue === "function"
            ? options.formatTooltipValue
            : formatBarValue;
        const totalForPercent = Number(options.totalForPercent) || 0;
        const maxLabelChars = options.maxLabelChars || Math.max(10, Math.floor((margin.left - 16) / 6.6));

        const y = d3.scaleBand()
            .range([0, height])
            .padding(0.24)
            .domain(parsed.map(d => d.id));

        const x = d3.scaleLinear()
            .range([0, width])
            .domain([0, maxValue * 1.15])
            .nice();

        const svgEl = container.append("svg")
            .attr("class", "bdo-chart-svg")
            .attr("width", totalWidth)
            .attr("height", totalHeight)
            .attr("role", "img")
            .attr("aria-label", title || "Graphique en barres horizontales");

        const svg = svgEl.append("g")
            .attr("transform", "translate(" + margin.left + "," + margin.top + ")");

        // Grille verticale discrète
        svg.append("g")
            .attr("class", "bdo-chart-grid")
            .call(d3.axisBottom(x).ticks(5).tickSize(height).tickFormat(""))
            .call(g => g.select(".domain").remove());

        // Axe X (valeurs)
        const allIntegers = parsed.every(d => Number.isInteger(d.value));
        const xAxis = d3.axisBottom(x).ticks(5).tickSizeOuter(0);
        if (options.integerTicks !== false && allIntegers) {
            xAxis.tickFormat(v => Number.isInteger(v) ? numFmt.format(v) : "");
        }
        svg.append("g")
            .attr("class", "bdo-chart-axis bdo-chart-axis-x")
            .attr("transform", "translate(0," + height + ")")
            .call(xAxis)
            .call(g => g.select(".domain").remove());

        // Axe Y (libellés tronqués proprement)
        svg.append("g")
            .attr("class", "bdo-chart-axis bdo-chart-axis-y")
            .call(
                d3.axisLeft(y)
                    .tickSize(0)
                    .tickPadding(8)
                    .tickFormat(id => _bdoTruncateLabel(parsed[Number(id)].label, maxLabelChars))
            )
            .call(g => g.select(".domain").remove());

        // Barres arrondies
        svg.selectAll(".bdo-chart-bar")
            .data(parsed)
            .enter().append("rect")
            .attr("class", "bar bdo-chart-bar")
            .attr("y", d => y(d.id))
            .attr("height", y.bandwidth())
            .attr("x", x(0))
            .attr("width", d => Math.max(0, x(d.value) - x(0)))
            .attr("rx", 4)
            .attr("fill", "#8F1204")
            .attr("fill-opacity", 0.85)
            .on("mouseover", function(event, d) {
                d3.select(this).attr("fill-opacity", 1);
                let detail = formatTooltipValue(d.value, d.raw);
                if (totalForPercent > 0) {
                    detail += " (" + pctFmt.format((d.value / totalForPercent) * 100) + " %)";
                }
                _bdoRenderTooltip(event, d.label, detail);
            })
            .on("mousemove", function(event) {
                _bdoPositionTooltip(event);
            })
            .on("mouseout", function() {
                d3.select(this).attr("fill-opacity", 0.85);
                div.transition().duration(180).style("opacity", 0);
            });

        // Valeurs lisibles à droite des barres
        svg.selectAll(".bar-value")
            .data(parsed)
            .enter().append("text")
            .attr("class", "bar-value")
            .attr("x", d => x(d.value) + 6)
            .attr("y", d => y(d.id) + y.bandwidth() / 2)
            .attr("dy", "0.35em")
            .attr("font-size", 11)
            .text(d => formatBarValue(d.value, d.raw));

        if (showTitle) {
            svg.append("text")
                .attr("class", "bdo-chart-title")
                .attr("x", 0)
                .attr("y", -margin.top + 20)
                .text(title);
        }
    }

    function vbarchart(mydivname, mymargin, data, getLabel, getValue, title = "Barchart", options = {}) {
        const containerNode = document.getElementById(mydivname);
        if (!containerNode) {
            return;
        }
        const container = d3.select(containerNode);
        container.selectAll("*").remove();

        const parsed = Array.isArray(data)
            ? data.map((d, idx) => {
                const rawVal = Number(getValue(d));
                return {
                    id: String(idx),
                    raw: d,
                    label: String(getLabel(d) ?? ""),
                    value: Number.isFinite(rawVal) ? Math.max(0, rawVal) : 0
                };
            })
            : [];
        const maxValue = d3.max(parsed, d => d.value) || 0;

        if (!Array.isArray(data) || data.length === 0 || maxValue <= 0) {
            _bdoRenderEmptyChart(container, options.emptyMessage);
            return;
        }

        const availableWidth = containerNode.clientWidth || 500;
        const showTitle = options.showTitle !== false && Boolean(title);
        const margin = Object.assign({
            top: showTitle ? 38 : 22,
            right: 16,
            bottom: 36,
            left: 42
        }, mymargin || {});

        const totalWidth = Math.max(availableWidth, 260);
        const totalHeight = options.height || 290;
        const width = Math.max(100, totalWidth - margin.left - margin.right);
        const height = Math.max(120, totalHeight - margin.top - margin.bottom);

        const numFmt = new Intl.NumberFormat("fr-FR", { maximumFractionDigits: 1 });
        const pctFmt = new Intl.NumberFormat("fr-FR", { maximumFractionDigits: 1 });
        const formatBarValue = typeof options.formatValue === "function"
            ? options.formatValue
            : (v => numFmt.format(v));
        const formatTooltipValue = typeof options.formatTooltipValue === "function"
            ? options.formatTooltipValue
            : formatBarValue;
        const totalForPercent = Number(options.totalForPercent) || 0;

        const x = d3.scaleBand()
            .range([0, width])
            .padding(0.24)
            .domain(parsed.map(d => d.id));

        const y = d3.scaleLinear()
            .range([height, 0])
            .domain([0, maxValue * 1.15])
            .nice();

        const svgEl = container.append("svg")
            .attr("class", "bdo-chart-svg")
            .attr("width", totalWidth)
            .attr("height", totalHeight)
            .attr("role", "img")
            .attr("aria-label", title || "Graphique en barres verticales");

        const svg = svgEl.append("g")
            .attr("transform", "translate(" + margin.left + "," + margin.top + ")");

        // Grille horizontale discrète
        svg.append("g")
            .attr("class", "bdo-chart-grid")
            .call(d3.axisLeft(y).ticks(5).tickSize(-width).tickFormat(""))
            .call(g => g.select(".domain").remove());

        // Axe X
        const maxLabelLen = d3.max(parsed, d => d.label.length) || 0;
        const rotateLabels = x.bandwidth() < 34 && maxLabelLen > 4;
        const xAxisGroup = svg.append("g")
            .attr("class", "bdo-chart-axis bdo-chart-axis-x")
            .attr("transform", "translate(0," + height + ")")
            .call(
                d3.axisBottom(x)
                    .tickSizeOuter(0)
                    .tickFormat(id => _bdoTruncateLabel(parsed[Number(id)].label, 14))
            );
        if (rotateLabels) {
            xAxisGroup.selectAll("text")
                .style("text-anchor", "end")
                .attr("dx", "-.6em")
                .attr("dy", ".15em")
                .attr("transform", "rotate(-40)");
        }

        // Axe Y
        const allIntegers = parsed.every(d => Number.isInteger(d.value));
        const yAxis = d3.axisLeft(y).ticks(5);
        if (options.integerTicks !== false && allIntegers) {
            yAxis.tickFormat(v => Number.isInteger(v) ? numFmt.format(v) : "");
        }
        svg.append("g")
            .attr("class", "bdo-chart-axis bdo-chart-axis-y")
            .call(yAxis)
            .call(g => g.select(".domain").remove());

        // Barres arrondies
        svg.selectAll(".bdo-chart-bar")
            .data(parsed)
            .enter().append("rect")
            .attr("class", "bar bdo-chart-bar")
            .attr("x", d => x(d.id))
            .attr("width", x.bandwidth())
            .attr("y", d => y(d.value))
            .attr("height", d => Math.max(0, height - y(d.value)))
            .attr("rx", 4)
            .attr("fill", "#8F1204")
            .attr("fill-opacity", 0.85)
            .on("mouseover", function(event, d) {
                d3.select(this).attr("fill-opacity", 1);
                let detail = formatTooltipValue(d.value, d.raw);
                if (totalForPercent > 0) {
                    detail += " (" + pctFmt.format((d.value / totalForPercent) * 100) + " %)";
                }
                _bdoRenderTooltip(event, d.label, detail);
            })
            .on("mousemove", function(event) {
                _bdoPositionTooltip(event);
            })
            .on("mouseout", function() {
                d3.select(this).attr("fill-opacity", 0.85);
                div.transition().duration(180).style("opacity", 0);
            });

        // Valeurs au-dessus des barres
        if (x.bandwidth() >= 18) {
            svg.selectAll(".bar-value")
                .data(parsed)
                .enter().append("text")
                .filter(d => d.value > 0)
                .attr("class", "bar-value")
                .attr("x", d => x(d.id) + x.bandwidth() / 2)
                .attr("y", d => y(d.value) - 5)
                .attr("text-anchor", "middle")
                .attr("font-size", 11)
                .text(d => formatBarValue(d.value, d.raw));
        }

        if (showTitle) {
            svg.append("text")
                .attr("class", "bdo-chart-title")
                .attr("x", 0)
                .attr("y", -margin.top + 20)
                .text(title);
        }
    }

    function groupedVbarchart(mydivname, mymargin, data, getLabel, series, title = "Barchart", options = {}) {
        const containerNode = document.getElementById(mydivname);
        if (!containerNode) {
            return;
        }
        const container = d3.select(containerNode);
        container.selectAll("*").remove();

        if (!Array.isArray(data) || data.length === 0) {
            container.append("p")
                .attr("class", "bdo-chart-empty")
                .text(options.emptyMessage || "Aucune donnée à afficher.");
            return;
        }

        const margin = Object.assign({top: 64, right: 20, bottom: 56, left: 56}, mymargin || {});
        const totalHeight = options.height || 320;
        const slotWidth = options.slotWidth || (series.length > 1 ? 56 : 44);
        const availableWidth = containerNode.clientWidth || 600;
        const totalWidth = Math.max(availableWidth, data.length * slotWidth + margin.left + margin.right, 340);
        const width = Math.max(120, totalWidth - margin.left - margin.right);
        const height = Math.max(120, totalHeight - margin.top - margin.bottom);

        const formatBarValue = typeof options.formatValue === "function"
            ? options.formatValue
            : (v => String(v));
        const formatTooltipValue = typeof options.formatTooltipValue === "function"
            ? options.formatTooltipValue
            : formatBarValue;
        const formatAxisValue = typeof options.formatAxisValue === "function"
            ? options.formatAxisValue
            : null;
        const activeLabel = options.activeLabel != null ? String(options.activeLabel) : null;
        const onBarClick = typeof options.onBarClick === "function" ? options.onBarClick : null;

        const x = d3.scaleBand().range([0, width]).padding(0.22);
        const xSeries = d3.scaleBand().padding(0.12);
        const y = d3.scaleLinear().range([height, 0]);

        const svgEl = container.append("svg")
            .attr("class", "bdo-chart-svg")
            .attr("width", totalWidth)
            .attr("height", totalHeight)
            .attr("role", "img")
            .attr("aria-label", title);

        const svg = svgEl.append("g")
            .attr("transform", "translate(" + margin.left + "," + margin.top + ")");

        x.domain(data.map(d => String(getLabel(d))));
        xSeries.domain(series.map(s => s.key)).range([0, x.bandwidth()]);
        const maxValue = d3.max(data, d => d3.max(series, s => Number(d[s.key]) || 0)) || 0;
        y.domain([0, maxValue === 0 ? 1 : maxValue * 1.12]).nice();

        // Grille horizontale discrète
        svg.append("g")
            .attr("class", "bdo-chart-grid")
            .call(d3.axisLeft(y).ticks(5).tickSize(-width).tickFormat(""))
            .call(g => g.select(".domain").remove());

        // Axe X
        const rotateLabels = x.bandwidth() < 46;
        const xAxisGroup = svg.append("g")
            .attr("class", "bdo-chart-axis bdo-chart-axis-x")
            .attr("transform", "translate(0," + height + ")")
            .call(d3.axisBottom(x).tickSizeOuter(0));
        if (rotateLabels) {
            xAxisGroup.selectAll("text")
                .style("text-anchor", "end")
                .attr("dx", "-.6em")
                .attr("dy", ".15em")
                .attr("transform", "rotate(-40)");
        }
        if (activeLabel !== null) {
            xAxisGroup.selectAll("text")
                .filter(d => String(d) === activeLabel)
                .style("font-weight", "700")
                .style("fill", "#8F1204");
        }

        // Axe Y
        const yAxis = d3.axisLeft(y).ticks(5);
        if (formatAxisValue) {
            yAxis.tickFormat(formatAxisValue);
        }
        svg.append("g")
            .attr("class", "bdo-chart-axis bdo-chart-axis-y")
            .call(yAxis)
            .call(g => g.select(".domain").remove());

        const groups = svg.selectAll(".bar-group")
            .data(data)
            .enter().append("g")
            .attr("class", "bar-group")
            .attr("transform", d => "translate(" + x(String(getLabel(d))) + ",0)");

        // Fond discret pour la colonne sélectionnée
        if (activeLabel !== null) {
            groups.filter(d => String(getLabel(d)) === activeLabel)
                .append("rect")
                .attr("class", "bdo-chart-active-bg")
                .attr("x", -3)
                .attr("y", 0)
                .attr("width", x.bandwidth() + 6)
                .attr("height", height)
                .attr("rx", 4);
        }

        const positionTooltip = function(event) {
            const node = div.node();
            const tipWidth = node ? node.offsetWidth : 140;
            const maxLeft = Math.max(8, window.scrollX + document.documentElement.clientWidth - tipWidth - 12);
            const left = Math.min(event.pageX + 12, maxLeft);
            const top = Math.max(8, event.pageY - 38);
            div.style("left", left + "px").style("top", top + "px");
        };

        const bars = groups.selectAll("rect.bdo-chart-bar")
            .data(d => series.map(s => ({
                key: s.key,
                label: s.label,
                color: s.color,
                value: Number(d[s.key]) || 0,
                category: String(getLabel(d)),
                datum: d
            })))
            .enter().append("rect")
            .attr("class", "bdo-chart-bar")
            .attr("x", d => xSeries(d.key))
            .attr("width", Math.max(4, xSeries.bandwidth()))
            .attr("y", d => y(d.value))
            .attr("height", d => Math.max(0, height - y(d.value)))
            .attr("rx", 3)
            .attr("fill", d => d.color)
            .attr("fill-opacity", 0.85)
            .on("mouseover", function(event, d) {
                d3.select(this).attr("fill-opacity", 1);
                div.text("");
                div.append("strong").text(d.category);
                div.append("br");
                div.append("span").text(d.label + " : " + formatTooltipValue(d.value));
                div.transition().duration(120).style("opacity", 0.96);
                positionTooltip(event);
            })
            .on("mousemove", function(event) {
                positionTooltip(event);
            })
            .on("mouseout", function() {
                d3.select(this).attr("fill-opacity", 0.85);
                div.transition().duration(200).style("opacity", 0);
            });

        if (onBarClick) {
            bars.style("cursor", "pointer").on("click", function(event, d) {
                div.style("opacity", 0);
                onBarClick(d.datum);
            });
        }

        if (xSeries.bandwidth() >= 18) {
            groups.selectAll(".bar-value")
                .data(d => series.map(s => ({
                    key: s.key,
                    value: Number(d[s.key]) || 0
                })))
                .enter().append("text")
                .filter(d => d.value > 0)
                .attr("class", "bar-value")
                .attr("x", d => xSeries(d.key) + xSeries.bandwidth() / 2)
                .attr("y", d => y(d.value) - 5)
                .attr("text-anchor", "middle")
                .attr("font-size", 10)
                .text(d => formatBarValue(d.value));
        }

        // Titre
        svg.append("text")
            .attr("class", "bdo-chart-title")
            .attr("x", 0)
            .attr("y", -margin.top + 20)
            .text(title);

        // Légende alignée sous le titre
        const legend = svg.append("g")
            .attr("class", "bdo-chart-legend")
            .attr("transform", "translate(0," + (-margin.top + 42) + ")");
        let legendOffset = 0;
        series.forEach(s => {
            const item = legend.append("g").attr("transform", "translate(" + legendOffset + ",0)");
            item.append("rect")
                .attr("width", 11)
                .attr("height", 11)
                .attr("y", -9)
                .attr("rx", 2)
                .attr("fill", s.color);
            item.append("text")
                .attr("x", 16)
                .attr("y", 0)
                .attr("font-size", 11)
                .text(s.label);
            legendOffset += Math.max(90, s.label.length * 8 + 34);
        });
    }